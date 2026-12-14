<?php

namespace App\Services\Math;

use InvalidArgumentException;

/**
 * Technical indicator mathematical engine with validated OHLCV inputs and documented formulas.
 */
class TechnicalIndicatorService
{
    public function __construct(
        private readonly StatisticsMathService $stats,
    ) {}

    /**
     * Simple Moving Average (SMA).
     *
     * Formula: SMA_t = (1 / period) * sum(close_{t-period+1 .. t})
     *
     * @param  array<int, float|int>  $closes
     * @return array<int, ?float>
     */
    public function sma(array $closes, int $period = 20): array
    {
        if ($period < 1) {
            throw new InvalidArgumentException('SMA period must be at least 1.');
        }

        $series = $this->stats->normalizeNumericSeries($closes, $period, "SMA({$period})");
        $count = count($series);
        $result = array_fill(0, $count, null);

        $rollingSum = 0.0;
        for ($i = 0; $i < $count; $i++) {
            $rollingSum += $series[$i];
            if ($i >= $period) {
                $rollingSum -= $series[$i - $period];
            }
            if ($i >= $period - 1) {
                $result[$i] = round($rollingSum / $period, 6);
            }
        }

        return $result;
    }

    /**
     * Exponential Moving Average (EMA).
     *
     * Formula:
     * - alpha = 2 / (period + 1)
     * - EMA_{period-1} = SMA_{period-1}
     * - EMA_t = (close_t - EMA_{t-1}) * alpha + EMA_{t-1}
     *
     * @param  array<int, float|int>  $closes
     * @return array<int, ?float>
     */
    public function ema(array $closes, int $period = 20): array
    {
        if ($period < 1) {
            throw new InvalidArgumentException('EMA period must be at least 1.');
        }

        $series = $this->stats->normalizeNumericSeries($closes, $period, "EMA({$period})");
        $count = count($series);
        $result = array_fill(0, $count, null);

        $alpha = 2.0 / ($period + 1);
        $initialSma = array_sum(array_slice($series, 0, $period)) / $period;
        $ema = $initialSma;
        $result[$period - 1] = round($ema, 6);

        for ($i = $period; $i < $count; $i++) {
            $ema = (($series[$i] - $ema) * $alpha) + $ema;
            $result[$i] = round($ema, 6);
        }

        return $result;
    }

    /**
     * Wilder's Relative Strength Index (RSI).
     *
     * Formula:
     * - AvgGain, AvgLoss initialized via SMA over first `period` price changes
     * - Subsequent smoothing: Avg_t = (Avg_{t-1} * (period - 1) + current) / period
     * - RS = AvgGain / AvgLoss; RSI = 100 - (100 / (1 + RS))
     *
     * @param  array<int, float|int>  $closes
     * @return array<int, ?float>
     */
    public function rsi(array $closes, int $period = 14): array
    {
        if ($period < 1) {
            throw new InvalidArgumentException('RSI period must be at least 1.');
        }

        $series = $this->stats->normalizeNumericSeries($closes, $period + 1, "RSI({$period})");
        $count = count($series);
        $result = array_fill(0, $count, null);

        $gainSum = 0.0;
        $lossSum = 0.0;

        for ($i = 1; $i <= $period; $i++) {
            $change = $series[$i] - $series[$i - 1];
            if ($change > 0.0) {
                $gainSum += $change;
            } elseif ($change < 0.0) {
                $lossSum += abs($change);
            }
        }

        $avgGain = $gainSum / $period;
        $avgLoss = $lossSum / $period;
        $result[$period] = $this->computeRsiFromAverages($avgGain, $avgLoss);

        for ($i = $period + 1; $i < $count; $i++) {
            $change = $series[$i] - $series[$i - 1];
            $gain = $change > 0.0 ? $change : 0.0;
            $loss = $change < 0.0 ? abs($change) : 0.0;

            $avgGain = (($avgGain * ($period - 1)) + $gain) / $period;
            $avgLoss = (($avgLoss * ($period - 1)) + $loss) / $period;
            $result[$i] = $this->computeRsiFromAverages($avgGain, $avgLoss);
        }

        return $result;
    }

    /**
     * Moving Average Convergence Divergence (MACD).
     *
     * Formula:
     * - MACD_line = EMA(fast) - EMA(slow)
     * - Signal_line = EMA(MACD_line, signalPeriod)
     * - Histogram = MACD_line - Signal_line
     *
     * @param  array<int, float|int>  $closes
     * @return array{macd: array<int, ?float>, signal: array<int, ?float>, histogram: array<int, ?float>}
     */
    public function macd(
        array $closes,
        int $fastPeriod = 12,
        int $slowPeriod = 26,
        int $signalPeriod = 9,
    ): array {
        if ($fastPeriod < 1 || $slowPeriod < 2 || $signalPeriod < 1) {
            throw new InvalidArgumentException('MACD periods must be positive integers.');
        }

        if ($fastPeriod >= $slowPeriod) {
            throw new InvalidArgumentException('MACD fast period must be strictly less than slow period.');
        }

        $minBars = $slowPeriod + $signalPeriod - 1;
        $series = $this->stats->normalizeNumericSeries($closes, $minBars, 'MACD');
        $count = count($series);

        $fastEma = $this->ema($series, $fastPeriod);
        $slowEma = $this->ema($series, $slowPeriod);

        $macdLine = array_fill(0, $count, null);
        $validMacdValues = [];
        $validMacdIndices = [];

        for ($i = $slowPeriod - 1; $i < $count; $i++) {
            $val = round((float) $fastEma[$i] - (float) $slowEma[$i], 6);
            $macdLine[$i] = $val;
            $validMacdValues[] = $val;
            $validMacdIndices[] = $i;
        }

        $signalValues = $this->ema($validMacdValues, $signalPeriod);
        $signalLine = array_fill(0, $count, null);
        $histogram = array_fill(0, $count, null);

        foreach ($validMacdIndices as $k => $origIdx) {
            if ($signalValues[$k] !== null) {
                $signalLine[$origIdx] = $signalValues[$k];
                $histogram[$origIdx] = round((float) $macdLine[$origIdx] - $signalValues[$k], 6);
            }
        }

        return [
            'macd' => $macdLine,
            'signal' => $signalLine,
            'histogram' => $histogram,
        ];
    }

    /**
     * Volume Weighted Average Price (VWAP).
     *
     * Supports:
     * - Intraday session-reset VWAP (`$resetDaily = true`, `$rollingWindow = null`)
     * - Rolling N-bar VWAP (`$rollingWindow >= 1`, recommended for daily/swing candles)
     *
     * Formula:
     * - TypicalPrice_t = (High_t + Low_t + Close_t) / 3
     * - VWAP_t = sum(TypicalPrice_i * Volume_i) / sum(Volume_i)
     *
     * @param  array<int, array{high: float|int, low: float|int, close: float|int, volume?: float|int|null, candle_time?: string}>  $candles
     * @return array<int, ?float>
     */
    public function vwap(array $candles, bool $resetDaily = true, ?int $rollingWindow = null): array
    {
        if ($rollingWindow !== null && $rollingWindow < 1) {
            throw new InvalidArgumentException('Rolling VWAP window must be at least 1.');
        }

        $normalized = $this->normalizeOhlcvCandles($candles, 1, 'VWAP');
        $result = [];

        if ($rollingWindow !== null) {
            $pvQueue = [];
            $volQueue = [];
            $sumPv = 0.0;
            $sumVol = 0.0;

            foreach ($normalized as $candle) {
                $typicalPrice = ($candle['high'] + $candle['low'] + $candle['close']) / 3.0;
                $vol = max(0.0, $candle['volume']);
                $pv = $typicalPrice * $vol;

                $pvQueue[] = $pv;
                $volQueue[] = $vol;
                $sumPv += $pv;
                $sumVol += $vol;

                if (count($pvQueue) > $rollingWindow) {
                    $sumPv -= array_shift($pvQueue);
                    $sumVol -= array_shift($volQueue);
                }

                $result[] = $sumVol > 0.0 ? round($sumPv / $sumVol, 6) : null;
            }

            return $result;
        }

        $cumPv = 0.0;
        $cumVol = 0.0;
        $currentDate = null;

        foreach ($normalized as $candle) {
            if ($resetDaily && $candle['date'] !== null && $candle['date'] !== $currentDate) {
                $cumPv = 0.0;
                $cumVol = 0.0;
                $currentDate = $candle['date'];
            }

            $vol = max(0.0, $candle['volume']);
            $typicalPrice = ($candle['high'] + $candle['low'] + $candle['close']) / 3.0;
            $cumPv += $typicalPrice * $vol;
            $cumVol += $vol;

            $result[] = $cumVol > 0.0 ? round($cumPv / $cumVol, 6) : null;
        }

        return $result;
    }

    /**
     * Compute timeframe-appropriate VWAP:
     * - Intraday (`5m`, `15m`, `1h`): session-reset VWAP
     * - Daily (`1d`): rolling N-bar VWAP so VWAP does not reset on every single daily bar
     *
     * @param  array<int, array{high: float|int, low: float|int, close: float|int, volume?: float|int|null, candle_time?: string}>  $candles
     * @return array<int, ?float>
     */
    public function vwapForTimeframe(array $candles, string $timeframe = '15m', int $dailyRollingPeriod = 20): array
    {
        if ($timeframe === '1d') {
            return $this->vwap($candles, resetDaily: false, rollingWindow: max(2, $dailyRollingPeriod));
        }

        return $this->vwap($candles, resetDaily: true, rollingWindow: null);
    }

    /**
     * Average True Range (ATR) using Wilder's smoothing.
     *
     * Formula:
     * - TR_0 = High_0 - Low_0
     * - TR_t = max(High_t - Low_t, |High_t - Close_{t-1}|, |Low_t - Close_{t-1}|)
     * - ATR_{period-1} = mean(TR_{0..period-1}), then ATR_t = ((ATR_{t-1} * (period - 1)) + TR_t) / period
     *
     * @param  array<int, array{high: float|int, low: float|int, close: float|int}>  $candles
     * @return array<int, ?float>
     */
    public function atr(array $candles, int $period = 14): array
    {
        if ($period < 1) {
            throw new InvalidArgumentException('ATR period must be at least 1.');
        }

        $normalized = $this->normalizeOhlcvCandles($candles, $period, "ATR({$period})", requireVolume: false);
        $count = count($normalized);
        $result = array_fill(0, $count, null);

        $trueRanges = $this->computeTrueRanges($normalized);
        $atr = array_sum(array_slice($trueRanges, 0, $period)) / $period;
        $result[$period - 1] = round($atr, 6);

        for ($i = $period; $i < $count; $i++) {
            $atr = (($atr * ($period - 1)) + $trueRanges[$i]) / $period;
            $result[$i] = round($atr, 6);
        }

        return $result;
    }

    /**
     * Average Directional Index (ADX) with +DI and -DI using Wilder's smoothing.
     *
     * Formula:
     * - +DM, -DM, TR smoothed over `period` bars
     * - +DI = 100 * (Smoothed+DM / SmoothedTR), -DI = 100 * (Smoothed-DM / SmoothedTR)
     * - DX = 100 * |+DI - -DI| / (+DI + -DI)
     * - ADX = Wilder smoothed DX over `period` bars
     *
     * @param  array<int, array{high: float|int, low: float|int, close: float|int}>  $candles
     * @return array{adx: array<int, ?float>, plus_di: array<int, ?float>, minus_di: array<int, ?float>}
     */
    public function adx(array $candles, int $period = 14): array
    {
        if ($period < 1) {
            throw new InvalidArgumentException('ADX period must be at least 1.');
        }

        $normalized = $this->normalizeOhlcvCandles($candles, $period * 2, "ADX({$period})", requireVolume: false);
        $count = count($normalized);

        $plusDiArr = array_fill(0, $count, null);
        $minusDiArr = array_fill(0, $count, null);
        $adxArr = array_fill(0, $count, null);

        $tr = array_fill(0, $count, 0.0);
        $plusDm = array_fill(0, $count, 0.0);
        $minusDm = array_fill(0, $count, 0.0);

        for ($i = 1; $i < $count; $i++) {
            $highDiff = $normalized[$i]['high'] - $normalized[$i - 1]['high'];
            $lowDiff = $normalized[$i - 1]['low'] - $normalized[$i]['low'];

            $plusDm[$i] = ($highDiff > $lowDiff && $highDiff > 0.0) ? $highDiff : 0.0;
            $minusDm[$i] = ($lowDiff > $highDiff && $lowDiff > 0.0) ? $lowDiff : 0.0;

            $tr[$i] = max(
                $normalized[$i]['high'] - $normalized[$i]['low'],
                abs($normalized[$i]['high'] - $normalized[$i - 1]['close']),
                abs($normalized[$i]['low'] - $normalized[$i - 1]['close'])
            );
        }

        $smoothedTr = array_sum(array_slice($tr, 1, $period));
        $smoothedPlusDm = array_sum(array_slice($plusDm, 1, $period));
        $smoothedMinusDm = array_sum(array_slice($minusDm, 1, $period));

        $dxValues = [];

        for ($i = $period; $i < $count; $i++) {
            if ($i > $period) {
                $smoothedTr = $smoothedTr - ($smoothedTr / $period) + $tr[$i];
                $smoothedPlusDm = $smoothedPlusDm - ($smoothedPlusDm / $period) + $plusDm[$i];
                $smoothedMinusDm = $smoothedMinusDm - ($smoothedMinusDm / $period) + $minusDm[$i];
            }

            $plusDi = $smoothedTr > 0.0 ? (100.0 * ($smoothedPlusDm / $smoothedTr)) : 0.0;
            $minusDi = $smoothedTr > 0.0 ? (100.0 * ($smoothedMinusDm / $smoothedTr)) : 0.0;

            $plusDiArr[$i] = round($plusDi, 6);
            $minusDiArr[$i] = round($minusDi, 6);

            $diSum = $plusDi + $minusDi;
            $dx = $diSum > 0.0 ? (100.0 * (abs($plusDi - $minusDi) / $diSum)) : 0.0;
            $dxValues[$i] = $dx;
        }

        $firstAdxIdx = (2 * $period) - 1;
        $initialDxSlice = array_slice($dxValues, 0, $period);
        $adx = array_sum($initialDxSlice) / $period;
        $adxArr[$firstAdxIdx] = round($adx, 6);

        for ($i = $firstAdxIdx + 1; $i < $count; $i++) {
            $adx = (($adx * ($period - 1)) + $dxValues[$i]) / $period;
            $adxArr[$i] = round($adx, 6);
        }

        return [
            'adx' => $adxArr,
            'plus_di' => $plusDiArr,
            'minus_di' => $minusDiArr,
        ];
    }

    /**
     * Bollinger Bands.
     *
     * Formula:
     * - Middle = SMA(period)
     * - Upper = Middle + (multiplier * populationStdDev(window))
     * - Lower = Middle - (multiplier * populationStdDev(window))
     * - Bandwidth = (Upper - Lower) / Middle
     *
     * @param  array<int, float|int>  $closes
     * @return array{
     *     upper: array<int, ?float>,
     *     middle: array<int, ?float>,
     *     lower: array<int, ?float>,
     *     bandwidth: array<int, ?float>
     * }
     */
    public function bollingerBands(
        array $closes,
        int $period = 20,
        float $stdDevMultiplier = 2.0,
    ): array {
        if ($period < 2) {
            throw new InvalidArgumentException('Bollinger Bands period must be at least 2.');
        }

        if ($stdDevMultiplier <= 0.0) {
            throw new InvalidArgumentException('Bollinger Bands multiplier must be greater than zero.');
        }

        $series = $this->stats->normalizeNumericSeries($closes, $period, "Bollinger({$period})");
        $count = count($series);

        $middle = $this->sma($series, $period);
        $upper = array_fill(0, $count, null);
        $lower = array_fill(0, $count, null);
        $bandwidth = array_fill(0, $count, null);

        for ($i = $period - 1; $i < $count; $i++) {
            $window = array_slice($series, $i - $period + 1, $period);
            $sd = $this->stats->standardDeviation($window, sample: false);
            $mid = (float) $middle[$i];

            $up = $mid + ($stdDevMultiplier * $sd);
            $low = $mid - ($stdDevMultiplier * $sd);

            $upper[$i] = round($up, 6);
            $lower[$i] = round($low, 6);
            $bandwidth[$i] = $mid != 0.0 ? round(($up - $low) / $mid, 6) : null;
        }

        return [
            'upper' => $upper,
            'middle' => $middle,
            'lower' => $lower,
            'bandwidth' => $bandwidth,
        ];
    }

    /**
     * Relative Volume (RVOL).
     *
     * Formula: RVOL_t = Volume_t / mean(Volume_{t-period .. t-1})
     *
     * @param  array<int, float|int>  $volumes
     * @return array<int, ?float>
     */
    public function relativeVolume(array $volumes, int $period = 20): array
    {
        if ($period < 1) {
            throw new InvalidArgumentException('Relative volume period must be at least 1.');
        }

        $series = $this->stats->normalizeNumericSeries($volumes, $period + 1, "RelativeVolume({$period})");
        foreach ($series as $vol) {
            if ($vol < 0.0) {
                throw new InvalidArgumentException('Volumes cannot be negative.');
            }
        }

        $count = count($series);
        $result = array_fill(0, $count, null);

        $trailingSum = array_sum(array_slice($series, 0, $period));

        for ($i = $period; $i < $count; $i++) {
            if ($i > $period) {
                $trailingSum += $series[$i - 1] - $series[$i - $period - 1];
            }

            $avgVolume = $trailingSum / $period;
            $result[$i] = $avgVolume > 0.0 ? round($series[$i] / $avgVolume, 6) : null;
        }

        return $result;
    }

    /**
     * On-Balance Volume (OBV).
     *
     * Formula:
     * - OBV_0 = Volume_0
     * - If Close_t > Close_{t-1}: OBV_t = OBV_{t-1} + Volume_t
     * - If Close_t < Close_{t-1}: OBV_t = OBV_{t-1} - Volume_t
     * - Else: OBV_t = OBV_{t-1}
     *
     * @param  array<int, array<string, mixed>>  $candles
     * @return array<int, float>
     */
    public function obv(array $candles): array
    {
        $bars = $this->normalizeOhlcvCandles($candles, 1, 'OBV', requireVolume: true);
        $count = count($bars);
        $obv = [$bars[0]['volume']];

        for ($i = 1; $i < $count; $i++) {
            $prevObv = $obv[$i - 1];
            if ($bars[$i]['close'] > $bars[$i - 1]['close']) {
                $obv[] = round($prevObv + $bars[$i]['volume'], 4);
            } elseif ($bars[$i]['close'] < $bars[$i - 1]['close']) {
                $obv[] = round($prevObv - $bars[$i]['volume'], 4);
            } else {
                $obv[] = round($prevObv, 4);
            }
        }

        return $obv;
    }

    /**
     * Supertrend indicator using ATR.
     *
     * Formula:
     * - BasicUpper = (High + Low)/2 + multiplier * ATR
     * - BasicLower = (High + Low)/2 - multiplier * ATR
     * - Trend flips bullish (+1) when Close > prev FinalUpper; bearish (-1) when Close < prev FinalLower.
     *
     * @param  array<int, array<string, mixed>>  $candles
     * @return array{trend: array<int, ?int>, line: array<int, ?float>, upper_band: array<int, ?float>, lower_band: array<int, ?float>}
     */
    public function supertrend(array $candles, int $period = 10, float $multiplier = 3.0): array
    {
        if ($period < 2 || $multiplier <= 0.0) {
            throw new InvalidArgumentException('Supertrend requires period >= 2 and multiplier > 0.');
        }

        $bars = $this->normalizeOhlcvCandles($candles, $period, "Supertrend({$period},{$multiplier})", requireVolume: false);
        $atr = $this->atr($candles, $period);
        $count = count($bars);

        $trend = array_fill(0, $count, null);
        $line = array_fill(0, $count, null);
        $finalUpper = array_fill(0, $count, null);
        $finalLower = array_fill(0, $count, null);

        for ($i = $period - 1; $i < $count; $i++) {
            $atrVal = $atr[$i];
            if ($atrVal === null) {
                continue;
            }

            $hl2 = ($bars[$i]['high'] + $bars[$i]['low']) / 2.0;
            $basicUpper = $hl2 + ($multiplier * $atrVal);
            $basicLower = $hl2 - ($multiplier * $atrVal);

            if ($i === $period - 1 || $finalUpper[$i - 1] === null || $finalLower[$i - 1] === null) {
                $finalUpper[$i] = round($basicUpper, 6);
                $finalLower[$i] = round($basicLower, 6);
                $dir = $bars[$i]['close'] >= $hl2 ? 1 : -1;
                $trend[$i] = $dir;
                $line[$i] = $dir === 1 ? $finalLower[$i] : $finalUpper[$i];

                continue;
            }

            $prevUpper = $finalUpper[$i - 1];
            $prevLower = $finalLower[$i - 1];
            $prevClose = $bars[$i - 1]['close'];
            $prevTrend = $trend[$i - 1] ?? 1;

            $currUpper = ($basicUpper < $prevUpper || $prevClose > $prevUpper) ? $basicUpper : $prevUpper;
            $currLower = ($basicLower > $prevLower || $prevClose < $prevLower) ? $basicLower : $prevLower;

            $finalUpper[$i] = round($currUpper, 6);
            $finalLower[$i] = round($currLower, 6);

            if ($prevTrend === -1 && $bars[$i]['close'] > $currUpper) {
                $dir = 1;
            } elseif ($prevTrend === 1 && $bars[$i]['close'] < $currLower) {
                $dir = -1;
            } else {
                $dir = $prevTrend;
            }

            $trend[$i] = $dir;
            $line[$i] = $dir === 1 ? $finalLower[$i] : $finalUpper[$i];
        }

        return [
            'trend' => $trend,
            'line' => $line,
            'upper_band' => $finalUpper,
            'lower_band' => $finalLower,
        ];
    }

    private function computeRsiFromAverages(float $avgGain, float $avgLoss): float
    {
        if ($avgLoss <= 0.0) {
            return $avgGain > 0.0 ? 100.0 : 50.0;
        }

        $rs = $avgGain / $avgLoss;

        return round(100.0 - (100.0 / (1.0 + $rs)), 6);
    }

    /**
     * @param  array<int, array<string, mixed>>  $candles
     * @return array<int, array{high: float, low: float, close: float, volume: float, date: ?string}>
     */
    private function normalizeOhlcvCandles(
        array $candles,
        int $minCount,
        string $context,
        bool $requireVolume = true,
    ): array {
        if (count($candles) < $minCount) {
            throw new InvalidArgumentException(
                sprintf('At least %d candles are required for %s.', $minCount, $context)
            );
        }

        $normalized = [];
        $prevTimestamp = null;

        foreach ($candles as $candle) {
            if (! is_array($candle) || ! isset($candle['high'], $candle['low'], $candle['close'])) {
                throw new InvalidArgumentException(
                    sprintf('Each candle for %s must provide high, low, and close values.', $context)
                );
            }

            if (
                ! is_numeric($candle['high'])
                || ! is_numeric($candle['low'])
                || ! is_numeric($candle['close'])
                || (isset($candle['open']) && ! is_numeric($candle['open']))
                || (isset($candle['volume']) && ! is_numeric($candle['volume']))
            ) {
                throw new InvalidArgumentException(
                    sprintf('All OHLCV values for %s must be finite numeric inputs.', $context)
                );
            }

            $high = (float) $candle['high'];
            $low = (float) $candle['low'];
            $close = (float) $candle['close'];
            $open = isset($candle['open']) ? (float) $candle['open'] : $close;
            $volume = isset($candle['volume']) ? (float) $candle['volume'] : 0.0;

            if (
                ! is_finite($high) || ! is_finite($low) || ! is_finite($close) || ! is_finite($open) || ! is_finite($volume)
                || $high <= 0.0 || $low <= 0.0 || $close <= 0.0 || $open <= 0.0
            ) {
                throw new InvalidArgumentException(
                    sprintf('Invalid candle in %s: OHLC values must be finite and strictly positive.', $context)
                );
            }

            if ($high < $low || $high < max($open, $close) || $low > min($open, $close)) {
                throw new InvalidArgumentException(
                    sprintf('Invalid candle in %s: OHLC bounds violated (L=%.4f, H=%.4f).', $context, $low, $high)
                );
            }

            if ($requireVolume && $volume < 0.0) {
                throw new InvalidArgumentException(
                    sprintf('Invalid candle in %s: volume cannot be negative.', $context)
                );
            }

            $date = null;
            if (isset($candle['candle_time']) && is_string($candle['candle_time']) && trim($candle['candle_time']) !== '') {
                $ts = strtotime($candle['candle_time']);
                if ($ts === false) {
                    throw new InvalidArgumentException(
                        sprintf('Invalid candle_time timestamp "%s" in %s.', $candle['candle_time'], $context)
                    );
                }
                if ($prevTimestamp !== null && $ts < $prevTimestamp) {
                    throw new InvalidArgumentException(
                        sprintf('Candles for %s must be sorted in non-decreasing chronological order.', $context)
                    );
                }
                $prevTimestamp = $ts;
                if (strlen($candle['candle_time']) >= 10) {
                    $date = substr($candle['candle_time'], 0, 10);
                }
            }

            $normalized[] = [
                'high' => $high,
                'low' => $low,
                'close' => $close,
                'volume' => $volume,
                'date' => $date,
            ];
        }

        return $normalized;
    }

    /**
     * @param  array<int, array{high: float, low: float, close: float}>  $candles
     * @return array<int, float>
     */
    private function computeTrueRanges(array $candles): array
    {
        $trueRanges = [$candles[0]['high'] - $candles[0]['low']];
        $count = count($candles);

        for ($i = 1; $i < $count; $i++) {
            $trueRanges[] = max(
                $candles[$i]['high'] - $candles[$i]['low'],
                abs($candles[$i]['high'] - $candles[$i - 1]['close']),
                abs($candles[$i]['low'] - $candles[$i - 1]['close'])
            );
        }

        return $trueRanges;
    }
}
