<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PositionStatus;
use App\Jobs\InvestigateCompletedTradeJob;
use App\Jobs\RunAutomatedStrategyJob;
use App\Models\AutomationHeartbeat;
use App\Models\AutomationLog;
use App\Models\Instrument;
use App\Models\LearningAlert;
use App\Models\MarketCandle;
use App\Models\PaperOrder;
use App\Models\PaperPosition;
use App\Models\PaperTrade;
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
use Illuminate\Support\Facades\Schema;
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

        $this->assertSame('Asia/Kolkata', $monitor->timezone);
        $this->assertTrue($monitor->withoutOverlapping);
        $this->assertSame('* * * * *', $monitor->expression);

        $this->assertSame('Asia/Kolkata', $scanner15->timezone);
        $this->assertTrue($scanner15->withoutOverlapping);
        $this->assertSame('*/15 * * * *', $scanner15->expression);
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
