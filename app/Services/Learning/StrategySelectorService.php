<?php

namespace App\Services\Learning;

use App\Enums\OrderSide;
use App\Enums\OrderStatus;
use App\Enums\PositionStatus;
use App\Enums\TradingStyle;
use App\Models\Instrument;
use App\Models\PaperOrder;
use App\Models\PaperPortfolio;
use App\Models\PaperPosition;
use App\Models\TradingStrategy;
use App\Models\UserStrategySetting;
use App\Services\Intelligence\MarketIntelligenceService;
use App\Services\Strategy\StrategySignalEvaluator;
use Carbon\Carbon;
use Throwable;

/**
 * Evaluates and ranks eligible approved strategies against market conditions, permanent learning memory,
 * post-cost Expected Value, confidence, and volatility, defaulting cleanly to HOLD when none qualify.
 */
class StrategySelectorService
{
    public function __construct(
        private readonly StrategySignalEvaluator $signalEvaluator,
        private readonly MarketPredictionService $predictionService,
        private readonly LearningMemoryService $memoryService,
        private readonly AdaptiveDecisionService $adaptiveDecisionService,
    ) {}

    /**
     * Evaluate all approved strategies for the given portfolio, instrument, and timeframe,
     * selecting the highest risk-adjusted candidate or returning HOLD/NO_TRADE when unsuitable.
     *
     * @param  array<int, array<string, mixed>>  $candles
     * @return array<string, mixed>
     */
    public function selectBestStrategy(
        PaperPortfolio $portfolio,
        Instrument $instrument,
        string $timeframe,
        array $candles,
        ?Carbon $asOf = null,
        ?bool $enforcePredictiveFilter = null,
    ): array {
        $strategies = TradingStrategy::query()
            ->where('status', 'ACTIVE')
            ->where('is_experimental', false)
            ->orderBy('id')
            ->get();

        $userSettings = UserStrategySetting::query()
            ->where('user_id', $portfolio->user_id)
            ->get()
            ->keyBy('strategy_id');

        $minDecisionSample = max(5, (int) config('trading.learning.min_decision_sample', 5));
        $minConfidence = (float) config('trading.learning.predictive.min_confidence', 0.45);
        $maxUncertainty = (float) config('trading.learning.predictive.max_uncertainty', 0.55);
        $minEv = (float) config('trading.learning.predictive.min_ev_after_costs', 0.25);
        $shadowMode = (bool) config('trading.learning.predictive.shadow_mode', true);
        $applyPredictiveFilter = $enforcePredictiveFilter ?? true;

        $hasConflictingExposure = PaperPosition::query()
            ->where('portfolio_id', $portfolio->id)
            ->where('instrument_id', $instrument->id)
            ->where('status', PositionStatus::Open->value)
            ->exists()
            || PaperOrder::query()
                ->where('portfolio_id', $portfolio->id)
                ->where('instrument_id', $instrument->id)
                ->where('side', OrderSide::Buy->value)
                ->whereIn('status', [OrderStatus::Pending->value, OrderStatus::Open->value])
                ->exists();

        $evaluations = [];
        $best = null;
        $buySignalsCount = 0;
        $sellSignalsCount = 0;

        foreach ($strategies as $strategy) {
            /** @var UserStrategySetting|null $setting */
            $setting = $userSettings->get($strategy->id);
            $isAutoEnabled = $setting !== null ? (bool) $setting->is_auto_enabled : (bool) $strategy->is_auto_enabled;
            if (! $isAutoEnabled) {
                continue;
            }

            if ($setting !== null && is_array($setting->allowed_timeframes) && $setting->allowed_timeframes !== [] && ! in_array($timeframe, $setting->allowed_timeframes, true)) {
                continue;
            }

            if ($setting !== null && is_array($setting->allowed_instrument_ids) && $setting->allowed_instrument_ids !== []) {
                $allowedIds = array_map('intval', $setting->allowed_instrument_ids);
                if (! in_array((int) $instrument->id, $allowedIds, true)) {
                    continue;
                }
            }

            $effectiveStrategy = clone $strategy;
            $effectiveStrategy->id = $strategy->id;
            if ($setting !== null && is_array($setting->custom_parameters) && $setting->custom_parameters !== []) {
                $effectiveStrategy->parameters = $setting->custom_parameters;
            }
            if ($setting !== null && $setting->preferred_trading_style !== null) {
                $parsedStyle = TradingStyle::tryFrom((string) $setting->preferred_trading_style);
                if ($parsedStyle !== null) {
                    $effectiveStrategy->trading_style = $parsedStyle;
                }
            }

            try {
                $signal = $this->signalEvaluator->evaluate($effectiveStrategy, $candles, null, $timeframe);
            } catch (Throwable) {
                continue;
            }

            $forecast = $this->predictionService->predictForInstrument(
                instrument: $instrument,
                timeframe: $timeframe,
                portfolio: $portfolio,
                strategy: $effectiveStrategy,
                candlesOverride: $candles,
                stopLossPrice: isset($signal['stop_loss_price']) ? (float) $signal['stop_loss_price'] : null,
                targetPrice: isset($signal['target_price']) ? (float) $signal['target_price'] : null,
                horizonCode: $timeframe === '1d' ? '1d' : '15m',
                asOf: $asOf,
            );

            $regime = (string) ($forecast['market_regime'] ?? 'NORMAL');
            $memory = $this->memoryService->queryContextMemory($portfolio, $effectiveStrategy, $instrument, $regime, $timeframe);
            $adaptive = $this->adaptiveDecisionService->evaluateDecisionContext(
                portfolio: $portfolio,
                strategy: $effectiveStrategy,
                instrument: $instrument,
                timeframe: $timeframe,
                candles: $candles,
                signal: $signal,
            );

            $action = (string) ($signal['action'] ?? 'HOLD');
            if ($action === 'BUY') {
                $buySignalsCount++;
            } elseif ($action === 'SELL') {
                $sellSignalsCount++;
            }

            $ev = (float) ($forecast['expected_value_amount'] ?? 0.0);
            $conf = (float) ($forecast['calibrated_confidence'] ?? 0.0);
            $unc = (float) ($forecast['uncertainty_score'] ?? 1.0);
            $vol = (float) ($forecast['realized_volatility_pct'] ?? 0.0);
            $slPrice = isset($signal['stop_loss_price']) ? (float) $signal['stop_loss_price'] : (float) ($forecast['stop_loss_price'] ?? 0.0);
            $tgtPrice = isset($signal['target_price']) ? (float) $signal['target_price'] : (float) ($forecast['target_price'] ?? 0.0);
            $entryPrice = (float) ($signal['entry_price'] ?? $forecast['entry_reference_price'] ?? 0.0);
            $rr = ($entryPrice - $slPrice) > 0.0 ? round(($tgtPrice - $entryPrice) / ($entryPrice - $slPrice), 2) : 0.0;

            $rejectReasons = [];
            $shadowRejectReasons = [];
            if ($hasConflictingExposure) {
                $rejectReasons[] = 'CONFLICTING_OR_OPEN_EXPOSURE';
            }
            if ($action !== 'BUY') {
                $rejectReasons[] = 'NO_BUY_SIGNAL';
            }
            $codeUpper = strtoupper((string) $strategy->code);
            $regimeFitBonus = 0.0;
            $regimeSuitability = 'NEUTRAL';
            if ($regime === 'CHOPPY_LOW_ADX') {
                if (str_contains($codeUpper, 'RSI') || str_contains($codeUpper, 'MEAN') || str_contains($codeUpper, 'REVERSION')) {
                    $regimeFitBonus = 1.5;
                    $regimeSuitability = 'SUITABLE';
                } elseif (str_contains($codeUpper, 'BREAKOUT') || str_contains($codeUpper, 'EMA')) {
                    $regimeFitBonus = -2.5;
                    $regimeSuitability = 'MISMATCH';
                }
            } elseif ($regime === 'STRONG_TREND') {
                if (str_contains($codeUpper, 'EMA') || str_contains($codeUpper, 'BREAKOUT') || str_contains($codeUpper, 'MOMENTUM')) {
                    $regimeFitBonus = 2.0;
                    $regimeSuitability = 'SUITABLE';
                }
            } elseif ($regime === 'PULLBACK_DOWNTREND') {
                if (str_contains($codeUpper, 'BREAKOUT')) {
                    $regimeFitBonus = -3.0;
                    $regimeSuitability = 'MISMATCH';
                } elseif (str_contains($codeUpper, 'RSI') || str_contains($codeUpper, 'PULLBACK')) {
                    $regimeFitBonus = 1.0;
                    $regimeSuitability = 'SUITABLE';
                }
            }

            if ($regimeSuitability === 'MISMATCH' && ($memory['sample_size'] ?? 0) >= $minDecisionSample && (float) ($memory['expectancy'] ?? 0.0) <= 0.0) {
                $rejectReasons[] = 'REGIME_STRATEGY_MISMATCH';
            }
            if ($rr > 0.0 && $rr < 1.5) {
                $rejectReasons[] = 'LOW_RISK_REWARD';
            }
            if (! ($adaptive['allow_buy'] ?? true)) {
                $rejectReasons[] = (string) ($adaptive['rejection_code'] ?? 'LOW_LEARNING_CONFIDENCE');
            }
            if (($memory['sample_size'] ?? 0) >= $minDecisionSample && (float) $memory['expectancy'] < 0.0 && (float) $memory['ci_high'] < 0.45) {
                $rejectReasons[] = 'NEGATIVE_MEMORY_EDGE';
            }

            if (($forecast['insufficient_data'] ?? true) === true) {
                $shadowRejectReasons[] = (string) ($forecast['rejection_code'] ?? 'INSUFFICIENT_DATA');
            }
            if ($ev <= $minEv) {
                $shadowRejectReasons[] = 'NEGATIVE_OR_LOW_EV';
            }
            if ($unc > $maxUncertainty) {
                $shadowRejectReasons[] = 'HIGH_UNCERTAINTY';
            }
            if ($conf < $minConfidence) {
                $shadowRejectReasons[] = 'LOW_CONFIDENCE';
            }
            if ($applyPredictiveFilter) {
                $rejectReasons = array_values(array_unique(array_merge($rejectReasons, $shadowRejectReasons)));
            }

            $score = round(
                ($ev * 3.0)
                + (($conf - 0.5) * 20.0)
                + (((float) $adaptive['calibrated_confidence'] - 0.5) * 10.0)
                + ((float) $memory['expectancy'] * 1.5)
                + (min(3.5, $rr) * 2.0)
                + $regimeFitBonus
                - ($unc * 10.0)
                - ($vol * 0.5),
                4
            );

            $evalItem = [
                'strategy_id' => $strategy->id,
                'strategy_code' => $strategy->code,
                'signal_action' => $action,
                'eligible' => $rejectReasons === [],
                'rejection_reasons' => $rejectReasons,
                'shadow_predictive_reasons' => $shadowRejectReasons,
                'shadow_mode' => $shadowMode,
                'market_regime' => $regime,
                'regime_suitability' => $regimeSuitability,
                'learning_scope' => $memory['matched_scope'] ?? 'NONE',
                'score' => $score,
                'expected_value' => $ev,
                'calibrated_confidence' => $conf,
                'adaptive_confidence' => (float) $adaptive['calibrated_confidence'],
                'uncertainty_score' => $unc,
                'risk_reward_ratio' => $rr,
                'memory_samples' => (int) ($memory['sample_size'] ?? 0),
                'memory_expectancy' => (float) ($memory['expectancy'] ?? 0.0),
                'forecast' => $forecast,
            ];
            $evaluations[] = $evalItem;

            if ($rejectReasons === [] && ($best === null || $score > $best['score'])) {
                $best = $evalItem;
            }
        }

        $hasConflictingSignals = $buySignalsCount > 0 && $sellSignalsCount > 0;
        if ($best === null) {
            return [
                'selected_strategy_id' => null,
                'selected_strategy_code' => null,
                'decision' => 'HOLD',
                'shadow_mode' => $shadowMode,
                'has_conflicting_signals' => $hasConflictingSignals,
                'reason' => sprintf(
                    'No approved strategy qualified on %s (%s) [shadow=%s]: evaluated %d strategy(s).',
                    $instrument->symbol,
                    $timeframe,
                    $shadowMode ? 'true' : 'false',
                    count($evaluations)
                ),
                'evaluations' => $evaluations,
            ];
        }

        return [
            'selected_strategy_id' => $best['strategy_id'],
            'selected_strategy_code' => $best['strategy_code'],
            'decision' => 'BUY',
            'shadow_mode' => $shadowMode,
            'has_conflicting_signals' => $hasConflictingSignals,
            'reason' => sprintf('Selected %s on %s (%s): score %.2f, EV ₹%.2f, confidence %.1f%%, R:R %.2f.', $best['strategy_code'], $instrument->symbol, $timeframe, $best['score'], $best['expected_value'], $best['calibrated_confidence'] * 100.0, $best['risk_reward_ratio']),
            'selected' => $best,
            'evaluations' => $evaluations,
        ];
    }
}
