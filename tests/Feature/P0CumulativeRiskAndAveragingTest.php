<?php

namespace Tests\Feature;

use App\Enums\OrderSide;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TradingStyle;
use App\Exceptions\PaperOrderRejectedException;
use App\Models\Instrument;
use App\Models\PaperPortfolio;
use App\Models\PaperPosition;
use App\Models\TradeDecisionLog;
use App\Models\User;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\RiskManagementService;
use App\Services\Trading\VirtualPortfolioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class P0CumulativeRiskAndAveragingTest extends TestCase
{
    use RefreshDatabase;

    private VirtualPortfolioService $portfolioService;

    private ManualPaperTradingEngine $engine;

    private RiskManagementService $riskService;

    private PaperPortfolio $portfolio;

    private Instrument $stockA;

    private Instrument $stockB;

    private Instrument $stockC;

    private Instrument $stockD;

    protected function setUp(): void
    {
        parent::setUp();

        $this->portfolioService = app(VirtualPortfolioService::class);
        $this->engine = app(ManualPaperTradingEngine::class);
        $this->riskService = app(RiskManagementService::class);

        $user = User::factory()->create();
        $this->portfolio = $this->portfolioService->getOrCreateDefaultPortfolio($user);

        $this->stockA = $this->createStock('NHPC', 90.00);
        $this->stockB = $this->createStock('PNB', 100.00);
        $this->stockC = $this->createStock('TATASTEEL', 150.00);
        $this->stockD = $this->createStock('ONGC', 200.00);
    }

    public function test_slippage_adjusted_risk_rejects_raw_10_rupee_order_exceeding_cap_with_costs(): void
    {
        // 4 shares @ ₹150 with SL ₹147.50 => raw price risk = ₹10.00,
        // but 5 bps entry slippage + 5 bps exit slippage + charges > ₹10.00 => MUST reject!
        $this->expectException(PaperOrderRejectedException::class);

        try {
            $this->engine->placeOrder($this->portfolio, [
                'instrument_id' => $this->stockC->id,
                'side' => OrderSide::Buy->value,
                'order_type' => OrderType::Market->value,
                'trading_style' => TradingStyle::Intraday->value,
                'quantity' => 4,
                'stop_loss_price' => 147.50,
            ]);
        } finally {
            $log = TradeDecisionLog::query()->latest('id')->firstOrFail();
            $this->assertSame('REJECTED', $log->decision);
            $this->assertGreaterThan(10.00, $log->risk_snapshot['per_trade_risk']);
            $this->assertArrayHasKey('risk_calculation_inputs', $log->risk_snapshot);
            $this->assertArrayHasKey('estimated_slippage', $log->risk_snapshot);
            $this->assertArrayHasKey('estimated_charges', $log->risk_snapshot);
            $this->assertArrayHasKey('aggregate_open_risk', $log->risk_snapshot);
            $this->assertArrayHasKey('daily_loss_status', $log->risk_snapshot);
        }
    }

    public function test_aggregate_open_position_risk_blocks_fourth_position_above_3_percent_cap(): void
    {
        // Position 1: 2 NHPC @ ₹90, SL ₹85.60 => ~₹9.15 risk
        $this->engine->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $this->stockA->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'stop_loss_price' => 85.60,
        ]);

        // Position 2: 2 PNB @ ₹100, SL ₹95.50 => ~₹9.37 risk (aggregate ~₹18.52)
        $this->engine->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $this->stockB->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'stop_loss_price' => 95.50,
        ]);

        // Position 3: 2 TATASTEEL @ ₹150, SL ₹145.60 => ~₹9.36 risk (aggregate ~₹27.88 <= ₹30.00)
        $this->engine->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $this->stockC->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'stop_loss_price' => 145.60,
        ]);

        $this->assertSame(3, PaperPosition::query()->where('status', 'OPEN')->count());

        // Position 4: 1 ONGC @ ₹200, SL ₹192 => ~₹8.40 risk => aggregate ~₹36.28 > ₹30.00 => REJECTED!
        $this->expectException(PaperOrderRejectedException::class);

        $this->engine->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $this->stockD->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 1,
            'stop_loss_price' => 192.00,
        ]);
    }

    public function test_remaining_daily_loss_budget_prevents_double_counting_and_caps_new_risk(): void
    {
        // Already realised -₹22.00 loss today on ₹1,000 => remaining daily loss budget = ₹8.00.
        $this->portfolio->update(['daily_realised_pnl' => -22.00]);

        // ₹9.00 risk trade (> ₹8.00 remaining budget) must be rejected.
        try {
            $this->engine->placeOrder($this->portfolio->fresh(), [
                'instrument_id' => $this->stockB->id,
                'side' => 'BUY',
                'order_type' => 'MARKET',
                'trading_style' => 'INTRADAY',
                'quantity' => 2,
                'stop_loss_price' => 95.60,
            ]);
            $this->fail('Expected rejection due to remaining daily loss budget.');
        } catch (PaperOrderRejectedException $e) {
            $this->assertStringContainsString('remaining daily loss budget', $e->getMessage());
        }

        // ₹6.50 risk trade (<= ₹8.00 remaining budget) is allowed.
        $order = $this->engine->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $this->stockB->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'stop_loss_price' => 97.00,
        ]);

        $this->assertSame(OrderStatus::Filled, $order->status);
    }

    public function test_position_averaging_allows_safe_addition_and_rejects_unsafe_addition(): void
    {
        // Initial buy: 2 TATASTEEL @ ₹150, SL ₹148 => risk ~₹4.75 <= ₹10.00.
        $this->engine->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $this->stockC->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'stop_loss_price' => 148.00,
        ]);

        // Safe addition: +1 TATASTEEL @ ₹150 with SL ₹148 => total 3 shares, risk ~₹6.95 <= ₹10.00.
        $safeAdd = $this->engine->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $this->stockC->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 1,
            'stop_loss_price' => 148.00,
        ]);
        $this->assertSame(OrderStatus::Filled, $safeAdd->status);

        $position = PaperPosition::query()->firstOrFail();
        $this->assertSame(3, $position->quantity);
        $prevAvg = (float) $position->average_entry_price;
        $prevInvested = (float) $position->invested_value;

        // Unsafe addition: +3 more shares with SL ₹148 => 6 shares * ₹2+ = ~₹13.30 > ₹10.00 => REJECTED!
        try {
            $this->engine->placeOrder($this->portfolio->fresh(), [
                'instrument_id' => $this->stockC->id,
                'side' => 'BUY',
                'order_type' => 'MARKET',
                'trading_style' => 'INTRADAY',
                'quantity' => 3,
                'stop_loss_price' => 148.00,
            ]);
            $this->fail('Expected position averaging rejection.');
        } catch (PaperOrderRejectedException $e) {
            $this->assertStringContainsString('exceeds the', $e->getMessage());
        }

        // Previous valid position must remain completely unchanged.
        $position->refresh();
        $this->assertSame(3, $position->quantity);
        $this->assertEqualsWithDelta($prevAvg, (float) $position->average_entry_price, 0.0001);
        $this->assertEqualsWithDelta($prevInvested, (float) $position->invested_value, 0.0001);

        // Unsafe SL direction against new weighted average: price drops to 140, SL 146 (< 140? No, > 140 and below avg ~147)
        // Test SL above new weighted average (e.g. price moves to ₹155, user sends SL ₹152 which is > new avg ~₹151.25).
        $this->stockC->update(['last_price' => 155.00]);
        try {
            $this->engine->placeOrder($this->portfolio->fresh(), [
                'instrument_id' => $this->stockC->id,
                'side' => 'BUY',
                'order_type' => 'MARKET',
                'trading_style' => 'INTRADAY',
                'quantity' => 1,
                'stop_loss_price' => 152.00,
            ]);
            $this->fail('Expected SL above weighted average rejection.');
        } catch (PaperOrderRejectedException $e) {
            $this->assertStringContainsString('weighted-average entry', $e->getMessage());
        }
    }

    public function test_short_and_long_slippage_adjusted_risk_helper_computes_both_directions(): void
    {
        $longRisk = $this->riskService->calculateSlippageAdjustedOrderRisk(
            side: OrderSide::Buy,
            orderType: OrderType::Market,
            style: TradingStyle::Intraday,
            quantity: 2,
            referencePrice: 100.00,
            limitPrice: null,
            stopLossPrice: 96.00,
        );

        $this->assertGreaterThan(100.00, $longRisk['expected_entry_price']);
        $this->assertLessThan(96.00, $longRisk['expected_stop_exit_price']);
        $this->assertGreaterThan(8.00, $longRisk['planned_trade_risk']);

        $shortRisk = $this->riskService->calculateSlippageAdjustedOrderRisk(
            side: OrderSide::Sell,
            orderType: OrderType::Market,
            style: TradingStyle::Intraday,
            quantity: 2,
            referencePrice: 100.00,
            limitPrice: null,
            stopLossPrice: 104.00,
        );

        $this->assertLessThan(100.00, $shortRisk['expected_entry_price']);
        $this->assertGreaterThan(104.00, $shortRisk['expected_stop_exit_price']);
        $this->assertGreaterThan(8.00, $shortRisk['planned_trade_risk']);
    }

    private function createStock(string $symbol, float $price): Instrument
    {
        return Instrument::query()->create([
            'symbol' => $symbol,
            'exchange' => 'NSE',
            'name' => $symbol.' (DEMO)',
            'series' => 'EQ',
            'last_price' => $price,
            'previous_close' => $price - 1.0,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);
    }
}
