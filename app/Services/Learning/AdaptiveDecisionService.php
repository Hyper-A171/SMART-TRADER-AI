<?php

namespace App\Services\Learning;

use App\Models\Instrument;
use App\Models\PaperPortfolio;
use App\Models\TradingStrategy;
use App\Services\Math\StatisticsMathService;

/**
 * Evaluates live/automated signals against permanent mode-isolated learning memory,
 * current market regime, and Bayesian calibrated confidence before risk sizing executes.
 */
class AdaptiveDecisionService
{
    public function __construct(
        private readonly LearningMemoryService $memoryService,
        private readonly StatisticsMathService $statisticsMath,
    ) {}

    /**
     * Evaluate signal context, compute calibrated Bayesian confidence, and determine
     * whether strong negative statistical evidence warrants downgrading BUY to HOLD.
     *
     * @param  array<int, array<string, mixed>>  $candles
     * @param  array<string, mixed>  $signal
     * @return array<string, mixed>
     */
    public function evaluateDecisionContext(
        PaperPortfolio $portfolio,
        TradingStrategy $strategy,
        Instrument $instrument,
        string $timeframe,
        array $candles,
        array $signal,
        ?string $strategyVersion = null,
    ): array {
        $resolvedVersion = (string) ($strategyVersion ?: 'v1.0.0-base');
        $action = strtoupper((string) ($signal['action'] ?? 'HOLD'));
        $indicators = is_array($signal['indicators'] ?? null) ? $signal['indicators'] : [];
        $regime = $this->detectRegime($indicators, $candles);
        $technicalScore = $this->computeTechnicalAlignmentScore($signal, $indicators, $regime);

        $dataMode = strtoupper((string) ($portfolio->data_mode ?: 'DEMO'));
        $contextMem = $this->memoryService->queryContextMemory($portfolio, $strategy, $instrument, $regime, $timeframe);

        $sampleSize = (int) $contextMem['sample_size'];
        $wins = (int) $contextMem['win_count'];
        $losses = (int) $contextMem['loss_count'];
        $avgExpectancy = (float) $contextMem['expectancy'];
        $posteriorMean = (float) $contextMem['posterior_win_prob'];

        $bayes = $this->statisticsMath->bayesianBetaPosterior(2.0, 2.0, $wins, $losses);
        $wilson = $this->statisticsMath->wilsonConfidenceInterval($wins, max(1, $sampleSize));

        $calibratedConfidence = $sampleSize > 0
            ? round(max(0.05, min(0.98, ($posteriorMean * 0.55) + ($technicalScore * 0.45))), 4)
            : $technicalScore;

        $minDecisionSample = max(5, (int) config('trading.learning.min_decision_sample', 5));
        $minAdaptiveConfidence = (float) config('trading.learning.min_adaptive_confidence', 0.42);

        $allowBuy = true;
        $rejectionCode = null;
        $recommendedAction = $action;
        $reason = sprintf(
            'Calibrated Bayesian confidence %.2f%% in %s regime (%d prior memory sample(s), technical score %.2f%%).',
            $calibratedConfidence * 100.0,
            $regime,
            $sampleSize,
            $technicalScore * 100.0
        );

        if ($action === 'BUY' && $sampleSize >= $minDecisionSample) {
            $negativeEdge = $avgExpectancy < 0.0 && $contextMem['ci_high'] < 0.45;
            $repeatedMistakeVeto = ($contextMem['recent_mistake_count'] ?? 0) >= $minDecisionSample && $posteriorMean < 0.35 && $avgExpectancy < 0.0;
            $lowConfidenceOrNegativeEdge = $calibratedConfidence < $minAdaptiveConfidence || $negativeEdge;
            if ($lowConfidenceOrNegativeEdge || $repeatedMistakeVeto) {
                $allowBuy = false;
                $recommendedAction = 'HOLD';
                $rejectionCode = $lowConfidenceOrNegativeEdge ? 'LOW_LEARNING_CONFIDENCE' : 'REPEATED_MISTAKE_VETO';
                $reason = sprintf(
                    'Adaptive engine selected HOLD for %s (%s): calibrated confidence %.2f%% (floor %.2f%%) and negative regime expectancy ₹%.2f across %d mode-isolated trade(s) [%s] in %s.',
                    $instrument->symbol,
                    $timeframe,
                    $calibratedConfidence * 100.0,
                    $minAdaptiveConfidence * 100.0,
                    $avgExpectancy,
                    $sampleSize,
                    (string) ($contextMem['matched_scope'] ?? 'AGGREGATE'),
                    $regime
                );
            }
        }

        return [
            'allow_buy' => $allowBuy,
            'recommended_action' => $recommendedAction,
            'original_signal_action' => $action,
            'rejection_code' => $rejectionCode,
            'reason' => $reason,
            'data_mode' => $dataMode,
            'strategy_version' => $resolvedVersion,
            'regime' => $regime,
            'matched_scope' => $contextMem['matched_scope'] ?? 'NONE',
            'technical_alignment_score' => $technicalScore,
            'calibrated_confidence' => $calibratedConfidence,
            'memory_sample_size' => $sampleSize,
            'memory_wins' => $wins,
            'memory_losses' => $losses,
            'memory_expectancy' => round($avgExpectancy, 4),
            'bayesian_posterior' => $bayes,
            'win_rate_wilson_95ci' => $wilson,
        ];
    }

    /**
     * @param  array<string, mixed>  $indicators
     * @param  array<int, array<string, mixed>>  $candles
     */
    private function detectRegime(array $indicators, array $candles): string
    {
        $adx = isset($indicators['adx']) && is_numeric($indicators['adx'])
            ? (float) $indicators['adx']
            : (isset($indicators['adx14']) && is_numeric($indicators['adx14']) ? (float) $indicators['adx14'] : null);
        $emaFast = isset($indicators['ema_fast']) && is_numeric($indicators['ema_fast'])
            ? (float) $indicators['ema_fast']
            : (isset($indicators['ema20']) && is_numeric($indicators['ema20']) ? (float) $indicators['ema20'] : null);
        $emaSlow = isset($indicators['ema_slow']) && is_numeric($indicators['ema_slow'])
            ? (float) $indicators['ema_slow']
            : (isset($indicators['ema50']) && is_numeric($indicators['ema50']) ? (float) $indicators['ema50'] : null);

        if ($adx !== null && $adx < 18.0) {
            return 'CHOPPY_LOW_ADX';
        }
        if ($adx !== null && $adx >= 25.0 && $emaFast !== null && $emaSlow !== null && $emaFast > $emaSlow) {
            return 'STRONG_TREND';
        }
        if ($emaFast !== null && $emaSlow !== null && $emaFast < $emaSlow) {
            return 'PULLBACK_DOWNTREND';
        }
        if (count($candles) < 20) {
            return 'INSUFFICIENT_HISTORY';
        }

        return 'NORMAL';
    }

    /**
     * Derive a smooth, data-driven confidence score in [0.15, 0.92] from rule margins
     * rather than returning fixed hardcoded constants.
     *
     * @param  array<string, mixed>  $signal
     * @param  array<string, mixed>  $indicators
     */
    private function computeTechnicalAlignmentScore(array $signal, array $indicators, string $regime): float
    {
        $satisfied = is_array($signal['conditions_satisfied'] ?? null) ? count($signal['conditions_satisfied']) : 0;
        $rejected = is_array($signal['conditions_rejected'] ?? null) ? count($signal['conditions_rejected']) : 0;
        $total = max(1, $satisfied + $rejected);
        $satisfactionRatio = $satisfied / $total;

        $base = 0.25 + ($satisfactionRatio * 0.50);

        $adx = isset($indicators['adx']) && is_numeric($indicators['adx']) ? (float) $indicators['adx'] : null;
        if ($adx !== null) {
            $base += $adx >= 25.0 ? 0.08 : ($adx < 18.0 ? -0.07 : 0.0);
        }

        $rvol = isset($indicators['rvol_20']) && is_numeric($indicators['rvol_20']) ? (float) $indicators['rvol_20'] : null;
        if ($rvol !== null && $rvol >= 1.2) {
            $base += min(0.08, ($rvol - 1.0) * 0.04);
        }

        if ($regime === 'CHOPPY_LOW_ADX') {
            $base -= 0.05;
        } elseif ($regime === 'STRONG_TREND') {
            $base += 0.04;
        }

        return round(max(0.15, min(0.92, $base)), 4);
    }
}
