<?php

namespace App\Services\Learning;

use App\Enums\TradingStyle;
use App\Models\Instrument;
use App\Models\PaperPortfolio;
use App\Models\TradingStrategy;
use App\Models\UserStrategySetting;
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
    ): array {
        $strategies = TradingStrategy::query()
            ->where('is_active', true)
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

        $evaluations = [];
        $best = null;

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
            $memory = $this->memoryService->queryContextMemory($portfolio, $effectiveStrategy, $instrument, $regime);

            $ev = (float) ($forecast['expected_value_amount'] ?? 0.0);
            $conf = (float) ($forecast['calibrated_confidence'] ?? 0.0);
            $unc = (float) ($forecast['uncertainty_score'] ?? 1.0);
            $vol = (float) ($forecast['realized_volatility_pct'] ?? 0.0);
            $slPrice = isset($signal['stop_loss_price']) ? (float) $signal['stop_loss_price'] : (float) ($forecast['stop_loss_price'] ?? 0.0);
            $tgtPrice = isset($signal['target_price']) ? (float) $signal['target_price'] : (float) ($forecast['target_price'] ?? 0.0);
            $entryPrice = (float) ($signal['entry_price'] ?? $forecast['entry_reference_price'] ?? 0.0);
            $rr = ($entryPrice - $slPrice) > 0.0 ? round(($tgtPrice - $entryPrice) / ($entryPrice - $slPrice), 2) : 0.0;

            $rejectReasons = [];
            if (($forecast['insufficient_data'] ?? true) === true) {
                $rejectReasons[] = 'INSUFFICIENT_DATA';
            }
            if (($signal['action'] ?? 'HOLD') !== 'BUY') {
                $rejectReasons[] = 'NO_BUY_SIGNAL';
            }
            if ($rr > 0.0 && $rr < 1.5) {
                $rejectReasons[] = 'LOW_RISK_REWARD';
            }
            if ($ev <= $minEv) {
                $rejectReasons[] = 'NEGATIVE_OR_LOW_EV';
            }
            if ($unc > $maxUncertainty) {
                $rejectReasons[] = 'HIGH_UNCERTAINTY';
            }
            if ($conf < $minConfidence) {
                $rejectReasons[] = 'LOW_CONFIDENCE';
            }
            if (($memory['sample_size'] ?? 0) >= $minDecisionSample && (float) $memory['expectancy'] < 0.0 && (float) $memory['ci_high'] < 0.45) {
                $rejectReasons[] = 'NEGATIVE_MEMORY_EDGE';
            }

            $score = round(
                ($ev * 3.0)
                + (($conf - 0.5) * 20.0)
                + ((float) $memory['expectancy'] * 1.5)
                + (min(3.5, $rr) * 2.0)
                - ($unc * 10.0)
                - ($vol * 0.5),
                4
            );

            $evalItem = [
                'strategy_id' => $strategy->id,
                'strategy_code' => $strategy->code,
                'signal_action' => $signal['action'] ?? 'HOLD',
                'eligible' => $rejectReasons === [],
                'rejection_reasons' => $rejectReasons,
                'score' => $score,
                'expected_value' => $ev,
                'calibrated_confidence' => $conf,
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

        if ($best === null) {
            return [
                'selected_strategy_id' => null,
                'selected_strategy_code' => null,
                'decision' => 'HOLD',
                'reason' => sprintf('No approved strategy met EV (>₹%.2f), confidence (>=%.0f%%), R:R (>=1.5), and memory criteria on %s (%s).', $minEv, $minConfidence * 100.0, $instrument->symbol, $timeframe),
                'evaluations' => $evaluations,
            ];
        }

        return [
            'selected_strategy_id' => $best['strategy_id'],
            'selected_strategy_code' => $best['strategy_code'],
            'decision' => 'BUY',
            'reason' => sprintf('Selected %s on %s (%s): score %.2f, EV ₹%.2f, confidence %.1f%%, R:R %.2f.', $best['strategy_code'], $instrument->symbol, $timeframe, $best['score'], $best['expected_value'], $best['calibrated_confidence'] * 100.0, $best['risk_reward_ratio']),
            'selected' => $best,
            'evaluations' => $evaluations,
        ];
    }
}
