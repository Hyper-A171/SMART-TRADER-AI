<?php

namespace Tests\Feature;

use App\Enums\OrderSide;
use App\Enums\OrderType;
use App\Enums\TradingStyle;
use App\Models\BacktestResult;
use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\MarketDataProviderConnection;
use App\Models\PaperOrder;
use App\Models\TradingStrategy;
use App\Models\TradingViewWebhookEvent;
use App\Models\User;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MasterRemediationSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $user;

    private TradingStrategy $strategy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TradingStrategySeeder::class);
        $this->admin = User::factory()->admin()->create();
        $this->user = User::factory()->create(['is_admin' => false]);
        $this->strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
    }

    public function test_tradingview_raw_webhook_events_and_errors_are_hidden_from_non_admin_users(): void
    {
        TradingViewWebhookEvent::query()->create([
            'event_id' => 'evt-admin-leak-chk',
            'provider_mode' => 'NATIVE_SECRET',
            'auth_status' => 'REJECTED',
            'processing_status' => 'REJECTED',
            'symbol' => 'TCS',
            'exchange' => 'NSE',
            'timeframe' => '15m',
            'action' => 'BUY',
            'strategy_code' => 'EMA_RSI_MOMENTUM',
            'signal_price' => 3900.00,
            'source_ip' => '203.0.113.77',
            'rejection_reason' => 'Sensitive internal secret mismatch detail',
            'received_at' => Carbon::now(),
        ]);

        $nonAdminResp = $this->actingAs($this->user)->get(route('tradingview.index'));
        $nonAdminResp->assertOk();
        $nonAdminResp->assertDontSee('evt-admin-leak-chk');
        $nonAdminResp->assertDontSee('Sensitive internal secret mismatch detail');
        $nonAdminResp->assertSee('Global webhook logs are restricted to administrators.');

        $adminResp = $this->actingAs($this->admin)->get(route('tradingview.index'));
        $adminResp->assertOk();
        $adminResp->assertSee('evt-admin-leak-chk');
        $adminResp->assertSee('Sensitive internal secret mismatch detail');
    }

    public function test_tradingview_shadow_mode_checkbox_and_rotated_secret_isolation(): void
    {
        $uncheckResp = $this->actingAs($this->admin)->post(route('tradingview.settings'), [
            'auth_mode' => 'NATIVE_SECRET',
            'is_enabled' => '1',
            'rotate_secret' => '1',
        ]);

        $uncheckResp->assertRedirect();
        $uncheckResp->assertSessionHas('tv_rotated_secret');
        $rotated = (string) session('tv_rotated_secret');
        $statusMsg = (string) session('status');
        $this->assertStringNotContainsString($rotated, $statusMsg);

        $conn = MarketDataProviderConnection::query()->where('provider_code', 'tradingview_webhook')->firstOrFail();
        $this->assertFalse((bool) ($conn->encrypted_credentials_json['shadow_mode'] ?? true));

        $recheckResp = $this->actingAs($this->admin)->post(route('tradingview.settings'), [
            'auth_mode' => 'NATIVE_SECRET',
            'is_enabled' => '1',
            'shadow_mode' => '1',
        ]);
        $recheckResp->assertRedirect();
        $this->assertTrue((bool) ($conn->fresh()->encrypted_credentials_json['shadow_mode'] ?? false));
    }

    public function test_owner_only_blocks_intelligence_compute_and_backtests_on_real_candles_for_non_owners(): void
    {
        config(['trading.market_data.access_mode' => 'OWNER_ONLY']);
        MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox',
            'display_name' => 'Upstox',
            'auth_mode' => 'analytics_token',
            'is_enabled' => true,
            'connection_status' => 'CONNECTED',
            'owner_user_id' => $this->admin->id,
        ]);

        $realInst = Instrument::query()->create([
            'symbol' => 'RELIANCE',
            'exchange' => 'NSE',
            'name' => 'Reliance Industries',
            'last_price' => 1300.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);

        $demoInst = Instrument::query()->create([
            'symbol' => 'DEMO_NHPC',
            'exchange' => 'NSE',
            'name' => 'NHPC Demo',
            'last_price' => 88.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        $base = Carbon::parse('2026-10-01 15:30:00', 'Asia/Kolkata');
        for ($i = 0; $i < 45; $i++) {
            $t = $base->copy()->addDays($i)->format('Y-m-d H:i:s');
            MarketCandle::query()->create([
                'instrument_id' => $realInst->id,
                'timeframe' => '1d',
                'candle_time' => $t,
                'open' => 1290 + $i,
                'high' => 1305 + $i,
                'low' => 1285 + $i,
                'close' => 1300 + $i,
                'volume' => 100000,
                'source' => 'upstox',
                'is_demo' => false,
                'is_completed' => true,
            ]);
            MarketCandle::query()->create([
                'instrument_id' => $demoInst->id,
                'timeframe' => '1d',
                'candle_time' => $t,
                'open' => 86 + ($i * 0.1),
                'high' => 89 + ($i * 0.1),
                'low' => 85 + ($i * 0.1),
                'close' => 88 + ($i * 0.1),
                'volume' => 50000,
                'source' => 'demo_simulated',
                'is_demo' => true,
                'is_completed' => true,
            ]);
        }

        // Non-owner blocked from computing intelligence or backtesting genuine candles
        $this->actingAs($this->user)
            ->postJson(route('intelligence.compute'), ['instrument_id' => $realInst->id, 'timeframe' => '1d'])
            ->assertStatus(403);

        $this->actingAs($this->user)
            ->post(route('backtests.run'), [
                'strategy_id' => $this->strategy->id,
                'instrument_id' => $realInst->id,
                'timeframe' => '1d',
            ])
            ->assertStatus(403);

        // Cross-user portfolio_id rejected on intelligence snapshot
        $adminPortfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->admin);
        $this->actingAs($this->user)
            ->getJson(route('intelligence.snapshot', [
                'instrument_id' => $demoInst->id,
                'timeframe' => '1d',
                'portfolio_id' => $adminPortfolio->id,
            ]))
            ->assertStatus(403);

        // Non-owner CAN compute intelligence on DEMO instrument
        $this->actingAs($this->user)
            ->postJson(route('intelligence.compute'), ['instrument_id' => $demoInst->id, 'timeframe' => '1d'])
            ->assertStatus(201);

        // Owner CAN compute intelligence on genuine instrument
        $this->actingAs($this->admin)
            ->postJson(route('intelligence.compute'), ['instrument_id' => $realInst->id, 'timeframe' => '1d'])
            ->assertStatus(201);
    }

    public function test_reset_demo_portfolio_rejects_live_market_paper_and_preserves_orders(): void
    {
        $portfolioService = app(VirtualPortfolioService::class);
        $demoPortfolio = $portfolioService->getOrCreateDefaultPortfolio($this->admin);
        $this->travelTo(Carbon::parse('2026-12-15 11:00:00', 'Asia/Kolkata'));
        $livePortfolio = $portfolioService->getOrCreateLiveMarketPaperPortfolio($this->admin);

        $inst = Instrument::query()->create([
            'symbol' => 'SBIN',
            'exchange' => 'NSE',
            'name' => 'State Bank of India',
            'last_price' => 80.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
            'provider_instrument_id' => 'NSE_EQ|SBIN',
        ]);

        \App\Models\MarketQuote::query()->create([
            'instrument_id' => $inst->id,
            'provider_code' => 'upstox',
            'data_source' => 'upstox',
            'is_demo' => false,
            'last_price' => 80.00,
            'freshness_status' => 'FRESH',
            'exchange_timestamp' => Carbon::now(),
            'received_at' => Carbon::now(),
        ]);

        app(ManualPaperTradingEngine::class)->placeOrder($livePortfolio, [
            'instrument_id' => $inst->id,
            'strategy_id' => $this->strategy->id,
            'side' => OrderSide::Buy->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 5,
            'stop_loss_price' => 78.50,
            'target_price' => 83.00,
        ]);

        $this->actingAs($this->admin)
            ->post(route('automation.select-portfolio'), ['portfolio_id' => $livePortfolio->id])
            ->assertRedirect();

        $this->actingAs($this->admin)
            ->post(route('portfolio.reset-demo'))
            ->assertStatus(403);

        $this->assertSame(1, PaperOrder::query()->where('portfolio_id', $livePortfolio->id)->count());

        // Switching to DEMO portfolio allows reset cleanly
        $this->actingAs($this->admin)
            ->post(route('automation.select-portfolio'), ['portfolio_id' => $demoPortfolio->id])
            ->assertRedirect();

        $this->actingAs($this->admin)
            ->post(route('portfolio.reset-demo'))
            ->assertRedirect();
    }

    public function test_strategy_index_allows_viewing_backtest_beyond_25_and_applies_security_headers(): void
    {
        $inst = Instrument::query()->create([
            'symbol' => 'ITC',
            'exchange' => 'NSE',
            'name' => 'ITC Ltd',
            'last_price' => 450.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        $oldest = null;
        for ($i = 0; $i < 27; $i++) {
            $bt = BacktestResult::query()->create([
                'user_id' => $this->user->id,
                'strategy_id' => $this->strategy->id,
                'instrument_id' => $inst->id,
                'timeframe' => '1d',
                'period_start' => Carbon::now()->subDays(30),
                'period_end' => Carbon::now(),
                'initial_capital' => 1000,
                'final_capital' => 1010,
                'total_trades' => 1,
                'win_rate' => 100,
                'profit_factor' => 2.0,
                'max_drawdown_pct' => 0.0,
                'data_source' => 'demo_simulated',
                'is_demo_data' => true,
            ]);
            if ($i === 0) {
                $oldest = $bt;
            }
        }

        $resp = $this->actingAs($this->user)->get(route('strategies.index', ['backtest_id' => $oldest->id]));
        $resp->assertOk();
        $resp->assertHeader('X-Content-Type-Options', 'nosniff');
        $resp->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $resp->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertNotEmpty($resp->headers->get('Content-Security-Policy'));
    }
}
