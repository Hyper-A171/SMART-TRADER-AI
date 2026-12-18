<?php

namespace Tests\Feature;

use App\Jobs\BackfillWatchlistCandlesJob;
use App\Jobs\QueueHealthDiagnosticJob;
use App\Models\AutomationHeartbeat;
use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\MarketDataProviderConnection;
use App\Models\MarketQuote;
use App\Models\PaperOrder;
use App\Models\PaperPosition;
use App\Models\User;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\MarketData\MarketDataIngestionService;
use App\Services\MarketData\MarketDataService;
use App\Services\Trading\ProductionReadinessService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PhaseP25FinalVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        $admin = User::factory()->create(['email' => 'owner@example.com']);
        $admin->forceFill(['is_admin' => true])->save();

        return $admin;
    }

    private function createGenuineCandles(
        Instrument $instrument,
        string $timeframe,
        int $count,
        Carbon $endIst,
        bool $completed = true,
        ?string $provider = 'upstox',
    ): void {
        $prevClose = 240.0;
        for ($i = $count; $i >= 1; $i--) {
            $barOpen = $timeframe === '1d'
                ? $endIst->copy()->subDays($i)->setTime(0, 0, 0)
                : $endIst->copy()->subMinutes($i * 15);
            $barEnd = $timeframe === '1d'
                ? $barOpen->copy()->setTime(15, 30, 0)
                : $barOpen->copy()->addMinutes(15);

            $close = round($prevClose + (sin($i * 0.4) * 1.5) + 0.15, 2);
            MarketCandle::query()->create([
                'instrument_id' => $instrument->id,
                'timeframe' => $timeframe,
                'candle_time' => $barOpen->format('Y-m-d H:i:s'),
                'candle_end_time' => $barEnd->format('Y-m-d H:i:s'),
                'open' => $prevClose,
                'high' => round(max($prevClose, $close) + 1.1, 2),
                'low' => round(min($prevClose, $close) - 0.9, 2),
                'close' => $close,
                'volume' => 150000 + ($i * 100),
                'source' => 'upstox',
                'provider' => $provider,
                'is_demo' => false,
                'is_completed' => $completed,
                'quality_status' => $completed ? 'VALID' : 'INCOMPLETE',
                'ingested_at' => Carbon::now(),
            ]);
            $prevClose = $close;
        }
    }

    public function test_diagnostic_and_safe_repair_commands_preserve_demo_and_unfinished_candles(): void
    {
        $inst = Instrument::query()->create([
            'symbol' => 'BANKBARODA',
            'exchange' => 'NSE',
            'name' => 'Bank of Baroda',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|INE028A01039',
            'last_price' => 250.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
            'data_source' => 'demo',
        ]);

        // 40 historical completed genuine bars + 1 past uncompleted bar with empty provider metadata + 1 synthetic demo bar
        $past = Carbon::now('Asia/Kolkata')->subDays(2)->setTime(14, 0, 0);
        $this->createGenuineCandles($inst, '15m', 40, $past, true, null);

        $futureUnfinished = Carbon::now('Asia/Kolkata')->addHours(2);
        MarketCandle::query()->create([
            'instrument_id' => $inst->id,
            'timeframe' => '15m',
            'candle_time' => $futureUnfinished->format('Y-m-d H:i:s'),
            'candle_end_time' => $futureUnfinished->copy()->addMinutes(15)->format('Y-m-d H:i:s'),
            'open' => 250,
            'high' => 251,
            'low' => 249,
            'close' => 250.5,
            'volume' => 1000,
            'source' => 'upstox',
            'provider' => 'upstox',
            'is_demo' => false,
            'is_completed' => false,
            'quality_status' => 'INCOMPLETE',
        ]);

        MarketCandle::query()->create([
            'instrument_id' => $inst->id,
            'timeframe' => '15m',
            'candle_time' => $past->copy()->subDays(5)->format('Y-m-d H:i:s'),
            'open' => 240,
            'high' => 242,
            'low' => 239,
            'close' => 241,
            'volume' => 5000,
            'source' => 'demo_simulated',
            'provider' => null,
            'is_demo' => true,
            'is_completed' => true,
            'quality_status' => 'VALID',
        ]);

        // Diagnostic command is read-only and outputs clean JSON
        $exitCode = Artisan::call('trading:diagnose-candles', ['--symbol' => 'BANKBARODA', '--json' => true]);
        $this->assertSame(0, $exitCode);
        $diagJson = json_decode(Artisan::output(), true);
        $this->assertIsArray($diagJson);
        $this->assertGreaterThanOrEqual(2, count($diagJson['grouped_candles']));

        // Dry-run does not modify database
        Artisan::call('trading:repair-candles', ['--dry-run' => true]);
        $this->assertSame(40, MarketCandle::query()->where('is_demo', false)->whereNull('provider')->count());

        // Live repair normalizes null provider on past genuine candles without touching demo rows or future incomplete bars
        Artisan::call('trading:repair-candles');
        $this->assertSame(0, MarketCandle::query()->where('is_demo', false)->whereNull('provider')->count());
        $this->assertFalse(
            (bool) MarketCandle::query()->where('candle_time', $futureUnfinished->format('Y-m-d H:i:s'))->value('is_completed')
        );
        $this->assertSame(1, MarketCandle::query()->where('is_demo', true)->whereNull('provider')->count());
    }

    public function test_historical_candle_timestamp_and_calendar_completion_edge_cases(): void
    {
        $calendar = app(ExchangeCalendarService::class);
        $tz = 'Asia/Kolkata';

        // Yesterday's completed daily candle during today's open market (Friday 11 Dec 2026 11:00 IST -> yesterday 10 Dec 2026)
        $todayOpen = Carbon::create(2026, 12, 11, 11, 0, 0, $tz);
        $yesterdayDailyOpen = Carbon::create(2026, 12, 10, 0, 0, 0, $tz);
        $yesterdayDailyEnd = Carbon::create(2026, 12, 10, 15, 30, 0, $tz);
        $this->assertTrue($calendar->isCandleCompleted($yesterdayDailyOpen, '1d', $todayOpen, $yesterdayDailyEnd, false));
        $this->assertTrue($calendar->isCandleCompleted($yesterdayDailyOpen, '1d', $todayOpen, null, false));

        // Today's incomplete daily candle before 15:40 IST post-close delay
        $todayDailyOpen = Carbon::create(2026, 12, 11, 0, 0, 0, $tz);
        $todayDailyEnd = Carbon::create(2026, 12, 11, 15, 30, 0, $tz);
        $this->assertFalse($calendar->isCandleCompleted($todayDailyOpen, '1d', $todayOpen, $todayDailyEnd, false));
        $this->assertFalse($calendar->isCandleCompleted($todayDailyOpen, '1d', $todayOpen, null, false));

        // After 15:40 IST post-close delay -> daily bar completed
        $afterPostClose = Carbon::create(2026, 12, 11, 15, 42, 0, $tz);
        $this->assertTrue($calendar->isCandleCompleted($todayDailyOpen, '1d', $afterPostClose, $todayDailyEnd, false));

        // 15m completed bar vs forming bar at 14:21:37 IST
        $asOf = Carbon::create(2026, 12, 11, 14, 21, 37, $tz);
        $completed15mOpen = Carbon::create(2026, 12, 11, 14, 0, 0, $tz);
        $completed15mEnd = Carbon::create(2026, 12, 11, 14, 15, 0, $tz);
        $forming15mOpen = Carbon::create(2026, 12, 11, 14, 15, 0, $tz);
        $forming15mEnd = Carbon::create(2026, 12, 11, 14, 30, 0, $tz);
        $this->assertTrue($calendar->isCandleCompleted($completed15mOpen, '15m', $asOf, $completed15mEnd, false));
        $this->assertFalse($calendar->isCandleCompleted($forming15mOpen, '15m', $asOf, $forming15mEnd, false));

        // Weekend and NSE exchange holiday checks
        $saturday = Carbon::create(2026, 12, 12, 11, 0, 0, $tz);
        $republicDay = Carbon::create(2026, 1, 26, 11, 0, 0, $tz);
        $this->assertFalse($calendar->isMarketOpen($saturday));
        $this->assertFalse($calendar->isMarketOpen($republicDay));
        $this->assertFalse($calendar->isDailySessionCompleted($saturday));
        $this->assertFalse($calendar->isDailySessionCompleted($republicDay));

        // UTC instant -> IST conversion matches same exchange moment
        $utcInstant = Carbon::create(2026, 12, 11, 8, 51, 37, 'UTC'); // 14:21:37 IST
        $this->assertTrue($calendar->isCandleCompleted($completed15mOpen, '15m', $utcInstant, $completed15mEnd, false));
        $this->assertFalse($calendar->isCandleCompleted($forming15mOpen, '15m', $utcInstant, $forming15mEnd, false));
    }

    public function test_instrument_sync_streams_gzip_to_temp_storage_under_128mb_memory_limit(): void
    {
        $priorLimit = ini_get('memory_limit');
        ini_set('memory_limit', '128M');

        try {
            $admin = $this->createAdmin();
            Instrument::query()->create([
                'symbol' => 'BANKBARODA',
                'exchange' => 'NSE',
                'name' => 'Bank of Baroda',
                'last_price' => 250.00,
                'is_watchlist' => true,
                'is_active' => true,
                'is_demo_data' => true,
            ]);
            Instrument::query()->create([
                'symbol' => 'SBIN',
                'exchange' => 'NSE',
                'name' => 'State Bank of India',
                'last_price' => 810.00,
                'is_watchlist' => true,
                'is_active' => true,
                'is_demo_data' => true,
            ]);

            // Construct a realistic >8,000-record mixed NSE_FO / BSE_EQ / NSE_EQ gzip stream
            $chunks = ['['];
            $chunks[] = json_encode(['segment' => 'NSE_EQ', 'instrument_type' => 'EQ', 'trading_symbol' => 'BANKBARODA', 'name' => 'Bank of Baroda', 'instrument_key' => 'NSE_EQ|INE028A01039', 'isin' => 'INE028A01039', 'tick_size' => 5, 'lot_size' => 1]);
            $chunks[] = ','.json_encode(['segment' => 'NSE_EQ', 'instrument_type' => 'EQ', 'trading_symbol' => 'SBIN', 'name' => 'State Bank of India', 'instrument_key' => 'NSE_EQ|INE062A01020', 'isin' => 'INE062A01020', 'tick_size' => 5, 'lot_size' => 1]);
            for ($i = 0; $i < 8000; $i++) {
                $seg = $i % 3 === 0 ? 'NSE_FO' : ($i % 3 === 1 ? 'BSE_EQ' : 'NSE_EQ');
                $type = $seg === 'NSE_FO' ? 'FUT' : 'EQ';
                $chunks[] = ','.json_encode([
                    'segment' => $seg,
                    'instrument_type' => $type,
                    'tick_size' => 1,
                    'trading_symbol' => 'TESTSYM'.$i,
                    'name' => 'Synthetic Instrument Name '.$i,
                    'instrument_key' => $seg.'|INE000A'.$i,
                ]);
            }
            $chunks[] = ']';
            $gzipped = gzencode(implode('', $chunks));
            unset($chunks);

            $conn = MarketDataProviderConnection::query()->create([
                'provider_code' => 'upstox',
                'display_name' => 'Upstox',
                'auth_mode' => 'analytics_token',
                'is_enabled' => true,
                'connection_status' => 'CONNECTED',
                'encrypted_credentials_json' => ['analytics_token' => 'header.payload.sig'],
                'token_expires_at' => Carbon::now()->addDays(300),
                'owner_user_id' => $admin->id,
            ]);

            Http::fake([
                'https://assets.upstox.com/*' => Http::response($gzipped, 200, ['Content-Type' => 'application/gzip']),
            ]);

            $run = app(MarketDataIngestionService::class)->syncInstrumentMaster($conn, $admin, true);

            $this->assertSame('OK', $run->status);
            $this->assertGreaterThan(2600, $run->records_fetched);
            $this->assertSame(0.05, (float) Instrument::query()->where('symbol', 'BANKBARODA')->value('tick_size'));
            $stock = Instrument::query()->where('symbol', 'BANKBARODA')->firstOrFail();
            $stock->update(['tick_size' => 5.0, 'tick_history' => null]);
            $this->artisan('trading:verify-ticks')->assertFailed();
            $this->assertSame(5.0, (float) $stock->refresh()->tick_size);
            $this->artisan('trading:verify-ticks --apply')->assertSuccessful();
            $this->assertSame(0.05, $stock->refresh()->executionTickSize());
            $this->artisan('trading:verify-ticks')->assertSuccessful();
            $this->assertCount(1, $stock->refresh()->tick_history);
            $this->assertSame(2, $run->records_upserted);
            $this->assertSame('NSE_EQ|INE028A01039', Instrument::query()->where('symbol', 'BANKBARODA')->value('provider_instrument_id'));
            $this->assertSame('NSE_EQ|INE062A01020', Instrument::query()->where('symbol', 'SBIN')->value('provider_instrument_id'));
            $this->assertLessThan(128 * 1024 * 1024, (int) ($run->summary_json['peak_memory_bytes'] ?? 0));
        } finally {
            ini_set('memory_limit', (string) $priorLimit);
        }
    }

    public function test_production_readiness_per_instrument_history_and_queue_worker_health(): void
    {
        $this->seed(TradingStrategySeeder::class);
        $admin = $this->createAdmin();
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($admin);

        MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox',
            'display_name' => 'Upstox Analytics Token',
            'auth_mode' => 'analytics_token',
            'is_enabled' => true,
            'connection_status' => 'CONNECTED',
            'encrypted_credentials_json' => ['analytics_token' => 'tok.tok.tok'],
            'token_expires_at' => Carbon::now('Asia/Kolkata')->addDays(300),
            'owner_user_id' => $admin->id,
        ]);

        $inst1 = Instrument::query()->create([
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'name' => 'NHPC Ltd',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|INE848E01016',
            'last_price' => 85.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);
        $inst2 = Instrument::query()->create([
            'symbol' => 'BANKBARODA',
            'exchange' => 'NSE',
            'name' => 'Bank of Baroda',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|INE028A01039',
            'last_price' => 250.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        $yesterday = Carbon::now('Asia/Kolkata')->subDay()->setTime(14, 0, 0);
        // Only BANKBARODA has 15m and 1d genuine bars; NHPC has 0 (alphabetically first!)
        $this->createGenuineCandles($inst2, '15m', 45, $yesterday);
        $this->createGenuineCandles($inst2, '1d', 45, $yesterday);

        MarketQuote::query()->create([
            'instrument_id' => $inst2->id,
            'provider_code' => 'upstox',
            'data_source' => 'upstox',
            'last_price' => 250.5,
            'freshness_status' => 'REALTIME',
            'is_demo' => false,
            'received_at' => Carbon::now(),
        ]);

        $readiness = app(ProductionReadinessService::class)->evaluate($portfolio);
        $checks = collect($readiness['checks'])->keyBy('key');

        // Must report PARTIAL (1/2 ready), NEVER "Only 0 completed non-demo candle(s) stored"
        $this->assertSame('PARTIAL', $checks['indicator_history']['status']);
        $this->assertStringContainsString('BANKBARODA', $checks['indicator_history']['detail']);
        $this->assertStringNotContainsString('Only 0 completed', $checks['indicator_history']['detail']);

        // Queue Worker Health MUST NOT falsely pass when zero worker job ever completed
        $this->assertSame('ACTION_REQUIRED', $checks['queue_worker']['status']);

        // Run QueueHealthDiagnosticJob + finish NHPC genuine history -> history + queue_worker PASS
        QueueHealthDiagnosticJob::dispatchSync('diag-test-123', Carbon::now()->toIso8601String(), 'phpunit');
        $this->createGenuineCandles($inst1, '15m', 40, $yesterday);
        $this->createGenuineCandles($inst1, '1d', 40, $yesterday);

        $readiness2 = app(ProductionReadinessService::class)->evaluate($portfolio);
        $checks2 = collect($readiness2['checks'])->keyBy('key');

        $this->assertSame('PASS', $checks2['indicator_history']['status']);
        $this->assertSame('PASS', $checks2['queue_worker']['status']);
        // Owner activation MUST remain intentionally ACTION_REQUIRED when runner=false
        $this->assertSame('ACTION_REQUIRED', $checks2['owner_activation']['status']);
    }

    public function test_token_expiry_utc_ist_consistency_no_0th_ist_bug_and_jwt_exp_parsing(): void
    {
        $admin = $this->createAdmin();

        // Build synthetic harmless non-live JWT with known exp for 2027-12-10 18:00:00 IST
        $expectedExp = Carbon::create(2027, 12, 10, 18, 0, 0, 'Asia/Kolkata');
        $header = rtrim(strtr(base64_encode(json_encode(['typ' => 'JWT', 'alg' => 'HS256'])), '+/', '-_'), '=');
        $payload = rtrim(strtr(base64_encode(json_encode(['sub' => 'TEST', 'exp' => $expectedExp->timestamp])), '+/', '-_'), '=');
        $fakeJwt = $header.'.'.$payload.'.fakesig';

        $this->actingAs($admin)->post('/market-data/connections/save', [
            'provider_code' => 'upstox',
            'auth_mode' => 'analytics_token',
            'analytics_token' => $fakeJwt,
            'is_enabled' => '1',
        ])->assertRedirect();

        $conn = MarketDataProviderConnection::query()->where('provider_code', 'upstox')->firstOrFail();
        $this->assertSame('2027-12-10', $conn->token_expires_at->timezone('Asia/Kolkata')->format('Y-m-d'));

        // Explicit user-entered expiry date stays exact in Asia/Kolkata without +1 day drift
        $this->actingAs($admin)->post('/market-data/connections/save', [
            'provider_code' => 'upstox',
            'auth_mode' => 'analytics_token',
            'token_expires_at' => '2027-12-10',
            'is_enabled' => '1',
        ])->assertRedirect();

        $conn->refresh();
        $this->assertSame('2027-12-10', $conn->token_expires_at->timezone('Asia/Kolkata')->format('Y-m-d'));

        $response = $this->actingAs($admin)->get('/settings/integrations');
        $response->assertOk();
        $response->assertDontSee('0thIST');
        $response->assertDontSee('1thIST');
        $response->assertDontSee($fakeJwt);
    }

    public function test_admin_security_cli_provisioning_and_owner_only_chart_p3_and_dry_run_scanner(): void
    {
        $this->seed(TradingStrategySeeder::class);
        $admin = $this->createAdmin();
        $normalUser = User::factory()->create(['email' => 'trader@example.com']);
        $this->assertFalse($normalUser->isAdmin());

        // Ordinary user cannot access admin endpoints
        $this->actingAs($normalUser)->get('/settings/integrations')->assertStatus(403);
        $this->actingAs($normalUser)->post('/settings/integrations/queue-diagnostic')->assertStatus(403);
        $this->actingAs($normalUser)->post('/market-data/connections/backfill-all', ['timeframe' => '15m'])->assertStatus(403);

        // CLI admin provisioning grants and revokes explicitly without hardcoded passwords
        $exitGrant = Artisan::call('trading:provision-admin', ['email' => 'trader@example.com']);
        $this->assertSame(0, $exitGrant);
        $this->assertTrue($normalUser->fresh()->isAdmin());

        $exitRevoke = Artisan::call('trading:provision-admin', ['email' => 'trader@example.com', '--revoke' => true]);
        $this->assertSame(0, $exitRevoke);
        $this->assertFalse($normalUser->fresh()->isAdmin());

        // Owner views genuine Upstox candles on chart & P3 while non-owner stays isolated to demo
        $inst = Instrument::query()->create([
            'symbol' => 'BANKBARODA',
            'exchange' => 'NSE',
            'name' => 'Bank of Baroda',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|INE028A01039',
            'last_price' => 255.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);
        $yesterday = Carbon::now('Asia/Kolkata')->subDay()->setTime(14, 0, 0);
        $this->createGenuineCandles($inst, '15m', 50, $yesterday);
        $this->createGenuineCandles($inst, '1d', 50, $yesterday);

        // Also store demo bars alongside genuine bars to prove authorized owner doesn't mix demo into genuine chart
        app(MarketDataService::class)->seedDemoCandles($inst, '1d', 40);

        $ownerChart = $this->actingAs($admin)->getJson('/market-data/candles?instrument_id='.$inst->id.'&timeframe=1d');
        $ownerChart->assertOk()->assertJsonPath('is_demo_candles', false);

        $ownerP3 = $this->actingAs($admin)->getJson('/intelligence/snapshot?instrument_id='.$inst->id.'&timeframe=1d');
        $ownerP3->assertOk()->assertJsonPath('ok', true)->assertJsonPath('meta.is_demo', false);

        $userChart = $this->actingAs($normalUser)->getJson('/market-data/candles?instrument_id='.$inst->id.'&timeframe=1d');
        $userChart->assertOk()->assertJsonPath('is_demo_candles', true);

        // Safe internal dry-run scanner evaluates genuine candles and creates ZERO orders/positions
        $this->actingAs($admin)->post('/settings/integrations/test-scanner', ['timeframe' => '15m'])->assertRedirect();
        $this->assertSame(0, PaperOrder::query()->count());
        $this->assertSame(0, PaperPosition::query()->count());
        $this->assertStringContainsString('0 orders created', (string) Cache::get('integrations:last_scanner_test'));
    }

    public function test_auto_sync_runs_with_automation_runner_disabled_and_batch_backfill_job_updates_progress(): void
    {
        config()->set('trading.market_data.auto_sync_enabled', true);
        config()->set('trading.automation.enabled_in_environment', false);

        $admin = $this->createAdmin();
        MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox',
            'display_name' => 'Upstox',
            'auth_mode' => 'analytics_token',
            'is_enabled' => true,
            'connection_status' => 'CONNECTED',
            'encrypted_credentials_json' => ['analytics_token' => 'tok.tok.tok'],
            'token_expires_at' => Carbon::now()->addDays(300),
            'owner_user_id' => $admin->id,
        ]);

        $inst = Instrument::query()->create([
            'symbol' => 'BANKBARODA',
            'exchange' => 'NSE',
            'name' => 'Bank of Baroda',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|INE028A01039',
            'last_price' => 250.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        // Fake Upstox historical candle payload with 40 completed bars
        $candles = [];
        $base = Carbon::create(2026, 12, 1, 9, 15, 0, 'Asia/Kolkata');
        for ($i = 0; $i < 40; $i++) {
            $t = $base->copy()->addMinutes($i * 15);
            $c = 250.0 + ($i * 0.2);
            $candles[] = [$t->toIso8601String(), $c - 0.1, $c + 0.5, $c - 0.4, $c, 12000 + $i, 0];
        }
        Http::fake([
            'https://api.upstox.com/*' => Http::response(['status' => 'success', 'data' => ['candles' => $candles]], 200),
        ]);

        // Run auto-sync with TRADING_AUTOMATION_RUNNER_ENABLED=false -> must sync & record heartbeat!
        $code = Artisan::call('trading:sync-market-data', ['--mode' => 'candles', '--timeframe' => '15m']);
        $this->assertSame(0, $code);
        $this->assertSame(40, MarketCandle::query()->where('instrument_id', $inst->id)->where('is_demo', false)->count());
        $this->assertNotNull(AutomationHeartbeat::query()->where('runner_key', 'market_data_sync')->first()?->last_finished_at);

        // Batch job updates progress cache cleanly
        $batchId = 'batch-test-01';
        Cache::put('integrations:backfill_batch_latest', [
            'batch_id' => $batchId,
            'status' => 'QUEUED',
            'timeframe' => '15m',
            'lookback_days' => 30,
            'total_instruments' => 1,
            'completed_instruments' => 0,
            'candles_upserted' => 0,
            'candles_rejected' => 0,
            'failed_instruments' => [],
        ], now()->addHour());

        BackfillWatchlistCandlesJob::dispatchSync($inst->id, '15m', 30, $batchId, $admin->id);
        $state = Cache::get('integrations:backfill_batch_latest');
        $this->assertSame('COMPLETED', $state['status']);
        $this->assertSame(1, $state['completed_instruments']);
        $this->assertGreaterThan(0, $state['candles_upserted']);
    }
}
