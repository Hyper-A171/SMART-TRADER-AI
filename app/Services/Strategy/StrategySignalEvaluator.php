<?php

namespace App\Services\Strategy;

use App\Models\TradingStrategy;
use App\Services\Math\TechnicalIndicatorService;
use InvalidArgumentException;

/**
 * Evaluates deterministic, explainable rule-based NSE trading signals over OHLCV candles.
 */
class StrategySignalEvaluator
{
    public function __construct(
        private readonly TechnicalIndicatorService $indicatorService,
    ) {}

    /**
     * Pre-compute indicator series once for O(N) backtesting and live signal evaluation.
     *
     * @param  array<int, array{candle_time: string, open: float, high: float, low: float, close: float, volume: int}>  $candles
     * @return array<string, mixed>
     */
    public function computeIndicatorSeries(array $candles): array
    {
        $count = count($candles);
        $closes = array_column($candles, 'close');
        $volumes = array_column($candles, 'volume');

        return [
            'sma_20' => $count >= 20 ? $this->indicatorService->sma($closes, 20) : array_fill(0, $count, null),
            'ema_9' => $count >= 9 ? $this->indicatorService->ema($closes, 9) : array_fill(0, $count, null),
            'ema_21' => $count >= 21 ? $this->indicatorService->ema($closes, 21) : array_fill(0, $count, null),
            'rsi_14' => $count >= 15 ? $this->indicatorService->rsi($closes, 14) : array_fill(0, $count, null),
            'vwap' => $count >= 1 ? $this->indicatorService->vwap($candles, resetDaily: true) : [],
            'atr_14' => $count >= 14 ? $this->indicatorService->atr($candles, 14) : array_fill(0, $count, null),
            'adx_14' => $count >= 28
                ? $this->indicatorService->adx($candles, 14)
                : ['adx' => array_fill(0, $count, null), 'plus_di' => array_fill(0, $count, null), 'minus_di' => array_fill(0, $count, null)],
            'bollinger' => $count >= 20
                ? $this->indicatorService->bollingerBands($closes, 20, 2.0)
                : ['upper' => array_fill(0, $count, null), 'middle' => array_fill(0, $count, null), 'lower' => array_fill(0, $count, null), 'bandwidth' => array_fill(0, $count, null)],
            'rvol_20' => $count >= 21 ? $this->indicatorService->relativeVolume($volumes, 20) : array_fill(0, $count, null),
        ];
    }

    /**
     * Evaluate a strategy at the latest (or specified) candle index.
     *
     * @param  array<int, array{candle_time: string, open: float, high: float, low: float, close: float, volume: int}>  $candles
     * @return array{
     *     action: string,
     *     entry_price: float,
     *     stop_loss_price: ?float,
     *     target_price: ?float,
     *     confidence: float,
     *     reasons: array<int, string>,
     *     indicators: array<string, ?float>,
     *     candle_time: ?string
     * }
     */
    public function evaluate(TradingStrategy $strategy, array $candles, ?int $index = null): array
    {
        if ($candles === []) {
            throw new InvalidArgumentException('At least one candle is required for signal evaluation.');
        }

        $indicators = $this->computeIndicatorSeries($candles);
        $targetIdx = $index ?? (count($candles) - 1);

        return $this->evaluateAtIndex($strategy, $candles, $indicators, $targetIdx);
    }

    /**
     * Evaluate a strategy at a specific bar index using pre-computed indicator series.
     *
     * @param  array<int, array{candle_time: string, open: float, high: float, low: float, close: float, volume: int}>  $candles
     * @param  array<string, mixed>  $indicators
     * @return array{
     *     action: string,
     *     entry_price: float,
     *     stop_loss_price: ?float,
     *     target_price: ?float,
     *     confidence: float,
     *     reasons: array<int, string>,
     *     indicators: array<string, ?float>,
     *     candle_time: ?string
     * }
     */
    public function evaluateAtIndex(
        TradingStrategy $strategy,
        array $candles,
        array $indicators,
        int $idx,
    ): array {
        $candle = $candles[$idx] ?? null;
        if ($candle === null) {
            throw new InvalidArgumentException('Invalid candle index for signal evaluation.');
        }

        $close = (float) $candle['close'];
        $snapshot = [
            'close' => $close,
            'sma_20' => $indicators['sma_20'][$idx] ?? null,
            'ema_9' => $indicators['ema_9'][$idx] ?? null,
            'ema_21' => $indicators['ema_21'][$idx] ?? null,
            'rsi_14' => $indicators['rsi_14'][$idx] ?? null,
            'vwap' => $indicators['vwap'][$idx] ?? null,
            'atr_14' => $indicators['atr_14'][$idx] ?? null,
            'adx_14' => $indicators['adx_14']['adx'][$idx] ?? null,
            'plus_di' => $indicators['adx_14']['plus_di'][$idx] ?? null,
            'minus_di' => $indicators['adx_14']['minus_di'][$idx] ?? null,
            'bb_upper' => $indicators['bollinger']['upper'][$idx] ?? null,
            'bb_middle' => $indicators['bollinger']['middle'][$idx] ?? null,
            'bb_lower' => $indicators['bollinger']['lower'][$idx] ?? null,
            'rvol_20' => $indicators['rvol_20'][$idx] ?? null,
        ];

        $params = $strategy->parameters ?? [];

        return match ($strategy->code) {
            'EMA_RSI_MOMENTUM' => $this->evaluateEmaRsiMomentum($close, $candle['candle_time'] ?? null, $snapshot, $params),
            'BOLLINGER_MEAN_REVERSION' => $this->evaluateBollingerMeanReversion($close, $candle['candle_time'] ?? null, $snapshot, $params),
            'SMA_ADX_BREAKOUT' => $this->evaluateSmaAdxBreakout($close, $candle['candle_time'] ?? null, $snapshot, $params),
            default => $this->hold($close, $candle['candle_time'] ?? null, $snapshot, ['Unknown strategy code: '.$strategy->code]),
        };
    }

    /**
     * @param  array<string, ?float>  $snap
     * @param  array<string, mixed>  $params
     */
    private function evaluateEmaRsiMomentum(float $close, ?string $candleTime, array $snap, array $params): array
    {
        if ($snap['ema_9'] === null || $snap['ema_21'] === null || $snap['rsi_14'] === null) {
            return $this->hold($close, $candleTime, $snap, ['Insufficient bars for EMA(9/21) and RSI(14).']);
        }

        $rsiMin = (float) ($params['rsi_min'] ?? 50.0);
        $rsiMax = (float) ($params['rsi_max'] ?? 70.0);
        $atrMult = (float) ($params['atr_sl_multiplier'] ?? 1.5);
        $rewardRatio = (float) ($params['reward_ratio'] ?? 2.0);
        $referenceFilter = $snap['vwap'] ?? $snap['sma_20'] ?? $close;

        if ($snap['ema_9'] > $snap['ema_21'] && $snap['rsi_14'] >= $rsiMin && $snap['rsi_14'] <= $rsiMax && $close >= $referenceFilter) {
            $atr = max($close * 0.008, (float) ($snap['atr_14'] ?? ($close * 0.012)));
            $risk = round($atr * $atrMult, 2);
            $sl = round(max(0.05, $close - $risk), 2);
            $target = round($close + ($risk * $rewardRatio), 2);

            return [
                'action' => 'BUY',
                'entry_price' => $close,
                'stop_loss_price' => $sl,
                'target_price' => $target,
                'confidence' => 0.72,
                'reasons' => [
                    sprintf('EMA(9) %.2f > EMA(21) %.2f', $snap['ema_9'], $snap['ema_21']),
                    sprintf('RSI(14) %.2f within [%.0f, %.0f]', $snap['rsi_14'], $rsiMin, $rsiMax),
                    sprintf('Close %.2f >= trend filter %.2f', $close, $referenceFilter),
                ],
                'indicators' => $snap,
                'candle_time' => $candleTime,
            ];
        }

        if ($snap['ema_9'] < $snap['ema_21'] || $snap['rsi_14'] > 75.0) {
            return [
                'action' => 'SELL',
                'entry_price' => $close,
                'stop_loss_price' => null,
                'target_price' => null,
                'confidence' => 0.68,
                'reasons' => [
                    $snap['ema_9'] < $snap['ema_21']
                        ? sprintf('Bearish EMA cross (EMA9 %.2f < EMA21 %.2f)', $snap['ema_9'], $snap['ema_21'])
                        : sprintf('RSI(14) overbought exit (%.2f > 75)', $snap['rsi_14']),
                ],
                'indicators' => $snap,
                'candle_time' => $candleTime,
            ];
        }

        return $this->hold($close, $candleTime, $snap, ['No EMA/RSI momentum trigger.']);
    }

    /**
     * @param  array<string, ?float>  $snap
     * @param  array<string, mixed>  $params
     */
    private function evaluateBollingerMeanReversion(float $close, ?string $candleTime, array $snap, array $params): array
    {
        if ($snap['bb_lower'] === null || $snap['bb_middle'] === null || $snap['rsi_14'] === null) {
            return $this->hold($close, $candleTime, $snap, ['Insufficient bars for Bollinger(20,2) and RSI(14).']);
        }

        $rsiMax = (float) ($params['rsi_entry_max'] ?? 38.0);
        $adxMax = (float) ($params['adx_max'] ?? 30.0);
        $atrMult = (float) ($params['atr_sl_multiplier'] ?? 1.5);
        $adxOk = $snap['adx_14'] === null || $snap['adx_14'] <= $adxMax;

        if ($close <= ($snap['bb_lower'] * 1.005) && $snap['rsi_14'] <= $rsiMax && $adxOk) {
            $atr = max($close * 0.008, (float) ($snap['atr_14'] ?? ($close * 0.012)));
            $sl = round(max(0.05, $close - ($atr * $atrMult)), 2);
            $target = round(max($close * 1.01, (float) $snap['bb_middle']), 2);

            return [
                'action' => 'BUY',
                'entry_price' => $close,
                'stop_loss_price' => $sl,
                'target_price' => $target,
                'confidence' => 0.70,
                'reasons' => [
                    sprintf('Close %.2f near/below BB Lower %.2f', $close, $snap['bb_lower']),
                    sprintf('Oversold RSI(14) %.2f <= %.0f', $snap['rsi_14'], $rsiMax),
                ],
                'indicators' => $snap,
                'candle_time' => $candleTime,
            ];
        }

        if ($close >= $snap['bb_middle'] || $snap['rsi_14'] >= 65.0) {
            return [
                'action' => 'SELL',
                'entry_price' => $close,
                'stop_loss_price' => null,
                'target_price' => null,
                'confidence' => 0.65,
                'reasons' => [
                    $close >= $snap['bb_middle']
                        ? sprintf('Mean reversion target reached (Close %.2f >= BB Mid %.2f)', $close, $snap['bb_middle'])
                        : sprintf('RSI(14) recovered to %.2f (>= 65)', $snap['rsi_14']),
                ],
                'indicators' => $snap,
                'candle_time' => $candleTime,
            ];
        }

        return $this->hold($close, $candleTime, $snap, ['Waiting for oversold Bollinger setup.']);
    }

    /**
     * @param  array<string, ?float>  $snap
     * @param  array<string, mixed>  $params
     */
    private function evaluateSmaAdxBreakout(float $close, ?string $candleTime, array $snap, array $params): array
    {
        if ($snap['sma_20'] === null || $snap['adx_14'] === null || $snap['rvol_20'] === null) {
            return $this->hold($close, $candleTime, $snap, ['Insufficient bars for SMA(20), ADX(14), and RVOL(20).']);
        }

        $adxMin = (float) ($params['adx_min'] ?? 20.0);
        $rvolMin = (float) ($params['rvol_min'] ?? 1.2);
        $atrMult = (float) ($params['atr_sl_multiplier'] ?? 2.0);
        $rewardRatio = (float) ($params['reward_ratio'] ?? 2.5);

        if ($close > $snap['sma_20'] && $snap['adx_14'] >= $adxMin && $snap['plus_di'] > $snap['minus_di'] && $snap['rvol_20'] >= $rvolMin) {
            $atr = max($close * 0.008, (float) ($snap['atr_14'] ?? ($close * 0.015)));
            $risk = round($atr * $atrMult, 2);
            $sl = round(max(0.05, $close - $risk), 2);
            $target = round($close + ($risk * $rewardRatio), 2);

            return [
                'action' => 'BUY',
                'entry_price' => $close,
                'stop_loss_price' => $sl,
                'target_price' => $target,
                'confidence' => 0.74,
                'reasons' => [
                    sprintf('Close %.2f > SMA(20) %.2f', $close, $snap['sma_20']),
                    sprintf('ADX(14) %.2f >= %.0f with +DI > -DI', $snap['adx_14'], $adxMin),
                    sprintf('Relative Volume %.2fx >= %.2fx', $snap['rvol_20'], $rvolMin),
                ],
                'indicators' => $snap,
                'candle_time' => $candleTime,
            ];
        }

        if ($close < $snap['sma_20'] || $snap['minus_di'] > $snap['plus_di']) {
            return [
                'action' => 'SELL',
                'entry_price' => $close,
                'stop_loss_price' => null,
                'target_price' => null,
                'confidence' => 0.66,
                'reasons' => ['Trend breakout invalidated (Close < SMA20 or -DI > +DI).'],
                'indicators' => $snap,
                'candle_time' => $candleTime,
            ];
        }

        return $this->hold($close, $candleTime, $snap, ['No SMA/ADX breakout trigger.']);
    }

    /**
     * @param  array<string, ?float>  $snap
     * @param  array<int, string>  $reasons
     * @return array{
     *     action: string,
     *     entry_price: float,
     *     stop_loss_price: ?float,
     *     target_price: ?float,
     *     confidence: float,
     *     reasons: array<int, string>,
     *     indicators: array<string, ?float>,
     *     candle_time: ?string
     * }
     */
    private function hold(float $close, ?string $candleTime, array $snap, array $reasons): array
    {
        return [
            'action' => 'HOLD',
            'entry_price' => $close,
            'stop_loss_price' => null,
            'target_price' => null,
            'confidence' => 0.0,
            'reasons' => $reasons,
            'indicators' => $snap,
            'candle_time' => $candleTime,
        ];
    }
}
