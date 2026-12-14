<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PositionStatus;
use App\Enums\TradingStyle;
use App\Jobs\InvestigateCompletedTradeJob;
use App\Jobs\MonitorPaperPositionsJob;
use App\Jobs\RunAutomatedStrategyJob;
use App\Models\AutomationHeartbeat;
use App\Models\AutomationLog;
use App\Models\Instrument;
use App\Models\LearningAlert;
use App\Models\MarketCandle;
use App\Models\MarketQuote;
use App\Models\PaperOrder;
use App\Models\PaperPosition;
use App\Models\PaperTrade;
use App\Models\QueuedStrategySignal;
use App\Models\TelegramLink;
use App\Models\TradeErrorReport;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Models\UserStrategySetting;
use App\Services\MarketData\MarketDataService;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\AutomationControlService;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class PhaseP1AutonomousTradingTest extends TestCase
{
    use RefreshDatabase;

    private User $userA;

    private User $userB;

    private User $admin;

    private Instrument $demoStock;

    private Instrument $highPriceStock;

    private Instrument $realStock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TradingStrategySeeder::class);
        $this->userA = User::factory()->create();
        $this->userB = User::factory()->create();
        $this->admin = User::factory()->admin()->create();

        $this->demoStock = Instrument::query()->create([
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'name' => 'NHPC Limited (DEMO)',
            'series' => 'EQ',
            'last_price' => 92.00,
            'previous_close' => 90.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        $this->highPriceStock = Instrument::query()->create([
            'symbol' => 'SBIN',
            'exchange' => 'NSE',
            'name' => 'State Bank of India (DEMO)',
            'series' => 'EQ',
            'last_price' => 785.00,
            'previous_close' => 780.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        $this->realStock = Instrument::query()->create([
            'symbol' => 'TCS',
            'exchange' => 'NSE',
            'name' => 'Tata Consultancy Services',
            'series' => 'EQ',
            'last_price' => 3900.00,
            'previous_close' => 3880.00,
            'is_watchlist' => false,
            'is_active' => true,
            'is_demo_data' => false,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_scheduler_registers_monitor_scanner_and_retention_commands_in_ist_with_overlap_guards(): void
    {
        $events = collect(app(Schedule::class)->events());
        $descriptions = $events->pluck('description')->filter()->values()->all();

        $this->assertContains('nse-paper-monitor', $descriptions);
        $this->assertContains('nse-paper-scanner-15m', $descriptions);
        $this->assertContains('nse-paper-scanner-1d', $descriptions);
        $this->assertContains('nse-paper-prune-logs', $descriptions);

        $monitor = $events->firstWhere('description', 'nse-paper-monitor');
        $scanner15 = $events->firstWhere('description', 'nse-paper-scanner-15m');
        $scanner1d = $events->firstWhere('description', 'nse-paper-scanner-1d');

        $this->assertSame('Asia/Kolkata', $monitor->timezone);
        $this->assertTrue($monitor->withoutOverlapping);
        $this->assertSame('* * * * *', $monitor->expression);
        $this->assertStringContainsString('--queued', (string) $monitor->command);

        $this->assertSame('Asia/Kolkata', $scanner15->timezone);
        $this->assertTrue($scanner15->withoutOverlapping);
        $this->assertSame('2,17,32,47 * * * *', $scanner15->expression);
        $this->assertStringContainsString('--queued', (string) $scanner15->command);

        $this->assertStringContainsString('--queued', (string) $scanner1d->command);
    }

    public function test_scheduled_scan_runs_autonomously_records_heartbeats_logs_indicators_and_dedups_candles(): void
    {
        $momentum = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        $experimental = TradingStrategy::query()->where('code', 'SMA_ADX_BREAKOUT')->firstOrFail();

        $portfolioA = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $portfolioB = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userB);

        // Enable automation ONLY for User A; User B stays disabled.
        app(AutomationControlService::class)->startAutomation($portfolioA);
        UserStrategySetting::query()->create([
            'user_id' => $this->userA->id,
            'strategy_id' => $momentum->id,
            'is_auto_enabled' => true,
        ]);
        UserStrategySetting::query()->create([
            'user_id' => $this->userB->id,
            'strategy_id' => $momentum->id,
            'is_auto_enabled' => true,
        ]);
        // Even if someone toggled experimental in DB, automated runner must keep blocking it.
        UserStrategySetting::query()->create([
            'user_id' => $this->userA->id,
            'strategy_id' => $experimental->id,
            'is_auto_enabled' => true,
        ]);

        // Set clock to Monday 11:00 IST (within market open, fresh candles).
        $nowIst = Carbon::parse('2026-06-15 11:00:00', 'Asia/Kolkata');
        Carbon::setTestNow($nowIst);

        $lastClose = $this->seedUptrendEndingAt($this->demoStock, '15m', 42, $nowIst, 88.0);
        $this->demoStock->update(['last_price' => $lastClose]);

        $this->seedUptrendEndingAt($this->highPriceStock, '15m', 42, $nowIst, 760.0);

        $this->artisan('trading:run-automation --timeframe=15m')
            ->assertSuccessful();

        // Scheduler & scanner heartbeats persisted cleanly.
        $this->assertSame('OK', AutomationHeartbeat::query()->where('runner_key', 'scheduler')->value('status'));
        $this->assertSame('OK', AutomationHeartbeat::query()->where('runner_key', 'scanner_15m')->value('status'));

        // User A received auto BUY on NHPC, 0 orders on SBIN (QUANTITY_ZERO), 0 orders on experimental, and User B untouched.
        $this->assertSame(1, PaperOrder::query()->where('portfolio_id', $portfolioA->id)->where('side', 'BUY')->count());
        $this->assertSame(0, PaperOrder::query()->where('portfolio_id', $portfolioB->id)->count());
        $this->assertSame(0, PaperOrder::query()->where('strategy_id', $experimental->id)->count());

        // Mathematical Decision Intelligence logged for NHPC BUY & SBIN QUANTITY_ZERO.
        $nhpcLog = AutomationLog::query()
            ->where('portfolio_id', $portfolioA->id)
            ->where('instrument_id', $this->demoStock->id)
            ->where('decision', 'BUY')
            ->firstOrFail();
        $this->assertSame('demo_simulated', $nhpcLog->data_source);
        $this->assertNotEmpty($nhpcLog->indicators_json['indicators']['ema_fast'] ?? null);
        $this->assertNotEmpty($nhpcLog->indicators_json['indicators']['rsi'] ?? null);
        $this->assertGreaterThan(0, $nhpcLog->risk_json['calculated_quantity'] ?? 0);

        $sbinLog = AutomationLog::query()
            ->where('portfolio_id', $portfolioA->id)
            ->where('instrument_id', $this->highPriceStock->id)
            ->firstOrFail();
        $this->assertContains($sbinLog->rejection_code, ['QUANTITY_ZERO', 'INSUFFICIENT_CAPITAL']);

        // Running the scheduler again on the exact same candle skips duplicate candle evaluation cleanly.
        $beforeLogCount = AutomationLog::query()->where('portfolio_id', $portfolioA->id)->count();
        $this->artisan('trading:run-automation --timeframe=15m')->assertSuccessful();
        $this->assertSame($beforeLogCount, AutomationLog::query()->where('portfolio_id', $portfolioA->id)->count());
        $this->assertSame(1, PaperOrder::query()->where('portfolio_id', $portfolioA->id)->count());
    }

    public function test_historical_replay_prevents_future_data_leakage_and_never_uses_demo_fallback_for_real_stock(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $portfolio->update([
            'data_mode' => 'HISTORICAL_REPLAY',
            'automation_enabled' => true,
            'replay_cursor_at' => Carbon::parse('2026-06-15 10:30:00', 'Asia/Kolkata'),
        ]);

        $momentum = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        UserStrategySetting::query()->create([
            'user_id' => $this->userA->id,
            'strategy_id' => $momentum->id,
            'is_auto_enabled' => true,
        ]);

        // Seed 35 bars ending at 10:30 IST (T) and 10 future bars (T+15m..T+150m).
        $tCursor = Carbon::parse('2026-06-15 10:30:00', 'Asia/Kolkata');
        $priceAtCursor = $this->seedUptrendEndingAt($this->demoStock, '15m', 40, $tCursor, 85.0);
        for ($f = 1; $f <= 5; $f++) {
            $futureClose = round($priceAtCursor + ($f * 20.0), 2);
            MarketCandle::query()->create([
                'instrument_id' => $this->demoStock->id,
                'timeframe' => '15m',
                'candle_time' => $tCursor->copy()->addMinutes($f * 15)->format('Y-m-d H:i:s'),
                'open' => $futureClose - 1.0,
                'high' => $futureClose + 1.0,
                'low' => $futureClose - 1.0,
                'close' => $futureClose,
                'volume' => 25000,
                'source' => 'demo_simulated',
                'is_demo' => true,
            ]);
        }

        $feed = app(MarketDataService::class)->fetchEligibleFeedForPortfolio(
            $portfolio->fresh(),
            $this->demoStock,
            '15m',
            28
        );
        $this->assertTrue($feed['ok']);
        $this->assertSame('2026-06-15 10:30:00', $feed['latest_candle_time']->format('Y-m-d H:i:s'));
        $this->assertEqualsWithDelta($priceAtCursor, (float) $feed['latest_price'], 0.01);

        // Real (non-demo) instrument with zero real candles must NEVER silently load demo candles.
        MarketCandle::query()->create([
            'instrument_id' => $this->realStock->id,
            'timeframe' => '15m',
            'candle_time' => $tCursor->format('Y-m-d H:i:s'),
            'open' => 3900.0,
            'high' => 3910.0,
            'low' => 3890.0,
            'close' => 3905.0,
            'volume' => 10000,
            'source' => 'demo_simulated',
            'is_demo' => true,
        ]);

        $realFeed = app(MarketDataService::class)->fetchEligibleFeedForPortfolio(
            $portfolio->fresh(),
            $this->realStock,
            '15m',
            1
        );
        $this->assertFalse($realFeed['ok']);
        $this->assertSame('INSUFFICIENT_CANDLES', $realFeed['rejection_code']);

        // Reject stale demo feed when cursor advances far past last candle.
        $portfolio->update([
            'replay_cursor_at' => Carbon::parse('2026-06-20 11:00:00', 'Asia/Kolkata'),
        ]);
        $staleFeed = app(MarketDataService::class)->fetchEligibleFeedForPortfolio(
            $portfolio->fresh(),
            $this->demoStock,
            '15m',
            28,
            validateStaleness: true
        );
        $this->assertFalse($staleFeed['ok']);
        $this->assertSame('STALE_MARKET_DATA', $staleFeed['rejection_code']);
    }

    public function test_intraday_square_off_closes_intraday_positions_preserves_swing_and_alerts_if_missing_price(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $engine = app(ManualPaperTradingEngine::class);
        $auto = app(AutomatedTradingService::class);

        $swingStock = Instrument::query()->create([
            'symbol' => 'PNB',
            'exchange' => 'NSE',
            'name' => 'Punjab National Bank (DEMO)',
            'series' => 'EQ',
            'last_price' => 100.00,
            'previous_close' => 99.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        $limitStock = Instrument::query()->create([
            'symbol' => 'BEL',
            'exchange' => 'NSE',
            'name' => 'Bharat Electronics (DEMO)',
            'series' => 'EQ',
            'last_price' => 50.00,
            'previous_close' => 49.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        // Open 1 INTRADAY position + 1 SWING position + 1 pending INTRADAY BUY LIMIT order.
        $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $this->demoStock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'stop_loss_price' => 89.00,
        ]);
        $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $swingStock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'SWING',
            'quantity' => 1,
            'stop_loss_price' => 95.00,
        ]);
        $pendingIntradayBuy = $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $limitStock->id,
            'side' => 'BUY',
            'order_type' => 'LIMIT',
            'trading_style' => 'INTRADAY',
            'quantity' => 1,
            'limit_price' => 48.00,
            'stop_loss_price' => 46.00,
        ]);

        // At 15:20 IST (within square-off window), run square-off.
        $sqOffClock = Carbon::parse('2026-06-15 15:20:00', 'Asia/Kolkata');
        $res = $auto->squareOffIntradayPositions($portfolio->fresh(), $sqOffClock);

        $this->assertSame(1, $res['closed']);
        $this->assertSame(0, $res['unresolved']);
        $this->assertSame(1, $res['cancelled_entries']);
        $this->assertSame(OrderStatus::Cancelled, $pendingIntradayBuy->fresh()->status);

        // Intraday position is CLOSED with INTRADAY_SQUARE_OFF trade; SWING remains OPEN.
        $intradayPos = PaperPosition::query()->where('instrument_id', $this->demoStock->id)->where('trading_style', 'INTRADAY')->firstOrFail();
        $swingPos = PaperPosition::query()->where('instrument_id', $swingStock->id)->where('trading_style', 'SWING')->firstOrFail();
        $this->assertSame(PositionStatus::Closed, $intradayPos->status);
        $this->assertSame(PositionStatus::Open, $swingPos->status);
        $this->assertSame('INTRADAY_SQUARE_OFF', PaperTrade::query()->where('position_id', $intradayPos->id)->value('exit_reason'));

        // Re-running square-off prevents duplicate orders.
        $resRepeat = $auto->squareOffIntradayPositions($portfolio->fresh(), $sqOffClock);
        $this->assertSame(0, $resRepeat['closed']);

        // If another INTRADAY position has missing/invalid price, square-off must NOT fabricate close and must alert user.
        $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $swingStock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 1,
            'stop_loss_price' => 95.00,
        ]);
        $swingStock->update(['last_price' => 0.00]);

        $resMissing = $auto->squareOffIntradayPositions($portfolio->fresh(), $sqOffClock);
        $this->assertSame(1, $resMissing['unresolved']);
        $this->assertTrue(
            LearningAlert::query()
                ->where('user_id', $this->userA->id)
                ->where('alert_type', 'INTRADAY_SQUARE_OFF_UNRESOLVED')
                ->exists()
        );
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function test_replay_scanner_opens_and_monitors_paper_trades_through_investigation(bool $stopLoss): void
    {
        config(['telegram.enabled' => true, 'telegram.bot_token' => 'test-only', 'queue.default' => 'sync']);
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        TelegramLink::query()->create([
            'user_id' => $this->userA->id,
            'telegram_chat_id' => '777888999',
            'telegram_user_id' => '777888999',
            'verified_at' => now(),
            'is_active' => true,
            'notify_executions' => true,
            'notify_learning_alerts' => false,
            'notify_system_alerts' => false,
        ]);
        $now = Carbon::parse('2026-06-15 11:00:00', 'Asia/Kolkata');
        Carbon::setTestNow($now);
        $strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        $this->realStock->update(['is_watchlist' => true]);
        $this->seedUptrendEndingAt($this->realStock, '15m', 42, $now, 88.0);
        MarketCandle::query()->where('instrument_id', $this->realStock->id)
            ->update(['source' => 'csv_upload', 'is_demo' => false]);

        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $portfolio->update(['data_mode' => 'HISTORICAL_REPLAY', 'replay_cursor_at' => $now]);
        app(AutomationControlService::class)->startAutomation($portfolio);
        UserStrategySetting::query()->create([
            'user_id' => $this->userA->id,
            'strategy_id' => $strategy->id,
            'is_auto_enabled' => true,
        ]);
        $this->artisan('trading:run-automation --timeframe=15m')->assertSuccessful();
        $positions = PaperPosition::query()->where('status', PositionStatus::Open->value)->get();
        $this->assertCount(1, $positions, AutomationLog::query()->pluck('rejection_code')->toJson());
        $position = $positions->sole();
        $time = $now->copy()->addMinutes(15);
        Carbon::setTestNow($time);
        $price = $stopLoss ? $position->stop_loss_price - 0.5 : $position->target_price + 0.5;
        MarketCandle::query()->create([
            'instrument_id' => $position->instrument_id, 'timeframe' => '15m',
            'candle_time' => $time->format('Y-m-d H:i:s'), 'open' => $price,
            'high' => $price + 0.1, 'low' => $price - 0.1, 'close' => $price,
            'volume' => 50000, 'source' => 'csv_upload', 'is_demo' => false,
        ]);
        $portfolio->update(['replay_cursor_at' => $time]);
        $this->artisan('trading:monitor-positions')->assertSuccessful();
        $trade = PaperTrade::query()->where('portfolio_id', $portfolio->id)->sole();
        $this->assertSame($stopLoss ? 'STOP_LOSS' : 'TARGET', $trade->exit_reason);
        $this->assertGreaterThan(0, $stopLoss ? -$trade->net_pnl : $trade->net_pnl);
        $messages = Http::recorded()->map(fn (array $pair): string => $pair[0]['text'])->all();
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertStringEndsWith('/sendMessage', $request->url());
            $this->assertSame('777888999', $request['chat_id']);
        }
        $this->assertStringContainsString(sprintf('BUY %d TCS @ ₹%.2f', $trade->quantity, $trade->entry_price), $messages[0]);
        $this->assertStringContainsString(sprintf('SELL %d TCS @ ₹%.2f', $trade->quantity, $trade->exit_price), $messages[1]);
        $this->assertStringContainsString(sprintf('Net P&L: ₹%.2f | Charges: ₹%.2f | Reason: %s', $trade->net_pnl, $trade->total_charges, $trade->exit_reason), $messages[1]);
        $this->assertSame('COMPLETED', \App\Models\TradeInvestigation::query()->where('trade_id', $trade->id)->value('status'));
        $this->assertSame(1, TradeErrorReport::query()->where('trade_id', $trade->id)->count());
    }

    public function test_conservative_replay_stop_loss_before_target_and_gap_down_execution_policy(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $portfolio->update([
            'data_mode' => 'HISTORICAL_REPLAY',
            'replay_cursor_at' => Carbon::parse('2026-06-15 10:15:00', 'Asia/Kolkata'),
        ]);

        $engine = app(ManualPaperTradingEngine::class);
        $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $this->demoStock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'stop_loss_price' => 89.00,
            'target_price' => 98.00,
        ]);

        // Historical bar at 10:30 gaps down below SL (open=86.50, low=86.00) AND spikes high=99.00 hitting target too!
        $barTime = Carbon::parse('2026-06-15 10:30:00', 'Asia/Kolkata');
        MarketCandle::query()->create([
            'instrument_id' => $this->demoStock->id,
            'timeframe' => '15m',
            'candle_time' => $barTime->format('Y-m-d H:i:s'),
            'open' => 86.50,
            'high' => 99.00,
            'low' => 86.00,
            'close' => 95.00,
            'volume' => 50000,
            'source' => 'csv_upload',
            'is_demo' => false,
        ]);

        $stats = app(AutomatedTradingService::class)
            ->monitorOpenPositionsAndLimitOrders($portfolio->fresh(), $barTime);

        $this->assertSame(1, $stats['stop_loss_exits']);
        $this->assertSame(0, $stats['target_exits']);

        $trade = PaperTrade::query()->where('portfolio_id', $portfolio->id)->firstOrFail();
        $this->assertSame('STOP_LOSS', $trade->exit_reason);
        // Must fill below stop-loss (~86.50 gap-down minus slippage), NOT at 89.00 or 98.00!
        $this->assertLessThan(87.00, (float) $trade->exit_price);
        // Completed trade triggers post-trade investigation automatically via dispatched job.
        $this->assertSame(1, TradeErrorReport::query()->where('trade_id', $trade->id)->count());

        // Calling InvestigateCompletedTradeJob again does NOT create duplicate TradeErrorReport.
        InvestigateCompletedTradeJob::dispatchSync($trade->id);
        $this->assertSame(1, TradeErrorReport::query()->where('trade_id', $trade->id)->count());
    }

    public function test_emergency_stop_pause_resume_close_all_and_queued_job_blocking(): void
    {
        $portfolioA = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $momentum = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        UserStrategySetting::query()->create([
            'user_id' => $this->userA->id,
            'strategy_id' => $momentum->id,
            'is_auto_enabled' => true,
        ]);

        $nowIst = Carbon::parse('2026-06-15 11:00:00', 'Asia/Kolkata');
        Carbon::setTestNow($nowIst);
        $close = $this->seedUptrendEndingAt($this->demoStock, '15m', 42, $nowIst, 88.0);
        $this->demoStock->update(['last_price' => $close]);

        $engine = app(ManualPaperTradingEngine::class);
        // Existing open position + pending auto BUY limit order.
        $engine->placeOrder($portfolioA->fresh(), [
            'instrument_id' => $this->demoStock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'SWING',
            'quantity' => 1,
            'stop_loss_price' => round($close - 3.0, 2),
            'target_price' => round($close + 6.0, 2),
        ]);
        $pendingAutoLimit = $engine->placeOrder($portfolioA->fresh(), [
            'instrument_id' => $this->demoStock->id,
            'side' => 'BUY',
            'order_type' => 'LIMIT',
            'trading_style' => 'INTRADAY',
            'quantity' => 1,
            'limit_price' => round($close - 5.0, 2),
            'stop_loss_price' => round($close - 8.0, 2),
            'idempotency_key' => sprintf('auto:%d:%d:%d:manualtest:BUY', $portfolioA->id, $momentum->id, $this->demoStock->id),
        ]);

        $this->actingAs($this->userA);
        // Ordinary user cannot activate global emergency stop.
        $this->post('/automation/global-emergency-stop')->assertForbidden();

        // Pausing new entries must keep open position untouched.
        $this->post('/automation/pause', ['reason' => 'Testing pause'])->assertRedirect();
        $this->assertTrue($portfolioA->fresh()->automation_paused);
        $this->assertSame(1, PaperPosition::query()->where('portfolio_id', $portfolioA->id)->where('status', 'OPEN')->count());

        // Activating portfolio emergency stop cancels pending auto BUY limit order and releases reserved cash.
        $this->post('/automation/emergency-stop', ['reason' => 'Manual kill switch'])->assertRedirect();
        $portfolioA->refresh();
        $this->assertTrue($portfolioA->emergency_stop_active);
        $this->assertSame(OrderStatus::Cancelled, $pendingAutoLimit->fresh()->status);
        $this->assertEqualsWithDelta(0.0, (float) $portfolioA->reserved_cash, 0.01);

        // Even a previously queued RunAutomatedStrategyJob cannot bypass emergency stop!
        RunAutomatedStrategyJob::dispatchSync($portfolioA->id, $momentum->id, $this->demoStock->id, '15m', false);
        $this->assertSame(0, PaperPosition::query()->where('portfolio_id', $portfolioA->id)->where('trading_style', 'INTRADAY')->count());

        // Clear emergency stop requires explicit call; resume while stopped fails cleanly.
        $this->post('/automation/resume')->assertSessionHasErrors('automation');
        $this->post('/automation/emergency-clear')->assertRedirect();
        $this->post('/automation/resume')->assertRedirect();
        $this->assertFalse($portfolioA->fresh()->emergency_stop_active);

        // Explicit close-all closes the remaining SWING position.
        $this->post('/automation/close-all')->assertRedirect();
        $this->assertSame(0, PaperPosition::query()->where('portfolio_id', $portfolioA->id)->where('status', 'OPEN')->count());

        // Admin Global Emergency Stop stops new runs globally.
        $this->actingAs($this->admin);
        $this->post('/automation/global-emergency-stop')->assertRedirect();
        $this->assertTrue(app(AutomationControlService::class)->isGlobalEmergencyStopped());
        $this->post('/automation/global-emergency-clear')->assertRedirect();
        $this->assertFalse(app(AutomationControlService::class)->isGlobalEmergencyStopped());
    }

    public function test_failsafe_auto_pause_daily_loss_aggregate_risk_and_per_strategy_settings_isolation(): void
    {
        $portfolioA = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $portfolioB = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userB);

        $momentum = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        $experimental = TradingStrategy::query()->where('code', 'SMA_ADX_BREAKOUT')->firstOrFail();

        $this->actingAs($this->userA);

        // Experimental strategy settings update rejected with 403.
        $this->post('/strategies/'.$experimental->id.'/settings', [
            'is_auto_enabled' => true,
        ])->assertForbidden();

        // Unsupported custom parameter rejected cleanly without mutating settings.
        $this->post('/strategies/'.$momentum->id.'/settings', [
            'is_auto_enabled' => true,
            'custom_parameters' => ['adx_min' => 25],
        ])->assertSessionHasErrors('strategy_settings');

        // Valid custom settings & scoped instruments save ONLY for User A.
        $this->post('/strategies/'.$momentum->id.'/settings', [
            'is_auto_enabled' => true,
            'allowed_timeframes' => ['15m'],
            'scan_scope' => 'SELECTED',
            'allowed_instrument_ids' => [$this->demoStock->id],
            'custom_parameters' => ['rsi_min' => 52, 'rsi_max' => 68],
        ])->assertRedirect('/strategies');

        $settingA = UserStrategySetting::query()->where('user_id', $this->userA->id)->where('strategy_id', $momentum->id)->firstOrFail();
        $this->assertSame(['15m'], $settingA->allowed_timeframes);
        $this->assertSame([$this->demoStock->id], $settingA->allowed_instrument_ids);
        $this->assertNull(UserStrategySetting::query()->where('user_id', $this->userB->id)->first());

        // Timeframe excluded by User A's allowed_timeframes skips '1d' scan cleanly.
        $res1d = app(AutomatedTradingService::class)->evaluateAndExecute($portfolioA->fresh(), $momentum, $this->demoStock, '1d');
        $this->assertSame('SKIPPED', $res1d['status']);

        // Simulate daily loss hitting -3% (-30.00): must auto-pause portfolio & generate alert!
        $portfolioA->update([
            'automation_enabled' => true,
            'daily_start_equity' => 1000.00,
            'daily_realised_pnl' => -32.00,
            'daily_loss_date' => Carbon::now('Asia/Kolkata')->toDateString(),
        ]);

        $nowIst = Carbon::parse('2026-06-15 11:00:00', 'Asia/Kolkata');
        $close = $this->seedUptrendEndingAt($this->demoStock, '15m', 42, $nowIst, 88.0);
        $this->demoStock->update(['last_price' => $close]);

        app(AutomatedTradingService::class)->evaluateAndExecute($portfolioA->fresh(), $momentum, $this->demoStock, '15m', false, $nowIst);
        $this->assertTrue($portfolioA->fresh()->automation_paused);
        $this->assertTrue(LearningAlert::query()->where('user_id', $this->userA->id)->where('alert_type', 'FAILSAFE_AUTO_PAUSE')->exists());

        // Real trading kill switch permanently enforced across Artisan runner too.
        config(['trading.real_trading_enabled' => true]);
        $this->artisan('trading:run-automation --timeframe=15m')->assertFailed();
        config(['trading.real_trading_enabled' => false]);
    }

    public function test_scheduler_overlap_lock_and_queue_job_failure_logging_and_ui_routes(): void
    {
        $portfolioA = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $portfolioB = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userB);

        // Simulate pre-existing overlap lock held by another worker.
        $lock = Cache::lock('trading:lock:scanner_15m', 60);
        $this->assertTrue($lock->get());
        $this->artisan('trading:run-automation --timeframe=15m')->assertSuccessful();
        $this->assertNull(AutomationHeartbeat::query()->where('runner_key', 'scanner_15m')->first());
        $lock->release();

        // Queue job failed() handler persists structured error without throwing (including unknown/stale strategy IDs).
        $momentumStrategyId = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->value('id');
        $job = new RunAutomatedStrategyJob($portfolioA->id, (int) $momentumStrategyId, $this->demoStock->id, '15m', true, null, 'test-run');
        $job->failed(new RuntimeException('Simulated queue failure'));
        $this->assertDatabaseHas('automation_logs', [
            'portfolio_id' => $portfolioA->id,
            'strategy_id' => $momentumStrategyId,
            'decision' => 'ERROR',
            'error_message' => 'Queued strategy job failed: Simulated queue failure',
        ]);

        // Defensive check: deleted/missing strategy ID logs safely with null strategy_id instead of Error 1452 FK violation.
        $orphanJob = new RunAutomatedStrategyJob($portfolioA->id, 999999999, $this->demoStock->id, '15m', true, null, 'test-orphan-run');
        $orphanJob->failed(new RuntimeException('Orphan strategy failure'));
        $this->assertDatabaseHas('automation_logs', [
            'run_uuid' => 'test-orphan-run',
            'portfolio_id' => $portfolioA->id,
            'strategy_id' => null,
            'decision' => 'ERROR',
        ]);

        // Logs and /automation/status are strictly isolated per user; non-admin cannot inspect ?scope=all.
        AutomationLog::query()->create([
            'run_uuid' => 'user-b-secret',
            'portfolio_id' => $portfolioB->id,
            'user_id' => $this->userB->id,
            'decision' => 'BUY',
            'reason' => 'User B confidential log entry',
        ]);

        $this->actingAs($this->userA);
        $this->get('/dashboard')->assertOk()->assertSee('Agent Control Center');
        $this->get('/automation/status')->assertOk()->assertJsonStructure([
            'agent_status',
            'scheduler_status',
            'worker_status',
            'session',
            'metrics' => ['available_cash', 'aggregate_open_risk', 'risk_utilization_pct'],
        ]);
        $this->get('/automation/logs?scope=all')
            ->assertOk()
            ->assertDontSee('User B confidential log entry')
            ->assertSee('Queued strategy job failed');

        // Monitor positions job runs cleanly & records heartbeat.
        $this->artisan('trading:monitor-positions')->assertSuccessful();
        $this->assertSame('OK', AutomationHeartbeat::query()->where('runner_key', 'monitor')->value('status'));

        // Log pruning command clears aged logs safely.
        DB::table('automation_logs')->where('portfolio_id', $portfolioA->id)->update(['created_at' => Carbon::now()->subDays(45)]);
        $this->artisan('trading:prune-automation-logs --days=30')->assertSuccessful();
        $this->assertSame(0, AutomationLog::query()->where('portfolio_id', $portfolioA->id)->count());
    }

    public function test_phase_p1_migration_rollback_and_forward_compatibility_on_isolated_db(): void
    {
        $migration = require base_path('database/migrations/2026_01_04_000001_phase_p1_autonomous_trading_foundation.php');
        try {
            $migration->down();

            $this->assertFalse(Schema::hasTable('automation_logs'));
            $this->assertFalse(Schema::hasTable('automation_heartbeats'));
            $this->assertFalse(Schema::hasColumn('paper_portfolios', 'emergency_stop_active'));
            $this->assertFalse(Schema::hasColumn('user_strategy_settings', 'allowed_timeframes'));

            $migration->up();

            $this->assertTrue(Schema::hasTable('automation_logs'));
            $this->assertTrue(Schema::hasTable('automation_heartbeats'));
            $this->assertTrue(Schema::hasColumn('paper_portfolios', 'emergency_stop_active'));
            $this->assertTrue(Schema::hasColumn('user_strategy_settings', 'allowed_timeframes'));
        } finally {
            // DDL statements in MariaDB/MySQL cause an implicit COMMIT of RefreshDatabase's outer transaction.
            // Clean committed fixtures and mark state unmigrated so subsequent tests refresh cleanly on u223765582_sta_test.
            if (DB::connection()->getDriverName() !== 'sqlite') {
                Instrument::query()->whereIn('id', [
                    $this->demoStock->id,
                    $this->highPriceStock->id,
                    $this->realStock->id,
                ])->delete();
                User::query()->whereIn('id', [
                    $this->userA->id,
                    $this->userB->id,
                    $this->admin->id,
                ])->delete();
                TradingStrategy::query()->delete();
                RefreshDatabaseState::$migrated = false;
            }
        }
    }

    public function test_phase1_cross_timeframe_idempotency_includes_timeframe_and_prevents_collision(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $momentum = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();

        UserStrategySetting::query()->create([
            'user_id' => $this->userA->id,
            'strategy_id' => $momentum->id,
            'is_auto_enabled' => true,
        ]);

        $sameCandleTime = Carbon::parse('2026-06-15 15:30:00', 'Asia/Kolkata');
        Carbon::setTestNow($sameCandleTime);

        $close15m = $this->seedUptrendEndingAt($this->demoStock, '15m', 42, $sameCandleTime, 88.0);
        $this->seedUptrendEndingAt($this->demoStock, '1d', 42, $sameCandleTime, 88.0);
        $this->demoStock->update(['last_price' => $close15m]);

        $auto = app(AutomatedTradingService::class);
        $res15m = $auto->evaluateAndExecute($portfolio->fresh(), $momentum, $this->demoStock, '15m', false, $sameCandleTime);
        $this->assertSame('EXECUTED', $res15m['status']);

        $order15m = PaperOrder::query()->findOrFail($res15m['order_id']);
        $this->assertSame(
            sprintf('auto:%d:%d:%d:15m:20260615153000:BUY', $portfolio->id, $momentum->id, $this->demoStock->id),
            $order15m->idempotency_key
        );

        // Close the 15m position so 1d evaluation at the identical candle timestamp attempts a new BUY.
        app(AutomationControlService::class)->closeAllOpenPositions($portfolio->fresh());

        $res1d = $auto->evaluateAndExecute($portfolio->fresh(), $momentum, $this->demoStock, '1d', false, $sameCandleTime);
        $this->assertSame('EXECUTED', $res1d['status']);
        $this->assertNotSame($order15m->id, $res1d['order_id']);

        $order1d = PaperOrder::query()->findOrFail($res1d['order_id']);
        $this->assertSame(
            sprintf('auto:%d:%d:%d:1d:20260615153000:BUY', $portfolio->id, $momentum->id, $this->demoStock->id),
            $order1d->idempotency_key
        );

        // Re-running 1d on the exact same candle after closing prevents duplicate order via composite idempotency key.
        app(AutomationControlService::class)->closeAllOpenPositions($portfolio->fresh());
        $res1dRepeat = $auto->evaluateAndExecute($portfolio->fresh(), $momentum, $this->demoStock, '1d', false, $sameCandleTime);
        $this->assertSame('EXECUTED', $res1dRepeat['status']);
        $this->assertSame($order1d->id, $res1dRepeat['order_id']);
        $this->assertSame(2, PaperOrder::query()->where('portfolio_id', $portfolio->id)->where('side', 'BUY')->count());
    }

    public function test_phase1_queued_next_session_signals_respect_user_strategy_settings_and_style(): void
    {
        $portfolioA = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $portfolioB = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userB);

        $momentum = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        $this->demoStock->update(['last_price' => 92.00]);

        // User A disables automation in UserStrategySetting while User B enables and switches style to SWING.
        UserStrategySetting::query()->create([
            'user_id' => $this->userA->id,
            'strategy_id' => $momentum->id,
            'is_auto_enabled' => false,
        ]);
        UserStrategySetting::query()->create([
            'user_id' => $this->userB->id,
            'strategy_id' => $momentum->id,
            'is_auto_enabled' => true,
            'preferred_trading_style' => TradingStyle::Swing->value,
        ]);

        $portfolioA->update(['automation_enabled' => true]);
        $portfolioB->update(['automation_enabled' => true]);

        $sigDisabled = QueuedStrategySignal::query()->create([
            'portfolio_id' => $portfolioA->id,
            'user_id' => $this->userA->id,
            'strategy_id' => $momentum->id,
            'instrument_id' => $this->demoStock->id,
            'timeframe' => '1d',
            'action' => 'BUY',
            'signal_close_price' => 92.00,
            'stop_loss_price' => 89.00,
            'target_price' => 98.00,
            'signal_candle_time' => Carbon::parse('2026-06-15 15:30:00', 'Asia/Kolkata'),
            'expires_at' => Carbon::parse('2026-06-16 15:30:00', 'Asia/Kolkata'),
            'status' => 'QUEUED',
            'execution_mode' => 'DEMO',
            'data_source' => 'demo_simulated',
        ]);

        $sigCustomStyle = QueuedStrategySignal::query()->create([
            'portfolio_id' => $portfolioB->id,
            'user_id' => $this->userB->id,
            'strategy_id' => $momentum->id,
            'instrument_id' => $this->demoStock->id,
            'timeframe' => '1d',
            'action' => 'BUY',
            'signal_close_price' => 92.00,
            'stop_loss_price' => 89.00,
            'target_price' => 98.00,
            'signal_candle_time' => Carbon::parse('2026-06-15 15:30:00', 'Asia/Kolkata'),
            'expires_at' => Carbon::parse('2026-06-16 15:30:00', 'Asia/Kolkata'),
            'status' => 'QUEUED',
            'execution_mode' => 'DEMO',
            'data_source' => 'demo_simulated',
        ]);

        $nextOpen = Carbon::parse('2026-06-16 09:20:00', 'Asia/Kolkata');
        $auto = app(AutomatedTradingService::class);

        $resA = $auto->processQueuedNextSessionSignals($portfolioA->fresh(), $nextOpen);
        $this->assertSame(0, $resA['executed']);
        $this->assertSame(1, $resA['rejected']);
        $this->assertSame('REJECTED', $sigDisabled->fresh()->status);
        $this->assertSame(0, PaperOrder::query()->where('portfolio_id', $portfolioA->id)->count());

        $resB = $auto->processQueuedNextSessionSignals($portfolioB->fresh(), $nextOpen);
        $this->assertSame(1, $resB['executed']);
        $this->assertSame('EXECUTED', $sigCustomStyle->fresh()->status);

        $executedOrder = PaperOrder::query()->findOrFail($sigCustomStyle->fresh()->order_id);
        $this->assertSame(TradingStyle::Swing, $executedOrder->trading_style);
        $this->assertSame(
            TradingStyle::Swing,
            PaperPosition::query()->where('portfolio_id', $portfolioB->id)->firstOrFail()->trading_style
        );
    }

    public function test_phase1_historical_replay_isolates_execution_price_without_mutating_instruments(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $engine = app(ManualPaperTradingEngine::class);

        // Normal DEMO portfolios must strictly reject replay price overrides.
        try {
            $engine->placeOrder($portfolio->fresh(), [
                'instrument_id' => $this->demoStock->id,
                'side' => 'BUY',
                'order_type' => 'MARKET',
                'trading_style' => 'INTRADAY',
                'quantity' => 1,
                'stop_loss_price' => 89.00,
            ], 75.00);
            $this->fail('Expected non-replay portfolio to reject replay execution price override.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('HISTORICAL_REPLAY', $e->getMessage());
        }

        // Verify replay SL exit uses replay candle price (~86.50) without mutating shared instruments.last_price (92.00).
        $portfolio->update([
            'data_mode' => 'HISTORICAL_REPLAY',
            'replay_cursor_at' => Carbon::parse('2026-06-15 10:15:00', 'Asia/Kolkata'),
        ]);

        $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $this->demoStock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 1,
            'stop_loss_price' => 89.00,
            'target_price' => 98.00,
        ]);

        $barTime = Carbon::parse('2026-06-15 10:30:00', 'Asia/Kolkata');
        MarketCandle::query()->create([
            'instrument_id' => $this->demoStock->id,
            'timeframe' => '15m',
            'candle_time' => $barTime->format('Y-m-d H:i:s'),
            'open' => 86.50,
            'high' => 99.00,
            'low' => 86.00,
            'close' => 95.00,
            'volume' => 50000,
            'source' => 'csv_upload',
            'is_demo' => false,
        ]);

        $stats = app(AutomatedTradingService::class)
            ->monitorOpenPositionsAndLimitOrders($portfolio->fresh(), $barTime);

        $this->assertSame(1, $stats['stop_loss_exits']);
        $this->assertEqualsWithDelta(92.00, (float) $this->demoStock->fresh()->last_price, 0.0001);

        $trade = PaperTrade::query()->where('portfolio_id', $portfolio->id)->firstOrFail();
        $this->assertLessThan(87.00, (float) $trade->exit_price);
    }

    public function test_phase1_close_all_uses_live_market_quote_and_skips_when_quote_stale_or_missing(): void
    {
        $nowIst = Carbon::parse('2026-06-15 11:00:00', 'Asia/Kolkata');
        Carbon::setTestNow($nowIst);

        $livePortfolio = app(VirtualPortfolioService::class)->getOrCreateLiveMarketPaperPortfolio($this->admin);
        $realWatchStock = Instrument::query()->create([
            'symbol' => 'IOB',
            'exchange' => 'NSE',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|INE565A01014',
            'name' => 'Indian Overseas Bank',
            'series' => 'EQ',
            'last_price' => 55.00, // Deliberately distinct from MarketQuote to catch fallback bugs.
            'previous_close' => 54.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);

        $quote = MarketQuote::query()->create([
            'instrument_id' => $realWatchStock->id,
            'provider_code' => 'upstox',
            'data_source' => 'upstox',
            'last_price' => 95.00,
            'market_status' => 'OPEN',
            'freshness_status' => 'REALTIME',
            'exchange_timestamp' => $nowIst->copy()->utc()->subSeconds(5),
            'provider_timestamp' => $nowIst,
            'received_at' => $nowIst->copy()->utc(),
            'is_demo' => false,
        ]);

        app(ManualPaperTradingEngine::class)->placeOrder($livePortfolio->fresh(), [
            'instrument_id' => $realWatchStock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 1,
            'stop_loss_price' => 90.00,
            'target_price' => 105.00,
        ]);

        // Mark quote stale -> closeAllOpenPositions must skip without falling back to instrument->last_price (55.00).
        $quote->update([
            'freshness_status' => 'STALE',
            'received_at' => $nowIst->copy()->subMinutes(10),
        ]);

        $controlService = app(AutomationControlService::class);
        $staleRes = $controlService->closeAllOpenPositions($livePortfolio->fresh());
        $this->assertSame(0, $staleRes['closed_positions']);
        $this->assertSame(1, $staleRes['skipped_positions']);
        $this->assertSame(1, PaperPosition::query()->where('portfolio_id', $livePortfolio->id)->where('status', 'OPEN')->count());

        // Restore fresh REALTIME quote at ₹96.00 -> closeAllOpenPositions closes cleanly at ~₹96.00, NOT ₹55.00.
        $quote->update([
            'last_price' => 96.00,
            'freshness_status' => 'REALTIME',
            'received_at' => $nowIst->copy()->utc(),
        ]);

        $freshRes = $controlService->closeAllOpenPositions($livePortfolio->fresh());
        $this->assertSame(1, $freshRes['closed_positions']);
        $this->assertSame(0, $freshRes['skipped_positions']);

        $trade = PaperTrade::query()->where('portfolio_id', $livePortfolio->id)->firstOrFail();
        $this->assertGreaterThan(95.50, (float) $trade->exit_price);
    }

    public function test_phase1_provider_data_unavailable_alerts_respect_market_hours_and_deduplicate(): void
    {
        $openIst = Carbon::parse('2026-06-15 11:00:00', 'Asia/Kolkata');
        Carbon::setTestNow($openIst);

        $livePortfolio = app(VirtualPortfolioService::class)->getOrCreateLiveMarketPaperPortfolio($this->admin);
        $realWatchStock = Instrument::query()->create([
            'symbol' => 'UCOBANK',
            'exchange' => 'NSE',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|INE691A01018',
            'name' => 'UCO Bank',
            'series' => 'EQ',
            'last_price' => 50.00,
            'previous_close' => 49.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);

        $quote = MarketQuote::query()->create([
            'instrument_id' => $realWatchStock->id,
            'provider_code' => 'upstox',
            'data_source' => 'upstox',
            'last_price' => 90.00,
            'market_status' => 'OPEN',
            'freshness_status' => 'REALTIME',
            'exchange_timestamp' => $openIst->copy()->utc()->subSeconds(5),
            'provider_timestamp' => $openIst,
            'received_at' => $openIst->copy()->utc(),
            'is_demo' => false,
        ]);

        app(ManualPaperTradingEngine::class)->placeOrder($livePortfolio->fresh(), [
            'instrument_id' => $realWatchStock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'SWING',
            'quantity' => 1,
            'stop_loss_price' => 86.00,
            'target_price' => 98.00,
        ]);

        $quote->update([
            'freshness_status' => 'STALE',
            'received_at' => $openIst->copy()->subMinutes(10),
        ]);

        $auto = app(AutomatedTradingService::class);

        // Outside NSE session hours -> zero PROVIDER_DATA_UNAVAILABLE alerts created.
        $closedIst = Carbon::parse('2026-06-15 18:00:00', 'Asia/Kolkata');
        $auto->monitorOpenPositionsAndLimitOrders($livePortfolio->fresh(), $closedIst);
        $auto->monitorOpenPositionsAndLimitOrders($livePortfolio->fresh(), $closedIst);
        $this->assertSame(0, LearningAlert::query()->where('alert_type', 'PROVIDER_DATA_UNAVAILABLE')->count());

        // Repeated monitor ticks during open NSE market hours -> deduplicated to 1 unread alert.
        $auto->monitorOpenPositionsAndLimitOrders($livePortfolio->fresh(), $openIst);
        $auto->monitorOpenPositionsAndLimitOrders($livePortfolio->fresh(), $openIst->copy()->addMinute());
        $auto->monitorOpenPositionsAndLimitOrders($livePortfolio->fresh(), $openIst->copy()->addMinutes(2));

        $alerts = LearningAlert::query()
            ->where('user_id', $this->admin->id)
            ->where('alert_type', 'PROVIDER_DATA_UNAVAILABLE')
            ->get();
        $this->assertCount(1, $alerts);

        // When quote becomes healthy again -> resolves unread alert and creates 1 recovery alert (not repeated on next healthy ticks).
        $recoveryTime = $openIst->copy()->addMinutes(3);
        Carbon::setTestNow($recoveryTime);
        $quote->update([
            'last_price' => 91.50,
            'freshness_status' => 'REALTIME',
            'exchange_timestamp' => $recoveryTime->copy()->utc()->subSeconds(5),
            'received_at' => $recoveryTime->copy()->utc(),
        ]);

        $auto->monitorOpenPositionsAndLimitOrders($livePortfolio->fresh(), $recoveryTime);
        $auto->monitorOpenPositionsAndLimitOrders($livePortfolio->fresh(), $recoveryTime->copy()->addMinute());

        $this->assertTrue($alerts->first()->fresh()->is_read);
        $this->assertSame(1, LearningAlert::query()->where('user_id', $this->admin->id)->where('alert_type', 'PROVIDER_DATA_RECOVERED')->count());

        // Genuinely new outage incident after recovery raises a new PROVIDER_DATA_UNAVAILABLE alert cleanly.
        $secondOutage = $recoveryTime->copy()->addMinutes(10);
        Carbon::setTestNow($secondOutage);
        $quote->update([
            'freshness_status' => 'STALE',
            'received_at' => $secondOutage->copy()->subMinutes(5),
        ]);
        $auto->monitorOpenPositionsAndLimitOrders($livePortfolio->fresh(), $secondOutage);
        $this->assertSame(2, LearningAlert::query()->where('user_id', $this->admin->id)->where('alert_type', 'PROVIDER_DATA_UNAVAILABLE')->count());
    }

    public function test_phase1_queued_jobs_and_commands_enforce_automation_runner_environment_guard(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $momentum = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();

        $portfolio->update(['automation_enabled' => true, 'automation_paused' => false]);
        UserStrategySetting::query()->create([
            'user_id' => $this->userA->id,
            'strategy_id' => $momentum->id,
            'is_auto_enabled' => true,
        ]);

        $nowIst = Carbon::parse('2026-06-15 11:00:00', 'Asia/Kolkata');
        Carbon::setTestNow($nowIst);
        $lastClose = $this->seedUptrendEndingAt($this->demoStock, '15m', 42, $nowIst, 88.0);
        $this->demoStock->update(['last_price' => $lastClose]);

        config(['trading.automation.enabled_in_environment' => false]);

        try {
            // Direct or queued strategy job must exit silently without evaluating/executing orders.
            RunAutomatedStrategyJob::dispatchSync($portfolio->id, $momentum->id, $this->demoStock->id, '15m', true, $nowIst->toIso8601String(), 'env-guard-test');
            $this->assertSame(0, PaperOrder::query()->where('portfolio_id', $portfolio->id)->count());
            $this->assertSame(0, AutomationLog::query()->where('portfolio_id', $portfolio->id)->count());

            // Queued/manual position monitor job cannot bypass environment guard either.
            MonitorPaperPositionsJob::dispatchSync($portfolio->id, true, $nowIst->toIso8601String(), 'env-guard-monitor');

            // Monitor command records IDLE heartbeat without throwing or dispatching queued jobs.
            $this->artisan('trading:monitor-positions --queued')->assertSuccessful();
            $this->assertSame('IDLE', AutomationHeartbeat::query()->where('runner_key', 'monitor')->value('status'));
            $this->assertSame(0, DB::table('jobs')->count());

            // Explicit manual diagnostics remain functional while runner is disabled.
            $this->artisan('trading:diagnose-candles')->assertSuccessful();
            $this->artisan('trading:queue-diagnostic --sync-check')->assertSuccessful();
        } finally {
            config(['trading.automation.enabled_in_environment' => true]);
        }
    }

    public function test_phase1_portfolio_selector_is_deterministic_preserves_portfolios_and_isolates_orders(): void
    {
        $ps = app(VirtualPortfolioService::class);
        $demoPortfolio = $ps->getOrCreateDefaultPortfolio($this->admin);
        $otherUsersPortfolio = $ps->getOrCreateDefaultPortfolio($this->userA);

        $this->actingAs($this->admin);

        // Creating/switching to LIVE_MARKET_PAPER preserves DEMO portfolio as is_active=true.
        $this->post('/automation/live-paper-portfolio')->assertRedirect();
        $livePortfolio = $ps->getOrCreateLiveMarketPaperPortfolio($this->admin);

        $this->assertTrue($demoPortfolio->fresh()->is_active);
        $this->assertTrue($livePortfolio->fresh()->is_active);

        // Selected session portfolio is LIVE_MARKET_PAPER (#2); dashboard shows selector & isolated mode.
        $this->get('/dashboard')
            ->assertOk()
            ->assertSee('id="portfolioSelectorForm"', false)
            ->assertSee('Mode: LIVE_MARKET_PAPER');

        // Switching back to DEMO portfolio (#1) switches active dashboard/order context cleanly.
        $this->post('/automation/portfolio/select', ['portfolio_id' => $demoPortfolio->id])->assertRedirect();
        $this->get('/dashboard')
            ->assertOk()
            ->assertSee('Mode: DEMO');

        // Placing an order while DEMO (#1) is selected affects ONLY DEMO (#1), leaving LIVE_MARKET_PAPER (#2) untouched.
        $this->post('/paper-orders', [
            'instrument_id' => $this->demoStock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 1,
            'stop_loss_price' => 88.00,
            'target_price' => 98.00,
        ])->assertRedirect('/dashboard');

        $this->assertSame(1, PaperOrder::query()->where('portfolio_id', $demoPortfolio->id)->count());
        $this->assertSame(0, PaperOrder::query()->where('portfolio_id', $livePortfolio->id)->count());

        // Cross-user portfolio selection IDOR is strictly rejected with HTTP 403.
        $this->post('/automation/portfolio/select', ['portfolio_id' => $otherUsersPortfolio->id])
            ->assertForbidden();
    }

    public function test_phase1_2_environment_runner_guard_blocks_all_automated_execution_and_preserves_manual_and_readonly_flows(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $momentum = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();

        $portfolio->update(['automation_enabled' => true, 'automation_paused' => false]);
        UserStrategySetting::query()->create([
            'user_id' => $this->userA->id,
            'strategy_id' => $momentum->id,
            'is_auto_enabled' => true,
        ]);

        $nowIst = Carbon::parse('2026-06-15 11:00:00', 'Asia/Kolkata');
        Carbon::setTestNow($nowIst);
        $lastClose = $this->seedUptrendEndingAt($this->demoStock, '15m', 42, $nowIst, 88.0);
        $this->demoStock->update(['last_price' => $lastClose]);

        config(['trading.automation.enabled_in_environment' => false]);

        try {
            // 1. Web automation scan HTTP endpoints must return 403 Forbidden and create ZERO orders.
            $this->actingAs($this->userA)
                ->post('/automation/scan-now', ['timeframe' => '15m'])
                ->assertForbidden();

            $this->actingAs($this->userA)
                ->post('/strategies/run-automation', ['timeframe' => '15m'])
                ->assertForbidden();

            $this->assertSame(0, PaperOrder::query()->where('portfolio_id', $portfolio->id)->count());

            // 2. Service-level automated execution entry points must block cleanly with RUNNER_DISABLED.
            $auto = app(AutomatedTradingService::class);
            $evalRes = $auto->evaluateAndExecute($portfolio->fresh(), $momentum, $this->demoStock, '15m', true, $nowIst);
            $this->assertSame('BLOCKED', $evalRes['status']);
            $this->assertSame('RUNNER_DISABLED', $evalRes['rejection_code'] ?? null);

            $scanRes = $auto->scanPortfolio($portfolio->fresh(), '15m', true, $nowIst);
            $this->assertTrue((bool) ($scanRes['blocked'] ?? false));
            $this->assertSame('RUNNER_DISABLED', $scanRes['rejection_code'] ?? null);
            $this->assertSame(0, $scanRes['evaluated']);
            $this->assertSame(0, $scanRes['executed']);

            $queuedRes = $auto->processQueuedNextSessionSignals($portfolio->fresh(), $nowIst);
            $this->assertSame(['executed' => 0, 'expired' => 0, 'rejected' => 0], $queuedRes);

            $monRes = $auto->monitorOpenPositionsAndLimitOrders($portfolio->fresh(), $nowIst);
            $this->assertSame(0, $monRes['stop_loss_exits']);
            $this->assertSame(0, $monRes['target_exits']);
            $this->assertSame(0, $monRes['limit_fills']);

            $sqOffRes = $auto->squareOffIntradayPositions($portfolio->fresh(), $nowIst);
            $this->assertSame(['closed' => 0, 'unresolved' => 0, 'cancelled_entries' => 0], $sqOffRes);

            $this->assertSame(0, PaperOrder::query()->where('portfolio_id', $portfolio->id)->count());

            // 3. Permitted read-only scanner diagnostics and backtesting continue working with 0 paper orders.
            $this->actingAs($this->admin)
                ->post('/settings/integrations/test-scanner', ['timeframe' => '15m'])
                ->assertRedirect()
                ->assertSessionHasNoErrors();

            $this->actingAs($this->userA)
                ->post('/backtests/run', [
                    'strategy_id' => $momentum->id,
                    'instrument_id' => $this->demoStock->id,
                    'timeframe' => '15m',
                ])
                ->assertRedirect()
                ->assertSessionHasNoErrors();

            $this->assertSame(0, PaperOrder::query()->where('portfolio_id', $portfolio->id)->count());

            // 4. Separate manual paper trading workflow remains permitted and strictly paper-only.
            $this->actingAs($this->userA)
                ->post('/paper-orders', [
                    'instrument_id' => $this->demoStock->id,
                    'side' => 'BUY',
                    'order_type' => 'MARKET',
                    'trading_style' => 'INTRADAY',
                    'quantity' => 1,
                    'stop_loss_price' => round($lastClose - 2.0, 2),
                    'target_price' => round($lastClose + 4.0, 2),
                ])
                ->assertRedirect('/dashboard')
                ->assertSessionHasNoErrors();

            $manualOrder = PaperOrder::query()->where('portfolio_id', $portfolio->id)->firstOrFail();
            $this->assertSame('PAPER', $manualOrder->execution_mode);
            $this->assertTrue((bool) config('trading.paper_only'));
            $this->assertFalse((bool) config('trading.real_trading_enabled'));
        } finally {
            config(['trading.automation.enabled_in_environment' => true]);
        }
    }

    private function seedUptrendEndingAt(
        Instrument $instrument,
        string $timeframe,
        int $bars,
        Carbon $endTimeIst,
        float $startPrice,
    ): float {
        $price = $startPrice;
        $stepMinutes = $timeframe === '1d' ? 1440 : 15;
        $startTime = $endTimeIst->copy()->subMinutes(($bars - 1) * $stepMinutes);

        for ($i = 0; $i < $bars; $i++) {
            if ($i < 16) {
                $price -= ($i % 3 === 0) ? -0.2 : 0.6;
            } else {
                $price += ($i % 2 === 0) ? 1.1 : -0.6;
            }

            $close = round($price, 2);
            MarketCandle::query()->create([
                'instrument_id' => $instrument->id,
                'timeframe' => $timeframe,
                'candle_time' => $startTime->copy()->addMinutes($i * $stepMinutes)->format('Y-m-d H:i:s'),
                'open' => round($close - 0.3, 2),
                'high' => round($close + 0.6, 2),
                'low' => round($close - 0.6, 2),
                'close' => $close,
                'volume' => 15000 + ($i * 100),
                'source' => 'demo_simulated',
                'is_demo' => true,
            ]);
        }

        return round($price, 2);
    }
}
