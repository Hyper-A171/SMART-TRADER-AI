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
        ?float $tickSize = null,
    ): array {
        $entrySim = $this->chargesService->simulateExecutionPrice(
            side: $side,
            orderType: $orderType,
            marketPrice: $referencePrice,
            quantity: max(1, $quantity),
            limitPrice: $limitPrice,
            tickSize: $tickSize,
            applyMarketableLimitSlippage: true,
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
            tickSize: $tickSize,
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
     * Pure, side-effect-free BUY evaluation over portfolio/simulation state snapshots.
     * Shared across live manual orders, automated paper trading, and historical backtesting.
     *
     * @param  array{quantity: int, invested_value: float, average_entry_price: float, current_price: float, total_charges: float}|null  $existingPositionState
     * @return array{
     *     passed: bool,
     *     failure_category: ?string,
     *     reason: ?string,
     *     exec_sim: array{executed_price: float, slippage_per_unit: float, slippage_amount: float},
     *     charges_preview: array<string, float>,
     *     snapshot: array<string, mixed>
     * }
     */
    public function evaluateSimulatedBuyState(
        OrderType $orderType,
        TradingStyle $style,
        int $quantity,
        float $referencePrice,
        ?float $limitPrice,
        ?float $stopLossPrice,
        ?float $targetPrice,
        float $availableCash,
        float $equity,
        float $dailyStartEquity,
        float $dailyRealisedPnl,
        float $unrealisedPnl,
        float $riskPerTradePct,
        float $maxDailyLossPct,
        float $maxAggregateRiskPct,
        float $otherEntryToSlRisk = 0.0,
        float $otherCurrentToSlDownside = 0.0,
        ?array $existingPositionState = null,
        ?float $tickSize = null,
    ): array {
        $safeQty = max(1, $quantity);
        $execSim = $this->chargesService->simulateExecutionPrice(
            side: OrderSide::Buy,
            orderType: $orderType,
            marketPrice: $referencePrice,
            quantity: $safeQty,
            limitPrice: $limitPrice,
            tickSize: $tickSize,
            applyMarketableLimitSlippage: true,
        );
        $chargesPreview = $this->chargesService->calculateCharges(
            side: OrderSide::Buy,
            style: $style,
            executedPrice: $execSim['executed_price'],
            quantity: $safeQty,
        );

        $equityClean = max(0.0, $equity);
        $maxRiskAmount = DecimalMath::mul($equityClean, DecimalMath::div($riskPerTradePct, 100.0, 8));
        $baseDailyEquity = $dailyStartEquity > 0.0 ? $dailyStartEquity : $equityClean;
        $maxDailyLoss = DecimalMath::mul($baseDailyEquity, DecimalMath::div($maxDailyLossPct, 100.0, 8));
        $maxAggregateRiskCap = DecimalMath::mul($equityClean, DecimalMath::div($maxAggregateRiskPct, 100.0, 8));
        $dailyPnl = DecimalMath::add($dailyRealisedPnl, $unrealisedPnl);
        $remainingDailyLossBudget = max(0.0, DecimalMath::add($maxDailyLoss, $dailyPnl));

        $snapshot = [
            'risk_calculation_inputs' => [
                'portfolio_equity' => $equityClean,
                'risk_per_trade_pct' => $riskPerTradePct,
                'max_daily_loss_pct' => $maxDailyLossPct,
                'max_aggregate_open_risk_pct' => $maxAggregateRiskPct,
                'market_slippage_bps' => (float) config('trading.charges.market_slippage_bps', 5.0),
                'trading_style' => $style->value,
                'order_type' => $orderType->value,
                'side' => OrderSide::Buy->value,
            ],
            'paper_only' => (bool) config('trading.paper_only', true),
            'real_trading_enabled' => (bool) config('trading.real_trading_enabled', false),
            'entry_reference_price' => $referencePrice,
            'expected_execution_price' => $execSim['executed_price'],
            'stop_loss_price' => $stopLossPrice,
            'target_price' => $targetPrice,
            'quantity' => $quantity,
            'estimated_slippage' => $execSim['slippage_amount'],
            'estimated_charges' => $chargesPreview['total_charges'],
            'per_trade_risk' => 0.0,
            'aggregate_open_risk' => 0.0,
            'daily_loss_status' => [
                'daily_realised_pnl' => $dailyRealisedPnl,
                'unrealised_pnl' => $unrealisedPnl,
                'daily_pnl' => $dailyPnl,
                'max_daily_loss' => $maxDailyLoss,
                'remaining_daily_loss_budget' => $remainingDailyLossBudget,
            ],
            'max_risk_per_trade' => $maxRiskAmount,
            'max_aggregate_risk_cap' => $maxAggregateRiskCap,
            'available_cash' => $availableCash,
            'required_net_cash' => $chargesPreview['net_value'],
            'final_decision' => 'PENDING',
            'rejection_reason' => null,
        ];

        $buildResult = static function (bool $passed, ?string $category, ?string $reason, array $snap) use ($execSim, $chargesPreview): array {
            $snap['final_decision'] = $passed ? 'APPROVED' : 'REJECTED';
            $snap['rejection_reason'] = $reason;

            return [
                'passed' => $passed,
                'failure_category' => $category,
                'reason' => $reason,
                'exec_sim' => $execSim,
                'charges_preview' => $chargesPreview,
                'snapshot' => $snap,
            ];
        };

        if ($quantity <= 0 || $referencePrice <= 0.0) {
            return $buildResult(false, 'EXECUTION_REJECTED', 'Quantity and market price must be greater than zero.', $snapshot);
        }

        if ($orderType === OrderType::Limit && ($limitPrice === null || $limitPrice <= 0.0)) {
            return $buildResult(false, 'EXECUTION_REJECTED', 'A valid positive limit price is required for LIMIT orders.', $snapshot);
        }

        if ($dailyPnl <= -$maxDailyLoss) {
            return $buildResult(
                false,
                'RISK_LIMIT_EXCEEDED',
                sprintf(
                    'Maximum daily loss limit of ₹%.2f (%.2f%%) reached (current daily P&L: ₹%.2f). New BUY orders are blocked today.',
                    $maxDailyLoss,
                    $maxDailyLossPct,
                    $dailyPnl
                ),
                $snapshot
            );
        }

        if (config('trading.mandatory_stop_loss', true) && ($stopLossPrice === null || $stopLossPrice <= 0.0)) {
            return $buildResult(false, 'EXECUTION_REJECTED', 'A mandatory stop-loss price is required for every BUY order.', $snapshot);
        }

        $orderRisk = $this->calculateSlippageAdjustedOrderRisk(
            side: OrderSide::Buy,
            orderType: $orderType,
            style: $style,
            quantity: $quantity,
            referencePrice: $referencePrice,
            limitPrice: $limitPrice,
            stopLossPrice: (float) $stopLossPrice,
            tickSize: $tickSize,
        );

        $expectedEntry = $orderRisk['expected_entry_price'];
        $snapshot['expected_execution_price'] = $expectedEntry;
        $snapshot['estimated_slippage'] = DecimalMath::add($orderRisk['estimated_entry_slippage'], $orderRisk['estimated_exit_slippage']);
        $snapshot['estimated_charges'] = DecimalMath::add($orderRisk['estimated_entry_charges'], $orderRisk['estimated_exit_charges']);

        if ($stopLossPrice !== null && $stopLossPrice >= $expectedEntry) {
            return $buildResult(
                false,
                'EXECUTION_REJECTED',
                sprintf(
                    'Stop-loss price (₹%.2f) must be strictly below expected entry price (₹%.2f) for a LONG BUY.',
                    $stopLossPrice,
                    $expectedEntry
                ),
                $snapshot
            );
        }

        if ($targetPrice !== null && $targetPrice <= $expectedEntry) {
            return $buildResult(
                false,
                'EXECUTION_REJECTED',
                sprintf(
                    'Target price (₹%.2f) must be strictly above expected entry price (₹%.2f) for a LONG BUY.',
                    $targetPrice,
                    $expectedEntry
                ),
                $snapshot
            );
        }

        if ($existingPositionState !== null && $existingPositionState['quantity'] > 0) {
            $oldQty = $existingPositionState['quantity'];
            $totalQty = $oldQty + $quantity;
            $oldEntryValue = $existingPositionState['invested_value'];
            $newEntryValue = DecimalMath::mul($expectedEntry, $quantity);
            $newAvgEntry = DecimalMath::div(DecimalMath::add($oldEntryValue, $newEntryValue), $totalQty);

            if ($stopLossPrice >= $newAvgEntry) {
                return $buildResult(
                    false,
                    'EXECUTION_REJECTED',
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
                tickSize: $tickSize,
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
                DecimalMath::add($combinedPriceRisk, $existingPositionState['total_charges']),
                DecimalMath::add($orderRisk['estimated_entry_charges'], $combinedExitCharges)
            );

            $snapshot['position_averaging'] = [
                'old_quantity' => $oldQty,
                'added_quantity' => $quantity,
                'total_quantity' => $totalQty,
                'old_average_entry' => $existingPositionState['average_entry_price'],
                'new_average_entry' => $newAvgEntry,
                'resulting_position_risk' => $resultingPositionRisk,
            ];
            $snapshot['per_trade_risk'] = $resultingPositionRisk;
            $effectiveTradeRisk = $resultingPositionRisk;

            $oldDownsideFromCurrent = DecimalMath::mul(
                max(0.0, DecimalMath::sub($existingPositionState['current_price'], $combinedSlExitPrice)),
                $oldQty
            );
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

        if ($effectiveTradeRisk > ($maxRiskAmount + 0.0001)) {
            $riskPerShare = max(0.0001, $orderRisk['risk_per_share']);
            $maxQty = (int) floor($maxRiskAmount / $riskPerShare);

            return $buildResult(
                false,
                'QUANTITY_ZERO',
                sprintf(
                    'Slippage & charge-adjusted risk ₹%.2f exceeds the %.2f%% per-trade limit of ₹%.2f (max ~%d shares at this stop-loss).',
                    $effectiveTradeRisk,
                    $riskPerTradePct,
                    $maxRiskAmount,
                    $maxQty
                ),
                $snapshot
            );
        }

        $newAggregateOpenRisk = DecimalMath::add($otherEntryToSlRisk, $effectiveTradeRisk);
        $totalRemainingDownside = DecimalMath::add($otherCurrentToSlDownside, $remainingDownsideFromCurrent);

        $snapshot['aggregate_open_risk'] = $newAggregateOpenRisk;
        $snapshot['total_remaining_downside_to_sl'] = $totalRemainingDownside;

        if ($newAggregateOpenRisk > ($maxAggregateRiskCap + 0.0001)) {
            return $buildResult(
                false,
                'RISK_LIMIT_EXCEEDED',
                sprintf(
                    'Aggregate open-position risk ₹%.2f would exceed portfolio exposure limit of ₹%.2f.',
                    $newAggregateOpenRisk,
                    $maxAggregateRiskCap
                ),
                $snapshot
            );
        }

        if ($totalRemainingDownside > ($remainingDailyLossBudget + 0.0001)) {
            return $buildResult(
                false,
                'RISK_LIMIT_EXCEEDED',
                sprintf(
                    'Combined remaining downside to stop-loss ₹%.2f exceeds remaining daily loss budget of ₹%.2f.',
                    $totalRemainingDownside,
                    $remainingDailyLossBudget
                ),
                $snapshot
            );
        }

        if ($chargesPreview['net_value'] > (float) $availableCash) {
            return $buildResult(
                false,
                'INSUFFICIENT_CAPITAL',
                sprintf(
                    'Insufficient virtual cash. Required ₹%.2f (incl. charges), available ₹%.2f.',
                    $chargesPreview['net_value'],
                    $availableCash
                ),
                $snapshot
            );
        }

        return $buildResult(true, null, null, $snapshot);
    }

    /**
     * Calculate maximum safe whole-share quantity on arbitrary portfolio or backtest state.
     *
     * @return array{
     *     quantity: int,
     *     failure_category: ?string,
     *     failure_reason: ?string,
     *     evaluation: ?array<string, mixed>
     * }
     */
    public function calculateSafeQuantityFromState(
        int $lotSize,
        TradingStyle $style,
        OrderType $orderType,
        float $referencePrice,
        float $stopLossPrice,
        ?float $limitPrice,
        ?float $targetPrice,
        float $availableCash,
        float $equity,
        float $dailyStartEquity,
        float $dailyRealisedPnl,
        float $unrealisedPnl,
        float $riskPerTradePct,
        float $maxDailyLossPct,
        float $maxAggregateRiskPct,
        float $otherEntryToSlRisk = 0.0,
        float $otherCurrentToSlDownside = 0.0,
        ?float $tickSize = null,
    ): array {
        if ($referencePrice <= 0.0 || $stopLossPrice <= 0.0 || $stopLossPrice >= $referencePrice) {
            return [
                'quantity' => 0,
                'failure_category' => 'EXECUTION_REJECTED',
                'failure_reason' => 'Invalid stop-loss or reference price.',
                'evaluation' => null,
            ];
        }

        $safeLotSize = max(1, $lotSize);
        $maxCashQty = (int) (floor((int) floor($availableCash / $referencePrice) / $safeLotSize) * $safeLotSize);

        if ($maxCashQty < $safeLotSize) {
            return [
                'quantity' => 0,
                'failure_category' => 'INSUFFICIENT_CAPITAL',
                'failure_reason' => sprintf(
                    'Available cash ₹%.2f is insufficient to buy minimum %d share(s) at ₹%.2f.',
                    $availableCash,
                    $safeLotSize,
                    $referencePrice
                ),
                'evaluation' => null,
            ];
        }

        $bestQty = 0;
        $bestEval = null;
        $firstFailureCategory = null;
        $firstFailureReason = null;

        for ($qty = $safeLotSize; $qty <= $maxCashQty; $qty += $safeLotSize) {
            $eval = $this->evaluateSimulatedBuyState(
                orderType: $orderType,
                style: $style,
                quantity: $qty,
                referencePrice: $referencePrice,
                limitPrice: $limitPrice,
                stopLossPrice: $stopLossPrice,
                targetPrice: $targetPrice,
                availableCash: $availableCash,
                equity: $equity,
                dailyStartEquity: $dailyStartEquity,
                dailyRealisedPnl: $dailyRealisedPnl,
                unrealisedPnl: $unrealisedPnl,
                riskPerTradePct: $riskPerTradePct,
                maxDailyLossPct: $maxDailyLossPct,
                maxAggregateRiskPct: $maxAggregateRiskPct,
                otherEntryToSlRisk: $otherEntryToSlRisk,
                otherCurrentToSlDownside: $otherCurrentToSlDownside,
                tickSize: $tickSize,
            );

            if (! $eval['passed']) {
                $firstFailureCategory = $eval['failure_category'];
                $firstFailureReason = $eval['reason'];
                break;
            }

            $bestQty = $qty;
            $bestEval = $eval;
        }

        return [
            'quantity' => $bestQty,
            'failure_category' => $bestQty === 0 ? $firstFailureCategory : null,
            'failure_reason' => $bestQty === 0 ? $firstFailureReason : null,
            'evaluation' => $bestEval,
        ];
    }

    /**
     * Evaluate safe quantity alongside detailed risk, charges, and rejection diagnostics.
     *
     * @return array{
     *     quantity: int,
     *     failure_category: ?string,
     *     failure_reason: ?string,
     *     evaluation: ?array<string, mixed>
     * }
     */
    public function evaluateSafeOrderQuantityDetails(
        PaperPortfolio $portfolio,
        Instrument $instrument,
        TradingStyle $style,
        OrderType $orderType,
        float $referencePrice,
        float $stopLossPrice,
        ?float $limitPrice = null,
        ?float $targetPrice = null,
    ): array {
        if (! $instrument->is_active || $instrument->exchange !== 'NSE') {
            return [
                'quantity' => 0,
                'failure_category' => 'STRATEGY_NOT_ELIGIBLE',
                'failure_reason' => 'Instrument is inactive or non-NSE.',
                'evaluation' => null,
            ];
        }

        $otherExposure = $this->computeOtherOpenExposure($portfolio);
        $maxAggregatePct = (float) config('trading.max_aggregate_open_risk_pct', (float) $portfolio->max_daily_loss_pct);

        return $this->calculateSafeQuantityFromState(
            lotSize: max(1, (int) $instrument->lot_size),
            tickSize: $instrument->executionTickSize(),
            style: $style,
            orderType: $orderType,
            referencePrice: $referencePrice,
            stopLossPrice: $stopLossPrice,
            limitPrice: $limitPrice,
            targetPrice: $targetPrice,
            availableCash: (float) $portfolio->available_cash,
            equity: $portfolio->totalPortfolioValue(),
            dailyStartEquity: (float) $portfolio->daily_start_equity,
            dailyRealisedPnl: (float) $portfolio->daily_realised_pnl,
            unrealisedPnl: (float) $portfolio->unrealised_pnl,
            riskPerTradePct: (float) $portfolio->risk_per_trade_pct,
            maxDailyLossPct: (float) $portfolio->max_daily_loss_pct,
            maxAggregateRiskPct: $maxAggregatePct,
            otherEntryToSlRisk: $otherExposure['entry_to_sl_risk'],
            otherCurrentToSlDownside: $otherExposure['current_to_sl_downside'],
        );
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
        $details = $this->evaluateSafeOrderQuantityDetails(
            portfolio: $portfolio,
            instrument: $instrument,
            style: $style,
            orderType: $orderType,
            referencePrice: $referencePrice,
            stopLossPrice: $stopLossPrice,
            limitPrice: $limitPrice,
        );

        return $details['quantity'];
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
                instrument: $instrument,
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
     * Validate BUY entry (and position-averaging additions) using the shared portfolio risk evaluator.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array{passed: bool, reason: ?string, snapshot: array<string, mixed>}
     */
    private function validateBuyOrder(
        Instrument $instrument,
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
        $otherExposure = $this->computeOtherOpenExposure($portfolio, $openPosition?->id, $excludeOrderId);
        $maxAggregatePct = (float) config('trading.max_aggregate_open_risk_pct', (float) $portfolio->max_daily_loss_pct);

        $existingPositionState = null;
        if ($openPosition !== null && $openPosition->quantity > 0) {
            $existingPositionState = [
                'quantity' => (int) $openPosition->quantity,
                'invested_value' => (float) $openPosition->invested_value,
                'average_entry_price' => (float) $openPosition->average_entry_price,
                'current_price' => (float) $openPosition->current_price,
                'total_charges' => (float) $openPosition->total_charges,
            ];
        }

        $evaluation = $this->evaluateSimulatedBuyState(
            orderType: $orderType,
            style: $style,
            quantity: $quantity,
            referencePrice: $referencePrice,
            limitPrice: $limitPrice,
            stopLossPrice: $stopLossPrice,
            targetPrice: $targetPrice,
            availableCash: (float) $portfolio->available_cash,
            equity: max(0.0, $portfolio->totalPortfolioValue()),
            dailyStartEquity: (float) $portfolio->daily_start_equity,
            dailyRealisedPnl: (float) $portfolio->daily_realised_pnl,
            unrealisedPnl: (float) $portfolio->unrealised_pnl,
            riskPerTradePct: (float) $portfolio->risk_per_trade_pct,
            maxDailyLossPct: (float) $portfolio->max_daily_loss_pct,
            maxAggregateRiskPct: $maxAggregatePct,
            otherEntryToSlRisk: $otherExposure['entry_to_sl_risk'],
            otherCurrentToSlDownside: $otherExposure['current_to_sl_downside'],
            existingPositionState: $existingPositionState,
            tickSize: $instrument->executionTickSize(),
        );

        return [
            'passed' => $evaluation['passed'],
            'reason' => $evaluation['reason'],
            'snapshot' => $evaluation['snapshot'],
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
            ->with('instrument')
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
                tickSize: $pos->instrument->executionTickSize(),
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
            ->with('instrument')
            ->where('portfolio_id', $portfolio->id)
            ->where('status', OrderStatus::Open->value)
            ->where('side', OrderSide::Buy->value)
            ->when($excludeOrderId !== null, fn ($q) => $q->where('id', '!=', $excludeOrderId))
            ->get();

        foreach ($openBuyLimits as $limitOrder) {
            if ($limitOrder->stop_loss_price === null || $limitOrder->limit_price === null) {
                continue;
            }

            $remainingQty = max(0, (int) $limitOrder->quantity - (int) $limitOrder->filled_quantity);
            if ($remainingQty <= 0) {
                continue;
            }

            $limitRisk = $this->calculateSlippageAdjustedOrderRisk(
                side: OrderSide::Buy,
                orderType: OrderType::Limit,
                style: $limitOrder->trading_style,
                quantity: $remainingQty,
                referencePrice: (float) $limitOrder->limit_price,
                limitPrice: (float) $limitOrder->limit_price,
                stopLossPrice: (float) $limitOrder->stop_loss_price,
                tickSize: $limitOrder->instrument->executionTickSize(),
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

        $reservedQty = (int) ($openPosition->reserved_quantity ?? 0);
        $availableSellable = $openPosition->availableSellableQuantity();

        $snapshot['open_position_quantity'] = $openPosition->quantity;
        $snapshot['reserved_sell_quantity'] = $reservedQty;
        $snapshot['available_sellable_quantity'] = $availableSellable;

        if ($quantity > $availableSellable) {
            return $this->fail(
                sprintf(
                    'Cannot SELL %d shares; only %d unreserved shares available (held: %d, reserved by pending SELL orders: %d).',
                    $quantity,
                    $availableSellable,
                    $openPosition->quantity,
                    $reservedQty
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
