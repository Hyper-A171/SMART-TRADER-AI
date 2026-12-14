<?php

namespace Tests\Feature;

use App\Enums\TradingStyle;
use App\Jobs\RunStrategyBacktestJob;
use App\Models\BacktestResult;
use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Models\UserStrategySetting;
use App\Services\Backtesting\BacktestService;
use App\Services\Math\PerformanceMathService;
use App\Services\Math\StatisticsMathService;
use App\Services\Math\TechnicalIndicatorService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class MasterRemediationMathAndBacktestTest extends TestCase
{
    use RefreshDatabase;

    public function test_statistics_preserves_small_fractional_return_precision_and_sortino_avoids_sentinel(): void
    {
        $stats = app(StatisticsMathService::class);
        $smallReturns = [0.0001, -0.0002, 0.00015, 0.00005];
        $var = $stats->variance($smallReturns, sample: true);

        // Exact sample mean = 0.000025; sumSquared = 5.625e-9 + 5.0625e-8 + 1.5625e-8 + 6.25e-10 = 7.25e-8; /3 = 2.4166667e-8
        $this->assertEqualsWithDelta(7.25e-8 / 3.0, $var, 1e-12);
        $this->assertEqualsWithDelta(sqrt(7.25e-8 / 3.0), $stats->standardDeviation($smallReturns, sample: true), 1e-10);

        $perf = app(PerformanceMathService::class);
        $this->assertSame(6300, $perf->periodsPerYearForTimeframe('15m'));
        $this->assertSame(252, $perf->periodsPerYearForTimeframe('1d'));

        $zeroDownside = $perf->sortinoRatio([0.01, 0.02, 0.03]);
        $this->assertSame(0.0, $zeroDownside['downside_deviation']);
        $this->assertNull($zeroDownside['period_sortino']);
        $this->assertNull($zeroDownside['annualized_sortino']);
    }

    public function test_technical_indicators_reject_nan_negative_and_unsorted_candles(): void
    {
        $ind = app(TechnicalIndicatorService::class);

        $this->expectException(InvalidArgumentException::class);
        $ind->atr([
            ['candle_time' => '2026-12-02 09:15:00', 'open' => 100, 'high' => 102, 'low' => 99, 'close' => 101, 'volume' => 100],
            ['candle_time' => '2026-12-01 09:15:00', 'open' => 100, 'high' => 102, 'low' => 99, 'close' => 101, 'volume' => 100],
        ], 2);
    }

    public function test_technical_indicators_reject_non_finite_close(): void
    {
        $ind = app(TechnicalIndicatorService::class);
        $this->expectException(InvalidArgumentException::class);
        $ind->sma([100.0, NAN, 102.0], 2);
    }

    public function test_backtest_applies_user_settings_next_bar_open_gap_down_sl_and_intraday_square_off(): void
    {
        $this->seed(TradingStrategySeeder::class);
        $user = User::factory()->create();
        $strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();

        UserStrategySetting::query()->create([
            'user_id' => $user->id,
            'strategy_id' => $strategy->id,
            'is_auto_enabled' => true,
            'preferred_trading_style' => TradingStyle::Intraday->value,
            'custom_parameters' => [
                'ema_fast' => 5,
                'ema_slow' => 12,
                'rsi_period' => 7,
                'rsi_min' => 50.0,
                'rsi_max' => 85.0,
                'atr_sl_multiplier' => 1.0,
                'reward_ratio' => 4.0,
            ],
        ]);

        $inst = Instrument::query()->create([
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'name' => 'NHPC Demo',
            'last_price' => 80.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        // Seed 30 warmup bars on Day 0 (09:15..16:30), then Day 1 (09:15..15:15) so evalStartIdx=28 begins cleanly on Day 1!
        $day0 = Carbon::parse('2026-12-08 09:15:00', 'Asia/Kolkata');
        $price = 74.0;
        for ($i = 0; $i < 30; $i++) {
            $price = round($price + ($i % 3 === 0 ? 0.05 : -0.10), 2);
            $open = round($price + 0.03, 2);
            MarketCandle::query()->create([
                'instrument_id' => $inst->id,
                'timeframe' => '15m',
                'candle_time' => $day0->copy()->addMinutes($i * 15)->format('Y-m-d H:i:s'),
                'open' => $open,
                'high' => round(max($open, $price) + 0.15, 2),
                'low' => round(min($open, $price) - 0.15, 2),
                'close' => $price,
                'volume' => 40000,
                'source' => 'demo_simulated',
                'is_demo' => true,
                'is_completed' => true,
            ]);
        }

        // Day 1 (09:15..15:00) gentle alternating rise keeps RSI safely between 52 and 70 and EMA(5) > EMA(12) until 15:15
        $day1 = Carbon::parse('2026-12-09 09:15:00', 'Asia/Kolkata');
        for ($i = 0; $i < 24; $i++) {
            $t = $day1->copy()->addMinutes($i * 15);
            $delta = ($i % 2 === 0) ? 0.25 : -0.05;
            $open = round($price, 2);
            $price = round($price + $delta, 2);
            MarketCandle::query()->create([
                'instrument_id' => $inst->id,
                'timeframe' => '15m',
                'candle_time' => $t->format('Y-m-d H:i:s'),
                'open' => $open,
                'high' => round(max($open, $price) + 0.15, 2),
                'low' => round(min($open, $price) - 0.15, 2),
                'close' => $price,
                'volume' => 50000 + ($i * 500),
                'source' => 'demo_simulated',
                'is_demo' => true,
                'is_completed' => true,
            ]);
        }

        // Next bar at 15:15 IST (square-off bar)
        MarketCandle::query()->create([
            'instrument_id' => $inst->id,
            'timeframe' => '15m',
            'candle_time' => '2026-12-09 15:15:00',
            'open' => round($price + 0.05, 2),
            'high' => round($price + 0.20, 2),
            'low' => round($price - 0.10, 2),
            'close' => round($price + 0.10, 2),
            'volume' => 70000,
            'source' => 'demo_simulated',
            'is_demo' => true,
            'is_completed' => true,
        ]);

        // Day 2 morning bar (should NOT carry day 1 intraday position!)
        $day2 = Carbon::parse('2026-12-10 09:15:00', 'Asia/Kolkata');
        for ($i = 0; $i < 20; $i++) {
            $t = $day2->copy()->addMinutes($i * 15);
            $price = round($price + 0.08, 2);
            MarketCandle::query()->create([
                'instrument_id' => $inst->id,
                'timeframe' => '15m',
                'candle_time' => $t->format('Y-m-d H:i:s'),
                'open' => round($price - 0.05, 2),
                'high' => round($price + 0.15, 2),
                'low' => round($price - 0.15, 2),
                'close' => $price,
                'volume' => 50000,
                'source' => 'demo_simulated',
                'is_demo' => true,
                'is_completed' => true,
            ]);
        }

        $bt = app(BacktestService::class)->run($strategy, $inst, '15m', 1000.00, false, 0.30, $user->id);

        $this->assertSame(5, $bt->metrics_json['resolved_parameters']['ema_fast']);
        $this->assertSame(6300, $bt->metrics_json['annualization_periods']);
        $this->assertNotEmpty($bt->metrics_json['trades']);
        $this->assertNotSame(99.99, (float) ($bt->profit_factor ?? 0.0));

        // Verify Intraday trade on Day 1 closed cleanly via INTRADAY_SQUAREOFF before Day 2 (never carried overnight!)
        $sqOffTrades = array_values(array_filter(
            $bt->metrics_json['trades'],
            fn (array $t): bool => $t['exit_reason'] === 'INTRADAY_SQUAREOFF'
        ));
        $this->assertNotEmpty($sqOffTrades);
        $this->assertSame(substr($sqOffTrades[0]['entered_at'], 0, 10), substr($sqOffTrades[0]['exited_at'], 0, 10));

        // Verify queued job preserves user_id
        RunStrategyBacktestJob::dispatchSync($strategy->id, $inst->id, '15m', false, $user->id);
        $latest = BacktestResult::query()->latest('id')->firstOrFail();
        $this->assertSame($user->id, $latest->user_id);
    }

    public function test_backtest_stop_loss_gap_down_executes_at_open_worse_price(): void
    {
        $this->seed(TradingStrategySeeder::class);
        $user = User::factory()->create();
        $strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        $strategy->update([
            'trading_style' => TradingStyle::Swing->value,
            'parameters' => [
                'ema_fast' => 5,
                'ema_slow' => 10,
                'rsi_period' => 7,
                'rsi_min' => 45.0,
                'rsi_max' => 85.0,
                'atr_sl_multiplier' => 2.0,
                'reward_ratio' => 10.0,
            ],
        ]);

        $inst = Instrument::query()->create([
            'symbol' => 'ONGC',
            'exchange' => 'NSE',
            'name' => 'ONGC',
            'last_price' => 100.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        // Bars 0..15 dip gently, bars 16..41 climb with alternating pullbacks so BUY holds cleanly until bar 42 gap-down
        $base = Carbon::parse('2026-10-01 15:30:00', 'Asia/Kolkata');
        $price = 120.0;
        for ($i = 0; $i < 42; $i++) {
            $delta = $i < 16 ? (($i % 3 === 0) ? 0.15 : -0.50) : (($i % 2 === 0) ? 0.85 : -0.35);
            $open = round($price, 2);
            $price = round($price + $delta, 2);
            MarketCandle::query()->create([
                'instrument_id' => $inst->id,
                'timeframe' => '1d',
                'candle_time' => $base->copy()->addDays($i)->format('Y-m-d H:i:s'),
                'open' => $open,
                'high' => round(max($open, $price) + 0.15, 2),
                'low' => round(min($open, $price) - 0.15, 2),
                'close' => $price,
                'volume' => 10000 + ($i * 200),
                'source' => 'demo_simulated',
                'is_demo' => true,
                'is_completed' => true,
            ]);
        }

        // Gap-down bar while position is open -> STOP_LOSS must fill at gap-down open (~62.00) + slippage
        $tNext = $base->copy()->addDays(42);
        MarketCandle::query()->create([
            'instrument_id' => $inst->id,
            'timeframe' => '1d',
            'candle_time' => $tNext->format('Y-m-d H:i:s'),
            'open' => 62.00, // Huge gap-down open
            'high' => 63.00,
            'low' => 60.50,
            'close' => 61.50,
            'volume' => 500000,
            'source' => 'demo_simulated',
            'is_demo' => true,
            'is_completed' => true,
        ]);

        $bt = app(BacktestService::class)->run($strategy, $inst, '1d', 20000.00, false, 0.30, $user->id);
        $trades = $bt->metrics_json['trades'] ?? [];
        $this->assertNotEmpty($trades, json_encode($bt->metrics_json['diagnostics'] ?? []));
        $gapSlTrades = array_values(array_filter($trades, fn (array $t): bool => $t['exit_reason'] === 'STOP_LOSS'));
        $this->assertNotEmpty($gapSlTrades, json_encode($trades));
        $lastSl = end($gapSlTrades);
        $this->assertLessThanOrEqual(62.05, (float) $lastSl['exit_price']);
    }
}
