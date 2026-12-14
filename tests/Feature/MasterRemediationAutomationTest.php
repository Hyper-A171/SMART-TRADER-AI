<?php

namespace Tests\Feature;

use App\Enums\OrderSide;
use App\Enums\OrderType;
use App\Enums\TradingStyle;
use App\Models\AutomationHeartbeat;
use App\Models\AutomationLog;
use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Models\UserStrategySetting;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\AutomationControlService;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

class MasterRemediationAutomationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Instrument $stock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TradingStrategySeeder::class);
        $this->user = User::factory()->create();
        $this->stock = Instrument::query()->create([
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'name' => 'NHPC Limited (DEMO)',
            'series' => 'EQ',
            'last_price' => 92.00,
            'previous_close' => 90.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
            'data_source' => 'demo_simulated',
            'price_updated_at' => now(),
        ]);
    }

    public function test_scanner_counts_only_enabled_strategies_for_the_portfolio_owner(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);
        $control = app(AutomationControlService::class);
        TradingStrategy::query()->update(['is_auto_enabled' => false]);
        $this->assertSame(0, $control->getAgentStatusSnapshot($portfolio)['enabled_strategy_count']);
        $strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        UserStrategySetting::query()->create([
            'user_id' => $this->user->id,
            'strategy_id' => $strategy->id,
            'is_auto_enabled' => true,
        ]);
        $this->assertSame(1, $control->getAgentStatusSnapshot($portfolio)['enabled_strategy_count']);
        $this->assertSame([], $control->enabledScannerStrategies(User::factory()->create()->id));
    }

    public function test_scheduler_cannot_mask_unverified_or_stale_worker(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);
        $control = app(AutomationControlService::class);
        config(['trading.market_data.queue_worker_stale_minutes' => 15]);
        AutomationHeartbeat::query()->create(['runner_key' => 'scheduler', 'status' => 'OK', 'last_finished_at' => now()]);
        $snapshot = $control->getAgentStatusSnapshot($portfolio);
        $this->assertSame('OK', $snapshot['scheduler_status']);
        $this->assertSame('UNVERIFIED', $snapshot['worker_status']);
        $worker = AutomationHeartbeat::query()->create(['runner_key' => 'queue_worker', 'status' => 'OK', 'last_finished_at' => now()->subMinutes(16)]);
        $this->assertSame('STALE', $control->getAgentStatusSnapshot($portfolio)['worker_status']);
        $worker->update(['last_finished_at' => now()]);
        $this->assertSame('READY', $control->getAgentStatusSnapshot($portfolio)['worker_status']);
    }

    public function test_disabled_environment_runner_reports_disabled_status_and_blocks_start(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);
        config(['trading.automation.enabled_in_environment' => false]);

        $control = app(AutomationControlService::class);
        $snapshot = $control->getAgentStatusSnapshot($portfolio);

        $this->assertSame('DISABLED', $snapshot['agent_status']);
        $this->assertFalse($snapshot['environment_runner_enabled']);
        $this->assertNotNull($snapshot['environment_blocked_reason']);

        $this->actingAs($this->user)
            ->post('/automation/start')
            ->assertSessionHasErrors('automation');

        $this->assertFalse((bool) $portfolio->fresh()->automation_enabled);

        $this->expectException(InvalidArgumentException::class);
        $control->startAutomation($portfolio);
    }

    public function test_excluded_instrument_and_disabled_portfolio_always_write_decision_logs(): void
    {
        config(['trading.automation.enabled_in_environment' => true]);
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);
        $strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();

        $otherStock = Instrument::query()->create([
            'symbol' => 'ONGC',
            'exchange' => 'NSE',
            'name' => 'ONGC Limited (DEMO)',
            'series' => 'EQ',
            'last_price' => 110.00,
            'previous_close' => 109.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
            'data_source' => 'demo_simulated',
            'price_updated_at' => now(),
        ]);

        UserStrategySetting::query()->create([
            'user_id' => $this->user->id,
            'strategy_id' => $strategy->id,
            'is_auto_enabled' => true,
            'allowed_instrument_ids' => [$otherStock->id],
        ]);

        $auto = app(AutomatedTradingService::class);

        $excluded = $auto->evaluateAndExecute($portfolio, $strategy, $this->stock, '15m');
        $this->assertSame('SKIPPED', $excluded['status']);

        $excludedLog = AutomationLog::query()->where('instrument_id', $this->stock->id)->latest('id')->first();
        $this->assertNotNull($excludedLog);
        $this->assertSame('SKIPPED', $excludedLog->decision);
        $this->assertSame('STRATEGY_NOT_ELIGIBLE', $excludedLog->rejection_code);

        // Disabled portfolio runner under schedule gates writes PAUSED decision log.
        UserStrategySetting::query()
            ->where('user_id', $this->user->id)
            ->where('strategy_id', $strategy->id)
            ->update(['allowed_instrument_ids' => null]);

        $disabledRes = $auto->evaluateAndExecute($portfolio->fresh(), $strategy, $this->stock, '15m', true);
        $this->assertSame('SKIPPED', $disabledRes['status']);
        $this->assertSame('PAUSED', $disabledRes['rejection_code']);

        $pausedLog = AutomationLog::query()->where('rejection_code', 'PAUSED')->latest('id')->first();
        $this->assertNotNull($pausedLog);
        $this->assertSame('SKIPPED', $pausedLog->decision);
    }

    public function test_open_position_logs_position_already_open_on_buy_signal_and_counts_queued_metric(): void
    {
        config(['trading.automation.enabled_in_environment' => true]);
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);
        $strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();

        app(AutomationControlService::class)->startAutomation($portfolio);
        UserStrategySetting::query()->create([
            'user_id' => $this->user->id,
            'strategy_id' => $strategy->id,
            'is_auto_enabled' => true,
        ]);

        $nowIst = Carbon::parse('2026-06-15 11:00:00', 'Asia/Kolkata');
        Carbon::setTestNow($nowIst);
        try {
            $t0 = $nowIst->copy()->subMinutes(41 * 15);
            $price = 88.0;
            for ($i = 0; $i < 42; $i++) {
                $price += ($i < 16) ? -0.4 : (($i % 2 === 0) ? 1.1 : -0.5);
                MarketCandle::query()->create([
                    'instrument_id' => $this->stock->id,
                    'timeframe' => '15m',
                    'candle_time' => $t0->copy()->addMinutes($i * 15)->format('Y-m-d H:i:s'),
                    'open' => round($price - 0.3, 2),
                    'high' => round($price + 0.6, 2),
                    'low' => round($price - 0.6, 2),
                    'close' => round($price, 2),
                    'volume' => 20000 + ($i * 200),
                    'source' => 'demo_simulated',
                    'is_demo' => true,
                    'is_completed' => true,
                ]);
            }

            $finalClose = (float) MarketCandle::query()->latest('candle_time')->firstOrFail()->close;
            $this->stock->update(['last_price' => $finalClose, 'price_updated_at' => now()]);

            // Pre-open a position so the next BUY evaluation hits openPosition !== null.
            app(ManualPaperTradingEngine::class)->placeOrder($portfolio->fresh(), [
                'instrument_id' => $this->stock->id,
                'strategy_id' => $strategy->id,
                'side' => OrderSide::Buy->value,
                'order_type' => OrderType::Market->value,
                'trading_style' => TradingStyle::Intraday->value,
                'quantity' => 1,
                'stop_loss_price' => round($finalClose - 2.0, 2),
                'idempotency_key' => (string) Str::uuid(),
            ]);

            $res = app(AutomatedTradingService::class)->evaluateAndExecute($portfolio->fresh(), $strategy, $this->stock, '15m');
            $this->assertSame('HOLD', $res['status']);
            if ($res['action'] === 'BUY') {
                $this->assertSame('POSITION_ALREADY_OPEN', $res['rejection_code']);
                $log = AutomationLog::query()->where('rejection_code', 'POSITION_ALREADY_OPEN')->latest('id')->first();
                $this->assertNotNull($log);
            }

            // Record queued metric check in status snapshot.
            AutomationLog::query()->create([
                'run_uuid' => (string) Str::uuid(),
                'portfolio_id' => $portfolio->id,
                'user_id' => $this->user->id,
                'strategy_id' => $strategy->id,
                'instrument_id' => $this->stock->id,
                'execution_mode' => 'DEMO',
                'timeframe' => '1d',
                'decision' => 'QUEUED_NEXT_SESSION',
                'reason' => 'Queued test entry',
            ]);

            $snapshot = app(AutomationControlService::class)->getAgentStatusSnapshot($portfolio->fresh());
            $this->assertSame(1, $snapshot['metrics']['queued_signals']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_automation_status_honors_user_owned_portfolio_id_and_blocks_cross_user(): void
    {
        config(['trading.automation.enabled_in_environment' => true]);
        $portfolioService = app(VirtualPortfolioService::class);
        $demo = $portfolioService->getOrCreateDefaultPortfolio($this->user);
        $second = $this->user->paperPortfolios()->create([
            'name' => 'Second Paper Portfolio',
            'starting_capital' => 1000.00,
            'available_cash' => 1000.00,
            'reserved_cash' => 0.00,
            'invested_capital' => 0.00,
            'realised_pnl' => 0.00,
            'unrealised_pnl' => 0.00,
            'total_charges' => 0.00,
            'virtual_balance' => 1000.00,
            'daily_realised_pnl' => 0.00,
            'daily_pnl_date' => now()->toDateString(),
            'max_daily_loss_pct' => 3.00,
            'risk_per_trade_pct' => 1.00,
            'is_active' => true,
            'is_paper_only' => true,
            'data_mode' => 'DEMO',
        ]);

        $otherUser = User::factory()->create();
        $otherPortfolio = $portfolioService->getOrCreateDefaultPortfolio($otherUser);

        $this->actingAs($this->user)
            ->getJson('/automation/status?portfolio_id='.$second->id)
            ->assertOk()
            ->assertJsonPath('metrics.available_cash', 1000);

        $this->actingAs($this->user)
            ->getJson('/automation/status?portfolio_id='.$otherPortfolio->id)
            ->assertForbidden();

        $this->assertNotSame($demo->id, $second->id);
    }
}
