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
use App\Services\Strategy\StrategySignalEvaluator;
use Carbon\Carbon;
use InvalidArgumentException;

/**
 * Investigates every completed trade (winning and losing), detects calculation or signal issues,
 * diagnoses repeated market conditions, and proposes strategy-valid unpromoted rule experiments.
 */
class PostTradeInvestigationService
{
    public function __construct(
        private readonly PerformanceMathService $performanceMath,
        private readonly TechnicalIndicatorService $indicatorService,
        private readonly StrategySignalEvaluator $signalEvaluator,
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
                'is_strategy_defect' => $hasCalculationError || $isRepeatedPattern,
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

        // Strict validation check ensuring candidate parameters conform to the strategy schema.
        $validatedCandidate = $this->signalEvaluator->validateParametersForCode((string) $strategy->code, $proposedParams);

        return LearningExperiment::query()->create([
            'user_id' => $userId,
            'strategy_id' => $strategy->id,
            'title' => sprintf('Rule-tuning candidate for %s (%s)', $strategy->code, $rootCause),
            'status' => 'PROPOSED',
            'hypothesis' => sprintf(
                'Repeated %s losses observed under %s regime. Deterministic rule-parameter adjustments should improve out-of-sample Net P&L, Expectancy, and Profit Factor (not an ML model).',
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
