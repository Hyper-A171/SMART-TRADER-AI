<?php

namespace App\Services\Learning;

use App\Models\Instrument;
use App\Models\LearningAlert;
use App\Models\LearningExperiment;
use App\Models\ModelVersion;
use App\Models\TradingStrategy;
use App\Services\Backtesting\BacktestService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Validates proposed strategy improvements on unseen out-of-sample historical data
 * and enforces strict gating so unvalidated experiments can never be promoted.
 */
class ExperimentValidationService
{
    public function __construct(
        private readonly BacktestService $backtestService,
    ) {}

    /**
     * Validate a proposed experiment against baseline on unseen out-of-sample candles.
     */
    public function validateOnUnseenData(
        LearningExperiment $experiment,
        Instrument $instrument,
        string $timeframe = '1d',
    ): LearningExperiment {
        $strategy = $experiment->strategy()->firstOrFail();
        $changes = $experiment->proposed_changes_json ?? [];
        $candidateParams = $changes['candidate_parameters'] ?? ($strategy->parameters ?? []);

        $baselineResult = $this->backtestService->run(
            strategy: $strategy,
            instrument: $instrument,
            timeframe: $timeframe,
            outOfSampleOnly: true,
            userId: $experiment->user_id,
        );

        // Run candidate parameters in-memory without mutating the live strategy.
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

        $candidateResult = $this->backtestService->run(
            strategy: $candidateStrategy,
            instrument: $instrument,
            timeframe: $timeframe,
            outOfSampleOnly: true,
            userId: $experiment->user_id,
        );

        $passed = ((float) $candidateResult->final_capital >= (float) $baselineResult->final_capital)
            && ((float) $candidateResult->profit_factor >= (float) $baselineResult->profit_factor)
            && ((float) $candidateResult->max_drawdown_pct <= ((float) $baselineResult->max_drawdown_pct + 0.50));

        $now = Carbon::now();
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
                'instrument' => $instrument->symbol,
                'timeframe' => $timeframe,
                'final_capital' => (float) $candidateResult->final_capital,
                'win_rate' => (float) $candidateResult->win_rate,
                'profit_factor' => (float) $candidateResult->profit_factor,
                'max_drawdown_pct' => (float) $candidateResult->max_drawdown_pct,
                'sharpe_ratio' => (float) $candidateResult->sharpe_ratio,
            ],
            'validated_at' => $now,
        ]);

        $experiment->update([
            'candidate_model_version_id' => $candidateModel->id,
            'status' => $passed ? 'VALIDATED' : 'REJECTED',
            'passed_unseen_validation' => $passed,
            'validation_results_json' => [
                'instrument' => $instrument->symbol,
                'timeframe' => $timeframe,
                'baseline' => [
                    'final_capital' => (float) $baselineResult->final_capital,
                    'profit_factor' => (float) $baselineResult->profit_factor,
                    'max_drawdown_pct' => (float) $baselineResult->max_drawdown_pct,
                    'win_rate' => (float) $baselineResult->win_rate,
                ],
                'candidate' => [
                    'final_capital' => (float) $candidateResult->final_capital,
                    'profit_factor' => (float) $candidateResult->profit_factor,
                    'max_drawdown_pct' => (float) $candidateResult->max_drawdown_pct,
                    'win_rate' => (float) $candidateResult->win_rate,
                ],
                'passed' => $passed,
            ],
            'validated_at' => $now,
        ]);

        LearningAlert::query()->create([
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
                'Unseen %s (%s) test: Candidate final ₹%.2f (PF %.2f, MDD %.2f%%) vs Baseline ₹%.2f (PF %.2f, MDD %.2f%%). %s',
                $instrument->symbol,
                $timeframe,
                (float) $candidateResult->final_capital,
                (float) $candidateResult->profit_factor,
                (float) $candidateResult->max_drawdown_pct,
                (float) $baselineResult->final_capital,
                (float) $baselineResult->profit_factor,
                (float) $baselineResult->max_drawdown_pct,
                $passed ? 'Ready for manual approval.' : 'Blocked from promotion.'
            ),
            'context_json' => $experiment->validation_results_json,
            'is_read' => false,
        ]);

        return $experiment->fresh();
    }

    /**
     * Promote a validated experiment to the live strategy parameters only after unseen validation passes.
     */
    public function promoteExperiment(LearningExperiment $experiment): LearningExperiment
    {
        if (! $experiment->passed_unseen_validation || $experiment->status !== 'VALIDATED') {
            throw new InvalidArgumentException(
                'Cannot promote an unvalidated or rejected experiment. Unseen historical validation must pass first.'
            );
        }

        return DB::transaction(function () use ($experiment): LearningExperiment {
            $strategy = $experiment->strategy()->lockForUpdate()->firstOrFail();
            $candidateParams = $experiment->proposed_changes_json['candidate_parameters'] ?? null;

            if (! is_array($candidateParams)) {
                throw new InvalidArgumentException('Experiment is missing valid candidate parameters.');
            }

            $now = Carbon::now();

            $strategy->update([
                'parameters' => $candidateParams,
                'status' => 'ACTIVE',
                'is_experimental' => false,
            ]);

            if ($experiment->candidate_model_version_id !== null) {
                ModelVersion::query()
                    ->where('strategy_id', $strategy->id)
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
            ]);

            LearningAlert::query()->create([
                'user_id' => $experiment->user_id,
                'strategy_id' => $strategy->id,
                'experiment_id' => $experiment->id,
                'alert_type' => 'MODEL_PROMOTED',
                'severity' => 'INFO',
                'title' => sprintf('Experiment #%d manually promoted to %s', $experiment->id, $strategy->code),
                'message' => 'Validated candidate parameters are now active on the paper-trading strategy.',
                'is_read' => false,
            ]);

            return $experiment->fresh();
        });
    }
}
