<?php

namespace Tests\Feature;

use App\Enums\TradingStyle;
use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\MarketPrediction;
use App\Models\PaperPortfolio;
use App\Models\PaperTrade;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UiCommandCenterAndNavigationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $trader;

    private PaperPortfolio $livePortfolio;

    private TradingStrategy $strategy;

    private Instrument $instrument;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TradingStrategySeeder::class);
        $this->admin = User::factory()->admin()->create();
        $this->trader = User::factory()->create(['is_admin' => false]);

        $vpf = app(VirtualPortfolioService::class);
        $vpf->getOrCreateDefaultPortfolio($this->admin);
        $this->livePortfolio = $vpf->getOrCreateLiveMarketPaperPortfolio($this->admin);
        $this->strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();

        $this->instrument = Instrument::query()->create([
            'symbol' => 'UISBIN',
            'exchange' => 'NSE',
            'name' => 'UI Test SBI',
            'series' => 'EQ',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|UISBIN',
            'last_price' => 120.0,
            'previous_close' => 118.0,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);
    }

    public function test_guest_auth_pages_render_modern_terminal_layout(): void
    {
        $login = $this->get(route('login'));
        $login->assertOk()
            ->assertSee('PAPER ONLY')
            ->assertSee('REAL TRADING DISABLED')
            ->assertSee('smart-trader.css')
            ->assertSee('themeToggleBtn');

        $register = $this->get(route('register'));
        $register->assertOk()
            ->assertSee('Create ₹1,000 Paper Portfolio')
            ->assertSee('smart-trader.js');
    }

    public function test_command_center_dashboard_renders_all_ai_predictive_and_health_modules(): void
    {
        $start = Carbon::parse('2026-12-01 09:15:00', 'Asia/Kolkata');
        $price = 110.0;
        for ($i = 0; $i < 45; $i++) {
            $close = round($price + (($i % 4 < 3) ? 0.50 : -0.25), 2);
            MarketCandle::query()->create([
                'instrument_id' => $this->instrument->id,
                'timeframe' => '15m',
                'candle_time' => $start->copy()->addMinutes(15 * $i)->format('Y-m-d H:i:s'),
                'open' => $price,
                'high' => $close + 0.35,
                'low' => $price - 0.25,
                'close' => $close,
                'volume' => 20000,
                'source' => 'upstox',
                'is_demo' => false,
                'is_completed' => true,
            ]);
            $price = $close;
        }

        PaperTrade::query()->create([
            'portfolio_id' => $this->livePortfolio->id,
            'strategy_id' => $this->strategy->id,
            'instrument_id' => $this->instrument->id,
            'trading_style' => TradingStyle::Intraday->value,
            'data_mode' => 'LIVE_MARKET_PAPER',
            'quantity' => 1,
            'entry_price' => 112.0,
            'exit_price' => 116.0,
            'gross_pnl' => 4.0,
            'total_charges' => 0.3,
            'net_pnl' => 3.7,
            'return_pct' => 3.3,
            'entered_at' => now()->subHours(3),
            'exited_at' => now()->subHours(2),
            'exit_reason' => 'TARGET',
        ]);

        MarketPrediction::query()->create([
            'prediction_uuid' => 'ui-dash-pred-1',
            'user_id' => $this->admin->id,
            'portfolio_id' => $this->livePortfolio->id,
            'strategy_id' => $this->strategy->id,
            'instrument_id' => $this->instrument->id,
            'data_mode' => 'LIVE_MARKET_PAPER',
            'timeframe' => '15m',
            'horizon_code' => '15m',
            'horizon_bars' => 1,
            'market_regime' => 'STRONG_TREND',
            'predicted_action' => 'BUY',
            'direction_label' => 'BULLISH',
            'is_shadow_mode' => true,
            'entry_reference_price' => 120.0,
            'prob_bullish' => 0.62,
            'prob_bearish' => 0.18,
            'prob_sideways' => 0.20,
            'prob_target_before_sl' => 0.55,
            'prob_sl_before_target' => 0.25,
            'prob_timeout_neutral' => 0.20,
            'expected_value_amount' => 4.25,
            'calibrated_confidence' => 0.64,
            'predicted_at' => now()->subMinutes(10),
            'evaluate_after_at' => now()->addMinutes(5),
            'status' => 'PENDING',
        ]);

        $response = $this->actingAs($this->admin)->get(route('dashboard', ['portfolio_id' => $this->livePortfolio->id]));
        $response->assertOk()
            ->assertSee('PAPER ONLY')
            ->assertSee('REAL TRADING DISABLED')
            ->assertSee('SHADOW MODE')
            ->assertSee('mobileNavDrawer')
            ->assertSee('st-bottom-nav')
            ->assertSee('AI Intelligence Center')
            ->assertSee('Predictive Intelligence (15m/1h/1d)')
            ->assertSee('Self-Learning Center')
            ->assertSee('Portfolio Equity Curve')
            ->assertSee('portfolioEquityChart')
            ->assertSee('AI Decision Timeline')
            ->assertSee('System Health Center')
            ->assertSee('watchlistTable');
    }

    public function test_all_primary_and_admin_pages_render_with_consistent_layout_and_controls(): void
    {
        $routes = [
            route('strategies.index'),
            route('learning.index'),
            route('automation.logs'),
            route('tradingview.index'),
            route('settings.telegram'),
            route('settings.integrations'),
            route('market-data.connections'),
        ];

        foreach ($routes as $url) {
            $this->actingAs($this->admin)
                ->get($url)
                ->assertOk()
                ->assertSee('smart-trader.css')
                ->assertSee('themeToggleBtn')
                ->assertSee('PAPER ONLY');
        }

        // Non-admin isolation remains strictly enforced on admin pages
        $this->actingAs($this->trader)->get(route('settings.integrations'))->assertForbidden();
        $this->actingAs($this->trader)->get(route('market-data.connections'))->assertForbidden();
    }
}
