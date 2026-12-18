<?php

namespace App\Services\Learning;

use App\Enums\OrderSide;
use App\Enums\OrderType;
use App\Enums\TradingStyle;
use App\Models\Instrument;
use App\Models\LearningMemory;
use App\Models\MarketCandle;
use App\Models\MarketPrediction;
use App\Models\PaperPortfolio;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\Math\PerformanceMathService;
use App\Services\Math\StatisticsMathService;
use App\Services\Math\TechnicalIndicatorService;
use App\Services\Trading\TransactionChargesService;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Quantitative predictive market intelligence engine estimating calibrated direction,
 * continuation/reversal, breakout/false-breakout, target-before-SL probabilities,
 * volatility, uncertainty, and post-cost Expected Value strictly from historical market data.
 */
class MarketPredictionService
{
    public function __construct(
        private readonly TechnicalIndicatorService $indicatorService,
        private readonly StatisticsMathService $statisticsMath,
        private readonly PerformanceMathService $performanceMath,
        private readonly TransactionChargesService $chargesService,
        private readonly LearningMemoryService $memoryService,
        private readonly ExchangeCalendarService $calendarService,
        private ?PredictiveModelTrainerService $mlTrainer = null,
    ) {}

    private function resolveMlTrainer(): PredictiveModelTrainerService
    {
        return $this->mlTrainer ??= app(PredictiveModelTrainerService::class);
    }

    /**
     * Predict direction, barrier hit probabilities, volatility, uncertainty, and expected trade value
     * strictly from point-in-time historical candles (zero future look-ahead).
     *
     * @param  array<int, array<string, mixed>>|null  $candlesOverride
     * @return array<string, mixed>
     */
    public function predictForInstrument(
        Instrument $instrument,
        string $timeframe = '15m',
        ?PaperPortfolio $portfolio = null,
        ?TradingStrategy $strategy = null,
        ?array $candlesOverride = null,
        ?float $stopLossPrice = null,
        ?float $targetPrice = null,
        string $horizonCode = '15m',
        ?Carbon $asOf = null,
    ): array {
        $dataMode = strtoupper((string) ($portfolio?->data_mode ?: ($instrument->is_demo_data ? 'DEMO' : 'LIVE_MARKET_PAPER')));
        $onlyDemo = $dataMode === 'DEMO';
        $horizonBars = $this->resolveHorizonBars($timeframe, $horizonCode);
        $minCandles = max(25, (int) config('trading.learning.predictive.min_candles', 35));

        $candles = $candlesOverride ?? $this->loadPointInTimeCandles($instrument, $timeframe, $onlyDemo, $asOf, 180);
        if ($candlesOverride !== null) {
            if (! $onlyDemo) {
                $candles = array_values(array_filter($candles, static function (array $candle): bool {
                    return ! array_key_exists('is_completed', $candle) || (bool) $candle['is_completed'] === true;
                }));
            }
            if ($asOf !== null) {
                $cutoffUtc = $this->calendarService->toCanonicalUtc($asOf);
                $cutoff = $this->calendarService->utcToCandleQueryString($cutoffUtc);
                $candles = array_values(array_filter($candles, static function (array $candle) use ($cutoff, $cutoffUtc): bool {
                    $time = $candle['candle_time'] ?? null;
                    if (! is_string($time) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $time) !== 1 || $time > $cutoff) {
                        return false;
                    }
                    if (! empty($candle['candle_end_time'])) {
                        $endUtc = Carbon::parse((string) $candle['candle_end_time'], 'UTC')->utc();

                        return $endUtc->lessThanOrEqualTo($cutoffUtc);
                    }

                    return true;
                }));
            }
        }
        $candleCount = count($candles);

        $tick = null;
        $tickVerifiedAtDate = true;
        if ($candleCount >= $minCandles) {
            try {
                $candleDate = (string) ($candles[$candleCount - 1]['candle_time'] ?? '');
                if ($asOf !== null) {
                    $tickInfo = $instrument->resolveHistoricalBacktestTick($candleDate);
                    $tick = (float) $tickInfo['tick_size'];
                    $tickVerifiedAtDate = (bool) ($tickInfo['verified_at_date'] ?? false);
                } else {
                    $tick = $instrument->executionTickSize($candleDate);
                }
            } catch (\InvalidArgumentException) {
                $tick = null;
            }
        }
        if ($tick === null) {
            $missingTick = $candleCount >= $minCandles;
            return [
                'status' => 'INSUFFICIENT_DATA',
                'insufficient_data' => true,
                'is_tradeable' => false,
                'rejection_code' => $missingTick ? 'UNVERIFIED_TICK' : 'INSUFFICIENT_DATA',
                'data_mode' => $dataMode,
                'timeframe' => $timeframe,
                'horizon_code' => $horizonCode,
                'horizon_bars' => $horizonBars,
                'candles_analyzed' => $candleCount,
                'market_regime' => 'INSUFFICIENT_HISTORY',
                'direction_label' => 'SIDEWAYS',
                'predicted_action' => 'HOLD',
                'entry_reference_price' => $candleCount > 0
                    ? (float) ($candles[$candleCount - 1]['close'] ?? 0.0)
                    : ($asOf === null ? (float) ($instrument->last_price ?? 0.0) : 0.0),
                'stop_loss_price' => $stopLossPrice,
                'target_price' => $targetPrice,
                'prob_bullish' => 0.3333,
                'prob_bearish' => 0.3333,
                'prob_sideways' => 0.3334,
                'prob_trend_continuation' => 0.5000,
                'prob_reversal' => 0.5000,
                'prob_breakout' => 0.2500,
                'prob_false_breakout' => 0.7500,
                'prob_target_before_sl' => 0.0,
                'prob_sl_before_target' => 0.0,
                'prob_timeout_neutral' => 1.0,
                'expected_move_pct' => 0.0,
                'expected_move_std_pct' => 0.0,
                'realized_volatility_pct' => 0.0,
                'expected_win_amount' => 0.0,
                'expected_loss_amount' => 0.0,
                'estimated_trading_costs' => 0.0,
                'expected_value_amount' => 0.0,
                'calibrated_confidence' => 0.0,
                'uncertainty_score' => 1.0,
                'learning_memory_id' => null,
                'features' => [],
                'reasoning' => [$missingTick ? 'No verified tick at forecast time.' : sprintf('Only %d %s candles available; minimum %d required.', $candleCount, $timeframe, $minCandles)],
                'explanation' => $missingTick ? 'Tick size unavailable for this date. HOLD.' : sprintf('Insufficient historical evidence (%d/%d %s candles) for %s; returning HOLD.', $candleCount, $minCandles, $timeframe, $instrument->symbol),
            ];
        }

        $lastIdx = $candleCount - 1;
        $closes = array_map(static fn (array $c): float => (float) $c['close'], $candles);
        $volumes = array_map(static fn (array $c): float => (float) ($c['volume'] ?? 0), $candles);
        $lastClose = max(0.05, $closes[$lastIdx]);
        $lastCandleTime = (string) ($candles[$lastIdx]['candle_time'] ?? Carbon::now('Asia/Kolkata')->format('Y-m-d H:i:s'));

        $ema9 = $this->indicatorService->ema($closes, 9);
        $ema21 = $this->indicatorService->ema($closes, 21);
        $ema50 = count($closes) >= 50 ? $this->indicatorService->ema($closes, 50) : $ema21;
        $rsi14 = $this->indicatorService->rsi($closes, 14);
        $macd = $this->indicatorService->macd($closes);
        $atr14 = $this->indicatorService->atr($candles, 14);
        $adx14 = $this->indicatorService->adx($candles, 14);
        $bb = $this->indicatorService->bollingerBands($closes, 20, 2.0);
        $rvol20 = $this->indicatorService->relativeVolume($volumes, 20);
        $obv = $this->indicatorService->obv($candles);

        $curEma9 = $ema9[$lastIdx] ?? $lastClose;
        $curEma21 = $ema21[$lastIdx] ?? $lastClose;
        $curEma50 = $ema50[$lastIdx] ?? $curEma21;
        $curRsi = $rsi14[$lastIdx] ?? 50.0;
        $curMacdHist = $macd['histogram'][$lastIdx] ?? 0.0;
        $curAtr = max($lastClose * 0.004, (float) ($atr14[$lastIdx] ?? ($lastClose * 0.012)));
        $curAdx = $adx14['adx'][$lastIdx] ?? 18.0;
        $curPlusDi = $adx14['plus_di'][$lastIdx] ?? 15.0;
        $curMinusDi = $adx14['minus_di'][$lastIdx] ?? 15.0;
        $curRvol = $rvol20[$lastIdx] ?? 1.0;

        $regime = $this->classifyRegime($curAdx, $curEma21, $curEma50);

        $barReturns = $this->statisticsMath->percentageReturns(array_slice($closes, -30));
        $barVolPct = count($barReturns) >= 3
            ? max(0.06, $this->statisticsMath->standardDeviation($barReturns, true))
            : max(0.08, ($curAtr / $lastClose) * 45.0);
        $realizedVolPct = round($barVolPct, 4);
        $horizonVolPct = max(0.08, $barVolPct * sqrt((float) $horizonBars));

        $trendWindow = array_slice($closes, -20);
        $trend = count($trendWindow) >= 3
            ? $this->statisticsMath->linearRegressionTrend($trendWindow)
            : ['slope' => 0.0, 'r_squared' => 0.0];
        $slopePct = $lastClose > 0.0 ? ($trend['slope'] / $lastClose) * 100.0 : 0.0;

        $obvSlope = 0.0;
        $obvSlice = array_slice($obv, -10);
        if (count($obvSlice) >= 3 && abs((float) $obvSlice[0]) > 1.0) {
            $obvTrend = $this->statisticsMath->linearRegressionTrend($obvSlice);
            $obvSlope = max(-1.0, min(1.0, $obvTrend['slope'] / max(1.0, abs((float) $obvSlice[0]))));
        }

        // Completely symmetric normalized feature vector around 0 (zero directional bias constant).
        $diTotal = max(15.0, $curPlusDi + $curMinusDi);
        $features = [
            'ema_spread_pct' => (($curEma9 - $curEma21) / $lastClose) * 100.0,
            'ema_spread_atr' => max(-2.5, min(2.5, ($curEma9 - $curEma21) / $curAtr)),
            'trend_slope_pct' => $slopePct,
            'trend_slope_z' => max(-2.5, min(2.5, (($trend['slope'] * sqrt(20.0)) / $curAtr) * max(0.15, (float) $trend['r_squared']))),
            'rsi_centered' => max(-1.5, min(1.5, ($curRsi - 50.0) / 20.0)),
            'di_imbalance' => max(-1.0, min(1.0, ($curPlusDi - $curMinusDi) / $diTotal)),
            'macd_atr_ratio' => $curAtr > 0.0 ? max(-2.0, min(2.0, $curMacdHist / $curAtr)) : 0.0,
            'rvol_excess' => max(-0.5, min(1.5, $curRvol - 1.0)),
            'obv_slope' => $obvSlope,
            'bb_position' => $this->resolveBollingerPosition($lastClose, $bb['lower'][$lastIdx] ?? null, $bb['upper'][$lastIdx] ?? null),
            'anchor_bar' => [
                'candle_time' => $lastCandleTime,
                'open' => (float) ($candles[$lastIdx]['open'] ?? $lastClose),
                'high' => (float) ($candles[$lastIdx]['high'] ?? $lastClose),
                'low' => (float) ($candles[$lastIdx]['low'] ?? $lastClose),
                'close' => $lastClose,
                'volume' => (int) ($candles[$lastIdx]['volume'] ?? 0),
            ],
        ];

        $momentumSign = ($curEma9 > $curEma21 && $curMacdHist >= 0.0)
            ? 1
            : (($curEma9 < $curEma21 && $curMacdHist <= 0.0) ? -1 : 0);

        $effSl = $stopLossPrice ?? round(max(0.05, $lastClose - (1.5 * $curAtr)), 2);
        $effTarget = $targetPrice ?? round($lastClose + (3.0 * $curAtr), 2);
        $effSl = $this->chargesService->alignToTick($effSl, $tick, OrderSide::Sell);
        $effTarget = $this->chargesService->alignToTick($effTarget, $tick, OrderSide::Sell);
        $riskPerShare = max(0.05, $lastClose - $effSl);
        $rewardPerShare = max(0.05, $effTarget - $lastClose);

        $tradeHoldBars = $timeframe === '1d' ? max($horizonBars, 4) : max($horizonBars, 6);

        // Empirical conditional probabilities strictly from historical bars prior to lastIdx.
        $empirical = $this->estimateEmpiricalHistoricalStats(
            candles: $candles,
            closes: $closes,
            ema9: $ema9,
            ema21: $ema21,
            ema50: $ema50,
            adxSeries: $adx14['adx'],
            regime: $regime,
            momentumSign: $momentumSign,
            horizonBars: $horizonBars,
            riskAtrMult: $riskPerShare / $curAtr,
            rewardAtrMult: $rewardPerShare / $curAtr,
            atrSeries: $atr14,
            lastIdx: $lastIdx,
            barrierHorizonBars: $tradeHoldBars
        );

        // Query mode-isolated persistent LearningMemory (strategy + instrument + timeframe + regime).
        $memoryContext = ($asOf === null && $portfolio !== null && $strategy !== null)
            ? $this->memoryService->queryContextMemory($portfolio, $strategy, $instrument, $regime, $timeframe)
            : ['has_memory' => false, 'sample_size' => 0, 'win_count' => 0, 'loss_count' => 0, 'posterior_win_prob' => 0.5, 'ci_low' => 0.0, 'ci_high' => 1.0, 'expectancy' => 0.0];

        $memoryRecord = ($memoryContext['has_memory'] && $portfolio !== null && $strategy !== null)
            ? LearningMemory::query()
                ->where('owner_scope_id', (int) ($portfolio->user_id ?? 0))
                ->where('data_mode', $dataMode)
                ->where('memory_key', sprintf('trade:%d:%d:%d:%s', $portfolio->id, $strategy->id, $instrument->id, $regime))
                ->first()
            : null;

        // Symmetric directional composite score & conditional Gaussian threshold model over +/- 0.20% move boundaries.
        // Exhaustion dampening: overextended RSI/Bollinger without volume expansion reduces chase bias symmetrically.
        $overboughtFade = ($curRsi >= 66.0 && $curRvol < 1.05) ? -min(0.65, (($curRsi - 66.0) / 14.0) * (1.10 - min(1.0, $curRvol))) : 0.0;
        $oversoldFade = ($curRsi <= 34.0 && $curRvol < 1.05) ? min(0.65, ((34.0 - $curRsi) / 14.0) * (1.10 - min(1.0, $curRvol))) : 0.0;
        $exhaustionAdj = $overboughtFade + $oversoldFade;

        $dirComposite = (0.28 * $features['ema_spread_atr'])
            + (0.24 * $features['trend_slope_z'])
            + (0.22 * $features['di_imbalance'])
            + (0.16 * $features['macd_atr_ratio'])
            + (0.06 * $features['rsi_centered'])
            + (0.04 * $features['obv_slope'])
            + $exhaustionAdj;

        $volConviction = max(0.80, min(1.30, 1.0 + (0.20 * $features['rvol_excess'])));
        $adxConviction = max(0.55, min(1.35, $curAdx / 25.0));
        $scaledSignal = tanh($dirComposite * $volConviction * $adxConviction * 0.72);

        $samples = $empirical['total_samples'];
        $condSamples = (int) ($empirical['matched_state_samples'] ?? 0);
        $empReturnShrink = $samples > 0 ? ($samples / ($samples + 25.0)) * (float) $empirical['mean_horizon_return_pct'] : 0.0;
        $condDriftPct = (0.78 * ($scaledSignal * 1.35 * max($horizonVolPct, 0.22))) + (0.22 * $empReturnShrink);

        $modelBull = 1.0 - $this->statisticsMath->normalCdf((0.20 - $condDriftPct) / $horizonVolPct);
        $modelBear = $this->statisticsMath->normalCdf((-0.20 - $condDriftPct) / $horizonVolPct);
        $modelSide = max(0.0, 1.0 - $modelBull - $modelBear);

        $empWeight = $condSamples >= 5
            ? min(0.45, $condSamples / ($condSamples + 18.0))
            : min(0.25, $samples / ($samples + 40.0));

        $rawBull = ((1.0 - $empWeight) * $modelBull) + ($empWeight * $empirical['cond_bullish']);
        $rawBear = ((1.0 - $empWeight) * $modelBear) + ($empWeight * $empirical['cond_bearish']);
        $rawSide = ((1.0 - $empWeight) * $modelSide) + ($empWeight * $empirical['cond_sideways']);

        // Phase 4 ML Ensemble Integration: blend point-in-time validated GBDT/LogReg calibrated probabilities
        $activeMlModel = null;
        $mlDirectionHint = null;
        if ($candleCount >= 56) {
            try {
                $trainer = $this->resolveMlTrainer();
                $mlVector = $trainer->extractCausalFeatures($candles, $lastIdx, $timeframe, $horizonBars);
                $features['ml_vector'] = $mlVector;
                $features['tick_verified_at_date'] = $tickVerifiedAtDate;

                $candidateMl = $trainer->getActiveValidatedModel($horizonCode, $dataMode);
                if ($candidateMl !== null && is_array($candidateMl->hyperparameters['artifact'] ?? null)) {
                    $trainedEnd = (string) ($candidateMl->validation_metrics['data_end_ist'] ?? '');
                    if ($asOf === null || ($trainedEnd !== '' && $trainedEnd <= $lastCandleTime)) {
                        $activeMlModel = $candidateMl;
                        $mlPred = $trainer->predictFromArtifact($candidateMl->hyperparameters['artifact'], $mlVector);
                        $rawBull = (0.72 * $mlPred['prob_bullish']) + (0.28 * $rawBull);
                        $rawBear = (0.72 * $mlPred['prob_bearish']) + (0.28 * $rawBear);
                        $rawSide = (0.72 * $mlPred['prob_sideways']) + (0.28 * $rawSide);
                        $mlDirectionHint = $mlPred['direction_label'];
                        $features['ml_model_version'] = $candidateMl->version;
                        $features['ml_model_family'] = $mlPred['model_family'];
                    }
                }
            } catch (\Throwable) {
                // Keep statistical baseline if ML extraction encounters edge fixtures.
            }
        } else {
            $features['tick_verified_at_date'] = $tickVerifiedAtDate;
        }

        $probSum = max(1e-6, $rawBull + $rawBear + $rawSide);
        $probBullish = round($rawBull / $probSum, 4);
        $probBearish = round($rawBear / $probSum, 4);
        $probSideways = round(max(0.0, 1.0 - $probBullish - $probBearish), 4);

        $directionLabel = match (true) {
            $probBullish >= $probBearish && $probBullish >= $probSideways => 'BULLISH',
            $probBearish >= $probBullish && $probBearish >= $probSideways => 'BEARISH',
            $mlDirectionHint !== null && $mlDirectionHint !== 'SIDEWAYS' && abs($probBullish - $probBearish) >= 0.04 => $mlDirectionHint,
            default => 'SIDEWAYS',
        };

        $probContinuation = round(max(0.05, min(0.95, (0.55 * $empirical['continuation_prob']) + (0.45 * ($curAdx >= 22.0 ? 0.65 : 0.40)))), 4);
        $probReversal = round(1.0 - $probContinuation, 4);

        $breakoutLogit = ($features['rvol_excess'] * 0.9) + (abs($features['di_imbalance']) * 0.8) + (abs($features['trend_slope_z']) * 0.5) - ($curAdx < 18.0 ? 0.45 : 0.0);
        $logisticBreakout = $this->statisticsMath->sigmoid($breakoutLogit);
        $probBreakout = round(max(0.05, min(0.95, (0.50 * $logisticBreakout) + (0.50 * $empirical['breakout_followthrough']))), 4);
        $probFalseBreakout = round(1.0 - $probBreakout, 4);

        // First-passage probability for target before stop-loss within horizon (calibrated, zero artificial multiplier).
        $empWinBayes = $this->statisticsMath->bayesianBetaPosterior(
            priorAlpha: 2.0 + ($memoryContext['has_memory'] ? (int) $memoryContext['win_count'] : 0),
            priorBeta: 2.0 + ($memoryContext['has_memory'] ? (int) $memoryContext['loss_count'] : 0),
            wins: $empirical['target_hits'],
            losses: $empirical['sl_hits']
        );

        $rawTimeoutProb = max(0.02, min(0.90, (float) $empirical['timeout_rate']));
        $availableHitMass = max(0.05, 1.0 - $rawTimeoutProb);
        $directionalBullShare = ($probBullish + $probBearish) > 1e-4
            ? $probBullish / ($probBullish + $probBearish)
            : 0.50;
        $rawTargetShare = max(0.05, min(0.95, (0.60 * $empWinBayes['posterior_mean']) + (0.40 * $directionalBullShare)));

        $probTargetBeforeSl = round(max(0.0, min($availableHitMass, $availableHitMass * $rawTargetShare)), 4);
        $probSlBeforeTarget = round(max(0.0, $availableHitMass - $probTargetBeforeSl), 4);
        $probTimeoutNeutral = round(max(0.0, 1.0 - $probTargetBeforeSl - $probSlBeforeTarget), 4);

        $expectedMovePct = round($condDriftPct, 4);
        $expectedMoveStdPct = round(max(0.10, $horizonVolPct), 4);

        // Portfolio sizing + exact NSE cost & slippage drag.
        $capital = max(100.0, (float) ($portfolio?->available_cash ?? config('trading.initial_capital', 1000.0)));
        $riskPct = ((float) ($portfolio?->risk_per_trade_pct ?? config('trading.risk_per_trade_pct', 1.0))) / 100.0;
        $riskBudget = $capital * $riskPct;
        $estQty = max(1, (int) floor(min($riskBudget / $riskPerShare, $capital / $lastClose)));

        $style = ($strategy?->trading_style ?? ($timeframe === '1d' ? TradingStyle::Swing : TradingStyle::Intraday));
        $buyExec = $this->chargesService->simulateExecutionPrice(OrderSide::Buy, OrderType::Market, $lastClose, $estQty, null, $tick);
        $sellWinExec = $this->chargesService->simulateExecutionPrice(OrderSide::Sell, OrderType::Market, $effTarget, $estQty, null, $tick);

        $buyCharges = $this->chargesService->calculateCharges(OrderSide::Buy, $style, $buyExec['executed_price'], $estQty);
        $sellCharges = $this->chargesService->calculateCharges(OrderSide::Sell, $style, $sellWinExec['executed_price'], $estQty);

        $roundTripCosts = round(
            $buyCharges['total_charges'] + $sellCharges['total_charges'] + $buyExec['slippage_amount'] + $sellWinExec['slippage_amount'],
            4
        );
        $expectedWinAmt = round($rewardPerShare * $estQty, 4);
        $expectedLossAmt = round($riskPerShare * $estQty, 4);

        $timeoutExpectedPnL = round(0.5 * $probTimeoutNeutral * ($estQty * $lastClose * ($condDriftPct / 100.0)), 4);
        $evSummary = $this->statisticsMath->expectedTradeValue(
            $probTargetBeforeSl,
            $expectedWinAmt + max(0.0, $timeoutExpectedPnL),
            $probSlBeforeTarget,
            $expectedLossAmt + abs(min(0.0, $timeoutExpectedPnL)),
            $roundTripCosts
        );
        $roundTripCostPct = ($estQty * $lastClose) > 0.0 ? round(($roundTripCosts / ($estQty * $lastClose)) * 100.0, 4) : 0.0;

        // Calibrated confidence & uncertainty estimation.
        $ciWidth = $empWinBayes['ci_high'] - $empWinBayes['ci_low'];
        $sampleFactor = min(1.0, ($empirical['total_samples'] + ($memoryContext['sample_size'] ?? 0)) / 40.0);
        $uncertaintyScore = round(max(0.05, min(0.95, (0.55 * $ciWidth) + (0.45 * (1.0 - $sampleFactor)))), 4);
        $calibratedConfidence = round(max(0.05, min(0.95, (0.50 * $probTargetBeforeSl) + (0.30 * max($probBullish, $probBearish)) + (0.20 * $sampleFactor) - (0.15 * $uncertaintyScore))), 4);

        $minEv = (float) config('trading.learning.predictive.min_ev_after_costs', 0.25);
        $minConf = (float) config('trading.learning.predictive.min_confidence', 0.45);
        $maxUncertainty = (float) config('trading.learning.predictive.max_uncertainty', 0.55);

        $rejectionCode = null;
        $predictedAction = 'HOLD';
        $isTradeable = false;

        if ($evSummary['expected_value'] <= $minEv) {
            $rejectionCode = ($roundTripCostPct > 0.18 && $expectedMovePct > 0.0 && $expectedMovePct < ($roundTripCostPct * 1.2))
                ? 'LOW_NOTIONAL_COST_DRAG'
                : 'NEGATIVE_EXPECTED_VALUE';
        } elseif ($uncertaintyScore > $maxUncertainty) {
            $rejectionCode = 'HIGH_PREDICTION_UNCERTAINTY';
        } elseif ($calibratedConfidence < $minConf) {
            $rejectionCode = 'LOW_PREDICTION_CONFIDENCE';
        } elseif ($directionLabel === 'BULLISH' && $probBullish > $probBearish) {
            $predictedAction = 'BUY';
            $isTradeable = true;
        } else {
            $rejectionCode = 'NON_BULLISH_REGIME';
        }

        $reasoning = [
            sprintf('Regime: %s (ADX %.1f, EMA9/21 spread %.2f%%, RVOL %.2fx)', $regime, $curAdx, $features['ema_spread_pct'], $curRvol),
            sprintf('Direction P(Bull=%.1f%%, Bear=%.1f%%, Side=%.1f%%) | Horizon %s (%d bars)', $probBullish * 100.0, $probBearish * 100.0, $probSideways * 100.0, $horizonCode, $horizonBars),
            sprintf('First-passage P(Target=%.1f%%, SL=%.1f%%, Timeout=%.1f%%) | EV=₹%.2f after ₹%.2f costs', $probTargetBeforeSl * 100.0, $probSlBeforeTarget * 100.0, $probTimeoutNeutral * 100.0, $evSummary['expected_value'], $roundTripCosts),
        ];
        if ($memoryContext['has_memory']) {
            $reasoning[] = sprintf('Memory [%s]: %d samples (%dW/%dL), posterior %.1f%%, exp ₹%.2f', $dataMode, $memoryContext['sample_size'], $memoryContext['win_count'], $memoryContext['loss_count'], $memoryContext['posterior_win_prob'] * 100.0, $memoryContext['expectancy']);
        }

        return [
            'status' => 'READY',
            'insufficient_data' => false,
            'is_tradeable' => $isTradeable,
            'rejection_code' => $rejectionCode,
            'data_mode' => $dataMode,
            'timeframe' => $timeframe,
            'horizon_code' => $horizonCode,
            'horizon_bars' => $horizonBars,
            'candles_analyzed' => $candleCount,
            'predicted_candle_time' => $lastCandleTime,
            'market_regime' => $regime,
            'direction_label' => $directionLabel,
            'predicted_action' => $predictedAction,
            'entry_reference_price' => $lastClose,
            'stop_loss_price' => $effSl,
            'target_price' => $effTarget,
            'estimated_quantity' => $estQty,
            'prob_bullish' => $probBullish,
            'prob_bearish' => $probBearish,
            'prob_sideways' => $probSideways,
            'prob_trend_continuation' => $probContinuation,
            'prob_reversal' => $probReversal,
            'prob_breakout' => $probBreakout,
            'prob_false_breakout' => $probFalseBreakout,
            'prob_target_before_sl' => $probTargetBeforeSl,
            'prob_sl_before_target' => $probSlBeforeTarget,
            'prob_timeout_neutral' => $probTimeoutNeutral,
            'expected_move_pct' => $expectedMovePct,
            'expected_move_std_pct' => $expectedMoveStdPct,
            'realized_volatility_pct' => $realizedVolPct,
            'expected_win_amount' => $expectedWinAmt,
            'expected_loss_amount' => $expectedLossAmt,
            'estimated_trading_costs' => $roundTripCosts,
            'expected_value_amount' => $evSummary['expected_value'],
            'calibrated_confidence' => $calibratedConfidence,
            'uncertainty_score' => $uncertaintyScore,
            'has_custom_barriers' => ($stopLossPrice !== null || $targetPrice !== null),
            'learning_memory_id' => $memoryRecord?->id,
            'model_version_id' => $activeMlModel?->id ?? $strategy?->current_model_version_id,
            'features' => $features,
            'reasoning' => $reasoning,
            'explanation' => implode(' | ', $reasoning),
        ];
    }

    /**
     * Generate synchronized 15m, 1h, and 1d predictions using actual stored Upstox/mode-isolated candles.
     *
     * @return array<string, array<string, mixed>>
     */
    public function generateMultiHorizonForecast(
        Instrument $instrument,
        ?PaperPortfolio $portfolio = null,
        ?TradingStrategy $strategy = null,
        ?Carbon $asOf = null,
    ): array {
        return [
            '15m' => $this->predictForInstrument($instrument, '15m', $portfolio, $strategy, null, null, null, '15m', $asOf),
            '1h' => $this->predictForInstrument($instrument, '15m', $portfolio, $strategy, null, null, null, '1h', $asOf),
            '1d' => $this->predictForInstrument($instrument, '1d', $portfolio, $strategy, null, null, null, '1d', $asOf),
        ];
    }

    /**
     * Persist a prediction BEFORE future market outcomes occur (deduplicated per candle & horizon).
     *
     * @param  array<string, mixed>  $forecast
     */
    public function recordPrediction(
        array $forecast,
        Instrument $instrument,
        ?PaperPortfolio $portfolio = null,
        ?TradingStrategy $strategy = null,
        ?int $modelVersionId = null,
        ?int $automationLogId = null,
        bool $wasExecuted = false,
        ?bool $shadowModeOverride = null,
        ?Carbon $predictedAt = null,
    ): ?MarketPrediction {
        if (($forecast['status'] ?? '') !== 'READY') {
            return null;
        }

        $nowUtc = ($predictedAt ?? Carbon::now('UTC'))->copy()->utc();
        $tz = $this->calendarService->timezone();
        $candleTimeIst = ! empty($forecast['predicted_candle_time'])
            ? Carbon::parse((string) $forecast['predicted_candle_time'], $tz)
            : $nowUtc->copy()->setTimezone($tz);
        $candleTimeUtc = $candleTimeIst->copy()->utc();

        $timeframe = (string) ($forecast['timeframe'] ?? '15m');
        $horizonCode = (string) ($forecast['horizon_code'] ?? '15m');
        $horizonBars = max(1, (int) ($forecast['horizon_bars'] ?? 1));
        $evaluateAfterUtc = $this->resolveEvaluateAfterUtc($candleTimeIst, $timeframe, $horizonBars);
        $dataMode = strtoupper((string) ($forecast['data_mode'] ?? ($portfolio?->data_mode ?: 'LIVE_MARKET_PAPER')));

        $isStrategySpecific = $strategy !== null
            && ((bool) ($forecast['has_custom_barriers'] ?? false) || $modelVersionId !== null);
        $storedStrategyId = $isStrategySpecific ? $strategy->id : null;
        $resolvedModelVersionId = $modelVersionId ?? ($forecast['model_version_id'] ?? ($isStrategySpecific ? $strategy->current_model_version_id : null));

        $dedupScopeKey = sprintf(
            '%d:%s:%d:%s:%s:%s',
            (int) ($portfolio?->id ?? 0),
            $dataMode,
            $instrument->id,
            $isStrategySpecific ? 's'.$storedStrategyId : 'agnostic',
            $horizonCode,
            $candleTimeUtc->format('Y-m-d H:i:s')
        );

        $existing = MarketPrediction::query()
            ->where('dedup_scope_key', $dedupScopeKey)
            ->first();

        if ($existing === null) {
            $existing = MarketPrediction::query()
                ->where('portfolio_id', $portfolio?->id)
                ->where('data_mode', $dataMode)
                ->where('instrument_id', $instrument->id)
                ->where('strategy_id', $storedStrategyId)
                ->where('horizon_code', $horizonCode)
                ->where('predicted_candle_time', $candleTimeUtc)
                ->first();
        }

        if ($existing !== null) {
            return $existing;
        }

        $isShadow = $shadowModeOverride ?? (bool) config('trading.learning.predictive.shadow_mode', true);

        try {
            return MarketPrediction::query()->create([
                'prediction_uuid' => (string) Str::uuid(),
                'dedup_scope_key' => $dedupScopeKey,
                'user_id' => $portfolio?->user_id,
                'portfolio_id' => $portfolio?->id,
                'strategy_id' => $storedStrategyId,
                'model_version_id' => $resolvedModelVersionId,
                'instrument_id' => $instrument->id,
                'automation_log_id' => $automationLogId,
                'learning_memory_id' => $forecast['learning_memory_id'] ?? null,
                'data_mode' => $dataMode,
                'timeframe' => $timeframe,
                'horizon_code' => $horizonCode,
                'horizon_bars' => $horizonBars,
                'market_regime' => $forecast['market_regime'] ?? 'NORMAL',
                'predicted_action' => (string) ($forecast['predicted_action'] ?? 'HOLD'),
                'direction_label' => (string) ($forecast['direction_label'] ?? 'SIDEWAYS'),
                'is_shadow_mode' => $isShadow,
                'was_executed' => $wasExecuted,
                'is_strategy_specific' => $isStrategySpecific,
                'entry_reference_price' => (float) $forecast['entry_reference_price'],
                'stop_loss_price' => $forecast['stop_loss_price'],
                'target_price' => $forecast['target_price'],
                'prob_bullish' => (float) $forecast['prob_bullish'],
                'prob_bearish' => (float) $forecast['prob_bearish'],
                'prob_sideways' => (float) $forecast['prob_sideways'],
                'prob_trend_continuation' => (float) $forecast['prob_trend_continuation'],
                'prob_reversal' => (float) $forecast['prob_reversal'],
                'prob_breakout' => (float) $forecast['prob_breakout'],
                'prob_false_breakout' => (float) $forecast['prob_false_breakout'],
                'prob_target_before_sl' => (float) $forecast['prob_target_before_sl'],
                'prob_sl_before_target' => (float) $forecast['prob_sl_before_target'],
                'prob_timeout_neutral' => (float) $forecast['prob_timeout_neutral'],
                'expected_move_pct' => (float) $forecast['expected_move_pct'],
                'expected_move_std_pct' => (float) $forecast['expected_move_std_pct'],
                'realized_volatility_pct' => (float) $forecast['realized_volatility_pct'],
                'expected_win_amount' => (float) $forecast['expected_win_amount'],
                'expected_loss_amount' => (float) $forecast['expected_loss_amount'],
                'estimated_trading_costs' => (float) $forecast['estimated_trading_costs'],
                'expected_value_amount' => (float) $forecast['expected_value_amount'],
                'calibrated_confidence' => (float) $forecast['calibrated_confidence'],
                'uncertainty_score' => (float) $forecast['uncertainty_score'],
                'features_json' => $forecast['features'] ?? [],
                'reasoning_json' => $forecast['reasoning'] ?? [],
                'explanation' => $forecast['explanation'] ?? null,
                'predicted_at' => $nowUtc,
                'predicted_candle_time' => $candleTimeUtc,
                'evaluate_after_at' => $evaluateAfterUtc,
                'status' => 'PENDING',
            ]);
        } catch (\Illuminate\Database\QueryException) {
            return MarketPrediction::query()
                ->where('dedup_scope_key', $dedupScopeKey)
                ->first();
        }
    }

    /**
     * Resolve pending predictions once actual completed market candles arrive after evaluate_after_at.
     *
     * @return array{resolved: int, waiting: int, expired: int}
     */
    public function resolvePendingPredictions(?Carbon $asOfUtc = null, int $limit = 100): array
    {
        $nowUtc = ($asOfUtc ?? Carbon::now('UTC'))->copy()->utc();
        $nowIstStr = $this->calendarService->utcToCandleQueryString($nowUtc);

        $pending = MarketPrediction::query()
            ->where('status', 'PENDING')
            ->where('evaluate_after_at', '<=', $nowUtc)
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();

        $resolved = 0;
        $waiting = 0;
        $expired = 0;

        foreach ($pending as $pred) {
            $onlyDemo = strtoupper((string) $pred->data_mode) === 'DEMO';
            $anchorUtc = $pred->predicted_candle_time ?? $pred->predicted_at;
            $anchorIstStr = $this->calendarService->utcToCandleQueryString($anchorUtc);

            $futureCandles = MarketCandle::query()
                ->where('instrument_id', $pred->instrument_id)
                ->where('timeframe', $pred->timeframe)
                ->where('is_demo', $onlyDemo)
                ->when(! $onlyDemo, function ($q) use ($nowUtc): void {
                    $q->where('is_completed', true)
                        ->where(function ($sub) use ($nowUtc): void {
                            $sub->whereNull('candle_end_time')
                                ->orWhere('candle_end_time', '<=', $nowUtc);
                        });
                })
                ->where('candle_time', '>', $anchorIstStr)
                ->where('candle_time', '<=', $nowIstStr)
                ->orderBy('candle_time')
                ->limit(max(1, (int) $pred->horizon_bars))
                ->get();

            if ($futureCandles->count() < (int) $pred->horizon_bars) {
                $evalAnchor = $pred->evaluate_after_at ?? $anchorUtc;
                $tradingDaysSinceAnchor = $this->countTradingDaysBetween($anchorUtc, $nowUtc);
                $expiryDeadlineUtc = $evalAnchor->copy()->addDays(7);
                if ($anchorUtc->copy()->addDays(7)->lte($nowUtc) && ($tradingDaysSinceAnchor >= 4 || $expiryDeadlineUtc->lte($nowUtc))) {
                    $pred->update([
                        'status' => 'EXPIRED',
                        'actual_outcome' => 'INSUFFICIENT_FUTURE_CANDLES',
                        'resolved_at' => $nowUtc,
                    ]);
                    $expired++;
                } else {
                    $waiting++;
                }

                continue;
            }

            $entryRef = max(0.05, (float) $pred->entry_reference_price);
            $sl = $pred->stop_loss_price !== null ? (float) $pred->stop_loss_price : null;
            $target = $pred->target_price !== null ? (float) $pred->target_price : null;

            $outcome = null;
            $maxHigh = $entryRef;
            $minLow = $entryRef;
            $finalClose = $entryRef;

            foreach ($futureCandles as $bar) {
                $h = (float) $bar->high;
                $l = (float) $bar->low;
                $c = (float) $bar->close;
                $maxHigh = max($maxHigh, $h);
                $minLow = min($minLow, $l);
                $finalClose = $c;

                if ($outcome === null) {
                    // Conservative ordering: stop-loss checked before target on ambiguous bars.
                    if ($sl !== null && $l <= $sl) {
                        $outcome = 'STOP_LOSS_HIT';
                    } elseif ($target !== null && $h >= $target) {
                        $outcome = 'TARGET_HIT';
                    }
                }
            }

            $actualReturnPct = round((($finalClose - $entryRef) / $entryRef) * 100.0, 4);
            $actualDirection = match (true) {
                $actualReturnPct >= 0.20 => 'BULLISH',
                $actualReturnPct <= -0.20 => 'BEARISH',
                default => 'SIDEWAYS',
            };

            if ($outcome === null) {
                $outcome = match (true) {
                    $actualReturnPct >= 0.20 => 'TIMEOUT_PROFIT',
                    $actualReturnPct <= -0.20 => 'TIMEOUT_LOSS',
                    default => 'TIMEOUT_NEUTRAL',
                };
            }

            $targetHitBinary = $outcome === 'TARGET_HIT' ? 1.0 : 0.0;
            $brier = $this->statisticsMath->brierScore((float) $pred->prob_target_before_sl, $targetHitBinary);
            $logLoss = $this->statisticsMath->binaryLogLoss((float) $pred->prob_target_before_sl, $targetHitBinary);
            $predError = round($actualReturnPct - (float) $pred->expected_move_pct, 4);
            $directionCorrect = $actualDirection === (string) $pred->direction_label;

            $pred->update([
                'status' => 'RESOLVED',
                'actual_outcome' => $outcome,
                'actual_direction' => $actualDirection,
                'actual_price' => $finalClose,
                'actual_high_price' => $maxHigh,
                'actual_low_price' => $minLow,
                'actual_return_pct' => $actualReturnPct,
                'direction_correct' => $directionCorrect,
                'brier_score' => $brier,
                'log_loss' => $logLoss,
                'prediction_error' => $predError,
                'resolved_at' => $nowUtc,
            ]);

            $this->updateContinuousPredictionMemory($pred);
            $resolved++;
        }

        return [
            'resolved' => $resolved,
            'waiting' => $waiting,
            'expired' => $expired,
        ];
    }

    /**
     * Aggregate prediction calibration, Brier score, log-loss, directional accuracy, and drift diagnostics.
     *
     * @return array<string, mixed>
     */
    public function getCalibrationAndDriftMetrics(?User $user = null, ?string $dataMode = null): array
    {
        $nowUtc = Carbon::now('UTC');
        $baseQuery = MarketPrediction::query()
            ->when($user !== null && ! $user->isAdmin(), fn ($q) => $q->where('user_id', $user->id))
            ->when($dataMode !== null, fn ($q) => $q->where('data_mode', strtoupper($dataMode)));

        $totalPredictions = (clone $baseQuery)->count();
        $pendingCount = (clone $baseQuery)->where('status', 'PENDING')->count();
        $overduePendingCount = (clone $baseQuery)
            ->where('status', 'PENDING')
            ->where('evaluate_after_at', '<=', $nowUtc)
            ->count();
        $expiredCount = (clone $baseQuery)->where('status', 'EXPIRED')->count();
        $resolvedRows = (clone $baseQuery)->with('instrument:id,symbol')->where('status', 'RESOLVED')->orderBy('id')->get();
        $resolvedCount = $resolvedRows->count();
        $correctCount = $resolvedRows->where('direction_correct', true)->count();
        $incorrectCount = $resolvedCount - $correctCount;

        $probs = $resolvedRows->pluck('prob_target_before_sl')->map(fn ($v): float => (float) $v)->values()->all();
        $outcomes = $resolvedRows->map(fn (MarketPrediction $p): float => $p->actual_outcome === 'TARGET_HIT' ? 1.0 : 0.0)->values()->all();
        $calibration = $this->statisticsMath->calibrationSummary($probs, $outcomes, 5);

        $multiProbs = $resolvedRows->map(static fn (MarketPrediction $p): array => [
            'BULLISH' => (float) $p->prob_bullish,
            'BEARISH' => (float) $p->prob_bearish,
            'SIDEWAYS' => (float) $p->prob_sideways,
        ])->values()->all();
        $actualDirs = $resolvedRows->map(static fn (MarketPrediction $p): string => (string) ($p->actual_direction ?: 'SIDEWAYS'))->values()->all();
        $predDirs = $resolvedRows->map(static fn (MarketPrediction $p): string => (string) ($p->direction_label ?: 'SIDEWAYS'))->values()->all();
        $multiclass = $this->statisticsMath->multiclassMetrics($multiProbs, $actualDirs, $predDirs);

        $byHorizon = [];
        foreach (['15m', '1h', '1d'] as $hCode) {
            $sub = $resolvedRows->where('horizon_code', $hCode)->values();
            if ($sub->isEmpty()) {
                $byHorizon[$hCode] = ['resolved' => 0, 'correct' => 0, 'accuracy_pct' => null, 'balanced_accuracy_pct' => null, 'macro_f1' => null];
                continue;
            }
            $subMc = $this->statisticsMath->multiclassMetrics(
                $sub->map(static fn (MarketPrediction $p): array => [
                    'BULLISH' => (float) $p->prob_bullish,
                    'BEARISH' => (float) $p->prob_bearish,
                    'SIDEWAYS' => (float) $p->prob_sideways,
                ])->all(),
                $sub->map(static fn (MarketPrediction $p): string => (string) ($p->actual_direction ?: 'SIDEWAYS'))->all(),
                $sub->map(static fn (MarketPrediction $p): string => (string) ($p->direction_label ?: 'SIDEWAYS'))->all()
            );
            $subCorrect = $sub->where('direction_correct', true)->count();
            $byHorizon[$hCode] = [
                'resolved' => $sub->count(),
                'correct' => $subCorrect,
                'accuracy_pct' => $subMc['accuracy_pct'],
                'balanced_accuracy_pct' => $subMc['balanced_accuracy_pct'],
                'macro_f1' => $subMc['macro_f1'],
                'majority_baseline_pct' => $subMc['majority_baseline_pct'],
                'multiclass_brier' => $subMc['multiclass_brier'],
            ];
        }

        $byStock = [];
        foreach ($resolvedRows->groupBy('instrument_id') as $instId => $group) {
            $sym = $group->first()?->instrument?->symbol ?? ('#'.$instId);
            $grpResolved = $group->count();
            $grpCorrect = $group->where('direction_correct', true)->count();
            $byStock[$sym] = [
                'symbol' => $sym,
                'resolved' => $grpResolved,
                'correct' => $grpCorrect,
                'accuracy_pct' => round(($grpCorrect / max(1, $grpResolved)) * 100.0, 2),
                'avg_confidence' => round((float) $group->avg('calibrated_confidence'), 4),
                'avg_expected_value' => round((float) $group->avg('expected_value_amount'), 4),
            ];
        }
        uasort($byStock, static fn (array $a, array $b): int => $b['accuracy_pct'] <=> $a['accuracy_pct']);

        $minDriftSamples = max(5, (int) config('trading.learning.predictive.drift_min_resolved', 15));
        $maxBrier = (float) config('trading.learning.predictive.drift_brier_threshold', 0.28);
        $maxMulticlassBrier = (float) config('trading.learning.predictive.drift_multiclass_brier_threshold', 0.62);
        $maxEce = (float) config('trading.learning.predictive.drift_ece_threshold', 0.18);

        $driftReasons = [];
        if ($resolvedCount >= $minDriftSamples) {
            if ($calibration['mean_brier'] !== null && $calibration['mean_brier'] >= $maxBrier) {
                $driftReasons[] = sprintf('BINARY_BRIER_DRIFT (%.4f >= %.2f)', $calibration['mean_brier'], $maxBrier);
            }
            if (($multiclass['multiclass_brier'] ?? 0.0) >= $maxMulticlassBrier) {
                $driftReasons[] = sprintf('MULTICLASS_BRIER_DRIFT (%.4f >= %.2f)', $multiclass['multiclass_brier'], $maxMulticlassBrier);
            }
            if (($multiclass['accuracy_pct'] ?? 100.0) < 45.0 || ($multiclass['excess_over_baseline_pct'] ?? 0.0) < -12.0) {
                $driftReasons[] = sprintf(
                    'DIRECTIONAL_ACCURACY_DEGRADED (%.1f%% vs naive baseline %.1f%%)',
                    (float) ($multiclass['accuracy_pct'] ?? 0.0),
                    (float) ($multiclass['majority_baseline_pct'] ?? 0.0)
                );
            }
            if (($multiclass['balanced_accuracy_pct'] ?? 100.0) < 35.0) {
                $driftReasons[] = sprintf('BALANCED_ACCURACY_LOW (%.1f%% < 35.0%%)', (float) $multiclass['balanced_accuracy_pct']);
            }
            foreach (['BULLISH', 'BEARISH'] as $dirClass) {
                $clsStats = $multiclass['per_class'][$dirClass] ?? null;
                if ($clsStats !== null && ($clsStats['actual_count'] ?? 0) >= 3 && ($clsStats['predicted_count'] ?? 0) === 0) {
                    $driftReasons[] = sprintf('%s_RECALL_COLLAPSE (0/%d predicted)', $dirClass, $clsStats['actual_count']);
                }
            }
            if (($multiclass['directional_ece'] ?? 0.0) >= $maxEce) {
                $driftReasons[] = sprintf('CALIBRATION_ECE_DRIFT (%.4f >= %.2f)', $multiclass['directional_ece'], $maxEce);
            }
            $avgEvVal = $resolvedRows->avg('expected_value_amount');
            $actualRetAvg = $resolvedRows->avg('actual_return_pct');
            if ($avgEvVal !== null && $actualRetAvg !== null && (float) $avgEvVal > 0.25 && (float) $actualRetAvg <= -0.15) {
                $driftReasons[] = sprintf('NEGATIVE_REALIZED_EV_DRIFT (AvgEV ₹%.2f vs Ret %.2f%%)', (float) $avgEvVal, (float) $actualRetAvg);
            }
        }

        // Feature Distribution Drift (PSI & Z-Mean Shift) & Active ModelVersion tracking
        $activeModel = \App\Models\ModelVersion::query()
            ->whereNull('strategy_id')
            ->when($dataMode !== null, fn ($q) => $q->where('data_mode', strtoupper($dataMode)))
            ->where('model_type', 'like', 'PREDICTIVE_%')
            ->where('is_validated', true)
            ->whereNull('rolled_back_at')
            ->orderByDesc('is_promoted')
            ->orderByDesc('id')
            ->first();

        $featureDrift = [
            'sufficient_samples' => false,
            'sample_count' => 0,
            'mean_psi' => 0.0,
            'max_psi' => 0.0,
            'max_z_shift' => 0.0,
            'drifted_features' => [],
            'feature_drift_detected' => false,
        ];
        if ($activeModel !== null && is_array($activeModel->hyperparameters['feature_reference'] ?? null)) {
            $recentVecs = (clone $baseQuery)
                ->latest('id')
                ->limit(60)
                ->get()
                ->map(static fn (MarketPrediction $p): ?array => is_array($p->features_json['ml_vector'] ?? null) ? $p->features_json['ml_vector'] : null)
                ->filter()
                ->values()
                ->all();
            $featureDrift = $this->resolveMlTrainer()->computeFeatureDrift($activeModel->hyperparameters['feature_reference'], $recentVecs);
            if ($featureDrift['feature_drift_detected']) {
                $driftReasons[] = sprintf('FEATURE_DISTRIBUTION_DRIFT (PSI %.3f, Z %.2f)', $featureDrift['max_psi'], $featureDrift['max_z_shift']);
            }
        }

        $isDrifted = $driftReasons !== [];

        return [
            'total_predictions' => $totalPredictions,
            'pending_count' => $pendingCount,
            'overdue_pending_count' => $overduePendingCount,
            'expired_count' => $expiredCount,
            'resolved_count' => $resolvedCount,
            'correct_count' => $correctCount,
            'incorrect_count' => $incorrectCount,
            'direction_accuracy_pct' => $multiclass['accuracy_pct'],
            'previous_accuracy_pct' => $activeModel?->validation_metrics['previous_accuracy_pct'] ?? null,
            'balanced_accuracy_pct' => $multiclass['balanced_accuracy_pct'],
            'macro_f1' => $multiclass['macro_f1'],
            'majority_baseline_class' => $multiclass['majority_baseline_class'],
            'majority_baseline_pct' => $multiclass['majority_baseline_pct'],
            'excess_over_baseline_pct' => $multiclass['excess_over_baseline_pct'],
            'per_class' => $multiclass['per_class'],
            'confusion_matrix' => $multiclass['confusion_matrix'],
            'multiclass_brier' => $multiclass['multiclass_brier'],
            'multiclass_log_loss' => $multiclass['multiclass_log_loss'],
            'directional_ece' => $multiclass['directional_ece'],
            'mean_brier_score' => $calibration['mean_brier'],
            'mean_log_loss' => $calibration['mean_log_loss'],
            'ece' => $calibration['ece'],
            'calibration_bins' => $calibration['bins'],
            'avg_confidence' => $resolvedCount > 0 ? round((float) $resolvedRows->avg('calibrated_confidence'), 4) : null,
            'avg_expected_value' => $resolvedCount > 0 ? round((float) $resolvedRows->avg('expected_value_amount'), 4) : null,
            'by_horizon' => $byHorizon,
            'by_stock' => array_values($byStock),
            'feature_drift' => $featureDrift,
            'active_model_version' => $activeModel !== null ? [
                'id' => $activeModel->id,
                'version' => $activeModel->version,
                'model_type' => $activeModel->model_type,
                'status' => $activeModel->status,
                'is_validated' => $activeModel->is_validated,
                'is_promoted' => $activeModel->is_promoted,
                'validated_at' => $activeModel->validated_at?->toIso8601String(),
                'oos_accuracy_pct' => $activeModel->validation_metrics['oos_accuracy_pct'] ?? null,
                'oos_majority_baseline_pct' => $activeModel->validation_metrics['oos_majority_baseline_pct'] ?? null,
                'oos_balanced_accuracy_pct' => $activeModel->validation_metrics['oos_balanced_accuracy_pct'] ?? null,
            ] : null,
            'is_drifted' => $isDrifted,
            'drift_reasons' => $driftReasons,
            'drift_min_resolved' => $minDriftSamples,
            'drift_brier_threshold' => $maxBrier,
            'insufficient_sample' => $resolvedCount < $minDriftSamples,
        ];
    }

    /**
     * Feed resolved predictions back into persistent mode-isolated LearningMemory without polluting trade win/loss counts.
     */
    private function updateContinuousPredictionMemory(MarketPrediction $prediction): void
    {
        $dataMode = strtoupper((string) ($prediction->data_mode ?: 'LIVE_MARKET_PAPER'));
        $regime = (string) ($prediction->market_regime ?: 'NORMAL');
        $horizon = (string) ($prediction->horizon_code ?: '15m');

        $bucket = MarketPrediction::query()
            ->where('user_id', $prediction->user_id)
            ->where('portfolio_id', $prediction->portfolio_id)
            ->where('data_mode', $dataMode)
            ->where('strategy_id', $prediction->strategy_id)
            ->where('model_version_id', $prediction->model_version_id)
            ->where('instrument_id', $prediction->instrument_id)
            ->where('horizon_code', $horizon)
            ->where('market_regime', $regime)
            ->where('status', 'RESOLVED')
            ->get();

        if ($bucket->isEmpty()) {
            return;
        }

        $n = $bucket->count();
        $correct = $bucket->where('direction_correct', true)->count();
        $incorrect = $n - $correct;
        $bayes = $this->statisticsMath->bayesianBetaPosterior(2.0, 2.0, $correct, $incorrect);
        $wilson = $this->statisticsMath->wilsonConfidenceInterval($correct, $n);
        $meanBrier = round((float) $bucket->avg('brier_score'), 6);
        $meanLogLoss = round((float) $bucket->avg('log_loss'), 6);
        $meanEv = round((float) $bucket->avg('expected_value_amount'), 4);

        $memoryKey = sprintf(
            'pred:%d:%d:%d:%s:%s:mv%d',
            (int) ($prediction->portfolio_id ?? 0),
            (int) ($prediction->strategy_id ?? 0),
            $prediction->instrument_id,
            $horizon,
            $regime,
            (int) ($prediction->model_version_id ?? 0)
        );

        $this->memoryService->recordLifecycleEvent(
            memoryType: 'PREDICTION_OUTCOME',
            memoryKey: $memoryKey,
            userId: $prediction->user_id,
            portfolioId: $prediction->portfolio_id,
            dataMode: $dataMode,
            strategyId: $prediction->strategy_id,
            instrumentId: $prediction->instrument_id,
            strategyVersionId: $prediction->model_version_id,
            experimentId: null,
            notes: sprintf(
                'Prediction feedback (%s s%d %s %s mv%d): %d/%d direction hits | Brier %.4f | LogLoss %.4f | Avg EV ₹%.2f.',
                $dataMode,
                (int) ($prediction->strategy_id ?? 0),
                $horizon,
                $regime,
                (int) ($prediction->model_version_id ?? 0),
                $correct,
                $n,
                $meanBrier,
                $meanLogLoss,
                $meanEv
            ),
            evidence: [
                'market_regime' => $regime,
                'horizon_code' => $horizon,
                'strategy_id' => $prediction->strategy_id,
                'model_version_id' => $prediction->model_version_id,
                'sample_size' => $n,
                'win_count' => $correct,
                'loss_count' => $incorrect,
                'bayesian_alpha' => $bayes['alpha'],
                'bayesian_beta' => $bayes['beta'],
                'posterior_win_prob' => $bayes['posterior_mean'],
                'confidence_low' => $wilson['lower'],
                'confidence_high' => $wilson['upper'],
                'expectancy' => $meanEv,
                'mean_brier_score' => $meanBrier,
                'mean_log_loss' => $meanLogLoss,
                'owner_scope_id' => (int) ($prediction->user_id ?? 0),
            ],
            horizonCode: $horizon,
        );
    }

    /**
     * Resolve exact exchange-session-aware UTC timestamp after which the complete target horizon finishes.
     */
    private function resolveEvaluateAfterUtc(Carbon $anchorIst, string $timeframe, int $horizonBars): Carbon
    {
        $tz = $this->calendarService->timezone();
        $local = $anchorIst->copy()->setTimezone($tz);
        $tf = strtolower(trim($timeframe));
        $bars = max(1, $horizonBars);

        if ($tf === '1d') {
            $cursor = $local->copy()->startOfDay();
            $step = 0;
            $guard = 0;
            while ($step < $bars && $guard < 60) {
                $cursor->addDay();
                $guard++;
                if ($this->calendarService->isTradingDay($cursor)) {
                    $step++;
                }
            }
            $closeStr = (string) config('trading.nse_calendar.close_time', '15:30');
            $delay = max(1, (int) config('trading.nse_calendar.post_close_delay_minutes', 10));

            return Carbon::parse($cursor->toDateString().' '.$closeStr.':00', $tz)->addMinutes($delay)->utc();
        }

        $barMinutes = match ($tf) {
            '5m' => 5,
            '1h' => 60,
            default => 15,
        };

        $openStr = (string) config('trading.nse_calendar.open_time', '09:15');
        $closeStr = (string) config('trading.nse_calendar.close_time', '15:30');
        $anchorHi = $local->format('H:i');

        // Synthetic outside-session fixtures advance sequentially past anchor bar close + horizon bars.
        if (! $this->calendarService->isTradingDay($local) || $anchorHi < $openStr || $anchorHi > $closeStr) {
            return $local->copy()->addMinutes($barMinutes * (1 + $bars))->utc();
        }

        $cursor = $local->copy()->addMinutes($barMinutes);
        for ($k = 0; $k < $bars; $k++) {
            $dayClose = Carbon::parse($cursor->toDateString().' '.$closeStr.':00', $tz);
            if ($cursor->greaterThanOrEqualTo($dayClose)) {
                $nextDay = $cursor->copy()->addDay()->startOfDay();
                $guard = 0;
                while (! $this->calendarService->isTradingDay($nextDay) && $guard < 30) {
                    $nextDay->addDay();
                    $guard++;
                }
                $cursor = Carbon::parse($nextDay->toDateString().' '.$openStr.':00', $tz);
            }
            $cursor->addMinutes($barMinutes);
            $dayCloseAfter = Carbon::parse($cursor->toDateString().' '.$closeStr.':00', $tz);
            if ($cursor->greaterThan($dayCloseAfter)) {
                $cursor = $dayCloseAfter;
            }
        }

        return $cursor->utc();
    }

    private function countTradingDaysBetween(Carbon $fromUtc, Carbon $toUtc): int
    {
        $tz = $this->calendarService->timezone();
        $cur = $fromUtc->copy()->setTimezone($tz)->startOfDay()->addDay();
        $end = $toUtc->copy()->setTimezone($tz)->startOfDay();
        $count = 0;
        $guard = 0;
        while ($cur->lessThanOrEqualTo($end) && $guard < 45) {
            if ($this->calendarService->isTradingDay($cur)) {
                $count++;
            }
            $cur->addDay();
            $guard++;
        }

        return $count;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadPointInTimeCandles(
        Instrument $instrument,
        string $timeframe,
        bool $onlyDemo,
        ?Carbon $asOf,
        int $limit,
    ): array {
        $cutoffUtc = $this->calendarService->toCanonicalUtc($asOf ?? Carbon::now('UTC'));
        $query = MarketCandle::query()
            ->where('instrument_id', $instrument->id)
            ->where('timeframe', $timeframe)
            ->where('is_demo', $onlyDemo)
            ->when(! $onlyDemo, function ($q) use ($cutoffUtc): void {
                $q->where('is_completed', true)
                    ->where(function ($sub) use ($cutoffUtc): void {
                        $sub->whereNull('candle_end_time')
                            ->orWhere('candle_end_time', '<=', $cutoffUtc);
                    });
            });

        $query->where('candle_time', '<=', $this->calendarService->utcToCandleQueryString($cutoffUtc));

        return $query
            ->orderByDesc('candle_time')
            ->limit($limit)
            ->get()
            ->sortBy('candle_time')
            ->map(static fn (MarketCandle $c): array => [
                'candle_time' => $c->candle_time->format('Y-m-d H:i:s'),
                'open' => (float) $c->open,
                'high' => (float) $c->high,
                'low' => (float) $c->low,
                'close' => (float) $c->close,
                'volume' => (int) $c->volume,
            ])
            ->values()
            ->all();
    }

    private function resolveHorizonBars(string $timeframe, string $horizonCode): int
    {
        $tf = strtolower(trim($timeframe));
        $h = strtolower(trim($horizonCode));

        if ($h === '15m' && $tf === '5m') {
            return 3;
        }

        if ($h === '1d') {
            return match ($tf) {
                '1d' => 1,
                '1h' => 7,
                '5m' => 75,
                default => 25,
            };
        }
        if ($h === '1h') {
            return match ($tf) {
                '5m' => 12,
                '15m' => 4,
                default => 1,
            };
        }

        return 1;
    }

    private function classifyRegime(float $adx, float $ema21, float $ema50): string
    {
        if ($adx < 18.0) {
            return 'CHOPPY_LOW_ADX';
        }
        if ($adx >= 25.0 && $ema21 > $ema50) {
            return 'STRONG_TREND';
        }
        if ($ema21 < $ema50) {
            return 'PULLBACK_DOWNTREND';
        }

        return 'NORMAL';
    }

    private function resolveBollingerPosition(float $close, ?float $lower, ?float $upper): float
    {
        if ($lower === null || $upper === null || ($upper - $lower) <= 1e-6) {
            return 0.0;
        }

        return max(-1.5, min(1.5, (($close - $lower) / ($upper - $lower) * 2.0) - 1.0));
    }

    /**
     * Measure historical conditional frequencies, barrier first-passage hit rates,
     * breakout follow-through, and continuation rates strictly prior to $lastIdx,
     * conditioned symmetrically on regime AND momentum sign (+1 / -1 / 0).
     *
     * @param  array<int, array<string, mixed>>  $candles
     * @param  array<int, float>  $closes
     * @param  array<int, ?float>  $ema9
     * @param  array<int, ?float>  $ema21
     * @param  array<int, ?float>  $ema50
     * @param  array<int, ?float>  $adxSeries
     * @param  array<int, ?float>  $atrSeries
     * @return array<string, mixed>
     */
    private function estimateEmpiricalHistoricalStats(
        array $candles,
        array $closes,
        array $ema9,
        array $ema21,
        array $ema50,
        array $adxSeries,
        string $regime,
        int $momentumSign,
        int $horizonBars,
        float $riskAtrMult,
        float $rewardAtrMult,
        array $atrSeries,
        int $lastIdx,
        ?int $barrierHorizonBars = null,
    ): array {
        $start = 20;
        $end = $lastIdx - $horizonBars;
        $maxBarrierSpan = max($horizonBars, $barrierHorizonBars ?? $horizonBars);
        $bullCount = 0;
        $bearCount = 0;
        $sideCount = 0;
        $contCount = 0;
        $contOpp = 0;
        $brkSuccess = 0;
        $brkTotal = 0;
        $targetHits = 0;
        $slHits = 0;
        $timeouts = 0;
        $horizonReturns = [];
        $regimeMatches = 0;
        $stateMatches = 0;

        for ($i = $start; $i <= $end; $i++) {
            $entry = max(0.05, $closes[$i]);
            $exit = $closes[$i + $horizonBars];
            $retPct = round((($exit - $entry) / $entry) * 100.0, 4);
            $horizonReturns[] = $retPct;

            $barRegime = $this->classifyRegime(
                (float) ($adxSeries[$i] ?? 18.0),
                (float) ($ema21[$i] ?? $entry),
                (float) ($ema50[$i] ?? $entry)
            );
            $barSign = isset($ema9[$i], $ema21[$i])
                ? ($ema9[$i] > $ema21[$i] ? 1 : ($ema9[$i] < $ema21[$i] ? -1 : 0))
                : 0;

            $weight = 1;
            if ($barRegime === $regime) {
                $regimeMatches++;
                $weight += 1;
            }
            if ($momentumSign !== 0 && $barSign === $momentumSign) {
                $stateMatches++;
                $weight += 2;
            } elseif ($momentumSign !== 0 && $barSign === -$momentumSign) {
                $weight = 0;
            }

            if ($weight > 0) {
                if ($retPct >= 0.20) {
                    $bullCount += $weight;
                } elseif ($retPct <= -0.20) {
                    $bearCount += $weight;
                } else {
                    $sideCount += $weight;
                }
            }

            $prevSlope = $i >= 5 ? ($closes[$i] - $closes[$i - 5]) : 0.0;
            if (abs($prevSlope) > 0.0) {
                $contOpp++;
                if (($prevSlope > 0.0 && $retPct > 0.0) || ($prevSlope < 0.0 && $retPct < 0.0)) {
                    $contCount++;
                }
            }

            $prior10High = max(array_slice($closes, max(0, $i - 10), 10));
            if ($entry > $prior10High) {
                $brkTotal++;
                if ($retPct > 0.0) {
                    $brkSuccess++;
                }
            }

            $atr = max($entry * 0.004, (float) ($atrSeries[$i] ?? ($entry * 0.012)));
            $sl = $entry - ($atr * max(0.5, $riskAtrMult));
            $tgt = $entry + ($atr * max(0.5, $rewardAtrMult));
            $hit = null;
            $barrierLimit = min($lastIdx, $i + $maxBarrierSpan);
            for ($k = $i + 1; $k <= $barrierLimit; $k++) {
                $fBar = $candles[$k];
                if ((float) $fBar['low'] <= $sl) {
                    $hit = 'SL';
                    break;
                }
                if ((float) $fBar['high'] >= $tgt) {
                    $hit = 'TGT';
                    break;
                }
            }

            if ($hit === 'TGT') {
                $targetHits++;
            } elseif ($hit === 'SL') {
                $slHits++;
            } else {
                $timeouts++;
            }
        }

        if (($bullCount + $bearCount + $sideCount) === 0) {
            foreach ($horizonReturns as $retPct) {
                if ($retPct >= 0.20) {
                    $bullCount++;
                } elseif ($retPct <= -0.20) {
                    $bearCount++;
                } else {
                    $sideCount++;
                }
            }
        }

        $totalWeight = max(1, $bullCount + $bearCount + $sideCount);
        $totalBarsEvaluated = count($horizonReturns);

        return [
            'total_samples' => $totalBarsEvaluated,
            'regime_samples' => $regimeMatches,
            'matched_state_samples' => $stateMatches,
            'cond_bullish' => round($bullCount / $totalWeight, 4),
            'cond_bearish' => round($bearCount / $totalWeight, 4),
            'cond_sideways' => round($sideCount / $totalWeight, 4),
            'continuation_prob' => $contOpp > 0 ? round($contCount / $contOpp, 4) : 0.50,
            'breakout_followthrough' => $brkTotal > 0 ? round($brkSuccess / $brkTotal, 4) : 0.45,
            'target_hits' => $targetHits,
            'sl_hits' => $slHits,
            'timeouts' => $timeouts,
            'timeout_rate' => $totalBarsEvaluated > 0 ? round($timeouts / $totalBarsEvaluated, 4) : 0.40,
            'mean_horizon_return_pct' => $totalBarsEvaluated > 0 ? round($this->statisticsMath->mean($horizonReturns), 4) : 0.0,
        ];
    }
}
