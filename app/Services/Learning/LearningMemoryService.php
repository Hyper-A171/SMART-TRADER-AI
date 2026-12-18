<?php

namespace App\Services\Learning;

use App\Models\Instrument;
use App\Models\LearningExperiment;
use App\Models\LearningMemory;
use App\Models\ModelVersion;
use App\Models\PaperPortfolio;
use App\Models\PaperTrade;
use App\Models\TradeErrorReport;
use App\Models\TradeInvestigation;
use App\Models\TradingStrategy;
use App\Services\Math\PerformanceMathService;
use App\Services\Math\StatisticsMathService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Permanent, mode-isolated learning memory storing Bayesian beliefs, confidence bounds,
 * mistakes, winning patterns, validation outcomes, applied corrections, and rollback history.
 */
class LearningMemoryService
{
    public function __construct(
        private readonly StatisticsMathService $stats,
        private readonly PerformanceMathService $performanceMath,
    ) {}

    /**
     * Update persistent Bayesian and statistical memory after a trade investigation completes.
     */
    public function recordTradeMemory(
        PaperTrade $trade,
        TradeInvestigation $investigation,
        TradeErrorReport $report,
    ): ?LearningMemory {
        $portfolio = $trade->portfolio;
        $userId = $portfolio?->user_id;
        $ownerScopeId = (int) ($userId ?? 0);
        $dataMode = strtoupper((string) ($trade->data_mode ?: ($portfolio?->data_mode ?: 'DEMO')));
        $regime = (string) ($investigation->entry_regime ?: 'UNKNOWN');
        $strategyId = $trade->strategy_id;
        $instrumentId = $trade->instrument_id;
        $history = $dataMode === 'LIVE_MARKET_PAPER' ? ($trade->instrument?->tick_history ?? []) : [];
        $verifiedFrom = $history ? Carbon::parse(min(array_keys($history)), 'Asia/Kolkata')->utc() : null;
        if ($verifiedFrom && (! $trade->entered_at || $trade->entered_at->lt($verifiedFrom))) {
            return null;
        }

        // Prevent system calculation or legacy tick-size bugs from contaminating genuine strategy performance memories.
        if ($investigation->decision_quality_category === 'DATA_OR_EXECUTION_ERROR') {
            $errKey = sprintf(
                'syserr:%d:%d:%d:%s',
                (int) ($trade->portfolio_id ?? 0),
                (int) ($strategyId ?? 0),
                (int) ($instrumentId ?? 0),
                $regime
            );

            return $this->upsertSafe($ownerScopeId, $dataMode, $errKey, [
                'user_id' => $userId,
                'portfolio_id' => $trade->portfolio_id,
                'strategy_id' => $strategyId,
                'instrument_id' => $instrumentId,
                'memory_type' => 'SYSTEM_EXECUTION_ERROR',
                'market_regime' => $regime,
                'sample_size' => 1,
                'win_count' => 0,
                'loss_count' => 0,
                'bayesian_alpha' => 2.0,
                'bayesian_beta' => 2.0,
                'posterior_win_prob' => 0.5000,
                'confidence_low' => 0.0,
                'confidence_high' => 1.0,
                'expectancy' => 0.0,
                'profit_factor' => 0.0,
                'max_drawdown_pct' => 0.0,
                'avg_slippage' => 0.0,
                'avg_charges' => round((float) $trade->total_charges, 4),
                'evidence_json' => [
                    'latest_trade_id' => $trade->id,
                    'excluded_from_strategy_edge' => true,
                    'latest_root_cause' => $report->root_cause_category,
                    'decision_quality_category' => 'DATA_OR_EXECUTION_ERROR',
                ],
                'notes' => sprintf('System execution/tick contamination excluded from strategy edge (%s): Trade #%d.', $regime, $trade->id),
                'last_observed_at' => Carbon::now(),
            ]);
        }

        $memoryType = match ($investigation->decision_quality_category) {
            'SUCCESSFUL_REPEATABLE' => 'SUCCESS_PATTERN',
            'NORMAL_MARKET_LOSS', 'UNKNOWN' => 'DECISION_EVIDENCE',
            default => (float) $trade->net_pnl > 0.0 ? 'SUCCESS_PATTERN' : 'MISTAKE_PATTERN',
        };

        $memoryKey = sprintf(
            'trade:%d:%d:%d:%s',
            (int) ($trade->portfolio_id ?? 0),
            (int) ($strategyId ?? 0),
            (int) ($instrumentId ?? 0),
            $regime
        );

        $trades = PaperTrade::query()
            ->where('portfolio_id', $trade->portfolio_id)
            ->where('data_mode', $dataMode)
            ->where('strategy_id', $strategyId)
            ->where('instrument_id', $instrumentId)
            ->when($verifiedFrom, fn ($q) => $q->where('entered_at', '>=', $verifiedFrom))
            ->whereHas('investigation', fn ($q) => $q
                ->where('entry_regime', $regime)
                ->where('decision_quality_category', '!=', 'DATA_OR_EXECUTION_ERROR'))
            ->orderBy('id')
            ->get();

        $pnls = $trades->pluck('net_pnl')->map(fn ($v): float => (float) $v)->values()->all();
        if ($pnls === []) {
            $pnls = [(float) $trade->net_pnl];
        }

        $wins = count(array_filter($pnls, fn (float $p): bool => $p > 0.0));
        $losses = count(array_filter($pnls, fn (float $p): bool => $p <= 0.0));
        $n = count($pnls);

        $bayes = $this->stats->bayesianBetaPosterior(2.0, 2.0, $wins, $losses);
        $wilson = $this->stats->wilsonConfidenceInterval($wins, $n);
        $expStats = $this->performanceMath->expectancy($pnls);
        $pfStats = $this->performanceMath->profitFactor($pnls);

        $avgCharges = round((float) ($trades->avg('total_charges') ?? $trade->total_charges), 4);
        $avgSlippage = round((float) ($investigation->slippage_estimate ?? 0.0), 4);

        $equityCurve = [max(1.0, (float) ($portfolio?->starting_capital ?? 1000.0))];
        foreach ($pnls as $pnl) {
            $equityCurve[] = max(1.0, end($equityCurve) + $pnl);
        }
        $mdd = $this->performanceMath->maximumDrawdown($equityCurve);

        $horizonCode = strtolower(trim((string) (
            $investigation->entry_indicators_json['timeframe']
            ?? ($trade->trading_style === \App\Enums\TradingStyle::Swing ? '1d' : '15m')
        )));

        // Maintain timeframe-isolated breakdown inside the canonical LearningMemory row so row counts stay 1:1.
        $tfGroups = [];
        foreach ($trades as $t) {
            $invTf = $t->investigation?->entry_indicators_json['timeframe'] ?? null;
            $tTf = strtolower(trim((string) ($invTf ?? ($t->trading_style === \App\Enums\TradingStyle::Swing ? '1d' : '15m'))));
            $tfGroups[$tTf][] = (float) $t->net_pnl;
        }
        $tfBreakdown = [];
        foreach ($tfGroups as $tTf => $tfPnls) {
            $tfWins = count(array_filter($tfPnls, fn (float $p): bool => $p > 0.0));
            $tfLosses = count($tfPnls) - $tfWins;
            $tfBayes = $this->stats->bayesianBetaPosterior(2.0, 2.0, $tfWins, $tfLosses);
            $tfWilson = $this->stats->wilsonConfidenceInterval($tfWins, count($tfPnls));
            $tfExp = $this->performanceMath->expectancy($tfPnls);
            $tfPf = $this->performanceMath->profitFactor($tfPnls);
            $tfBreakdown[$tTf] = [
                'sample_size' => count($tfPnls),
                'win_count' => $tfWins,
                'loss_count' => $tfLosses,
                'posterior_win_prob' => $tfBayes['posterior_mean'],
                'ci_low' => $tfWilson['lower'],
                'ci_high' => $tfWilson['upper'],
                'expectancy' => $tfExp['expectancy_amount'],
                'profit_factor' => (float) ($tfPf['profit_factor'] ?? ($tfWins > 0 ? 9.99 : 0.0)),
            ];
        }

        return $this->upsertSafe($ownerScopeId, $dataMode, $memoryKey, [
            'user_id' => $userId,
            'portfolio_id' => $trade->portfolio_id,
            'strategy_id' => $strategyId,
            'instrument_id' => $instrumentId,
            'memory_type' => $memoryType,
            'market_regime' => $regime,
            'horizon_code' => $horizonCode,
            'sample_size' => $n,
            'win_count' => $wins,
            'loss_count' => $losses,
            'bayesian_alpha' => $bayes['alpha'],
            'bayesian_beta' => $bayes['beta'],
            'posterior_win_prob' => $bayes['posterior_mean'],
            'confidence_low' => $wilson['lower'],
            'confidence_high' => $wilson['upper'],
            'expectancy' => $expStats['expectancy_amount'],
            'profit_factor' => (float) ($pfStats['profit_factor'] ?? ($wins > 0 ? 9.99 : 0.0)),
            'max_drawdown_pct' => $mdd['max_drawdown_pct'],
            'avg_slippage' => $avgSlippage,
            'avg_charges' => $avgCharges,
            'evidence_json' => [
                'latest_trade_id' => $trade->id,
                'tick_verified_from' => $verifiedFrom?->toDateTimeString(),
                'latest_root_cause' => $report->root_cause_category,
                'decision_quality_category' => $investigation->decision_quality_category,
                'wilson_ci' => $wilson,
                'bayesian_posterior' => $bayes,
                'expectancy_ci' => $this->stats->meanConfidenceInterval($pnls),
                'timeframe_breakdown' => $tfBreakdown,
            ],
            'notes' => sprintf(
                '%s (%s/%s): %dW/%dL | Posterior win %.1f%% [95%% CI %.1f%%–%.1f%%] | Exp ₹%.2f.',
                $memoryType,
                $horizonCode,
                $regime,
                $wins,
                $losses,
                $bayes['posterior_mean'] * 100.0,
                $wilson['lower'] * 100.0,
                $wilson['upper'] * 100.0,
                $expStats['expectancy_amount']
            ),
            'last_observed_at' => Carbon::now(),
        ]);
    }

    /**
     * Persist validation, optimization, applied correction, or rollback memory without overwriting trade counts.
     *
     * @param  array<string, mixed>  $evidence
     */
    public function recordLifecycleEvent(
        string $memoryType,
        string $memoryKey,
        ?int $userId,
        ?int $portfolioId,
        string $dataMode,
        ?int $strategyId,
        ?int $instrumentId,
        ?int $strategyVersionId,
        ?int $experimentId,
        string $notes,
        array $evidence = [],
        ?string $horizonCode = null,
    ): LearningMemory {
        $ownerScopeId = (int) ($userId ?? 0);
        $normalizedMode = strtoupper(trim($dataMode ?: 'DEMO'));

        return $this->upsertSafe($ownerScopeId, $normalizedMode, $memoryKey, [
            'user_id' => $userId,
            'portfolio_id' => $portfolioId,
            'strategy_id' => $strategyId,
            'instrument_id' => $instrumentId,
            'strategy_version_id' => $strategyVersionId,
            'experiment_id' => $experimentId,
            'memory_type' => $memoryType,
            'market_regime' => (string) ($evidence['market_regime'] ?? 'ANY'),
            'horizon_code' => $horizonCode ?? ($evidence['horizon_code'] ?? null),
            'sample_size' => (int) ($evidence['sample_size'] ?? 0),
            'win_count' => (int) ($evidence['win_count'] ?? 0),
            'loss_count' => (int) ($evidence['loss_count'] ?? 0),
            'bayesian_alpha' => (float) ($evidence['bayesian_alpha'] ?? 2.0),
            'bayesian_beta' => (float) ($evidence['bayesian_beta'] ?? 2.0),
            'posterior_win_prob' => (float) ($evidence['posterior_win_prob'] ?? 0.5),
            'confidence_low' => (float) ($evidence['confidence_low'] ?? 0.0),
            'confidence_high' => (float) ($evidence['confidence_high'] ?? 1.0),
            'expectancy' => (float) ($evidence['expectancy'] ?? 0.0),
            'profit_factor' => (float) ($evidence['profit_factor'] ?? 0.0),
            'max_drawdown_pct' => (float) ($evidence['max_drawdown_pct'] ?? 0.0),
            'sharpe_ratio' => isset($evidence['sharpe_ratio']) ? (float) $evidence['sharpe_ratio'] : null,
            'sortino_ratio' => isset($evidence['sortino_ratio']) ? (float) $evidence['sortino_ratio'] : null,
            'avg_slippage' => (float) ($evidence['avg_slippage'] ?? 0.0),
            'avg_charges' => (float) ($evidence['avg_charges'] ?? 0.0),
            'evidence_json' => $evidence,
            'notes' => $notes,
            'last_observed_at' => Carbon::now(),
        ]);
    }

    /**
     * Retrieve strictly mode-isolated context memory for adaptive entry evaluation.
     *
     * @return array{
     *     has_memory: bool,
     *     sample_size: int,
     *     win_count: int,
     *     loss_count: int,
     *     posterior_win_prob: float,
     *     ci_low: float,
     *     ci_high: float,
     *     expectancy: float,
     *     profit_factor: float,
     *     recent_mistake_count: int,
     *     winning_pattern_count: int,
     *     memory_type: ?string
     * }
     */
    public function queryContextMemory(
        PaperPortfolio $portfolio,
        TradingStrategy $strategy,
        Instrument $instrument,
        string $regime,
        ?string $timeframe = null,
    ): array {
        $ownerScopeId = (int) ($portfolio->user_id ?? 0);
        $dataMode = strtoupper((string) ($portfolio->data_mode ?: 'DEMO'));
        $normTf = $timeframe !== null ? strtolower(trim($timeframe)) : null;

        $exactKey = sprintf('trade:%d:%d:%d:%s', $portfolio->id, $strategy->id, $instrument->id, $regime);
        $exact = LearningMemory::query()
            ->where('owner_scope_id', $ownerScopeId)
            ->where('data_mode', $dataMode)
            ->where('memory_key', $exactKey)
            ->first();

        $strategyRegimeRows = LearningMemory::query()
            ->where('owner_scope_id', $ownerScopeId)
            ->where('data_mode', $dataMode)
            ->where('portfolio_id', $portfolio->id)
            ->where('strategy_id', $strategy->id)
            ->where('market_regime', $regime)
            ->whereIn('memory_type', ['SUCCESS_PATTERN', 'MISTAKE_PATTERN', 'DECISION_EVIDENCE'])
            ->get();

        if ($dataMode === 'LIVE_MARKET_PAPER' && $instrument->tick_history) {
            $since = Carbon::parse(min(array_keys($instrument->tick_history)), 'Asia/Kolkata')->utc()->toDateTimeString();
            $strategyRegimeRows = $strategyRegimeRows->filter(static fn (LearningMemory $row): bool =>
                (int) $row->instrument_id === (int) $instrument->id && ($row->evidence_json['tick_verified_from'] ?? null) === $since);
            $exact = $strategyRegimeRows->firstWhere('memory_key', $exactKey);
        }

        $minSampleForTf = max(3, (int) config('trading.learning.min_decision_sample', 5));
        $tfBucket = ($exact !== null && $normTf !== null)
            ? ($exact->evidence_json['timeframe_breakdown'][$normTf] ?? null)
            : null;
        $useTfBucket = is_array($tfBucket) && (int) ($tfBucket['sample_size'] ?? 0) >= $minSampleForTf;

        $matchedScope = $useTfBucket
            ? 'STOCK_STRATEGY_TIMEFRAME_REGIME'
            : ($exact !== null ? 'STOCK_STRATEGY_REGIME' : 'STRATEGY_REGIME_AGGREGATE');

        $sampleSize = $useTfBucket
            ? (int) $tfBucket['sample_size']
            : ($exact !== null ? (int) $exact->sample_size : (int) $strategyRegimeRows->sum('sample_size'));
        $wins = $useTfBucket
            ? (int) $tfBucket['win_count']
            : ($exact !== null ? (int) $exact->win_count : (int) $strategyRegimeRows->sum('win_count'));
        $losses = $useTfBucket
            ? (int) $tfBucket['loss_count']
            : ($exact !== null ? (int) $exact->loss_count : (int) $strategyRegimeRows->sum('loss_count'));

        if ($sampleSize === 0) {
            return [
                'has_memory' => false,
                'sample_size' => 0,
                'win_count' => 0,
                'loss_count' => 0,
                'posterior_win_prob' => 0.5000,
                'ci_low' => 0.0000,
                'ci_high' => 1.0000,
                'expectancy' => 0.0,
                'profit_factor' => 0.0,
                'recent_mistake_count' => 0,
                'winning_pattern_count' => 0,
                'memory_type' => null,
                'matched_scope' => 'NONE',
            ];
        }

        $bayes = $this->stats->bayesianBetaPosterior(2.0, 2.0, $wins, $losses);
        $wilson = $this->stats->wilsonConfidenceInterval($wins, $sampleSize);

        return [
            'has_memory' => true,
            'sample_size' => $sampleSize,
            'win_count' => $wins,
            'loss_count' => $losses,
            'posterior_win_prob' => $useTfBucket
                ? (float) $tfBucket['posterior_win_prob']
                : ($exact !== null ? (float) $exact->posterior_win_prob : $bayes['posterior_mean']),
            'ci_low' => $useTfBucket
                ? (float) $tfBucket['ci_low']
                : ($exact !== null ? (float) $exact->confidence_low : $wilson['lower']),
            'ci_high' => $useTfBucket
                ? (float) $tfBucket['ci_high']
                : ($exact !== null ? (float) $exact->confidence_high : $wilson['upper']),
            'expectancy' => $useTfBucket
                ? (float) $tfBucket['expectancy']
                : ($exact !== null ? (float) $exact->expectancy : round((float) $strategyRegimeRows->avg('expectancy'), 4)),
            'profit_factor' => $useTfBucket
                ? (float) $tfBucket['profit_factor']
                : ($exact !== null ? (float) $exact->profit_factor : round((float) $strategyRegimeRows->avg('profit_factor'), 4)),
            'recent_mistake_count' => $exact?->memory_type === 'MISTAKE_PATTERN'
                ? $losses
                : $strategyRegimeRows->where('memory_type', 'MISTAKE_PATTERN')->sum('loss_count'),
            'winning_pattern_count' => $exact?->memory_type === 'SUCCESS_PATTERN'
                ? $wins
                : $strategyRegimeRows->where('memory_type', 'SUCCESS_PATTERN')->sum('win_count'),
            'memory_type' => $exact?->memory_type ?? 'AGGREGATE',
            'matched_scope' => $matchedScope,
        ];
    }

    /**
     * Check whether a candidate parameter hash was previously rejected or rollback-locked in this mode.
     */
    public function isParameterHashLocked(int $userId, string $dataMode, int $strategyId, string $paramHash): bool
    {
        $now = Carbon::now();

        $lockedExp = LearningExperiment::query()
            ->where('user_id', $userId)
            ->where('strategy_id', $strategyId)
            ->whereNotNull('rollback_locked_until')
            ->where('rollback_locked_until', '>', $now)
            ->where('validation_results_json->candidate_parameters_hash', $paramHash)
            ->exists();

        if ($lockedExp) {
            return true;
        }

        return LearningMemory::query()
            ->where('owner_scope_id', $userId)
            ->where('data_mode', strtoupper($dataMode))
            ->where('strategy_id', $strategyId)
            ->whereIn('memory_type', ['ROLLBACK_EVENT'])
            ->where('evidence_json->candidate_parameters_hash', $paramHash)
            ->where('last_observed_at', '>', $now->copy()->subDays((int) config('trading.learning.rollback_cooldown_days', 7)))
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function upsertSafe(int $ownerScopeId, string $dataMode, string $memoryKey, array $values): LearningMemory
    {
        $attributes = [
            'owner_scope_id' => $ownerScopeId,
            'data_mode' => $dataMode,
            'memory_key' => $memoryKey,
        ];

        try {
            return DB::transaction(fn (): LearningMemory => LearningMemory::query()->updateOrCreate($attributes, $values));
        } catch (UniqueConstraintViolationException) {
            $existing = LearningMemory::query()
                ->where('owner_scope_id', $ownerScopeId)
                ->where('data_mode', $dataMode)
                ->where('memory_key', $memoryKey)
                ->firstOrFail();

            $existing->update($values);

            return $existing->fresh();
        }
    }
}
