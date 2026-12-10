<?php

namespace Tests\Feature;

use App\Enums\OrderSide;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PositionStatus;
use App\Enums\TradingStyle;
use App\Exceptions\PaperOrderRejectedException;
use App\Models\Instrument;
use App\Models\LearningExperiment;
use App\Models\MarketCandle;
use App\Models\ModelVersion;
use App\Models\PaperOrder;
use App\Models\PaperPosition;
use App\Models\PaperTrade;
use App\Models\TradeDecisionLog;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Models\UserStrategySetting;
use App\Services\Backtesting\BacktestService;
use App\Services\Learning\ExperimentValidationService;
use App\Services\Learning\PostTradeInvestigationService;
use App\Services\Strategy\StrategySignalEvaluator;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\RiskManagementService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class PhaseP05FixesAndIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private User $userA;

    private User $userB;

    private User $admin;

    private Instrument $demoStock;

    private Instrument $highPriceStock;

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
            'last_price' => 90.0000,
            'previous_close' => 89.0000,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        $this->highPriceStock = Instrument::query()->create([
            'symbol' => 'SBIN',
            'exchange' => 'NSE',
            'name' => 'State Bank of India (DEMO)',
            'series' => 'EQ',
            'last_price' => 785.0000,
            'previous_close' => 780.0000,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);
    }

    public function test_crit01_two_users_auto_trading_same_candle_receive_independent_orders(): void
    {
        $portfolioService = app(VirtualPortfolioService::class);
        $portfolioA = $portfolioService->getOrCreateDefaultPortfolio($this->userA);
        $portfolioB = $portfolioService->getOrCreateDefaultPortfolio($this->userB);

        $strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        $strategy->update(['is_auto_enabled' => true]);

        $this->seedBuySignalCandles($this->demoStock, '15m', 40, 80.0);
        $finalClose = (float) MarketCandle::query()
            ->where('instrument_id', $this->demoStock->id)
            ->where('timeframe', '15m')
            ->latest('candle_time')
            ->firstOrFail()
            ->close;
        $this->demoStock->update(['last_price' => $finalClose]);

        $auto = app(AutomatedTradingService::class);
        $resA = $auto->evaluateAndExecute($portfolioA, $strategy, $this->demoStock, '15m');
        $resB = $auto->evaluateAndExecute($portfolioB, $strategy, $this->demoStock, '15m');

        $this->assertSame('EXECUTED', $resA['status']);
        $this->assertSame('EXECUTED', $resB['status']);
        $this->assertNotSame($resA['order_id'], $resB['order_id']);
        $this->assertSame(2, PaperOrder::query()->count());
        $this->assertStringStartsWith('auto:'.$portfolioA->id.':', PaperOrder::query()->findOrFail($resA['order_id'])->idempotency_key);
        $this->assertStringStartsWith('auto:'.$portfolioB->id.':', PaperOrder::query()->findOrFail($resB['order_id'])->idempotency_key);

        // Repeat scan for User A on same candle remains idempotent.
        $resARepeat = $auto->evaluateAndExecute($portfolioA->fresh(), $strategy, $this->demoStock, '15m');
        $this->assertNotSame('EXECUTED', $resARepeat['status']);
        $this->assertSame(2, PaperOrder::query()->count());
    }

    public function test_high01_zero_trade_and_insufficient_trade_validations_are_rejected_and_forged_promotion_blocked(): void
    {
        $strategy = TradingStrategy::query()->where('code', 'BOLLINGER_MEAN_REVERSION')->firstOrFail();

        // Seed smooth upward candles so Bollinger never fires => 0 trades.
        $t0 = Carbon::parse('2026-09-01 15:30:00');
        for ($i = 0; $i < 90; $i++) {
            $close = round(85.0 + ($i * 0.2), 2);
            MarketCandle::query()->create([
                'instrument_id' => $this->demoStock->id,
                'timeframe' => '1d',
                'candle_time' => $t0->copy()->addDays($i),
                'open' => $close - 0.1,
                'high' => $close + 0.3,
                'low' => $close - 0.3,
                'close' => $close,
                'volume' => 30000,
                'source' => 'demo_simulated',
                'is_demo' => true,
            ]);
        }

        $experiment = \App\Models\LearningExperiment::query()->create([
            'user_id' => $this->userA->id,
            'strategy_id' => $strategy->id,
            'title' => 'Zero-trade Bollinger test',
            'status' => 'PROPOSED',
            'hypothesis' => 'Should fail because 0 trades executed.',
            'proposed_changes_json' => [
                'baseline_parameters' => $strategy->parameters,
                'candidate_parameters' => array_merge($strategy->parameters, ['rsi_entry_max' => 36.0]),
            ],
            'passed_unseen_validation' => false,
            'requires_manual_approval' => true,
        ]);

        $validator = app(ExperimentValidationService::class);
        $validated = $validator->validateOnUnseenData($experiment, $this->demoStock, '1d');

        $this->assertSame('REJECTED', $validated->status);
        $this->assertFalse($validated->passed_unseen_validation);
        $this->assertNotEmpty($validated->validation_results_json['rejection_reasons']);

        // Even if status/flag were forcibly toggled in DB, promoteExperiment MUST re-check & reject.
        $validated->update(['status' => 'VALIDATED', 'passed_unseen_validation' => true]);
        $this->expectException(InvalidArgumentException::class);
        $validator->promoteExperiment($validated->fresh());
    }

    public function test_high01_insufficient_trades_below_five_are_rejected(): void
    {
        $strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();

        // Seed 90 oscillating bars where OOS window produces < 5 trades.
        $t0 = Carbon::parse('2026-09-01 15:30:00');
        for ($i = 0; $i < 90; $i++) {
            $close = round(85.0 + sin($i * 0.28) * 1.1 + ($i * 0.1), 2);
            MarketCandle::query()->create([
                'instrument_id' => $this->demoStock->id,
                'timeframe' => '1d',
                'candle_time' => $t0->copy()->addDays($i),
                'open' => $close - 0.2,
                'high' => $close + 0.5,
                'low' => $close - 0.5,
                'close' => $close,
                'volume' => 25000,
                'source' => 'demo_simulated',
                'is_demo' => true,
            ]);
        }

        $experiment = \App\Models\LearningExperiment::query()->create([
            'user_id' => $this->userA->id,
            'strategy_id' => $strategy->id,
            'title' => 'Few-trades validation test',
            'status' => 'PROPOSED',
            'hypothesis' => 'Must require >= 5 completed trades.',
            'proposed_changes_json' => [
                'baseline_parameters' => $strategy->parameters,
                'candidate_parameters' => array_merge($strategy->parameters, ['atr_sl_multiplier' => 2.0]),
            ],
            'passed_unseen_validation' => false,
            'requires_manual_approval' => true,
        ]);

        $validated = app(ExperimentValidationService::class)->validateOnUnseenData($experiment, $this->demoStock, '1d');
        $this->assertSame('REJECTED', $validated->status);
        $this->assertFalse($validated->passed_unseen_validation);
    }

    public function test_high02_sell_reservation_partial_fills_cancellation_and_sl_exit_handling(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $engine = app(ManualPaperTradingEngine::class);

        // Buy 5 shares @ ₹90 with SL ₹88.50 => risk <= ₹10.00.
        $engine->placeOrder($portfolio, [
            'instrument_id' => $this->demoStock->id,
            'side' => OrderSide::Buy->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 5,
            'stop_loss_price' => 88.50,
            'target_price' => 98.00,
        ]);

        // Place pending LIMIT SELL for 3 shares @ ₹95.00 => reserves 3 shares (only 2 sellable remain).
        $pendingSell = $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $this->demoStock->id,
            'side' => OrderSide::Sell->value,
            'order_type' => OrderType::Limit->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 3,
            'limit_price' => 95.00,
        ]);

        $position = PaperPosition::query()->where('portfolio_id', $portfolio->id)->firstOrFail();
        $this->assertSame(5, $position->quantity);
        $this->assertSame(3, $position->reserved_quantity);
        $this->assertSame(2, $position->availableSellableQuantity());

        // Attempting another SELL for 3 shares must be REJECTED (only 2 unreserved).
        try {
            $engine->placeOrder($portfolio->fresh(), [
                'instrument_id' => $this->demoStock->id,
                'side' => OrderSide::Sell->value,
                'order_type' => OrderType::Market->value,
                'trading_style' => TradingStyle::Intraday->value,
                'quantity' => 3,
            ]);
            $this->fail('Expected rejection due to reserved SELL quantity.');
        } catch (PaperOrderRejectedException $e) {
            $this->assertStringContainsString('only 2 unreserved shares available', $e->getMessage());
        }

        // Partial fill of 1 share on the pending LIMIT SELL once price reaches ₹95.
        $this->demoStock->update(['last_price' => 95.00]);
        $afterPartial = $engine->fillOpenLimitOrder($pendingSell, 95.00, 1);
        $this->assertSame(OrderStatus::Open, $afterPartial->status);
        $this->assertSame(1, $afterPartial->filled_quantity);

        $position->refresh();
        $this->assertSame(4, $position->quantity);
        $this->assertSame(2, $position->reserved_quantity);
        $this->assertSame(2, $position->availableSellableQuantity());

        // Cancel remaining 2 shares of the limit SELL => releases reservation back to 0.
        $cancelled = $engine->cancelOrder($afterPartial);
        $this->assertSame(OrderStatus::Cancelled, $cancelled->status);
        $position->refresh();
        $this->assertSame(4, $position->quantity);
        $this->assertSame(0, $position->reserved_quantity);

        // Place another pending SELL LIMIT for 2 shares @ ₹99, then trigger protective SL exit @ ₹88.
        $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $this->demoStock->id,
            'side' => OrderSide::Sell->value,
            'order_type' => OrderType::Limit->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 2,
            'limit_price' => 99.00,
        ]);

        $this->demoStock->update(['last_price' => 88.00]);
        $monitor = app(AutomatedTradingService::class)->monitorOpenPositionsAndLimitOrders($portfolio->fresh());
        $this->assertSame(1, $monitor['stop_loss_exits']);

        $position->refresh();
        $this->assertSame(PositionStatus::Closed, $position->status);
        $this->assertSame(0, $position->quantity);
        $this->assertSame(0, $position->reserved_quantity);
    }

    public function test_med01_dynamic_strategy_parameters_affect_calculations_and_reject_invalid_params(): void
    {
        $evaluator = app(StrategySignalEvaluator::class);
        $strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();

        $candles = [];
        $price = 80.0;
        for ($i = 0; $i < 45; $i++) {
            $price += ($i % 2 === 0) ? 0.9 : -0.4;
            $candles[] = [
                'candle_time' => Carbon::parse('2026-12-01 09:15:00')->addMinutes($i * 15)->format('Y-m-d H:i:s'),
                'open' => $price - 0.2,
                'high' => $price + 0.5,
                'low' => $price - 0.5,
                'close' => $price,
                'volume' => 12000,
            ];
        }

        $strategyDefault = $strategy->replicate();
        $strategyDefault->parameters = ['ema_fast' => 9, 'ema_slow' => 21, 'rsi_period' => 14, 'rsi_min' => 50, 'rsi_max' => 70, 'atr_sl_multiplier' => 1.5, 'reward_ratio' => 2.0];
        $sigDefault = $evaluator->evaluate($strategyDefault, $candles, null, '15m');

        $strategyCustom = $strategy->replicate();
        $strategyCustom->parameters = ['ema_fast' => 5, 'ema_slow' => 13, 'rsi_period' => 7, 'rsi_min' => 45, 'rsi_max' => 75, 'atr_sl_multiplier' => 2.5, 'reward_ratio' => 3.0];
        $sigCustom = $evaluator->evaluate($strategyCustom, $candles, null, '15m');

        $this->assertNotEquals($sigDefault['indicators']['ema_fast'], $sigCustom['indicators']['ema_fast']);
        $this->assertNotEquals($sigDefault['indicators']['rsi'], $sigCustom['indicators']['rsi']);

        // Reject unsupported parameters (e.g. adx_min on EMA_RSI_MOMENTUM).
        $badStrategy = $strategy->replicate();
        $badStrategy->parameters = ['adx_min' => 25];
        $this->expectException(InvalidArgumentException::class);
        $evaluator->evaluate($badStrategy, $candles, null, '15m');
    }

    public function test_med03_and_zero_trade_diagnostics_record_reasons_and_charges_consistent_sizing(): void
    {
        $strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();

        // Seed 45 candles on high-priced SBIN (₹785) where BUY signals fire but 1% risk (₹10) => qty = 0.
        $this->seedBuySignalCandles($this->highPriceStock, '15m', 45, 760.0);

        $backtest = app(BacktestService::class)->run($strategy, $this->highPriceStock, '15m', 1000.0, false, 0.30, $this->userA->id);

        $this->assertSame(0, $backtest->total_trades);
        $diag = $backtest->metrics_json['diagnostics'] ?? [];
        $this->assertSame('QUANTITY_ZERO', $diag['zero_trade_status']);
        $this->assertGreaterThan(0, $diag['buy_signals']);
        $this->assertGreaterThan(0, $diag['rejected_zero_quantity']);
        $this->assertStringContainsString('BUY signal', $diag['explanation']);

        // Insufficient data (< 35 bars) records INSUFFICIENT_DATA cleanly.
        $tinyStock = Instrument::query()->create([
            'symbol' => 'TINY', 'exchange' => 'NSE', 'name' => 'Tiny (DEMO)', 'series' => 'EQ',
            'last_price' => 50.0, 'previous_close' => 50.0, 'is_watchlist' => true, 'is_active' => true, 'is_demo_data' => true,
        ]);
        $this->seedBuySignalCandles($tinyStock, '1d', 12, 48.0);
        $tinyBt = app(BacktestService::class)->run($strategy, $tinyStock, '1d', 1000.0, false, 0.30, $this->userA->id);
        $this->assertSame('INSUFFICIENT_DATA', $tinyBt->metrics_json['diagnostics']['zero_trade_status']);
    }

    public function test_self_learning_experiment_proposes_only_strategy_valid_parameters_and_preserves_other_users(): void
    {
        $portfolioService = app(VirtualPortfolioService::class);
        $portfolioA = $portfolioService->getOrCreateDefaultPortfolio($this->userA);

        $bollinger = TradingStrategy::query()->where('code', 'BOLLINGER_MEAN_REVERSION')->firstOrFail();
        $evaluator = app(StrategySignalEvaluator::class);
        $investigator = app(PostTradeInvestigationService::class);

        for ($i = 1; $i <= 2; $i++) {
            $trade = PaperTrade::query()->create([
                'portfolio_id' => $portfolioA->id,
                'instrument_id' => $this->demoStock->id,
                'strategy_id' => $bollinger->id,
                'trading_style' => TradingStyle::Swing->value,
                'quantity' => 2,
                'entry_price' => 90.00,
                'exit_price' => 88.00,
                'stop_loss_price' => 88.00,
                'target_price' => 95.00,
                'gross_pnl' => -4.00,
                'total_charges' => 0.20,
                'net_pnl' => -4.20,
                'return_pct' => -2.33,
                'holding_seconds' => 3600,
                'exit_reason' => 'STOP_LOSS',
                'entered_at' => Carbon::now()->subDays(2),
                'exited_at' => Carbon::now()->subMinutes(10 - $i),
            ]);

            $investigator->investigate($trade);
        }

        $exp = \App\Models\LearningExperiment::query()->where('strategy_id', $bollinger->id)->firstOrFail();
        $candidate = $exp->proposed_changes_json['candidate_parameters'];

        $this->assertArrayNotHasKey('adx_min', $candidate);
        $this->assertArrayNotHasKey('reward_ratio', $candidate);
        $this->assertNotEmpty($exp->proposed_changes_json['parameter_rationale']);
        // Must pass strict schema validation without throwing.
        $resolved = $evaluator->validateParametersForCode('BOLLINGER_MEAN_REVERSION', $candidate);
        $this->assertArrayHasKey('rsi_entry_max', $resolved);
    }

    public function test_fifo_buy_attribution_and_resolved_demo_price_audit_logs_and_ui_controls(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $engine = app(ManualPaperTradingEngine::class);

        $this->actingAs($this->userA);

        // Set user-specific demo quote override while global instrument stays 90.00.
        $this->post('/watchlist/'.$this->demoStock->id.'/demo-price', ['demo_price' => 92.00])->assertRedirect('/dashboard');

        // Two BUY orders (averaging): BUY #1 for 2 shares @ 92, BUY #2 for 1 share @ 94.
        $buy1 = $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $this->demoStock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'stop_loss_price' => 90.00,
        ]);

        $this->post('/watchlist/'.$this->demoStock->id.'/demo-price', ['demo_price' => 94.00])->assertRedirect('/dashboard');
        $buy2 = $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $this->demoStock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 1,
            'stop_loss_price' => 90.00,
        ]);

        // Place LIMIT BUY below LTP and check audit log uses resolved user price (94.00, not global 90.00).
        $openBuyLimit = $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $this->demoStock->id,
            'side' => 'BUY',
            'order_type' => 'LIMIT',
            'trading_style' => 'SWING',
            'quantity' => 1,
            'limit_price' => 88.00,
            'stop_loss_price' => 85.00,
        ]);

        $limitLog = TradeDecisionLog::query()->where('order_id', $openBuyLimit->id)->firstOrFail();
        $this->assertEqualsWithDelta(94.00, (float) $limitLog->market_snapshot['last_price'], 0.0001);

        // Close all 3 INTRADAY shares => FIFO allocation must include both buy1 (qty 2) and buy2 (qty 1).
        $this->post('/watchlist/'.$this->demoStock->id.'/demo-price', ['demo_price' => 96.00])->assertRedirect('/dashboard');
        $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $this->demoStock->id,
            'side' => 'SELL',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 3,
        ]);

        $trade = PaperTrade::query()->where('portfolio_id', $portfolio->id)->firstOrFail();
        $this->assertSame($buy1->id, $trade->buy_order_id);
        $this->assertCount(2, $trade->buy_order_allocations);
        $this->assertSame(2, $trade->buy_order_allocations[0]['quantity']);
        $this->assertSame($buy2->id, $trade->buy_order_allocations[1]['buy_order_id']);
        $this->assertSame(1, $trade->buy_order_allocations[1]['quantity']);

        // Non-admin user must NOT see CSV import controls on dashboard.
        $dashHtml = $this->get('/dashboard')->assertOk();
        $dashHtml->assertDontSee('csvImportCollapse');
    }

    public function test_partial_buy_limit_fill_tracks_and_releases_reserved_cash_cleanly(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $engine = app(ManualPaperTradingEngine::class);

        $buyLimit = $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $this->demoStock->id,
            'side' => 'BUY',
            'order_type' => 'LIMIT',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'limit_price' => 85.00,
            'stop_loss_price' => 81.00,
        ]);

        $portfolio->refresh();
        $initialReserved = (float) $buyLimit->reserved_cash_amount;
        $this->assertGreaterThan(170.0, $initialReserved);
        $this->assertEqualsWithDelta($initialReserved, (float) $portfolio->reserved_cash, 0.01);
        $this->assertEqualsWithDelta(1000.00 - $initialReserved, (float) $portfolio->available_cash, 0.01);

        // Partially fill 1 of 2 shares at 85.00.
        $engine->fillOpenLimitOrder($buyLimit->fresh(), 85.00, 1);

        $buyLimit->refresh();
        $portfolio->refresh();
        $this->assertSame(OrderStatus::Open, $buyLimit->status);
        $this->assertSame(1, (int) $buyLimit->filled_quantity);
        $this->assertGreaterThan(0.0, (float) $buyLimit->reserved_cash_amount);
        $this->assertLessThan($initialReserved, (float) $buyLimit->reserved_cash_amount);
        $this->assertEqualsWithDelta((float) $buyLimit->reserved_cash_amount, (float) $portfolio->reserved_cash, 0.01);

        $position = PaperPosition::query()
            ->where('portfolio_id', $portfolio->id)
            ->where('status', PositionStatus::Open)
            ->firstOrFail();
        $this->assertSame(1, (int) $position->quantity);

        // Cancelling remaining 1 share releases exact remaining reserved_cash_amount.
        $engine->cancelOrder($buyLimit->fresh());
        $buyLimit->refresh();
        $portfolio->refresh();

        $this->assertSame(OrderStatus::Cancelled, $buyLimit->status);
        $this->assertEqualsWithDelta(0.00, (float) $buyLimit->reserved_cash_amount, 0.01);
        $this->assertEqualsWithDelta(0.00, (float) $portfolio->reserved_cash, 0.01);
        $this->assertGreaterThan(900.00, (float) $portfolio->available_cash);
    }

    public function test_ui_renders_diagnostics_learning_diffs_and_hides_disabled_demo_controls(): void
    {
        $this->seedBuySignalCandles($this->highPriceStock, '15m', 45, 760.00);
        $momentum = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();

        // Hide demo price override controls when config disables them (production default).
        config(['trading.allow_demo_price_override' => false]);
        $this->actingAs($this->userA);
        $prodDash = $this->get('/dashboard')->assertOk();
        $prodDash->assertDontSee('Simulate Price');
        $prodDash->assertDontSee('csvImportCollapse');

        // Re-enable demo overrides and verify admin sees both demo controls and CSV upload.
        config(['trading.allow_demo_price_override' => true]);
        $this->actingAs($this->admin);
        $adminDash = $this->get('/dashboard')->assertOk();
        $adminDash->assertSee('Simulate Price');
        $adminDash->assertSee('csvImportCollapse');

        // Zero-trade diagnostics render on /strategies.
        $this->actingAs($this->userA);
        $bt = app(BacktestService::class)->run($momentum, $this->highPriceStock, '15m', null, false, 0.30, $this->userA->id);
        $strategiesHtml = $this->get('/strategies?backtest_id='.$bt->id)->assertOk();
        $strategiesHtml->assertSee('QUANTITY_ZERO');
        $strategiesHtml->assertSee('Qty=0 Rejects:');

        // Learning UI renders parameter rationale, validation rejection reasons, and version history.
        LearningExperiment::query()->create([
            'user_id' => $this->userA->id,
            'strategy_id' => $momentum->id,
            'title' => 'UI Diagnostic Render Experiment',
            'hypothesis' => 'Check parameter diff rendering',
            'proposed_changes_json' => [
                'baseline_parameters' => ['rsi_min' => 50, 'rsi_max' => 70],
                'candidate_parameters' => ['rsi_min' => 52, 'rsi_max' => 68],
                'parameter_rationale' => [
                    [
                        'parameter' => 'rsi_min',
                        'from' => 50,
                        'to' => 52,
                        'reason' => 'Tighten bullish floor',
                    ],
                ],
            ],
            'validation_results_json' => [
                'rejection_reasons' => ['Candidate completed only 0 trade(s); minimum 5 required.'],
            ],
            'status' => 'REJECTED',
        ]);
        ModelVersion::query()->create([
            'strategy_id' => $momentum->id,
            'version' => 'v1.2-audit-test',
            'model_type' => 'RULE_PARAMETER_TUNING',
            'status' => 'PROMOTED',
            'is_validated' => true,
            'is_promoted' => true,
            'hyperparameters' => $momentum->parameters ?? [],
            'validation_metrics' => ['expectancy' => 1.25],
            'validated_at' => Carbon::now(),
            'promoted_at' => Carbon::now(),
        ]);

        $learningHtml = $this->get('/learning')->assertOk();
        $learningHtml->assertSee('Tighten bullish floor');
        $learningHtml->assertSee('minimum 5 required');
        $learningHtml->assertSee('v1.2-audit-test');
    }

    public function test_promoting_validated_experiment_preserves_other_active_users_custom_parameters(): void
    {
        $momentum = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        $baselineParams = array_merge($momentum->parameters ?? [], [
            'atr_sl_multiplier' => 0.6,
            'rsi_min' => 45,
            'rsi_max' => 75,
        ]);
        $momentum->update(['parameters' => $baselineParams]);

        // User B already opted into automation with the baseline strategy before promotion.
        $settingB = UserStrategySetting::query()->create([
            'user_id' => $this->userB->id,
            'strategy_id' => $momentum->id,
            'is_auto_enabled' => true,
            'custom_parameters' => null,
        ]);

        // Seed 260 15m candles where candidate strictly beats baseline on >= 5 trades.
        $t0 = Carbon::parse('2026-11-01 09:15:00');
        $price = 80.0;
        for ($i = 0; $i < 260; $i++) {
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

        $experimentA = LearningExperiment::query()->create([
            'user_id' => $this->userA->id,
            'strategy_id' => $momentum->id,
            'title' => 'Preserve Other User Custom Parameters Test',
            'hypothesis' => 'Widen ATR SL to avoid premature stop-outs',
            'proposed_changes_json' => [
                'baseline_parameters' => $baselineParams,
                'candidate_parameters' => array_merge($baselineParams, [
                    'atr_sl_multiplier' => 1.5,
                    'reward_ratio' => 1.5,
                ]),
            ],
            'status' => 'PROPOSED',
        ]);

        $validator = app(ExperimentValidationService::class);
        $experimentA = $validator->validateOnUnseenData($experimentA, $this->demoStock, '15m');
        $this->assertSame('VALIDATED', $experimentA->status);

        $this->actingAs($this->admin);
        $this->post('/learning/experiments/'.$experimentA->id.'/promote')->assertRedirect('/learning');

        // Global strategy updated for Admin / future users, while User B's active custom_parameters snapshot retains baseline.
        $this->assertEqualsWithDelta(1.5, (float) $momentum->fresh()->parameters['atr_sl_multiplier'], 0.001);
        $this->assertNotNull($settingB->fresh()->custom_parameters);
        $this->assertEqualsWithDelta(0.6, (float) $settingB->fresh()->custom_parameters['atr_sl_multiplier'], 0.001);
    }

    private function seedBuySignalCandles(Instrument $instrument, string $timeframe, int $bars, float $startPrice): void
    {
        $price = $startPrice;
        $t0 = Carbon::parse('2026-12-01 09:15:00');
        for ($i = 0; $i < $bars; $i++) {
            if ($i < 16) {
                $price -= ($i % 3 === 0) ? -0.2 : 0.6;
            } else {
                $price += ($i % 2 === 0) ? 1.1 : -0.6;
            }

            MarketCandle::query()->create([
                'instrument_id' => $instrument->id,
                'timeframe' => $timeframe,
                'candle_time' => $timeframe === '1d' ? $t0->copy()->addDays($i) : $t0->copy()->addMinutes($i * 15),
                'open' => round($price - 0.3, 2),
                'high' => round($price + 0.6, 2),
                'low' => round($price - 0.6, 2),
                'close' => round($price, 2),
                'volume' => 15000 + ($i * 100),
                'source' => 'demo_simulated',
                'is_demo' => true,
            ]);
        }
    }
}
