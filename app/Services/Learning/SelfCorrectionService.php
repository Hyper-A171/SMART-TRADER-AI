<?php

namespace App\Services\Learning;

use App\Models\LearningExperiment;
use App\Models\ModelVersion;
use App\Models\PaperPortfolio;
use App\Models\PaperTrade;
use App\Models\TradeInvestigation;
use App\Services\Math\PerformanceMathService;
use App\Services\Math\StatisticsMathService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Monitors live/paper strategy version performance after deployment/adaptation and executes
 * evidence-based rollback to the parent validated or baseline ModelVersion while preserving memory.
 */
class SelfCorrectionService
{
    public function __construct(
        private readonly StatisticsMathService $statisticsMath,
        private readonly PerformanceMathService $performanceMath,
        private readonly LearningPatternService $patternService,
        private readonly LearningMemoryService $memoryService,
        private readonly MarketPredictionService $predictionService,
        private ?PredictiveModelTrainerService $mlTrainer = null,
    ) {}

    private function resolveMlTrainer(): PredictiveModelTrainerService
    {
        return $this->mlTrainer ??= app(PredictiveModelTrainerService::class);
    }

    /**
     * Inspect active adapted/promoted versions for live deterioration, drawdown breaches,
     * repeated mistake clusters, or drift, and roll back safely with anti-loop locking.
     *
     * @return array<string, mixed>
     */
    public function monitorAndCorrect(): array
    {
        $minTrades = max(3, (int) config('trading.learning.rollback_min_trades', 6));
        $maxDdPct = (float) config('trading.learning.rollback_max_drawdown_pct', 2.5);
        $cooldownDays = max(1, (int) config('trading.learning.rollback_cooldown_days', 14));

        $candidates = LearningExperiment::query()
            ->whereIn('status', ['PROMOTED', 'VALIDATED'])
            ->where('passed_unseen_validation', true)
            ->with(['strategy', 'portfolio', 'candidateModelVersion.parentVersion'])
            ->orderByDesc('id')
            ->get();

        $rolledBack = [];
        $checked = 0;

        foreach ($candidates as $experiment) {
            $strategy = $experiment->strategy;
            $model = $experiment->candidateModelVersion;
            if ($strategy === null || $model === null || $model->rolled_back_at !== null) {
                continue;
            }

            $isPromotedGlobal = $experiment->status === 'PROMOTED' && $model->is_promoted;
            $isActivePaperAdaptation = $experiment->status === 'VALIDATED'
                && (bool) ($experiment->proposed_changes_json['paper_entry_only'] ?? false);

            if (! $isPromotedGlobal && ! $isActivePaperAdaptation) {
                continue;
            }

            $checked++;
            $since = $experiment->promoted_at ?? $experiment->validated_at ?? $experiment->updated_at;
            $dataMode = strtoupper((string) ($experiment->portfolio?->data_mode ?: 'LIVE_MARKET_PAPER'));

            $tradesQuery = PaperTrade::query()
                ->where('strategy_id', $strategy->id)
                ->where('data_mode', $dataMode)
                ->when($experiment->portfolio_id !== null, fn ($q) => $q->where('portfolio_id', $experiment->portfolio_id))
                ->when($since !== null, fn ($q) => $q->where('exited_at', '>=', $since))
                ->orderBy('exited_at');

            $trades = $tradesQuery->get();
            if ($trades->count() < $minTrades) {
                continue;
            }

            $pnls = $trades->pluck('net_pnl')->map(fn ($v): float => (float) $v)->values()->all();
            $wins = count(array_filter($pnls, fn (float $v): bool => $v > 0.0));
            $losses = count($pnls) - $wins;
            $expStats = $this->performanceMath->expectancy($pnls);
            $pfStats = $this->performanceMath->profitFactor($pnls);
            $wilson = $this->statisticsMath->wilsonConfidenceInterval($wins, count($pnls));

            $startCapital = max(1.0, (float) ($experiment->portfolio?->starting_capital ?? config('trading.initial_capital', 1000.0)));
            $equityCurve = [$startCapital];
            foreach ($pnls as $pnl) {
                $equityCurve[] = max(1.0, end($equityCurve) + $pnl);
            }
            $mdd = $this->performanceMath->maximumDrawdown($equityCurve);

            $tradeIds = $trades->pluck('id')->all();
            $mistakeCount = TradeInvestigation::query()
                ->whereIn('trade_id', $tradeIds)
                ->whereIn('decision_quality_category', ['INCORRECT_DECISION', 'TIMING_ERROR', 'FALSE_BREAKOUT', 'REGIME_MISMATCH'])
                ->count();

            $reasons = [];
            if ($expStats['expectancy_amount'] < 0.0 && $losses > $wins) {
                $reasons[] = sprintf('Negative post-deployment expectancy ₹%.2f across %d trades.', $expStats['expectancy_amount'], count($pnls));
            }
            if ($mdd['max_drawdown_pct'] >= $maxDdPct) {
                $reasons[] = sprintf('Post-deployment drawdown %.2f%% breached %.2f%% rollback threshold.', $mdd['max_drawdown_pct'], $maxDdPct);
            }
            if ($mistakeCount >= 3) {
                $reasons[] = sprintf('Detected %d repeatable mistake investigations after adaptation.', $mistakeCount);
            }
            if ($wilson['upper'] < 0.45 && ($pfStats['profit_factor'] ?? 1.0) < 0.90) {
                $reasons[] = sprintf('Statistical deterioration: 95%% win-rate upper bound %.1f%% with PF %.2f.', $wilson['upper'] * 100.0, (float) ($pfStats['profit_factor'] ?? 0.0));
            }

            if ($reasons === []) {
                continue;
            }

            $rollbackReason = implode(' ', $reasons);
            $fallback = $this->executeRollback($experiment, $model, $rollbackReason, $cooldownDays, $dataMode);
            $rolledBack[] = [
                'experiment_id' => $experiment->id,
                'model_version_id' => $model->id,
                'fallback_version' => $fallback?->version ?? 'BASELINE',
                'reason' => $rollbackReason,
            ];
        }

        $driftAlerts = $this->checkPredictiveModelDrift();

        return [
            'checked' => $checked,
            'rolled_back_count' => count($rolledBack),
            'rolled_back' => $rolledBack,
            'predictive_drift_alerts' => $driftAlerts,
        ];
    }

    /**
     * Detect calibration drift (high Brier score over sufficient resolved predictions) per execution mode.
     *
     * @return array<int, array<string, mixed>>
     */
    private function checkPredictiveModelDrift(): array
    {
        $driftEvents = [];
        $activeModes = PaperPortfolio::query()
            ->where('is_active', true)
            ->select('user_id', 'data_mode')
            ->distinct()
            ->get();

        foreach ($activeModes as $row) {
            $user = \App\Models\User::query()->find($row->user_id);
            $mode = strtoupper((string) $row->data_mode);
            $metrics = $this->predictionService->getCalibrationAndDriftMetrics($user, $mode);

            if (! ($metrics['is_drifted'] ?? false)) {
                continue;
            }

            $reasons = implode(', ', $metrics['drift_reasons'] ?? []);
            $msg = sprintf(
                'Predictive model drift detected in %s: %s | DirAcc %.1f%% (BalAcc %.1f%%, MacroF1 %.3f, BinBrier %.4f, McBrier %.4f, ECE %.4f) across %d resolved predictions. Keeping shadow-mode/conservative safeguards active.',
                $mode,
                $reasons !== '' ? $reasons : 'CALIBRATION_DRIFT',
                (float) ($metrics['direction_accuracy_pct'] ?? 0.0),
                (float) ($metrics['balanced_accuracy_pct'] ?? 0.0),
                (float) ($metrics['macro_f1'] ?? 0.0),
                (float) ($metrics['mean_brier_score'] ?? 0.0),
                (float) ($metrics['multiclass_brier'] ?? 0.0),
                (float) ($metrics['directional_ece'] ?? 0.0),
                (int) $metrics['resolved_count']
            );

            $this->memoryService->recordLifecycleEvent(
                memoryType: 'PREDICTION_DRIFT',
                memoryKey: sprintf('pred-drift:%d:%s', (int) $row->user_id, $mode),
                userId: (int) $row->user_id,
                portfolioId: null,
                dataMode: $mode,
                strategyId: null,
                instrumentId: null,
                strategyVersionId: null,
                experimentId: null,
                notes: $msg,
                evidence: $metrics
            );

            $this->patternService->createAlertOnce([
                'user_id' => (int) $row->user_id,
                'alert_type' => 'PREDICTION_MODEL_DRIFT',
                'severity' => 'HIGH',
                'title' => sprintf('Predictive Model Drift Detected (%s)', $mode),
                'message' => $msg,
                'context_json' => $metrics,
            ], sprintf('pred-drift:%d:%s:%d', (int) $row->user_id, $mode, (int) $metrics['resolved_count']));

            $retrainResults = [];
            foreach (['15m', '1h', '1d'] as $hz) {
                $retrain = $this->resolveMlTrainer()->trainAndPersistHorizonModel($hz, $mode, null);
                $retrainResults[$hz] = [
                    'ok' => $retrain['ok'] ?? false,
                    'status' => $retrain['status'] ?? 'SKIPPED',
                    'validated' => $retrain['validated'] ?? false,
                    'model_version_id' => $retrain['model_version_id'] ?? null,
                    'retained_prior_id' => $retrain['retained_prior_id'] ?? null,
                ];
            }

            $driftEvents[] = [
                'user_id' => (int) $row->user_id,
                'data_mode' => $mode,
                'mean_brier' => $metrics['mean_brier_score'],
                'feature_psi' => $metrics['feature_drift']['max_psi'] ?? 0.0,
                'resolved_count' => $metrics['resolved_count'],
                'retrain_evaluation' => $retrainResults,
            ];
        }

        return $driftEvents;
    }

    private function executeRollback(
        LearningExperiment $experiment,
        ModelVersion $candidateModel,
        string $reason,
        int $cooldownDays,
        string $dataMode,
    ): ?ModelVersion {
        return DB::transaction(function () use ($experiment, $candidateModel, $reason, $cooldownDays, $dataMode): ?ModelVersion {
            $strategy = $experiment->strategy;
            $now = Carbon::now('UTC');
            $lockedUntil = $now->copy()->addDays($cooldownDays);

            $fallback = $candidateModel->parentVersion
                ?? ModelVersion::query()
                    ->where('strategy_id', $strategy->id)
                    ->where('id', '!=', $candidateModel->id)
                    ->whereIn('status', ['PROMOTED', 'VALIDATED', 'BASELINE'])
                    ->whereNull('rolled_back_at')
                    ->orderBy('id')
                    ->first()
                ?? $this->patternService->ensureBaselineModelVersion($strategy);

            if ($candidateModel->is_promoted && is_array($fallback->hyperparameters) && $fallback->hyperparameters !== []) {
                $strategy->update([
                    'parameters' => $fallback->hyperparameters,
                ]);
                $fallback->update(['is_promoted' => true]);
            }

            $candidateModel->update([
                'status' => 'ROLLED_BACK',
                'is_promoted' => false,
                'is_validated' => false,
                'rolled_back_at' => $now,
                'rollback_reason' => $reason,
                'applied_correction_count' => ((int) $candidateModel->applied_correction_count) + 1,
            ]);

            $experiment->update([
                'status' => 'ROLLED_BACK',
                'rollback_locked_until' => $lockedUntil,
            ]);

            $params = is_array($candidateModel->hyperparameters) ? $candidateModel->hyperparameters : [];
            ksort($params);
            $paramHash = hash('sha256', json_encode($params, JSON_THROW_ON_ERROR));
            $ownerScopeId = (int) ($experiment->user_id ?? 0);

            $this->memoryService->recordLifecycleEvent(
                memoryType: 'ROLLBACK_EVENT',
                memoryKey: sprintf('rollback:%d:%s', $strategy->id, $paramHash),
                userId: $experiment->user_id,
                portfolioId: $experiment->portfolio_id,
                dataMode: $dataMode,
                strategyId: $strategy->id,
                instrumentId: null,
                strategyVersionId: $candidateModel->id,
                experimentId: $experiment->id,
                notes: sprintf(
                    'Rolled back %s (%s) to %s; parameter vector locked until %s. Reason: %s',
                    $strategy->code,
                    $candidateModel->version,
                    $fallback->version,
                    $lockedUntil->toDateString(),
                    $reason
                ),
                evidence: [
                    'market_regime' => 'POST_DEPLOYMENT',
                    'candidate_parameters_hash' => $paramHash,
                    'locked_until_utc' => $lockedUntil->toIso8601String(),
                    'experiment_id' => $experiment->id,
                    'rolled_back_version' => $candidateModel->version,
                    'restored_version' => $fallback->version,
                    'reason' => $reason,
                ]
            );

            $this->patternService->createAlertOnce([
                'user_id' => $experiment->user_id,
                'strategy_id' => $strategy->id,
                'experiment_id' => $experiment->id,
                'alert_type' => 'MODEL_ROLLED_BACK',
                'severity' => 'HIGH',
                'title' => sprintf('Self-Correction Rollback: %s (%s -> %s)', $strategy->code, $candidateModel->version, $fallback->version),
                'message' => $reason,
                'context_json' => [
                    'experiment_id' => $experiment->id,
                    'candidate_version_id' => $candidateModel->id,
                    'fallback_version_id' => $fallback->id,
                    'locked_until_utc' => $lockedUntil->toIso8601String(),
                ],
            ], sprintf('rollback:exp:%d:model:%d', $experiment->id, $candidateModel->id));

            return $fallback;
        });
    }
}
