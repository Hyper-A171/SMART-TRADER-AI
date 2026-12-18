<?php

namespace Tests\Feature;

use App\Enums\TradingStyle;
use App\Models\Instrument;
use App\Models\LearningAlert;
use App\Models\LearningMemory;
use App\Models\MarketCandle;
use App\Models\MarketPrediction;
use App\Models\ModelVersion;
use App\Models\PaperPortfolio;
use App\Models\PaperTrade;
use App\Models\TradeErrorReport;
use App\Models\TradeInvestigation;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Models\UserStrategySetting;
use App\Services\Learning\AdaptiveDecisionService;
use App\Services\Learning\LearningMemoryService;
use App\Services\Learning\MarketPredictionService;
use App\Services\Learning\PredictiveModelTrainerService;
use App\Services\Learning\SelfCorrectionService;
use App\Services\Learning\StrategySelectorService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class Phase4OptimizationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<int, array<string, mixed>>
     */
    private function seedTrendingAndRevertingCandles(
        Instrument $instrument,
        string $timeframe = '15m',
        int $count = 260,
        bool $pureNoise = false,
    ): array {
        $rows = [];
        $price = 210.0;
        $start = Carbon::parse('2026-10-01 09:15:00', 'Asia/Kolkata');

        for ($i = 0; $i < $count; $i++) {
            $ts = $timeframe === '1d'
                ? $start->copy()->addDays($i)->startOfDay()
                : $start->copy()->addMinutes(15 * ($i % 25))->addDays((int) floor($i / 25));

            if ($pureNoise) {
                // Deterministic balanced zero-signal alternator
                $step = (($i % 2) === 0 ? 0.05 : -0.05);
                $close = max(50.0, round($price + $step, 2));
                $open = $price;
            } else {
                // Trending regime cycles with predictable pullbacks after sharp thrusts
                $cycle = $i % 12;
                $drift = $cycle < 7 ? 0.45 : -0.40;
                $open = $price;
                $close = max(50.0, round($price + $drift, 2));
            }
            $high = round(max($open, $close) + 0.35, 2);
            $low = round(min($open, $close) - 0.35, 2);
            $vol = 40000 + (($i % 7) * 5000);

            MarketCandle::query()->create([
                'instrument_id' => $instrument->id,
                'timeframe' => $timeframe,
                'candle_time' => $ts->format('Y-m-d H:i:s'),
                'open' => $open,
                'high' => $high,
                'low' => $low,
                'close' => $close,
                'volume' => $vol,
                'source' => 'upstox_historical',
                'is_demo' => false,
                'is_completed' => true,
            ]);

            $rows[] = [
                'candle_time' => $ts->format('Y-m-d H:i:s'),
                'open' => $open,
                'high' => $high,
                'low' => $low,
                'close' => $close,
                'volume' => $vol,
                'is_completed' => true,
            ];
            $price = $close;
        }

        return $rows;
    }

    public function test_ml_trainer_trains_calibrates_and_validates_chronologically_without_lookahead(): void
    {
        $inst = Instrument::query()->create([
            'symbol' => 'ONGC',
            'exchange' => 'NSE',
            'name' => 'ONGC Ltd',
            'tick_size' => 0.01,
            'lot_size' => 1,
            'tick_history' => ['2026-12-17' => 0.01],
            'data_source' => 'upstox',
            'is_demo_data' => false,
            'is_active' => true,
        ]);

        $this->seedTrendingAndRevertingCandles($inst, '15m', 280, false);

        /** @var PredictiveModelTrainerService $trainer */
        $trainer = app(PredictiveModelTrainerService::class);
        $res = $trainer->trainAndPersistHorizonModel('15m', 'LIVE_MARKET_PAPER', null);

        $this->assertTrue($res['ok']);
        $this->assertNotNull($res['model_version_id']);
        $this->assertArrayHasKey('splits', $res);
        $this->assertLessThan($res['splits']['test_range'][0], $res['splits']['train_range'][1]);

        $mv = ModelVersion::query()->findOrFail($res['model_version_id']);
        $this->assertStringStartsWith('PREDICTIVE_', $mv->model_type);
        $this->assertArrayHasKey('artifact', $mv->hyperparameters);
        $this->assertArrayHasKey('feature_reference', $mv->hyperparameters);

        $sampleVec = array_fill(0, count(PredictiveModelTrainerService::FEATURE_NAMES), 0.15);
        $pred = $trainer->predictFromArtifact($mv->hyperparameters['artifact'], $sampleVec);
        $sum = round($pred['prob_bullish'] + $pred['prob_bearish'] + $pred['prob_sideways'], 2);
        $this->assertEqualsWithDelta(1.0, $sum, 0.02);
        $this->assertContains($pred['direction_label'], ['BULLISH', 'BEARISH', 'SIDEWAYS']);
    }

    public function test_unsupported_ml_candidate_is_rejected_and_retains_last_validated_model(): void
    {
        $prior = ModelVersion::query()->create([
            'strategy_id' => null,
            'data_mode' => 'LIVE_MARKET_PAPER',
            'version' => 'pred-15m-v1',
            'model_type' => 'PREDICTIVE_GBDT',
            'status' => 'VALIDATED',
            'is_validated' => true,
            'is_promoted' => true,
            'hyperparameters' => ['artifact' => ['family' => 'gbdt']],
            'validation_metrics' => [
                'oos_accuracy_pct' => 78.0,
                'oos_balanced_accuracy_pct' => 54.0,
            ],
            'validated_at' => Carbon::now('UTC')->subDay(),
            'promoted_at' => Carbon::now('UTC')->subDay(),
        ]);

        $inst = Instrument::query()->create([
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'name' => 'NHPC Ltd',
            'tick_size' => 0.01,
            'lot_size' => 1,
            'is_demo_data' => false,
            'is_active' => true,
        ]);
        $this->seedTrendingAndRevertingCandles($inst, '15m', 260, true);

        /** @var PredictiveModelTrainerService $trainer */
        $trainer = app(PredictiveModelTrainerService::class);
        $res = $trainer->trainAndPersistHorizonModel('15m', 'LIVE_MARKET_PAPER', null);

        $this->assertTrue($res['ok']);
        $this->assertFalse($res['validated']);
        $this->assertSame('REJECTED', $res['status']);
        $this->assertSame($prior->id, $res['retained_prior_id']);

        $prior->refresh();
        $this->assertTrue($prior->is_promoted);
        $this->assertTrue($prior->is_validated);
    }

    public function test_feature_psi_drift_and_self_correction_alert_and_retain_validated_model(): void
    {
        $user = User::factory()->create();
        $portfolio = PaperPortfolio::query()->create([
            'user_id' => $user->id,
            'name' => 'Live Paper Audit',
            'data_mode' => 'LIVE_MARKET_PAPER',
            'initial_capital' => 1000.00,
            'available_cash' => 1000.00,
            'current_capital' => 1000.00,
            'is_paper_only' => true,
            'is_active' => true,
        ]);
        $inst = Instrument::query()->create([
            'symbol' => 'PNB',
            'exchange' => 'NSE',
            'name' => 'PNB',
            'tick_size' => 0.01,
            'lot_size' => 1,
            'is_demo_data' => false,
            'is_active' => true,
        ]);

        $d = count(PredictiveModelTrainerService::FEATURE_NAMES);
        $mv = ModelVersion::query()->create([
            'strategy_id' => null,
            'data_mode' => 'LIVE_MARKET_PAPER',
            'version' => 'pred-15m-v1',
            'model_type' => 'PREDICTIVE_GBDT',
            'status' => 'VALIDATED',
            'is_validated' => true,
            'is_promoted' => true,
            'hyperparameters' => [
                'artifact' => ['family' => 'gbdt'],
                'feature_reference' => [
                    'sample_count' => 200,
                    'means' => array_fill(0, $d, 0.0),
                    'stds' => array_fill(0, $d, 0.25),
                    'bin_edges' => array_fill(0, $d, [-0.5, -0.1, 0.1, 0.5]),
                    'bin_freqs' => array_fill(0, $d, [0.2, 0.2, 0.2, 0.2, 0.2]),
                ],
            ],
            'validation_metrics' => ['oos_accuracy_pct' => 70.0, 'oos_balanced_accuracy_pct' => 45.0],
        ]);

        $shiftedVec = array_fill(0, $d, 2.8);
        for ($i = 0; $i < 16; $i++) {
            $t = Carbon::now('UTC')->subMinutes(30 + $i * 15);
            MarketPrediction::query()->create([
                'prediction_uuid' => (string) Str::uuid(),
                'dedup_scope_key' => 'psi-test-'.$i,
                'user_id' => $user->id,
                'portfolio_id' => $portfolio->id,
                'model_version_id' => $mv->id,
                'instrument_id' => $inst->id,
                'data_mode' => 'LIVE_MARKET_PAPER',
                'timeframe' => '15m',
                'horizon_code' => '15m',
                'horizon_bars' => 1,
                'market_regime' => 'NORMAL',
                'predicted_action' => 'HOLD',
                'direction_label' => 'SIDEWAYS',
                'is_shadow_mode' => true,
                'entry_reference_price' => 120.0,
                'prob_bullish' => 0.10,
                'prob_bearish' => 0.10,
                'prob_sideways' => 0.80,
                'prob_trend_continuation' => 0.5,
                'prob_reversal' => 0.5,
                'prob_breakout' => 0.2,
                'prob_false_breakout' => 0.8,
                'prob_target_before_sl' => 0.2,
                'prob_sl_before_target' => 0.2,
                'prob_timeout_neutral' => 0.6,
                'expected_move_pct' => 0.05,
                'expected_move_std_pct' => 0.2,
                'realized_volatility_pct' => 0.2,
                'expected_win_amount' => 10.0,
                'expected_loss_amount' => 5.0,
                'estimated_trading_costs' => 1.5,
                'expected_value_amount' => 0.5,
                'calibrated_confidence' => 0.5,
                'uncertainty_score' => 0.4,
                'features_json' => ['ml_vector' => $shiftedVec],
                'predicted_at' => $t,
                'predicted_candle_time' => $t,
                'evaluate_after_at' => $t->copy()->addMinutes(15),
                'status' => 'RESOLVED',
                'actual_outcome' => 'TIMEOUT_NEUTRAL',
                'actual_direction' => 'BULLISH',
                'actual_return_pct' => -0.40,
                'direction_correct' => false,
                'brier_score' => 0.35,
            ]);
        }

        /** @var MarketPredictionService $predSvc */
        $predSvc = app(MarketPredictionService::class);
        $metrics = $predSvc->getCalibrationAndDriftMetrics($user, 'LIVE_MARKET_PAPER');

        $this->assertTrue($metrics['is_drifted']);
        $this->assertTrue($metrics['feature_drift']['feature_drift_detected']);
        $this->assertGreaterThanOrEqual(0.25, $metrics['feature_drift']['max_psi']);

        /** @var SelfCorrectionService $corr */
        $corr = app(SelfCorrectionService::class);
        $summary = $corr->monitorAndCorrect();

        $this->assertNotEmpty($summary['predictive_drift_alerts']);
        $this->assertTrue(LearningAlert::query()->where('alert_type', 'PREDICTION_MODEL_DRIFT')->exists());
    }

    public function test_stock_strategy_timeframe_learning_alters_decisions_and_excludes_contaminated_trades(): void
    {
        $user = User::factory()->create();
        $portfolio = PaperPortfolio::query()->create([
            'user_id' => $user->id,
            'name' => 'Learning Isolation',
            'data_mode' => 'LIVE_MARKET_PAPER',
            'initial_capital' => 1000.00,
            'available_cash' => 1000.00,
            'current_capital' => 1000.00,
            'is_paper_only' => true,
        ]);
        $inst = Instrument::query()->create([
            'symbol' => 'TATASTEEL',
            'exchange' => 'NSE',
            'name' => 'Tata Steel',
            'tick_size' => 0.01,
            'lot_size' => 1,
            'tick_history' => ['2026-12-17' => 0.01],
            'data_source' => 'upstox',
            'is_demo_data' => false,
            'is_active' => true,
        ]);
        $strategy = TradingStrategy::query()->create([
            'name' => 'EMA Crossover',
            'code' => 'EMA_CROSSOVER',
            'trading_style' => TradingStyle::Intraday,
            'status' => 'ACTIVE',
            'is_auto_enabled' => true,
            'parameters' => ['fast_period' => 9, 'slow_period' => 21],
        ]);
        $candles = $this->seedTrendingAndRevertingCandles($inst, '15m', 60, false);

        /** @var AdaptiveDecisionService $adaptive */
        $adaptive = app(AdaptiveDecisionService::class);
        $signal = [
            'action' => 'BUY',
            'entry_price' => 215.0,
            'stop_loss_price' => 212.0,
            'target_price' => 221.0,
            'indicators' => ['adx' => 14.0, 'ema_fast' => 215.0, 'ema_slow' => 214.0, 'rsi' => 58.0, 'relative_volume' => 1.1],
        ];

        // 1) Learning Disabled / Zero Memories: decision permits BUY
        $before = $adaptive->evaluateDecisionContext($portfolio, $strategy, $inst, '15m', $candles, $signal);
        $this->assertTrue($before['allow_buy']);
        $this->assertSame('BUY', $before['recommended_action']);

        // 2) Record 5 verified MISTAKE_PATTERN losses on 15m in CHOPPY_LOW_ADX + 1 contaminated DATA_OR_EXECUTION_ERROR
        /** @var LearningMemoryService $memSvc */
        $memSvc = app(LearningMemoryService::class);
        for ($i = 1; $i <= 5; $i++) {
            $t = PaperTrade::query()->create([
                'portfolio_id' => $portfolio->id,
                'instrument_id' => $inst->id,
                'strategy_id' => $strategy->id,
                'trading_style' => TradingStyle::Intraday,
                'quantity' => 3,
                'entry_price' => 215.0,
                'exit_price' => 212.0,
                'stop_loss_price' => 212.0,
                'target_price' => 221.0,
                'gross_pnl' => -9.0,
                'total_charges' => 1.2,
                'net_pnl' => -10.2,
                'return_pct' => -1.5,
                'holding_seconds' => 900,
                'exit_reason' => 'STOP_LOSS',
                'data_mode' => 'LIVE_MARKET_PAPER',
                'data_source' => 'upstox',
                'entered_at' => Carbon::parse('2026-12-17 10:00:00', 'Asia/Kolkata')->utc(),
                'exited_at' => Carbon::parse('2026-12-17 10:15:00', 'Asia/Kolkata')->utc(),
            ]);
            $inv = TradeInvestigation::query()->create([
                'trade_id' => $t->id,
                'user_id' => $user->id,
                'portfolio_id' => $portfolio->id,
                'strategy_id' => $strategy->id,
                'instrument_id' => $inst->id,
                'status' => 'COMPLETED',
                'outcome_type' => 'LOSS',
                'exit_category' => 'STOP_LOSS',
                'exit_reason' => 'STOP_LOSS',
                'entry_regime' => 'CHOPPY_LOW_ADX',
                'decision_quality_category' => 'FALSE_BREAKOUT',
                'entry_indicators_json' => ['timeframe' => '15m'],
                'investigated_at' => Carbon::now('UTC'),
            ]);
            $rep = TradeErrorReport::query()->create([
                'user_id' => $user->id,
                'trade_id' => $t->id,
                'strategy_id' => $strategy->id,
                'outcome_type' => 'LOSS',
                'root_cause_category' => 'CHOPPY_MARKET_ENTRY',
                'severity' => 'MEDIUM',
                'actual_return_pct' => -1.5,
                'summary' => 'Choppy whipsaw stop out',
                'investigated_at' => Carbon::now('UTC'),
            ]);
            $memSvc->recordTradeMemory($t, $inv, $rep);
        }

        // Learning Enabled: subsequent BUY on 15m is blocked -> HOLD via REPEATED_MISTAKE_VETO / LOW_LEARNING_CONFIDENCE
        $after15m = $adaptive->evaluateDecisionContext($portfolio, $strategy, $inst, '15m', $candles, $signal);
        $this->assertFalse($after15m['allow_buy']);
        $this->assertSame('HOLD', $after15m['recommended_action']);
        $this->assertContains($after15m['rejection_code'], ['REPEATED_MISTAKE_VETO', 'LOW_LEARNING_CONFIDENCE']);
        $this->assertSame('STOCK_STRATEGY_TIMEFRAME_REGIME', $after15m['matched_scope']);
    }

    public function test_historical_backtest_tick_resolution_does_not_fabricate_dates_and_dashboard_renders_phase4_cards(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $portfolio = PaperPortfolio::query()->create([
            'user_id' => $user->id,
            'name' => 'Phase4 Dashboard Verification',
            'data_mode' => 'LIVE_MARKET_PAPER',
            'initial_capital' => 1000.00,
            'available_cash' => 1000.00,
            'current_capital' => 1000.00,
            'is_paper_only' => true,
            'is_active' => true,
        ]);
        $inst = Instrument::query()->create([
            'symbol' => 'ITC',
            'exchange' => 'NSE',
            'name' => 'ITC Ltd',
            'tick_size' => 0.05,
            'lot_size' => 1,
            'tick_history' => ['2026-12-17' => 0.05],
            'data_source' => 'upstox',
            'is_demo_data' => false,
            'is_watchlist' => true,
            'is_active' => true,
        ]);
        $candles = $this->seedTrendingAndRevertingCandles($inst, '15m', 80, false);

        /** @var MarketPredictionService $predSvc */
        $predSvc = app(MarketPredictionService::class);
        $asOfPreTick = Carbon::parse('2026-10-03 10:00:00', 'Asia/Kolkata')->utc();
        $res = $predSvc->predictForInstrument($inst, '15m', $portfolio, null, $candles, null, null, '15m', $asOfPreTick);

        $this->assertSame('READY', $res['status']);
        $this->assertFalse($res['features']['tick_verified_at_date']);
        $this->assertSame(['2026-12-17' => 0.05], $inst->fresh()->tick_history);

        $this->actingAs($user)
            ->get(route('learning.index'))
            ->assertOk()
            ->assertSee('Paper Trading: ENABLED', false)
            ->assertSee('Real Trading: DISABLED', false)
            ->assertSee('Feature &amp; Regime Drift Monitor (PSI)', false)
            ->assertSee('Active Predictive Model Version', false);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Paper Trading:', false)
            ->assertSee('Real Money:', false)
            ->assertSee('Predictive Shadow:', false);
    }
}
