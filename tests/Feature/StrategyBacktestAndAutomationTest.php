<?php

namespace Tests\Feature;

use App\Enums\OrderSide;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PositionStatus;
use App\Enums\TradingStyle;
use App\Models\BacktestResult;
use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\PaperOrder;
use App\Models\PaperPosition;
use App\Models\PaperTrade;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Models\UserStrategySetting;
use App\Services\Backtesting\BacktestService;
use App\Services\Strategy\StrategySignalEvaluator;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StrategyBacktestAndAutomationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Instrument $instrument;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TradingStrategySeeder::class);
        $this->user = User::factory()->create();

        $this->instrument = Instrument::query()->create([
            'symbol' => 'WIPRO',
            'exchange' => 'NSE',
            'name' => 'Wipro Limited (DEMO)',
            'series' => 'EQ',
            'last_price' => 140.0000,
            'previous_close' => 138.0000,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);
    }

    public function test_signal_evaluator_generates_buy_signal_with_mandatory_stop_loss(): void
    {
        $strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();

        // Build candles with initial dip then controlled 2-up/1-down uptrend so EMA9 > EMA21 and RSI(14) is in [50, 70].
        $candles = [];
        $price = 120.0;
        for ($i = 0; $i < 40; $i++) {
            if ($i < 16) {
                $price -= ($i % 3 === 0) ? -0.2 : 0.6;
            } else {
                $price += ($i % 2 === 0) ? 1.1 : -0.6;
            }

            $candles[] = [
                'candle_time' => Carbon::parse('2026-12-01 09:15:00')->addMinutes($i * 15)->format('Y-m-d H:i:s'),
                'open' => round($price - 0.3, 2),
                'high' => round($price + 0.6, 2),
                'low' => round($price - 0.6, 2),
                'close' => round($price, 2),
                'volume' => 10000 + ($i * 100),
            ];
        }

        $signal = app(StrategySignalEvaluator::class)->evaluate($strategy, $candles);
        $this->assertSame('BUY', $signal['action']);
        $this->assertNotNull($signal['stop_loss_price']);
        $this->assertLessThan($signal['entry_price'], $signal['stop_loss_price']);
        $this->assertGreaterThan($signal['entry_price'], $signal['target_price']);
        $this->assertNotEmpty($signal['reasons']);
    }

    public function test_backtest_service_runs_full_and_out_of_sample_simulations(): void
    {
        $strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        $this->seedOscillatingCandles('1d', 90);

        $backtestService = app(BacktestService::class);
        $full = $backtestService->run($strategy, $this->instrument, '1d', 1000.00, outOfSampleOnly: false);
        $oos = $backtestService->run($strategy, $this->instrument, '1d', 1000.00, outOfSampleOnly: true);

        $this->assertInstanceOf(BacktestResult::class, $full);
        $this->assertFalse($full->is_out_of_sample);
        $this->assertNotEmpty($full->equity_curve);
        $this->assertGreaterThan(0.0, (float) $full->final_capital);

        $this->assertTrue($oos->is_out_of_sample);
        $this->assertLessThan(count($full->equity_curve), count($oos->equity_curve));
    }

    public function test_experimental_strategy_cannot_be_auto_enabled_or_executed(): void
    {
        $experimental = TradingStrategy::query()->where('code', 'SMA_ADX_BREAKOUT')->firstOrFail();
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);

        $this->actingAs($this->user)
            ->post('/strategies/'.$experimental->id.'/toggle-auto')
            ->assertSessionHasErrors('strategy');

        $result = app(AutomatedTradingService::class)
            ->evaluateAndExecute($portfolio, $experimental, $this->instrument, '15m');

        $this->assertSame('SKIPPED', $result['status']);
        $this->assertSame(0, PaperOrder::query()->count());
    }

    public function test_automated_execution_places_idempotent_buy_and_monitor_triggers_sl_and_target(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);
        $strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        $strategy->update(['is_auto_enabled' => true]);

        // Seed 15m candles ending in a valid BUY trigger (EMA9 > EMA21, RSI in [50, 70], Close >= VWAP).
        $price = 100.0;
        for ($i = 0; $i < 40; $i++) {
            if ($i < 16) {
                $price -= ($i % 3 === 0) ? -0.2 : 0.6;
            } else {
                $price += ($i % 2 === 0) ? 1.1 : -0.6;
            }

            MarketCandle::query()->create([
                'instrument_id' => $this->instrument->id,
                'timeframe' => '15m',
                'candle_time' => Carbon::parse('2026-12-09 09:15:00')->addMinutes($i * 15),
                'open' => round($price - 0.3, 2),
                'high' => round($price + 0.6, 2),
                'low' => round($price - 0.6, 2),
                'close' => round($price, 2),
                'volume' => 15000,
                'source' => 'demo_simulated',
                'is_demo' => true,
            ]);
        }

        $finalClose = (float) MarketCandle::query()->latest('candle_time')->firstOrFail()->close;
        $this->instrument->update(['last_price' => $finalClose]);

        $autoService = app(AutomatedTradingService::class);
        $first = $autoService->evaluateAndExecute($portfolio, $strategy, $this->instrument, '15m');
        $this->assertSame('EXECUTED', $first['status']);
        $this->assertSame('BUY', $first['action']);
        $this->assertSame(1, PaperOrder::query()->count());

        // Re-running on same candle does not duplicate order.
        $second = $autoService->evaluateAndExecute($portfolio->fresh(), $strategy, $this->instrument, '15m');
        $this->assertSame('HOLD', $second['status']);
        $this->assertSame(1, PaperOrder::query()->count());

        $position = PaperPosition::query()->where('status', PositionStatus::Open->value)->firstOrFail();
        $this->assertSame($strategy->id, $position->strategy_id);

        // Simulate price hitting Stop-Loss => monitor auto-closes position with STOP_LOSS exit_reason.
        $this->instrument->update(['last_price' => (float) $position->stop_loss_price - 0.25]);
        $monitor = $autoService->monitorOpenPositionsAndLimitOrders($portfolio->fresh());

        $this->assertSame(1, $monitor['stop_loss_exits']);
        $position->refresh();
        $this->assertSame(PositionStatus::Closed, $position->status);

        $trade = PaperTrade::query()->firstOrFail();
        $this->assertSame('STOP_LOSS', $trade->exit_reason);
        $this->assertSame($strategy->id, $trade->strategy_id);
    }

    public function test_monitor_fills_crossed_limit_order_and_closes_on_target_hit(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);
        $engine = app(ManualPaperTradingEngine::class);
        $autoService = app(AutomatedTradingService::class);

        $this->instrument->update(['last_price' => 120.00]);
        $limitOrder = $engine->placeOrder($portfolio, [
            'instrument_id' => $this->instrument->id,
            'side' => OrderSide::Buy->value,
            'order_type' => OrderType::Limit->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 2,
            'limit_price' => 115.00,
            'stop_loss_price' => 111.00,
            'target_price' => 125.00,
        ]);

        $this->assertSame(OrderStatus::Open, $limitOrder->status);

        // Drop price to 114.50 => limit fills!
        $this->instrument->update(['last_price' => 114.50]);
        $stats1 = $autoService->monitorOpenPositionsAndLimitOrders($portfolio->fresh());
        $this->assertSame(1, $stats1['limit_fills']);

        // Jump price to 126.00 => target hits!
        $this->instrument->update(['last_price' => 126.00]);
        $stats2 = $autoService->monitorOpenPositionsAndLimitOrders($portfolio->fresh());
        $this->assertSame(1, $stats2['target_exits']);

        $trade = PaperTrade::query()->firstOrFail();
        $this->assertSame('TARGET', $trade->exit_reason);
        $this->assertGreaterThan(0.0, (float) $trade->net_pnl);
    }

    public function test_strategies_page_backtest_route_and_artisan_automation_command(): void
    {
        $strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        $this->seedOscillatingCandles('1d', 90);

        $this->actingAs($this->user);
        $this->get('/strategies')->assertOk()->assertSee('EMA 9/21 + RSI Momentum');

        $this->post('/strategies/'.$strategy->id.'/toggle-auto')
            ->assertRedirect('/strategies');
        $this->assertFalse($strategy->fresh()->is_auto_enabled);
        $this->assertTrue(
            UserStrategySetting::query()
                ->where('user_id', $this->user->id)
                ->where('strategy_id', $strategy->id)
                ->firstOrFail()
                ->is_auto_enabled
        );

        $this->post('/backtests/run', [
            'strategy_id' => $strategy->id,
            'instrument_id' => $this->instrument->id,
            'timeframe' => '1d',
            'out_of_sample_only' => '1',
        ])->assertRedirect();

        $this->assertSame(1, BacktestResult::query()->count());

        $this->artisan('trading:run-automation --timeframe=1d')
            ->assertSuccessful();
    }

    private function seedOscillatingCandles(string $timeframe, int $bars): void
    {
        for ($i = 0; $i < $bars; $i++) {
            $wave = sin($i * 0.35) * 8.0;
            $close = round(130.0 + ($i * 0.25) + $wave, 2);
            $open = round($close - (cos($i * 0.35) * 1.2), 2);
            $high = round(max($open, $close) + 1.5, 2);
            $low = round(min($open, $close) - 1.5, 2);

            MarketCandle::query()->create([
                'instrument_id' => $this->instrument->id,
                'timeframe' => $timeframe,
                'candle_time' => Carbon::parse('2026-08-01 15:30:00')->addDays($i),
                'open' => $open,
                'high' => $high,
                'low' => $low,
                'close' => $close,
                'volume' => 30000 + (($i * 173) % 40000),
                'source' => 'demo_simulated',
                'is_demo' => true,
            ]);
        }
    }
}
