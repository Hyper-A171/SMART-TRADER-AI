<?php

namespace App\Services\Learning;

use App\Models\BacktestResult;
use App\Models\Instrument;
use App\Models\LearningExperiment;
use App\Models\MarketCandle;
use App\Models\PaperPortfolio;
use App\Models\TradingStrategy;
use App\Services\Backtesting\BacktestService;
use App\Services\Math\StatisticsMathService;
use App\Services\Strategy\StrategySignalEvaluator;
use InvalidArgumentException;
use Throwable;

/**
 * Bounded mathematical parameter search and alternative strategy evaluation strictly over
 * the in-sample training partition (never touching the out-of-sample validation slice).
 */
class ParameterOptimizationService
{
    public function __construct(
        private readonly BacktestService $backtestService,
        private readonly StrategySignalEvaluator $signalEvaluator,
        private readonly StatisticsMathService $statisticsMath,
        private readonly LearningMemoryService $memoryService,
    ) {}

    /**
     * Run bounded grid search + local sensitivity analysis strictly inside the training split.
     *
     * @return array<string, mixed>
     */
    public function optimizeOnTrainingSplit(
        TradingStrategy $strategy,
        Instrument $instrument,
        string $timeframe = '15m',
        ?PaperPortfolio $portfolio = null,
        float $outOfSampleFraction = 0.30,
    ): array {
        if (! (bool) config('trading.learning.optimization_enabled', true)) {
            return [
                'status' => 'DISABLED',
                'reason' => 'Bounded parameter optimization is disabled by configuration.',
                'experiment' => null,
            ];
        }

        $userId = $portfolio?->user_id;
        $ownerScopeId = (int) ($userId ?? 0);
        $dataMode = strtoupper((string) ($portfolio?->data_mode ?: ($instrument->is_demo_data ? 'DEMO' : 'LIVE_MARKET_PAPER')));
        $onlyDemo = $dataMode === 'DEMO';

        $candleCount = MarketCandle::query()
            ->where('instrument_id', $instrument->id)
            ->where('timeframe', $timeframe)
            ->where('is_demo', $onlyDemo)
            ->when(! $onlyDemo, fn ($q) => $q->where('is_completed', true))
            ->count();

        $warmupBars = $this->signalEvaluator->warmupBarsRequired($strategy);
        $splitIdx = (int) floor($candleCount * (1.0 - $outOfSampleFraction));
        $oosStartIdx = max($warmupBars, 28, min(max(0, $candleCount - 5), $splitIdx));
        $trainStartIdx = max(28, $warmupBars);
        $trainEndIdx = $oosStartIdx - 1;

        if ($candleCount < max(55, $warmupBars + 20) || ($trainEndIdx - $trainStartIdx) < 15) {
            return [
                'status' => 'INSUFFICIENT_DATA',
                'reason' => sprintf(
                    'Need at least %d candles with >= 15 strictly pre-OOS training bars (found %d total, training range [%d, %d)).',
                    max(55, $warmupBars + 20),
                    $candleCount,
                    $trainStartIdx,
                    $trainEndIdx
                ),
                'experiment' => null,
            ];
        }

        try {
            $baselineParams = $this->signalEvaluator->validateParametersForCode(
                (string) $strategy->code,
                $strategy->parameters ?? []
            );
        } catch (InvalidArgumentException $e) {
            return [
                'status' => 'UNSUPPORTED_STRATEGY',
                'reason' => $e->getMessage(),
                'experiment' => null,
            ];
        }

        $baselineResult = $this->backtestService->run(
            strategy: $strategy,
            instrument: $instrument,
            timeframe: $timeframe,
            initialCapital: (float) ($portfolio?->starting_capital ?? config('trading.initial_capital', 1000.0)),
            outOfSampleOnly: false,
            outOfSampleFraction: $outOfSampleFraction,
            userId: $userId,
            evalStartOverride: $trainStartIdx,
            evalEndOverride: $trainEndIdx,
            onlyDemo: $onlyDemo,
            dataMode: $dataMode,
            parameterOverrides: $baselineParams,
        );
        $baselineScore = $this->scoreSimulationResult($baselineResult);

        $candidates = $this->buildBoundedCandidates((string) $strategy->code, $baselineParams);
        $trials = [];
        $bestCandidate = null;

        foreach ($candidates as $candidateParams) {
            try {
                $validatedParams = $this->signalEvaluator->validateParametersForCode(
                    (string) $strategy->code,
                    $candidateParams
                );
            } catch (InvalidArgumentException) {
                continue;
            }

            $paramHash = $this->hashParameters($validatedParams);
            if ($paramHash === $this->hashParameters($baselineParams)) {
                continue;
            }

            if ($this->memoryService->isParameterHashLocked($ownerScopeId, $dataMode, $strategy->id, $paramHash)) {
                $trials[] = [
                    'parameter_hash' => $paramHash,
                    'skipped' => true,
                    'reason' => 'Parameter vector is locked after prior rollback.',
                ];

                continue;
            }

            $result = $this->backtestService->run(
                strategy: $strategy,
                instrument: $instrument,
                timeframe: $timeframe,
                initialCapital: (float) ($portfolio?->starting_capital ?? config('trading.initial_capital', 1000.0)),
                outOfSampleOnly: false,
                outOfSampleFraction: $outOfSampleFraction,
                userId: $userId,
                evalStartOverride: $trainStartIdx,
                evalEndOverride: $trainEndIdx,
                onlyDemo: $onlyDemo,
                dataMode: $dataMode,
                parameterOverrides: $validatedParams,
            );

            $score = $this->scoreSimulationResult($result);
            $trialSummary = [
                'parameter_hash' => $paramHash,
                'parameters' => $validatedParams,
                'simulation_source' => 'BOUNDED_IN_SAMPLE_SIMULATION',
                'trades' => (int) $result->total_trades,
                'net_pnl' => round((float) $result->final_capital - (float) $result->initial_capital, 4),
                'profit_factor' => round((float) $result->profit_factor, 4),
                'expectancy' => round((float) $result->expectancy, 4),
                'max_drawdown_pct' => round((float) $result->max_drawdown_pct, 4),
                'utility_score' => $score,
                'skipped' => false,
            ];
            $trials[] = $trialSummary;

            if ($bestCandidate === null || $score > $bestCandidate['utility_score']) {
                $bestCandidate = $trialSummary;
            }
        }

        $alternatives = $this->compareAlternativeStrategies(
            $strategy,
            $instrument,
            $timeframe,
            $portfolio,
            $trainStartIdx,
            $trainEndIdx,
            $outOfSampleFraction,
            $onlyDemo,
            $dataMode
        );

        if ($bestCandidate === null || $bestCandidate['utility_score'] <= $baselineScore['utility_score'] || $bestCandidate['trades'] < 2) {
            return [
                'status' => 'NO_IMPROVEMENT',
                'reason' => 'No bounded parameter candidate outperformed baseline on training utility score with sufficient trades.',
                'baseline' => $baselineScore,
                'trials_count' => count($trials),
                'alternative_strategies' => $alternatives,
                'experiment' => null,
            ];
        }

        $sensitivity = $this->runSensitivityCheck(
            $strategy,
            $instrument,
            $timeframe,
            $portfolio,
            $bestCandidate['parameters'],
            $trainStartIdx,
            $trainEndIdx,
            $outOfSampleFraction,
            $onlyDemo,
            $dataMode,
            (float) $bestCandidate['utility_score']
        );

        $existingPending = LearningExperiment::query()
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->where('portfolio_id', $portfolio?->id)
            ->where('strategy_id', $strategy->id)
            ->where('status', 'PROPOSED')
            ->first();

        if ($existingPending !== null) {
            return [
                'status' => 'EXISTING_PROPOSAL',
                'reason' => sprintf('Experiment #%d is already awaiting validation/review.', $existingPending->id),
                'baseline' => $baselineScore,
                'best_candidate' => $bestCandidate,
                'sensitivity' => $sensitivity,
                'alternative_strategies' => $alternatives,
                'experiment' => $existingPending,
            ];
        }

        $rationale = $this->buildParameterDiffRationale($baselineParams, $bestCandidate['parameters']);

        $experiment = LearningExperiment::query()->create([
            'user_id' => $userId,
            'portfolio_id' => $portfolio?->id,
            'strategy_id' => $strategy->id,
            'title' => sprintf('Bounded math optimization: %s (%s %s)', $strategy->code, $instrument->symbol, $timeframe),
            'status' => 'PROPOSED',
            'experiment_type' => 'BOUNDED_OPTIMIZATION',
            'hypothesis' => sprintf(
                'Bounded in-sample multi-objective optimization on %s %s training split [%d,%d) raised utility from %.2f to %.2f while penalizing drawdown, cost drag, and CI uncertainty. Must pass out-of-sample [%d,%d) validation before manual approval.',
                $instrument->symbol,
                $timeframe,
                $trainStartIdx,
                $trainEndIdx,
                $baselineScore['utility_score'],
                $bestCandidate['utility_score'],
                $oosStartIdx,
                $candleCount
            ),
            'proposed_changes_json' => [
                'tuning_mechanism' => 'BOUNDED_MATHEMATICAL_GRID_OPTIMIZATION',
                'simulation_source' => 'BOUNDED_IN_SAMPLE_SIMULATION',
                'parameter_hash' => $bestCandidate['parameter_hash'],
                'baseline_parameters' => $baselineParams,
                'candidate_parameters' => $bestCandidate['parameters'],
                'parameter_rationale' => $rationale,
                'instrument_id' => $instrument->id,
                'timeframe' => $timeframe,
            ],
            'optimization_evidence_json' => [
                'simulation_source' => 'BOUNDED_IN_SAMPLE_SIMULATION',
                'data_mode' => $dataMode,
                'total_candles' => $candleCount,
                'train_slice' => ['start_idx' => $trainStartIdx, 'end_idx' => $trainEndIdx],
                'oos_reserved_slice' => ['start_idx' => $oosStartIdx, 'end_idx' => $candleCount],
                'optimization_trials_count' => count($trials),
                'baseline_metrics' => $baselineScore,
                'best_candidate_metrics' => $bestCandidate,
                'sensitivity_analysis' => $sensitivity,
                'alternative_strategies' => $alternatives,
                'trials_summary' => $trials,
            ],
            'passed_unseen_validation' => false,
            'requires_manual_approval' => true,
        ]);

        $this->memoryService->recordLifecycleEvent(
            memoryType: 'OPTIMIZATION_OUTCOME',
            memoryKey: sprintf('opt:%d:%d:%s:%s', (int) ($portfolio?->id ?? 0), $strategy->id, $instrument->symbol, $timeframe),
            userId: $userId,
            portfolioId: $portfolio?->id,
            dataMode: $dataMode,
            strategyId: $strategy->id,
            instrumentId: $instrument->id,
            strategyVersionId: null,
            experimentId: $experiment->id,
            notes: sprintf(
                'Proposed bounded optimization E#%d for %s on %s %s (training utility %.2f -> %.2f).',
                $experiment->id,
                $strategy->code,
                $instrument->symbol,
                $timeframe,
                $baselineScore['utility_score'],
                $bestCandidate['utility_score']
            ),
            evidence: [
                'market_regime' => 'TRAINING_SPLIT',
                'sample_size' => (int) $bestCandidate['trades'],
                'expectancy' => (float) $bestCandidate['expectancy'],
                'profit_factor' => (float) $bestCandidate['profit_factor'],
                'max_drawdown_pct' => (float) $bestCandidate['max_drawdown_pct'],
                'candidate_parameters_hash' => $bestCandidate['parameter_hash'],
                'experiment_id' => $experiment->id,
                'baseline_utility' => $baselineScore['utility_score'],
                'candidate_utility' => $bestCandidate['utility_score'],
                'sensitivity_stability' => $sensitivity['stability_ratio'] ?? null,
            ]
        );

        return [
            'status' => 'PROPOSED',
            'reason' => 'Bounded optimization candidate proposed for out-of-sample validation.',
            'baseline' => $baselineScore,
            'best_candidate' => $bestCandidate,
            'sensitivity' => $sensitivity,
            'alternative_strategies' => $alternatives,
            'experiment' => $experiment,
        ];
    }

    /**
     * Discover optimization proposals for active portfolios during scheduled learning review.
     */
    public function discoverProposalsForActivePortfolios(int $maxPortfolios = 5): int
    {
        if (! (bool) config('trading.learning.optimization_enabled', true)) {
            return 0;
        }

        $portfolios = PaperPortfolio::query()
            ->where('emergency_stop_active', false)
            ->orderBy('id')
            ->limit(max(1, $maxPortfolios))
            ->get();

        $strategies = TradingStrategy::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        $proposedCount = 0;

        foreach ($portfolios as $portfolio) {
            $isDemo = strtoupper((string) $portfolio->data_mode) === 'DEMO';
            $instrument = Instrument::query()
                ->where('is_active', true)
                ->where('is_watchlist', true)
                ->where('is_demo_data', $isDemo)
                ->orderBy('id')
                ->first();

            if ($instrument === null) {
                continue;
            }

            foreach ($strategies as $strategy) {
                try {
                    $outcome = $this->optimizeOnTrainingSplit($strategy, $instrument, '15m', $portfolio);
                    if (($outcome['status'] ?? '') === 'PROPOSED') {
                        $proposedCount++;
                    }
                } catch (Throwable) {
                    continue;
                }
            }
        }

        return $proposedCount;
    }

    /**
     * Score simulation result with a multi-objective utility function penalizing drawdown and CI width.
     *
     * @return array<string, mixed>
     */
    private function scoreSimulationResult(BacktestResult $result): array
    {
        $trades = (int) $result->total_trades;
        $netPnl = round((float) $result->final_capital - (float) $result->initial_capital, 4);
        $pf = min(5.0, (float) $result->profit_factor);
        $exp = (float) $result->expectancy;
        $mdd = (float) $result->max_drawdown_pct;
        $winRate = (float) $result->win_rate / 100.0;

        $wins = max(0, min($trades, (int) round($winRate * $trades)));
        $wilson = $this->statisticsMath->wilsonConfidenceInterval($wins, max(1, $trades));
        $ciWidth = (float) ($wilson['upper'] - $wilson['lower']);

        $tradePenalty = $trades < 3 ? -50.0 : 0.0;
        $utility = ($exp * 2.0) + (($pf - 1.0) * 15.0) + ($netPnl * 0.5) - ($mdd * 1.5) - ($ciWidth * 20.0) + $tradePenalty;

        return [
            'trades' => $trades,
            'net_pnl' => $netPnl,
            'profit_factor' => round((float) $result->profit_factor, 4),
            'expectancy' => round($exp, 4),
            'max_drawdown_pct' => round($mdd, 4),
            'win_rate_wilson_95ci' => $wilson,
            'utility_score' => round($utility, 4),
        ];
    }

    /**
     * @param  array<string, mixed>  $base
     * @return array<int, array<string, mixed>>
     */
    private function buildBoundedCandidates(string $strategyCode, array $base): array
    {
        $candidates = [];

        if ($strategyCode === 'EMA_RSI_MOMENTUM') {
            $rsiMins = [
                max(40.0, round((float) ($base['rsi_min'] ?? 50) - 3.0, 2)),
                round((float) ($base['rsi_min'] ?? 50), 2),
                min(62.0, round((float) ($base['rsi_min'] ?? 50) + 3.0, 2)),
            ];
            $slMults = [
                max(1.25, round((float) ($base['atr_sl_multiplier'] ?? 1.5) - 0.25, 2)),
                min(3.0, round((float) ($base['atr_sl_multiplier'] ?? 1.5) + 0.5, 2)),
            ];
            $rewardRatios = [
                max(1.5, round((float) ($base['reward_ratio'] ?? 2.0), 2)),
                min(3.5, round((float) ($base['reward_ratio'] ?? 2.0) + 0.5, 2)),
            ];

            foreach ($rsiMins as $rsiMin) {
                foreach ($slMults as $slMult) {
                    foreach ($rewardRatios as $rr) {
                        $candidates[] = array_merge($base, [
                            'rsi_min' => $rsiMin,
                            'atr_sl_multiplier' => $slMult,
                            'reward_ratio' => $rr,
                        ]);
                    }
                }
            }
        } elseif ($strategyCode === 'BOLLINGER_MEAN_REVERSION') {
            $rsiMaxes = [
                max(25.0, round((float) ($base['rsi_entry_max'] ?? 38) - 3.0, 2)),
                round((float) ($base['rsi_entry_max'] ?? 38), 2),
                min(48.0, round((float) ($base['rsi_entry_max'] ?? 38) + 3.0, 2)),
            ];
            $slMults = [
                max(1.25, round((float) ($base['atr_sl_multiplier'] ?? 1.5), 2)),
                min(3.0, round((float) ($base['atr_sl_multiplier'] ?? 1.5) + 0.5, 2)),
            ];

            foreach ($rsiMaxes as $rsiMax) {
                foreach ($slMults as $slMult) {
                    $candidates[] = array_merge($base, [
                        'rsi_entry_max' => $rsiMax,
                        'atr_sl_multiplier' => $slMult,
                    ]);
                }
            }
        } elseif ($strategyCode === 'SMA_ADX_BREAKOUT') {
            $adxMins = [
                max(18.0, round((float) ($base['adx_min'] ?? 22) - 2.0, 2)),
                min(35.0, round((float) ($base['adx_min'] ?? 22) + 3.0, 2)),
            ];
            $rvolMins = [
                round((float) ($base['rvol_min'] ?? 1.2), 2),
                min(2.5, round((float) ($base['rvol_min'] ?? 1.2) + 0.2, 2)),
            ];
            $rewardRatios = [
                round((float) ($base['reward_ratio'] ?? 2.0), 2),
                min(3.5, round((float) ($base['reward_ratio'] ?? 2.0) + 0.5, 2)),
            ];

            foreach ($adxMins as $adxMin) {
                foreach ($rvolMins as $rvolMin) {
                    foreach ($rewardRatios as $rr) {
                        $candidates[] = array_merge($base, [
                            'adx_min' => $adxMin,
                            'rvol_min' => $rvolMin,
                            'reward_ratio' => $rr,
                        ]);
                    }
                }
            }
        }

        return array_slice($candidates, 0, 12);
    }

    /**
     * Evaluate local parameter perturbation stability to detect brittle overfit peaks.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function runSensitivityCheck(
        TradingStrategy $strategy,
        Instrument $instrument,
        string $timeframe,
        ?PaperPortfolio $portfolio,
        array $params,
        int $trainStartIdx,
        int $trainEndIdx,
        float $outOfSampleFraction,
        bool $onlyDemo,
        string $dataMode,
        float $centerUtility,
    ): array {
        $neighbors = [];
        if (isset($params['atr_sl_multiplier'])) {
            $neighbors[] = array_merge($params, ['atr_sl_multiplier' => round((float) $params['atr_sl_multiplier'] + 0.25, 2)]);
            $neighbors[] = array_merge($params, ['atr_sl_multiplier' => max(1.0, round((float) $params['atr_sl_multiplier'] - 0.25, 2))]);
        }

        $scores = [];
        foreach ($neighbors as $neighborParams) {
            try {
                $validated = $this->signalEvaluator->validateParametersForCode((string) $strategy->code, $neighborParams);
                $bt = $this->backtestService->run(
                    strategy: $strategy,
                    instrument: $instrument,
                    timeframe: $timeframe,
                    initialCapital: (float) ($portfolio?->starting_capital ?? config('trading.initial_capital', 1000.0)),
                    outOfSampleOnly: false,
                    outOfSampleFraction: $outOfSampleFraction,
                    userId: $portfolio?->user_id,
                    evalStartOverride: $trainStartIdx,
                    evalEndOverride: $trainEndIdx,
                    onlyDemo: $onlyDemo,
                    dataMode: $dataMode,
                    parameterOverrides: $validated,
                );
                $scores[] = $this->scoreSimulationResult($bt)['utility_score'];
            } catch (Throwable) {
                continue;
            }
        }

        $meanNeighbor = count($scores) > 0 ? $this->statisticsMath->mean($scores) : $centerUtility;
        $stdNeighbor = count($scores) > 1 ? $this->statisticsMath->standardDeviation($scores, true) : 0.0;
        $denom = max(1.0, abs($centerUtility));
        $stabilityRatio = round(max(0.0, 1.0 - min(1.0, abs($centerUtility - $meanNeighbor) / $denom)), 4);

        return [
            'neighbor_scores' => $scores,
            'neighbor_mean_utility' => round($meanNeighbor, 4),
            'neighbor_std_dev' => round($stdNeighbor, 4),
            'stability_ratio' => $stabilityRatio,
            'is_stable_plateau' => $stabilityRatio >= 0.65,
        ];
    }

    /**
     * Compare alternative eligible active strategies on the same training slice.
     *
     * @return array<int, array<string, mixed>>
     */
    private function compareAlternativeStrategies(
        TradingStrategy $currentStrategy,
        Instrument $instrument,
        string $timeframe,
        ?PaperPortfolio $portfolio,
        int $trainStartIdx,
        int $trainEndIdx,
        float $outOfSampleFraction,
        bool $onlyDemo,
        string $dataMode,
    ): array {
        $others = TradingStrategy::query()
            ->where('is_active', true)
            ->where('id', '!=', $currentStrategy->id)
            ->limit(3)
            ->get();

        $results = [];
        foreach ($others as $alt) {
            try {
                $bt = $this->backtestService->run(
                    strategy: $alt,
                    instrument: $instrument,
                    timeframe: $timeframe,
                    initialCapital: (float) ($portfolio?->starting_capital ?? config('trading.initial_capital', 1000.0)),
                    outOfSampleOnly: false,
                    outOfSampleFraction: $outOfSampleFraction,
                    userId: $portfolio?->user_id,
                    evalStartOverride: $trainStartIdx,
                    evalEndOverride: $trainEndIdx,
                    onlyDemo: $onlyDemo,
                    dataMode: $dataMode,
                );
                $results[] = array_merge([
                    'strategy_id' => $alt->id,
                    'strategy_code' => $alt->code,
                    'simulation_source' => 'BOUNDED_IN_SAMPLE_SIMULATION',
                ], $this->scoreSimulationResult($bt));
            } catch (Throwable) {
                continue;
            }
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $baseline
     * @param  array<string, mixed>  $candidate
     * @return array<int, array<string, mixed>>
     */
    private function buildParameterDiffRationale(array $baseline, array $candidate): array
    {
        $rationale = [];
        foreach ($candidate as $key => $val) {
            $old = $baseline[$key] ?? null;
            if ($old !== $val) {
                $rationale[] = [
                    'parameter' => $key,
                    'from' => $old,
                    'to' => $val,
                    'reason' => 'Selected by bounded in-sample multi-objective optimization utility.',
                ];
            }
        }

        return $rationale;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function hashParameters(array $params): string
    {
        ksort($params);

        return hash('sha256', (string) json_encode($params));
    }
}
