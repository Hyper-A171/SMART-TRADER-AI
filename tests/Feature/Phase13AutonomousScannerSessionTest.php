<?php

namespace Tests\Feature;

use App\Enums\OrderSide;
use App\Enums\OrderType;
use App\Enums\TradingStyle;
use App\Jobs\MonitorPaperPositionsJob;
use App\Jobs\RunAutomatedStrategyJob;
use App\Models\AutomationLog;
use App\Models\Instrument;
use App\Models\LearningAlert;
use App\Models\MarketCandle;
use App\Models\MarketDataProviderConnection;
use App\Models\MarketDataQualityLog;
use App\Models\MarketPrediction;
use App\Models\PaperOrder;
use App\Models\PaperPortfolio;
use App\Models\PaperTrade;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Models\UserDemoQuote;
use App\Models\UserStrategySetting;
use App\Services\Learning\MarketPredictionService;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class Phase13AutonomousScannerSessionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private PaperPortfolio $demoPortfolio;

    private PaperPortfolio $livePortfolio;

    private Instrument $demoStockA;

    private Instrument $demoStockB;

    private Instrument $liveStock;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->seed(TradingStrategySeeder::class);

        config([
            'trading.paper_only' => true,
            'trading.real_trading_enabled' => false,
            'trading.automation.enabled_in_environment' => true,
            'trading.learning.predictive.enabled' => true,
            'trading.learning.predictive.shadow_mode' => true,
            'trading.nse_calendar.enforce_market_hours' => true,
            'trading.nse_calendar.calendar_unavailable' => false,
        ]);

        $this->admin = User::factory()->admin()->create();
        $portfolioService = app(VirtualPortfolioService::class);
        $this->demoPortfolio = $portfolioService->getOrCreateDefaultPortfolio($this->admin);
        $this->livePortfolio = $portfolioService->getOrCreateLiveMarketPaperPortfolio($this->admin);

        $this->demoPortfolio->update(['automation_enabled' => true, 'automation_paused' => false]);
        $this->livePortfolio->update(['automation_enabled' => true, 'automation_paused' => false]);

        $this->demoStockA = Instrument::query()->create([
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'name' => 'NHPC Limited (DEMO)',
            'series' => 'EQ',
            'last_price' => 88.00,
            'previous_close' => 87.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
            'data_source' => 'demo_simulated',
            'price_updated_at' => now(),
        ]);

        $this->demoStockB = Instrument::query()->create([
            'symbol' => 'SJVN',
            'exchange' => 'NSE',
            'name' => 'SJVN Limited (DEMO)',
            'series' => 'EQ',
            'last_price' => 94.00,
            'previous_close' => 93.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
            'data_source' => 'demo_simulated',
            'price_updated_at' => now(),
        ]);

        $this->liveStock = Instrument::query()->create([
            'symbol' => 'IOB',
            'exchange' => 'NSE',
            'name' => 'Indian Overseas Bank',
            'series' => 'EQ',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|INE565A01014',
            'last_price' => 55.00,
            'previous_close' => 54.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
            'data_source' => 'upstox',
            'price_updated_at' => now(),
        ]);

        foreach (TradingStrategy::query()->where('status', 'ACTIVE')->where('is_experimental', false)->get() as $strategy) {
            UserStrategySetting::query()->create([
                'user_id' => $this->admin->id,
                'strategy_id' => $strategy->id,
                'is_auto_enabled' => true,
            ]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_exchange_calendar_classifies_midnight_pre_open_open_close_weekends_holidays_special_and_unavailable(): void
    {
        $calendar = app(ExchangeCalendarService::class);

        // Midnight (01:03 AM IST on Friday)
        $midnight = Carbon::parse('2026-12-18 01:03:00', 'Asia/Kolkata');
        $midnightDetails = $calendar->sessionDetails($midnight);
        $this->assertSame('MARKET_CLOSED', $midnightDetails['status']);
        $this->assertSame('OVERNIGHT_CLOSED', $midnightDetails['session_phase']);
        $this->assertFalse($midnightDetails['is_open']);
        $this->assertFalse($midnightDetails['is_pre_open']);
        $this->assertTrue($midnightDetails['is_session_available']);
        $this->assertStringContainsString('2026-12-18 09:15:00', $midnightDetails['next_open_at']);

        // Pre-Open (09:05 AM IST on Friday)
        $preOpen = Carbon::parse('2026-12-18 09:05:00', 'Asia/Kolkata');
        $preOpenDetails = $calendar->sessionDetails($preOpen);
        $this->assertSame('PRE_OPEN', $preOpenDetails['status']);
        $this->assertSame('PRE_OPEN', $preOpenDetails['session_phase']);
        $this->assertFalse($preOpenDetails['is_open']);
        $this->assertTrue($preOpenDetails['is_pre_open']);
        $this->assertFalse($preOpenDetails['allow_new_intraday']);
        $this->assertStringContainsString('2026-12-18 09:15:00', $preOpenDetails['next_open_at']);

        // Normal Market Open (10:30 AM IST)
        $open = Carbon::parse('2026-12-18 10:30:00', 'Asia/Kolkata');
        $openDetails = $calendar->sessionDetails($open);
        $this->assertSame('OPEN', $openDetails['status']);
        $this->assertTrue($openDetails['is_open']);
        $this->assertFalse($openDetails['is_pre_open']);
        $this->assertTrue($openDetails['allow_new_intraday']);

        // Market Close (15:30:00 IST)
        $close = Carbon::parse('2026-12-18 15:30:00', 'Asia/Kolkata');
        $closeDetails = $calendar->sessionDetails($close);
        $this->assertSame('MARKET_CLOSED', $closeDetails['status']);
        $this->assertSame('POST_CLOSE', $closeDetails['session_phase']);
        $this->assertFalse($closeDetails['is_open']);
        $this->assertStringContainsString('2026-12-21 09:15:00', $closeDetails['next_open_at']);

        // Weekend (Saturday 11:00 IST)
        $weekend = Carbon::parse('2026-12-19 11:00:00', 'Asia/Kolkata');
        $weekendDetails = $calendar->sessionDetails($weekend);
        $this->assertSame('MARKET_CLOSED', $weekendDetails['status']);
        $this->assertSame('WEEKEND', $weekendDetails['session_phase']);
        $this->assertTrue($weekendDetails['is_weekend']);
        $this->assertFalse($weekendDetails['is_open']);
        $this->assertStringContainsString('2026-12-21 09:15:00', $weekendDetails['next_open_at']);

        // Exchange Holiday (2026-12-25 Christmas Friday -> skips weekend to Monday 2026-12-28)
        $holiday = Carbon::parse('2026-12-25 11:00:00', 'Asia/Kolkata');
        $holidayDetails = $calendar->sessionDetails($holiday);
        $this->assertSame('MARKET_CLOSED', $holidayDetails['status']);
        $this->assertSame('HOLIDAY', $holidayDetails['session_phase']);
        $this->assertTrue($holidayDetails['is_holiday']);
        $this->assertFalse($holidayDetails['is_open']);
        $this->assertStringContainsString('2026-12-28 09:15:00', $holidayDetails['next_open_at']);

        // Special Trading Session (Sunday Muhurat Trading 18:00-19:00 IST)
        config([
            'trading.nse_calendar.exceptional_sessions' => [
                '2026-11-08' => [
                    'label' => 'Diwali Muhurat Trading',
                    'pre_open' => '17:45',
                    'open' => '18:00',
                    'close' => '19:00',
                    'no_new_entry' => '18:45',
                    'square_off' => '18:50',
                ],
            ],
        ]);
        $specialPre = $calendar->sessionDetails(Carbon::parse('2026-11-08 17:50:00', 'Asia/Kolkata'));
        $this->assertSame('PRE_OPEN', $specialPre['status']);
        $this->assertTrue($specialPre['is_pre_open']);
        $this->assertFalse($specialPre['is_open']);

        $specialOpen = $calendar->sessionDetails(Carbon::parse('2026-11-08 18:15:00', 'Asia/Kolkata'));
        $this->assertSame('OPEN', $specialOpen['status']);
        $this->assertTrue($specialOpen['is_open']);
        $this->assertTrue($specialOpen['is_exceptional_session']);

        $specialClosed = $calendar->sessionDetails(Carbon::parse('2026-11-08 19:05:00', 'Asia/Kolkata'));
        $this->assertSame('MARKET_CLOSED', $specialClosed['status']);
        $this->assertFalse($specialClosed['is_open']);

        // Unavailable market session information -> fail safe
        config(['trading.nse_calendar.calendar_unavailable' => true]);
        $unavailable = $calendar->sessionDetails($open);
        $this->assertSame('SESSION_UNAVAILABLE', $unavailable['status']);
        $this->assertFalse($unavailable['is_open']);
        $this->assertFalse($unavailable['is_session_available']);

        config([
            'trading.nse_calendar.calendar_unavailable' => false,
            'trading.nse_calendar.open_time' => 'invalid-time',
        ]);
        $malformed = $calendar->sessionDetails($open);
        $this->assertSame('SESSION_UNAVAILABLE', $malformed['status']);
        $this->assertFalse($malformed['is_open']);
        $this->assertFalse($malformed['is_session_available']);
    }

    public function test_midnight_scanner_skips_loops_zero_symbol_logs_deduplicates_writes_and_preserves_history(): void
    {
        config(['queue.default' => 'database']);

        // Seed a prior historical log that must remain untouched.
        $historical = AutomationLog::query()->create([
            'run_uuid' => 'hist-001',
            'portfolio_id' => $this->demoPortfolio->id,
            'user_id' => $this->admin->id,
            'strategy_id' => TradingStrategy::query()->value('id'),
            'instrument_id' => $this->demoStockA->id,
            'execution_mode' => 'DEMO',
            'timeframe' => '15m',
            'decision' => 'BUY',
            'reason' => 'Historical executed trade audit',
        ]);

        // Simulate 5 consecutive 15m cron ticks starting at 01:03 AM IST.
        $midnight = Carbon::parse('2026-12-18 01:03:00', 'Asia/Kolkata');
        $totalQueryCount = 0;

        for ($tick = 0; $tick < 5; $tick++) {
            Carbon::setTestNow($midnight->copy()->addMinutes($tick * 15));
            DB::flushQueryLog();
            DB::enableQueryLog();
            Artisan::call('trading:run-automation', ['--timeframe' => '15m', '--queued' => true]);
            $totalQueryCount += count(DB::getQueryLog());
            DB::disableQueryLog();
        }

        // Zero queued strategy jobs dispatched outside market hours.
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%RunAutomatedStrategyJob%')->count());

        // Zero unauthorized orders and zero symbol-wise or strategy-wise MARKET_CLOSED logs.
        $this->assertSame(0, PaperOrder::query()->count());
        $this->assertSame(
            0,
            AutomationLog::query()
                ->where('rejection_code', 'MARKET_CLOSED')
                ->where(function ($q): void {
                    $q->whereNotNull('instrument_id')->orWhereNotNull('strategy_id');
                })
                ->count()
        );

        // Strictly 1 consolidated MARKET_CLOSED log per portfolio across all 5 ticks (2 total, not 5 * 2 * 3 * 3 = 90).
        $consolidatedDemo = AutomationLog::query()
            ->where('portfolio_id', $this->demoPortfolio->id)
            ->where('rejection_code', 'MARKET_CLOSED')
            ->get();
        $consolidatedLive = AutomationLog::query()
            ->where('portfolio_id', $this->livePortfolio->id)
            ->where('rejection_code', 'MARKET_CLOSED')
            ->get();

        $this->assertCount(1, $consolidatedDemo);
        $this->assertCount(1, $consolidatedLive);
        $this->assertSame('DEMO', $consolidatedDemo->first()->execution_mode);
        $this->assertSame('LIVE_MARKET_PAPER', $consolidatedLive->first()->execution_mode);
        $this->assertNull($consolidatedDemo->first()->instrument_id);
        $this->assertNull($consolidatedDemo->first()->strategy_id);
        $this->assertNotEmpty($consolidatedDemo->first()->indicators_json['session_context']['next_open_at'] ?? null);

        // Historical log preserved untouched.
        $this->assertNotNull(AutomationLog::query()->find($historical->id));

        // Zero external market data API calls made.
        Http::assertNothingSent();
        $this->assertGreaterThan(0, $totalQueryCount);
    }

    public function test_pre_open_weekend_holiday_and_unavailable_session_block_entries_and_skip_loops(): void
    {
        $auto = app(AutomatedTradingService::class);

        $scenarios = [
            ['2026-12-18 09:05:00', 'PRE_OPEN', false],
            ['2026-12-19 11:00:00', 'MARKET_CLOSED', false],
            ['2026-12-25 11:00:00', 'MARKET_CLOSED', false],
            ['2026-12-18 11:00:00', 'SESSION_UNAVAILABLE', true],
        ];

        foreach ($scenarios as [$timeStr, $expectedCode, $unavailable]) {
            config(['trading.nse_calendar.calendar_unavailable' => $unavailable]);
            $at = Carbon::parse($timeStr, 'Asia/Kolkata');
            Carbon::setTestNow($at);

            $res = $auto->scanPortfolio($this->demoPortfolio->fresh(), '15m', true, $at);
            $this->assertTrue((bool) ($res['skipped'] ?? false));
            $this->assertSame(0, $res['evaluated']);
            $this->assertSame(0, $res['executed']);
            $this->assertSame($expectedCode, $res['rejection_code']);
        }

        config(['trading.nse_calendar.calendar_unavailable' => false]);
        $this->assertSame(0, PaperOrder::query()->count());
        $this->assertSame(
            0,
            AutomationLog::query()->whereNotNull('instrument_id')->count()
        );
    }

    public function test_automatic_resumption_on_open_and_special_session_without_duplicate_execution(): void
    {
        // Seed strong uptrend candles on DEMO stock A so momentum BUY triggers when market opens.
        $openTick = Carbon::parse('2026-12-18 09:17:00', 'Asia/Kolkata');
        $lastClose = $this->seedUptrendEndingAt($this->demoStockA, '15m', 42, $openTick, 88.0);
        $this->demoStockA->update(['last_price' => $lastClose]);

        // Restrict to EMA_RSI_MOMENTUM and NHPC to assert deterministic single execution.
        $momentum = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        UserStrategySetting::query()
            ->where('user_id', $this->admin->id)
            ->where('strategy_id', '!=', $momentum->id)
            ->update(['is_auto_enabled' => false]);
        UserStrategySetting::query()
            ->where('user_id', $this->admin->id)
            ->where('strategy_id', $momentum->id)
            ->update(['allowed_instrument_ids' => [$this->demoStockA->id]]);

        // 1. Midnight (01:03 IST) -> blocked, 0 orders, 1 consolidated MARKET_CLOSED log.
        Carbon::setTestNow(Carbon::parse('2026-12-18 01:03:00', 'Asia/Kolkata'));
        Artisan::call('trading:run-automation', ['--timeframe' => '15m', '--portfolio' => $this->demoPortfolio->id]);
        $this->assertSame(0, PaperOrder::query()->where('portfolio_id', $this->demoPortfolio->id)->count());

        // 2. Pre-Open (09:05 IST) -> blocked, 0 orders, 1 consolidated PRE_OPEN log.
        Carbon::setTestNow(Carbon::parse('2026-12-18 09:05:00', 'Asia/Kolkata'));
        Artisan::call('trading:run-automation', ['--timeframe' => '15m', '--portfolio' => $this->demoPortfolio->id]);
        $this->assertSame(0, PaperOrder::query()->where('portfolio_id', $this->demoPortfolio->id)->count());

        // Simulate scheduler restart / cache flush before open.
        Cache::flush();

        // 3. Automatic resumption at 09:17 IST (Market Open) -> executes exactly 1 BUY order.
        Carbon::setTestNow($openTick);
        Artisan::call('trading:run-automation', ['--timeframe' => '15m', '--portfolio' => $this->demoPortfolio->id]);
        $this->assertSame(1, PaperOrder::query()->where('portfolio_id', $this->demoPortfolio->id)->where('side', 'BUY')->count());

        // 4. Repeat scan on same candle -> zero duplicate executions.
        Carbon::setTestNow($openTick->copy()->addMinute());
        Artisan::call('trading:run-automation', ['--timeframe' => '15m', '--portfolio' => $this->demoPortfolio->id]);
        $this->assertSame(1, PaperOrder::query()->where('portfolio_id', $this->demoPortfolio->id)->where('side', 'BUY')->count());

        // 5. Special session (Sunday 2026-11-08 18:15 IST Muhurat) -> resumes cleanly for special session, stops at 19:05 IST.
        config([
            'trading.nse_calendar.exceptional_sessions' => [
                '2026-11-08' => [
                    'label' => 'Diwali Muhurat Trading',
                    'pre_open' => '17:45',
                    'open' => '18:00',
                    'close' => '19:00',
                    'no_new_entry' => '18:45',
                    'square_off' => '18:50',
                ],
            ],
        ]);
        $specialTime = Carbon::parse('2026-11-08 18:15:00', 'Asia/Kolkata');
        $specialClose = $this->seedUptrendEndingAt($this->demoStockB, '15m', 42, $specialTime, 90.0);
        $this->demoStockB->update(['last_price' => $specialClose]);
        UserStrategySetting::query()
            ->where('user_id', $this->admin->id)
            ->where('strategy_id', $momentum->id)
            ->update(['allowed_instrument_ids' => [$this->demoStockB->id]]);

        Carbon::setTestNow($specialTime);
        Artisan::call('trading:run-automation', ['--timeframe' => '15m', '--portfolio' => $this->demoPortfolio->id]);
        $this->assertSame(2, PaperOrder::query()->where('portfolio_id', $this->demoPortfolio->id)->where('side', 'BUY')->count());

        Carbon::setTestNow(Carbon::parse('2026-11-08 19:05:00', 'Asia/Kolkata'));
        $afterSpecial = app(AutomatedTradingService::class)->scanPortfolio($this->demoPortfolio->fresh(), '15m', true, Carbon::now('Asia/Kolkata'));
        $this->assertTrue((bool) ($afterSpecial['skipped'] ?? false));
        $this->assertSame('MARKET_CLOSED', $afterSpecial['rejection_code']);
    }

    public function test_concurrent_strategy_jobs_deduplicate_closed_session_logs_and_prevent_duplicate_orders(): void
    {
        $momentum = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();

        // Closed hours concurrent jobs -> strictly 1 consolidated log row, 0 symbol rows, 0 orders.
        Carbon::setTestNow(Carbon::parse('2026-12-18 01:03:00', 'Asia/Kolkata'));
        for ($i = 0; $i < 4; $i++) {
            app()->call([
                new RunAutomatedStrategyJob($this->demoPortfolio->id, $momentum->id, $this->demoStockA->id, '15m', true, null, 'concurrent-closed-'.$i),
                'handle',
            ]);
        }
        $this->assertSame(1, AutomationLog::query()->where('portfolio_id', $this->demoPortfolio->id)->where('rejection_code', 'MARKET_CLOSED')->count());
        $this->assertSame(0, PaperOrder::query()->where('portfolio_id', $this->demoPortfolio->id)->count());

        // Open hours concurrent jobs for identical candle -> strictly 1 order (no duplicate execution).
        $openTime = Carbon::parse('2026-12-18 11:00:00', 'Asia/Kolkata');
        Carbon::setTestNow($openTime);
        $lastClose = $this->seedUptrendEndingAt($this->demoStockA, '15m', 42, $openTime, 88.0);
        $this->demoStockA->update(['last_price' => $lastClose]);

        for ($i = 0; $i < 3; $i++) {
            app()->call([
                new RunAutomatedStrategyJob($this->demoPortfolio->id, $momentum->id, $this->demoStockA->id, '15m', true, $openTime->toIso8601String(), 'concurrent-open-'.$i),
                'handle',
            ]);
        }

        $this->assertSame(1, PaperOrder::query()->where('portfolio_id', $this->demoPortfolio->id)->where('side', 'BUY')->count());
    }

    public function test_sync_market_data_skips_redundant_api_calls_when_closed_while_preserving_initial_backfill(): void
    {
        config(['trading.market_data.auto_sync_enabled' => true]);

        MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox',
            'display_name' => 'Upstox Analytics',
            'auth_mode' => 'analytics_token',
            'is_enabled' => true,
            'connection_status' => 'CONNECTED',
            'encrypted_credentials_json' => ['analytics_token' => 'test-analytics-token'],
            'token_expires_at' => Carbon::now()->addDays(200),
            'owner_user_id' => $this->admin->id,
        ]);

        // Unmapped stock only matters during open market quote sync, not closed hours.
        $newStock = Instrument::query()->create([
            'symbol' => 'ONGC',
            'exchange' => 'NSE',
            'name' => 'ONGC Ltd',
            'series' => 'EQ',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|INE213A01029',
            'last_price' => 240.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);

        // Seed 40 completed 15m candles on liveStock for 2026-12-17 (latest completed session before 2026-12-18 01:03 IST).
        $sessionStart = Carbon::parse('2026-12-17 09:15:00', 'Asia/Kolkata');
        for ($i = 0; $i < 40; $i++) {
            $t = $sessionStart->copy()->addMinutes($i * 15);
            MarketCandle::query()->create([
                'instrument_id' => $this->liveStock->id,
                'timeframe' => '15m',
                'candle_time' => $t->format('Y-m-d H:i:s'),
                'candle_end_time' => $t->copy()->addMinutes(15)->format('Y-m-d H:i:s'),
                'open' => 55.0,
                'high' => 56.0,
                'low' => 54.5,
                'close' => 55.5,
                'volume' => 10000,
                'source' => 'upstox',
                'is_demo' => false,
                'is_completed' => true,
                'quality_status' => 'VALID',
            ]);
        }

        // newStock has < 35 candles so it still gets its required initial historical backfill.
        $fakeCandles = [];
        for ($i = 0; $i < 40; $i++) {
            $t = $sessionStart->copy()->addMinutes($i * 15);
            $fakeCandles[] = [$t->toIso8601String(), 240.0, 241.0, 239.0, 240.5, 15000, 0];
        }

        Http::fake([
            'https://api.upstox.com/*' => Http::response(['status' => 'success', 'data' => ['candles' => $fakeCandles]], 200),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-18 01:03:00', 'Asia/Kolkata'));

        // Quote sync skips completely when market is closed (0 HTTP calls, 0 quality logs).
        Artisan::call('trading:sync-market-data', ['--mode' => 'quotes']);
        Http::assertNothingSent();
        $this->assertSame(0, MarketDataQualityLog::query()->count());

        // First 15m candle sync skips liveStock (0 API calls for liveStock), backfills only newStock.
        Artisan::call('trading:sync-market-data', ['--mode' => 'candles', '--timeframe' => '15m']);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), rawurlencode('NSE_EQ|INE565A01014')));
        Http::assertSent(fn ($request): bool => str_contains($request->url(), rawurlencode('NSE_EQ|INE213A01029')));
        $callsAfterFirstSync = count(Http::recorded());
        $this->assertGreaterThan(0, $callsAfterFirstSync);
        $this->assertSame(40, MarketCandle::query()->where('instrument_id', $newStock->id)->where('is_demo', false)->count());

        // Second 15m candle sync in same closed window makes 0 additional HTTP calls!
        Artisan::call('trading:sync-market-data', ['--mode' => 'candles', '--timeframe' => '15m']);
        Http::assertSentCount($callsAfterFirstSync);
    }

    public function test_background_intelligence_position_monitoring_and_ui_logs_remain_intact_outside_hours(): void
    {
        // 1. Verify scheduled background intelligence tasks remain registered in Laravel Schedule.
        $eventNames = collect(app(Schedule::class)->events())
            ->map(fn ($e): string => (string) ($e->description ?? $e->command ?? ''))
            ->implode(' | ');
        $this->assertStringContainsString('paper-learning-review', $eventNames);
        $this->assertStringContainsString('predictive-outcome-resolution', $eventNames);

        // 2. Position monitoring on DEMO continues protecting SL outside NSE hours.
        Carbon::setTestNow(Carbon::parse('2026-12-18 01:03:00', 'Asia/Kolkata'));
        app(ManualPaperTradingEngine::class)->placeOrder($this->demoPortfolio->fresh(), [
            'instrument_id' => $this->demoStockA->id,
            'side' => OrderSide::Buy->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 1,
            'stop_loss_price' => 85.00,
            'target_price' => 95.00,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        // Breach SL on DEMO quote and run MonitorPaperPositionsJob at 01:03 IST.
        UserDemoQuote::query()->updateOrCreate(
            ['user_id' => $this->admin->id, 'instrument_id' => $this->demoStockA->id],
            ['demo_price' => 84.00]
        );
        app()->call([new MonitorPaperPositionsJob($this->demoPortfolio->id), 'handle']);
        $this->assertSame(1, PaperTrade::query()->where('portfolio_id', $this->demoPortfolio->id)->where('exit_reason', 'STOP_LOSS')->count());

        // 3. Predictive outcome resolution still works outside market hours.
        $momentum = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        $predAnchor = Carbon::parse('2026-12-17 14:30:00', 'Asia/Kolkata');
        MarketCandle::query()->create([
            'instrument_id' => $this->demoStockB->id,
            'timeframe' => '15m',
            'candle_time' => '2026-12-17 14:45:00',
            'open' => 94.0,
            'high' => 99.0,
            'low' => 93.8,
            'close' => 98.5,
            'volume' => 25000,
            'source' => 'demo_simulated',
            'is_demo' => true,
            'is_completed' => true,
        ]);

        MarketPrediction::query()->create([
            'prediction_uuid' => 'phase13-pred-01',
            'user_id' => $this->admin->id,
            'portfolio_id' => $this->demoPortfolio->id,
            'strategy_id' => $momentum->id,
            'instrument_id' => $this->demoStockB->id,
            'data_mode' => 'DEMO',
            'timeframe' => '15m',
            'horizon_code' => '15m',
            'horizon_bars' => 1,
            'market_regime' => 'TRENDING',
            'predicted_action' => 'BUY',
            'direction_label' => 'BULLISH',
            'prob_bullish' => 0.65,
            'prob_bearish' => 0.20,
            'prob_sideways' => 0.15,
            'prob_target_before_sl' => 0.62,
            'entry_reference_price' => 94.0,
            'stop_loss_price' => 91.0,
            'target_price' => 98.0,
            'expected_move_pct' => 2.5,
            'expected_win_amount' => 4.0,
            'expected_loss_amount' => 3.0,
            'estimated_trading_costs' => 0.2,
            'expected_value_amount' => 1.14,
            'calibrated_confidence' => 0.64,
            'uncertainty_score' => 0.22,
            'is_shadow_mode' => true,
            'predicted_at' => $predAnchor->copy()->utc(),
            'predicted_candle_time' => $predAnchor->copy()->utc(),
            'evaluate_after_at' => $predAnchor->copy()->addMinutes(15)->utc(),
            'status' => 'PENDING',
        ]);

        $resolved = app(MarketPredictionService::class)->resolvePendingPredictions(Carbon::now('UTC'));
        $this->assertSame(1, $resolved['resolved']);

        // 4. Consolidated session log & next scheduled session render cleanly in UI & status JSON.
        Artisan::call('trading:run-automation', ['--timeframe' => '15m', '--portfolio' => $this->demoPortfolio->id]);
        $this->actingAs($this->admin);
        $this->get('/automation/logs?portfolio_id='.$this->demoPortfolio->id)
            ->assertOk()
            ->assertSee('Next Scheduled Trading Session')
            ->assertSee('SESSION_GATE')
            ->assertSee('MARKET_CLOSED');

        $this->get('/dashboard?portfolio_id='.$this->demoPortfolio->id)
            ->assertOk()
            ->assertSee('Next Session:');

        $this->getJson('/automation/status?portfolio_id='.$this->demoPortfolio->id)
            ->assertOk()
            ->assertJsonPath('agent_status', 'MARKET_CLOSED')
            ->assertJsonStructure(['next_session_at', 'next_session_display', 'next_eligible_scan_at']);

        // Zero spurious provider unavailable alerts outside market hours.
        $this->assertSame(0, LearningAlert::query()->where('alert_type', 'PROVIDER_DATA_UNAVAILABLE')->count());
    }

    private function seedUptrendEndingAt(
        Instrument $instrument,
        string $timeframe,
        int $bars,
        Carbon $endIst,
        float $startPrice,
    ): float {
        $stepMinutes = $timeframe === '1d' ? 1440 : 15;
        $cursor = $endIst->copy()->subMinutes(($bars - 1) * $stepMinutes);
        $price = $startPrice;

        for ($i = 0; $i < $bars; $i++) {
            if ($i < 16) {
                $price -= ($i % 3 === 0) ? -0.2 : 0.6;
            } else {
                $price += ($i % 2 === 0) ? 1.1 : -0.6;
            }

            $close = round($price, 2);

            MarketCandle::query()->updateOrCreate(
                [
                    'instrument_id' => $instrument->id,
                    'timeframe' => $timeframe,
                    'candle_time' => $cursor->format('Y-m-d H:i:s'),
                    'is_demo' => true,
                ],
                [
                    'open' => round($close - 0.3, 2),
                    'high' => round($close + 0.6, 2),
                    'low' => round($close - 0.6, 2),
                    'close' => $close,
                    'volume' => 15000 + ($i * 100),
                    'source' => 'demo_simulated',
                    'is_completed' => true,
                ]
            );

            $cursor->addMinutes($stepMinutes);
        }

        return round($price, 2);
    }
}
