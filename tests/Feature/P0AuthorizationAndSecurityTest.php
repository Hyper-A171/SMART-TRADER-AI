<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyWebhookSignature;
use App\Models\BacktestResult;
use App\Models\Instrument;
use App\Models\LearningAlert;
use App\Models\LearningExperiment;
use App\Models\MarketCandle;
use App\Models\PaperOrder;
use App\Models\PaperTrade;
use App\Models\TradeErrorReport;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Models\UserDemoQuote;
use App\Models\UserStrategySetting;
use App\Services\Learning\ExperimentValidationService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class P0AuthorizationAndSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $userA;

    private User $userB;

    private User $admin;

    private Instrument $demoStock;

    private Instrument $realStock;

    private TradingStrategy $strategy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TradingStrategySeeder::class);
        $this->userA = User::factory()->create();
        $this->userB = User::factory()->create();
        $this->admin = User::factory()->admin()->create();
        $this->strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();

        $this->demoStock = Instrument::query()->create([
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'name' => 'NHPC Limited (DEMO)',
            'series' => 'EQ',
            'last_price' => 90.0000,
            'previous_close' => 89.0000,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        $this->realStock = Instrument::query()->create([
            'symbol' => 'TCS',
            'exchange' => 'NSE',
            'name' => 'Tata Consultancy Services',
            'series' => 'EQ',
            'last_price' => 3900.0000,
            'previous_close' => 3880.0000,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);
    }

    public function test_user_a_cannot_view_or_modify_user_b_learning_resources(): void
    {
        $portfolioB = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userB);

        $tradeB = PaperTrade::query()->create([
            'portfolio_id' => $portfolioB->id,
            'instrument_id' => $this->demoStock->id,
            'strategy_id' => $this->strategy->id,
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'entry_price' => 90.00,
            'exit_price' => 88.00,
            'gross_pnl' => -4.00,
            'total_charges' => 0.20,
            'net_pnl' => -4.20,
            'return_pct' => -2.33,
            'holding_seconds' => 120,
            'exit_reason' => 'STOP_LOSS',
            'entered_at' => Carbon::now()->subMinutes(10),
            'exited_at' => Carbon::now(),
        ]);

        $reportB = TradeErrorReport::query()->create([
            'user_id' => $this->userB->id,
            'trade_id' => $tradeB->id,
            'strategy_id' => $this->strategy->id,
            'outcome_type' => 'LOSS',
            'root_cause_category' => 'STOP_LOSS_TRIGGERED',
            'severity' => 'MEDIUM',
            'actual_return_pct' => -2.33,
            'summary' => 'Secret User B Report',
            'findings_json' => ['findings' => ['User B secret finding']],
            'investigated_at' => Carbon::now(),
        ]);

        $experimentB = LearningExperiment::query()->create([
            'user_id' => $this->userB->id,
            'strategy_id' => $this->strategy->id,
            'title' => 'User B Private Experiment',
            'status' => 'PROPOSED',
            'hypothesis' => 'User B hypothesis',
            'proposed_changes_json' => [
                'baseline_parameters' => $this->strategy->parameters,
                'candidate_parameters' => array_merge($this->strategy->parameters, ['atr_sl_multiplier' => 1.5, 'reward_ratio' => 1.5]),
            ],
            'passed_unseen_validation' => false,
            'requires_manual_approval' => true,
        ]);

        // Seed deterministic 15m candles where candidate outperforms baseline on >=5 unseen trades.
        $this->strategy->update([
            'parameters' => array_merge($this->strategy->parameters, ['atr_sl_multiplier' => 0.6, 'rsi_min' => 45, 'rsi_max' => 75]),
        ]);
        $t0 = Carbon::parse('2026-11-01 09:15:00');
        $price = 80.0;
        for ($i = 0; $i < 480; $i++) {
            $phase = $i % 9;
            $delta = match ($phase) {
                0 => 0.9, 1 => 0.8, 2 => 0.7, 3 => -0.9, 4 => 0.8, 5 => 0.9, 6 => -0.8, 7 => 0.6, default => -0.5,
            };
            $price = round($price + $delta, 2);
            $open = round($price - ($delta * 0.4), 2);
            MarketCandle::query()->create([
                'instrument_id' => $this->demoStock->id,
                'timeframe' => '15m',
                'candle_time' => $t0->copy()->addMinutes($i * 15),
                'open' => $open,
                'high' => round(max($open, $price) + 0.6, 2),
                'low' => round(min($open, $price) - 0.9, 2),
                'close' => $price,
                'volume' => 20000,
                'source' => 'demo_simulated',
                'is_demo' => true,
            ]);
        }

        $experimentB = app(ExperimentValidationService::class)
            ->validateExperimentWithWalkForward($experimentB, $this->demoStock, '15m');
        $this->assertSame('VALIDATED', $experimentB->status);

        $alertB = LearningAlert::query()->create([
            'user_id' => $this->userB->id,
            'strategy_id' => $this->strategy->id,
            'error_report_id' => $reportB->id,
            'experiment_id' => $experimentB->id,
            'alert_type' => 'TRADE_LOSS_DIAGNOSIS',
            'severity' => 'MEDIUM',
            'title' => 'User B Private Alert',
            'message' => 'Confidential User B alert',
            'is_read' => false,
        ]);

        $this->actingAs($this->userA);

        $learningIndex = $this->get('/learning');
        $learningIndex->assertOk();
        $learningIndex->assertDontSee('User B Private Alert');
        $learningIndex->assertDontSee('User B Private Experiment');
        $learningIndex->assertDontSee('User B secret finding');

        $this->post('/learning/alerts/'.$alertB->id.'/read')->assertForbidden();
        $this->assertFalse($alertB->fresh()->is_read);

        $this->post('/learning/experiments/'.$experimentB->id.'/validate', [
            'instrument_id' => $this->demoStock->id,
            'timeframe' => '1d',
        ])->assertForbidden();

        // Even for a validated experiment, a non-admin cannot promote global strategies.
        $this->post('/learning/experiments/'.$experimentB->id.'/promote')->assertForbidden();

        // User B owns experimentB, can validate it, but still cannot promote global system strategy.
        $this->actingAs($this->userB);
        $this->post('/learning/experiments/'.$experimentB->id.'/validate', [
            'instrument_id' => $this->demoStock->id,
            'timeframe' => '15m',
        ])->assertRedirect('/learning');
        $this->post('/learning/experiments/'.$experimentB->id.'/promote')->assertForbidden();
        $this->actingAs($this->userB);
        $this->post('/learning/experiments/'.$experimentB->id.'/promote')->assertForbidden();
        $this->assertSame('VALIDATED', $experimentB->fresh()->status);

        // Only admin can promote validated global strategy changes.
        $this->actingAs($this->admin);
        $this->post('/learning/experiments/'.$experimentB->id.'/promote')
            ->assertRedirect('/learning');
        $this->assertSame('PROMOTED', $experimentB->fresh()->status);
    }

    public function test_investigate_pending_only_investigates_authenticated_users_trades(): void
    {
        $portfolioB = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userB);

        $tradeB = PaperTrade::query()->create([
            'portfolio_id' => $portfolioB->id,
            'instrument_id' => $this->demoStock->id,
            'trading_style' => 'INTRADAY',
            'quantity' => 1,
            'entry_price' => 90.00,
            'exit_price' => 92.00,
            'gross_pnl' => 2.00,
            'total_charges' => 0.10,
            'net_pnl' => 1.90,
            'return_pct' => 2.11,
            'holding_seconds' => 60,
            'exit_reason' => 'MANUAL_SELL',
            'entered_at' => Carbon::now()->subMinutes(5),
            'exited_at' => Carbon::now(),
        ]);

        $this->actingAs($this->userA)
            ->post('/learning/investigate-pending')
            ->assertRedirect('/learning');

        $this->assertNull(TradeErrorReport::query()->where('trade_id', $tradeB->id)->first());
    }

    public function test_strategy_toggles_and_backtests_are_isolated_per_user(): void
    {
        $backtestB = BacktestResult::query()->create([
            'user_id' => $this->userB->id,
            'strategy_id' => $this->strategy->id,
            'instrument_id' => $this->demoStock->id,
            'timeframe' => '1d',
            'period_start' => Carbon::now()->subDays(30),
            'period_end' => Carbon::now(),
            'initial_capital' => 1000.00,
            'final_capital' => 1050.00,
            'total_trades' => 3,
            'win_rate' => 66.67,
            'profit_factor' => 2.00,
            'max_drawdown_pct' => 1.50,
            'sharpe_ratio' => 1.20,
            'expectancy' => 16.67,
        ]);

        $this->actingAs($this->userA);
        $this->post('/strategies/'.$this->strategy->id.'/toggle-auto')->assertRedirect('/strategies');

        $this->assertFalse($this->strategy->fresh()->is_auto_enabled);
        $this->assertTrue(
            UserStrategySetting::query()
                ->where('user_id', $this->userA->id)
                ->where('strategy_id', $this->strategy->id)
                ->firstOrFail()
                ->is_auto_enabled
        );
        $this->assertNull(
            UserStrategySetting::query()
                ->where('user_id', $this->userB->id)
                ->where('strategy_id', $this->strategy->id)
                ->first()
        );

        // User A cannot inspect User B's backtest by ID.
        $this->get('/strategies?backtest_id='.$backtestB->id)->assertForbidden();
    }

    public function test_demo_price_override_is_user_isolated_and_cannot_affect_shared_or_real_instruments(): void
    {
        $this->actingAs($this->userA);

        $this->post('/watchlist/'.$this->demoStock->id.'/demo-price', [
            'demo_price' => 112.50,
        ])->assertRedirect('/dashboard');

        // Shared global instrument price MUST remain unchanged.
        $this->assertEqualsWithDelta(90.00, (float) $this->demoStock->fresh()->last_price, 0.0001);

        // User A has personal override; User B still sees 90.00.
        $portfolioService = app(VirtualPortfolioService::class);
        $this->assertEqualsWithDelta(112.50, $portfolioService->resolveMarketPrice($this->demoStock, $this->userA->id), 0.0001);
        $this->assertEqualsWithDelta(90.00, $portfolioService->resolveMarketPrice($this->demoStock, $this->userB->id), 0.0001);
        $this->assertSame(1, UserDemoQuote::query()->where('user_id', $this->userA->id)->count());

        // Real / non-demo instruments cannot be overridden.
        $this->post('/watchlist/'.$this->realStock->id.'/demo-price', [
            'demo_price' => 4200.00,
        ])->assertForbidden();
        $this->assertEqualsWithDelta(3900.00, (float) $this->realStock->fresh()->last_price, 0.0001);
    }

    public function test_ordinary_users_cannot_mutate_global_market_data_or_other_users_orders(): void
    {
        $portfolioB = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userB);
        $orderB = PaperOrder::query()->create([
            'portfolio_id' => $portfolioB->id,
            'instrument_id' => $this->demoStock->id,
            'execution_mode' => 'PAPER',
            'side' => 'BUY',
            'order_type' => 'LIMIT',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'limit_price' => 85.00,
            'stop_loss_price' => 82.00,
            'status' => 'OPEN',
        ]);

        $this->actingAs($this->userA);
        $this->post('/paper-orders/'.$orderB->id.'/cancel')->assertForbidden();
        $this->post('/paper-orders/'.$orderB->id.'/fill-demo')->assertForbidden();

        $file = UploadedFile::fake()->createWithContent('test.csv', "date,open,high,low,close,volume\n2026-01-01,90,91,89,90,1000\n");
        $this->post('/market-data/import-csv', [
            'instrument_id' => $this->demoStock->id,
            'timeframe' => '1d',
            'csv_file' => $file,
        ])->assertForbidden();

        $this->post('/market-data/seed-demo', [
            'instrument_id' => $this->demoStock->id,
            'timeframe' => '1d',
        ])->assertForbidden();
    }

    public function test_rate_limiting_enforces_429_on_auth_and_trading_routes(): void
    {
        // Freeze time so remote DB network latency across 30+ sequential HTTP requests cannot
        // expire the 60-second Limiter::perMinute window mid-loop.
        $this->freezeTime(function (): void {
            for ($i = 0; $i < 5; $i++) {
                $this->post('/login', [
                    'email' => 'victim@example.com',
                    'password' => 'wrong-password',
                ])->assertStatus(302);
            }

            $this->post('/login', [
                'email' => 'victim@example.com',
                'password' => 'wrong-password',
            ])->assertStatus(429);

            $this->actingAs($this->userA);
            for ($i = 0; $i < 30; $i++) {
                $this->post('/paper-orders', [
                    'instrument_id' => $this->demoStock->id,
                    'side' => 'BUY',
                    'order_type' => 'MARKET',
                    'trading_style' => 'INTRADAY',
                    'quantity' => 1,
                    'stop_loss_price' => 88.00, // valid LONG stop-loss below ₹90.05 entry
                    'target_price' => 94.00,
                ])->assertStatus(302);
            }

            $this->post('/paper-orders', [
                'instrument_id' => $this->demoStock->id,
                'side' => 'BUY',
                'order_type' => 'MARKET',
                'trading_style' => 'INTRADAY',
                'quantity' => 1,
                'stop_loss_price' => 88.00,
                'target_price' => 94.00,
            ])->assertStatus(429);
        });
    }

    public function test_webhook_security_middleware_validates_signature_timestamp_and_replay(): void
    {
        Route::post('/_test/webhook', fn () => response()->json(['ok' => true]))
            ->middleware(VerifyWebhookSignature::class);

        $body = json_encode(['symbol' => 'SBIN', 'action' => 'BUY'], JSON_THROW_ON_ERROR);

        // Disabled by default -> 403.
        $this->postJson('/_test/webhook', ['symbol' => 'SBIN'])->assertForbidden();

        config(['trading.webhook.enabled' => true, 'trading.webhook.secret' => 'super-secret-hmac-key']);

        $now = (string) time();
        $nonce = 'nonce-abc-123';
        $sig = hash_hmac('sha256', $now.'.'.$nonce.'.'.$body, 'super-secret-hmac-key');

        // Bad signature -> 401.
        $this->call('POST', '/_test/webhook', [], [], [], [
            'HTTP_X-Webhook-Timestamp' => $now,
            'HTTP_X-Webhook-Nonce' => $nonce,
            'HTTP_X-Webhook-Signature' => 'bad-sig',
            'CONTENT_TYPE' => 'application/json',
        ], $body)->assertStatus(401);

        // Expired timestamp -> 401.
        $oldTs = (string) (time() - 300);
        $oldSig = hash_hmac('sha256', $oldTs.'.'.$nonce.'.'.$body, 'super-secret-hmac-key');
        $this->call('POST', '/_test/webhook', [], [], [], [
            'HTTP_X-Webhook-Timestamp' => $oldTs,
            'HTTP_X-Webhook-Nonce' => $nonce,
            'HTTP_X-Webhook-Signature' => $oldSig,
            'CONTENT_TYPE' => 'application/json',
        ], $body)->assertStatus(401);

        // Valid signed request -> 200.
        $this->call('POST', '/_test/webhook', [], [], [], [
            'HTTP_X-Webhook-Timestamp' => $now,
            'HTTP_X-Webhook-Nonce' => $nonce,
            'HTTP_X-Webhook-Signature' => $sig,
            'CONTENT_TYPE' => 'application/json',
        ], $body)->assertOk();

        // Replay of same nonce -> 409 Conflict.
        $this->call('POST', '/_test/webhook', [], [], [], [
            'HTTP_X-Webhook-Timestamp' => $now,
            'HTTP_X-Webhook-Nonce' => $nonce,
            'HTTP_X-Webhook-Signature' => $sig,
            'CONTENT_TYPE' => 'application/json',
        ], $body)->assertStatus(409);
    }
}
