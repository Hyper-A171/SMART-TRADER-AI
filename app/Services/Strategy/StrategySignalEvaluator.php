<?php

namespace App\Services\Strategy;

use App\Models\TradingStrategy;
use App\Services\Math\TechnicalIndicatorService;
use InvalidArgumentException;

/**
 * Evaluates deterministic, explainable rule-based NSE trading signals over OHLCV candles
 * using validated strategy-specific indicator parameters.
 */
class StrategySignalEvaluator
{
    public function __construct(
        private readonly TechnicalIndicatorService $indicatorService,
    ) {}

    /**
     * Supported parameter definitions and valid bounds for each strategy code.
     *
     * @return array<string, array{type: 'int'|'float', min: int|float, max: int|float, default: int|float}>
     */
    public function supportedParameterSchema(string $code): array
    {
        return match ($code) {
            'EMA_RSI_MOMENTUM' => [
                'ema_fast' => ['type' => 'int', 'min' => 2, 'max' => 100, 'default' => 9],
                'ema_slow' => ['type' => 'int', 'min' => 3, 'max' => 200, 'default' => 21],
                'rsi_period' => ['type' => 'int', 'min' => 2, 'max' => 50, 'default' => 14],
                'rsi_min' => ['type' => 'float', 'min' => 1.0, 'max' => 98.0, 'default' => 50.0],
                'rsi_max' => ['type' => 'float', 'min' => 2.0, 'max' => 99.0, 'default' => 70.0],
                'atr_sl_multiplier' => ['type' => 'float', 'min' => 0.2, 'max' => 10.0, 'default' => 1.5],
                'reward_ratio' => ['type' => 'float', 'min' => 0.5, 'max' => 10.0, 'default' => 2.0],
            ],
            'BOLLINGER_MEAN_REVERSION' => [
                'bb_period' => ['type' => 'int', 'min' => 2, 'max' => 100, 'default' => 20],
                'bb_stddev' => ['type' => 'float', 'min' => 0.5, 'max' => 5.0, 'default' => 2.0],
                'rsi_period' => ['type' => 'int', 'min' => 2, 'max' => 50, 'default' => 14],
                'rsi_entry_max' => ['type' => 'float', 'min' => 5.0, 'max' => 80.0, 'default' => 38.0],
                'adx_max' => ['type' => 'float', 'min' => 5.0, 'max' => 80.0, 'default' => 30.0],
                'atr_sl_multiplier' => ['type' => 'float', 'min' => 0.2, 'max' => 10.0, 'default' => 1.5],
            ],
            'SMA_ADX_BREAKOUT' => [
                'sma_period' => ['type' => 'int', 'min' => 2, 'max' => 200, 'default' => 20],
                'adx_period' => ['type' => 'int', 'min' => 2, 'max' => 50, 'default' => 14],
                'adx_min' => ['type' => 'float', 'min' => 5.0, 'max' => 80.0, 'default' => 20.0],
                'rvol_min' => ['type' => 'float', 'min' => 0.1, 'max' => 10.0, 'default' => 1.2],
                'atr_sl_multiplier' => ['type' => 'float', 'min' => 0.2, 'max' => 10.0, 'default' => 2.0],
                'reward_ratio' => ['type' => 'float', 'min' => 0.5, 'max' => 10.0, 'default' => 2.5],
            ],
            default => throw new InvalidArgumentException(sprintf('Unsupported strategy code: %s.', $code)),
        };
    }

    /**
     * Validate and resolve strategy parameters strictly, rejecting unsupported keys or invalid bounds.
     *
     * @param  array<string, mixed>  $rawParams
     * @return array<string, int|float>
     */
    public function validateParametersForCode(string $code, array $rawParams): array
    {
        $schema = $this->supportedParameterSchema($code);

        $unsupported = array_diff(array_keys($rawParams), array_keys($schema));
        if ($unsupported !== []) {
            throw new InvalidArgumentException(sprintf(
                'Unsupported parameter(s) [%s] for strategy %s.',
                implode(', ', $unsupported),
                $code
            ));
        }

        $resolved = [];
        foreach ($schema as $key => $spec) {
            $value = $rawParams[$key] ?? $spec['default'];
            if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
                throw new InvalidArgumentException(sprintf('Parameter "%s" for %s must be numeric.', $key, $code));
            }

            if ($spec['type'] === 'int') {
                if (is_string($value) && (float) $value !== floor((float) $value)) {
                    throw new InvalidArgumentException(sprintf('Parameter "%s" for %s must be an integer.', $key, $code));
                }
                if (is_float($value) && $value !== floor($value)) {
                    throw new InvalidArgumentException(sprintf('Parameter "%s" for %s must be an integer.', $key, $code));
                }
                $typed = (int) $value;
            } else {
                $typed = (float) $value;
                if (! is_finite($typed)) {
                    throw new InvalidArgumentException(sprintf('Parameter "%s" for %s must be finite.', $key, $code));
                }
            }

            if ($typed < $spec['min'] || $typed > $spec['max']) {
                throw new InvalidArgumentException(sprintf(
                    'Parameter "%s" (%.4g) for %s must be between %.4g and %.4g.',
                    $key,
                    (float) $typed,
                    $code,
                    (float) $spec['min'],
                    (float) $spec['max']
                ));
            }

            $resolved[$key] = $typed;
        }

        if ($code === 'EMA_RSI_MOMENTUM') {
            if ($resolved['ema_fast'] >= $resolved['ema_slow']) {
                throw new InvalidArgumentException(sprintf(
                    'EMA fast period (%d) must be strictly less than EMA slow period (%d).',
                    $resolved['ema_fast'],
                    $resolved['ema_slow']
                ));
            }
            if ($resolved['rsi_min'] >= $resolved['rsi_max']) {
                throw new InvalidArgumentException(sprintf(
                    'RSI minimum (%.2f) must be strictly less than RSI maximum (%.2f).',
                    $resolved['rsi_min'],
                    $resolved['rsi_max']
                ));
            }
        }

        return $resolved;
    }

    /**
     * Validate and resolve parameters on a TradingStrategy model.
     *
     * @return array<string, int|float>
     */
    public function validateAndResolveParameters(TradingStrategy $strategy): array
    {
        return $this->validateParametersForCode((string) $strategy->code, $strategy->parameters ?? []);
    }

    /**
     * Minimum candle bars required before all indicators for the strategy are non-null.
     */
    public function warmupBarsRequired(TradingStrategy $strategy): int
    {
        $params = $this->validateAndResolveParameters($strategy);

        return match ($strategy->code) {
            'EMA_RSI_MOMENTUM' => max((int) $params['ema_slow'], (int) $params['rsi_period'] + 1, 14),
            'BOLLINGER_MEAN_REVERSION' => max((int) $params['bb_period'], (int) $params['rsi_period'] + 1, 28),
            'SMA_ADX_BREAKOUT' => max((int) $params['sma_period'], (int) $params['adx_period'] * 2, 21),
            default => 28,
        };
    }

    /**
     * Pre-compute indicator series once for O(N) backtesting and live signal evaluation,
     * honoring the strategy's configured periods and timeframe-appropriate VWAP.
     *
     * @param  array<int, array{candle_time: string, open: float, high: float, low: float, close: float, volume: int}>  $candles
     * @return array<string, mixed>
     */
    public function computeIndicatorSeries(
        array $candles,
        ?TradingStrategy $strategy = null,
        string $timeframe = '15m',
    ): array {
        $count = count($candles);
        $closes = array_column($candles, 'close');
        $volumes = array_column($candles, 'volume');
        $params = $strategy !== null ? $this->validateAndResolveParameters($strategy) : [];

        $smaPeriod = (int) ($params['sma_period'] ?? 20);
        $emaFastPeriod = (int) ($params['ema_fast'] ?? 9);
        $emaSlowPeriod = (int) ($params['ema_slow'] ?? 21);
        $rsiPeriod = (int) ($params['rsi_period'] ?? 14);
        $bbPeriod = (int) ($params['bb_period'] ?? 20);
        $bbStdDev = (float) ($params['bb_stddev'] ?? 2.0);
        $adxPeriod = (int) ($params['adx_period'] ?? 14);
        $dailyRollingPeriod = (int) config('trading.daily_vwap_rolling_period', 20);

        $smaSeries = $count >= $smaPeriod ? $this->indicatorService->sma($closes, $smaPeriod) : array_fill(0, $count, null);
        $emaFastSeries = $count >= $emaFastPeriod ? $this->indicatorService->ema($closes, $emaFastPeriod) : array_fill(0, $count, null);
        $emaSlowSeries = $count >= $emaSlowPeriod ? $this->indicatorService->ema($closes, $emaSlowPeriod) : array_fill(0, $count, null);
        $rsiSeries = $count >= ($rsiPeriod + 1) ? $this->indicatorService->rsi($closes, $rsiPeriod) : array_fill(0, $count, null);
        $adxSeries = $count >= ($adxPeriod * 2)
            ? $this->indicatorService->adx($candles, $adxPeriod)
            : ['adx' => array_fill(0, $count, null), 'plus_di' => array_fill(0, $count, null), 'minus_di' => array_fill(0, $count, null)];
        $bbSeries = $count >= $bbPeriod
            ? $this->indicatorService->bollingerBands($closes, $bbPeriod, $bbStdDev)
            : ['upper' => array_fill(0, $count, null), 'middle' => array_fill(0, $count, null), 'lower' => array_fill(0, $count, null), 'bandwidth' => array_fill(0, $count, null)];
        $macdSeries = $count >= 34
            ? $this->indicatorService->macd($closes, 12, 26, 9)
            : ['macd' => array_fill(0, $count, null), 'signal' => array_fill(0, $count, null), 'histogram' => array_fill(0, $count, null)];

        return [
            'params' => $params,
            'timeframe' => $timeframe,
            'sma' => $smaSeries,
            'sma_20' => $smaPeriod === 20 ? $smaSeries : ($count >= 20 ? $this->indicatorService->sma($closes, 20) : array_fill(0, $count, null)),
            'ema_fast' => $emaFastSeries,
            'ema_slow' => $emaSlowSeries,
            'ema_9' => $emaFastSeries,
            'ema_21' => $emaSlowSeries,
            'rsi' => $rsiSeries,
            'rsi_14' => $rsiSeries,
            'macd' => $macdSeries,
            'vwap' => $count >= 1 ? $this->indicatorService->vwapForTimeframe($candles, $timeframe, $dailyRollingPeriod) : [],
            'atr_14' => $count >= 14 ? $this->indicatorService->atr($candles, 14) : array_fill(0, $count, null),
            'adx' => $adxSeries,
            'adx_14' => $adxSeries,
            'bollinger' => $bbSeries,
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
    public function evaluate(
        TradingStrategy $strategy,
        array $candles,
        ?int $index = null,
        string $timeframe = '15m',
    ): array {
        if ($candles === []) {
            throw new InvalidArgumentException('At least one candle is required for signal evaluation.');
        }

        $indicators = $this->computeIndicatorSeries($candles, $strategy, $timeframe);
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

        $params = $this->validateAndResolveParameters($strategy);
        $close = (float) $candle['close'];

        $snapshot = [
            'close' => $close,
            'sma' => $indicators['sma'][$idx] ?? ($indicators['sma_20'][$idx] ?? null),
            'sma_20' => $indicators['sma_20'][$idx] ?? null,
            'ema_fast' => $indicators['ema_fast'][$idx] ?? ($indicators['ema_9'][$idx] ?? null),
            'ema_slow' => $indicators['ema_slow'][$idx] ?? ($indicators['ema_21'][$idx] ?? null),
            'rsi' => $indicators['rsi'][$idx] ?? ($indicators['rsi_14'][$idx] ?? null),
            'vwap' => $indicators['vwap'][$idx] ?? null,
            'atr_14' => $indicators['atr_14'][$idx] ?? null,
            'adx' => $indicators['adx']['adx'][$idx] ?? ($indicators['adx_14']['adx'][$idx] ?? null),
            'plus_di' => $indicators['adx']['plus_di'][$idx] ?? ($indicators['adx_14']['plus_di'][$idx] ?? null),
            'minus_di' => $indicators['adx']['minus_di'][$idx] ?? ($indicators['adx_14']['minus_di'][$idx] ?? null),
            'bb_upper' => $indicators['bollinger']['upper'][$idx] ?? null,
            'bb_middle' => $indicators['bollinger']['middle'][$idx] ?? null,
            'bb_lower' => $indicators['bollinger']['lower'][$idx] ?? null,
            'macd' => $indicators['macd']['macd'][$idx] ?? null,
            'macd_signal' => $indicators['macd']['signal'][$idx] ?? null,
            'macd_histogram' => $indicators['macd']['histogram'][$idx] ?? null,
            'rvol_20' => $indicators['rvol_20'][$idx] ?? null,
        ];

        return match ($strategy->code) {
            'EMA_RSI_MOMENTUM' => $this->evaluateEmaRsiMomentum($close, $candle['candle_time'] ?? null, $snapshot, $params),
            'BOLLINGER_MEAN_REVERSION' => $this->evaluateBollingerMeanReversion($close, $candle['candle_time'] ?? null, $snapshot, $params),
            'SMA_ADX_BREAKOUT' => $this->evaluateSmaAdxBreakout($close, $candle['candle_time'] ?? null, $snapshot, $params),
            default => $this->hold($close, $candle['candle_time'] ?? null, $snapshot, ['Unknown strategy code: '.$strategy->code]),
        };
    }

    /**
     * @param  array<string, ?float>  $snap
     * @param  array<string, int|float>  $params
     */
    private function evaluateEmaRsiMomentum(float $close, ?string $candleTime, array $snap, array $params): array
    {
        $emaFastPeriod = (int) $params['ema_fast'];
        $emaSlowPeriod = (int) $params['ema_slow'];
        $rsiPeriod = (int) $params['rsi_period'];

        if ($snap['ema_fast'] === null || $snap['ema_slow'] === null || $snap['rsi'] === null) {
            return $this->hold(
                $close,
                $candleTime,
                $snap,
                [sprintf('Insufficient bars for EMA(%d/%d) and RSI(%d).', $emaFastPeriod, $emaSlowPeriod, $rsiPeriod)]
            );
        }

        $rsiMin = (float) $params['rsi_min'];
        $rsiMax = (float) $params['rsi_max'];
        $atrMult = (float) $params['atr_sl_multiplier'];
        $rewardRatio = (float) $params['reward_ratio'];
        $referenceFilter = $snap['vwap'] ?? $snap['sma_20'] ?? null;

        $satisfied = [];
        $rejected = [];

        $emaCond = sprintf('EMA(%d) %.2f > EMA(%d) %.2f', $emaFastPeriod, $snap['ema_fast'], $emaSlowPeriod, $snap['ema_slow']);
        if ($snap['ema_fast'] > $snap['ema_slow']) {
            $satisfied[] = $emaCond;
        } else {
            $rejected[] = $emaCond.' (failed)';
        }

        $rsiCond = sprintf('RSI(%d) %.2f within [%.0f, %.0f]', $rsiPeriod, $snap['rsi'], $rsiMin, $rsiMax);
        if ($snap['rsi'] >= $rsiMin && $snap['rsi'] <= $rsiMax) {
            $satisfied[] = $rsiCond;
        } else {
            $rejected[] = $rsiCond.' (failed)';
        }

        $vwapCond = $referenceFilter === null ? 'VWAP and SMA20 unavailable' : sprintf('Close %.2f >= VWAP/trend filter %.2f', $close, $referenceFilter);
        if ($referenceFilter !== null && $close >= $referenceFilter) {
            $satisfied[] = $vwapCond;
        } else {
            $rejected[] = $vwapCond.' (failed)';
        }

        if ($snap['ema_fast'] > $snap['ema_slow'] && $snap['rsi'] >= $rsiMin && $snap['rsi'] <= $rsiMax && $referenceFilter !== null && $close >= $referenceFilter) {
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
                'reasons' => $satisfied,
                'conditions_satisfied' => $satisfied,
                'conditions_rejected' => $rejected,
                'indicators' => $snap,
                'candle_time' => $candleTime,
            ];
        }

        if ($snap['ema_fast'] < $snap['ema_slow'] || $snap['rsi'] > 75.0) {
            $sellReason = $snap['ema_fast'] < $snap['ema_slow']
                ? sprintf('Bearish EMA cross (EMA%d %.2f < EMA%d %.2f)', $emaFastPeriod, $snap['ema_fast'], $emaSlowPeriod, $snap['ema_slow'])
                : sprintf('RSI(%d) overbought exit (%.2f > 75)', $rsiPeriod, $snap['rsi']);

            return [
                'action' => 'SELL',
                'entry_price' => $close,
                'stop_loss_price' => null,
                'target_price' => null,
                'confidence' => 0.68,
                'reasons' => [$sellReason],
                'conditions_satisfied' => [$sellReason],
                'conditions_rejected' => $rejected,
                'indicators' => $snap,
                'candle_time' => $candleTime,
            ];
        }

        return $this->hold($close, $candleTime, $snap, ['No EMA/RSI momentum trigger.'], $satisfied, $rejected);
    }

    /**
     * @param  array<string, ?float>  $snap
     * @param  array<string, int|float>  $params
     */
    private function evaluateBollingerMeanReversion(float $close, ?string $candleTime, array $snap, array $params): array
    {
        $bbPeriod = (int) $params['bb_period'];
        $bbStd = (float) $params['bb_stddev'];
        $rsiPeriod = (int) $params['rsi_period'];

        if ($snap['bb_lower'] === null || $snap['bb_middle'] === null || $snap['rsi'] === null) {
            return $this->hold(
                $close,
                $candleTime,
                $snap,
                [sprintf('Insufficient bars for Bollinger(%d, %.1f) and RSI(%d).', $bbPeriod, $bbStd, $rsiPeriod)]
            );
        }

        $rsiMax = (float) $params['rsi_entry_max'];
        $adxMax = (float) $params['adx_max'];
        $atrMult = (float) $params['atr_sl_multiplier'];
        $adxOk = $snap['adx'] !== null && $snap['adx'] <= $adxMax;

        $satisfied = [];
        $rejected = [];

        $bbCond = sprintf('Close %.2f near/below BB(%d,%.1f) Lower %.2f', $close, $bbPeriod, $bbStd, $snap['bb_lower']);
        if ($close <= ($snap['bb_lower'] * 1.005)) {
            $satisfied[] = $bbCond;
        } else {
            $rejected[] = $bbCond.' (failed)';
        }

        $rsiCond = sprintf('Oversold RSI(%d) %.2f <= %.0f', $rsiPeriod, $snap['rsi'], $rsiMax);
        if ($snap['rsi'] <= $rsiMax) {
            $satisfied[] = $rsiCond;
        } else {
            $rejected[] = $rsiCond.' (failed)';
        }

        $adxCond = $snap['adx'] === null ? 'ADX unavailable' : sprintf('Non-trending ADX %.2f <= %.0f', (float) ($snap['adx'] ?? 0.0), $adxMax);
        if ($adxOk) {
            $satisfied[] = $adxCond;
        } else {
            $rejected[] = $adxCond.' (failed)';
        }

        if ($close <= ($snap['bb_lower'] * 1.005) && $snap['rsi'] <= $rsiMax && $adxOk) {
            $atr = max($close * 0.008, (float) ($snap['atr_14'] ?? ($close * 0.012)));
            $sl = round(max(0.05, $close - ($atr * $atrMult)), 2);
            $target = round(max($close * 1.01, (float) $snap['bb_middle']), 2);

            return [
                'action' => 'BUY',
                'entry_price' => $close,
                'stop_loss_price' => $sl,
                'target_price' => $target,
                'confidence' => 0.70,
                'reasons' => $satisfied,
                'conditions_satisfied' => $satisfied,
                'conditions_rejected' => $rejected,
                'indicators' => $snap,
                'candle_time' => $candleTime,
            ];
        }

        if ($close >= $snap['bb_middle'] || $snap['rsi'] >= 65.0) {
            $sellReason = $close >= $snap['bb_middle']
                ? sprintf('Mean reversion target reached (Close %.2f >= BB Mid %.2f)', $close, $snap['bb_middle'])
                : sprintf('RSI(%d) recovered to %.2f (>= 65)', $rsiPeriod, $snap['rsi']);

            return [
                'action' => 'SELL',
                'entry_price' => $close,
                'stop_loss_price' => null,
                'target_price' => null,
                'confidence' => 0.65,
                'reasons' => [$sellReason],
                'conditions_satisfied' => [$sellReason],
                'conditions_rejected' => $rejected,
                'indicators' => $snap,
                'candle_time' => $candleTime,
            ];
        }

        return $this->hold($close, $candleTime, $snap, ['Waiting for oversold Bollinger setup.'], $satisfied, $rejected);
    }

    /**
     * @param  array<string, ?float>  $snap
     * @param  array<string, int|float>  $params
     */
    private function evaluateSmaAdxBreakout(float $close, ?string $candleTime, array $snap, array $params): array
    {
        $smaPeriod = (int) $params['sma_period'];
        $adxPeriod = (int) $params['adx_period'];

        if ($snap['sma'] === null || $snap['adx'] === null || $snap['rvol_20'] === null) {
            return $this->hold(
                $close,
                $candleTime,
                $snap,
                [sprintf('Insufficient bars for SMA(%d), ADX(%d), and RVOL(20).', $smaPeriod, $adxPeriod)]
            );
        }

        $adxMin = (float) $params['adx_min'];
        $rvolMin = (float) $params['rvol_min'];
        $atrMult = (float) $params['atr_sl_multiplier'];
        $rewardRatio = (float) $params['reward_ratio'];

        $satisfied = [];
        $rejected = [];

        $smaCond = sprintf('Close %.2f > SMA(%d) %.2f', $close, $smaPeriod, $snap['sma']);
        if ($close > $snap['sma']) {
            $satisfied[] = $smaCond;
        } else {
            $rejected[] = $smaCond.' (failed)';
        }

        $adxCond = sprintf('ADX(%d) %.2f >= %.0f with +DI > -DI', $adxPeriod, $snap['adx'], $adxMin);
        if ($snap['adx'] >= $adxMin && $snap['plus_di'] > $snap['minus_di']) {
            $satisfied[] = $adxCond;
        } else {
            $rejected[] = $adxCond.' (failed)';
        }

        $rvolCond = sprintf('Relative Volume %.2fx >= %.2fx', $snap['rvol_20'], $rvolMin);
        if ($snap['rvol_20'] >= $rvolMin) {
            $satisfied[] = $rvolCond;
        } else {
            $rejected[] = $rvolCond.' (failed)';
        }

        if ($close > $snap['sma'] && $snap['adx'] >= $adxMin && $snap['plus_di'] > $snap['minus_di'] && $snap['rvol_20'] >= $rvolMin) {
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
                'reasons' => $satisfied,
                'conditions_satisfied' => $satisfied,
                'conditions_rejected' => $rejected,
                'indicators' => $snap,
                'candle_time' => $candleTime,
            ];
        }

        if ($close < $snap['sma'] || $snap['minus_di'] > $snap['plus_di']) {
            $sellReason = sprintf('Trend breakout invalidated (Close < SMA(%d) or -DI > +DI).', $smaPeriod);

            return [
                'action' => 'SELL',
                'entry_price' => $close,
                'stop_loss_price' => null,
                'target_price' => null,
                'confidence' => 0.66,
                'reasons' => [$sellReason],
                'conditions_satisfied' => [$sellReason],
                'conditions_rejected' => $rejected,
                'indicators' => $snap,
                'candle_time' => $candleTime,
            ];
        }

        return $this->hold($close, $candleTime, $snap, ['No SMA/ADX breakout trigger.'], $satisfied, $rejected);
    }

    /**
     * @param  array<string, ?float>  $snap
     * @param  array<int, string>  $reasons
     * @param  array<int, string>  $satisfied
     * @param  array<int, string>  $rejected
     * @return array{
     *     action: string,
     *     entry_price: float,
     *     stop_loss_price: ?float,
     *     target_price: ?float,
     *     confidence: float,
     *     reasons: array<int, string>,
     *     conditions_satisfied: array<int, string>,
     *     conditions_rejected: array<int, string>,
     *     indicators: array<string, ?float>,
     *     candle_time: ?string
     * }
     */
    private function hold(
        float $close,
        ?string $candleTime,
        array $snap,
        array $reasons,
        array $satisfied = [],
        array $rejected = [],
    ): array {
        return [
            'action' => 'HOLD',
            'entry_price' => $close,
            'stop_loss_price' => null,
            'target_price' => null,
            'confidence' => 0.0,
            'reasons' => $reasons,
            'conditions_satisfied' => $satisfied,
            'conditions_rejected' => $rejected,
            'indicators' => $snap,
            'candle_time' => $candleTime,
        ];
    }
}
