<?php

namespace App\Services\Learning;

use App\Enums\TradingStyle;
use App\Models\BacktestResult;
use App\Models\LearningAlert;
use App\Models\LearningExperiment;
use App\Models\LearningHypothesis;
use App\Models\ModelVersion;
use App\Models\PaperPortfolio;
use App\Models\PaperTrade;
use App\Models\StrategyPerformanceSnapshot;
use App\Models\TradeErrorReport;
use App\Models\TradeInvestigation;
use App\Models\TradeLearningInsight;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Services\Math\PerformanceMathService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Aggregates post-trade investigations into evidence-backed patterns, statistical hypotheses,
 * strategy performance snapshots, version lineage, and deduplicated learning alerts.
 */
class LearningPatternService
{
    public const CORRELATION_DISCLAIMER = 'Associative telemetry derived strictly from stored paper trades and point-in-time candles; correlation does not prove causation.';

    public function __construct(
        private readonly PerformanceMathService $performanceMath,
    ) {}

    /**
     * Create a LearningAlert only if no alert with the same user, type, and dedup_key already exists.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function createAlertOnce(array $attributes, string $dedupKey): ?LearningAlert
    {
        $userId = $attributes['user_id'] ?? null;
        $ownerScopeId = (int) ($userId ?? 0);
        $alertType = (string) ($attributes['alert_type'] ?? 'INFO');

        $exists = LearningAlert::query()
            ->where('owner_scope_id', $ownerScopeId)
            ->where('alert_type', $alertType)
            ->where('dedup_key', $dedupKey)
            ->exists();

        if ($exists) {
            return null;
        }

        $attributes['owner_scope_id'] = $ownerScopeId;
        $attributes['dedup_key'] = $dedupKey;
        $attributes['is_read'] = (bool) ($attributes['is_read'] ?? false);

        try {
            return DB::transaction(fn (): LearningAlert => LearningAlert::query()->create($attributes));
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * Record a failed investigation safely with explicit failure state and deduplicated alert.
     */
    public function recordFailure(PaperTrade $trade, Throwable $exception): TradeInvestigation
    {
        $trade->loadMissing('portfolio');
        $userId = $trade->portfolio?->user_id;
        $existing = TradeInvestigation::query()->where('trade_id', $trade->id)->first();

        $attributes = [
            'user_id' => $userId,
            'portfolio_id' => $trade->portfolio_id,
            'trade_id' => $trade->id,
            'strategy_id' => $trade->strategy_id,
            'instrument_id' => $trade->instrument_id,
            'status' => 'FAILED',
            'outcome_type' => $this->resolveOutcomeType((float) $trade->net_pnl),
            'exit_category' => $this->resolveExitCategory((string) $trade->exit_reason),
            'exit_reason' => (string) $trade->exit_reason,
            'primary_classification' => 'INSUFFICIENT_DATA',
            'confidence_score' => 0.0000,
            'analysis_summary' => 'Investigation failed prior to completion.',
            'failure_reason' => mb_substr($exception->getMessage(), 0, 500),
            'investigated_at' => Carbon::now(),
        ];

        if ($existing !== null) {
            if ($existing->status === 'COMPLETED') {
                return $existing;
            }
            $existing->update($attributes);
            $investigation = $existing->fresh();
        } else {
            $investigation = TradeInvestigation::query()->create($attributes);
        }

        $this->createAlertOnce([
            'user_id' => $userId,
            'strategy_id' => $trade->strategy_id,
            'investigation_id' => $investigation->id,
            'alert_type' => 'LEARNING_INVESTIGATION_FAILED',
            'severity' => 'HIGH',
            'title' => sprintf('Investigation Failed (Trade #%d)', $trade->id),
            'message' => sprintf('Post-trade self-learning investigation failed for trade #%d: %s', $trade->id, mb_substr($exception->getMessage(), 0, 240)),
            'context_json' => [
                'trade_id' => $trade->id,
                'portfolio_id' => $trade->portfolio_id,
            ],
        ], sprintf('trade:%d:failed', $trade->id));

        return $investigation;
    }

    /**
     * Guarantee a baseline ModelVersion exists for version lineage comparisons without mutating strategy parameters.
     */
    public function ensureBaselineModelVersion(TradingStrategy $strategy): ModelVersion
    {
        $promoted = ModelVersion::query()
            ->where('strategy_id', $strategy->id)
            ->where('is_promoted', true)
            ->latest('id')
            ->first();

        if ($promoted !== null) {
            return $promoted;
        }

        $existingBase = ModelVersion::query()
            ->where('strategy_id', $strategy->id)
            ->where('version', 'v1.0.0-base')
            ->first();

        if ($existingBase !== null) {
            return $existingBase;
        }

        return ModelVersion::query()->create([
            'strategy_id' => $strategy->id,
            'version' => 'v1.0.0-base',
            'model_type' => 'BASELINE_RULE_SET',
            'status' => 'PROMOTED',
            'is_validated' => true,
            'is_promoted' => true,
            'hyperparameters' => $strategy->parameters ?? [],
            'validation_metrics' => ['note' => 'Initial active strategy baseline snapshot.'],
            'validated_at' => Carbon::now(),
            'promoted_at' => Carbon::now(),
        ]);
    }

    /**
     * Compute and persist a StrategyPerformanceSnapshot strictly scoped to user/portfolio/strategy.
     *
     * @param  array<string, mixed>|null  $extraMetrics
     */
    public function recordStrategySnapshot(
        ?PaperPortfolio $portfolio,
        TradingStrategy $strategy,
        string $scope = 'PAPER_LIVE',
        ?ModelVersion $modelVersion = null,
        ?BacktestResult $backtest = null,
        ?array $extraMetrics = null,
    ): StrategyPerformanceSnapshot {
        if ($backtest !== null) {
            $totalTrades = (int) $backtest->total_trades;
            $netPnl = round((float) $backtest->final_capital - (float) $backtest->initial_capital, 4);
            $days = ($backtest->period_start !== null && $backtest->period_end !== null)
                ? max(1.0, (float) $backtest->period_start->diffInHours($backtest->period_end) / 24.0)
                : 1.0;

            return StrategyPerformanceSnapshot::query()->create([
                'user_id' => $backtest->user_id ?? $portfolio?->user_id,
                'portfolio_id' => $portfolio?->id,
                'strategy_id' => $strategy->id,
                'model_version_id' => $modelVersion?->id,
                'snapshot_scope' => $scope,
                'total_trades' => $totalTrades,
                'win_rate' => round((float) $backtest->win_rate, 4),
                'expectancy' => round((float) $backtest->expectancy, 4),
                'profit_factor' => round((float) $backtest->profit_factor, 4),
                'max_drawdown_pct' => round((float) $backtest->max_drawdown_pct, 4),
                'avg_reward_risk' => $extraMetrics['avg_reward_risk'] ?? null,
                'trade_frequency_per_day' => round($totalTrades / $days, 4),
                'total_charges' => (float) ($extraMetrics['total_charges'] ?? 0.0),
                'net_pnl' => $netPnl,
                'regime_breakdown_json' => $extraMetrics['regime_breakdown'] ?? null,
                'captured_at' => Carbon::now(),
            ]);
        }

        $trades = PaperTrade::query()
            ->when($portfolio !== null, fn ($q) => $q->where('portfolio_id', $portfolio->id))
            ->where('strategy_id', $strategy->id)
            ->orderBy('exited_at')
            ->get();

        $pnls = $trades->pluck('net_pnl')->map(fn ($v): float => (float) $v)->all();
        $totalTrades = count($pnls);
        $winRate = $totalTrades > 0 ? $this->performanceMath->winRate($pnls)['win_rate_pct'] : 0.0;
        $pf = $totalTrades > 0 ? $this->performanceMath->profitFactor($pnls) : ['profit_factor' => 0.0, 'gross_profit' => 0.0];
        $expectancy = $totalTrades > 0 ? $this->performanceMath->expectancy($pnls)['expectancy_amount'] : 0.0;

        $equityStart = (float) ($portfolio?->starting_capital ?? 1000.0);
        $equityCurve = [$equityStart];
        $runningEquity = $equityStart;
        foreach ($pnls as $pnl) {
            $runningEquity += $pnl;
            $equityCurve[] = $runningEquity;
        }
        $maxDdPct = count($equityCurve) >= 2
            ? $this->performanceMath->maximumDrawdown($equityCurve)['max_drawdown_pct']
            : 0.0;

        $firstAt = $trades->first()?->entered_at ?? $trades->first()?->exited_at;
        $lastAt = $trades->last()?->exited_at;
        $spanDays = ($firstAt !== null && $lastAt !== null)
            ? max(1.0, (float) $firstAt->diffInHours($lastAt) / 24.0)
            : 1.0;

        $investigations = TradeInvestigation::query()
            ->whereIn('trade_id', $trades->pluck('id')->all())
            ->get()
            ->keyBy('trade_id');

        $rrValues = [];
        $regimeBreakdown = [];

        foreach ($trades as $t) {
            $inv = $investigations->get($t->id);
            if ($inv?->realized_risk_reward !== null) {
                $rrValues[] = (float) $inv->realized_risk_reward;
            }
            $regime = (string) ($inv?->entry_regime ?? 'UNKNOWN');
            if (! isset($regimeBreakdown[$regime])) {
                $regimeBreakdown[$regime] = ['trades' => 0, 'wins' => 0, 'net_pnl' => 0.0];
            }
            $regimeBreakdown[$regime]['trades']++;
            if ((float) $t->net_pnl > 0.0) {
                $regimeBreakdown[$regime]['wins']++;
            }
            $regimeBreakdown[$regime]['net_pnl'] = round($regimeBreakdown[$regime]['net_pnl'] + (float) $t->net_pnl, 4);
        }

        $avgRr = $rrValues !== [] ? round(array_sum($rrValues) / count($rrValues), 4) : null;
        $profitFactor = $pf['profit_factor'] ?? ($pf['gross_profit'] > 0 ? 99.99 : 0.0);

        return StrategyPerformanceSnapshot::query()->create([
            'user_id' => $portfolio?->user_id,
            'portfolio_id' => $portfolio?->id,
            'strategy_id' => $strategy->id,
            'model_version_id' => $modelVersion?->id ?? $this->ensureBaselineModelVersion($strategy)->id,
            'snapshot_scope' => $scope,
            'total_trades' => $totalTrades,
            'win_rate' => round($winRate, 4),
            'expectancy' => round($expectancy, 4),
            'profit_factor' => round((float) $profitFactor, 4),
            'max_drawdown_pct' => round($maxDdPct, 4),
            'avg_reward_risk' => $avgRr,
            'trade_frequency_per_day' => round($totalTrades / $spanDays, 4),
            'total_charges' => round((float) $trades->sum('total_charges'), 4),
            'net_pnl' => round(array_sum($pnls), 4),
            'regime_breakdown_json' => $regimeBreakdown,
            'captured_at' => Carbon::now(),
        ]);
    }

    /**
     * Evaluate recurring loss or winning patterns across completed investigations for this user/strategy,
     * updating statistical hypotheses and proposing unpromoted rule experiments only when evidence >= 2 trades.
     *
     * @param  array<int, TradeLearningInsight>  $insights
     * @param  callable(): ?LearningExperiment|null  $experimentProposalFactory
     */
    public function evaluatePatternsAndHypotheses(
        PaperTrade $trade,
        TradeInvestigation $investigation,
        TradeErrorReport $report,
        string $rootCause,
        array $insights,
        ?callable $experimentProposalFactory = null,
    ): ?LearningExperiment {
        $strategy = $trade->strategy;
        $userId = $trade->portfolio?->user_id;

        if ($strategy === null) {
            return null;
        }

        $totalRelevant = TradeInvestigation::query()
            ->where('portfolio_id', $trade->portfolio_id)
            ->where('strategy_id', $strategy->id)
            ->count();

        if ($trade->portfolio !== null) {
            $this->recordStrategySnapshot($trade->portfolio, $strategy, 'PAPER_LIVE');
        }

        $netPnl = (float) $trade->net_pnl;
        $experiment = null;

        if ($netPnl < 0.0) {
            $primaryLossInsight = collect($insights)->firstWhere('insight_type', 'LOSS_FACTOR');
            $patternCode = $primaryLossInsight?->category_code ?? $rootCause;

            $supportCount = max(
                TradeErrorReport::query()
                    ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
                    ->whereHas('trade', fn ($q) => $q->where('portfolio_id', $trade->portfolio_id))
                    ->where('strategy_id', $strategy->id)
                    ->where('outcome_type', 'LOSS')
                    ->where('root_cause_category', $rootCause)
                    ->count(),
                TradeLearningInsight::query()
                    ->where('portfolio_id', $trade->portfolio_id)
                    ->where('strategy_id', $strategy->id)
                    ->where('insight_type', 'LOSS_FACTOR')
                    ->where('category_code', $patternCode)
                    ->count()
            );

            // Never generate improvement hypotheses or proposals from a single losing trade.
            if ($supportCount < 2) {
                return null;
            }

            $supportRatio = $totalRelevant > 0 ? round(min(1.0, $supportCount / $totalRelevant), 4) : 0.0;
            $ownerScopeId = (int) ($userId ?? 0);
            $hypDedupKey = sprintf('loss:%d:%d:%s', $trade->portfolio_id, $strategy->id, $patternCode);

            $lossWindow = PaperTrade::query()
                ->where('portfolio_id', $trade->portfolio_id)
                ->where('strategy_id', $strategy->id)
                ->where('net_pnl', '<', 0)
                ->selectRaw('MIN(entered_at) as min_entered_at, MAX(exited_at) as max_exited_at')
                ->first();

            $windowStartUtc = $lossWindow?->min_entered_at
                ? Carbon::parse((string) $lossWindow->min_entered_at, 'UTC')->utc()->toIso8601String()
                : ($trade->entered_at?->copy()->utc()->toIso8601String() ?? Carbon::now('UTC')->toIso8601String());
            $windowEndUtc = $lossWindow?->max_exited_at
                ? Carbon::parse((string) $lossWindow->max_exited_at, 'UTC')->utc()->toIso8601String()
                : ($trade->exited_at?->copy()->utc()->toIso8601String() ?? Carbon::now('UTC')->toIso8601String());

            $hypothesisWindow = [
                'start_utc' => $windowStartUtc,
                'end_utc' => $windowEndUtc,
                'instrument_id' => $trade->instrument_id,
            ];

            $hypothesis = $this->upsertHypothesisSafe(
                $ownerScopeId,
                $hypDedupKey,
                [
                    'user_id' => $userId,
                    'portfolio_id' => $trade->portfolio_id,
                    'strategy_id' => $strategy->id,
                    'pattern_code' => $patternCode,
                    'hypothesis_type' => 'LOSS_MITIGATION',
                    'supporting_trade_count' => $supportCount,
                    'total_relevant_trades' => $totalRelevant,
                    'support_ratio' => $supportRatio,
                    'statistical_support_json' => [
                        'sample_size' => $supportCount,
                        'total_strategy_trades' => $totalRelevant,
                        'support_ratio' => $supportRatio,
                        'latest_regime' => $investigation->entry_regime,
                        'hypothesis_window' => $hypothesisWindow,
                        'epistemic_note' => self::CORRELATION_DISCLAIMER,
                    ],
                    'proposed_adjustment_json' => [
                        'root_cause' => $rootCause,
                        'pattern_code' => $patternCode,
                        'requires_oos_validation' => true,
                    ],
                    'title' => sprintf('Recurring %s on %s (%d trades)', $patternCode, $strategy->code, $supportCount),
                    'statement' => sprintf(
                        'Observed %d/%d completed trades showing %s under %s regime. Requires unseen out-of-sample walk-forward validation before any parameter change.',
                        $supportCount,
                        max(1, $totalRelevant),
                        $patternCode,
                        $investigation->entry_regime ?? 'UNKNOWN'
                    ),
                ]
            );

            if ($experimentProposalFactory !== null) {
                $experiment = $experimentProposalFactory();
            }

            if ($experiment !== null) {
                $baselineModel = $this->ensureBaselineModelVersion($strategy);
                $proposedChanges = is_array($experiment->proposed_changes_json) ? $experiment->proposed_changes_json : [];
                $proposedChanges['hypothesis_window'] = $hypothesisWindow;
                if (config('trading.learning.paper_adaptation') && $trade->data_mode === 'LIVE_MARKET_PAPER'
                    && $trade->portfolio?->data_mode === 'LIVE_MARKET_PAPER'
                    && TradeErrorReport::where('strategy_id', $strategy->id)->where('outcome_type', 'LOSS')
                        ->where('root_cause_category', $rootCause)
                        ->whereHas('trade', fn ($q) => $q->where('portfolio_id', $trade->portfolio_id)
                            ->where('instrument_id', $trade->instrument_id)->where('data_mode', 'LIVE_MARKET_PAPER'))->count() >= 2
                    && $trade->portfolio->is_paper_only && $trade->portfolio->automation_enabled) {
                    $proposedChanges = PaperLearningService::entryProposal($proposedChanges);
                    if (! empty($proposedChanges['paper_entry_only'])) {
                        $proposedChanges['paper_timeframe'] = \App\Models\AutomationLog::where('portfolio_id', $trade->portfolio_id)
                            ->where('strategy_id', $trade->strategy_id)->where('instrument_id', $trade->instrument_id)
                            ->whereNotNull('order_id')->where('order_id', $trade->buy_order_id)->latest('id')->value('timeframe')
                            ?? $this->resolveDefaultStyleTimeframe($trade->trading_style);
                    }
                }

                $experiment->update([
                    'portfolio_id' => $trade->portfolio_id,
                    'hypothesis_id' => $hypothesis->id,
                    'baseline_model_version_id' => $experiment->baseline_model_version_id ?? $baselineModel->id,
                    'proposed_changes_json' => $proposedChanges,
                ]);
                $hypothesis->update(['experiment_id' => $experiment->id]);

                $this->createAlertOnce([
                    'user_id' => $userId,
                    'strategy_id' => $strategy->id,
                    'error_report_id' => $report->id,
                    'experiment_id' => $experiment->id,
                    'investigation_id' => $investigation->id,
                    'alert_type' => 'STRATEGY_IMPROVEMENT_PROPOSED',
                    'severity' => 'MEDIUM',
                    'title' => sprintf('Strategy Improvement Proposed: %s (%s)', $strategy->code, $patternCode),
                    'message' => sprintf(
                        ! empty($proposedChanges['paper_entry_only'])
                            ? 'PAPER hypothesis #%d created experiment #%d after %d recurring losses. Automatic review awaits independent Upstox candles.'
                            : 'Hypothesis #%d generated unpromoted Experiment #%d after %d recurring losses. Run out-of-sample validation before approving.',
                        $hypothesis->id,
                        $experiment->id,
                        $supportCount
                    ),
                    'context_json' => [
                        'hypothesis_id' => $hypothesis->id,
                        'experiment_id' => $experiment->id,
                        'supporting_trades' => $supportCount,
                    ],
                ], sprintf('exp:%d:proposed', $experiment->id));
            }
        } elseif ($netPnl > 0.0) {
            foreach ($insights as $insight) {
                if ($insight->insight_type !== 'WIN_PATTERN' || ! $insight->is_reusable_pattern) {
                    continue;
                }

                $winCount = TradeLearningInsight::query()
                    ->where('portfolio_id', $trade->portfolio_id)
                    ->where('strategy_id', $strategy->id)
                    ->where('insight_type', 'WIN_PATTERN')
                    ->where('category_code', $insight->category_code)
                    ->count();

                if ($winCount < 2) {
                    continue;
                }

                $supportRatio = $totalRelevant > 0 ? round(min(1.0, $winCount / $totalRelevant), 4) : 0.0;
                $ownerScopeId = (int) ($userId ?? 0);
                $winDedupKey = sprintf('win:%d:%d:%s', $trade->portfolio_id, $strategy->id, $insight->category_code);

                $this->upsertHypothesisSafe(
                    $ownerScopeId,
                    $winDedupKey,
                    [
                        'user_id' => $userId,
                        'portfolio_id' => $trade->portfolio_id,
                        'strategy_id' => $strategy->id,
                        'pattern_code' => $insight->category_code,
                        'hypothesis_type' => 'WIN_AMPLIFICATION',
                        'status' => 'OPEN',
                        'supporting_trade_count' => $winCount,
                        'total_relevant_trades' => $totalRelevant,
                        'support_ratio' => $supportRatio,
                        'statistical_support_json' => [
                            'sample_size' => $winCount,
                            'total_strategy_trades' => $totalRelevant,
                            'support_ratio' => $supportRatio,
                            'latest_regime' => $investigation->entry_regime,
                            'epistemic_note' => self::CORRELATION_DISCLAIMER,
                        ],
                        'title' => sprintf('Reusable Winning Pattern %s on %s (%d wins)', $insight->category_code, $strategy->code, $winCount),
                        'statement' => sprintf(
                            '%s observed across %d winning trades on %s (%s regime). Associative pattern stored for evaluation; strategy parameters unchanged.',
                            $insight->category_code,
                            $winCount,
                            $strategy->code,
                            $investigation->entry_regime ?? 'UNKNOWN'
                        ),
                    ]
                );

                $this->createAlertOnce([
                    'user_id' => $userId,
                    'strategy_id' => $strategy->id,
                    'error_report_id' => $report->id,
                    'investigation_id' => $investigation->id,
                    'alert_type' => 'SUCCESSFUL_PATTERN_DETECTED',
                    'severity' => 'INFO',
                    'title' => sprintf('Winning Pattern Confirmed: %s (%s)', $insight->category_code, $strategy->code),
                    'message' => sprintf(
                        'Pattern %s contributed across %d profitable trades on %s (Regime: %s).',
                        $insight->category_code,
                        $winCount,
                        $trade->instrument?->symbol ?? 'NSE',
                        $investigation->entry_regime ?? 'UNKNOWN'
                    ),
                    'context_json' => [
                        'pattern_code' => $insight->category_code,
                        'count' => $winCount,
                    ],
                ], sprintf('win:%d:%d:%s:count:%d', $trade->portfolio_id, $strategy->id, $insight->category_code, $winCount));
            }
        }

        return $experiment;
    }

    /**
     * Build user-isolated Phase 2 Self-Learning analytics summary for the Learning Dashboard.
     *
     * @return array<string, mixed>
     */
    public function buildDashboardAnalytics(User $user): array
    {
        $investigationsQuery = TradeInvestigation::query()
            ->where(function ($q) use ($user): void {
                $q->where('user_id', $user->id)
                    ->orWhereHas('portfolio', fn ($pq) => $pq->where('user_id', $user->id));
            });

        $totalInvestigated = (clone $investigationsQuery)->count();
        $completedCount = (clone $investigationsQuery)->where('status', 'COMPLETED')->count();
        $insufficientCount = (clone $investigationsQuery)->where('status', 'INSUFFICIENT_DATA')->count();
        $failedCount = (clone $investigationsQuery)->where('status', 'FAILED')->count();

        $winningCount = (clone $investigationsQuery)->where('outcome_type', 'WIN')->count();
        $losingCount = (clone $investigationsQuery)->where('outcome_type', 'LOSS')->count();
        $avgConfidence = $totalInvestigated > 0
            ? round((float) (clone $investigationsQuery)->avg('confidence_score') * 100.0, 1)
            : 0.0;

        $insightsBase = TradeLearningInsight::query()
            ->where(function ($q) use ($user): void {
                $q->where('user_id', $user->id)
                    ->orWhereHas('portfolio', fn ($pq) => $pq->where('user_id', $user->id));
            });

        /** @var Collection<int, TradeLearningInsight> $allLossInsights */
        $allLossInsights = (clone $insightsBase)
            ->where('insight_type', 'LOSS_FACTOR')
            ->get();

        $topLossReasons = $allLossInsights
            ->groupBy('category_code')
            ->map(function (Collection $group, string $code): array {
                return [
                    'category_code' => $code,
                    'count' => $group->count(),
                    'confirmed_count' => $group->where('classification', 'CONFIRMED')->count(),
                    'likely_count' => $group->where('classification', 'LIKELY')->count(),
                    'avg_confidence' => round((float) $group->avg('confidence_score') * 100.0, 1),
                    'sample_description' => (string) ($group->first()?->description ?? ''),
                ];
            })
            ->sortByDesc('count')
            ->values()
            ->take(8);

        /** @var Collection<int, TradeLearningInsight> $allWinInsights */
        $allWinInsights = (clone $insightsBase)
            ->where('insight_type', 'WIN_PATTERN')
            ->where('is_reusable_pattern', true)
            ->get();

        $successfulPatterns = $allWinInsights
            ->groupBy('category_code')
            ->map(function (Collection $group, string $code): array {
                return [
                    'category_code' => $code,
                    'count' => $group->count(),
                    'avg_confidence' => round((float) $group->avg('confidence_score') * 100.0, 1),
                    'sample_description' => (string) ($group->first()?->description ?? ''),
                ];
            })
            ->sortByDesc('count')
            ->values()
            ->take(8);

        $recentInvestigations = (clone $investigationsQuery)
            ->with(['trade.instrument', 'strategy', 'insights'])
            ->latest('id')
            ->limit(25)
            ->get();

        $recentInsights = (clone $insightsBase)
            ->with(['trade.instrument', 'strategy'])
            ->latest('id')
            ->limit(20)
            ->get();

        $hypotheses = LearningHypothesis::query()
            ->when(! $user->isAdmin(), fn ($q) => $q->where('user_id', $user->id))
            ->with(['strategy', 'experiment'])
            ->latest('id')
            ->limit(15)
            ->get();

        $snapshots = StrategyPerformanceSnapshot::query()
            ->where(function ($q) use ($user): void {
                $q->where('user_id', $user->id)
                    ->orWhereHas('portfolio', fn ($pq) => $pq->where('user_id', $user->id));
            })
            ->with(['strategy', 'modelVersion'])
            ->latest('id')
            ->get()
            ->unique(fn (StrategyPerformanceSnapshot $s): string => $s->strategy_id.':'.$s->snapshot_scope.':'.($s->portfolio_id ?? 0))
            ->values()
            ->take(15);

        $expQuery = LearningExperiment::query()
            ->when(! $user->isAdmin(), fn ($q) => $q->where('user_id', $user->id));

        return [
            'total_investigated' => $totalInvestigated,
            'completed_count' => $completedCount,
            'insufficient_data_count' => $insufficientCount,
            'failed_count' => $failedCount,
            'winning_trades_count' => $winningCount,
            'losing_trades_count' => $losingCount,
            'win_rate_pct' => $totalInvestigated > 0 ? round(($winningCount / $totalInvestigated) * 100.0, 1) : 0.0,
            'avg_confidence_pct' => $avgConfidence,
            'top_loss_reasons' => $topLossReasons,
            'successful_patterns' => $successfulPatterns,
            'recent_investigations' => $recentInvestigations,
            'recent_insights' => $recentInsights,
            'hypotheses' => $hypotheses,
            'performance_snapshots' => $snapshots,
            'experiment_counts' => [
                'proposed' => (clone $expQuery)->where('status', 'PROPOSED')->count(),
                'validated' => (clone $expQuery)->where('status', 'VALIDATED')->count(),
                'promoted' => (clone $expQuery)->where('status', 'PROMOTED')->count(),
                'rejected' => (clone $expQuery)->where('status', 'REJECTED')->count(),
                'insufficient_data' => (clone $expQuery)->where('status', 'INSUFFICIENT_DATA')->count(),
                'rolled_back' => (clone $expQuery)->where('status', 'ROLLED_BACK')->count(),
            ],
            'advanced_engine' => $this->buildAdvancedIntelligenceAnalytics($user, clone $expQuery),
        ];
    }

    /**
     * Build evidence-only telemetry for the Advanced Mathematical Self-Learning Dashboard.
     *
     * @return array<string, mixed>
     */
    private function buildAdvancedIntelligenceAnalytics(User $user, $expQuery): array
    {
        $invQuery = TradeInvestigation::query()
            ->when(! $user->isAdmin(), fn ($q) => $q->where(function ($sub) use ($user): void {
                $sub->where('user_id', $user->id)
                    ->orWhereHas('portfolio', fn ($pq) => $pq->where('user_id', $user->id));
            }));

        $unknownCount = (clone $invQuery)
            ->where(function ($q): void {
                $q->where('status', 'INSUFFICIENT_DATA')
                    ->orWhere('decision_quality_category', 'UNKNOWN');
            })
            ->count();

        $qualityBreakdown = (clone $invQuery)
            ->whereNotNull('decision_quality_category')
            ->selectRaw('decision_quality_category, COUNT(*) as aggregate_count')
            ->groupBy('decision_quality_category')
            ->pluck('aggregate_count', 'decision_quality_category')
            ->all();

        $memoryQuery = \App\Models\LearningMemory::query()
            ->when(! $user->isAdmin(), fn ($q) => $q->where('user_id', $user->id));

        $memories = (clone $memoryQuery)
            ->with(['strategy:id,code', 'instrument:id,symbol'])
            ->latest('updated_at')
            ->limit(20)
            ->get();

        $rollbacks = ModelVersion::query()
            ->whereNotNull('rolled_back_at')
            ->when(! $user->isAdmin(), function ($q) use ($user): void {
                $q->whereIn('id', LearningExperiment::query()
                    ->where('user_id', $user->id)
                    ->whereNotNull('candidate_model_version_id')
                    ->select('candidate_model_version_id'));
            })
            ->with(['strategy:id,code', 'parentVersion:id,version'])
            ->latest('rolled_back_at')
            ->limit(10)
            ->get();

        $lineage = ModelVersion::query()
            ->when(! $user->isAdmin(), function ($q) use ($user): void {
                $q->where('is_promoted', true)
                    ->orWhereIn('id', LearningExperiment::query()
                        ->where('user_id', $user->id)
                        ->whereNotNull('candidate_model_version_id')
                        ->select('candidate_model_version_id'));
            })
            ->with(['strategy:id,code', 'parentVersion:id,version'])
            ->latest('id')
            ->limit(15)
            ->get();

        $lastMemoryAt = (clone $memoryQuery)->max('updated_at');
        $lastInvestigationAt = (clone $invQuery)->max('investigated_at');
        $lastLearningAt = collect([$lastMemoryAt, $lastInvestigationAt])->filter()->max();

        $timezone = (string) config('trading.timezone', 'Asia/Kolkata');
        $nowIst = Carbon::now($timezone);
        $nextReviewIst = Carbon::today($timezone)->setTime(16, 15);
        if ($nowIst->greaterThanOrEqualTo($nextReviewIst)) {
            $nextReviewIst->addDay();
        }

        $validatedOrPromotedExperiments = (clone $expQuery)
            ->whereIn('status', ['VALIDATED', 'PROMOTED', 'ROLLED_BACK'])
            ->whereNotNull('validation_results_json')
            ->with(['strategy:id,code', 'candidateModelVersion:id,version,status,rolled_back_at', 'baselineModelVersion:id,version'])
            ->latest('id')
            ->limit(10)
            ->get();

        $predictionMetrics = app(MarketPredictionService::class)->getCalibrationAndDriftMetrics($user);
        $recentPredictions = \App\Models\MarketPrediction::query()
            ->when(! $user->isAdmin(), fn ($q) => $q->where('user_id', $user->id))
            ->with(['instrument:id,symbol', 'strategy:id,code'])
            ->latest('id')
            ->limit(15)
            ->get();

        $recentStrategySelections = \App\Models\AutomationLog::query()
            ->when(! $user->isAdmin(), fn ($q) => $q->where('user_id', $user->id))
            ->with(['instrument:id,symbol', 'strategy:id,code'])
            ->whereNotNull('indicators_json')
            ->latest('id')
            ->limit(25)
            ->get()
            ->filter(static fn (\App\Models\AutomationLog $log): bool => is_array($log->indicators_json['strategy_selection'] ?? null))
            ->take(8)
            ->values();

        $livePortfolio = \App\Models\PaperPortfolio::query()
            ->where('user_id', $user->id)
            ->where('is_paper_only', true)
            ->where('data_mode', 'LIVE_MARKET_PAPER')
            ->first();
        $hypotheticalAudit = $livePortfolio !== null
            ? app(\App\Services\Trading\HistoricalTradeAuditService::class)->auditPortfolioTrades($livePortfolio, false)
            : null;

        return [
            'paper_adaptation_enabled' => (bool) config('trading.learning.paper_adaptation', false),
            'optimization_enabled' => (bool) config('trading.learning.optimization_enabled', true),
            'statistical_min_trades' => (int) config('trading.learning.statistical_min_trades', 10),
            'full_statistical_sample_target' => (int) config('trading.learning.full_statistical_sample_target', 30),
            'unknown_count' => $unknownCount,
            'quality_breakdown' => $qualityBreakdown,
            'total_memories' => (clone $memoryQuery)->count(),
            'locked_memories_count' => (clone $expQuery)->whereNotNull('rollback_locked_until')->where('rollback_locked_until', '>', Carbon::now('UTC'))->count(),
            'memories' => $memories,
            'rollbacks' => $rollbacks,
            'lineage' => $lineage,
            'before_after_comparisons' => $validatedOrPromotedExperiments,
            'last_learning_at' => $lastLearningAt,
            'next_review_ist' => $nextReviewIst->format('Y-m-d H:i T'),
            'predictive_enabled' => (bool) config('trading.learning.predictive.enabled', true),
            'predictive_shadow_mode' => (bool) config('trading.learning.predictive.shadow_mode', true),
            'prediction_metrics' => $predictionMetrics,
            'recent_predictions' => $recentPredictions,
            'recent_strategy_selections' => $recentStrategySelections,
            'hypothetical_trade_audit' => $hypotheticalAudit,
        ];
    }

    public function resolveOutcomeType(float $netPnl): string
    {
        if ($netPnl > 0.0) {
            return 'WIN';
        }

        if ($netPnl < 0.0) {
            return 'LOSS';
        }

        return 'BREAKEVEN';
    }

    public function resolveExitCategory(string $exitReason): string
    {
        return match (strtoupper(trim($exitReason))) {
            'STOP_LOSS' => 'STOP_LOSS',
            'TARGET' => 'TARGET',
            'STRATEGY_EXIT', 'NEXT_SESSION_EXIT' => 'STRATEGY',
            'INTRADAY_SQUARE_OFF' => 'SQUARE_OFF',
            default => 'MANUAL',
        };
    }

    public function resolveDefaultStyleTimeframe(?TradingStyle $style): string
    {
        return $style === TradingStyle::Intraday ? '15m' : '1d';
    }

    /**
     * Atomically insert or update a LearningHypothesis using non-null owner_scope_id
     * so nullable user_id values never create duplicate rows under concurrent execution.
     *
     * @param  array<string, mixed>  $values
     */
    private function upsertHypothesisSafe(int $ownerScopeId, string $dedupKey, array $values): LearningHypothesis
    {
        $attributes = [
            'owner_scope_id' => $ownerScopeId,
            'dedup_key' => $dedupKey,
        ];

        try {
            return DB::transaction(fn (): LearningHypothesis => LearningHypothesis::query()->updateOrCreate($attributes, $values));
        } catch (UniqueConstraintViolationException) {
            $existing = LearningHypothesis::query()
                ->where('owner_scope_id', $ownerScopeId)
                ->where('dedup_key', $dedupKey)
                ->firstOrFail();

            $existing->update($values);

            return $existing->fresh();
        }
    }
}
