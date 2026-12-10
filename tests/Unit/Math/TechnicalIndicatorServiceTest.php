<?php

namespace Tests\Unit\Math;

use App\Services\Math\StatisticsMathService;
use App\Services\Math\TechnicalIndicatorService;
use InvalidArgumentException;
use Tests\TestCase;

class TechnicalIndicatorServiceTest extends TestCase
{
    private TechnicalIndicatorService $indicators;

    protected function setUp(): void
    {
        parent::setUp();
        $this->indicators = new TechnicalIndicatorService(new StatisticsMathService);
    }

    public function test_sma_and_ema_calculations(): void
    {
        $closes = [10, 12, 14, 16, 18];

        $sma = $this->indicators->sma($closes, 3);
        $this->assertNull($sma[0]);
        $this->assertNull($sma[1]);
        $this->assertEqualsWithDelta(12.0, $sma[2], 0.0001);
        $this->assertEqualsWithDelta(14.0, $sma[3], 0.0001);
        $this->assertEqualsWithDelta(16.0, $sma[4], 0.0001);

        // EMA(3): alpha = 2 / (3 + 1) = 0.5
        // Seed EMA[2] = 12.0
        // EMA[3] = (16 - 12)*0.5 + 12 = 14.0
        // EMA[4] = (18 - 14)*0.5 + 14 = 16.0
        $ema = $this->indicators->ema($closes, 3);
        $this->assertNull($ema[1]);
        $this->assertEqualsWithDelta(12.0, $ema[2], 0.0001);
        $this->assertEqualsWithDelta(14.0, $ema[3], 0.0001);
        $this->assertEqualsWithDelta(16.0, $ema[4], 0.0001);

        // Non-linear series check for EMA weighting
        $emaNonLinear = $this->indicators->ema([10, 10, 10, 20], 3);
        // Seed = 10, EMA[3] = (20 - 10)*0.5 + 10 = 15.0 (whereas SMA = 13.3333)
        $this->assertEqualsWithDelta(15.0, $emaNonLinear[3], 0.0001);
    }

    public function test_rsi_bounds_and_uptrend_behavior(): void
    {
        // Monotonic rise => RSI = 100.0
        $rising = [10, 11, 12, 13, 14, 15, 16];
        $rsi = $this->indicators->rsi($rising, 4);
        $this->assertNull($rsi[3]);
        $this->assertEqualsWithDelta(100.0, $rsi[4], 0.0001);
        $this->assertEqualsWithDelta(100.0, $rsi[6], 0.0001);

        // Mixed series => bounded (0, 100)
        $mixed = [100, 102, 101, 104, 103, 106, 105, 108];
        $mixedRsi = $this->indicators->rsi($mixed, 4);
        $this->assertGreaterThan(50.0, $mixedRsi[7]);
        $this->assertLessThan(100.0, $mixedRsi[7]);
    }

    public function test_macd_computes_line_signal_and_histogram(): void
    {
        $closes = [];
        for ($i = 1; $i <= 40; $i++) {
            $closes[] = 100.0 + ($i * 1.5) + (($i % 3 === 0) ? -1.0 : 0.5);
        }

        $macd = $this->indicators->macd($closes, 12, 26, 9);
        $this->assertCount(40, $macd['macd']);
        $this->assertNull($macd['macd'][24]);
        $this->assertNotNull($macd['macd'][25]);
        $this->assertNull($macd['signal'][32]);
        $this->assertNotNull($macd['signal'][33]);
        $this->assertEqualsWithDelta(
            $macd['macd'][39] - $macd['signal'][39],
            $macd['histogram'][39],
            0.00001
        );
    }

    public function test_vwap_resets_daily_and_matches_volume_weighted_typical_price(): void
    {
        $candles = [
            ['candle_time' => '2026-12-08 09:15:00', 'high' => 102, 'low' => 98, 'close' => 100, 'volume' => 100], // TP=100
            ['candle_time' => '2026-12-08 09:30:00', 'high' => 112, 'low' => 108, 'close' => 110, 'volume' => 300], // TP=110
            ['candle_time' => '2026-12-09 09:15:00', 'high' => 122, 'low' => 118, 'close' => 120, 'volume' => 50], // New day TP=120
        ];

        $vwap = $this->indicators->vwap($candles, resetDaily: true);
        // Bar 0: 100
        // Bar 1: (100*100 + 110*300) / 400 = 43000 / 400 = 107.5
        // Bar 2 (reset): 120
        $this->assertEqualsWithDelta(100.0, $vwap[0], 0.0001);
        $this->assertEqualsWithDelta(107.5, $vwap[1], 0.0001);
        $this->assertEqualsWithDelta(120.0, $vwap[2], 0.0001);
    }

    public function test_daily_rolling_vwap_and_zero_volume_handling(): void
    {
        $dailyCandles = [
            ['candle_time' => '2026-12-01 15:30:00', 'high' => 102, 'low' => 98, 'close' => 100, 'volume' => 100], // TP=100
            ['candle_time' => '2026-12-02 15:30:00', 'high' => 112, 'low' => 108, 'close' => 110, 'volume' => 300], // TP=110
            ['candle_time' => '2026-12-03 15:30:00', 'high' => 122, 'low' => 118, 'close' => 120, 'volume' => 200], // TP=120
        ];

        // 2-bar rolling VWAP on daily candles:
        // Bar 0: 100
        // Bar 1: (100*100 + 110*300) / 400 = 107.5
        // Bar 2: (110*300 + 120*200) / 500 = 57000 / 500 = 114.0 (NOT reset to 120.0!)
        $rolling = $this->indicators->vwapForTimeframe($dailyCandles, '1d', dailyRollingPeriod: 2);
        $this->assertEqualsWithDelta(100.0, $rolling[0], 0.0001);
        $this->assertEqualsWithDelta(107.5, $rolling[1], 0.0001);
        $this->assertEqualsWithDelta(114.0, $rolling[2], 0.0001);

        // Zero or missing volume candles must return null without division-by-zero errors.
        $zeroVol = [
            ['candle_time' => '2026-12-08 09:15:00', 'high' => 102, 'low' => 98, 'close' => 100, 'volume' => 0],
            ['candle_time' => '2026-12-08 09:30:00', 'high' => 105, 'low' => 99, 'close' => 104],
        ];
        $vwapZero = $this->indicators->vwapForTimeframe($zeroVol, '15m');
        $this->assertNull($vwapZero[0]);
        $this->assertNull($vwapZero[1]);
    }

    public function test_atr_and_adx_calculations(): void
    {
        $candles = [];
        for ($i = 0; $i < 35; $i++) {
            $base = 100.0 + ($i * 1.2);
            $candles[] = [
                'high' => $base + 2.0,
                'low' => $base - 1.0,
                'close' => $base + 1.0,
                'volume' => 1000 + ($i * 50),
            ];
        }

        $atr = $this->indicators->atr($candles, 14);
        $this->assertNull($atr[12]);
        $this->assertGreaterThan(2.5, $atr[13]);
        $this->assertGreaterThan(2.5, $atr[34]);

        $adx = $this->indicators->adx($candles, 14);
        $this->assertNull($adx['adx'][26]);
        $this->assertNotNull($adx['adx'][27]);
        // Strong uptrend => +DI > -DI and ADX high
        $this->assertGreaterThan($adx['minus_di'][34], $adx['plus_di'][34]);
        $this->assertGreaterThan(20.0, $adx['adx'][34]);
    }

    public function test_bollinger_bands_and_relative_volume(): void
    {
        $closes = [10, 12, 14, 16, 18, 20];
        $bb = $this->indicators->bollingerBands($closes, period: 4, stdDevMultiplier: 2.0);

        // Last 4 closes: [14, 16, 18, 20], mean = 17, diffs = [-3,-1,1,3], pop var = 20/4 = 5, sd = sqrt(5)
        $sd = sqrt(5.0);
        $this->assertEqualsWithDelta(17.0, $bb['middle'][5], 0.0001);
        $this->assertEqualsWithDelta(17.0 + (2 * $sd), $bb['upper'][5], 0.0001);
        $this->assertEqualsWithDelta(17.0 - (2 * $sd), $bb['lower'][5], 0.0001);

        $volumes = [100, 100, 100, 100, 250];
        $rvol = $this->indicators->relativeVolume($volumes, period: 4);
        $this->assertNull($rvol[3]);
        $this->assertEqualsWithDelta(2.5, $rvol[4], 0.0001);
    }

    public function test_invalid_candle_high_below_low_throws_exception(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->indicators->atr([
            ['high' => 95, 'low' => 100, 'close' => 98],
        ], 1);
    }
}
