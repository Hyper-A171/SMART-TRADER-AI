<?php

namespace Tests\Feature;

use App\Enums\OrderSide;
use App\Enums\OrderType;
use App\Enums\TradingStyle;
use App\Models\Instrument;
use App\Models\LearningAlert;
use App\Models\LearningExperiment;
use App\Models\MarketCandle;
use App\Models\ModelVersion;
use App\Models\PaperTrade;
use App\Models\TradeErrorReport;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Services\Learning\ExperimentValidationService;
use App\Services\Learning\PostTradeInvestigationService;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class SelfLearningSystemTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Instrument $instrument;

    private TradingStrategy $strategy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TradingStrategySeeder::class);
        $this->user = User::factory()->create();
        $this->strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();

        $this->instrument = Instrument::query()->create([
            'symbol' => 'ITC',
            'exchange' => 'NSE',
            'name' => 'ITC Limited (DEMO)',
            'series' => 'EQ',
            'last_price' => 200.0000,
            'previous_close' => 198.0000,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        for ($i = 0; $i < 80; $i++) {
            $wave = sin($i * 0.35) * 6.0;
            $close = round(190.0 + ($i * 0.25) + $wave, 2);
            $open = round($close - 0.5, 2);
            MarketCandle::query()->create([
                'instrument_id' => $this->instrument->id,
                'timeframe' => '1d',
                'candle_time' => Carbon::parse('2026-09-01 15:30:00')->addDays($i),
                'open' => $open,
                'high' => round(max($open, $close) + 1.2, 2),
                'low' => round(min($open, $close) - 1.2, 2),
                'close' => $close,
                'volume' => 50000,
                'source' => 'demo_simulated',
                'is_demo' => true,
            ]);
        }
    }

    public function test_completed_trade_automatically_triggers_post_trade_investigation_report(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);
        $engine = app(ManualPaperTradingEngine::class);

        $engine->placeOrder($portfolio, [
            'instrument_id' => $this->instrument->id,
            'strategy_id' => $this->strategy->id,
            'side' => OrderSide::Buy->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 2,
            'stop_loss_price' => 196.00,
            'target_price' => 208.00,
        ]);

        // Drop price to trigger losing sell.
        $this->instrument->update(['last_price' => 196.00]);

        $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $this->instrument->id,
            'strategy_id' => $this->strategy->id,
            'side' => OrderSide::Sell->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 2,
            'exit_reason' => 'STOP_LOSS',
        ]);

        $trade = PaperTrade::query()->firstOrFail();
        $report = TradeErrorReport::query()->where('trade_id', $trade->id)->first();

        $this->assertNotNull($report);
        $this->assertSame('LOSS', $report->outcome_type);
        $this->assertNotNull($report->predicted_return_pct);
        $this->assertLessThan(0.0, (float) $report->actual_return_pct);
        $this->assertGreaterThanOrEqual(1, LearningAlert::query()->where('error_report_id', $report->id)->count());
    }

    public function test_repeated_losses_propose_experiment_which_cannot_be_promoted_without_unseen_validation(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);
        $investigator = app(PostTradeInvestigationService::class);

        // Create two losing stop-loss trades on the same strategy to trigger repeated pattern detection.
        for ($i = 1; $i <= 2; $i++) {
            $trade = PaperTrade::query()->create([
                'portfolio_id' => $portfolio->id,
                'instrument_id' => $this->instrument->id,
                'strategy_id' => $this->strategy->id,
                'trading_style' => TradingStyle::Intraday->value,
                'quantity' => 2,
                'entry_price' => 200.00,
                'exit_price' => 196.00,
                'stop_loss_price' => 196.00,
                'target_price' => 208.00,
                'gross_pnl' => -8.00,
                'total_charges' => 0.40,
                'net_pnl' => -8.40,
                'return_pct' => -2.10,
                'holding_seconds' => 600,
                'exit_reason' => 'STOP_LOSS',
                'entered_at' => Carbon::now()->subMinutes(20),
                'exited_at' => Carbon::now()->subMinutes(10 - $i),
            ]);

            $investigator->investigate($trade);
        }

        $experiment = LearningExperiment::query()->where('strategy_id', $this->strategy->id)->first();
        $this->assertNotNull($experiment);
        $this->assertSame('PROPOSED', $experiment->status);
        $this->assertFalse($experiment->passed_unseen_validation);
        $this->assertTrue($experiment->requires_manual_approval);

        // Attempting promotion before unseen validation MUST throw an exception.
        $this->expectException(InvalidArgumentException::class);
        app(ExperimentValidationService::class)->promoteExperiment($experiment);
    }

    public function test_unseen_validation_and_manual_promotion_gate_works_cleanly(): void
    {
        $validationStock = Instrument::query()->create([
            'symbol' => 'NHPCTEST',
            'exchange' => 'NSE',
            'name' => 'NHPC Test (DEMO)',
            'series' => 'EQ',
            'last_price' => 90.0000,
            'previous_close' => 89.0000,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        $this->strategy->update([
            'parameters' => array_merge($this->strategy->parameters, [
                'atr_sl_multiplier' => 0.6,
                'rsi_min' => 45,
                'rsi_max' => 75,
            ]),
        ]);

        $t0 = Carbon::parse('2026-10-01 09:15:00');
        $price = 80.0;
        for ($i = 0; $i < 480; $i++) {
            $phase = $i % 9;
            $delta = match ($phase) {
                0 => 0.9, 1 => 0.8, 2 => 0.7, 3 => -0.9, 4 => 0.8, 5 => 0.9, 6 => -0.8, 7 => 0.6, default => -0.5,
            };
            $price = round($price + $delta, 2);
            $open = round($price - ($delta * 0.4), 2);
            MarketCandle::query()->create([
                'instrument_id' => $validationStock->id,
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

        $experiment = LearningExperiment::query()->create([
            'user_id' => $this->user->id,
            'strategy_id' => $this->strategy->id,
            'title' => 'Tune ATR multiplier',
            'status' => 'PROPOSED',
            'hypothesis' => 'Test candidate parameters on unseen 15m candles.',
            'proposed_changes_json' => [
                'baseline_parameters' => $this->strategy->parameters,
                'candidate_parameters' => array_merge($this->strategy->parameters, [
                    'atr_sl_multiplier' => 1.5,
                    'reward_ratio' => 1.5,
                ]),
            ],
            'passed_unseen_validation' => false,
            'requires_manual_approval' => true,
        ]);

        $validator = app(ExperimentValidationService::class);
        $validated = $validator->validateExperimentWithWalkForward($experiment, $validationStock, '15m');

        $this->assertSame('VALIDATED', $validated->status);
        $this->assertTrue($validated->passed_unseen_validation);
        $this->assertNotNull($validated->candidate_model_version_id);
        $this->assertNotNull($validated->validation_results_json);
        $this->assertGreaterThanOrEqual(10, $validated->validation_results_json['candidate']['total_trades']);

        $promoted = $validator->promoteExperiment($validated->fresh());
        $this->assertSame('PROMOTED', $promoted->status);
        $this->assertTrue(ModelVersion::query()->whereKey($promoted->candidate_model_version_id)->firstOrFail()->is_promoted);
        $this->assertEqualsWithDelta(1.5, (float) $this->strategy->fresh()->parameters['atr_sl_multiplier'], 0.001);
    }

    public function test_calculation_discrepancy_is_detected_and_alerted(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);

        $corruptedTrade = PaperTrade::query()->create([
            'portfolio_id' => $portfolio->id,
            'instrument_id' => $this->instrument->id,
            'strategy_id' => $this->strategy->id,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 2,
            'entry_price' => 200.00,
            'exit_price' => 205.00,
            'gross_pnl' => 50.00, // Deliberate calculation error (should be 10.00)
            'total_charges' => 0.50,
            'net_pnl' => 49.50,
            'return_pct' => 12.375,
            'holding_seconds' => 300,
            'exit_reason' => 'MANUAL_SELL',
            'entered_at' => Carbon::now()->subMinutes(10),
            'exited_at' => Carbon::now(),
        ]);

        $report = app(PostTradeInvestigationService::class)->investigate($corruptedTrade);

        $this->assertSame('CALCULATION_DISCREPANCY', $report->root_cause_category);
        $this->assertSame('HIGH', $report->severity);
        $this->assertSame(1, LearningAlert::query()->where('alert_type', 'CALCULATION_ERROR')->count());
    }

    public function test_learning_dashboard_and_mark_alert_read_routes(): void
    {
        $alert = LearningAlert::query()->create([
            'user_id' => $this->user->id,
            'strategy_id' => $this->strategy->id,
            'alert_type' => 'TRADE_LOSS_DIAGNOSIS',
            'severity' => 'MEDIUM',
            'title' => 'Sample Alert',
            'message' => 'Test alert message',
            'is_read' => false,
        ]);

        $this->actingAs($this->user);
        $this->get('/learning')->assertOk()->assertSee('Sample Alert');

        $this->post('/learning/alerts/'.$alert->id.'/read')->assertRedirect('/learning');
        $this->assertTrue($alert->fresh()->is_read);
    }
}
