<?php

namespace Tests\Feature;

use App\Enums\TradingStyle;
use App\Models\Instrument;
use App\Models\LearningExperiment;
use App\Models\LearningMemory;
use App\Models\MarketCandle;
use App\Models\ModelVersion;
use App\Models\PaperOrder;
use App\Models\PaperPortfolio;
use App\Models\PaperTrade;
use App\Models\TradeDecisionLog;
use App\Models\TradeInvestigation;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Services\Learning\AdaptiveDecisionService;
use App\Services\Learning\ExperimentValidationService;
use App\Services\Learning\LearningMemoryService;
use App\Services\Learning\LearningPatternService;
use App\Services\Learning\PaperLearningService;
use App\Services\Learning\ParameterOptimizationService;
use App\Services\Learning\PostTradeInvestigationService;
use App\Services\Learning\SelfCorrectionService;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdvancedSelfLearningEngineTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private PaperPortfolio $livePortfolio;

    private PaperPortfolio $demoPortfolio;

    private TradingStrategy $strategy;

    private Instrument $liveInstrument;

    private Instrument $demoInstrument;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TradingStrategySeeder::class);
        $this->admin = User::factory()->admin()->create();
        $vpf = app(VirtualPortfolioService::class);
        $this->demoPortfolio = $vpf->getOrCreateDefaultPortfolio($this->admin);
        $this->livePortfolio = $vpf->getOrCreateLiveMarketPaperPortfolio($this->admin);
        $this->strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();

        $this->liveInstrument = Instrument::query()->create([
            'symbol' => 'ADVSBIN',
            'exchange' => 'NSE',
            'name' => 'Adv SBI',
            'series' => 'EQ',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|ADVSBIN',
            'last_price' => 110.0,
            'previous_close' => 108.0,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);

        $this->demoInstrument = Instrument::query()->create([
            'symbol' => 'ADVDEMO',
            'exchange' => 'NSE',
            'name' => 'Adv Demo',
            'series' => 'EQ',
            'provider_code' => 'demo',
            'provider_instrument_id' => 'DEMO|ADVDEMO',
            'last_price' => 110.0,
            'previous_close' => 108.0,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);
    }

    public function test_post_trade_investigation_classifies_decision_quality_and_reassesses_unknown(): void
    {
        $trade = PaperTrade::query()->create([
            'portfolio_id' => $this->livePortfolio->id,
            'strategy_id' => $this->strategy->id,
            'instrument_id' => $this->liveInstrument->id,
            'trading_style' => TradingStyle::Intraday->value,
            'data_mode' => 'LIVE_MARKET_PAPER',
            'quantity' => 2,
            'entry_price' => 100.0,
            'exit_price' => 106.0,
            'gross_pnl' => 12.0,
            'total_charges' => 1.0,
            'net_pnl' => 11.0,
            'return_pct' => 5.5,
            'entered_at' => Carbon::parse('2026-12-01 05:00:00', 'UTC'),
            'exited_at' => Carbon::parse('2026-12-01 06:00:00', 'UTC'),
            'exit_reason' => 'TARGET_HIT',
        ]);

        $svc = app(PostTradeInvestigationService::class);
        $report = $svc->investigate($trade);

        $inv = TradeInvestigation::query()->where('trade_id', $trade->id)->firstOrFail();
        $this->assertNotNull($report);
        // Without candles yet, insufficient history yields INSUFFICIENT_DATA / UNKNOWN
        $this->assertSame('UNKNOWN', $inv->decision_quality_category);
        $this->assertIsArray($inv->math_evidence_json);
        $this->assertNotNull($inv->bayesian_posterior_prob);

        // Now ingest real completed 15m candles up to trade entry/exit
        $this->seedTrendingCandles($this->liveInstrument, '15m', 45, false, Carbon::parse('2026-12-01 04:00:00', 'Asia/Kolkata'));
        $reassessed = $svc->reassessUnknownInvestigations(10);
        $this->assertSame(1, $reassessed);

        $inv->refresh();
        $this->assertSame('COMPLETED', $inv->status);
        $this->assertSame('SUCCESSFUL_REPEATABLE', $inv->decision_quality_category);
        $this->assertNotNull($inv->reassessed_at);
    }

    public function test_permanent_learning_memory_is_strictly_isolated_by_data_mode(): void
    {
        $memorySvc = app(LearningMemoryService::class);

        $memorySvc->recordLifecycleEvent(
            memoryType: 'MISTAKE_PATTERN',
            memoryKey: sprintf('trade:%d:%d:%d:CHOPPY_LOW_ADX', $this->demoPortfolio->id, $this->strategy->id, $this->demoInstrument->id),
            userId: $this->admin->id,
            portfolioId: $this->demoPortfolio->id,
            dataMode: 'DEMO',
            strategyId: $this->strategy->id,
            instrumentId: $this->demoInstrument->id,
            strategyVersionId: null,
            experimentId: null,
            notes: 'Demo choppy regime negative expectation sample',
            evidence: [
                'market_regime' => 'CHOPPY_LOW_ADX',
                'sample_size' => 12,
                'win_count' => 2,
                'loss_count' => 10,
                'posterior_win_prob' => 0.25,
                'confidence_low' => 0.08,
                'confidence_high' => 0.42,
                'expectancy' => -8.0,
            ]
        );

        $liveContext = $memorySvc->queryContextMemory(
            portfolio: $this->livePortfolio,
            strategy: $this->strategy,
            instrument: $this->liveInstrument,
            regime: 'CHOPPY_LOW_ADX',
        );
        $demoContext = $memorySvc->queryContextMemory(
            portfolio: $this->demoPortfolio,
            strategy: $this->strategy,
            instrument: $this->demoInstrument,
            regime: 'CHOPPY_LOW_ADX',
        );

        $this->assertFalse($liveContext['has_memory']);
        $this->assertSame(0, $liveContext['sample_size']);
        $this->assertTrue($demoContext['has_memory']);
        $this->assertSame(12, $demoContext['sample_size']);
    }

    public function test_adaptive_decision_service_computes_calibrated_confidence_and_downgrades_negative_regime_to_hold(): void
    {
        $memorySvc = app(LearningMemoryService::class);
        $memorySvc->recordLifecycleEvent(
            memoryType: 'MISTAKE_PATTERN',
            memoryKey: sprintf('trade:%d:%d:%d:CHOPPY_LOW_ADX', $this->livePortfolio->id, $this->strategy->id, $this->liveInstrument->id),
            userId: $this->admin->id,
            portfolioId: $this->livePortfolio->id,
            dataMode: 'LIVE_MARKET_PAPER',
            strategyId: $this->strategy->id,
            instrumentId: $this->liveInstrument->id,
            strategyVersionId: null,
            experimentId: null,
            notes: 'Repeated negative expectancy in CHOPPY_LOW_ADX',
            evidence: [
                'market_regime' => 'CHOPPY_LOW_ADX',
                'sample_size' => 10,
                'win_count' => 1,
                'loss_count' => 9,
                'posterior_win_prob' => 0.2143,
                'confidence_low' => 0.04,
                'confidence_high' => 0.40,
                'expectancy' => -12.50,
            ]
        );

        $adaptiveSvc = app(AdaptiveDecisionService::class);
        $ctx = $adaptiveSvc->evaluateDecisionContext(
            portfolio: $this->livePortfolio,
            strategy: $this->strategy,
            instrument: $this->liveInstrument,
            timeframe: '15m',
            candles: [],
            signal: [
                'action' => 'BUY',
                'indicators' => ['adx' => 14.0, 'ema_fast' => 101.0, 'ema_slow' => 100.0, 'rvol_20' => 1.0],
                'conditions_satisfied' => ['EMA Fast > Slow'],
                'conditions_rejected' => [],
            ],
            strategyVersion: 'v1.0.0-base',
        );

        $this->assertFalse($ctx['allow_buy']);
        $this->assertSame('HOLD', $ctx['recommended_action']);
        $this->assertSame('LOW_LEARNING_CONFIDENCE', $ctx['rejection_code']);
        $this->assertLessThan(0.45, $ctx['calibrated_confidence']);
    }

    public function test_bounded_optimization_uses_only_training_split_and_never_touches_oos(): void
    {
        $this->seedTrendingCandles($this->liveInstrument, '15m', 90, false, Carbon::parse('2026-10-01 09:15:00', 'Asia/Kolkata'));

        $optimizer = app(ParameterOptimizationService::class);
        $res = $optimizer->optimizeOnTrainingSplit(
            strategy: $this->strategy,
            instrument: $this->liveInstrument,
            timeframe: '15m',
            portfolio: $this->livePortfolio,
        );

        $this->assertArrayHasKey('status', $res);
        $this->assertArrayHasKey('alternative_strategies', $res);
        if ($res['experiment'] instanceof LearningExperiment) {
            $ev = $res['experiment']->optimization_evidence_json;
            $this->assertSame('BOUNDED_IN_SAMPLE_SIMULATION', $ev['simulation_source']);
            $this->assertLessThan($ev['oos_reserved_slice']['start_idx'], $ev['train_slice']['end_idx']);
            $this->assertFalse($res['experiment']->passed_unseen_validation);
            $this->assertTrue($res['experiment']->requires_manual_approval);
        }
    }

    public function test_self_correction_rolls_back_deteriorating_adaptation_and_locks_parameter_hash(): void
    {
        $baselineModel = app(LearningPatternService::class)->ensureBaselineModelVersion($this->strategy);
        $candParams = ['ema_fast' => 9, 'ema_slow' => 21, 'rsi_period' => 14, 'rsi_min' => 54, 'rsi_max' => 70, 'atr_sl_multiplier' => 2.25, 'reward_ratio' => 2.5];

        $candModel = ModelVersion::query()->create([
            'strategy_id' => $this->strategy->id,
            'parent_model_version_id' => $baselineModel->id,
            'portfolio_id' => $this->livePortfolio->id,
            'data_mode' => 'LIVE_MARKET_PAPER',
            'version' => 'v1.2.0-exp99',
            'model_type' => 'RULE_PARAMETER_TUNING',
            'status' => 'VALIDATED',
            'is_validated' => true,
            'is_promoted' => false,
            'hyperparameters' => $candParams,
            'validated_at' => now()->subDays(2),
        ]);

        ksort($candParams);
        $candHash = hash('sha256', json_encode($candParams, JSON_THROW_ON_ERROR));

        $experiment = LearningExperiment::query()->create([
            'user_id' => $this->admin->id,
            'portfolio_id' => $this->livePortfolio->id,
            'strategy_id' => $this->strategy->id,
            'baseline_model_version_id' => $baselineModel->id,
            'candidate_model_version_id' => $candModel->id,
            'title' => 'Paper candidate for self-correction test',
            'status' => 'VALIDATED',
            'hypothesis' => 'Test rollback trigger under deteriorating post-adaptation trades.',
            'proposed_changes_json' => [
                'paper_entry_only' => true,
                'paper_timeframe' => '15m',
                'candidate_parameters' => $candParams,
            ],
            'validation_results_json' => [
                'passed' => true,
                'paper_scope' => [$this->admin->id, $this->livePortfolio->id, $this->strategy->id, $this->liveInstrument->id, '15m'],
                'walk_forward' => ['passed_walk_forward' => true],
                'baseline' => ['total_trades' => 6],
                'candidate' => ['total_trades' => 6, 'final_capital' => 1015.0, 'net_pnl' => 15.0, 'profit_factor' => 1.6, 'expectancy' => 2.5],
                'baseline_parameters_hash' => hash('sha256', json_encode([], JSON_THROW_ON_ERROR)),
                'candidate_parameters_hash' => $candHash,
            ],
            'passed_unseen_validation' => true,
            'requires_manual_approval' => true,
            'validated_at' => now()->subDays(2),
        ]);

        // Simulate 6 losing post-adaptation trades exceeding drawdown & negative expectancy
        for ($k = 1; $k <= 6; $k++) {
            PaperTrade::query()->create([
                'portfolio_id' => $this->livePortfolio->id,
                'strategy_id' => $this->strategy->id,
                'instrument_id' => $this->liveInstrument->id,
                'trading_style' => TradingStyle::Intraday->value,
                'data_mode' => 'LIVE_MARKET_PAPER',
                'quantity' => 1,
                'entry_price' => 100.0,
                'exit_price' => 94.0,
                'gross_pnl' => -6.0,
                'total_charges' => 0.5,
                'net_pnl' => -6.5,
                'return_pct' => -6.5,
                'entered_at' => now()->subDay(),
                'exited_at' => now()->subHours(2),
                'exit_reason' => 'STOP_LOSS',
            ]);
        }

        $correctionSummary = app(SelfCorrectionService::class)->monitorAndCorrect();
        $this->assertSame(1, $correctionSummary['rolled_back_count']);

        $experiment->refresh();
        $candModel->refresh();

        $this->assertSame('ROLLED_BACK', $experiment->status);
        $this->assertNotNull($experiment->rollback_locked_until);
        $this->assertSame('ROLLED_BACK', $candModel->status);
        $this->assertNotNull($candModel->rolled_back_at);

        // Anti-loop lock must prevent re-optimizing or re-selecting rolled-back vector
        $this->assertTrue(app(LearningMemoryService::class)->isParameterHashLocked(
            $this->admin->id,
            'LIVE_MARKET_PAPER',
            $this->strategy->id,
            $candHash
        ));

        config(['trading.learning.paper_adaptation' => true]);
        $this->assertNull(app(PaperLearningService::class)->selection($this->livePortfolio, $this->strategy, $this->liveInstrument, '15m'));
    }

    public function test_learning_dashboard_displays_real_telemetry_and_paper_only_safeguards(): void
    {
        $response = $this->actingAs($this->admin)->get(route('learning.index'));

        $response->assertOk();
        $response->assertSee('Autonomous Self-Learning Intelligence Engine');
        $response->assertSee('Permanent Mode-Isolated Learning Memory');
        $response->assertSee('Before/After Performance');
        $this->assertTrue((bool) config('trading.paper_only'));
        $this->assertFalse((bool) config('trading.real_trading_enabled'));
    }

    public function test_experiment_validation_persists_statistical_confidence_and_bonferroni_metrics(): void
    {
        $this->seedTrendingCandles($this->liveInstrument, '15m', 120, false, Carbon::parse('2026-10-01 09:15:00', 'Asia/Kolkata'));

        $baselineParams = $this->strategy->parameters;
        $candidateParams = array_merge($baselineParams, ['rsi_min' => 52, 'atr_sl_multiplier' => 2.0]);

        $experiment = LearningExperiment::query()->create([
            'user_id' => $this->admin->id,
            'portfolio_id' => $this->livePortfolio->id,
            'strategy_id' => $this->strategy->id,
            'title' => 'Scientific statistical CI test',
            'status' => 'PROPOSED',
            'experiment_type' => 'BOUNDED_OPTIMIZATION',
            'hypothesis' => 'Verify statistical_confidence_json persistence.',
            'proposed_changes_json' => [
                'baseline_parameters' => $baselineParams,
                'candidate_parameters' => $candidateParams,
            ],
            'optimization_evidence_json' => [
                'optimization_trials_count' => 6,
            ],
            'passed_unseen_validation' => false,
            'requires_manual_approval' => true,
        ]);

        $validated = app(ExperimentValidationService::class)->validateOnUnseenData($experiment, $this->liveInstrument, '15m');

        if ($validated->status !== 'INSUFFICIENT_DATA') {
            $stat = $validated->statistical_confidence_json;
            $this->assertIsArray($stat);
            $this->assertArrayHasKey('win_rate_wilson_95ci', $stat);
            $this->assertArrayHasKey('bonferroni_alpha', $stat);
            $this->assertEqualsWithDelta(round(0.05 / 6, 6), $stat['bonferroni_alpha'], 0.00001);
        }

        $this->assertTrue(LearningMemory::query()->where('memory_type', 'VALIDATION_OUTCOME')->exists());
    }

    public function test_automated_trading_records_calibrated_confidence_and_learning_evidence_in_decision_log(): void
    {
        $memorySvc = app(LearningMemoryService::class);
        $memorySvc->recordLifecycleEvent(
            memoryType: 'MISTAKE_PATTERN',
            memoryKey: sprintf('trade:%d:%d:%d:STRONG_TREND', $this->demoPortfolio->id, $this->strategy->id, $this->demoInstrument->id),
            userId: $this->admin->id,
            portfolioId: $this->demoPortfolio->id,
            dataMode: 'DEMO',
            strategyId: $this->strategy->id,
            instrumentId: $this->demoInstrument->id,
            strategyVersionId: null,
            experimentId: null,
            notes: 'Demo strong trend poor edge check',
            evidence: [
                'market_regime' => 'STRONG_TREND',
                'sample_size' => 10,
                'win_count' => 1,
                'loss_count' => 9,
                'posterior_win_prob' => 0.21,
                'confidence_low' => 0.04,
                'confidence_high' => 0.39,
                'expectancy' => -9.0,
            ]
        );

        $clock = Carbon::parse('2026-12-11 11:00:00', 'Asia/Kolkata');
        $this->seedTrendingCandles($this->demoInstrument, '15m', 60, true, $clock->copy()->subMinutes(15 * 60));

        config(['trading.automation.enabled_in_environment' => true]);
        \App\Models\UserStrategySetting::query()->updateOrCreate(
            ['user_id' => $this->admin->id, 'strategy_id' => $this->strategy->id],
            ['is_auto_enabled' => true]
        );
        \App\Models\UserDemoQuote::query()->updateOrCreate(
            ['user_id' => $this->admin->id, 'instrument_id' => $this->demoInstrument->id],
            ['demo_price' => 125.0]
        );

        $result = app(AutomatedTradingService::class)->evaluateAndExecute(
            portfolio: $this->demoPortfolio,
            strategy: $this->strategy,
            instrument: $this->demoInstrument,
            timeframe: '15m',
            enforceScheduleGates: false,
            asOf: $clock,
        );

        $log = \App\Models\AutomationLog::query()->where('portfolio_id', $this->demoPortfolio->id)->latest('id')->first();
        $this->assertNotNull($log, 'No AutomationLog recorded. Result: '.json_encode($result));
        $this->assertIsArray($log->indicators_json, sprintf('Early return [%s]: %s', (string) $log->rejection_code, (string) $log->reason));
        $this->assertArrayHasKey('calibrated_confidence', $log->indicators_json);
        $this->assertArrayHasKey('learning_evidence', $log->indicators_json);
        $this->assertArrayHasKey('action', $result);
    }

    private function seedTrendingCandles(Instrument $instrument, string $timeframe, int $count, bool $isDemo, Carbon $startIst): void
    {
        $price = 100.0;
        for ($i = 0; $i < $count; $i++) {
            $wave = ($i % 7 < 5) ? 0.65 : -0.35;
            $open = round($price, 2);
            $close = round(max(50.0, $open + $wave), 2);
            $high = round(max($open, $close) + 0.45, 2);
            $low = round(min($open, $close) - 0.35, 2);
            $candleTime = $startIst->copy()->addMinutes(15 * $i);

            MarketCandle::query()->create([
                'instrument_id' => $instrument->id,
                'timeframe' => $timeframe,
                'candle_time' => $candleTime->format('Y-m-d H:i:s'),
                'open' => $open,
                'high' => $high,
                'low' => $low,
                'close' => $close,
                'volume' => 15000 + ($i * 250),
                'source' => $isDemo ? 'demo_simulated' : 'upstox',
                'is_demo' => $isDemo,
                'is_completed' => true,
            ]);

            $price = $close;
        }
    }
}
