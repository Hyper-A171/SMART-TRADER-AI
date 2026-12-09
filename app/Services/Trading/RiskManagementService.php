<?php

namespace App\Services\Trading;

use App\Enums\OrderSide;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PositionStatus;
use App\Enums\TradingStyle;
use App\Models\Instrument;
use App\Models\PaperOrder;
use App\Models\PaperPortfolio;
use App\Models\PaperPosition;

/**
 * Authoritative portfolio-level risk management engine enforcing:
 * - Paper-only execution (real trading strictly disabled)
 * - Mandatory stop-loss and directional price validation
 * - Slippage-adjusted & charge-inclusive 1% per-trade risk limit
 * - Cumulative aggregate open-position risk & 3% daily loss circuit breaker
 * - Position-averaging weighted entry & risk revalidation
 */
class RiskManagementService
{
    public function __construct(
        private readonly TransactionChargesService $chargesService,
    ) {}

    /**
     * Calculate slippage-adjusted planned risk for a single order (LONG or SHORT).
     *
     * @return array{
     *     expected_entry_price: float,
     *     expected_stop_exit_price: float,
     *     risk_per_share: float,
     *     estimated_entry_slippage: float,
     *     estimated_exit_slippage: float,
     *     estimated_entry_charges: float,
     *     estimated_exit_charges: float,
     *     planned_trade_risk: float
     * }
     */
    public function calculateSlippageAdjustedOrderRisk(
        OrderSide $side,
        OrderType $orderType,
        TradingStyle $style,
        int $quantity,
        float $referencePrice,
        ?float $limitPrice,
        float $stopLossPrice,
    ): array {
        $entrySim = $this->chargesService->simulateExecutionPrice(
            side: $side,
            orderType: $orderType,
            marketPrice: $referencePrice,
            quantity: max(1, $quantity),
            limitPrice: $limitPrice,
        );

        $expectedEntry = $entrySim['executed_price'];
        $entryCharges = $this->chargesService->calculateCharges(
            side: $side,
            style: $style,
            executedPrice: $expectedEntry,
            quantity: max(1, $quantity),
        );

        // Stop-loss exits execute as market orders under adverse conditions.
        $exitSide = $side === OrderSide::Buy ? OrderSide::Sell : OrderSide::Buy;
        $slExitSim = $this->chargesService->simulateExecutionPrice(
            side: $exitSide,
            orderType: OrderType::Market,
            marketPrice: $stopLossPrice,
            quantity: max(1, $quantity),
            limitPrice: null,
        );

        $expectedStopExit = $slExitSim['executed_price'];
        $exitCharges = $this->chargesService->calculateCharges(
            side: $exitSide,
            style: $style,
            executedPrice: $expectedStopExit,
            quantity: max(1, $quantity),
        );

        $riskPerShare = $side === OrderSide::Buy
            ? DecimalMath::sub($expectedEntry, $expectedStopExit)
            : DecimalMath::sub($expectedStopExit, $expectedEntry);

        $priceRisk = DecimalMath::mul(max(0.0, $riskPerShare), max(1, $quantity));
        $plannedTradeRisk = DecimalMath::add(
            DecimalMath::add($priceRisk, $entryCharges['total_charges']),
            $exitCharges['total_charges']
        );

        return [
            'expected_entry_price' => $expectedEntry,
            'expected_stop_exit_price' => $expectedStopExit,
            'risk_per_share' => $riskPerShare,
            'estimated_entry_slippage' => $entrySim['slippage_amount'],
            'estimated_exit_slippage' => $slExitSim['slippage_amount'],
            'estimated_entry_charges' => $entryCharges['total_charges'],
            'estimated_exit_charges' => $exitCharges['total_charges'],
            'planned_trade_risk' => $plannedTradeRisk,
        ];
    }

    /**
     * Calculate maximum safe quantity for an automated or assisted BUY entry respecting:
     * 1% per-trade slippage-adjusted risk, aggregate open risk, remaining daily loss budget, and cash.
     */
    public function calculateSafeOrderQuantity(
        PaperPortfolio $portfolio,
        Instrument $instrument,
        TradingStyle $style,
        OrderType $orderType,
        float $referencePrice,
        float $stopLossPrice,
        ?float $limitPrice = null,
    ): int {
        if ($referencePrice <= 0.0 || $stopLossPrice <= 0.0 || $stopLossPrice >= $referencePrice) {
            return 0;
        }

        $lotSize = max(1, (int) $instrument->lot_size);
        $availableCash = (float) $portfolio->available_cash;
        $maxCashQty = (int) (floor((int) floor($availableCash / $referencePrice) / $lotSize) * $lotSize);

        if ($maxCashQty < $lotSize) {
            return 0;
        }

        $bestQty = 0;
        for ($qty = $lotSize; $qty <= $maxCashQty; $qty += $lotSize) {
            $execSim = $this->chargesService->simulateExecutionPrice(
                side: OrderSide::Buy,
                orderType: $orderType,
                marketPrice: $referencePrice,
                quantity: $qty,
                limitPrice: $limitPrice,
            );
            $charges = $this->chargesService->calculateCharges(
                side: OrderSide::Buy,
                style: $style,
                executedPrice: $execSim['executed_price'],
                quantity: $qty,
            );

            $validation = $this->validateOrder(
                portfolio: $portfolio,
                instrument: $instrument,
                side: OrderSide::Buy,
                orderType: $orderType,
                style: $style,
                quantity: $qty,
                referencePrice: $referencePrice,
                limitPrice: $limitPrice,
                stopLossPrice: $stopLossPrice,
                targetPrice: null,
                requiredNetCash: $charges['net_value'],
                estimatedEntryCharges: $charges['total_charges'],
                estimatedEntrySlippage: $execSim['slippage_amount'],
            );

            if (! $validation['passed']) {
                break;
            }

            $bestQty = $qty;
        }

        return $bestQty;
    }

    /**
     * Authoritative risk validation workflow for both manual and automated paper orders.
     *
     * @return array{passed: bool, reason: ?string, snapshot: array<string, mixed>}
     */
    public function validateOrder(
        PaperPortfolio $portfolio,
        Instrument $instrument,
        OrderSide $side,
        OrderType $orderType,
        TradingStyle $style,
        int $quantity,
        float $referencePrice,
        ?float $limitPrice,
        ?float $stopLossPrice,
        ?float $targetPrice,
        float $requiredNetCash,
        ?PaperPosition $openPosition = null,
        ?float $estimatedEntryCharges = null,
        ?float $estimatedEntrySlippage = null,
        ?int $excludeOrderId = null,
    ): array {
        $equity = max(0.0, $portfolio->totalPortfolioValue());
        $maxRiskAmount = $portfolio->maxRiskPerTradeAmount();
        $maxDailyLoss = $portfolio->maxDailyLossAmount();
        $maxAggregatePct = (float) config('trading.max_aggregate_open_risk_pct', (float) $portfolio->max_daily_loss_pct);
        $maxAggregateRiskCap = DecimalMath::mul($equity, DecimalMath::div($maxAggregatePct, 100.0, 8));
        $dailyPnl = $portfolio->dailyPnl();
        $remainingDailyLossBudget = max(0.0, DecimalMath::add($maxDailyLoss, $dailyPnl));

        $snapshot = [
            'risk_calculation_inputs' => [
                'portfolio_equity' => $equity,
                'risk_per_trade_pct' => (float) $portfolio->risk_per_trade_pct,
                'max_daily_loss_pct' => (float) $portfolio->max_daily_loss_pct,
                'max_aggregate_open_risk_pct' => $maxAggregatePct,
                'market_slippage_bps' => (float) config('trading.charges.market_slippage_bps', 5.0),
                'trading_style' => $style->value,
                'order_type' => $orderType->value,
                'side' => $side->value,
            ],
            'paper_only' => (bool) config('trading.paper_only', true),
            'real_trading_enabled' => (bool) config('trading.real_trading_enabled', false),
            'entry_reference_price' => $referencePrice,
            'expected_execution_price' => $limitPrice ?? $referencePrice,
            'stop_loss_price' => $stopLossPrice,
            'target_price' => $targetPrice,
            'quantity' => $quantity,
            'estimated_slippage' => $estimatedEntrySlippage ?? 0.0,
            'estimated_charges' => $estimatedEntryCharges ?? 0.0,
            'per_trade_risk' => 0.0,
            'aggregate_open_risk' => 0.0,
            'daily_loss_status' => [
                'daily_realised_pnl' => (float) $portfolio->daily_realised_pnl,
                'unrealised_pnl' => (float) $portfolio->unrealised_pnl,
                'daily_pnl' => $dailyPnl,
                'max_daily_loss' => $maxDailyLoss,
                'remaining_daily_loss_budget' => $remainingDailyLossBudget,
            ],
            'max_risk_per_trade' => $maxRiskAmount,
            'max_aggregate_risk_cap' => $maxAggregateRiskCap,
            'available_cash' => (float) $portfolio->available_cash,
            'final_decision' => 'PENDING',
            'rejection_reason' => null,
        ];

        // 1. Real trading is strictly disabled; only active paper portfolios are permitted.
        if (config('trading.real_trading_enabled', false) !== false || ! config('trading.paper_only', true) || ! $portfolio->is_paper_only) {
            return $this->fail('Real-money trading is disabled. Only paper trading is allowed.', $snapshot);
        }

        // 2. Instrument sanity checks.
        if (! $instrument->is_active || $instrument->exchange !== 'NSE') {
            return $this->fail('Only active NSE equity instruments can be traded.', $snapshot);
        }

        if ($quantity <= 0 || $referencePrice <= 0.0) {
            return $this->fail('Quantity and market price must be greater than zero.', $snapshot);
        }

        if ($orderType === OrderType::Limit && ($limitPrice === null || $limitPrice <= 0.0)) {
            return $this->fail('A valid positive limit price is required for LIMIT orders.', $snapshot);
        }

        if ($side === OrderSide::Buy) {
            return $this->validateBuyOrder(
                portfolio: $portfolio,
                orderType: $orderType,
                style: $style,
                quantity: $quantity,
                referencePrice: $referencePrice,
                limitPrice: $limitPrice,
                stopLossPrice: $stopLossPrice,
                targetPrice: $targetPrice,
                requiredNetCash: $requiredNetCash,
                maxRiskAmount: $maxRiskAmount,
                maxAggregateRiskCap: $maxAggregateRiskCap,
                maxDailyLoss: $maxDailyLoss,
                dailyPnl: $dailyPnl,
                remainingDailyLossBudget: $remainingDailyLossBudget,
                openPosition: $openPosition,
                excludeOrderId: $excludeOrderId,
                snapshot: $snapshot,
            );
        }

        return $this->validateSellOrder(
            quantity: $quantity,
            openPosition: $openPosition,
            snapshot: $snapshot,
        );
    }

    /**
     * Validate BUY entry (and position-averaging additions) with slippage-adjusted,
     * per-trade, aggregate open-position, and daily-loss budget rules.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array{passed: bool, reason: ?string, snapshot: array<string, mixed>}
     */
    private function validateBuyOrder(
        PaperPortfolio $portfolio,
        OrderType $orderType,
        TradingStyle $style,
        int $quantity,
        float $referencePrice,
        ?float $limitPrice,
        ?float $stopLossPrice,
        ?float $targetPrice,
        float $requiredNetCash,
        float $maxRiskAmount,
        float $maxAggregateRiskCap,
        float $maxDailyLoss,
        float $dailyPnl,
        float $remainingDailyLossBudget,
        ?PaperPosition $openPosition,
        ?int $excludeOrderId,
        array $snapshot,
    ): array {
        // Daily loss circuit breaker (3% max daily loss).
        if ($dailyPnl <= -$maxDailyLoss) {
            return $this->fail(
                sprintf(
                    'Maximum daily loss limit of ₹%.2f (%.2f%%) reached (current daily P&L: ₹%.2f). New BUY orders are blocked today.',
                    $maxDailyLoss,
                    (float) $portfolio->max_daily_loss_pct,
                    $dailyPnl
                ),
                $snapshot
            );
        }

        // Mandatory Stop-Loss check.
        if (config('trading.mandatory_stop_loss', true) && ($stopLossPrice === null || $stopLossPrice <= 0.0)) {
            return $this->fail('A mandatory stop-loss price is required for every BUY order.', $snapshot);
        }

        $orderRisk = $this->calculateSlippageAdjustedOrderRisk(
            side: OrderSide::Buy,
            orderType: $orderType,
            style: $style,
            quantity: $quantity,
            referencePrice: $referencePrice,
            limitPrice: $limitPrice,
            stopLossPrice: (float) $stopLossPrice,
        );

        $expectedEntry = $orderRisk['expected_entry_price'];
        $snapshot['expected_execution_price'] = $expectedEntry;
        $snapshot['estimated_slippage'] = DecimalMath::add($orderRisk['estimated_entry_slippage'], $orderRisk['estimated_exit_slippage']);
        $snapshot['estimated_charges'] = DecimalMath::add($orderRisk['estimated_entry_charges'], $orderRisk['estimated_exit_charges']);

        if ($stopLossPrice !== null && $stopLossPrice >= $expectedEntry) {
            return $this->fail(
                sprintf(
                    'Stop-loss price (₹%.2f) must be strictly below expected entry price (₹%.2f) for a LONG BUY.',
                    $stopLossPrice,
                    $expectedEntry
                ),
                $snapshot
            );
        }

        if ($targetPrice !== null && $targetPrice <= $expectedEntry) {
            return $this->fail(
                sprintf(
                    'Target price (₹%.2f) must be strictly above expected entry price (₹%.2f) for a LONG BUY.',
                    $targetPrice,
                    $expectedEntry
                ),
                $snapshot
            );
        }

        // Position-averaging revalidation when adding to an existing open position.
        if ($openPosition !== null && $openPosition->quantity > 0) {
            $oldQty = $openPosition->quantity;
            $totalQty = $oldQty + $quantity;
            $oldEntryValue = (float) $openPosition->invested_value;
            $newEntryValue = DecimalMath::mul($expectedEntry, $quantity);
            $newAvgEntry = DecimalMath::div(DecimalMath::add($oldEntryValue, $newEntryValue), $totalQty);

            if ($stopLossPrice >= $newAvgEntry) {
                return $this->fail(
                    sprintf(
                        'Proposed stop-loss (₹%.2f) must be strictly below new weighted-average entry (₹%.2f).',
                        $stopLossPrice,
                        $newAvgEntry
                    ),
                    $snapshot
                );
            }

            $combinedSlExitSim = $this->chargesService->simulateExecutionPrice(
                side: OrderSide::Sell,
                orderType: OrderType::Market,
                marketPrice: (float) $stopLossPrice,
                quantity: $totalQty,
            );
            $combinedSlExitPrice = $combinedSlExitSim['executed_price'];
            $combinedExitCharges = $this->chargesService->calculateCharges(
                side: OrderSide::Sell,
                style: $style,
                executedPrice: $combinedSlExitPrice,
                quantity: $totalQty,
            )['total_charges'];

            $combinedPriceRisk = DecimalMath::mul(DecimalMath::sub($newAvgEntry, $combinedSlExitPrice), $totalQty);
            $resultingPositionRisk = DecimalMath::add(
                DecimalMath::add($combinedPriceRisk, (float) $openPosition->total_charges),
                DecimalMath::add($orderRisk['estimated_entry_charges'], $combinedExitCharges)
            );

            $snapshot['position_averaging'] = [
                'old_quantity' => $oldQty,
                'added_quantity' => $quantity,
                'total_quantity' => $totalQty,
                'old_average_entry' => (float) $openPosition->average_entry_price,
                'new_average_entry' => $newAvgEntry,
                'resulting_position_risk' => $resultingPositionRisk,
            ];
            $snapshot['per_trade_risk'] = $resultingPositionRisk;
            $effectiveTradeRisk = $resultingPositionRisk;

            // Remaining downside from current/expected price to stop-loss without double-counting MTM loss.
            $oldDownsideFromCurrent = DecimalMath::mul(max(0.0, DecimalMath::sub((float) $openPosition->current_price, $combinedSlExitPrice)), $oldQty);
            $newSliceDownside = DecimalMath::mul(max(0.0, DecimalMath::sub($expectedEntry, $combinedSlExitPrice)), $quantity);
            $remainingDownsideFromCurrent = DecimalMath::add(
                DecimalMath::add($oldDownsideFromCurrent, $newSliceDownside),
                DecimalMath::add($orderRisk['estimated_entry_charges'], $combinedExitCharges)
            );
        } else {
            $effectiveTradeRisk = $orderRisk['planned_trade_risk'];
            $snapshot['per_trade_risk'] = $effectiveTradeRisk;
            $remainingDownsideFromCurrent = $effectiveTradeRisk;
        }

        // 1% Risk-per-trade check (after slippage and charges).
        if ($effectiveTradeRisk > ($maxRiskAmount + 0.0001)) {
            $riskPerShare = max(0.0001, $orderRisk['risk_per_share']);
            $maxQty = (int) floor($maxRiskAmount / $riskPerShare);

            return $this->fail(
                sprintf(
                    'Slippage & charge-adjusted risk ₹%.2f exceeds the %.2f%% per-trade limit of ₹%.2f (max ~%d shares at this stop-loss).',
                    $effectiveTradeRisk,
                    (float) $portfolio->risk_per_trade_pct,
                    $maxRiskAmount,
                    $maxQty
                ),
                $snapshot
            );
        }

        // Aggregate open-position risk across all OTHER open positions & pending open BUY limit orders.
        $otherExposure = $this->computeOtherOpenExposure($portfolio, $openPosition?->id, $excludeOrderId);
        $newAggregateOpenRisk = DecimalMath::add($otherExposure['entry_to_sl_risk'], $effectiveTradeRisk);
        $totalRemainingDownside = DecimalMath::add($otherExposure['current_to_sl_downside'], $remainingDownsideFromCurrent);

        $snapshot['aggregate_open_risk'] = $newAggregateOpenRisk;
        $snapshot['total_remaining_downside_to_sl'] = $totalRemainingDownside;

        if ($newAggregateOpenRisk > ($maxAggregateRiskCap + 0.0001)) {
            return $this->fail(
                sprintf(
                    'Aggregate open-position risk ₹%.2f would exceed portfolio exposure limit of ₹%.2f.',
                    $newAggregateOpenRisk,
                    $maxAggregateRiskCap
                ),
                $snapshot
            );
        }

        if ($totalRemainingDownside > ($remainingDailyLossBudget + 0.0001)) {
            return $this->fail(
                sprintf(
                    'Combined remaining downside to stop-loss ₹%.2f exceeds remaining daily loss budget of ₹%.2f.',
                    $totalRemainingDownside,
                    $remainingDailyLossBudget
                ),
                $snapshot
            );
        }

        // Available virtual cash check (including brokerage & statutory charges).
        $availableCash = (float) $portfolio->available_cash;
        $snapshot['required_net_cash'] = $requiredNetCash;

        if ($requiredNetCash > ($availableCash + 0.0001)) {
            return $this->fail(
                sprintf(
                    'Insufficient virtual cash. Required ₹%.2f (incl. charges), available ₹%.2f.',
                    $requiredNetCash,
                    $availableCash
                ),
                $snapshot
            );
        }

        $snapshot['final_decision'] = 'APPROVED';

        return [
            'passed' => true,
            'reason' => null,
            'snapshot' => $snapshot,
        ];
    }

    /**
     * Compute aggregate risk across existing open positions and open BUY limit orders
     * (excluding the position currently being averaged and any limit order being filled).
     *
     * @return array{entry_to_sl_risk: float, current_to_sl_downside: float}
     */
    public function computeOtherOpenExposure(
        PaperPortfolio $portfolio,
        ?int $excludePositionId = null,
        ?int $excludeOrderId = null,
    ): array {
        $openPositions = PaperPosition::query()
            ->where('portfolio_id', $portfolio->id)
            ->where('status', PositionStatus::Open->value)
            ->when($excludePositionId !== null, fn ($q) => $q->where('id', '!=', $excludePositionId))
            ->get();

        $entryToSlTotal = 0.0;
        $currentToSlTotal = 0.0;

        foreach ($openPositions as $pos) {
            if ($pos->quantity <= 0) {
                continue;
            }

            $isShort = strtoupper((string) $pos->side) === 'SHORT';
            $exitSide = $isShort ? OrderSide::Buy : OrderSide::Sell;
            $slPrice = (float) $pos->stop_loss_price;

            $slExitSim = $this->chargesService->simulateExecutionPrice(
                side: $exitSide,
                orderType: OrderType::Market,
                marketPrice: $slPrice,
                quantity: $pos->quantity,
            );
            $slExitPrice = $slExitSim['executed_price'];
            $exitCharges = $this->chargesService->calculateCharges(
                side: $exitSide,
                style: $pos->trading_style,
                executedPrice: $slExitPrice,
                quantity: $pos->quantity,
            )['total_charges'];

            $avgEntry = (float) $pos->average_entry_price;
            $current = (float) $pos->current_price;

            $entryDiff = $isShort
                ? max(0.0, DecimalMath::sub($slExitPrice, $avgEntry))
                : max(0.0, DecimalMath::sub($avgEntry, $slExitPrice));
            $currentDiff = $isShort
                ? max(0.0, DecimalMath::sub($slExitPrice, $current))
                : max(0.0, DecimalMath::sub($current, $slExitPrice));

            $posEntryRisk = DecimalMath::add(
                DecimalMath::add(DecimalMath::mul($entryDiff, $pos->quantity), (float) $pos->total_charges),
                $exitCharges
            );
            $posRemainingDownside = DecimalMath::add(
                DecimalMath::mul($currentDiff, $pos->quantity),
                $exitCharges
            );

            $entryToSlTotal = DecimalMath::add($entryToSlTotal, $posEntryRisk);
            $currentToSlTotal = DecimalMath::add($currentToSlTotal, $posRemainingDownside);
        }

        // Account for pending OPEN BUY limit orders with reserved cash and stop-losses.
        $openBuyLimits = PaperOrder::query()
            ->where('portfolio_id', $portfolio->id)
            ->where('status', OrderStatus::Open->value)
            ->where('side', OrderSide::Buy->value)
            ->when($excludeOrderId !== null, fn ($q) => $q->where('id', '!=', $excludeOrderId))
            ->get();

        foreach ($openBuyLimits as $limitOrder) {
            if ($limitOrder->stop_loss_price === null || $limitOrder->limit_price === null) {
                continue;
            }

            $limitRisk = $this->calculateSlippageAdjustedOrderRisk(
                side: OrderSide::Buy,
                orderType: OrderType::Limit,
                style: $limitOrder->trading_style,
                quantity: $limitOrder->quantity,
                referencePrice: (float) $limitOrder->limit_price,
                limitPrice: (float) $limitOrder->limit_price,
                stopLossPrice: (float) $limitOrder->stop_loss_price,
            );

            $entryToSlTotal = DecimalMath::add($entryToSlTotal, $limitRisk['planned_trade_risk']);
            $currentToSlTotal = DecimalMath::add($currentToSlTotal, $limitRisk['planned_trade_risk']);
        }

        return [
            'entry_to_sl_risk' => $entryToSlTotal,
            'current_to_sl_downside' => $currentToSlTotal,
        ];
    }

    /**
     * Validate SELL exit rules against open position holdings.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array{passed: bool, reason: ?string, snapshot: array<string, mixed>}
     */
    private function validateSellOrder(
        int $quantity,
        ?PaperPosition $openPosition,
        array $snapshot,
    ): array {
        if ($openPosition === null || $openPosition->quantity <= 0) {
            return $this->fail('No open LONG position found for this instrument and trading style to SELL.', $snapshot);
        }

        $snapshot['open_position_quantity'] = $openPosition->quantity;

        if ($quantity > $openPosition->quantity) {
            return $this->fail(
                sprintf(
                    'Cannot SELL %d shares; only %d shares held in open position.',
                    $quantity,
                    $openPosition->quantity
                ),
                $snapshot
            );
        }

        $snapshot['final_decision'] = 'APPROVED';

        return [
            'passed' => true,
            'reason' => null,
            'snapshot' => $snapshot,
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array{passed: bool, reason: string, snapshot: array<string, mixed>}
     */
    private function fail(string $reason, array $snapshot): array
    {
        $snapshot['final_decision'] = 'REJECTED';
        $snapshot['rejection_reason'] = $reason;

        return [
            'passed' => false,
            'reason' => $reason,
            'snapshot' => $snapshot,
        ];
    }
}
