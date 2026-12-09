<?php

namespace Tests\Feature;

use App\Enums\OrderSide;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PositionStatus;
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
use App\Services\Trading\VirtualPortfolioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaperTradingEngineTest extends TestCase
{
    use RefreshDatabase;

    private VirtualPortfolioService $portfolioService;

    private ManualPaperTradingEngine $engine;

    private User $user;

    private PaperPortfolio $portfolio;

    private Instrument $stock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->portfolioService = app(VirtualPortfolioService::class);
        $this->engine = app(ManualPaperTradingEngine::class);

        $this->user = User::factory()->create();
        $this->portfolio = $this->portfolioService->getOrCreateDefaultPortfolio($this->user);

        $this->stock = Instrument::query()->create([
            'symbol' => 'TATASTEEL',
            'exchange' => 'NSE',
            'name' => 'Tata Steel Limited (DEMO)',
            'series' => 'EQ',
            'last_price' => 150.0000,
            'previous_close' => 148.0000,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);
    }

    public function test_default_virtual_portfolio_initializes_with_1000_inr_and_risk_rules(): void
    {
        $this->assertEqualsWithDelta(1000.00, (float) $this->portfolio->starting_capital, 0.0001);
        $this->assertEqualsWithDelta(1000.00, (float) $this->portfolio->available_cash, 0.0001);
        $this->assertEqualsWithDelta(1000.00, (float) $this->portfolio->virtual_balance, 0.0001);
        $this->assertEqualsWithDelta(1.00, (float) $this->portfolio->risk_per_trade_pct, 0.0001);
        $this->assertEqualsWithDelta(3.00, (float) $this->portfolio->max_daily_loss_pct, 0.0001);
        $this->assertTrue($this->portfolio->is_paper_only);
        $this->assertEqualsWithDelta(10.00, $this->portfolio->maxRiskPerTradeAmount(), 0.0001);
        $this->assertEqualsWithDelta(30.00, $this->portfolio->maxDailyLossAmount(), 0.0001);
    }

    public function test_market_buy_and_full_sell_updates_portfolio_position_and_trade_accurately(): void
    {
        // Buy 4 shares @ ₹150.00 with SL ₹148.00 => raw risk ₹8.00, slippage & charge-adjusted risk <= ₹10.00 (1%).
        $buyOrder = $this->engine->placeOrder($this->portfolio, [
            'instrument_id' => $this->stock->id,
            'side' => OrderSide::Buy->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 4,
            'stop_loss_price' => 148.00,
            'target_price' => 156.00,
        ]);

        $this->assertSame(OrderStatus::Filled, $buyOrder->status);
        $this->assertSame('PAPER', $buyOrder->execution_mode);
        $this->assertGreaterThan(150.00, (float) $buyOrder->executed_price);
        $this->assertGreaterThan(0.0, (float) $buyOrder->total_charges);

        $this->portfolio->refresh();
        $position = PaperPosition::query()->where('portfolio_id', $this->portfolio->id)->firstOrFail();

        $this->assertSame(PositionStatus::Open, $position->status);
        $this->assertSame(4, $position->quantity);
        $this->assertEqualsWithDelta(
            1000.00 - (float) $buyOrder->net_value,
            (float) $this->portfolio->available_cash,
            0.0001
        );
        $this->assertEqualsWithDelta(
            (float) $buyOrder->gross_value,
            (float) $this->portfolio->invested_capital,
            0.0001
        );

        // Simulate price rising to ₹160.00 and verify mark-to-market unrealised P&L.
        $this->stock->update(['last_price' => 160.0000]);
        $refreshed = $this->portfolioService->refreshPortfolioValuation($this->portfolio);
        $this->assertGreaterThan(35.0, (float) $refreshed->unrealised_pnl);

        // Execute Market SELL of all 4 shares.
        $sellOrder = $this->engine->placeOrder($refreshed, [
            'instrument_id' => $this->stock->id,
            'side' => OrderSide::Sell->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 4,
        ]);

        $this->assertSame(OrderStatus::Filled, $sellOrder->status);

        $this->portfolio->refresh();
        $position->refresh();
        $trade = PaperTrade::query()->where('portfolio_id', $this->portfolio->id)->firstOrFail();

        $this->assertSame(PositionStatus::Closed, $position->status);
        $this->assertSame(0, $position->quantity);
        $this->assertEqualsWithDelta(0.0, (float) $this->portfolio->invested_capital, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $this->portfolio->unrealised_pnl, 0.0001);
        $this->assertGreaterThan(0.0, (float) $trade->net_pnl);
        $this->assertEqualsWithDelta(
            1000.00 + (float) $trade->net_pnl,
            (float) $this->portfolio->available_cash,
            0.0001
        );
        $this->assertEqualsWithDelta(
            (float) $trade->net_pnl,
            (float) $this->portfolio->realised_pnl,
            0.0001
        );
    }

    public function test_partial_sell_closes_proportion_and_keeps_accounting_exact(): void
    {
        $this->engine->placeOrder($this->portfolio, [
            'instrument_id' => $this->stock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'SWING',
            'quantity' => 4,
            'stop_loss_price' => 148.00,
        ]);

        $this->stock->update(['last_price' => 155.00]);

        $this->engine->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $this->stock->id,
            'side' => 'SELL',
            'order_type' => 'MARKET',
            'trading_style' => 'SWING',
            'quantity' => 2,
        ]);

        $position = PaperPosition::query()->where('portfolio_id', $this->portfolio->id)->firstOrFail();
        $this->assertSame(PositionStatus::Open, $position->status);
        $this->assertSame(2, $position->quantity);
        $this->assertSame(1, PaperTrade::query()->count());

        $this->engine->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $this->stock->id,
            'side' => 'SELL',
            'order_type' => 'MARKET',
            'trading_style' => 'SWING',
            'quantity' => 2,
        ]);

        $position->refresh();
        $this->portfolio->refresh();
        $totalTradeNetPnl = (float) PaperTrade::query()->sum('net_pnl');

        $this->assertSame(PositionStatus::Closed, $position->status);
        $this->assertSame(2, PaperTrade::query()->count());
        $this->assertEqualsWithDelta(1000.00 + $totalTradeNetPnl, (float) $this->portfolio->available_cash, 0.0001);
        $this->assertEqualsWithDelta($totalTradeNetPnl, (float) $this->portfolio->realised_pnl, 0.0001);
    }

    public function test_non_marketable_limit_buy_reserves_cash_and_can_fill_or_cancel(): void
    {
        // Current LTP is 150.00; place LIMIT BUY at 145.00.
        $limitOrder = $this->engine->placeOrder($this->portfolio, [
            'instrument_id' => $this->stock->id,
            'side' => 'BUY',
            'order_type' => 'LIMIT',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'limit_price' => 145.00,
            'stop_loss_price' => 141.00,
        ]);

        $this->assertSame(OrderStatus::Open, $limitOrder->status);
        $this->portfolio->refresh();
        $this->assertGreaterThan(290.00, (float) $this->portfolio->reserved_cash);
        $this->assertEqualsWithDelta(
            1000.00 - (float) $this->portfolio->reserved_cash,
            (float) $this->portfolio->available_cash,
            0.0001
        );

        // Cancel releases reserved cash back to 1000.00.
        $cancelled = $this->engine->cancelOrder($limitOrder);
        $this->assertSame(OrderStatus::Cancelled, $cancelled->status);
        $this->portfolio->refresh();
        $this->assertEqualsWithDelta(0.0, (float) $this->portfolio->reserved_cash, 0.0001);
        $this->assertEqualsWithDelta(1000.00, (float) $this->portfolio->available_cash, 0.0001);

        // Place another LIMIT BUY at 145.00 and fill once market drops to 144.50.
        $limitOrder2 = $this->engine->placeOrder($this->portfolio, [
            'instrument_id' => $this->stock->id,
            'side' => 'BUY',
            'order_type' => 'LIMIT',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'limit_price' => 145.00,
            'stop_loss_price' => 141.00,
        ]);

        $this->stock->update(['last_price' => 144.50]);
        $filled = $this->engine->fillOpenLimitOrder($limitOrder2);
        $this->assertSame(OrderStatus::Filled, $filled->status);
        $this->assertEqualsWithDelta(144.50, (float) $filled->executed_price, 0.0001);
        $this->portfolio->refresh();
        $this->assertEqualsWithDelta(0.0, (float) $this->portfolio->reserved_cash, 0.0001);
    }

    public function test_buy_without_stop_loss_is_rejected_and_logged(): void
    {
        $this->expectException(PaperOrderRejectedException::class);

        try {
            $this->engine->placeOrder($this->portfolio, [
                'instrument_id' => $this->stock->id,
                'side' => 'BUY',
                'order_type' => 'MARKET',
                'trading_style' => 'INTRADAY',
                'quantity' => 2,
            ]);
        } finally {
            $rejected = PaperOrder::query()->where('status', OrderStatus::Rejected->value)->first();
            $this->assertNotNull($rejected);
            $this->assertSame(1, TradeDecisionLog::query()->where('decision', 'REJECTED')->count());
        }
    }

    public function test_buy_exceeding_one_percent_risk_is_rejected(): void
    {
        // Risk = (150 - 140) * 2 = ₹20.00 > ₹10.00 (1% of ₹1,000).
        $this->expectException(PaperOrderRejectedException::class);

        $this->engine->placeOrder($this->portfolio, [
            'instrument_id' => $this->stock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'stop_loss_price' => 140.00,
        ]);
    }

    public function test_daily_loss_circuit_breaker_blocks_new_buys_at_three_percent_loss(): void
    {
        $this->portfolio->update(['daily_realised_pnl' => -30.0000]);

        $this->expectException(PaperOrderRejectedException::class);

        $this->engine->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $this->stock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 1,
            'stop_loss_price' => 145.00,
        ]);
    }

    public function test_duplicate_idempotency_key_prevents_double_execution(): void
    {
        $key = 'order-unique-key-123';

        $first = $this->engine->placeOrder($this->portfolio, [
            'instrument_id' => $this->stock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'stop_loss_price' => 146.00,
            'idempotency_key' => $key,
        ]);

        $second = $this->engine->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $this->stock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'stop_loss_price' => 146.00,
            'idempotency_key' => $key,
        ]);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, PaperOrder::query()->count());
        $this->assertSame(2, PaperPosition::query()->firstOrFail()->quantity);
    }
}
