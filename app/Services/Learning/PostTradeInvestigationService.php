<?php

namespace App\Services\Learning;

use App\Enums\TradingStyle;
use App\Models\LearningExperiment;
use App\Models\MarketCandle;
use App\Models\PaperOrder;
use App\Models\PaperTrade;
use App\Models\TradeDecisionLog;
use App\Models\TradeErrorReport;
use App\Models\TradeInvestigation;
use App\Models\TradeLearningInsight;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\Math\PerformanceMathService;
use App\Services\Math\TechnicalIndicatorService;
use App\Services\Strategy\StrategySignalEvaluator;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Investigates every completed paper trade using point-in-time historical candles (no look-ahead),
 * handles partial closes and FIFO allocations, classifies losing factors and reusable winning patterns,
 * and delegates pattern/hypothesis/snapshot tracking without mutating live strategies automatically.
 */
class PostTradeInvestigationService
{
    public function __construct(
        private readonly PerformanceMathService $performanceMath,
        private readonly TechnicalIndicatorService $indicatorService,
        private readonly StrategySignalEvaluator $signalEvaluator,
        private readonly LearningPatternService $patternService,
        private readonly ExchangeCalendarService $calendarService,
        private readonly \App\Services\Math\StatisticsMathService $statisticsMath,
        private readonly LearningMemoryService $memoryService,
    ) {}

    /**
     * Investigate a completed paper trade and generate persistent investigation, insight,
     * error-report, hypothesis, snapshot, and deduplicated alert records.
     */
    public function investigate(PaperTrade $trade): TradeErrorReport
    {
        $existingReport = TradeErrorReport::query()->where('trade_id', $trade->id)->first();
        $existingInvestigation = TradeInvestigation::query()->where('trade_id', $trade->id)->first();

        if ($existingReport !== null && $existingInvestigation !== null && $existingInvestigation->status !== 'FAILED') {
            return $existingReport;
        }

        try {
            $trade->loadMissing(['instrument', 'portfolio', 'strategy', 'position', 'buyOrder', 'sellOrder']);

            return $this->runInvestigationTransaction($trade, $existingReport, $existingInvestigation);
        } catch (UniqueConstraintViolationException) {
            $winnerReport = TradeErrorReport::query()->where('trade_id', $trade->id)->first();
            if ($winnerReport !== null) {
                return $winnerReport;
            }

            throw new InvalidArgumentException(sprintf('Concurrent investigation collision on trade #%d.', $trade->id));
        } catch (Throwable $e) {
            $this->patternService->recordFailure($trade, $e);

            throw $e;
        }
    }

    private function runInvestigationTransaction(
        PaperTrade $trade,
        ?TradeErrorReport $existingReport,
        ?TradeInvestigation $existingInvestigation,
    ): TradeErrorReport {
        $now = Carbon::now();
        $entry = (float) $trade->entry_price;
        $exit = (float) $trade->exit_price;
        $qty = (int) $trade->quantity;
        $grossPnl = (float) $trade->gross_pnl;
        $charges = (float) $trade->total_charges;
        $netPnl = (float) $trade->net_pnl;
        $actualReturnPct = (float) $trade->return_pct;
        $userId = $trade->portfolio?->user_id;

        $predictedReturnPct = null;
        if ($trade->target_price !== null && $entry > 0.0) {
            $predictedReturnPct = round((((float) $trade->target_price - $entry) / $entry) * 100.0, 4);
        }

        // 1. Calculation verification (accounting reconciliation + historical tick-bug detection).
        $expectedGross = ($exit - $entry) * $qty;
        $expectedNet = $grossPnl - $charges;
        $calcDiff = max(abs($grossPnl - $expectedGross), abs($netPnl - $expectedNet));
        $hasCalculationError = $calcDiff > 0.05;
        $isTickContaminated = $this->detectHistoricalTickContamination($trade);
        if ($isTickContaminated) {
            $findings[] = 'System execution bug detected: trade fill reflects integer/paise tick-size contamination rather than genuine strategy alpha.';
        }

        // 2. Risk/Reward entry & realized audit.
        $plannedRr = null;
        $realizedRr = null;
        if ($trade->stop_loss_price !== null) {
            $stopDist = $entry - (float) $trade->stop_loss_price;
            if ($stopDist > 0.0) {
                $realizedRr = round(($exit - $entry) / $stopDist, 4);
            }

            if ($trade->target_price !== null) {
                try {
                    $plannedRr = $this->performanceMath->riskRewardRatio(
                        $entry,
                        (float) $trade->stop_loss_price,
                        (float) $trade->target_price,
                        'BUY'
                    );
                } catch (InvalidArgumentException) {
                    $plannedRr = null;
                }
            }
        }

        // 3. Partial close, FIFO allocations, slippage, and decision log capture.
        $allocations = is_array($trade->buy_order_allocations) ? $trade->buy_order_allocations : [];
        $fifoLotsCount = $allocations !== [] ? count($allocations) : 1;
        $isPartialClose = $this->detectPartialClose($trade);
        $slippageEstimate = $this->computeSlippageEstimate($trade);
        $decisionSnapshot = $this->captureDecisionSnapshot($trade, $allocations, $isPartialClose, $fifoLotsCount);

        // 4. Strictly point-in-time candle & technical indicator reconstruction (NO future look-ahead).
        $enteredAt = $trade->entered_at ?? $trade->exited_at ?? $now;
        $exitedAt = $trade->exited_at ?? $now;
        $entrySnap = $this->analyzePointInTimeConditions($trade, $enteredAt, 'entry');
        $exitSnap = $this->analyzePointInTimeConditions($trade, $exitedAt, 'exit');

        // 5. Legacy root-cause classification (preserved for compatibility) + Phase 2 deep insights.
        $outcomeType = $this->patternService->resolveOutcomeType($netPnl);
        $exitCategory = $this->patternService->resolveExitCategory((string) $trade->exit_reason);
        $findings = [];
        $severity = 'LOW';

        if ($isTickContaminated) {
            $rootCause = 'EXECUTION_TICK_SIZE_ERROR';
            $severity = 'HIGH';
        } elseif ($hasCalculationError) {
            $rootCause = 'CALCULATION_DISCREPANCY';
            $severity = 'HIGH';
            $findings[] = sprintf('P&L reconciliation discrepancy of ₹%.4f detected.', $calcDiff);
        } elseif ($netPnl < 0.0) {
            if ($grossPnl > 0.0 && $netPnl < 0.0) {
                $rootCause = 'FEE_AND_SLIPPAGE_EROSION';
                $severity = 'MEDIUM';
                $findings[] = sprintf('Gross profit ₹%.2f turned into net loss ₹%.2f after ₹%.2f charges.', $grossPnl, $netPnl, $charges);
            } elseif ($trade->exit_reason === 'STOP_LOSS') {
                $rootCause = in_array($entrySnap['regime'] ?? '', ['CHOPPY_LOW_ADX'], true)
                    || in_array($exitSnap['regime'] ?? '', ['CHOPPY_LOW_ADX'], true)
                    ? 'STOP_LOSS_IN_CHOPPY_MARKET'
                    : 'STOP_LOSS_TRIGGERED';
                $severity = 'MEDIUM';
                $findings[] = sprintf('Stop-loss hit at ₹%.2f (SL ₹%.2f).', $exit, (float) ($trade->stop_loss_price ?? 0));
            } elseif ($plannedRr !== null && $plannedRr < 1.5) {
                $rootCause = 'POOR_ENTRY_RISK_REWARD';
                $severity = 'MEDIUM';
                $findings[] = sprintf('Entry Risk/Reward ratio (%.2f:1) was below 1.5:1 threshold.', $plannedRr);
            } else {
                $rootCause = 'ADVERSE_SIGNAL_EXIT';
                $severity = 'MEDIUM';
                $findings[] = sprintf('Exited at ₹%.2f below entry ₹%.2f (%s).', $exit, $entry, $trade->exit_reason);
            }
        } else {
            if ($trade->exit_reason === 'TARGET') {
                $rootCause = 'TARGET_ACHIEVED';
                $findings[] = sprintf('Disciplined target hit at ₹%.2f (+%.2f%%).', $exit, $actualReturnPct);
            } elseif ($predictedReturnPct !== null && $actualReturnPct < ($predictedReturnPct * 0.5)) {
                $rootCause = 'EARLY_PROFIT_EXIT';
                $findings[] = sprintf('Captured %.2f%% vs predicted %.2f%% target return.', $actualReturnPct, $predictedReturnPct);
            } else {
                $rootCause = 'DISCIPLINED_WIN';
                $findings[] = sprintf('Profitable exit (+₹%.2f net) with charges ₹%.2f.', $netPnl, $charges);
            }
        }

        if ($plannedRr !== null && $plannedRr < 1.5) {
            $findings[] = sprintf('Planned R:R at entry was %.2f (recommended >= 1.50).', $plannedRr);
        }

        $priorSameCategoryCount = TradeErrorReport::query()
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->when($trade->strategy_id !== null, fn ($q) => $q->where('strategy_id', $trade->strategy_id))
            ->whereHas('trade', fn ($q) => $q->where('portfolio_id', $trade->portfolio_id))
            ->where('trade_id', '!=', $trade->id)
            ->where('root_cause_category', $rootCause)
            ->count();

        $isRepeatedPattern = $netPnl < 0.0 && $priorSameCategoryCount >= 1;
        if ($isRepeatedPattern) {
            $severity = 'HIGH';
            $findings[] = sprintf(
                'Repeated failure condition detected: %d total occurrences of %s.',
                $priorSameCategoryCount + 1,
                $rootCause
            );
        }

        $insightCandidates = $netPnl < 0.0
            ? $this->buildLossInsights($trade, $entrySnap, $exitSnap, $plannedRr, $slippageEstimate, $hasCalculationError, $calcDiff)
            : $this->buildWinInsights($trade, $entrySnap, $exitSnap, $plannedRr, $realizedRr, $outcomeType);

        [$invStatus, $primaryClassification, $confidenceScore] = $this->summarizeInvestigationConfidence(
            $entrySnap,
            $exitSnap,
            $insightCandidates
        );

        $mathEvidence = $this->computeDeepMathEvidence(
            $trade,
            $entrySnap,
            $exitSnap,
            $insightCandidates,
            $outcomeType,
            $exitCategory,
            $hasCalculationError,
            $plannedRr,
            $realizedRr,
            $slippageEstimate
        );
        $decisionQualityCategory = $this->classifyDecisionQuality(
            $trade,
            $entrySnap,
            $exitSnap,
            $insightCandidates,
            $outcomeType,
            $exitCategory,
            $hasCalculationError,
            $primaryClassification,
            $plannedRr,
            $realizedRr,
            $mathEvidence
        );
        $bayesianPosterior = (float) ($mathEvidence['bayesian_posterior']['posterior_mean'] ?? $confidenceScore);

        $summary = sprintf(
            '%s on %s (%s, %s close): %s | Net P&L ₹%.2f (%.2f%%) | Entry Regime: %s -> Exit Regime: %s | %s (conf %.0f%%).',
            $outcomeType,
            $trade->instrument?->symbol ?? 'NSE',
            $trade->trading_style->value,
            $isPartialClose ? 'PARTIAL FIFO' : 'FULL',
            $rootCause,
            $netPnl,
            $actualReturnPct,
            $entrySnap['regime'] ?? 'UNKNOWN',
            $exitSnap['regime'] ?? 'UNKNOWN',
            $primaryClassification,
            $confidenceScore * 100.0
        );

        return DB::transaction(function () use (
            $trade,
            $existingReport,
            $existingInvestigation,
            $userId,
            $outcomeType,
            $exitCategory,
            $rootCause,
            $severity,
            $predictedReturnPct,
            $actualReturnPct,
            $summary,
            $findings,
            $plannedRr,
            $realizedRr,
            $hasCalculationError,
            $isRepeatedPattern,
            $isPartialClose,
            $fifoLotsCount,
            $slippageEstimate,
            $decisionSnapshot,
            $entrySnap,
            $exitSnap,
            $insightCandidates,
            $invStatus,
            $primaryClassification,
            $decisionQualityCategory,
            $bayesianPosterior,
            $mathEvidence,
            $confidenceScore,
            $netPnl,
            $now,
        ): TradeErrorReport {
            $report = $existingReport ?? TradeErrorReport::query()->create([
                'user_id' => $userId,
                'trade_id' => $trade->id,
                'strategy_id' => $trade->strategy_id,
                'outcome_type' => $outcomeType,
                'root_cause_category' => $rootCause,
                'severity' => $severity,
                'predicted_return_pct' => $predictedReturnPct,
                'actual_return_pct' => $actualReturnPct,
                'summary' => $summary,
                'findings_json' => [
                    'findings' => $findings,
                    'planned_risk_reward' => $plannedRr,
                    'realized_risk_reward' => $realizedRr,
                    'has_calculation_error' => $hasCalculationError,
                    'repeated_pattern' => $isRepeatedPattern,
                    'is_strategy_defect' => $hasCalculationError || $isRepeatedPattern,
                    'exit_reason' => $trade->exit_reason,
                    'exit_category' => $exitCategory,
                    'is_partial_close' => $isPartialClose,
                    'fifo_lots_count' => $fifoLotsCount,
                    'holding_seconds' => $trade->holding_seconds,
                    'correlation_disclaimer' => LearningPatternService::CORRELATION_DISCLAIMER,
                ],
                'market_conditions_json' => array_merge($exitSnap, [
                    'entry' => $entrySnap,
                    'exit' => $exitSnap,
                ]),
                'investigated_at' => $now,
            ]);

            $invAttributes = [
                'user_id' => $userId,
                'portfolio_id' => $trade->portfolio_id,
                'trade_id' => $trade->id,
                'error_report_id' => $report->id,
                'strategy_id' => $trade->strategy_id,
                'instrument_id' => $trade->instrument_id,
                'status' => $invStatus,
                'outcome_type' => $outcomeType,
                'exit_category' => $exitCategory,
                'exit_reason' => (string) $trade->exit_reason,
                'is_partial_close' => $isPartialClose,
                'fifo_lots_count' => $fifoLotsCount,
                'entry_decision_snapshot_json' => $decisionSnapshot,
                'entry_indicators_json' => $entrySnap,
                'exit_indicators_json' => $exitSnap,
                'entry_regime' => $entrySnap['regime'] ?? 'UNKNOWN',
                'exit_regime' => $exitSnap['regime'] ?? 'UNKNOWN',
                'primary_classification' => $primaryClassification,
                'decision_quality_category' => $decisionQualityCategory,
                'bayesian_posterior_prob' => $bayesianPosterior,
                'math_evidence_json' => $mathEvidence,
                'confidence_score' => $confidenceScore,
                'slippage_estimate' => $slippageEstimate,
                'planned_risk_reward' => $plannedRr,
                'realized_risk_reward' => $realizedRr,
                'analysis_summary' => $summary,
                'failure_reason' => null,
                'investigated_at' => $now,
            ];

            if ($existingInvestigation !== null) {
                $existingInvestigation->update($invAttributes);
                $investigation = $existingInvestigation->fresh();
                $investigation->insights()->delete();
            } else {
                $investigation = TradeInvestigation::query()->create($invAttributes);
            }

            $createdInsights = [];
            foreach ($insightCandidates as $cand) {
                $createdInsights[] = TradeLearningInsight::query()->create([
                    'user_id' => $userId,
                    'portfolio_id' => $trade->portfolio_id,
                    'investigation_id' => $investigation->id,
                    'trade_id' => $trade->id,
                    'strategy_id' => $trade->strategy_id,
                    'instrument_id' => $trade->instrument_id,
                    'insight_type' => $cand['insight_type'],
                    'category_code' => $cand['category_code'],
                    'classification' => $cand['classification'],
                    'confidence_score' => $cand['confidence_score'],
                    'market_regime' => $cand['market_regime'],
                    'is_reusable_pattern' => $cand['is_reusable_pattern'],
                    'evidence_json' => $cand['evidence_json'],
                    'description' => $cand['description'],
                ]);
            }

            $experiment = $this->patternService->evaluatePatternsAndHypotheses(
                trade: $trade,
                investigation: $investigation,
                report: $report,
                rootCause: $rootCause,
                insights: $createdInsights,
                experimentProposalFactory: fn (): ?LearningExperiment => ($isRepeatedPattern && $trade->strategy_id !== null)
                    ? $this->proposeExperimentForPattern($trade, $rootCause, $exitSnap)
                    : null,
            );

            // Deduplicated primary diagnostic / investigation alerts.
            if ($hasCalculationError || $netPnl < 0.0 || $isRepeatedPattern) {
                $alertType = $hasCalculationError
                    ? 'CALCULATION_ERROR'
                    : ($isRepeatedPattern ? 'REPEATED_PATTERN' : 'TRADE_LOSS_DIAGNOSIS');

                $this->patternService->createAlertOnce([
                    'user_id' => $userId,
                    'strategy_id' => $trade->strategy_id,
                    'error_report_id' => $report->id,
                    'experiment_id' => $experiment?->id,
                    'investigation_id' => $investigation->id,
                    'alert_type' => $alertType,
                    'severity' => $severity,
                    'title' => sprintf('%s: %s (%s)', $outcomeType, $trade->instrument?->symbol ?? 'NSE', $rootCause),
                    'message' => implode(' ', $findings),
                    'context_json' => [
                        'trade_id' => $trade->id,
                        'net_pnl' => $netPnl,
                        'entry_regime' => $entrySnap['regime'] ?? null,
                        'exit_regime' => $exitSnap['regime'] ?? null,
                        'classification' => $primaryClassification,
                    ],
                ], sprintf('trade:%d:primary:%s', $trade->id, $alertType));
            }

            $this->patternService->createAlertOnce([
                'user_id' => $userId,
                'strategy_id' => $trade->strategy_id,
                'error_report_id' => $report->id,
                'experiment_id' => $experiment?->id,
                'investigation_id' => $investigation->id,
                'alert_type' => 'TRADE_INVESTIGATION_COMPLETED',
                'severity' => 'INFO',
                'title' => sprintf('Investigation Completed: %s (%s)', $trade->instrument?->symbol ?? 'NSE', $outcomeType),
                'message' => $summary,
                'context_json' => [
                    'trade_id' => $trade->id,
                    'status' => $invStatus,
                    'classification' => $primaryClassification,
                ],
            ], sprintf('trade:%d:completed', $trade->id));

            $this->memoryService->recordTradeMemory($trade, $investigation, $report);

            return $report;
        });
    }

    /**
     * @param  array<string, mixed>  $entrySnap
     * @param  array<string, mixed>  $exitSnap
     * @return array<int, array<string, mixed>>
     */
    private function buildLossInsights(
        PaperTrade $trade,
        array $entrySnap,
        array $exitSnap,
        ?float $plannedRr,
        float $slippageEstimate,
        bool $hasCalculationError,
        float $calcDiff,
    ): array {
        $insights = [];
        $entryRegime = (string) ($entrySnap['regime'] ?? 'UNKNOWN');
        $exitRegime = (string) ($exitSnap['regime'] ?? 'UNKNOWN');
        $grossPnl = (float) $trade->gross_pnl;
        $charges = (float) $trade->total_charges;
        $netLossAbs = abs((float) $trade->net_pnl);
        $entryPrice = (float) $trade->entry_price;

        if ($this->detectHistoricalTickContamination($trade)) {
            $insights[] = [
                'insight_type' => 'EXECUTION_NOTE',
                'category_code' => 'EXECUTION_TICK_SIZE_ERROR',
                'classification' => 'CONFIRMED',
                'confidence_score' => 0.9900,
                'market_regime' => $exitRegime,
                'is_reusable_pattern' => false,
                'evidence_json' => ['entry_price' => $entryPrice, 'exit_price' => (float) $trade->exit_price, 'tick_size' => $trade->instrument?->tick_size],
                'description' => 'System execution error: legacy integer tick-size rounding contaminated trade P&L (excluded from strategy edge).',
            ];
        } elseif ($hasCalculationError) {
            $insights[] = [
                'insight_type' => 'LOSS_FACTOR',
                'category_code' => 'CALCULATION_DISCREPANCY',
                'classification' => 'CONFIRMED',
                'confidence_score' => 0.9800,
                'market_regime' => $exitRegime,
                'is_reusable_pattern' => false,
                'evidence_json' => ['reconciliation_diff' => round($calcDiff, 4)],
                'description' => sprintf('Exact ledger P&L reconciliation diff of ₹%.4f detected.', $calcDiff),
            ];
        }

        if (($entrySnap['insufficient'] ?? false) || ($exitSnap['insufficient'] ?? false)) {
            $insights[] = [
                'insight_type' => 'LOSS_FACTOR',
                'category_code' => 'STALE_OR_INCOMPLETE_DATA',
                'classification' => ($entrySnap['is_stale'] ?? false) || ($exitSnap['is_stale'] ?? false) ? 'CONFIRMED' : 'INSUFFICIENT_DATA',
                'confidence_score' => 0.3000,
                'market_regime' => $entryRegime,
                'is_reusable_pattern' => false,
                'evidence_json' => [
                    'entry_candles' => $entrySnap['candles_analyzed'] ?? 0,
                    'exit_candles' => $exitSnap['candles_analyzed'] ?? 0,
                    'entry_stale' => (bool) ($entrySnap['is_stale'] ?? false),
                    'exit_stale' => (bool) ($exitSnap['is_stale'] ?? false),
                ],
                'description' => sprintf(
                    'Historical candle coverage was incomplete or stale (entry bars=%d, exit bars=%d); indicator conclusions remain limited.',
                    (int) ($entrySnap['candles_analyzed'] ?? 0),
                    (int) ($exitSnap['candles_analyzed'] ?? 0)
                ),
            ];
        }

        // 1. Excessive slippage & charges erosion
        $frictionTotal = $slippageEstimate + $charges;
        if (($grossPnl > 0.0 && (float) $trade->net_pnl < 0.0) || ($netLossAbs > 0.0 && $frictionTotal >= ($netLossAbs * 0.40))) {
            $insights[] = [
                'insight_type' => 'LOSS_FACTOR',
                'category_code' => 'EXCESSIVE_SLIPPAGE',
                'classification' => ($grossPnl > 0.0 && (float) $trade->net_pnl < 0.0) ? 'CONFIRMED' : 'LIKELY',
                'confidence_score' => ($grossPnl > 0.0) ? 0.9200 : 0.7200,
                'market_regime' => $exitRegime,
                'is_reusable_pattern' => false,
                'evidence_json' => ['slippage_estimate' => $slippageEstimate, 'total_charges' => $charges, 'gross_pnl' => $grossPnl],
                'description' => sprintf('Slippage (₹%.2f) and charges (₹%.2f) materially eroded trade expectancy.', $slippageEstimate, $charges),
            ];
        }

        // 2. Poor Risk / Reward at entry
        if ($plannedRr !== null && $plannedRr < 1.5) {
            $insights[] = [
                'insight_type' => 'LOSS_FACTOR',
                'category_code' => 'POOR_RISK_REWARD',
                'classification' => $plannedRr < 1.2 ? 'CONFIRMED' : 'LIKELY',
                'confidence_score' => $plannedRr < 1.2 ? 0.9000 : 0.7500,
                'market_regime' => $entryRegime,
                'is_reusable_pattern' => false,
                'evidence_json' => ['planned_rr' => $plannedRr],
                'description' => sprintf('Planned entry risk/reward ratio was %.2f:1 (below 1.50:1 target).', $plannedRr),
            ];
        }

        // 3. Stop-loss placement vs entry ATR
        if ($trade->exit_reason === 'STOP_LOSS' && $trade->stop_loss_price !== null) {
            $stopDist = max(0.0, $entryPrice - (float) $trade->stop_loss_price);
            $entryAtr = $entrySnap['atr_14'] ?? null;
            if ($entryAtr !== null && $entryAtr > 0.0 && $stopDist < $entryAtr) {
                $insights[] = [
                    'insight_type' => 'LOSS_FACTOR',
                    'category_code' => 'STOP_LOSS_PLACEMENT',
                    'classification' => $stopDist < ($entryAtr * 0.7) ? 'CONFIRMED' : 'LIKELY',
                    'confidence_score' => $stopDist < ($entryAtr * 0.7) ? 0.8500 : 0.7000,
                    'market_regime' => $entryRegime,
                    'is_reusable_pattern' => false,
                    'evidence_json' => ['stop_distance' => round($stopDist, 4), 'entry_atr_14' => $entryAtr],
                    'description' => sprintf('Stop-loss distance (₹%.2f) was tighter than 1.0x entry ATR(14) (₹%.2f).', $stopDist, $entryAtr),
                ];
            }
        }

        // 4. Sideways / low-ADX market entry
        $entryAdx = $entrySnap['adx_14'] ?? null;
        if ($entryAdx !== null && $entryAdx < 18.0) {
            $insights[] = [
                'insight_type' => 'LOSS_FACTOR',
                'category_code' => 'SIDEWAYS_MARKET_ENTRY',
                'classification' => $entryAdx < 15.0 ? 'CONFIRMED' : 'LIKELY',
                'confidence_score' => $entryAdx < 15.0 ? 0.8400 : 0.7100,
                'market_regime' => $entryRegime,
                'is_reusable_pattern' => false,
                'evidence_json' => ['entry_adx_14' => $entryAdx],
                'description' => sprintf('Entry occurred in low directional trend strength (ADX(14)=%.2f < 18).', $entryAdx),
            ];
        }

        // 5. High volatility regime
        $entryAtrPct = ($entryPrice > 0.0 && ($entrySnap['atr_14'] ?? null) !== null)
            ? round(((float) $entrySnap['atr_14'] / $entryPrice) * 100.0, 2)
            : null;
        if ($entryAtrPct !== null && $entryAtrPct >= 2.5) {
            $insights[] = [
                'insight_type' => 'LOSS_FACTOR',
                'category_code' => 'HIGH_VOLATILITY',
                'classification' => $entryAtrPct >= 3.5 ? 'CONFIRMED' : 'LIKELY',
                'confidence_score' => $entryAtrPct >= 3.5 ? 0.8200 : 0.6800,
                'market_regime' => $entryRegime,
                'is_reusable_pattern' => false,
                'evidence_json' => ['atr_pct_of_price' => $entryAtrPct],
                'description' => sprintf('Elevated volatility at entry (ATR(14) = %.2f%% of price).', $entryAtrPct),
            ];
        }

        // 6. Weak momentum at entry
        $entryRsi = $entrySnap['rsi_14'] ?? null;
        $entryEma20 = $entrySnap['ema_20'] ?? null;
        $entryEma50 = $entrySnap['ema_50'] ?? null;
        $entryRvol = $entrySnap['rvol_20'] ?? null;
        if (($entryRsi !== null && $entryRsi < 48.0) || ($entryEma20 !== null && $entryEma50 !== null && $entryEma20 < $entryEma50) || ($entryRvol !== null && $entryRvol < 0.85)) {
            $insights[] = [
                'insight_type' => 'LOSS_FACTOR',
                'category_code' => 'WEAK_MOMENTUM',
                'classification' => 'LIKELY',
                'confidence_score' => 0.6900,
                'market_regime' => $entryRegime,
                'is_reusable_pattern' => false,
                'evidence_json' => ['rsi_14' => $entryRsi, 'ema_20' => $entryEma20, 'ema_50' => $entryEma50, 'rvol_20' => $entryRvol],
                'description' => 'Point-in-time momentum confirmation was weak (sub-threshold RSI, bearish EMA slope, or low RVOL).',
            ];
        }

        // 7. Incorrect entry timing (overbought chase or immediate reversal stop-out)
        if (($entryRsi !== null && $entryRsi >= 70.0) || ($trade->exit_reason === 'STOP_LOSS' && (int) $trade->holding_seconds <= 900)) {
            $insights[] = [
                'insight_type' => 'LOSS_FACTOR',
                'category_code' => 'INCORRECT_ENTRY_TIMING',
                'classification' => ($entryRsi !== null && $entryRsi >= 72.0) ? 'LIKELY' : 'POSSIBLE',
                'confidence_score' => 0.6200,
                'market_regime' => $entryRegime,
                'is_reusable_pattern' => false,
                'evidence_json' => ['entry_rsi_14' => $entryRsi, 'holding_seconds' => (int) $trade->holding_seconds],
                'description' => 'Entry occurred near extended RSI or experienced rapid adverse movement within 15 minutes.',
            ];
        }

        // 8. False breakout (price above prior high/EMA20 at entry, closed back under EMA20 by exit)
        if (($entrySnap['prior_high_10'] ?? null) !== null && $entryPrice >= (float) $entrySnap['prior_high_10'] && ($exitSnap['ema_20'] ?? null) !== null && (float) $trade->exit_price < (float) $exitSnap['ema_20']) {
            $insights[] = [
                'insight_type' => 'LOSS_FACTOR',
                'category_code' => 'FALSE_BREAKOUT',
                'classification' => 'LIKELY',
                'confidence_score' => 0.6600,
                'market_regime' => $exitRegime,
                'is_reusable_pattern' => false,
                'evidence_json' => ['entry_prior_high_10' => $entrySnap['prior_high_10'], 'exit_ema_20' => $exitSnap['ema_20']],
                'description' => 'Price broke near recent 10-bar high at entry but failed to hold above EMA(20) by exit.',
            ];
        }

        // 9. RSI Bearish Divergence
        if (($entrySnap['bearish_rsi_divergence'] ?? false) === true || ($exitSnap['bearish_rsi_divergence'] ?? false) === true) {
            $insights[] = [
                'insight_type' => 'LOSS_FACTOR',
                'category_code' => 'RSI_DIVERGENCE',
                'classification' => 'POSSIBLE',
                'confidence_score' => 0.5800,
                'market_regime' => $entryRegime,
                'is_reusable_pattern' => false,
                'evidence_json' => ['entry_rsi' => $entryRsi, 'exit_rsi' => $exitSnap['rsi_14'] ?? null],
                'description' => 'Higher price close coincided with weakening RSI(14) momentum (bearish divergence signal).',
            ];
        }

        // 10. MACD Reversal
        $entryHist = $entrySnap['macd_histogram'] ?? null;
        $exitHist = $exitSnap['macd_histogram'] ?? null;
        if ($exitHist !== null && $exitHist < 0.0 && ($entryHist === null || $exitHist < $entryHist)) {
            $insights[] = [
                'insight_type' => 'LOSS_FACTOR',
                'category_code' => 'MACD_REVERSAL',
                'classification' => ($entryHist !== null && $entryHist > 0.0) ? 'CONFIRMED' : 'LIKELY',
                'confidence_score' => ($entryHist !== null && $entryHist > 0.0) ? 0.7800 : 0.6400,
                'market_regime' => $exitRegime,
                'is_reusable_pattern' => false,
                'evidence_json' => ['entry_macd_hist' => $entryHist, 'exit_macd_hist' => $exitHist],
                'description' => 'MACD histogram shifted/accelerated negatively between trade entry and exit.',
            ];
        }

        if ($insights === []) {
            $insights[] = [
                'insight_type' => 'LOSS_FACTOR',
                'category_code' => 'INCORRECT_ENTRY_TIMING',
                'classification' => 'POSSIBLE',
                'confidence_score' => 0.5000,
                'market_regime' => $exitRegime,
                'is_reusable_pattern' => false,
                'evidence_json' => ['exit_reason' => $trade->exit_reason],
                'description' => 'Adverse price move without a single dominant indicator anomaly; correlation does not prove causation.',
            ];
        }

        return $insights;
    }

    /**
     * @param  array<string, mixed>  $entrySnap
     * @param  array<string, mixed>  $exitSnap
     * @return array<int, array<string, mixed>>
     */
    private function buildWinInsights(
        PaperTrade $trade,
        array $entrySnap,
        array $exitSnap,
        ?float $plannedRr,
        ?float $realizedRr,
        string $outcomeType,
    ): array {
        $insights = [];
        $entryRegime = (string) ($entrySnap['regime'] ?? 'UNKNOWN');
        $entryPrice = (float) $trade->entry_price;

        if (($entrySnap['insufficient'] ?? false) || ($exitSnap['insufficient'] ?? false)) {
            $insights[] = [
                'insight_type' => 'EXECUTION_NOTE',
                'category_code' => 'STALE_OR_INCOMPLETE_DATA',
                'classification' => 'INSUFFICIENT_DATA',
                'confidence_score' => 0.3000,
                'market_regime' => $entryRegime,
                'is_reusable_pattern' => false,
                'evidence_json' => ['entry_candles' => $entrySnap['candles_analyzed'] ?? 0],
                'description' => sprintf('%s recorded without full 20-bar indicator context.', $outcomeType),
            ];
        }

        $ema20 = $entrySnap['ema_20'] ?? null;
        $ema50 = $entrySnap['ema_50'] ?? null;
        $adx = $entrySnap['adx_14'] ?? null;
        if ($ema20 !== null && $ema50 !== null && $ema20 > $ema50 && ($adx === null || $adx >= 18.0)) {
            $insights[] = [
                'insight_type' => 'WIN_PATTERN',
                'category_code' => 'STRONG_TREND_ALIGNMENT',
                'classification' => ($adx !== null && $adx >= 22.0) ? 'CONFIRMED' : 'LIKELY',
                'confidence_score' => ($adx !== null && $adx >= 22.0) ? 0.8500 : 0.7200,
                'market_regime' => $entryRegime,
                'is_reusable_pattern' => true,
                'evidence_json' => ['ema_20' => $ema20, 'ema_50' => $ema50, 'adx_14' => $adx],
                'description' => 'Profitable trade aligned with bullish EMA(20) > EMA(50) trend structure.',
            ];
        }

        $rsi = $entrySnap['rsi_14'] ?? null;
        $hist = $entrySnap['macd_histogram'] ?? null;
        if ($rsi !== null && $rsi >= 48.0 && $rsi <= 68.0 && ($hist === null || $hist > 0.0)) {
            $insights[] = [
                'insight_type' => 'WIN_PATTERN',
                'category_code' => 'FAVORABLE_RSI_MACD',
                'classification' => $hist !== null && $hist > 0.0 ? 'CONFIRMED' : 'LIKELY',
                'confidence_score' => 0.7800,
                'market_regime' => $entryRegime,
                'is_reusable_pattern' => true,
                'evidence_json' => ['entry_rsi_14' => $rsi, 'entry_macd_hist' => $hist],
                'description' => sprintf('Entry RSI(14)=%.1f and positive MACD momentum supported upside continuation.', $rsi),
            ];
        }

        $rvol = $entrySnap['rvol_20'] ?? null;
        if ($rvol !== null && $rvol >= 1.1) {
            $insights[] = [
                'insight_type' => 'WIN_PATTERN',
                'category_code' => 'MOMENTUM_CONFIRMATION',
                'classification' => $rvol >= 1.4 ? 'CONFIRMED' : 'LIKELY',
                'confidence_score' => 0.7600,
                'market_regime' => $entryRegime,
                'is_reusable_pattern' => true,
                'evidence_json' => ['entry_rvol_20' => $rvol],
                'description' => sprintf('Above-average volume participation (RVOL=%.2fx) backed entry.', $rvol),
            ];
        }

        $atr = $entrySnap['atr_14'] ?? null;
        if ($atr !== null && $entryPrice > 0.0) {
            $atrPct = round(($atr / $entryPrice) * 100.0, 2);
            if ($atrPct >= 0.4 && $atrPct < 2.5) {
                $insights[] = [
                    'insight_type' => 'WIN_PATTERN',
                    'category_code' => 'CONTROLLED_ATR_VOLATILITY',
                    'classification' => 'LIKELY',
                    'confidence_score' => 0.7000,
                    'market_regime' => $entryRegime,
                    'is_reusable_pattern' => true,
                    'evidence_json' => ['entry_atr_pct' => $atrPct],
                    'description' => sprintf('Controlled ATR volatility (%.2f%%) allowed smooth move toward target.', $atrPct),
                ];
            }
        }

        if (($plannedRr !== null && $plannedRr >= 1.5) || ($realizedRr !== null && $realizedRr >= 1.2)) {
            $insights[] = [
                'insight_type' => 'WIN_PATTERN',
                'category_code' => 'STRONG_RISK_REWARD',
                'classification' => 'CONFIRMED',
                'confidence_score' => 0.8600,
                'market_regime' => $entryRegime,
                'is_reusable_pattern' => true,
                'evidence_json' => ['planned_rr' => $plannedRr, 'realized_rr' => $realizedRr],
                'description' => 'Favorable reward-to-risk geometry produced positive expectancy after costs.',
            ];
        }

        if ($trade->exit_reason === 'TARGET') {
            $insights[] = [
                'insight_type' => 'WIN_PATTERN',
                'category_code' => 'DISCIPLINED_TARGET_EXIT',
                'classification' => 'CONFIRMED',
                'confidence_score' => 0.9000,
                'market_regime' => (string) ($exitSnap['regime'] ?? $entryRegime),
                'is_reusable_pattern' => true,
                'evidence_json' => ['exit_reason' => 'TARGET', 'net_pnl' => (float) $trade->net_pnl],
                'description' => 'Disciplined exit executed cleanly at target objective.',
            ];
        }

        if ($insights === []) {
            $insights[] = [
                'insight_type' => 'WIN_PATTERN',
                'category_code' => 'DISCIPLINED_EXIT',
                'classification' => 'POSSIBLE',
                'confidence_score' => 0.6000,
                'market_regime' => $entryRegime,
                'is_reusable_pattern' => false,
                'evidence_json' => ['net_pnl' => (float) $trade->net_pnl],
                'description' => 'Profitable closed paper trade with controlled transaction costs.',
            ];
        }

        return $insights;
    }

    /**
     * @param  array<string, mixed>  $entrySnap
     * @param  array<string, mixed>  $exitSnap
     * @param  array<int, array<string, mixed>>  $insightCandidates
     * @return array{0: string, 1: string, 2: float}
     */
    private function summarizeInvestigationConfidence(array $entrySnap, array $exitSnap, array $insightCandidates): array
    {
        $insufficient = ($entrySnap['insufficient'] ?? false) && ($exitSnap['insufficient'] ?? false);
        $status = $insufficient ? 'INSUFFICIENT_DATA' : 'COMPLETED';

        $priorityOrder = ['CONFIRMED' => 4, 'LIKELY' => 3, 'POSSIBLE' => 2, 'INSUFFICIENT_DATA' => 1];
        $bestClass = $insufficient ? 'INSUFFICIENT_DATA' : 'POSSIBLE';
        $bestScore = $insufficient ? 0.3000 : 0.5000;

        foreach ($insightCandidates as $cand) {
            $cls = (string) ($cand['classification'] ?? 'POSSIBLE');
            if (($priorityOrder[$cls] ?? 0) > ($priorityOrder[$bestClass] ?? 0)) {
                $bestClass = $cls;
            }
            $score = (float) ($cand['confidence_score'] ?? 0.5);
            if ($score > $bestScore) {
                $bestScore = $score;
            }
        }

        return [$status, $bestClass, round(min(1.0, max(0.0, $bestScore)), 4)];
    }

    /**
     * Extract strictly point-in-time candles & technical indicators up to $asOf (no future look-ahead).
     *
     * @return array<string, mixed>
     */
    private function analyzePointInTimeConditions(PaperTrade $trade, Carbon $asOf, string $phase): array
    {
        $timeframe = $trade->trading_style === TradingStyle::Intraday ? '15m' : '1d';
        $dataMode = strtoupper((string) ($trade->data_mode ?: ($trade->portfolio?->data_mode ?: 'DEMO')));
        $asOfUtc = $this->calendarService->toCanonicalUtc($asOf);
        $asOfIst = $this->calendarService->nowIst($asOfUtc);
        $istBoundaryStr = $this->calendarService->utcToCandleQueryString($asOfUtc);

        $onlyDemo = match ($dataMode) {
            'LIVE_MARKET_PAPER' => false,
            'DEMO' => true,
            'HISTORICAL_REPLAY' => (bool) ($trade->instrument?->is_demo_data ?? true),
            default => (bool) ($trade->instrument?->is_demo_data ?? true),
        };

        $candleQuery = MarketCandle::query()
            ->where('instrument_id', $trade->instrument_id)
            ->where('timeframe', $timeframe)
            ->where('is_demo', $onlyDemo)
            ->where('candle_time', '<=', $istBoundaryStr);

        if (! $onlyDemo) {
            $candleQuery->where('is_completed', true);
        }

        $candles = $candleQuery
            ->orderByDesc('candle_time')
            ->limit(60)
            ->get()
            ->reverse()
            ->values();

        if ($candles->count() < 20) {
            return [
                'phase' => $phase,
                'data_mode' => $dataMode,
                'is_demo_filter' => $onlyDemo,
                'as_of' => $asOfUtc->toIso8601String(),
                'as_of_ist' => $asOfIst->format('Y-m-d H:i:s T'),
                'timeframe' => $timeframe,
                'candles_analyzed' => $candles->count(),
                'insufficient' => true,
                'is_stale' => false,
                'regime' => 'INSUFFICIENT_HISTORY',
            ];
        }

        $candleArray = $candles->map(fn ($c): array => [
            'candle_time' => $c->candle_time->format('Y-m-d H:i:s'),
            'open' => (float) $c->open,
            'high' => (float) $c->high,
            'low' => (float) $c->low,
            'close' => (float) $c->close,
            'volume' => (int) $c->volume,
        ])->values()->all();

        $lastCandleModel = $candles->last();
        $lastCandleAt = $lastCandleModel?->candle_time;
        $lastCandleUtc = $lastCandleModel?->candleTimeUtc();
        $maxGapMinutes = $timeframe === '1d' ? 14400 : 1440;
        $isStale = $lastCandleUtc !== null && abs($lastCandleUtc->diffInMinutes($asOfUtc, false)) > $maxGapMinutes;

        $closes = array_column($candleArray, 'close');
        $volumes = array_column($candleArray, 'volume');
        $lastIdx = count($candleArray) - 1;

        $ema20Series = $this->indicatorService->ema($closes, 20);
        $ema50Series = count($closes) >= 50 ? $this->indicatorService->ema($closes, 50) : [];
        $rsiSeries = $this->indicatorService->rsi($closes, 14);
        $macdData = count($closes) >= 35 ? $this->indicatorService->macd($closes, 12, 26, 9) : null;
        $atrSeries = $this->indicatorService->atr($candleArray, 14);
        $adxData = count($candleArray) >= 28 ? $this->indicatorService->adx($candleArray, 14) : null;
        $vwapSeries = $this->indicatorService->vwapForTimeframe($candleArray, $timeframe);
        $rvolSeries = count($candleArray) >= 21 ? $this->indicatorService->relativeVolume($volumes, 20) : [];

        $rsi = $rsiSeries[$lastIdx] ?? null;
        $atr = $atrSeries[$lastIdx] ?? null;
        $adx = $adxData !== null ? ($adxData['adx'][$lastIdx] ?? null) : null;
        $ema20 = $ema20Series[$lastIdx] ?? null;
        $ema50 = $ema50Series[$lastIdx] ?? null;
        $rvol = $rvolSeries[$lastIdx] ?? null;
        $vwap = $vwapSeries[$lastIdx] ?? null;

        $priorHigh10 = null;
        if ($lastIdx >= 2) {
            $slice = array_slice($candleArray, max(0, $lastIdx - 10), min(10, $lastIdx));
            $highs = array_column($slice, 'high');
            $priorHigh10 = $highs !== [] ? max($highs) : null;
        }

        $bearishDiv = false;
        if ($lastIdx >= 5 && isset($rsiSeries[$lastIdx - 4]) && $rsi !== null) {
            $bearishDiv = ($closes[$lastIdx] > $closes[$lastIdx - 4]) && ($rsi < $rsiSeries[$lastIdx - 4] - 2.0);
        }

        $regime = 'NORMAL';
        if ($isStale) {
            $regime = 'STALE_DATA';
        } elseif ($adx !== null && $adx < 18.0) {
            $regime = 'CHOPPY_LOW_ADX';
        } elseif ($atr !== null && $closes[$lastIdx] > 0.0 && (($atr / $closes[$lastIdx]) * 100.0) >= 2.5) {
            $regime = 'HIGH_VOLATILITY';
        } elseif ($rsi !== null && $rsi >= 70.0) {
            $regime = 'OVERBOUGHT_RSI';
        } elseif ($rsi !== null && $rsi <= 30.0) {
            $regime = 'OVERSOLD_RSI';
        } elseif ($adx !== null && $adx >= 25.0 && $ema20 !== null && $ema50 !== null && $ema20 > $ema50) {
            $regime = 'STRONG_TREND';
        }

        return [
            'phase' => $phase,
            'data_mode' => $dataMode,
            'is_demo_filter' => $onlyDemo,
            'as_of' => $asOfUtc->toIso8601String(),
            'as_of_ist' => $asOfIst->format('Y-m-d H:i:s T'),
            'last_candle_time' => $lastCandleAt?->format('Y-m-d H:i:s'),
            'last_candle_time_utc' => $lastCandleUtc?->toIso8601String(),
            'timeframe' => $timeframe,
            'candles_analyzed' => count($candleArray),
            'insufficient' => $isStale,
            'is_stale' => $isStale,
            'ema_20' => $ema20,
            'ema_50' => $ema50,
            'rsi_14' => $rsi,
            'macd' => $macdData['macd'][$lastIdx] ?? null,
            'macd_signal' => $macdData['signal'][$lastIdx] ?? null,
            'macd_histogram' => $macdData['histogram'][$lastIdx] ?? null,
            'atr_14' => $atr,
            'adx_14' => $adx,
            'vwap' => $vwap,
            'rvol_20' => $rvol,
            'volume' => $volumes[$lastIdx] ?? 0,
            'prior_high_10' => $priorHigh10,
            'bearish_rsi_divergence' => $bearishDiv,
            'regime' => $regime,
        ];
    }

    private function detectPartialClose(PaperTrade $trade): bool
    {
        if ($trade->position !== null && (int) $trade->position->quantity > 0) {
            return true;
        }

        if ($trade->position_id !== null) {
            return PaperTrade::query()->where('position_id', $trade->position_id)->count() > 1;
        }

        return false;
    }

    private function computeSlippageEstimate(PaperTrade $trade): float
    {
        $buySlip = (float) ($trade->buyOrder?->slippage_amount ?? 0.0);
        $sellSlip = (float) ($trade->sellOrder?->slippage_amount ?? 0.0);

        if (is_array($trade->buy_order_allocations) && $trade->buy_order_allocations !== []) {
            $buyIds = array_values(array_unique(array_filter(array_column($trade->buy_order_allocations, 'buy_order_id'))));
            if ($buyIds !== []) {
                $orders = PaperOrder::query()->whereIn('id', $buyIds)->get()->keyBy('id');
                $allocatedBuySlip = 0.0;
                foreach ($trade->buy_order_allocations as $alloc) {
                    $buyOrder = $orders->get((int) ($alloc['buy_order_id'] ?? 0));
                    if ($buyOrder !== null && (int) $buyOrder->filled_quantity > 0) {
                        $ratio = (int) ($alloc['quantity'] ?? 0) / max(1, (int) $buyOrder->filled_quantity);
                        $allocatedBuySlip += (float) $buyOrder->slippage_amount * $ratio;
                    }
                }
                $buySlip = $allocatedBuySlip;
            }
        }

        return round($buySlip + $sellSlip, 4);
    }

    /**
     * @param  array<int, array<string, mixed>>  $allocations
     * @return array<string, mixed>
     */
    private function captureDecisionSnapshot(
        PaperTrade $trade,
        array $allocations,
        bool $isPartialClose,
        int $fifoLotsCount,
    ): array {
        $buyLog = $trade->buy_order_id !== null
            ? TradeDecisionLog::query()->where('order_id', $trade->buy_order_id)->latest('id')->first()
            : null;
        $sellLog = $trade->sell_order_id !== null
            ? TradeDecisionLog::query()->where('order_id', $trade->sell_order_id)->latest('id')->first()
            : null;

        return [
            'buy_order_id' => $trade->buy_order_id,
            'sell_order_id' => $trade->sell_order_id,
            'entry_price' => (float) $trade->entry_price,
            'exit_price' => (float) $trade->exit_price,
            'stop_loss_price' => $trade->stop_loss_price !== null ? (float) $trade->stop_loss_price : null,
            'target_price' => $trade->target_price !== null ? (float) $trade->target_price : null,
            'quantity' => (int) $trade->quantity,
            'is_partial_close' => $isPartialClose,
            'fifo_lots_count' => $fifoLotsCount,
            'fifo_allocations' => $allocations,
            'buy_decision_reason' => $buyLog?->reason,
            'sell_decision_reason' => $sellLog?->reason,
        ];
    }

    /**
     * Propose an unpromoted LearningExperiment candidate modifying only parameters
     * supported and evaluated by the target strategy, with explicit mathematical rationale.
     *
     * @param  array<string, mixed>  $marketConditions
     */
    private function proposeExperimentForPattern(
        PaperTrade $trade,
        string $rootCause,
        array $marketConditions,
    ): ?LearningExperiment {
        $strategy = $trade->strategy;
        if ($strategy === null) {
            return null;
        }

        $userId = $trade->portfolio?->user_id;

        $alreadyProposed = LearningExperiment::query()
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->where('portfolio_id', $trade->portfolio_id)
            ->where('strategy_id', $strategy->id)
            ->where('status', 'PROPOSED')
            ->exists();

        if ($alreadyProposed) {
            return null;
        }

        try {
            $currentParams = $this->signalEvaluator->validateParametersForCode(
                (string) $strategy->code,
                $strategy->parameters ?? []
            );
        } catch (InvalidArgumentException) {
            return null;
        }

        $proposedParams = $currentParams;
        $rationale = [];
        $regime = (string) ($marketConditions['regime'] ?? 'NORMAL');
        $isChoppy = $rootCause === 'STOP_LOSS_IN_CHOPPY_MARKET' || $regime === 'CHOPPY_LOW_ADX';

        if ($strategy->code === 'EMA_RSI_MOMENTUM') {
            if ($isChoppy) {
                $newMult = min(3.0, round((float) $currentParams['atr_sl_multiplier'] + 0.5, 2));
                $newRsiMin = min(60.0, round((float) $currentParams['rsi_min'] + 2.0, 2));
                $rationale[] = [
                    'parameter' => 'atr_sl_multiplier',
                    'from' => $currentParams['atr_sl_multiplier'],
                    'to' => $newMult,
                    'reason' => 'Widen ATR stop distance to reduce noise whipsaws in CHOPPY_LOW_ADX conditions.',
                ];
                $rationale[] = [
                    'parameter' => 'rsi_min',
                    'from' => $currentParams['rsi_min'],
                    'to' => $newRsiMin,
                    'reason' => 'Require stronger RSI(14) momentum confirmation before entering.',
                ];
                $proposedParams['atr_sl_multiplier'] = $newMult;
                $proposedParams['rsi_min'] = $newRsiMin;
            } elseif ($rootCause === 'FEE_AND_SLIPPAGE_EROSION') {
                $newRr = min(4.0, round((float) $currentParams['reward_ratio'] + 0.5, 2));
                $rationale[] = [
                    'parameter' => 'reward_ratio',
                    'from' => $currentParams['reward_ratio'],
                    'to' => $newRr,
                    'reason' => 'Increase target risk/reward multiple so expected gross win clears round-trip slippage and NSE charges.',
                ];
                $proposedParams['reward_ratio'] = $newRr;
            } else {
                $newMult = min(3.0, round((float) $currentParams['atr_sl_multiplier'] + 0.25, 2));
                $newRr = min(4.0, round((float) $currentParams['reward_ratio'] + 0.25, 2));
                $rationale[] = [
                    'parameter' => 'atr_sl_multiplier',
                    'from' => $currentParams['atr_sl_multiplier'],
                    'to' => $newMult,
                    'reason' => 'Give stop-loss additional ATR breathing room after repeated stop/adverse exits.',
                ];
                $rationale[] = [
                    'parameter' => 'reward_ratio',
                    'from' => $currentParams['reward_ratio'],
                    'to' => $newRr,
                    'reason' => 'Increase reward target to compensate for stop-loss frequency.',
                ];
                $proposedParams['atr_sl_multiplier'] = $newMult;
                $proposedParams['reward_ratio'] = $newRr;
            }
        } elseif ($strategy->code === 'BOLLINGER_MEAN_REVERSION') {
            if ($isChoppy) {
                $newMult = min(3.0, round((float) $currentParams['atr_sl_multiplier'] + 0.5, 2));
                $newAdxMax = max(15.0, round((float) $currentParams['adx_max'] - 2.0, 2));
                $rationale[] = [
                    'parameter' => 'atr_sl_multiplier',
                    'from' => $currentParams['atr_sl_multiplier'],
                    'to' => $newMult,
                    'reason' => 'Widen ATR stop distance during mean-reversion pullbacks.',
                ];
                $rationale[] = [
                    'parameter' => 'adx_max',
                    'from' => $currentParams['adx_max'],
                    'to' => $newAdxMax,
                    'reason' => 'Restrict entries to quieter range-bound regimes with lower ADX ceiling.',
                ];
                $proposedParams['atr_sl_multiplier'] = $newMult;
                $proposedParams['adx_max'] = $newAdxMax;
            } else {
                $newRsiEntryMax = max(25.0, round((float) $currentParams['rsi_entry_max'] - 2.0, 2));
                $newMult = min(3.0, round((float) $currentParams['atr_sl_multiplier'] + 0.25, 2));
                $rationale[] = [
                    'parameter' => 'rsi_entry_max',
                    'from' => $currentParams['rsi_entry_max'],
                    'to' => $newRsiEntryMax,
                    'reason' => 'Demand deeper oversold RSI reading to improve distance back to Middle Bollinger Band.',
                ];
                $rationale[] = [
                    'parameter' => 'atr_sl_multiplier',
                    'from' => $currentParams['atr_sl_multiplier'],
                    'to' => $newMult,
                    'reason' => 'Adjust ATR stop-loss buffer after repeated loss pattern.',
                ];
                $proposedParams['rsi_entry_max'] = $newRsiEntryMax;
                $proposedParams['atr_sl_multiplier'] = $newMult;
            }
        } elseif ($strategy->code === 'SMA_ADX_BREAKOUT') {
            if ($isChoppy) {
                $newAdxMin = min(35.0, round((float) $currentParams['adx_min'] + 2.0, 2));
                $newRvolMin = min(2.5, round((float) $currentParams['rvol_min'] + 0.15, 2));
                $rationale[] = [
                    'parameter' => 'adx_min',
                    'from' => $currentParams['adx_min'],
                    'to' => $newAdxMin,
                    'reason' => 'Raise ADX minimum floor so breakouts only fire when directional trend strength is established.',
                ];
                $rationale[] = [
                    'parameter' => 'rvol_min',
                    'from' => $currentParams['rvol_min'],
                    'to' => $newRvolMin,
                    'reason' => 'Require stronger relative volume participation to filter false breakouts.',
                ];
                $proposedParams['adx_min'] = $newAdxMin;
                $proposedParams['rvol_min'] = $newRvolMin;
            } elseif ($rootCause === 'FEE_AND_SLIPPAGE_EROSION') {
                $newRr = min(4.0, round((float) $currentParams['reward_ratio'] + 0.5, 2));
                $newRvolMin = min(2.5, round((float) $currentParams['rvol_min'] + 0.1, 2));
                $rationale[] = [
                    'parameter' => 'reward_ratio',
                    'from' => $currentParams['reward_ratio'],
                    'to' => $newRr,
                    'reason' => 'Extend target reward multiple to overcome brokerage and slippage drag.',
                ];
                $rationale[] = [
                    'parameter' => 'rvol_min',
                    'from' => $currentParams['rvol_min'],
                    'to' => $newRvolMin,
                    'reason' => 'Filter lower-conviction volume breakouts.',
                ];
                $proposedParams['reward_ratio'] = $newRr;
                $proposedParams['rvol_min'] = $newRvolMin;
            } else {
                $newMult = min(3.5, round((float) $currentParams['atr_sl_multiplier'] + 0.25, 2));
                $newRr = min(4.0, round((float) $currentParams['reward_ratio'] + 0.25, 2));
                $rationale[] = [
                    'parameter' => 'atr_sl_multiplier',
                    'from' => $currentParams['atr_sl_multiplier'],
                    'to' => $newMult,
                    'reason' => 'Widen ATR trailing stop buffer for swing breakout volatility.',
                ];
                $rationale[] = [
                    'parameter' => 'reward_ratio',
                    'from' => $currentParams['reward_ratio'],
                    'to' => $newRr,
                    'reason' => 'Raise target R:R multiple after repeated loss pattern.',
                ];
                $proposedParams['atr_sl_multiplier'] = $newMult;
                $proposedParams['reward_ratio'] = $newRr;
            }
        } else {
            return null;
        }

        $validatedCandidate = $this->signalEvaluator->validateParametersForCode((string) $strategy->code, $proposedParams);

        return LearningExperiment::query()->create([
            'user_id' => $userId,
            'portfolio_id' => $trade->portfolio_id,
            'strategy_id' => $strategy->id,
            'title' => sprintf('Rule-tuning candidate for %s (%s)', $strategy->code, $rootCause),
            'status' => 'PROPOSED',
            'hypothesis' => sprintf(
                'Repeated %s losses observed under %s regime. Deterministic rule-parameter adjustments should improve out-of-sample Net P&L, Expectancy, and Profit Factor (correlation does not prove causation).',
                $rootCause,
                $regime
            ),
            'proposed_changes_json' => [
                'tuning_mechanism' => 'DETERMINISTIC_RULE_PARAMETER_ADJUSTMENT',
                'root_cause' => $rootCause,
                'baseline_parameters' => $currentParams,
                'candidate_parameters' => $validatedCandidate,
                'parameter_rationale' => $rationale,
            ],
            'passed_unseen_validation' => false,
            'requires_manual_approval' => true,
        ]);
    }

    /**
     * Automatically re-investigate prior UNKNOWN, INSUFFICIENT_DATA, or legacy NULL-category
     * trade investigations once historical candles exist, preserving original trade & ledger data.
     */
    public function reassessUnknownInvestigations(int $limit = 20): int
    {
        $result = $this->backfillHistoricalLearning(dryRun: false, limit: $limit, onlyMissingOrUnknown: true);

        return (int) $result['updated_investigations'];
    }

    /**
     * Non-destructive, idempotent backfill of legacy investigations and permanent LearningMemory.
     * Supports strict read-only dry-run simulation without mutating any database tables.
     *
     * @return array{
     *     dry_run: bool,
     *     scanned_investigations: int,
     *     eligible_for_backfill: int,
     *     updated_investigations: int,
     *     uninvestigated_trades_found: int,
     *     memories_before_count: int,
     *     memories_after_count: int,
     *     by_mode: array<string, array<string, mixed>>,
     *     items: array<int, array<string, mixed>>
     * }
     */
    public function backfillHistoricalLearning(
        bool $dryRun = true,
        int $limit = 500,
        bool $onlyMissingOrUnknown = false,
    ): array {
        $uninvestigatedTrades = PaperTrade::query()
            ->doesntHave('investigation')
            ->with(['instrument', 'portfolio', 'strategy', 'buyOrder'])
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();

        $uninvestigatedCount = $uninvestigatedTrades->count();
        if (! $dryRun && $uninvestigatedCount > 0) {
            foreach ($uninvestigatedTrades as $missingTrade) {
                $this->investigate($missingTrade);
            }
        }

        $query = TradeInvestigation::query()
            ->with(['trade.instrument', 'trade.portfolio', 'trade.strategy', 'trade.buyOrder', 'errorReport'])
            ->orderBy('id')
            ->limit(max(1, $limit));

        if ($onlyMissingOrUnknown) {
            $query->where(function ($sub): void {
                $sub->where('status', 'INSUFFICIENT_DATA')
                    ->orWhereNull('decision_quality_category')
                    ->orWhere('decision_quality_category', 'UNKNOWN');
            });
        }

        $investigations = $query->get();
        $memoriesBefore = \App\Models\LearningMemory::query()->count();

        $updated = 0;
        $eligible = 0;
        $byMode = [];
        $items = [];
        $simulatedMemoryBuckets = [];

        foreach ($investigations as $investigation) {
            $trade = $investigation->trade;
            if (! $trade instanceof PaperTrade || $trade->instrument === null) {
                continue;
            }

            $dataMode = strtoupper((string) ($trade->data_mode ?: ($trade->portfolio?->data_mode ?: 'DEMO')));
            $currentCategory = $investigation->decision_quality_category;
            $expectedMemoryKey = sprintf(
                'trade:%d:%d:%d:%s',
                (int) ($trade->portfolio_id ?? 0),
                (int) ($trade->strategy_id ?? 0),
                (int) ($trade->instrument_id ?? 0),
                (string) ($investigation->entry_regime ?: 'UNKNOWN')
            );
            $hasMemoryRow = \App\Models\LearningMemory::query()
                ->where('owner_scope_id', (int) ($trade->portfolio?->user_id ?? 0))
                ->where('data_mode', $dataMode)
                ->where('memory_key', $expectedMemoryKey)
                ->exists();

            $needsWork = $investigation->status === 'INSUFFICIENT_DATA'
                || $currentCategory === null
                || $currentCategory === 'UNKNOWN'
                || (! $onlyMissingOrUnknown && ! $hasMemoryRow);

            if (! $needsWork) {
                continue;
            }

            $entrySnap = $this->analyzePointInTimeConditions(
                $trade,
                $trade->entered_at ?? $trade->exited_at ?? \Carbon\Carbon::now('UTC'),
                'ENTRY'
            );
            $exitSnap = $this->analyzePointInTimeConditions(
                $trade,
                $trade->exited_at ?? $trade->entered_at ?? \Carbon\Carbon::now('UTC'),
                'EXIT'
            );

            $bothInsufficient = ($entrySnap['insufficient'] ?? false) && ($exitSnap['insufficient'] ?? false);
            if ($onlyMissingOrUnknown && $bothInsufficient && $currentCategory === 'UNKNOWN' && $hasMemoryRow) {
                continue;
            }

            $eligible++;

            $qty = max(1, (int) $trade->quantity);
            $entry = (float) $trade->entry_price;
            $exit = (float) $trade->exit_price;
            $grossPnl = (float) $trade->gross_pnl;
            $charges = (float) $trade->total_charges;
            $netPnl = (float) $trade->net_pnl;
            $expectedGross = ($exit - $entry) * $qty;
            $expectedNet = $grossPnl - $charges;
            $calcDiff = max(abs($grossPnl - $expectedGross), abs($netPnl - $expectedNet));
            $hasCalculationError = $calcDiff > 0.05;

            $outcomeType = $this->patternService->resolveOutcomeType($netPnl);
            $exitCategory = $this->patternService->resolveExitCategory((string) $trade->exit_reason);
            $plannedRr = $investigation->planned_risk_reward !== null ? (float) $investigation->planned_risk_reward : null;
            $realizedRr = $investigation->realized_risk_reward !== null ? (float) $investigation->realized_risk_reward : null;
            $slippageEstimate = (float) ($investigation->slippage_estimate ?? 0.0);

            $insightCandidates = $netPnl < 0.0
                ? $this->buildLossInsights($trade, $entrySnap, $exitSnap, $plannedRr, $slippageEstimate, $hasCalculationError, $calcDiff)
                : $this->buildWinInsights($trade, $entrySnap, $exitSnap, $plannedRr, $realizedRr, $outcomeType);

            [$invStatus, $primaryClassification, $confidenceScore] = $this->summarizeInvestigationConfidence(
                $entrySnap,
                $exitSnap,
                $insightCandidates
            );

            $mathEvidence = $this->computeDeepMathEvidence(
                $trade,
                $entrySnap,
                $exitSnap,
                $insightCandidates,
                $outcomeType,
                $exitCategory,
                $hasCalculationError,
                $plannedRr,
                $realizedRr,
                $slippageEstimate
            );
            $decisionQualityCategory = $this->classifyDecisionQuality(
                $trade,
                $entrySnap,
                $exitSnap,
                $insightCandidates,
                $outcomeType,
                $exitCategory,
                $hasCalculationError,
                $primaryClassification,
                $plannedRr,
                $realizedRr,
                $mathEvidence
            );

            $newRegime = (string) ($entrySnap['regime'] ?? 'UNKNOWN');
            $bayesianProb = (float) ($mathEvidence['bayesian_posterior']['posterior_mean'] ?? $confidenceScore);
            $newMemoryKey = sprintf(
                'trade:%d:%d:%d:%s',
                (int) ($trade->portfolio_id ?? 0),
                (int) ($trade->strategy_id ?? 0),
                (int) ($trade->instrument_id ?? 0),
                $newRegime
            );

            if (! isset($byMode[$dataMode])) {
                $byMode[$dataMode] = [
                    'trades' => 0,
                    'wins' => 0,
                    'losses' => 0,
                    'resolved_categories' => [],
                    'unknown_or_insufficient' => 0,
                    'memory_keys' => [],
                ];
            }
            $byMode[$dataMode]['trades']++;
            if ($netPnl > 0.0) {
                $byMode[$dataMode]['wins']++;
            } else {
                $byMode[$dataMode]['losses']++;
            }
            $byMode[$dataMode]['resolved_categories'][$decisionQualityCategory] = ($byMode[$dataMode]['resolved_categories'][$decisionQualityCategory] ?? 0) + 1;
            if ($decisionQualityCategory === 'UNKNOWN') {
                $byMode[$dataMode]['unknown_or_insufficient']++;
            }
            $byMode[$dataMode]['memory_keys'][$dataMode.'|'.$newMemoryKey] = true;

            $simulatedMemoryBuckets[$dataMode.'|'.$newMemoryKey][] = $netPnl;

            $items[] = [
                'trade_id' => $trade->id,
                'investigation_id' => $investigation->id,
                'symbol' => $trade->instrument->symbol,
                'data_mode' => $dataMode,
                'net_pnl' => round($netPnl, 2),
                'before_status' => $investigation->status,
                'after_status' => $invStatus,
                'before_category' => $currentCategory,
                'after_category' => $decisionQualityCategory,
                'before_regime' => $investigation->entry_regime,
                'after_regime' => $newRegime,
                'candles_analyzed' => (int) ($entrySnap['candles_analyzed'] ?? 0),
                'bayesian_posterior_prob' => $bayesianProb,
                'memory_key' => $newMemoryKey,
            ];

            if ($dryRun) {
                continue;
            }

            DB::transaction(function () use (
                $investigation,
                $trade,
                $invStatus,
                $entrySnap,
                $exitSnap,
                $newRegime,
                $primaryClassification,
                $decisionQualityCategory,
                $bayesianProb,
                $mathEvidence,
                $confidenceScore,
            ): void {
                $investigation->forceFill([
                    'status' => $invStatus,
                    'entry_indicators_json' => $entrySnap,
                    'exit_indicators_json' => $exitSnap,
                    'entry_regime' => $newRegime,
                    'exit_regime' => $exitSnap['regime'] ?? 'UNKNOWN',
                    'primary_classification' => $primaryClassification,
                    'decision_quality_category' => $decisionQualityCategory,
                    'bayesian_posterior_prob' => $bayesianProb,
                    'math_evidence_json' => $mathEvidence,
                    'confidence_score' => $confidenceScore,
                    'reassessed_at' => \Carbon\Carbon::now('UTC'),
                ])->save();

                $report = $investigation->errorReport;
                if ($report === null) {
                    $report = TradeErrorReport::query()->where('trade_id', $trade->id)->first();
                }

                if ($report !== null) {
                    $this->memoryService->recordTradeMemory($trade, $investigation->fresh(), $report);
                }
            });

            $updated++;
        }

        foreach ($byMode as $mode => $modeStats) {
            $byMode[$mode]['unique_memory_keys'] = count($modeStats['memory_keys']);
            unset($byMode[$mode]['memory_keys']);
        }

        $memoriesAfter = $dryRun
            ? max($memoriesBefore, count($simulatedMemoryBuckets))
            : \App\Models\LearningMemory::query()->count();

        return [
            'dry_run' => $dryRun,
            'scanned_investigations' => $investigations->count(),
            'eligible_for_backfill' => $eligible,
            'updated_investigations' => $updated,
            'uninvestigated_trades_found' => $uninvestigatedCount,
            'memories_before_count' => $memoriesBefore,
            'memories_after_count' => $memoriesAfter,
            'by_mode' => $byMode,
            'items' => $items,
        ];
    }

    /**
     * Compute mathematical and statistical diagnostics strictly from point-in-time historical data.
     *
     * @param  array<string, mixed>  $entrySnap
     * @param  array<string, mixed>  $exitSnap
     * @param  array<int, array<string, mixed>>  $insightCandidates
     * @return array<string, mixed>
     */
    private function computeDeepMathEvidence(
        PaperTrade $trade,
        array $entrySnap,
        array $exitSnap,
        array $insightCandidates,
        string $outcomeType,
        string $exitCategory,
        bool $hasCalculationError,
        ?float $plannedRr,
        ?float $realizedRr,
        float $slippageEstimate,
    ): array {
        $dataMode = strtoupper((string) ($trade->data_mode ?: ($trade->portfolio?->data_mode ?: 'DEMO')));
        $timeframe = (string) ($entrySnap['timeframe'] ?? ($trade->trading_style === TradingStyle::Intraday ? '15m' : '1d'));
        $entryTimeIst = $this->calendarService->utcToCandleQueryString(
            $this->calendarService->toCanonicalUtc($trade->entered_at ?? $trade->exited_at ?? \Carbon\Carbon::now('UTC'))
        );

        $candlesQuery = \App\Models\MarketCandle::query()
            ->where('instrument_id', $trade->instrument_id)
            ->where('timeframe', $timeframe)
            ->where('candle_time', '<=', $entryTimeIst)
            ->orderByDesc('candle_time')
            ->limit(60);

        if ($dataMode === 'DEMO') {
            $candlesQuery->where('is_demo', true);
        } else {
            $candlesQuery->where('is_demo', false);
        }

        $candles = $candlesQuery->get()->sortBy('candle_time')->values();
        $closes = $candles->pluck('close')->map(fn ($v): float => (float) $v)->values()->all();
        $volumes = $candles->pluck('volume')->map(fn ($v): float => (float) $v)->values()->all();

        $returns = count($closes) >= 2 ? $this->statisticsMath->percentageReturns($closes) : [];
        $latestReturn = count($returns) > 0 ? end($returns) : 0.0;
        $priorReturns = count($returns) > 1 ? array_slice($returns, 0, -1) : $returns;
        $returnAnomaly = count($priorReturns) >= 2
            ? $this->statisticsMath->zScoreAnomaly($priorReturns, $latestReturn)
            : ['z_score' => null, 'is_anomaly' => false, 'mean' => 0.0, 'std_dev' => 0.0];

        $latestVolume = count($volumes) > 0 ? end($volumes) : 0.0;
        $priorVolumes = count($volumes) > 1 ? array_slice($volumes, 0, -1) : $volumes;
        $volumeAnomaly = count($priorVolumes) >= 2
            ? $this->statisticsMath->zScoreAnomaly($priorVolumes, $latestVolume)
            : ['z_score' => null, 'is_anomaly' => false, 'mean' => 0.0, 'std_dev' => 0.0];

        $trendWindow = array_slice($closes, -20);
        $trend = count($trendWindow) >= 3
            ? $this->statisticsMath->linearRegressionTrend($trendWindow)
            : ['slope' => 0.0, 'intercept' => 0.0, 'r_squared' => 0.0];

        $priorTrades = PaperTrade::query()
            ->where('portfolio_id', $trade->portfolio_id)
            ->where('data_mode', $dataMode)
            ->where('id', '<', $trade->id)
            ->when($trade->strategy_id !== null, fn ($q) => $q->where('strategy_id', $trade->strategy_id))
            ->orderBy('id')
            ->get();

        $priorPnls = $priorTrades->pluck('net_pnl')->map(fn ($v): float => (float) $v)->values()->all();
        $wins = count(array_filter($priorPnls, fn (float $v): bool => $v > 0.0));
        $losses = count(array_filter($priorPnls, fn (float $v): bool => $v <= 0.0));

        $currentWin = (float) $trade->net_pnl > 0.0 ? 1 : 0;
        $bayes = $this->statisticsMath->bayesianBetaPosterior(2.0, 2.0, $wins + $currentWin, $losses + (1 - $currentWin));
        $wilson = $this->statisticsMath->wilsonConfidenceInterval($wins + $currentWin, count($priorPnls) + 1);
        $pnlDistribution = $this->statisticsMath->meanConfidenceInterval(array_merge($priorPnls, [(float) $trade->net_pnl]));

        $entryRegime = (string) ($entrySnap['regime'] ?? 'UNKNOWN');
        $regimeInv = TradeInvestigation::query()
            ->where('portfolio_id', $trade->portfolio_id)
            ->where('trade_id', '<', $trade->id)
            ->where('entry_regime', $entryRegime)
            ->with('trade:id,net_pnl,data_mode')
            ->get()
            ->filter(fn (TradeInvestigation $inv): bool => strtoupper((string) ($inv->trade?->data_mode ?: $dataMode)) === $dataMode);

        $regimeTotal = $regimeInv->count();
        $regimeWins = $regimeInv->filter(fn (TradeInvestigation $inv): bool => (float) ($inv->trade?->net_pnl ?? 0.0) > 0.0)->count();
        $conditionalWinProb = $regimeTotal > 0 ? round($regimeWins / $regimeTotal, 4) : null;

        $entryPrice = max(0.01, (float) $trade->entry_price);
        $atr = (float) ($entrySnap['atr14'] ?? 0.0);
        $atrPct = $atr > 0.0 ? round(($atr / $entryPrice) * 100.0, 4) : null;
        $chargesPct = round((((float) $trade->total_charges + $slippageEstimate) / max(1.0, $entryPrice * max(1, (int) $trade->quantity))) * 100.0, 4);

        return [
            'data_mode' => $dataMode,
            'timeframe' => $timeframe,
            'candles_evaluated' => count($closes),
            'entry_return_anomaly' => $returnAnomaly,
            'entry_volume_anomaly' => $volumeAnomaly,
            'price_trend_20bar' => $trend,
            'atr_percent' => $atrPct,
            'cost_drag_percent' => $chargesPct,
            'bayesian_posterior' => $bayes,
            'win_rate_wilson_95ci' => $wilson,
            'net_pnl_95ci' => $pnlDistribution,
            'conditional_win_prob_in_regime' => $conditionalWinProb,
            'regime_sample_size' => $regimeTotal,
            'planned_rr' => $plannedRr,
            'realized_rr' => $realizedRr,
            'outcome_type' => $outcomeType,
            'exit_category' => $exitCategory,
            'has_calculation_error' => $hasCalculationError,
            'is_system_tick_bug' => $this->detectHistoricalTickContamination($trade),
            'insight_codes' => array_values(array_unique(array_column($insightCandidates, 'category_code'))),
        ];
    }

    private function detectHistoricalTickContamination(PaperTrade $trade): bool
    {
        if ($trade->historical_tick_status === 'SYSTEM_TICK_BUG_AFFECTED') {
            return true;
        }

        $instrument = $trade->instrument;
        if ($instrument !== null && $instrument->tick_size !== null && (float) $instrument->tick_size >= 1.0) {
            return true;
        }

        $mode = strtoupper((string) ($trade->data_mode ?: ($trade->portfolio?->data_mode ?: 'DEMO')));
        $entry = (float) $trade->entry_price;
        $exit = (float) $trade->exit_price;
        $bothIntegerPrices = abs($entry - round($entry)) < 1e-6 && abs($exit - round($exit)) < 1e-6;

        return $mode === 'LIVE_MARKET_PAPER'
            && strtolower((string) $trade->data_source) === 'demo_simulated'
            && $bothIntegerPrices
            && $instrument !== null
            && (float) ($instrument->tick_size ?? 0.05) < 1.0;
    }

    /**
     * Classify the trade outcome into one of the eight structured decision quality categories.
     *
     * @param  array<string, mixed>  $entrySnap
     * @param  array<string, mixed>  $exitSnap
     * @param  array<int, array<string, mixed>>  $insightCandidates
     * @param  array<string, mixed>  $mathEvidence
     */
    private function classifyDecisionQuality(
        PaperTrade $trade,
        array $entrySnap,
        array $exitSnap,
        array $insightCandidates,
        string $outcomeType,
        string $exitCategory,
        bool $hasCalculationError,
        string $primaryClassification,
        ?float $plannedRr,
        ?float $realizedRr,
        array $mathEvidence,
    ): string {
        $codes = array_column($insightCandidates, 'category_code');

        if (
            $hasCalculationError
            || (bool) ($mathEvidence['is_system_tick_bug'] ?? false)
            || in_array('CALCULATION_DISCREPANCY', $codes, true)
            || in_array('EXECUTION_TICK_SIZE_ERROR', $codes, true)
            || ($entrySnap['is_stale'] ?? false)
            || ($exitSnap['is_stale'] ?? false)
        ) {
            return 'DATA_OR_EXECUTION_ERROR';
        }

        if (($entrySnap['insufficient'] ?? false) && ($exitSnap['insufficient'] ?? false)) {
            return 'UNKNOWN';
        }

        if ($outcomeType === 'WIN' || (float) $trade->net_pnl > 0.0) {
            return 'SUCCESSFUL_REPEATABLE';
        }

        if ($primaryClassification === 'INSUFFICIENT_DATA' && empty($codes)) {
            return 'UNKNOWN';
        }

        if (in_array('FALSE_BREAKOUT', $codes, true)) {
            return 'FALSE_BREAKOUT';
        }

        if (
            in_array('REGIME_MISMATCH', $codes, true)
            || in_array('CHOPPY_MARKET_ENTRY', $codes, true)
            || in_array('SIDEWAYS_MARKET_ENTRY', $codes, true)
        ) {
            return 'REGIME_MISMATCH';
        }

        $isReturnAnomaly = (bool) ($mathEvidence['entry_return_anomaly']['is_anomaly'] ?? false);
        if (
            in_array('POOR_RISK_REWARD', $codes, true)
            || in_array('POOR_ENTRY_RISK_REWARD', $codes, true)
            || in_array('ADVERSE_SIGNAL_EXIT', $codes, true)
            || in_array('INCORRECT_ENTRY_TIMING', $codes, true)
            || $isReturnAnomaly
            || ($plannedRr !== null && $plannedRr < 1.2)
        ) {
            return 'TIMING_ERROR';
        }

        if (
            in_array('FEE_AND_SLIPPAGE_EROSION', $codes, true)
            || (($mathEvidence['bayesian_posterior']['effective_n'] ?? 0) >= 12 && (float) ($mathEvidence['bayesian_posterior']['posterior_mean'] ?? 0.5) < 0.35)
        ) {
            return 'INCORRECT_DECISION';
        }

        if (in_array($exitCategory, ['STOP_LOSS', 'STRATEGY', 'STRATEGY_EXIT', 'SQUARE_OFF', 'EOD_SQUARE_OFF', 'INTRADAY_SQUARE_OFF'], true)) {
            return 'NORMAL_MARKET_LOSS';
        }

        return 'UNKNOWN';
    }
}
