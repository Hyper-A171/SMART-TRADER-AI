<?php

namespace App\Services\Learning;

use App\Enums\TradingStyle;
use App\Models\LearningAlert;
use App\Models\LearningExperiment;
use App\Models\MarketCandle;
use App\Models\PaperTrade;
use App\Models\TradeErrorReport;
use App\Services\Math\PerformanceMathService;
use App\Services\Math\TechnicalIndicatorService;
use Carbon\Carbon;
use InvalidArgumentException;

/**
 * Investigates every completed trade (winning and losing), detects calculation or signal issues,
 * diagnoses repeated market conditions, and proposes unpromoted learning experiments.
 */
class PostTradeInvestigationService
{
    public function __construct(
        private readonly PerformanceMathService $performanceMath,
        private readonly TechnicalIndicatorService $indicatorService,
    ) {}

    /**
     * Investigate a completed paper trade and generate a root-cause report + actionable alerts.
     */
    public function investigate(PaperTrade $trade): TradeErrorReport
    {
        $existing = TradeErrorReport::query()->where('trade_id', $trade->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        $trade->loadMissing(['instrument', 'portfolio', 'strategy']);
        $now = Carbon::now();

        $entry = (float) $trade->entry_price;
        $exit = (float) $trade->exit_price;
        $qty = (int) $trade->quantity;
        $grossPnl = (float) $trade->gross_pnl;
        $charges = (float) $trade->total_charges;
        $netPnl = (float) $trade->net_pnl;
        $actualReturnPct = (float) $trade->return_pct;

        $predictedReturnPct = null;
        if ($trade->target_price !== null && $entry > 0.0) {
            $predictedReturnPct = round((((float) $trade->target_price - $entry) / $entry) * 100.0, 4);
        }

        // 1. Calculation verification check.
        $expectedGross = ($exit - $entry) * $qty;
        $expectedNet = $grossPnl - $charges;
        $calcDiff = max(abs($grossPnl - $expectedGross), abs($netPnl - $expectedNet));
        $hasCalculationError = $calcDiff > 0.05;

        // 2. Risk/Reward entry audit.
        $plannedRr = null;
        if ($trade->stop_loss_price !== null && $trade->target_price !== null) {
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

        // 3. Market regime snapshot from candles up to trade exit.
        $marketConditions = $this->analyzeMarketConditions($trade);

        // 4. Root-cause classification across winning & losing trades.
        $outcomeType = $netPnl > 0.0 ? 'WIN' : ($netPnl < 0.0 ? 'LOSS' : 'BREAKEVEN');
        $findings = [];
        $severity = 'LOW';

        if ($hasCalculationError) {
            $rootCause = 'CALCULATION_DISCREPANCY';
            $severity = 'HIGH';
            $findings[] = sprintf('P&L reconciliation discrepancy of ₹%.4f detected.', $calcDiff);
        } elseif ($netPnl < 0.0) {
            if ($grossPnl > 0.0 && $netPnl < 0.0) {
                $rootCause = 'FEE_AND_SLIPPAGE_EROSION';
                $severity = 'MEDIUM';
                $findings[] = sprintf('Gross profit ₹%.2f turned into net loss ₹%.2f after ₹%.2f charges.', $grossPnl, $netPnl, $charges);
            } elseif ($trade->exit_reason === 'STOP_LOSS') {
                $rootCause = ($marketConditions['regime'] ?? '') === 'CHOPPY_LOW_ADX'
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

        $userId = $trade->portfolio?->user_id;

        // 5. Repeated pattern detection scoped to the user's own reports.
        $priorSameCategoryCount = TradeErrorReport::query()
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->when($trade->strategy_id !== null, fn ($q) => $q->where('strategy_id', $trade->strategy_id))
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

        $summary = sprintf(
            '%s on %s (%s): %s | Net P&L ₹%.2f (%.2f%%) | Regime: %s.',
            $outcomeType,
            $trade->instrument?->symbol ?? 'NSE',
            $trade->trading_style->value,
            $rootCause,
            $netPnl,
            $actualReturnPct,
            $marketConditions['regime'] ?? 'UNKNOWN'
        );

        $report = TradeErrorReport::query()->create([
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
                'has_calculation_error' => $hasCalculationError,
                'repeated_pattern' => $isRepeatedPattern,
                'exit_reason' => $trade->exit_reason,
                'holding_seconds' => $trade->holding_seconds,
            ],
            'market_conditions_json' => $marketConditions,
            'investigated_at' => $now,
        ]);

        $experiment = null;
        if ($isRepeatedPattern && $trade->strategy_id !== null) {
            $experiment = $this->proposeExperimentForPattern($trade, $rootCause, $marketConditions);
        }

        if ($hasCalculationError || $netPnl < 0.0 || $isRepeatedPattern) {
            LearningAlert::query()->create([
                'user_id' => $trade->portfolio?->user_id,
                'strategy_id' => $trade->strategy_id,
                'error_report_id' => $report->id,
                'experiment_id' => $experiment?->id,
                'alert_type' => $hasCalculationError
                    ? 'CALCULATION_ERROR'
                    : ($isRepeatedPattern ? 'REPEATED_PATTERN' : 'TRADE_LOSS_DIAGNOSIS'),
                'severity' => $severity,
                'title' => sprintf('%s: %s (%s)', $outcomeType, $trade->instrument?->symbol ?? 'NSE', $rootCause),
                'message' => implode(' ', $findings),
                'context_json' => [
                    'trade_id' => $trade->id,
                    'net_pnl' => $netPnl,
                    'market_regime' => $marketConditions['regime'] ?? null,
                ],
                'is_read' => false,
            ]);
        }

        return $report;
    }

    /**
     * Propose an unpromoted LearningExperiment candidate when repeated failure conditions occur.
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
            ->where('strategy_id', $strategy->id)
            ->where('status', 'PROPOSED')
            ->exists();

        if ($alreadyProposed) {
            return null;
        }

        $currentParams = $strategy->parameters ?? [];
        $proposedParams = $currentParams;

        if ($rootCause === 'STOP_LOSS_IN_CHOPPY_MARKET' || ($marketConditions['regime'] ?? '') === 'CHOPPY_LOW_ADX') {
            $proposedParams['atr_sl_multiplier'] = round((float) ($currentParams['atr_sl_multiplier'] ?? 1.5) + 0.5, 2);
            $proposedParams['adx_min'] = max(20.0, (float) ($currentParams['adx_min'] ?? 18.0) + 2.0);
        } elseif ($rootCause === 'FEE_AND_SLIPPAGE_EROSION') {
            $proposedParams['reward_ratio'] = round((float) ($currentParams['reward_ratio'] ?? 2.0) + 0.5, 2);
        } else {
            $proposedParams['atr_sl_multiplier'] = round((float) ($currentParams['atr_sl_multiplier'] ?? 1.5) + 0.25, 2);
            $proposedParams['reward_ratio'] = round((float) ($currentParams['reward_ratio'] ?? 2.0) + 0.25, 2);
        }

        return LearningExperiment::query()->create([
            'user_id' => $userId,
            'strategy_id' => $strategy->id,
            'title' => sprintf('Adjust %s parameters after %s', $strategy->code, $rootCause),
            'status' => 'PROPOSED',
            'hypothesis' => sprintf(
                'Repeated %s losses observed under %s regime. Adjusting parameters should improve unseen out-of-sample Expectancy & Profit Factor.',
                $rootCause,
                $marketConditions['regime'] ?? 'current'
            ),
            'proposed_changes_json' => [
                'root_cause' => $rootCause,
                'baseline_parameters' => $currentParams,
                'candidate_parameters' => $proposedParams,
            ],
            'passed_unseen_validation' => false,
            'requires_manual_approval' => true,
        ]);
    }

    /**
     * Extract technical market conditions around trade exit from stored candles.
     *
     * @return array<string, mixed>
     */
    private function analyzeMarketConditions(PaperTrade $trade): array
    {
        $timeframe = $trade->trading_style === TradingStyle::Intraday ? '15m' : '1d';

        $candles = MarketCandle::query()
            ->where('instrument_id', $trade->instrument_id)
            ->where('timeframe', $timeframe)
            ->where('candle_time', '<=', $trade->exited_at)
            ->orderByDesc('candle_time')
            ->limit(60)
            ->get()
            ->reverse()
            ->values();

        if ($candles->count() < 20) {
            return [
                'timeframe' => $timeframe,
                'candles_analyzed' => $candles->count(),
                'regime' => 'INSUFFICIENT_HISTORY',
            ];
        }

        $candleArray = $candles->map(fn ($c): array => [
            'candle_time' => $c->candle_time->format('Y-m-d H:i:s'),
            'high' => (float) $c->high,
            'low' => (float) $c->low,
            'close' => (float) $c->close,
            'volume' => (int) $c->volume,
        ])->values()->all();

        $closes = array_column($candleArray, 'close');
        $volumes = array_column($candleArray, 'volume');
        $lastIdx = count($candleArray) - 1;

        $rsi = $this->indicatorService->rsi($closes, 14)[$lastIdx] ?? null;
        $atr = $this->indicatorService->atr($candleArray, 14)[$lastIdx] ?? null;
        $adx = count($candleArray) >= 28 ? ($this->indicatorService->adx($candleArray, 14)['adx'][$lastIdx] ?? null) : null;
        $rvol = count($candleArray) >= 21 ? ($this->indicatorService->relativeVolume($volumes, 20)[$lastIdx] ?? null) : null;

        $regime = 'NORMAL';
        if ($adx !== null && $adx < 18.0) {
            $regime = 'CHOPPY_LOW_ADX';
        } elseif ($rsi !== null && $rsi >= 70.0) {
            $regime = 'OVERBOUGHT_RSI';
        } elseif ($rsi !== null && $rsi <= 30.0) {
            $regime = 'OVERSOLD_RSI';
        } elseif ($atr !== null && $closes[$lastIdx] > 0.0 && (($atr / $closes[$lastIdx]) * 100.0) >= 2.5) {
            $regime = 'HIGH_VOLATILITY';
        }

        return [
            'timeframe' => $timeframe,
            'candles_analyzed' => count($candleArray),
            'rsi_14' => $rsi,
            'atr_14' => $atr,
            'adx_14' => $adx,
            'rvol_20' => $rvol,
            'regime' => $regime,
        ];
    }
}
