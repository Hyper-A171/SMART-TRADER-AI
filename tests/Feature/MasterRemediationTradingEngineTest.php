<?php

namespace Tests\Feature;

use App\Enums\OrderSide;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TradingStyle;
use App\Exceptions\PaperOrderRejectedException;
use App\Models\Instrument;
use App\Models\PaperOrder;
use App\Models\PaperPortfolio;
use App\Models\PaperPosition;
use App\Models\PaperTrade;
use App\Models\TradeDecisionLog;
use App\Models\User;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\TransactionChargesService;
use App\Services\Trading\VirtualPortfolioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MasterRemediationTradingEngineTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private PaperPortfolio $portfolio;

    private Instrument $stock;

    private ManualPaperTradingEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);
        $this->stock = Instrument::query()->create([
            'symbol' => 'TATASTEEL',
            'exchange' => 'NSE',
            'name' => 'Tata Steel Ltd',
            'lot_size' => 1,
            'tick_size' => 0.0500,
            'last_price' => 100.0000,
            'previous_close' => 99.0000,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
            'data_source' => 'demo_simulated',
            'price_updated_at' => now(),
        ]);
        $this->engine = app(ManualPaperTradingEngine::class);
    }

    public function test_fifo_costing_settles_oldest_lots_first_instead_of_weighted_average(): void
    {
        $buy1 = $this->engine->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $this->stock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'stop_loss_price' => 98.00,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $this->stock->update(['last_price' => 103.0000, 'price_updated_at' => now()]);
        $buy2 = $this->engine->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $this->stock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'stop_loss_price' => 99.50,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $this->stock->update(['last_price' => 110.0000, 'price_updated_at' => now()]);
        $sell1 = $this->engine->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $this->stock->id,
            'side' => 'SELL',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 3,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $trade = PaperTrade::query()->where('sell_order_id', $sell1->id)->firstOrFail();

        $expectedCost = (2 * (float) $buy1->executed_price) + (1 * (float) $buy2->executed_price);
        $expectedFifoEntry = round($expectedCost / 3, 4);

        // Weighted average would have been ~110.05; FIFO across lots (2@100.05 + 1@120.05) is ~106.7167.
        $this->assertEqualsWithDelta($expectedFifoEntry, (float) $trade->entry_price, 0.001);
        $this->assertCount(2, $trade->buy_order_allocations);
        $this->assertSame($buy1->id, $trade->buy_order_allocations[0]['buy_order_id']);
        $this->assertSame(2, $trade->buy_order_allocations[0]['quantity']);
        $this->assertSame($buy2->id, $trade->buy_order_allocations[1]['buy_order_id']);
        $this->assertSame(1, $trade->buy_order_allocations[1]['quantity']);

        $position = PaperPosition::query()->where('portfolio_id', $this->portfolio->id)->firstOrFail();
        $this->assertSame(1, $position->quantity);
        $this->assertEqualsWithDelta((float) $buy2->executed_price, (float) $position->average_entry_price, 0.001);
        $this->assertEqualsWithDelta((float) $buy2->executed_price, (float) $position->invested_value, 0.001);
    }

    public function test_unfilled_partial_limit_order_exposure_only_counts_remaining_quantity(): void
    {
        $limitBuy = $this->engine->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $this->stock->id,
            'side' => 'BUY',
            'order_type' => 'LIMIT',
            'trading_style' => 'INTRADAY',
            'quantity' => 4,
            'limit_price' => 98.00,
            'stop_loss_price' => 96.00,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        // Partially fill 2 of 4 shares -> remaining unfilled risk exposure is only 2 * ~2 = ~4, not 4 * 2 = 8.
        $partiallyFilled = $this->engine->fillOpenLimitOrder($limitBuy, fillQuantity: 2, overrideMarketPrice: 98.00);
        $this->assertSame(OrderStatus::Open, $partiallyFilled->status);
        $this->assertTrue($partiallyFilled->isPartiallyFilled());
        $this->assertSame('PARTIALLY_FILLED', $partiallyFilled->displayStatus());
        $this->assertSame(2, $partiallyFilled->remainingQuantity());

        // Second instrument can take an order with ~21 INR risk (total exposure: filled 4 + unfilled 4 + new ~20 <= 30 cap).
        $stockB = Instrument::query()->create([
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'name' => 'NHPC Ltd',
            'lot_size' => 1,
            'tick_size' => 0.0500,
            'last_price' => 100.0000,
            'previous_close' => 99.0000,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
            'data_source' => 'demo_simulated',
            'price_updated_at' => now(),
        ]);

        $secondBuy = $this->engine->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $stockB->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 4,
            'stop_loss_price' => 98.00,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $this->assertSame(OrderStatus::Filled, $secondBuy->status);
    }

    public function test_reported_one_share_swing_round_trips_preserve_sub_rupee_gains(): void
    {
        foreach ([
            ['NHPC', 0.01, 78.94, 79.28, 78.98, 79.24, 0.0842],
            ['NTPC', 0.05, 318.05, 319.50, 318.20, 319.35, 0.4415],
            ['PNB', 0.01, 137.80, 138.27, 137.87, 138.20, 0.0232],
        ] as [$symbol, $tick, $entry, $exit, $buyFill, $sellFill, $profit]) {
            $stock = $this->stock->replicate();
            $stock->fill(['symbol' => $symbol, 'tick_size' => $tick, 'last_price' => $entry])->save();
            $order = ['instrument_id' => $stock->id, 'order_type' => 'MARKET', 'trading_style' => 'SWING', 'quantity' => 1];
            $buy = $this->engine->placeOrder($this->portfolio->fresh(), $order + ['side' => 'BUY', 'stop_loss_price' => $entry - 1]);
            $this->assertSame($buyFill, (float) $buy->executed_price, $symbol);
            $stock->update(['last_price' => $exit]);
            $sell = $this->engine->placeOrder($this->portfolio->fresh(), $order + ['side' => 'SELL']);
            $this->assertSame($sellFill, (float) $sell->executed_price, $symbol);
            $trade = PaperTrade::query()->where('sell_order_id', $sell->id)->firstOrFail();
            $this->assertSame($profit, (float) $trade->net_pnl, sprintf('%s charges %s / %s, gross %s', $symbol, $buy->total_charges, $sell->total_charges, $trade->gross_pnl));
        }
    }

    public function test_invalid_ticks_never_fall_back_to_a_default(): void
    {
        foreach ([null, 0.0, -1.0, 10.0, 0.03] as $tick) {
            try {
                app(TransactionChargesService::class)->alignToTick(77.33, $tick);
                $this->fail('Invalid tick was accepted.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('tick size', $exception->getMessage());
            }
        }
    }

    public function test_tick_history_and_legacy_unit_guard(): void
    {
        $this->stock->tick_history = ['2026-01-01 09:00:00' => 0.01, '2026-02-01 09:00:00' => 0.05];
        $this->assertSame(0.01, $this->stock->executionTickSize('2026-01-28 12:00:00'));
        $this->assertSame(0.05, $this->stock->executionTickSize('2026-02-01 09:00:00'));
        $this->stock->tick_size = 5;
        $this->expectException(\InvalidArgumentException::class);
        $this->stock->executionTickSize();
    }

    public function test_tick_boundaries_and_protective_levels(): void
    {
        $pricing = app(TransactionChargesService::class);
        $this->assertSame(150.08, $pricing->alignToTick(150.075, 0.01));
        $this->assertSame(150.08, $pricing->simulateExecutionPrice(OrderSide::Buy, OrderType::Market, 150, 1, null, 0.01)['executed_price']);
        foreach ([false, true] as $slippage) {
            $buy = $pricing->simulateExecutionPrice(OrderSide::Buy, OrderType::Limit, 100.00, 1, 100.03, 0.05, $slippage);
            $sell = $pricing->simulateExecutionPrice(OrderSide::Sell, OrderType::Limit, 100.05, 1, 100.02, 0.05, $slippage);
            $this->assertSame(100.0, $buy['executed_price']);
            $this->assertSame(100.05, $sell['executed_price']);
        }
        $order = $this->engine->placeOrder($this->portfolio, [
            'instrument_id' => $this->stock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 1,
            'stop_loss_price' => 95.03,
            'target_price' => 105.02,
        ]);
        $this->assertSame(95.05, (float) $order->stop_loss_price);
        $this->assertSame(105.05, (float) $order->target_price);
    }

    public function test_marketable_limit_orders_simulate_bounded_slippage_and_tick_alignment(): void
    {
        $chargesService = app(TransactionChargesService::class);
        $sim = $chargesService->simulateExecutionPrice(
            side: OrderSide::Buy,
            orderType: OrderType::Limit,
            marketPrice: 100.00,
            quantity: 2,
            limitPrice: 102.00,
            tickSize: 0.05,
            applyMarketableLimitSlippage: true,
        );

        $this->assertGreaterThan(100.00, $sim['executed_price']);
        $this->assertLessThanOrEqual(102.00, $sim['executed_price']);
        $this->assertSame(0.0, fmod(round($sim['executed_price'] * 100, 4), 5.0));

        // Direct marketable LIMIT BUY through engine should also execute above LTP (<= limit_price) on tick grid.
        $order = $this->engine->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $this->stock->id,
            'side' => 'BUY',
            'order_type' => 'LIMIT',
            'trading_style' => 'INTRADAY',
            'quantity' => 1,
            'limit_price' => 105.00,
            'stop_loss_price' => 95.00,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $this->assertSame(OrderStatus::Filled, $order->status);
        $this->assertGreaterThan(100.00, (float) $order->executed_price);
        $this->assertLessThanOrEqual(105.00, (float) $order->executed_price);
    }

    public function test_fractional_quantity_and_empty_cash_reject_without_corrupting_orders(): void
    {
        try {
            $this->engine->placeOrder($this->portfolio->fresh(), [
                'instrument_id' => $this->stock->id,
                'side' => 'BUY',
                'order_type' => 'MARKET',
                'trading_style' => 'INTRADAY',
                'quantity' => '1.5',
                'stop_loss_price' => 95.00,
                'idempotency_key' => (string) Str::uuid(),
            ]);
            $this->fail('Expected fractional quantity to be rejected.');
        } catch (PaperOrderRejectedException $e) {
            $this->assertStringContainsString('positive whole integer', $e->getMessage());
        }

        $this->assertSame(0, PaperOrder::query()->count());
        $log = TradeDecisionLog::query()->where('event_type', 'INVALID_ORDER_QUANTITY')->first();
        $this->assertNotNull($log);
        $this->assertSame('1.5', $log->risk_snapshot['attempted_quantity']);

        // Strict cash rejection with zero +0.0001 rounding grace.
        $this->portfolio->update([
            'available_cash' => 100.0499,
            'virtual_balance' => 100.0499,
        ]);

        $this->expectException(PaperOrderRejectedException::class);
        $this->engine->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $this->stock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 1,
            'stop_loss_price' => 95.00,
            'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    public function test_http_rejected_idempotency_retry_returns_error_not_placed_message(): void
    {
        $this->actingAs($this->user);
        $key = 'dup-reject-key-'.Str::uuid();

        // Trigger initial risk rejection via HTTP.
        $first = $this->post(route('paper-orders.store'), [
            'portfolio_id' => $this->portfolio->id,
            'instrument_id' => $this->stock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 100, // Exceeds ₹1,000 capital and risk limit
            'stop_loss_price' => 95.00,
            'idempotency_key' => $key,
        ]);
        $first->assertSessionHasErrors('order');

        // Retrying exact same key must still surface error, never "Paper order placed".
        $second = $this->post(route('paper-orders.store'), [
            'portfolio_id' => $this->portfolio->id,
            'instrument_id' => $this->stock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 100,
            'stop_loss_price' => 95.00,
            'idempotency_key' => $key,
        ]);
        $second->assertSessionHasErrors('order');
        $second->assertSessionMissing('status');
    }
}
