<?php

namespace Tests\Unit;

use App\Enums\OrderSide;
use App\Enums\OrderType;
use App\Enums\TradingStyle;
use App\Services\Trading\TransactionChargesService;
use Tests\TestCase;

class TransactionChargesServiceTest extends TestCase
{
    public function test_market_orders_apply_configured_slippage(): void
    {
        $service = new TransactionChargesService;

        $buy = $service->simulateExecutionPrice(OrderSide::Buy, OrderType::Market, 100.00, 5);
        $this->assertEqualsWithDelta(100.05, $buy['executed_price'], 0.0001);
        $this->assertEqualsWithDelta(0.25, $buy['slippage_amount'], 0.0001);

        $sell = $service->simulateExecutionPrice(OrderSide::Sell, OrderType::Market, 100.00, 5);
        $this->assertEqualsWithDelta(99.95, $sell['executed_price'], 0.0001);
        $this->assertEqualsWithDelta(0.25, $sell['slippage_amount'], 0.0001);
    }

    public function test_limit_orders_do_not_incur_adverse_slippage(): void
    {
        $service = new TransactionChargesService;

        $buyLimit = $service->simulateExecutionPrice(OrderSide::Buy, OrderType::Limit, 98.50, 4, 99.00);
        $this->assertEqualsWithDelta(98.50, $buyLimit['executed_price'], 0.0001);
        $this->assertEqualsWithDelta(0.0, $buyLimit['slippage_amount'], 0.0001);

        $sellLimit = $service->simulateExecutionPrice(OrderSide::Sell, OrderType::Limit, 102.00, 4, 101.00);
        $this->assertEqualsWithDelta(102.00, $sellLimit['executed_price'], 0.0001);
        $this->assertEqualsWithDelta(0.0, $sellLimit['slippage_amount'], 0.0001);
    }

    public function test_intraday_and_swing_charges_are_itemized_accurately(): void
    {
        $service = new TransactionChargesService;

        $intradayBuy = $service->calculateCharges(OrderSide::Buy, TradingStyle::Intraday, 200.00, 4);
        $this->assertEqualsWithDelta(800.00, $intradayBuy['gross_value'], 0.0001);
        $this->assertGreaterThan(0.0, $intradayBuy['brokerage']);
        $this->assertGreaterThan($intradayBuy['gross_value'], $intradayBuy['net_value']);

        $intradaySell = $service->calculateCharges(OrderSide::Sell, TradingStyle::Intraday, 200.00, 4);
        $this->assertGreaterThan(0.0, $intradaySell['stt']);
        $this->assertLessThan($intradaySell['gross_value'], $intradaySell['net_value']);

        $swingBuy = $service->calculateCharges(OrderSide::Buy, TradingStyle::Swing, 200.00, 4);
        $this->assertEqualsWithDelta(0.0, $swingBuy['brokerage'], 0.0001);
        $this->assertGreaterThan(0.0, $swingBuy['stt']);
        $this->assertGreaterThan(0.0, $swingBuy['stamp_duty']);
    }
}
