<?php

namespace App\Services\Learning;

use App\Models\BacktestResult;
use App\Models\Instrument;
use App\Models\LearningExperiment;
use App\Models\MarketCandle;
use App\Models\ModelVersion;
use App\Models\TradingStrategy;
use App\Models\UserStrategySetting;
use App\Services\Backtesting\BacktestService;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\Strategy\StrategySignalEvaluator;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Validates proposed deterministic rule-parameter experiments on unseen out-of-sample
 * historical data, preventing zero-trade or insufficient-trade false passes and requiring
 * revalidation and manual approval prior to promotion.
 */
class ExperimentValidationService
{
    public function __construct(
        private readonly BacktestService $backtestService,
        private readonly StrategySignalEvaluator $signalEvaluator,
        private readonly LearningPatternService $patternService,
        private readonly ExchangeCalendarService $calendarService,
    ) {}

    /**
     * Execute full chronological multi-fold Walk-Forward + unseen validation for an experiment
     * before allowing manual approval (used by the HTTP validation endpoint).
     */
    public function validateExperimentWithWalkForward(
        LearningExperiment $experiment,
        Instrument $instrument,
        string $timeframe = '1d',
        int $windows = 3,
    ): LearningExperiment {
        return $this->runValidationWorkflow($experiment, $instrument, $timeframe, true, $windows);
    }

    /**
     * Validate a proposed rule-parameter experiment against baseline on unseen out-of-sample candles.
     */
    public function validateOnUnseenData(
        LearningExperiment $experiment,
        Instrument $instrument,
        string $timeframe = '1d',
    ): LearningExperiment {
        return $this->runValidationWorkflow($experiment, $instrument, $timeframe, false, 3);
    }

    private function runValidationWorkflow(
        LearningExperiment $experiment,
        Instrument $instrument,
        string $timeframe,
        bool $enforceWalkForward,
        int $windows,
    ): LearningExperiment {
        $strategy = $experiment->strategy()->firstOrFail();
        $changes = $experiment->proposed_changes_json ?? [];
        $rawCandidateParams = $changes['candidate_parameters'] ?? null;

        if (! is_array($rawCandidateParams)) {
            throw new InvalidArgumentException('Experiment does not contain valid candidate parameters.');
        }

        $baselineParams = $this->signalEvaluator->validateParametersForCode(
            (string) $strategy->code,
            $strategy->parameters ?? []
        );
        $candidateParams = $this->signalEvaluator->validateParametersForCode(
            (string) $strategy->code,
            $rawCandidateParams
        );

        $onlyDemo = $this->resolveValidationOnlyDemo($experiment, $instrument);

        $eval = $this->evaluateCandidateAgainstBaseline(
            strategy: $strategy,
            baselineParams: $baselineParams,
            candidateParams: $candidateParams,
            instrument: $instrument,
            timeframe: $timeframe,
            userId: $experiment->user_id,
            experiment: $experiment,
            onlyDemo: $onlyDemo,
        );

        $wfSummary = null;
        if ($enforceWalkForward) {
            $wfSummary = $this->validateWalkForward($experiment, [$instrument], $timeframe, $windows);
            if (! $wfSummary['passed_walk_forward']) {
                $wfReasons = $wfSummary['rejection_reasons'] ?? [];
                $eval['rejection_reasons'] = array_values(array_unique(array_merge(
                    $eval['rejection_reasons'],
                    $wfReasons !== [] ? $wfReasons : [sprintf(
                        'Multi-fold chronological walk-forward validation failed (%d/%d passing folds, %d candidate trades, net delta ₹%.2f).',
                        (int) $wfSummary['passing_folds'],
                        (int) $wfSummary['folds_evaluated'],
                        (int) $wfSummary['total_candidate_trades'],
                        (float) $wfSummary['net_pnl_delta']
                    )]
                )));
                $eval['passed'] = false;
                $eval['summary_json']['passed'] = false;
                $eval['summary_json']['rejection_reasons'] = $eval['rejection_reasons'];
            }
            $eval['summary_json']['walk_forward'] = $wfSummary;
        }

        $passed = $eval['passed'];
        $candidateResult = $eval['candidate_result'];
        $baselineResult = $eval['baseline_result'];
        $now = Carbon::now();
        $baselineModel = $this->patternService->ensureBaselineModelVersion($strategy);
        $versionCount = ModelVersion::query()->where('strategy_id', $strategy->id)->count() + 1;

        $candidateModel = ModelVersion::query()->create([
            'strategy_id' => $strategy->id,
            'version' => sprintf('v1.%d.0-exp%d', $versionCount, $experiment->id),
            'model_type' => 'RULE_PARAMETER_TUNING',
            'status' => $passed ? 'VALIDATED' : 'REJECTED',
            'is_validated' => $passed,
            'is_promoted' => false,
            'hyperparameters' => $candidateParams,
            'validation_metrics' => [
                'instrument_id' => $instrument->id,
                'instrument' => $instrument->symbol,
                'timeframe' => $timeframe,
                'total_trades' => (int) $candidateResult->total_trades,
                'baseline_trades' => (int) $baselineResult->total_trades,
                'min_trades_required' => $eval['min_trades_required'],
                'final_capital' => (float) $candidateResult->final_capital,
                'net_pnl' => round((float) $candidateResult->final_capital - (float) $candidateResult->initial_capital, 4),
                'win_rate' => (float) $candidateResult->win_rate,
                'profit_factor' => (float) $candidateResult->profit_factor,
                'expectancy' => (float) $candidateResult->expectancy,
                'max_drawdown_pct' => (float) $candidateResult->max_drawdown_pct,
                'sharpe_ratio' => (float) $candidateResult->sharpe_ratio,
                'rejection_reasons' => $eval['rejection_reasons'],
            ],
            'validated_at' => $now,
        ]);

        $experiment->update([
            'baseline_model_version_id' => $experiment->baseline_model_version_id ?? $baselineModel->id,
            'candidate_model_version_id' => $candidateModel->id,
            'status' => $passed ? 'VALIDATED' : 'REJECTED',
            'passed_unseen_validation' => $passed,
            'validation_results_json' => $eval['summary_json'],
            'validated_at' => $now,
        ]);

        if ($experiment->hypothesis_id !== null) {
            $experiment->learningHypothesis()->update([
                'status' => $passed ? 'TESTING' : 'REJECTED',
                'experiment_id' => $experiment->id,
            ]);
        }

        $portfolio = $experiment->portfolio;
        $this->patternService->recordStrategySnapshot(
            portfolio: $portfolio,
            strategy: $strategy,
            scope: 'BACKTEST_OOS',
            modelVersion: $baselineModel,
            backtest: $baselineResult,
        );
        $this->patternService->recordStrategySnapshot(
            portfolio: $portfolio,
            strategy: $strategy,
            scope: 'CANDIDATE_EVALUATION',
            modelVersion: $candidateModel,
            backtest: $candidateResult,
        );

        $rejectionSummary = $eval['rejection_reasons'] !== []
            ? ' Reasons: '.implode(' ', $eval['rejection_reasons'])
            : '';

        $this->patternService->createAlertOnce([
            'user_id' => $experiment->user_id,
            'strategy_id' => $strategy->id,
            'experiment_id' => $experiment->id,
            'alert_type' => $passed ? 'EXPERIMENT_VALIDATED' : 'EXPERIMENT_REJECTED',
            'severity' => $passed ? 'INFO' : 'MEDIUM',
            'title' => sprintf(
                'Experiment #%d %s unseen validation (%s)',
                $experiment->id,
                $passed ? 'PASSED' : 'FAILED',
                $strategy->code
            ),
            'message' => sprintf(
                'Unseen %s (%s) test: Candidate %d trade(s), final ₹%.2f (PF %.2f, Exp ₹%.2f, MDD %.2f%%) vs Baseline %d trade(s), final ₹%.2f (PF %.2f, Exp ₹%.2f, MDD %.2f%%). %s%s',
                $instrument->symbol,
                $timeframe,
                (int) $candidateResult->total_trades,
                (float) $candidateResult->final_capital,
                (float) $candidateResult->profit_factor,
                (float) $candidateResult->expectancy,
                (float) $candidateResult->max_drawdown_pct,
                (int) $baselineResult->total_trades,
                (float) $baselineResult->final_capital,
                (float) $baselineResult->profit_factor,
                (float) $baselineResult->expectancy,
                (float) $baselineResult->max_drawdown_pct,
                $passed ? 'Global strategy changes require manual approval.' : 'Blocked from promotion.',
                $rejectionSummary
            ),
            'context_json' => $eval['summary_json'],
            'is_read' => false,
        ], sprintf('exp:%d:val:%d:%s:%s', $experiment->id, $instrument->id, $timeframe, $passed ? 'PASS' : 'FAIL'));

        return $experiment->fresh();
    }

    /**
     * Promote a validated experiment only after revalidating against current baseline and unseen data.
     */
    public function promoteExperiment(LearningExperiment $experiment): LearningExperiment
    {
        if (! $experiment->passed_unseen_validation || $experiment->status !== 'VALIDATED') {
            throw new InvalidArgumentException(
                'Cannot promote an unvalidated or rejected experiment. Unseen historical validation must pass first.'
            );
        }

        $strategy = $experiment->strategy()->firstOrFail();
        $rawCandidateParams = $experiment->proposed_changes_json['candidate_parameters'] ?? null;

        if (! is_array($rawCandidateParams)) {
            throw new InvalidArgumentException('Experiment is missing valid candidate parameters.');
        }

        $candidateParams = $this->signalEvaluator->validateParametersForCode((string) $strategy->code, $rawCandidateParams);
        $validationJson = $experiment->validation_results_json;

        if (! is_array($validationJson) || ! ($validationJson['passed'] ?? false)) {
            throw new InvalidArgumentException(
                'Experiment lacks a verified passing unseen validation record and cannot be promoted.'
            );
        }

        if ($experiment->candidate_model_version_id !== null) {
            $candidateModel = ModelVersion::query()->find($experiment->candidate_model_version_id);
            if ($candidateModel === null || ! $candidateModel->is_validated) {
                throw new InvalidArgumentException(
                    'Linked candidate model version is not validated and cannot be promoted.'
                );
            }
        }

        $currentBaselineParams = $this->signalEvaluator->validateParametersForCode(
            (string) $strategy->code,
            $strategy->parameters ?? []
        );
        $currentBaselineHash = $this->hashParameters($currentBaselineParams);
        $validatedBaselineHash = $validationJson['baseline_parameters_hash'] ?? null;

        if ($validatedBaselineHash !== null && $validatedBaselineHash !== $currentBaselineHash) {
            $experiment->update([
                'status' => 'REJECTED',
                'passed_unseen_validation' => false,
            ]);
            throw new InvalidArgumentException(
                'Strategy parameters changed since this experiment was validated. Re-run unseen validation before promoting.'
            );
        }

        // Revalidate on the stored unseen instrument and timeframe before allowing activation.
        $instrumentId = (int) ($validationJson['instrument_id'] ?? 0);
        $timeframe = (string) ($validationJson['timeframe'] ?? '1d');
        $instrument = $instrumentId > 0 ? Instrument::query()->find($instrumentId) : null;

        if ($instrument === null) {
            throw new InvalidArgumentException(
                'Validation instrument record is unavailable for mandatory pre-promotion revalidation.'
            );
        }

        $recheck = $this->evaluateCandidateAgainstBaseline(
            strategy: $strategy,
            baselineParams: $currentBaselineParams,
            candidateParams: $candidateParams,
            instrument: $instrument,
            timeframe: $timeframe,
            userId: $experiment->user_id,
            experiment: $experiment,
            onlyDemo: $this->resolveValidationOnlyDemo($experiment, $instrument),
        );

        if (! $recheck['passed']) {
            $experiment->update([
                'status' => 'REJECTED',
                'passed_unseen_validation' => false,
                'validation_results_json' => $recheck['summary_json'],
            ]);

            throw new InvalidArgumentException(
                'Pre-promotion revalidation failed: '.implode(' ', $recheck['rejection_reasons'])
            );
        }

        return DB::transaction(function () use ($experiment, $strategy, $candidateParams, $currentBaselineParams, $recheck): LearningExperiment {
            $lockedStrategy = TradingStrategy::query()->whereKey($strategy->id)->lockForUpdate()->firstOrFail();
            $now = Carbon::now();

            // Preserve active settings of other users who had auto-trading enabled on the prior parameters
            // so promoting an experiment never silently alters another user's live active rule set.
            $otherAutoUsers = UserStrategySetting::query()
                ->where('strategy_id', $lockedStrategy->id)
                ->where('is_auto_enabled', true)
                ->whereNull('custom_parameters')
                ->when($experiment->user_id !== null, fn ($q) => $q->where('user_id', '!=', $experiment->user_id))
                ->get();

            foreach ($otherAutoUsers as $otherSetting) {
                $otherSetting->update([
                    'custom_parameters' => $currentBaselineParams,
                ]);
            }

            $lockedStrategy->update([
                'parameters' => $candidateParams,
                'status' => 'ACTIVE',
                'is_experimental' => false,
            ]);

            if ($experiment->candidate_model_version_id !== null) {
                ModelVersion::query()
                    ->where('strategy_id', $lockedStrategy->id)
                    ->update(['is_promoted' => false]);

                ModelVersion::query()
                    ->whereKey($experiment->candidate_model_version_id)
                    ->update([
                        'status' => 'PROMOTED',
                        'is_promoted' => true,
                        'promoted_at' => $now,
                    ]);
            }

            $experiment->update([
                'status' => 'PROMOTED',
                'validation_results_json' => $recheck['summary_json'],
            ]);

            if ($experiment->hypothesis_id !== null) {
                $experiment->learningHypothesis()->update([
                    'status' => 'ACCEPTED',
                ]);
            }

            $this->patternService->createAlertOnce([
                'user_id' => $experiment->user_id,
                'strategy_id' => $lockedStrategy->id,
                'experiment_id' => $experiment->id,
                'alert_type' => 'MODEL_PROMOTED',
                'severity' => 'INFO',
                'title' => sprintf('Experiment #%d manually promoted to %s', $experiment->id, $lockedStrategy->code),
                'message' => 'Revalidated candidate rule parameters are now active on the paper-trading strategy.',
                'is_read' => false,
            ], sprintf('exp:%d:promoted', $experiment->id));

            return $experiment->fresh();
        });
    }

    /**
     * Execute baseline vs candidate out-of-sample comparison and enforce quantitative acceptance gates.
     *
     * @param  array<string, int|float>  $baselineParams
     * @param  array<string, int|float>  $candidateParams
     * @return array{
     *     passed: bool,
     *     min_trades_required: int,
     *     rejection_reasons: array<int, string>,
     *     baseline_result: BacktestResult,
     *     candidate_result: BacktestResult,
     *     summary_json: array<string, mixed>
     * }
     */
    private function evaluateCandidateAgainstBaseline(
        TradingStrategy $strategy,
        array $baselineParams,
        array $candidateParams,
        Instrument $instrument,
        string $timeframe,
        ?int $userId,
        ?LearningExperiment $experiment = null,
        ?bool $onlyDemo = null,
    ): array {
        $baselineStrategy = $strategy->replicate();
        $baselineStrategy->id = $strategy->id;
        $baselineStrategy->parameters = $baselineParams;

        $candidateStrategy = new TradingStrategy([
            'code' => $strategy->code,
            'name' => $strategy->name.' (Candidate)',
            'trading_style' => $strategy->trading_style->value,
            'status' => 'CANDIDATE',
            'is_experimental' => true,
            'is_auto_enabled' => false,
            'parameters' => $candidateParams,
            'risk_rules' => $strategy->risk_rules,
        ]);
        $candidateStrategy->id = $strategy->id;

        $effectiveOnlyDemo = $onlyDemo ?? ($experiment !== null
            ? $this->resolveValidationOnlyDemo($experiment, $instrument)
            : (bool) $instrument->is_demo_data);
        $dataMode = $experiment?->portfolio?->data_mode;

        $baselineResult = $this->backtestService->run(
            strategy: $baselineStrategy,
            instrument: $instrument,
            timeframe: $timeframe,
            outOfSampleOnly: true,
            userId: $userId,
            onlyDemo: $effectiveOnlyDemo,
            dataMode: $dataMode,
        );

        $candidateResult = $this->backtestService->run(
            strategy: $candidateStrategy,
            instrument: $instrument,
            timeframe: $timeframe,
            outOfSampleOnly: true,
            userId: $userId,
            onlyDemo: $effectiveOnlyDemo,
            dataMode: $dataMode,
        );

        $minTrades = max(1, (int) config('trading.learning.min_validation_trades', 5));
        $rejectionReasons = [];

        if ($experiment !== null && $this->hasHypothesisWindowOverlap($experiment, $instrument, $candidateResult->period_start, $candidateResult->period_end)) {
            $rejectionReasons[] = sprintf(
                'Out-of-sample period (%s to %s) overlaps the exact historical window used to generate the hypothesis.',
                $candidateResult->period_start?->format('Y-m-d H:i') ?? '?',
                $candidateResult->period_end?->format('Y-m-d H:i') ?? '?'
            );
        }

        $baseTrades = (int) $baselineResult->total_trades;
        $candTrades = (int) $candidateResult->total_trades;

        $baseCapital = (float) $baselineResult->final_capital;
        $candCapital = (float) $candidateResult->final_capital;
        $baseNetPnl = round($baseCapital - (float) $baselineResult->initial_capital, 4);
        $candNetPnl = round($candCapital - (float) $candidateResult->initial_capital, 4);
        $basePfRaw = $baselineResult->profit_factor;
        $candPfRaw = $candidateResult->profit_factor;
        $baseGrossProfit = (float) ($baselineResult->metrics_json['gross_profit'] ?? 0.0);
        $candGrossProfit = (float) ($candidateResult->metrics_json['gross_profit'] ?? 0.0);
        $baseNoLoss = $baseTrades > 0 && $basePfRaw === null && $baseGrossProfit > 0.0;
        $candNoLoss = $candTrades > 0 && $candPfRaw === null && $candGrossProfit > 0.0;
        $basePf = (float) ($basePfRaw ?? 0.0);
        $candPf = (float) ($candPfRaw ?? 0.0);
        $baseExp = (float) $baselineResult->expectancy;
        $candExp = (float) $candidateResult->expectancy;
        $baseMdd = (float) $baselineResult->max_drawdown_pct;
        $candMdd = (float) $candidateResult->max_drawdown_pct;

        foreach ([$baseCapital, $candCapital, $basePf, $candPf, $baseExp, $candExp, $baseMdd, $candMdd] as $metric) {
            if (! is_finite($metric)) {
                $rejectionReasons[] = 'Undefined or non-finite backtest metric encountered.';

                break;
            }
        }

        if ($candTrades === 0 || $baseTrades === 0) {
            $rejectionReasons[] = sprintf(
                'Zero-trade backtests cannot validate a strategy improvement (baseline trades: %d, candidate trades: %d).',
                $baseTrades,
                $candTrades
            );
        } elseif ($candTrades < $minTrades || $baseTrades < $minTrades) {
            $rejectionReasons[] = sprintf(
                'Insufficient trade count for preliminary validation (baseline: %d, candidate: %d; minimum %d completed trades required).',
                $baseTrades,
                $candTrades,
                $minTrades
            );
        }

        if ($candNetPnl <= $baseNetPnl) {
            $rejectionReasons[] = sprintf(
                'Candidate net P&L (₹%.2f) did not strictly improve over baseline (₹%.2f).',
                $candNetPnl,
                $baseNetPnl
            );
        }

        if ($baseNoLoss && ! $candNoLoss) {
            $rejectionReasons[] = sprintf(
                'Candidate profit factor (%.2f) did not match zero-loss baseline.',
                $candPf
            );
        } elseif (! $candNoLoss) {
            $minRequiredPf = max(1.0, $basePf);
            if ($candPf < $minRequiredPf) {
                $rejectionReasons[] = sprintf(
                    'Candidate profit factor (%.2f) is below required %.2f.',
                    $candPf,
                    $minRequiredPf
                );
            }
        }

        if ($candExp <= $baseExp) {
            $rejectionReasons[] = sprintf(
                'Candidate expectancy (₹%.2f) did not improve over baseline (₹%.2f).',
                $candExp,
                $baseExp
            );
        }

        if ($candMdd > ($baseMdd + 0.50)) {
            $rejectionReasons[] = sprintf(
                'Candidate max drawdown (%.2f%%) degraded beyond 0.50%% tolerance vs baseline (%.2f%%).',
                $candMdd,
                $baseMdd
            );
        }

        $passed = $rejectionReasons === [];

        $summaryJson = [
            'instrument_id' => $instrument->id,
            'instrument' => $instrument->symbol,
            'timeframe' => $timeframe,
            'min_trades_required' => $minTrades,
            'note' => sprintf('%d trades is a preliminary engineering check, not statistical proof of live market edge.', $minTrades),
            'baseline_parameters_hash' => $this->hashParameters($baselineParams),
            'candidate_parameters_hash' => $this->hashParameters($candidateParams),
            'baseline' => [
                'total_trades' => $baseTrades,
                'final_capital' => $baseCapital,
                'net_pnl' => $baseNetPnl,
                'profit_factor' => $basePf,
                'expectancy' => $baseExp,
                'max_drawdown_pct' => $baseMdd,
                'win_rate' => (float) $baselineResult->win_rate,
            ],
            'candidate' => [
                'total_trades' => $candTrades,
                'final_capital' => $candCapital,
                'net_pnl' => $candNetPnl,
                'profit_factor' => $candPf,
                'expectancy' => $candExp,
                'max_drawdown_pct' => $candMdd,
                'win_rate' => (float) $candidateResult->win_rate,
            ],
            'rejection_reasons' => $rejectionReasons,
            'passed' => $passed,
        ];

        return [
            'passed' => $passed,
            'min_trades_required' => $minTrades,
            'rejection_reasons' => $rejectionReasons,
            'baseline_result' => $baselineResult,
            'candidate_result' => $candidateResult,
            'summary_json' => $summaryJson,
        ];
    }

    /**
     * Chronological rolling Walk-Forward validation across multiple unseen time folds & NSE instruments
     * without look-ahead leakage and without auto-promoting unapproved rules.
     *
     * @param  array<int, Instrument>  $instruments
     * @return array{folds_evaluated: int, passing_folds: int, total_candidate_trades: int, net_pnl_delta: float, passed_walk_forward: bool, folds: array<int, array<string, mixed>>}
     */
    public function validateWalkForward(
        LearningExperiment $experiment,
        array $instruments,
        string $timeframe = '1d',
        int $windows = 3,
    ): array {
        $strategy = $experiment->strategy()->firstOrFail();
        $changes = $experiment->proposed_changes_json ?? [];
        $rawCandidateParams = $changes['candidate_parameters'] ?? null;

        if (! is_array($rawCandidateParams)) {
            throw new InvalidArgumentException('Experiment lacks candidate_parameters for walk-forward validation.');
        }

        $baselineParams = $this->signalEvaluator->validateParametersForCode((string) $strategy->code, $strategy->parameters ?? []);
        $candidateParams = $this->signalEvaluator->validateParametersForCode((string) $strategy->code, $rawCandidateParams);

        $candidateStrategy = $strategy->replicate();
        $candidateStrategy->id = $strategy->id;
        $candidateStrategy->parameters = $candidateParams;

        $baselineStrategy = $strategy->replicate();
        $baselineStrategy->id = $strategy->id;
        $baselineStrategy->parameters = $baselineParams;

        $warmup = max(28, $this->signalEvaluator->warmupBarsRequired($candidateStrategy));
        $folds = [];
        $evaluatedFolds = 0;
        $passingFolds = 0;
        $excludedOverlapCount = 0;
        $totalCandTrades = 0;
        $totalBaseTrades = 0;
        $netPnlDelta = 0.0;
        $rejectionReasons = [];

        foreach ($instruments as $inst) {
            $onlyDemo = $this->resolveValidationOnlyDemo($experiment, $inst);
            $candleQuery = MarketCandle::query()
                ->where('instrument_id', $inst->id)
                ->where('timeframe', $timeframe)
                ->where('is_demo', $onlyDemo);

            if (! $onlyDemo) {
                $candleQuery->where('is_completed', true);
            }

            $candles = $candleQuery->orderBy('candle_time')->get()->values();
            $totalBars = $candles->count();

            $usableBars = $totalBars - $warmup;
            if ($usableBars < ($windows * 10)) {
                continue;
            }

            $foldLen = intdiv($usableBars, $windows);
            for ($w = 0; $w < $windows; $w++) {
                $startIdx = $warmup + ($w * $foldLen);
                $endIdx = ($w === $windows - 1) ? $totalBars : ($startIdx + $foldLen);

                $trainStart = $candles->get(0)?->candle_time;
                $trainEnd = $candles->get($startIdx - 1)?->candle_time;
                $valStart = $candles->get($startIdx)?->candle_time;
                $valEnd = $candles->get($endIdx - 1)?->candle_time;

                if ($this->hasHypothesisWindowOverlap($experiment, $inst, $valStart, $valEnd)) {
                    $excludedOverlapCount++;
                    $folds[] = [
                        'symbol' => $inst->symbol,
                        'fold' => $w + 1,
                        'train_start' => $trainStart?->format('Y-m-d H:i:s'),
                        'train_end' => $trainEnd?->format('Y-m-d H:i:s'),
                        'train_bars' => $startIdx,
                        'period_start' => $valStart?->format('Y-m-d H:i:s'),
                        'period_end' => $valEnd?->format('Y-m-d H:i:s'),
                        'baseline_trades' => 0,
                        'candidate_trades' => 0,
                        'baseline_net_pnl' => 0.0,
                        'candidate_net_pnl' => 0.0,
                        'delta_pnl' => 0.0,
                        'candidate_sortino' => 0.0,
                        'excluded_overlap' => true,
                        'passed' => false,
                    ];

                    continue;
                }

                $baseRes = $this->backtestService->run($baselineStrategy, $inst, $timeframe, null, false, 0.30, $experiment->user_id, $startIdx, $endIdx, $onlyDemo, $experiment->portfolio?->data_mode);
                $candRes = $this->backtestService->run($candidateStrategy, $inst, $timeframe, null, false, 0.30, $experiment->user_id, $startIdx, $endIdx, $onlyDemo, $experiment->portfolio?->data_mode);

                $basePnl = (float) $baseRes->final_capital - (float) $baseRes->initial_capital;
                $candPnl = (float) $candRes->final_capital - (float) $candRes->initial_capital;
                $delta = round($candPnl - $basePnl, 4);
                $foldPassed = ((int) $candRes->total_trades >= 1) && ($candPnl >= $basePnl) && ((float) $candRes->max_drawdown_pct <= (float) $baseRes->max_drawdown_pct + 0.50);

                $evaluatedFolds++;
                if ($foldPassed) {
                    $passingFolds++;
                }
                $totalBaseTrades += (int) $baseRes->total_trades;
                $totalCandTrades += (int) $candRes->total_trades;
                $netPnlDelta += $delta;

                $folds[] = [
                    'symbol' => $inst->symbol,
                    'fold' => $w + 1,
                    'train_start' => $trainStart?->format('Y-m-d H:i:s'),
                    'train_end' => $trainEnd?->format('Y-m-d H:i:s'),
                    'train_bars' => $startIdx,
                    'period_start' => $candRes->period_start?->format('Y-m-d H:i:s'),
                    'period_end' => $candRes->period_end?->format('Y-m-d H:i:s'),
                    'baseline_trades' => (int) $baseRes->total_trades,
                    'candidate_trades' => (int) $candRes->total_trades,
                    'baseline_net_pnl' => round($basePnl, 4),
                    'candidate_net_pnl' => round($candPnl, 4),
                    'delta_pnl' => $delta,
                    'candidate_sortino' => (float) ($candRes->metrics_json['annualized_sortino'] ?? 0.0),
                    'excluded_overlap' => false,
                    'passed' => $foldPassed,
                ];
            }
        }

        $minTrades = max(1, (int) config('trading.learning.min_validation_trades', 5));

        if ($excludedOverlapCount > 0 && $evaluatedFolds === 0) {
            $rejectionReasons[] = 'All chronological walk-forward folds overlapped the historical hypothesis generation window; supply newer unseen candles or another instrument.';
        } elseif ($evaluatedFolds < 2) {
            $rejectionReasons[] = sprintf('Walk-forward validation requires at least 2 non-overlapping folds (evaluated: %d).', $evaluatedFolds);
        }

        if ($totalCandTrades < $minTrades || $totalBaseTrades < 1) {
            $rejectionReasons[] = sprintf(
                'Insufficient non-overlapping walk-forward trades (baseline: %d, candidate: %d; minimum candidate trades required: %d).',
                $totalBaseTrades,
                $totalCandTrades,
                $minTrades
            );
        }

        if ($netPnlDelta <= 0.0) {
            $rejectionReasons[] = sprintf('Cumulative walk-forward net P&L delta (₹%.2f) did not strictly improve over baseline.', $netPnlDelta);
        }

        if ($evaluatedFolds >= 2 && $passingFolds < (int) ceil($evaluatedFolds / 2)) {
            $rejectionReasons[] = sprintf('Only %d/%d non-overlapping walk-forward folds outperformed baseline.', $passingFolds, $evaluatedFolds);
        }

        $passedWf = $rejectionReasons === [];

        $wfSummary = [
            'folds_evaluated' => $evaluatedFolds,
            'total_folds_configured' => count($folds),
            'excluded_overlap_folds' => $excludedOverlapCount,
            'passing_folds' => $passingFolds,
            'total_baseline_trades' => $totalBaseTrades,
            'total_candidate_trades' => $totalCandTrades,
            'net_pnl_delta' => round($netPnlDelta, 4),
            'passed_walk_forward' => $passedWf,
            'rejection_reasons' => $rejectionReasons,
            'folds' => $folds,
        ];

        $experiment->update(['walk_forward_json' => $wfSummary]);

        return $wfSummary;
    }

    private function resolveValidationOnlyDemo(LearningExperiment $experiment, Instrument $instrument): bool
    {
        $experiment->loadMissing('portfolio');
        $mode = strtoupper((string) ($experiment->portfolio?->data_mode ?: ''));

        if ($mode === 'LIVE_MARKET_PAPER') {
            return false;
        }

        if ($mode === 'DEMO') {
            return true;
        }

        return (bool) $instrument->is_demo_data;
    }

    private function hasHypothesisWindowOverlap(
        LearningExperiment $experiment,
        Instrument $instrument,
        ?Carbon $periodStartIst,
        ?Carbon $periodEndIst,
    ): bool {
        if ($periodStartIst === null || $periodEndIst === null) {
            return false;
        }

        $experiment->loadMissing('learningHypothesis');
        $hypWindow = $experiment->proposed_changes_json['hypothesis_window']
            ?? ($experiment->learningHypothesis?->statistical_support_json['hypothesis_window'] ?? null);

        if (! is_array($hypWindow) || empty($hypWindow['start_utc']) || empty($hypWindow['end_utc'])) {
            return false;
        }

        if (! empty($hypWindow['instrument_id']) && (int) $hypWindow['instrument_id'] !== $instrument->id) {
            return false;
        }

        $hypStartUtc = Carbon::parse((string) $hypWindow['start_utc'], 'UTC')->utc();
        $hypEndUtc = Carbon::parse((string) $hypWindow['end_utc'], 'UTC')->utc();
        $valStartUtc = $this->calendarService->candleTimeToUtc($periodStartIst);
        $valEndUtc = $this->calendarService->candleTimeToUtc($periodEndIst);

        return $valStartUtc->lessThanOrEqualTo($hypEndUtc) && $valEndUtc->greaterThanOrEqualTo($hypStartUtc);
    }

    /**
     * @param  array<string, int|float>  $params
     */
    private function hashParameters(array $params): string
    {
        ksort($params);

        return hash('sha256', json_encode($params, JSON_THROW_ON_ERROR));
    }
}
