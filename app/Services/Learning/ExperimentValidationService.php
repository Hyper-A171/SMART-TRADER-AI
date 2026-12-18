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
use App\Services\Math\StatisticsMathService;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\Strategy\StrategySignalEvaluator;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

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
        private readonly StatisticsMathService $statisticsMath,
        private readonly LearningMemoryService $memoryService,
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

        Log::info('Experiment validation started', [
            'experiment_id' => $experiment->id,
            'strategy_name' => (string) $strategy->code,
            'stock_symbol' => (string) $instrument->symbol,
            'instrument_id' => $instrument->id,
            'timeframe' => $timeframe,
            'enforce_walk_forward' => $enforceWalkForward,
        ]);

        try {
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
                $eval['summary_json']['walk_forward'] = $wfSummary;
            }

            $insufficientReasons = array_values(array_unique(array_merge(
                $eval['insufficient_data_reasons'],
                $wfSummary['insufficient_data_reasons'] ?? []
            )));
            $performanceReasons = array_values(array_unique(array_merge(
                $eval['performance_rejection_reasons'],
                $wfSummary['performance_rejection_reasons'] ?? []
            )));

            $hasInsufficientData = $insufficientReasons !== [];
            $hasPerformanceFailure = $performanceReasons !== [];

            $finalStatus = match (true) {
                ! $hasInsufficientData && ! $hasPerformanceFailure => 'VALIDATED',
                $hasInsufficientData => 'INSUFFICIENT_DATA',
                default => 'REJECTED',
            };
            $passed = $finalStatus === 'VALIDATED';

            $displayReasons = match ($finalStatus) {
                'VALIDATED' => [],
                'INSUFFICIENT_DATA' => $insufficientReasons,
                default => $performanceReasons,
            };

            $eval['passed'] = $passed;
            $eval['rejection_reasons'] = $displayReasons;
            $eval['summary_json']['status'] = $finalStatus;
            $eval['summary_json']['passed'] = $passed;
            $eval['summary_json']['insufficient_data_reasons'] = $insufficientReasons;
            $eval['summary_json']['performance_rejection_reasons'] = $performanceReasons;
            $eval['summary_json']['rejection_reasons'] = $displayReasons;

            $candidateResult = $eval['candidate_result'];
            $baselineResult = $eval['baseline_result'];
            $now = Carbon::now();
            $baselineModel = $this->patternService->ensureBaselineModelVersion($strategy);
            $versionCount = ModelVersion::query()->where('strategy_id', $strategy->id)->count() + 1;

            $candMetrics = $eval['summary_json']['candidate'];
            $baseMetrics = $eval['summary_json']['baseline'];

            $candidateModel = ModelVersion::query()->create([
                'strategy_id' => $strategy->id,
                'version' => sprintf('v1.%d.0-exp%d', $versionCount, $experiment->id),
                'model_type' => 'RULE_PARAMETER_TUNING',
                'status' => $finalStatus,
                'is_validated' => $passed,
                'is_promoted' => false,
                'hyperparameters' => $candidateParams,
                'validation_metrics' => [
                    'instrument_id' => $instrument->id,
                    'instrument' => $instrument->symbol,
                    'timeframe' => $timeframe,
                    'status' => $finalStatus,
                    'total_trades' => (int) ($candMetrics['total_trades'] ?? 0),
                    'baseline_trades' => (int) ($baseMetrics['total_trades'] ?? 0),
                    'min_trades_required' => $eval['min_trades_required'],
                    'final_capital' => (float) ($candMetrics['final_capital'] ?? 1000.0),
                    'net_pnl' => round((float) ($candMetrics['net_pnl'] ?? 0.0), 4),
                    'win_rate' => (float) ($candMetrics['win_rate'] ?? 0.0),
                    'profit_factor' => (float) ($candMetrics['profit_factor'] ?? 0.0),
                    'expectancy' => (float) ($candMetrics['expectancy'] ?? 0.0),
                    'max_drawdown_pct' => (float) ($candMetrics['max_drawdown_pct'] ?? 0.0),
                    'sharpe_ratio' => (float) ($candidateResult?->sharpe_ratio ?? 0.0),
                    'insufficient_data_reasons' => $insufficientReasons,
                    'performance_rejection_reasons' => $performanceReasons,
                    'rejection_reasons' => $displayReasons,
                ],
                'validated_at' => $now,
            ]);

            $experiment->update([
                'baseline_model_version_id' => $experiment->baseline_model_version_id ?? $baselineModel->id,
                'candidate_model_version_id' => $candidateModel->id,
                'status' => $finalStatus,
                'passed_unseen_validation' => $passed,
                'validation_results_json' => $eval['summary_json'],
                'statistical_confidence_json' => $eval['summary_json']['statistical_confidence'] ?? null,
                'validated_at' => $now,
            ]);

            if ($experiment->hypothesis_id !== null) {
                $hypothesisStatus = match ($finalStatus) {
                    'VALIDATED' => 'TESTING',
                    'INSUFFICIENT_DATA' => 'OPEN',
                    default => 'REJECTED',
                };
                $experiment->learningHypothesis()->update([
                    'status' => $hypothesisStatus,
                    'experiment_id' => $experiment->id,
                ]);
            }

            $portfolio = $experiment->portfolio;
            if ($baselineResult !== null) {
                $this->patternService->recordStrategySnapshot(
                    portfolio: $portfolio,
                    strategy: $strategy,
                    scope: 'BACKTEST_OOS',
                    modelVersion: $baselineModel,
                    backtest: $baselineResult,
                );
            }
            if ($candidateResult !== null) {
                $this->patternService->recordStrategySnapshot(
                    portfolio: $portfolio,
                    strategy: $strategy,
                    scope: 'CANDIDATE_EVALUATION',
                    modelVersion: $candidateModel,
                    backtest: $candidateResult,
                );
            }

            $reasonSummary = $displayReasons !== [] ? implode(' ', $displayReasons) : 'All conditions passed.';

            $logContext = [
                'experiment_id' => $experiment->id,
                'strategy_name' => (string) $strategy->code,
                'stock_symbol' => (string) $instrument->symbol,
                'instrument_id' => $instrument->id,
                'timeframe' => $timeframe,
                'total_available_candles' => (int) ($eval['summary_json']['total_candles'] ?? 0),
                'required_warmup_candles' => (int) ($eval['summary_json']['warmup_candles'] ?? 0),
                'out_of_sample_candles' => (int) ($eval['summary_json']['oos_candles'] ?? 0),
                'baseline_completed_trades' => (int) ($baseMetrics['total_trades'] ?? 0),
                'candidate_completed_trades' => (int) ($candMetrics['total_trades'] ?? 0),
                'baseline_net_pnl' => (float) ($baseMetrics['net_pnl'] ?? 0.0),
                'candidate_net_pnl' => (float) ($candMetrics['net_pnl'] ?? 0.0),
                'baseline_profit_factor' => (float) ($baseMetrics['profit_factor'] ?? 0.0),
                'candidate_profit_factor' => (float) ($candMetrics['profit_factor'] ?? 0.0),
                'baseline_expectancy' => (float) ($baseMetrics['expectancy'] ?? 0.0),
                'candidate_expectancy' => (float) ($candMetrics['expectancy'] ?? 0.0),
                'walk_forward_folds_passed' => (int) ($wfSummary['passing_folds'] ?? 0),
                'walk_forward_folds_evaluated' => (int) ($wfSummary['folds_evaluated'] ?? 0),
                'hypothesis_window_overlap' => (bool) ($eval['summary_json']['hypothesis_window_overlap'] ?? false),
                'final_status' => $finalStatus,
                'reason' => $reasonSummary,
            ];

            if ($finalStatus === 'VALIDATED') {
                Log::info('Experiment validation passed', $logContext);
            } else {
                Log::warning('Experiment validation did not validate', $logContext);
            }

            $alertType = match ($finalStatus) {
                'VALIDATED' => 'EXPERIMENT_VALIDATED',
                'INSUFFICIENT_DATA' => 'EXPERIMENT_INSUFFICIENT_DATA',
                default => 'EXPERIMENT_REJECTED',
            };
            $alertSeverity = $finalStatus === 'REJECTED' ? 'MEDIUM' : 'INFO';
            $alertTitle = match ($finalStatus) {
                'VALIDATED' => sprintf('Experiment #%d PASSED unseen validation (%s)', $experiment->id, $strategy->code),
                'INSUFFICIENT_DATA' => sprintf('Experiment #%d requires more data (%s)', $experiment->id, $strategy->code),
                default => sprintf('Experiment #%d FAILED unseen validation (%s)', $experiment->id, $strategy->code),
            };
            $alertOutcomeNote = match ($finalStatus) {
                'VALIDATED' => 'Global strategy changes require manual approval.',
                'INSUFFICIENT_DATA' => 'Insufficient data (not a strategy failure). Collect more data and retry.',
                default => 'Blocked from promotion.',
            };

            $this->patternService->createAlertOnce([
                'user_id' => $experiment->user_id,
                'strategy_id' => $strategy->id,
                'experiment_id' => $experiment->id,
                'alert_type' => $alertType,
                'severity' => $alertSeverity,
                'title' => $alertTitle,
                'message' => sprintf(
                    'Unseen %s (%s) test: Candidate %d trade(s), final ₹%.2f (PF %.2f, Exp ₹%.2f, MDD %.2f%%) vs Baseline %d trade(s), final ₹%.2f (PF %.2f, Exp ₹%.2f, MDD %.2f%%). %s%s',
                    $instrument->symbol,
                    $timeframe,
                    (int) ($candMetrics['total_trades'] ?? 0),
                    (float) ($candMetrics['final_capital'] ?? 1000.0),
                    (float) ($candMetrics['profit_factor'] ?? 0.0),
                    (float) ($candMetrics['expectancy'] ?? 0.0),
                    (float) ($candMetrics['max_drawdown_pct'] ?? 0.0),
                    (int) ($baseMetrics['total_trades'] ?? 0),
                    (float) ($baseMetrics['final_capital'] ?? 1000.0),
                    (float) ($baseMetrics['profit_factor'] ?? 0.0),
                    (float) ($baseMetrics['expectancy'] ?? 0.0),
                    (float) ($baseMetrics['max_drawdown_pct'] ?? 0.0),
                    $alertOutcomeNote,
                    $displayReasons !== [] ? ' Reasons: '.implode(' ', $displayReasons) : ''
                ),
                'context_json' => $eval['summary_json'],
                'is_read' => false,
            ], sprintf('exp:%d:val:%d:%s:%s', $experiment->id, $instrument->id, $timeframe, $finalStatus));

            $dataMode = strtoupper((string) ($experiment->portfolio?->data_mode ?: ($instrument->is_demo_data ? 'DEMO' : 'LIVE_MARKET_PAPER')));
            $statConf = $eval['summary_json']['statistical_confidence'] ?? [];
            $this->memoryService->recordLifecycleEvent(
                memoryType: 'VALIDATION_OUTCOME',
                memoryKey: sprintf('val:%d:%d:%s', $experiment->id, $instrument->id, $timeframe),
                userId: $experiment->user_id,
                portfolioId: $experiment->portfolio_id,
                dataMode: $dataMode,
                strategyId: $strategy->id,
                instrumentId: $instrument->id,
                strategyVersionId: $candidateModel->id,
                experimentId: $experiment->id,
                notes: sprintf(
                    'Experiment #%d validation on %s %s finished with status %s (%d candidate trades).',
                    $experiment->id,
                    $instrument->symbol,
                    $timeframe,
                    $finalStatus,
                    (int) ($candMetrics['total_trades'] ?? 0)
                ),
                evidence: [
                    'market_regime' => 'OOS_VALIDATION',
                    'sample_size' => (int) ($candMetrics['total_trades'] ?? 0),
                    'expectancy' => (float) ($candMetrics['expectancy'] ?? 0.0),
                    'profit_factor' => (float) ($candMetrics['profit_factor'] ?? 0.0),
                    'max_drawdown_pct' => (float) ($candMetrics['max_drawdown_pct'] ?? 0.0),
                    'confidence_low' => (float) ($statConf['win_rate_wilson_95ci']['lower'] ?? 0.0),
                    'confidence_high' => (float) ($statConf['win_rate_wilson_95ci']['upper'] ?? 1.0),
                    'candidate_parameters_hash' => $eval['summary_json']['candidate_parameters_hash'] ?? null,
                    'statistical_confidence' => $statConf,
                ]
            );

            return $experiment->fresh();
        } catch (InvalidArgumentException $e) {
            Log::warning('Experiment validation rejected invalid input', [
                'experiment_id' => $experiment->id,
                'strategy_name' => (string) $strategy->code,
                'stock_symbol' => (string) $instrument->symbol,
                'instrument_id' => $instrument->id,
                'timeframe' => $timeframe,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        } catch (Throwable $e) {
            Log::error('Experiment validation unexpected exception', [
                'experiment_id' => $experiment->id,
                'strategy_name' => (string) $strategy->code,
                'stock_symbol' => (string) $instrument->symbol,
                'instrument_id' => $instrument->id,
                'timeframe' => $timeframe,
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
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

        $promoAudit = $this->evaluatePromotionStatisticalReadiness($experiment, $recheck['summary_json']);
        if (! $promoAudit['eligible']) {
            $experiment->update([
                'statistical_audit_status' => 'REJECTED_UNSUPPORTED_STATS',
                'statistical_audit_notes' => $promoAudit,
            ]);

            throw new InvalidArgumentException(
                'Statistical promotion gate rejected experiment: '.implode(' ', $promoAudit['reasons'])
            );
        }

        return DB::transaction(function () use ($experiment, $strategy, $candidateParams, $currentBaselineParams, $recheck, $promoAudit): LearningExperiment {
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
                'statistical_audit_status' => 'STATISTICALLY_SUPPORTED',
                'statistical_audit_notes' => $promoAudit,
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
     *     insufficient_data_reasons: array<int, string>,
     *     performance_rejection_reasons: array<int, string>,
     *     rejection_reasons: array<int, string>,
     *     baseline_result: ?BacktestResult,
     *     candidate_result: ?BacktestResult,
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
        $minTrades = max(1, (int) config('trading.learning.min_validation_trades', 5));
        $requiredWarmup = $this->signalEvaluator->warmupBarsRequired($candidateStrategy);
        $minRequiredBars = max(35, $requiredWarmup + 5);

        $totalAvailableCandles = MarketCandle::query()
            ->where('instrument_id', $instrument->id)
            ->where('timeframe', $timeframe)
            ->where('is_demo', $effectiveOnlyDemo)
            ->when(! $effectiveOnlyDemo, fn ($q) => $q->where('is_completed', true))
            ->count();

        $insufficientDataReasons = [];
        $performanceRejectionReasons = [];

        if ($totalAvailableCandles === 0) {
            $reason = sprintf(
                'No completed %s candles available for %s (at least %d required). Collect historical data and retry.',
                $timeframe,
                $instrument->symbol,
                $minRequiredBars
            );
            $insufficientDataReasons[] = $reason;

            return [
                'passed' => false,
                'min_trades_required' => $minTrades,
                'insufficient_data_reasons' => $insufficientDataReasons,
                'performance_rejection_reasons' => [],
                'rejection_reasons' => $insufficientDataReasons,
                'baseline_result' => null,
                'candidate_result' => null,
                'summary_json' => [
                    'status' => 'INSUFFICIENT_DATA',
                    'instrument_id' => $instrument->id,
                    'instrument' => $instrument->symbol,
                    'timeframe' => $timeframe,
                    'min_trades_required' => $minTrades,
                    'total_candles' => 0,
                    'warmup_candles' => $requiredWarmup,
                    'oos_candles' => 0,
                    'hypothesis_window_overlap' => false,
                    'baseline_parameters_hash' => $this->hashParameters($baselineParams),
                    'candidate_parameters_hash' => $this->hashParameters($candidateParams),
                    'baseline' => ['total_trades' => 0, 'final_capital' => 1000.0, 'net_pnl' => 0.0, 'profit_factor' => 0.0, 'expectancy' => 0.0, 'max_drawdown_pct' => 0.0, 'win_rate' => 0.0],
                    'candidate' => ['total_trades' => 0, 'final_capital' => 1000.0, 'net_pnl' => 0.0, 'profit_factor' => 0.0, 'expectancy' => 0.0, 'max_drawdown_pct' => 0.0, 'win_rate' => 0.0],
                    'insufficient_data_reasons' => $insufficientDataReasons,
                    'performance_rejection_reasons' => [],
                    'rejection_reasons' => $insufficientDataReasons,
                    'passed' => false,
                ],
            ];
        }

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

        $candDiag = $candidateResult->metrics_json['diagnostics'] ?? [];
        $totalCandles = (int) ($candDiag['total_candles'] ?? $totalAvailableCandles);
        $warmupCandles = (int) ($candDiag['strategy_warmup_candles'] ?? $requiredWarmup);
        $oosCandles = (int) ($candDiag['candles_evaluated'] ?? 0);
        $zeroTradeStatus = (string) ($candDiag['zero_trade_status'] ?? '');

        if ($totalCandles < $minRequiredBars || $zeroTradeStatus === 'INSUFFICIENT_DATA') {
            $insufficientDataReasons[] = sprintf(
                'Only %d %s candle(s) available for %s; at least %d required (%d warm-up + evaluation window). Collect more historical data and retry.',
                $totalCandles,
                $timeframe,
                $instrument->symbol,
                $minRequiredBars,
                $warmupCandles
            );
        }

        $hasOverlap = $experiment !== null && $this->hasHypothesisWindowOverlap($experiment, $instrument, $candidateResult->period_start, $candidateResult->period_end);
        if ($hasOverlap) {
            $insufficientDataReasons[] = sprintf(
                'Out-of-sample period (%s to %s) overlaps the exact historical window used to generate the hypothesis. Collect newer independent data or test on another instrument and retry.',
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
                $performanceRejectionReasons[] = 'Undefined or non-finite backtest metric encountered.';

                break;
            }
        }

        if ($candTrades === 0 || $baseTrades === 0) {
            $insufficientDataReasons[] = sprintf(
                'Zero completed out-of-sample trades on %s (%s) (baseline: %d, candidate: %d; at least %d required). Collect more historical data or test another symbol/timeframe and retry.',
                $instrument->symbol,
                $timeframe,
                $baseTrades,
                $candTrades,
                $minTrades
            );
        } elseif ($candTrades < $minTrades || $baseTrades < $minTrades) {
            $insufficientDataReasons[] = sprintf(
                'Only %d candidate and %d baseline completed trade(s) available. At least %d are required. Collect more historical data and retry.',
                $candTrades,
                $baseTrades,
                $minTrades
            );
        }

        if ($candNetPnl <= $baseNetPnl) {
            $performanceRejectionReasons[] = sprintf(
                'Candidate net P&L (₹%.2f) did not strictly improve over baseline (₹%.2f).',
                $candNetPnl,
                $baseNetPnl
            );
        }

        if ($baseNoLoss && ! $candNoLoss) {
            $performanceRejectionReasons[] = sprintf(
                'Candidate profit factor (%.2f) did not match zero-loss baseline.',
                $candPf
            );
        } elseif (! $candNoLoss) {
            $minRequiredPf = max(1.0, $basePf);
            if ($candPf < $minRequiredPf) {
                $performanceRejectionReasons[] = sprintf(
                    'Candidate profit factor (%.2f) is below required %.2f.',
                    $candPf,
                    $minRequiredPf
                );
            }
        }

        if ($candExp <= $baseExp) {
            $performanceRejectionReasons[] = sprintf(
                'Candidate expectancy (₹%.2f) did not improve over baseline (₹%.2f).',
                $candExp,
                $baseExp
            );
        }

        if ($candMdd > ($baseMdd + 0.50)) {
            $performanceRejectionReasons[] = sprintf(
                'Candidate max drawdown (%.2f%%) degraded beyond 0.50%% tolerance vs baseline (%.2f%%).',
                $candMdd,
                $baseMdd
            );
        }

        $ownerScopeId = (int) ($userId ?? $experiment?->user_id ?? 0);
        $resolvedDataMode = strtoupper((string) ($dataMode ?: ($effectiveOnlyDemo ? 'DEMO' : 'LIVE_MARKET_PAPER')));
        $candidateHash = $this->hashParameters($candidateParams);
        if ($this->memoryService->isParameterHashLocked($ownerScopeId, $resolvedDataMode, $strategy->id, $candidateHash)) {
            $performanceRejectionReasons[] = 'Candidate parameter vector is currently locked following a post-promotion rollback cooldown.';
        }

        $statisticalConfidence = $this->computeStatisticalConfidenceSummary(
            $baselineResult,
            $candidateResult,
            $experiment,
            $minTrades
        );

        $passed = $insufficientDataReasons === [] && $performanceRejectionReasons === [];
        $combinedReasons = $insufficientDataReasons !== [] ? $insufficientDataReasons : $performanceRejectionReasons;

        $summaryJson = [
            'instrument_id' => $instrument->id,
            'instrument' => $instrument->symbol,
            'timeframe' => $timeframe,
            'min_trades_required' => $minTrades,
            'total_candles' => $totalCandles,
            'warmup_candles' => $warmupCandles,
            'oos_candles' => $oosCandles,
            'hypothesis_window_overlap' => $hasOverlap,
            'note' => sprintf('%d trades is a preliminary engineering check, not statistical proof of live market edge.', $minTrades),
            'statistical_confidence' => $statisticalConfidence,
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
                'profit_factor' => $candNoLoss ? null : $candPf,
                'profit_factor_zero_loss' => $candNoLoss,
                'profit_factor_display' => $candNoLoss ? 'INF (0 losses)' : number_format($candPf, 2, '.', ''),
                'expectancy' => $candExp,
                'max_drawdown_pct' => $candMdd,
                'win_rate' => (float) $candidateResult->win_rate,
            ],
            'insufficient_data_reasons' => $insufficientDataReasons,
            'performance_rejection_reasons' => $performanceRejectionReasons,
            'rejection_reasons' => $combinedReasons,
            'passed' => $passed,
        ];

        return [
            'passed' => $passed,
            'min_trades_required' => $minTrades,
            'insufficient_data_reasons' => $insufficientDataReasons,
            'performance_rejection_reasons' => $performanceRejectionReasons,
            'rejection_reasons' => $combinedReasons,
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
        $wfInsufficientReasons = [];
        $wfPerformanceReasons = [];

        if ($excludedOverlapCount > 0 && $evaluatedFolds === 0) {
            $wfInsufficientReasons[] = 'All chronological walk-forward folds overlapped the historical hypothesis generation window; supply newer unseen candles or another instrument and retry.';
        } elseif ($evaluatedFolds < 2) {
            $wfInsufficientReasons[] = sprintf('Walk-forward validation requires at least 2 non-overlapping folds (evaluated: %d). Collect more historical data and retry.', $evaluatedFolds);
        }

        if ($totalCandTrades < $minTrades || $totalBaseTrades < 1) {
            $wfInsufficientReasons[] = sprintf(
                'Insufficient non-overlapping walk-forward trades (baseline: %d, candidate: %d; minimum candidate trades required: %d). Collect more historical data and retry.',
                $totalBaseTrades,
                $totalCandTrades,
                $minTrades
            );
        }

        if ($netPnlDelta <= 0.0) {
            $wfPerformanceReasons[] = sprintf('Cumulative walk-forward net P&L delta (₹%.2f) did not strictly improve over baseline.', $netPnlDelta);
        }

        if ($evaluatedFolds >= 2 && $passingFolds < (int) ceil($evaluatedFolds / 2)) {
            $wfPerformanceReasons[] = sprintf('Only %d/%d non-overlapping walk-forward folds outperformed baseline.', $passingFolds, $evaluatedFolds);
        }

        $passedWf = $wfInsufficientReasons === [] && $wfPerformanceReasons === [];
        $rejectionReasons = $wfInsufficientReasons !== [] ? $wfInsufficientReasons : $wfPerformanceReasons;

        $wfSummary = [
            'folds_evaluated' => $evaluatedFolds,
            'total_folds_configured' => count($folds),
            'excluded_overlap_folds' => $excludedOverlapCount,
            'passing_folds' => $passingFolds,
            'total_baseline_trades' => $totalBaseTrades,
            'total_candidate_trades' => $totalCandTrades,
            'net_pnl_delta' => round($netPnlDelta, 4),
            'passed_walk_forward' => $passedWf,
            'insufficient_data_reasons' => $wfInsufficientReasons,
            'performance_rejection_reasons' => $wfPerformanceReasons,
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

    /**
     * Compute statistical confidence intervals, Welch two-sample significance, Bonferroni correction,
     * and honest sample sufficiency notes without distorting existing deterministic validation gates.
     *
     * @return array<string, mixed>
     */
    private function computeStatisticalConfidenceSummary(
        BacktestResult $baselineResult,
        BacktestResult $candidateResult,
        ?LearningExperiment $experiment,
        int $minTrades,
    ): array {
        $baseTradesList = $baselineResult->metrics_json['trades'] ?? ($baselineResult->metrics_json['trades_sample'] ?? []);
        $candTradesList = $candidateResult->metrics_json['trades'] ?? ($candidateResult->metrics_json['trades_sample'] ?? []);

        $basePnls = array_map(
            static fn (array $row): float => (float) ($row['net_pnl'] ?? 0.0),
            is_array($baseTradesList) ? $baseTradesList : []
        );
        $candPnls = array_map(
            static fn (array $row): float => (float) ($row['net_pnl'] ?? 0.0),
            is_array($candTradesList) ? $candTradesList : []
        );

        $candCount = (int) $candidateResult->total_trades;
        $candWins = count(array_filter($candPnls, static fn (float $v): bool => $v > 0.0));
        if ($candCount > 0 && $candPnls === []) {
            $candWins = max(0, min($candCount, (int) round(((float) $candidateResult->win_rate / 100.0) * $candCount)));
        }

        $wilson = $this->statisticsMath->wilsonConfidenceInterval($candWins, max(1, $candCount));
        $expectancyCi = count($candPnls) >= 1 ? $this->statisticsMath->meanConfidenceInterval($candPnls) : null;
        $welch = $this->statisticsMath->twoSampleWelchTStat($basePnls, $candPnls);

        $trials = max(1, (int) ($experiment?->optimization_evidence_json['optimization_trials_count'] ?? 1));
        $bonferroniAlpha = $this->statisticsMath->bonferroniThreshold(0.05, $trials);
        $statisticalMin = max($minTrades, (int) config('trading.learning.statistical_min_trades', 10));
        $fullTarget = max($statisticalMin, (int) config('trading.learning.full_statistical_sample_target', 30));

        return [
            'candidate_sample_size' => $candCount,
            'statistical_min_trades' => $statisticalMin,
            'full_statistical_sample_target' => $fullTarget,
            'meets_statistical_min_trades' => $candCount >= $statisticalMin,
            'meets_full_statistical_sample' => $candCount >= $fullTarget,
            'win_rate_wilson_95ci' => $wilson,
            'expectancy_95ci' => $expectancyCi,
            'welch_t_test_vs_baseline' => $welch,
            'bonferroni_trials' => $trials,
            'bonferroni_alpha' => $bonferroniAlpha,
            'passes_bonferroni_alpha' => $welch !== null && ($welch['two_tailed_p'] <= $bonferroniAlpha) && ($welch['t_stat'] > 0.0),
            'uncertainty_warning' => $candCount < $fullTarget
                ? sprintf('Sample size (%d) is below full statistical confidence target (%d); interpret edge with caution.', $candCount, $fullTarget)
                : null,
        ];
    }

    /**
     * Chronological zero-look-ahead shadow comparison evaluating existing deterministic baseline signals
     * against predictive EV + calibrated confidence across unseen out-of-sample candles.
     *
     * @return array<string, mixed>
     */
    public function comparePredictiveVsBaselineChronological(
        TradingStrategy $strategy,
        Instrument $instrument,
        string $timeframe = '15m',
        int $limit = 160,
    ): array {
        $onlyDemo = (bool) $instrument->is_demo_data;
        $candles = MarketCandle::query()
            ->where('instrument_id', $instrument->id)
            ->where('timeframe', $timeframe)
            ->where('is_demo', $onlyDemo)
            ->when(! $onlyDemo, fn ($q) => $q->where('is_completed', true))
            ->orderByDesc('candle_time')
            ->limit(max(60, $limit))
            ->get()
            ->sortBy('candle_time')
            ->map(static fn (MarketCandle $c): array => [
                'candle_time' => $c->candle_time->format('Y-m-d H:i:s'),
                'open' => (float) $c->open,
                'high' => (float) $c->high,
                'low' => (float) $c->low,
                'close' => (float) $c->close,
                'volume' => (int) $c->volume,
            ])
            ->values()
            ->all();

        $n = count($candles);
        $warmup = max(35, $this->signalEvaluator->warmupBarsRequired($strategy));
        if ($n <= $warmup + 6) {
            return [
                'status' => 'INSUFFICIENT_DATA',
                'candles_available' => $n,
                'baseline_signals' => 0,
                'predictive_trades' => 0,
                'calibration' => null,
            ];
        }

        $splitIdx = max($warmup + 2, (int) floor($n * 0.65));
        $predictionSvc = app(MarketPredictionService::class);
        $probs = [];
        $outcomes = [];
        $baseReturns = [];
        $predReturns = [];
        $dirCorrect = 0;

        for ($i = $splitIdx; $i < $n - 1; $i++) {
            $historySlice = array_slice($candles, 0, $i + 1);
            $signal = $this->signalEvaluator->evaluate($strategy, $historySlice, null, $timeframe);
            $forecast = $predictionSvc->predictForInstrument(
                instrument: $instrument,
                timeframe: $timeframe,
                portfolio: null,
                strategy: $strategy,
                candlesOverride: $historySlice,
                asOf: \Carbon\Carbon::parse($candles[$i]['candle_time'], 'Asia/Kolkata'),
                stopLossPrice: isset($signal['stop_loss_price']) ? (float) $signal['stop_loss_price'] : null,
                targetPrice: isset($signal['target_price']) ? (float) $signal['target_price'] : null,
                horizonCode: $timeframe === '1d' ? '1d' : '15m',
            );

            if (($forecast['status'] ?? '') !== 'READY') {
                continue;
            }

            $entry = max(0.05, (float) $candles[$i]['close']);
            $end = $i + max(1, (int) $forecast['horizon_bars']);
            if ($end >= $n) {
                continue;
            }
            $nextClose = (float) $candles[$end]['close'];
            $barRetPct = round((($nextClose - $entry) / $entry) * 100.0, 4);

            $actualDir = $barRetPct >= 0.20 ? 'BULLISH' : ($barRetPct <= -0.20 ? 'BEARISH' : 'SIDEWAYS');
            if ($actualDir === ($forecast['direction_label'] ?? 'SIDEWAYS')) {
                $dirCorrect++;
            }

            $targetHit = 0.0;
            for ($j = $i + 1; $j <= $end; $j++) {
                if ($forecast['stop_loss_price'] !== null && $candles[$j]['low'] <= $forecast['stop_loss_price']) {
                    break;
                }
                if ($forecast['target_price'] !== null && $candles[$j]['high'] >= $forecast['target_price']) {
                    $targetHit = 1.0;
                    break;
                }
            }
            $probs[] = (float) ($forecast['prob_target_before_sl'] ?? 0.0);
            $outcomes[] = $targetHit;

            if (($signal['action'] ?? 'HOLD') === 'BUY') {
                $baseReturns[] = $barRetPct;
                if (($forecast['is_tradeable'] ?? false) === true) {
                    $predReturns[] = $barRetPct;
                }
            }
        }

        $evalCount = count($probs);
        $calibration = $this->statisticsMath->calibrationSummary($probs, $outcomes, 5);

        return [
            'status' => $evalCount > 0 ? 'COMPLETED' : 'INSUFFICIENT_DATA',
            'candles_available' => $n,
            'oos_bars_evaluated' => $evalCount,
            'direction_accuracy_pct' => $evalCount > 0 ? round(($dirCorrect / $evalCount) * 100.0, 2) : null,
            'baseline_buy_signals' => count($baseReturns),
            'predictive_approved_signals' => count($predReturns),
            'baseline_mean_return_pct' => $baseReturns !== [] ? round($this->statisticsMath->mean($baseReturns), 4) : null,
            'predictive_mean_return_pct' => $predReturns !== [] ? round($this->statisticsMath->mean($predReturns), 4) : null,
            'calibration' => $calibration,
        ];
    }

    /**
     * Evaluate whether an experiment meets strict statistical promotion standards (sample size,
     * positive expectancy, drawdown bounds, multi-fold walk-forward, and Welch/Bonferroni significance).
     *
     * @param  array<string, mixed>|null  $summaryOverride
     * @return array{eligible: bool, status: string, reasons: array<int, string>, metrics: array<string, mixed>}
     */
    public function evaluatePromotionStatisticalReadiness(LearningExperiment $experiment, ?array $summaryOverride = null): array
    {
        $summary = $summaryOverride ?? (is_array($experiment->validation_results_json) ? $experiment->validation_results_json : []);
        $stat = is_array($summary['statistical_confidence'] ?? null)
            ? $summary['statistical_confidence']
            : (is_array($experiment->statistical_confidence_json) ? $experiment->statistical_confidence_json : []);
        $wf = is_array($experiment->walk_forward_json) ? $experiment->walk_forward_json : ($summary['walk_forward'] ?? []);

        $candTrades = (int) ($summary['candidate']['total_trades'] ?? $stat['candidate_sample_size'] ?? 0);
        $candExp = (float) ($summary['candidate']['expectancy'] ?? 0.0);
        $candMdd = (float) ($summary['candidate']['max_drawdown_pct'] ?? 0.0);
        $minPromoTrades = max(1, (int) config('trading.learning.promotion_min_trades', 10));
        $maxPromoMdd = (float) config('trading.learning.rollback_max_drawdown_pct', 4.0);
        $requireWf = (bool) config('trading.learning.require_walk_forward_for_promotion', true);
        $requireBonf = (bool) config('trading.learning.require_bonferroni_promotion', true);

        $reasons = [];
        if ($candTrades < $minPromoTrades) {
            $reasons[] = sprintf('Insufficient candidate OOS trades for promotion (%d < required %d).', $candTrades, $minPromoTrades);
        }
        if ($candExp <= 0.0) {
            $reasons[] = sprintf('Candidate net expectancy (₹%.2f) must be strictly positive after transaction costs.', $candExp);
        }
        if ($candMdd > $maxPromoMdd) {
            $reasons[] = sprintf('Candidate max drawdown (%.2f%%) exceeds %.2f%% promotion limit.', $candMdd, $maxPromoMdd);
        }

        if ($requireWf) {
            $wfEval = (int) ($wf['folds_evaluated'] ?? 0);
            $wfPassed = (bool) ($wf['passed_walk_forward'] ?? false);
            if (! $wfPassed || $wfEval < 2) {
                $reasons[] = sprintf('Walk-forward validation with >= 2 non-overlapping folds must pass before promotion (evaluated=%d, passed=%s).', $wfEval, $wfPassed ? 'true' : 'false');
            }
        }

        $welch = $stat['welch_t_test_vs_baseline'] ?? null;
        if ($requireBonf) {
            if (! is_array($welch)) {
                $reasons[] = 'Welch two-sample t-test evidence is missing or sample size per arm < 2.';
            } elseif (! ($stat['passes_bonferroni_alpha'] ?? false)) {
                $reasons[] = sprintf(
                    'Failed Bonferroni significance gate (Welch two-tailed p=%.4f > alpha=%.4f, t=%.4f).',
                    (float) ($welch['two_tailed_p'] ?? 1.0),
                    (float) ($stat['bonferroni_alpha'] ?? 0.05),
                    (float) ($welch['t_stat'] ?? 0.0)
                );
            }
        }

        $eligible = $reasons === [];

        return [
            'eligible' => $eligible,
            'status' => $eligible ? 'STATISTICALLY_SUPPORTED' : 'UNSUPPORTED_HISTORICAL_PROMOTION',
            'reasons' => $reasons,
            'metrics' => [
                'candidate_trades' => $candTrades,
                'min_promotion_trades' => $minPromoTrades,
                'candidate_expectancy' => $candExp,
                'welch_two_tailed_p' => is_array($welch) ? ($welch['two_tailed_p'] ?? null) : null,
                'bonferroni_alpha' => $stat['bonferroni_alpha'] ?? null,
                'passes_bonferroni_alpha' => (bool) ($stat['passes_bonferroni_alpha'] ?? false),
                'walk_forward_passed' => (bool) ($wf['passed_walk_forward'] ?? false),
                'walk_forward_folds' => (int) ($wf['folds_evaluated'] ?? 0),
            ],
        ];
    }

    /**
     * Audit all previously promoted experiments and flag statistically unsupported historical promotions
     * (e.g. Experiment #5 promoted under legacy n=5 / p=0.9225 thresholds) without overwriting trade history.
     *
     * @return array<int, array<string, mixed>>
     */
    public function auditPromotedModels(bool $persistAuditFields = true): array
    {
        $promoted = LearningExperiment::query()
            ->where('status', 'PROMOTED')
            ->orderBy('id')
            ->get();

        $results = [];
        foreach ($promoted as $experiment) {
            $audit = $this->evaluatePromotionStatisticalReadiness($experiment);
            if ($persistAuditFields) {
                $experiment->update([
                    'statistical_audit_status' => $audit['status'],
                    'statistical_audit_notes' => $audit,
                ]);
            }
            $results[] = [
                'experiment_id' => $experiment->id,
                'strategy_id' => $experiment->strategy_id,
                'eligible' => $audit['eligible'],
                'status' => $audit['status'],
                'reasons' => $audit['reasons'],
                'metrics' => $audit['metrics'],
            ];
        }

        return $results;
    }
}
