<?php

namespace Tests\Feature;

use App\Enums\OrderSide;
use App\Enums\OrderType;
use App\Enums\TradingStyle;
use App\Models\AutomationHeartbeat;
use App\Models\Instrument;
use App\Models\LearningAlert;
use App\Models\MarketCandle;
use App\Models\MarketDataProviderConnection;
use App\Models\MarketQuote;
use App\Models\PaperOrder;
use App\Models\PaperTrade;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Services\MarketData\MarketDataProviderManager;
use App\Services\MarketData\MarketDataService;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\AutomationControlService;
use App\Services\Trading\DecimalMath;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\ProductionReadinessService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PhaseP25FreeFirstTest extends TestCase
{
    use RefreshDatabase;

    private User $ownerAdmin;

    private User $otherUser;

    private Instrument $instrument;

    private Instrument $demoInstrument;

    private TradingStrategy $strategy;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'trading.paper_only' => true,
            'trading.real_trading_enabled' => false,
            'trading.market_data.access_mode' => 'OWNER_ONLY',
            'trading.market_data.upstox.use_v3_endpoints' => true,
            'trading.webhook.enabled' => false,
            'trading.webhook.shadow_mode' => true,
        ]);

        $this->ownerAdmin = User::factory()->admin()->create(['email' => 'owner@smarttrader.local']);
        $this->otherUser = User::factory()->create(['email' => 'other@smarttrader.local']);

        $this->instrument = Instrument::query()->create([
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|INE848E01016',
            'name' => 'NHPC Ltd',
            'isin' => 'INE848E01016',
            'lot_size' => 1,
            'tick_size' => 0.05,
            'last_price' => 87.50,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
            'data_source' => 'upstox',
        ]);

        $this->demoInstrument = Instrument::query()->create([
            'symbol' => 'SBIN',
            'exchange' => 'NSE',
            'name' => 'State Bank of India (DEMO)',
            'lot_size' => 1,
            'tick_size' => 0.05,
            'last_price' => 785.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
            'data_source' => 'demo',
        ]);

        $this->strategy = TradingStrategy::query()->create([
            'name' => 'EMA 9/21 + RSI Momentum',
            'code' => 'EMA_RSI_MOMENTUM',
            'trading_style' => TradingStyle::Intraday->value,
            'status' => 'ACTIVE',
            'is_auto_enabled' => true,
            'is_experimental' => false,
            'version' => 'v2',
            'parameters' => [
                'ema_fast' => 9,
                'ema_slow' => 21,
                'rsi_period' => 14,
                'rsi_min' => 50.0,
                'rsi_max' => 75.0,
                'atr_sl_multiplier' => 1.5,
                'reward_ratio' => 2.0,
            ],
        ]);
    }

    public function test_analytics_token_save_encryption_preservation_replacement_and_wizard_rendering(): void
    {
        // Admin loads /settings/integrations and sees 13-step wizard and Readiness Gate
        $this->actingAs($this->ownerAdmin)
            ->get('/settings/integrations')
            ->assertOk()
            ->assertSee('Beginner-Friendly Analytics Token Setup Wizard (13 Steps)')
            ->assertSee('TradingView External Webhooks (Optional)')
            ->assertSee('OPTIONAL / NOT REQUIRED');

        // Non-admin receives 403
        $this->actingAs($this->otherUser)
            ->get('/settings/integrations')
            ->assertStatus(403);

        // Save Analytics Token WITHOUT client_id/client_secret/OAuth redirect URI
        $rawToken = 'upstox-analytics-secret-1yr-token-abc';
        $this->actingAs($this->ownerAdmin)
            ->post('/market-data/connections/save', [
                'provider_code' => 'upstox',
                'auth_mode' => 'analytics_token',
                'analytics_token' => $rawToken,
                'is_enabled' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $conn = MarketDataProviderConnection::query()->where('provider_code', 'upstox')->firstOrFail();
        $this->assertSame('analytics_token', $conn->auth_mode);
        $this->assertSame($this->ownerAdmin->id, $conn->owner_user_id);
        $this->assertTrue($conn->isConnectedAndUsable());
        $this->assertFalse($conn->isTokenExpired());
        // 1-year default expiry
        $this->assertGreaterThan(360, (int) Carbon::now()->diffInDays($conn->token_expires_at, false));

        // Stored DB column is encrypted ciphertext (does NOT contain plaintext token)
        $rawColumnValue = (string) DB::table('market_data_provider_connections')->where('id', $conn->id)->value('encrypted_credentials_json');
        $this->assertStringNotContainsString($rawToken, $rawColumnValue);

        // Saving another token WITHOUT replace_token checkbox MUST NOT overwrite existing valid token
        $this->actingAs($this->ownerAdmin)
            ->post('/market-data/connections/save', [
                'provider_code' => 'upstox',
                'auth_mode' => 'analytics_token',
                'analytics_token' => 'attempted-silent-overwrite-token',
                'is_enabled' => '1',
            ])
            ->assertSessionHasErrors('analytics_token');

        $conn->refresh();
        $this->assertSame($rawToken, $conn->encrypted_credentials_json['analytics_token']);

        // Explicit replace_token=1 updates token cleanly
        $replacementToken = 'upstox-analytics-replaced-token-xyz';
        $this->actingAs($this->ownerAdmin)
            ->post('/market-data/connections/save', [
                'provider_code' => 'upstox',
                'auth_mode' => 'analytics_token',
                'analytics_token' => $replacementToken,
                'replace_token' => '1',
                'is_enabled' => '1',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame($replacementToken, $conn->fresh()->encrypted_credentials_json['analytics_token']);

        // Rendered integration HTML & JSON health must NEVER expose stored token
        $page = $this->actingAs($this->ownerAdmin)->get('/settings/integrations')->assertOk();
        $page->assertDontSee($rawToken);
        $page->assertDontSee($replacementToken);
    }

    public function test_analytics_token_uses_read_only_market_status_and_v3_endpoints_without_static_ip(): void
    {
        $nowIst = Carbon::now('Asia/Kolkata');
        $histBar = $nowIst->copy()->subDays(1)->setTime(9, 15, 0)->format('Y-m-d\TH:i:s+05:30');
        $intraBar = $nowIst->copy()->setTime(9, 15, 0)->format('Y-m-d\TH:i:s+05:30');

        Http::fake([
            'https://api.upstox.com/v2/market/status/NSE' => Http::response([
                'status' => 'success',
                'data' => ['exchange' => 'NSE', 'status' => 'NORMAL_OPEN'],
            ], 200),
            'https://api.upstox.com/v3/historical-candle/intraday/*' => Http::response([
                'status' => 'success',
                'data' => [
                    'candles' => [
                        [$intraBar, 87.5, 88.4, 87.2, 88.1, 45000, 0],
                    ],
                ],
            ], 200),
            'https://api.upstox.com/v3/historical-candle/*' => Http::response([
                'status' => 'success',
                'data' => [
                    'candles' => [
                        [$histBar, 86.0, 87.8, 85.9, 87.5, 90000, 0],
                    ],
                ],
            ], 200),
            'https://api.upstox.com/v3/market-quote/ltp*' => Http::response([
                'status' => 'success',
                'data' => [
                    'NSE_EQ:NHPC' => ['last_price' => 88.25, 'ltq' => 10, 'volume' => 120000],
                ],
            ], 200),
            'https://api.upstox.com/v2/market/holidays' => Http::response([
                'status' => 'success',
                'data' => [['date' => '2026-12-25', 'description' => 'Christmas']],
            ], 200),
            'https://api.upstox.com/v2/market/timings/*' => Http::response([
                'status' => 'success',
                'data' => [['exchange' => 'NSE', 'start_time' => '09:15', 'end_time' => '15:30']],
            ], 200),
        ]);

        $conn = MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox',
            'display_name' => 'Upstox Analytics Token',
            'auth_mode' => 'analytics_token',
            'connection_status' => 'CONNECTED',
            'encrypted_credentials_json' => ['analytics_token' => 'mock-1yr-analytics-token'],
            'token_expires_at' => Carbon::now()->addYear(),
            'is_enabled' => true,
            'owner_user_id' => $this->ownerAdmin->id,
        ]);

        $provider = app(MarketDataProviderManager::class)->provider('upstox');
        $auth = $provider->validateAuthentication($conn);
        $this->assertTrue($auth['ok']);
        $this->assertStringContainsString('Analytics Token', $auth['message']);
        $this->assertStringContainsString('no static IP', $auth['message']);

        // Never touches /v2/user/profile or order endpoints
        Http::assertNotSent(fn ($req) => str_contains($req->url(), '/user/profile') || str_contains($req->url(), '/order/'));

        $candles = $provider->getHistoricalCandles($conn, 'NSE_EQ|INE848E01016', '15m', $nowIst->copy()->subDays(2), $nowIst->copy());
        $this->assertTrue($candles['ok']);
        $this->assertCount(2, $candles['candles']);

        $ltp = $provider->getLatestTradedPrice($conn, 'NSE_EQ|INE848E01016');
        $this->assertTrue($ltp['ok']);
        $this->assertEqualsWithDelta(88.25, $ltp['last_price'], 0.001);

        $holidays = $provider->getMarketHolidays($conn);
        $this->assertTrue($holidays['ok']);

        $timings = $provider->getMarketTimings($conn, '2026-12-10');
        $this->assertTrue($timings['ok']);
    }

    public function test_auto_sync_handles_rate_limit_cooldown_and_expiry_alerts(): void
    {
        Http::fake([
            'https://api.upstox.com/v2/market-quote/quotes*' => Http::response(['status' => 'error'], 429),
        ]);

        // Token expiring in 5 days -> generates owner LearningAlert + enters 429 cooldown
        $conn = MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox',
            'display_name' => 'Upstox Analytics Token',
            'auth_mode' => 'analytics_token',
            'connection_status' => 'CONNECTED',
            'encrypted_credentials_json' => ['analytics_token' => 'mock-expiring-token'],
            'token_expires_at' => Carbon::now()->addDays(5),
            'is_enabled' => true,
            'owner_user_id' => $this->ownerAdmin->id,
        ]);
        app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->ownerAdmin);

        Artisan::call('trading:sync-market-data', ['--mode' => 'quotes', '--force' => true]);
        $conn->refresh();

        $this->assertTrue($conn->isInCooldown());
        $this->assertGreaterThanOrEqual(1, LearningAlert::query()->where('title', 'Upstox Token Expiry Notice')->count());

        // Subsequent expired token test rejects auth cleanly
        $conn->update(['token_expires_at' => Carbon::now()->subMinute(), 'cooldown_until' => null]);
        $healthCheck = app(MarketDataProviderManager::class)->provider('upstox')->validateAuthentication($conn->fresh());
        $this->assertFalse($healthCheck['ok']);
        $this->assertSame('TOKEN_EXPIRED', $healthCheck['rejection_code']);
    }

    public function test_owner_only_licensing_isolates_genuine_upstox_data_from_other_users(): void
    {
        MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox',
            'display_name' => 'Upstox Analytics Token',
            'auth_mode' => 'analytics_token',
            'connection_status' => 'CONNECTED',
            'encrypted_credentials_json' => ['analytics_token' => 'owners-private-token'],
            'token_expires_at' => Carbon::now()->addYear(),
            'is_enabled' => true,
            'owner_user_id' => $this->ownerAdmin->id,
        ]);

        MarketCandle::query()->create([
            'instrument_id' => $this->instrument->id,
            'timeframe' => '1d',
            'candle_time' => '2026-12-09 15:30:00',
            'candle_end_time' => '2026-12-09 15:30:00',
            'open' => 86.0,
            'high' => 88.0,
            'low' => 85.5,
            'close' => 87.5,
            'volume' => 100000,
            'source' => 'upstox',
            'is_demo' => false,
            'is_completed' => true,
        ]);

        MarketQuote::query()->create([
            'instrument_id' => $this->instrument->id,
            'provider_code' => 'upstox',
            'data_source' => 'upstox',
            'last_price' => 87.90,
            'freshness_status' => 'REALTIME',
            'exchange_timestamp' => Carbon::now(),
            'received_at' => Carbon::now(),
            'is_demo' => false,
        ]);

        // Authorized owner CAN access genuine candles & open LIVE_MARKET_PAPER portfolio
        $this->actingAs($this->ownerAdmin)
            ->getJson('/market-data/candles?instrument_id='.$this->instrument->id.'&timeframe=1d')
            ->assertOk()
            ->assertJsonPath('is_demo_candles', false);

        $this->actingAs($this->ownerAdmin)
            ->post('/automation/live-paper-portfolio')
            ->assertRedirect();

        // Non-owner user CANNOT access owner's real Upstox candles or LIVE_MARKET_PAPER portfolio
        $this->actingAs($this->otherUser)
            ->getJson('/market-data/candles?instrument_id='.$this->instrument->id.'&timeframe=1d')
            ->assertStatus(403);

        $this->actingAs($this->otherUser)
            ->post('/automation/live-paper-portfolio')
            ->assertStatus(403);

        // Non-owner DEMO portfolio remains independently usable without paid credentials
        $this->actingAs($this->otherUser)
            ->getJson('/market-data/candles?instrument_id='.$this->demoInstrument->id.'&timeframe=1d')
            ->assertOk()
            ->assertJsonPath('is_demo_candles', true);

        // Non-owner automated scan in LIVE_MARKET_PAPER blocks with DATA_ENTITLEMENT_REQUIRED
        $otherLive = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->otherUser);
        $otherLive->update(['data_mode' => 'LIVE_MARKET_PAPER', 'automation_enabled' => true, 'automation_paused' => false]);
        $res = app(AutomatedTradingService::class)->evaluateAndExecute($otherLive, $this->strategy, $this->instrument, '15m', false);
        $this->assertSame('BLOCKED', $res['status']);
        $this->assertSame('DATA_ENTITLEMENT_REQUIRED', $res['rejection_code']);

        // Unauthenticated public API access is blocked
        auth()->logout();
        $this->getJson('/market-data/candles?instrument_id='.$this->instrument->id.'&timeframe=1d')
            ->assertStatus(401);
    }

    public function test_free_first_trading_and_internal_signals_work_with_webhooks_disabled(): void
    {
        // Confirm optional TradingView webhooks remain disabled by default (403)
        $this->postJson('/api/webhooks/tradingview', ['event_id' => 'should-fail'])->assertStatus(403);

        // Readiness gate excludes optional webhooks from blocking readiness
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->ownerAdmin);
        $readiness = app(ProductionReadinessService::class)->evaluate($portfolio);
        $tvCheck = collect($readiness['checks'])->firstWhere('key', 'tradingview_optional');
        $this->assertFalse($tvCheck['required']);
        $this->assertSame('OPTIONAL_NOT_REQUIRED', $tvCheck['status']);

        // Seed uptrend non-demo Upstox candles on NHPC & fresh quote -> internal engine places BUY -> monitor exits -> investigation runs
        MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox',
            'display_name' => 'Upstox Analytics Token',
            'auth_mode' => 'analytics_token',
            'connection_status' => 'CONNECTED',
            'encrypted_credentials_json' => ['analytics_token' => 'mock-valid-1yr-token'],
            'token_expires_at' => Carbon::now()->addYear(),
            'is_enabled' => true,
            'owner_user_id' => $this->ownerAdmin->id,
        ]);

        $deltas = [0.40, 0.35, -0.45, 0.30, -0.25];
        $runningClose = 82.00;
        for ($i = 0; $i < 40; $i++) {
            $t = Carbon::now('Asia/Kolkata')->subDays(41 - $i)->setTime(15, 30, 0);
            $step = $i === 39 ? 0.55 : $deltas[$i % 5];
            $runningClose = round($runningClose + $step, 2);
            $open = round($runningClose - ($step * 0.5), 2);
            MarketCandle::query()->create([
                'instrument_id' => $this->instrument->id,
                'timeframe' => '1d',
                'candle_time' => $t->format('Y-m-d H:i:s'),
                'candle_end_time' => $t->format('Y-m-d H:i:s'),
                'open' => $open,
                'high' => round(max($open, $runningClose) + 0.35, 2),
                'low' => round(min($open, $runningClose) - 0.35, 2),
                'close' => $runningClose,
                'volume' => 150000,
                'source' => 'upstox',
                'is_demo' => false,
                'is_completed' => true,
            ]);
        }

        MarketQuote::query()->create([
            'instrument_id' => $this->instrument->id,
            'provider_code' => 'upstox',
            'data_source' => 'upstox',
            'last_price' => $runningClose,
            'freshness_status' => 'REALTIME',
            'exchange_timestamp' => Carbon::now(),
            'received_at' => Carbon::now(),
            'is_demo' => false,
        ]);

        $livePortfolio = app(VirtualPortfolioService::class)->getOrCreateLiveMarketPaperPortfolio($this->ownerAdmin);
        $livePortfolio->update(['automation_enabled' => true, 'automation_paused' => false]);

        $auto = app(AutomatedTradingService::class);
        $entryRes = $auto->evaluateAndExecute($livePortfolio, $this->strategy, $this->instrument, '1d', false);
        $this->assertSame('EXECUTED', $entryRes['status']);
        $this->assertSame('BUY', $entryRes['action']);

        // Dashboard renders Lightweight Charts + markers with zero paid TradingView key
        $this->actingAs($this->ownerAdmin)
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('TradingView Lightweight Charts')
            ->assertSee('Apache-2.0');

        // Safe scanner dry-run & diagnostics succeed without mutating orders
        $orderCountBefore = PaperOrder::query()->where('portfolio_id', $livePortfolio->id)->count();
        $this->actingAs($this->ownerAdmin)->post('/settings/integrations/test-scanner', ['timeframe' => '1d'])->assertSessionHasNoErrors();
        $this->actingAs($this->ownerAdmin)->post('/settings/integrations/diagnostics')->assertSessionHasNoErrors();
        $this->assertSame($orderCountBefore, PaperOrder::query()->where('portfolio_id', $livePortfolio->id)->count());

        // Move real quote above target to trigger automatic protective exit + post-trade investigation
        $pos = $livePortfolio->positions()->firstOrFail();
        MarketQuote::query()->where('instrument_id', $this->instrument->id)->update([
            'last_price' => (float) $pos->target_price + 0.50,
            'received_at' => Carbon::now(),
        ]);

        $mon = $auto->monitorOpenPositionsAndLimitOrders($livePortfolio->fresh());
        $this->assertSame(1, $mon['target_exits']);
        $trade = PaperTrade::query()->where('portfolio_id', $livePortfolio->id)->firstOrFail();
        $this->assertSame('TARGET', $trade->exit_reason);

        // Accounting identity check
        $final = $livePortfolio->fresh();
        $this->assertEqualsWithDelta(
            DecimalMath::add((float) $final->starting_capital, (float) $final->realised_pnl),
            (float) $final->available_cash,
            0.001
        );

        // Real-money trading remains permanently forbidden
        $this->assertTrue((bool) config('trading.paper_only'));
        $this->assertFalse((bool) config('trading.real_trading_enabled'));

        // Stale quote rejection & auto-pause check
        MarketQuote::query()->where('instrument_id', $this->instrument->id)->update([
            'freshness_status' => 'STALE',
            'received_at' => Carbon::now()->subMinutes(10),
        ]);
        $staleCheck = app(VirtualPortfolioService::class)->resolveMarketPrice($this->instrument, $this->ownerAdmin->id, $final);
        $this->assertEqualsWithDelta(0.0, $staleCheck, 0.0001);

        // Emergency stop halts entries cleanly
        app(AutomationControlService::class)->activatePortfolioEmergencyStop($final, 'Test halt');
        $blocked = $auto->evaluateAndExecute($final->fresh(), $this->strategy, $this->instrument, '1d', false);
        $this->assertSame('BLOCKED', $blocked['status']);
        $this->assertSame('EMERGENCY_STOP', $blocked['rejection_code']);
    }

    public function test_scheduler_heartbeat_updates_and_readiness_reflects_live_status(): void
    {
        config(['trading.automation.enabled_in_environment' => false]);

        AutomationHeartbeat::query()->updateOrCreate(
            ['runner_key' => 'monitor'],
            ['status' => 'OK', 'last_started_at' => Carbon::now(), 'last_finished_at' => Carbon::now()]
        );

        $readiness = app(ProductionReadinessService::class)->evaluate();
        $sched = collect($readiness['checks'])->firstWhere('key', 'scheduler_heartbeat');
        $this->assertSame('PASS', $sched['status']);

        $runner = collect($readiness['checks'])->firstWhere('key', 'owner_activation');
        $this->assertSame('ACTION_REQUIRED', $runner['status']); // TRADING_AUTOMATION_RUNNER_ENABLED stays false
    }

    public function test_streaming_instrument_master_filters_non_equity_across_chunk_boundaries(): void
    {
        $rows = [];
        // Generate > 500 NSE_FO / non-EQ records (~150KB+ JSON) with embedded braces/quotes to span multiple 64KB chunks
        for ($i = 0; $i < 800; $i++) {
            $rows[] = [
                'segment' => 'NSE_FO',
                'instrument_type' => 'OPTIDX',
                'trading_symbol' => 'NIFTY26DEC24000CE_'.$i,
                'instrument_key' => 'NSE_FO|OPT'.$i,
                'name' => 'Option \"Test\" {Braces} '.$i,
            ];
        }
        $rows[] = [
            'segment' => 'NSE_EQ',
            'instrument_type' => 'EQ',
            'trading_symbol' => 'TCS',
            'instrument_key' => 'NSE_EQ|INE467B01029',
            'name' => 'Tata Consultancy Services "TCS" {NSE}',
            'isin' => 'INE467B01029',
            'lot_size' => 1,
            'tick_size' => 0.05,
        ];

        $gz = gzencode(json_encode($rows, JSON_THROW_ON_ERROR));

        Http::fake([
            'https://assets.upstox.com/*' => Http::response($gz, 200),
        ]);

        $conn = MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox',
            'display_name' => 'Upstox Analytics Token',
            'auth_mode' => 'analytics_token',
            'connection_status' => 'CONNECTED',
            'encrypted_credentials_json' => ['analytics_token' => 'mock-token'],
            'token_expires_at' => Carbon::now()->addYear(),
            'is_enabled' => true,
            'owner_user_id' => $this->ownerAdmin->id,
        ]);

        $res = app(MarketDataProviderManager::class)->provider('upstox')->getInstrumentMaster($conn, 'NSE');
        $this->assertTrue($res['ok']);
        $this->assertCount(1, $res['instruments']);
        $this->assertSame('TCS', $res['instruments'][0]['symbol']);
        $this->assertSame('NSE_EQ|INE467B01029', $res['instruments'][0]['provider_instrument_id']);
    }
}
