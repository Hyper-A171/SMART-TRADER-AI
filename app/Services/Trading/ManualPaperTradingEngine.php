<?php

namespace App\Services\Trading;

use App\Enums\OrderSide;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PositionStatus;
use App\Enums\TradingStyle;
use App\Exceptions\PaperOrderRejectedException;
use App\Jobs\InvestigateCompletedTradeJob;
use App\Models\Instrument;
use App\Models\PaperOrder;
use App\Models\PaperPortfolio;
use App\Models\PaperPosition;
use App\Models\PaperTrade;
use App\Models\TradeDecisionLog;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\Telegram\TelegramNotificationService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ManualPaperTradingEngine
{
    public function __construct(
        private readonly VirtualPortfolioService $portfolioService,
        private readonly TransactionChargesService $chargesService,
        private readonly RiskManagementService $riskService,
    ) {}

    /**
     * Place and (if marketable) immediately execute a manual paper BUY or SELL order.
     *
     * @param  array{
     *     instrument_id: int,
     *     side: string|OrderSide,
     *     order_type: string|OrderType,
     *     trading_style: string|TradingStyle,
     *     quantity: int,
     *     limit_price?: float|null,
     *     stop_loss_price?: float|null,
     *     target_price?: float|null,
     *     idempotency_key?: string|null,
     *     strategy_id?: int|null,
     *     notes?: string|null,
     *     exit_reason?: string|null
     * }  $payload
     *
     * @throws PaperOrderRejectedException
     */
    public function placeOrder(
        PaperPortfolio $portfolio,
        array $payload,
        ?float $replayExecutionPriceOverride = null,
    ): PaperOrder {
        $side = $payload['side'] instanceof OrderSide
            ? $payload['side']
            : OrderSide::from(strtoupper((string) $payload['side']));
        $orderType = $payload['order_type'] instanceof OrderType
            ? $payload['order_type']
            : OrderType::from(strtoupper((string) $payload['order_type']));
        $style = $payload['trading_style'] instanceof TradingStyle
            ? $payload['trading_style']
            : TradingStyle::from(strtoupper((string) $payload['trading_style']));

        if (! in_array($orderType, [OrderType::Market, OrderType::Limit], true)) {
            throw new InvalidArgumentException('Manual orders currently support MARKET and LIMIT order types.');
        }

        $rawQuantity = $payload['quantity'] ?? null;
        $isValidIntegerQty = is_int($rawQuantity)
            || (is_string($rawQuantity) && preg_match('/^\d+$/', trim($rawQuantity)) === 1)
            || (is_float($rawQuantity) && is_finite($rawQuantity) && floor($rawQuantity) === $rawQuantity && $rawQuantity >= 1.0);
        $quantity = $isValidIntegerQty ? (int) $rawQuantity : 0;
        $limitPrice = isset($payload['limit_price']) && $payload['limit_price'] !== ''
            ? round((float) $payload['limit_price'], 4)
            : null;
        $stopLossPrice = isset($payload['stop_loss_price']) && $payload['stop_loss_price'] !== ''
            ? round((float) $payload['stop_loss_price'], 4)
            : null;
        $targetPrice = isset($payload['target_price']) && $payload['target_price'] !== ''
            ? round((float) $payload['target_price'], 4)
            : null;
        $rawIdempotencyKey = isset($payload['idempotency_key']) ? trim((string) $payload['idempotency_key']) : '';
        $idempotencyKey = $rawIdempotencyKey !== '' ? $rawIdempotencyKey : (string) Str::uuid();
        $strategyId = isset($payload['strategy_id']) ? (int) $payload['strategy_id'] : null;
        $notes = $payload['notes'] ?? null;
        $exitReason = $payload['exit_reason'] ?? 'MANUAL_SELL';

        $rejectedOrder = null;
        $rejectionMessage = null;

        try {
            $resultOrder = DB::transaction(function () use (
                $portfolio,
                $payload,
                $side,
                $orderType,
                $style,
                $rawQuantity,
                $quantity,
                $limitPrice,
                $stopLossPrice,
                $targetPrice,
                $idempotencyKey,
                $strategyId,
                $notes,
                $exitReason,
                $replayExecutionPriceOverride,
                &$rejectedOrder,
                &$rejectionMessage
            ): ?PaperOrder {
                $rejectedOrder = null;
                $rejectionMessage = null;

                $lockedPortfolio = PaperPortfolio::query()
                    ->whereKey($portfolio->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $lockedPortfolio->is_active || ! $lockedPortfolio->is_paper_only) {
                    $rejectionMessage = 'Orders are only permitted on active PAPER_ONLY portfolios.';

                    return null;
                }

                if ($quantity < 1) {
                    TradeDecisionLog::query()->create([
                        'portfolio_id' => $lockedPortfolio->id,
                        'instrument_id' => isset($payload['instrument_id']) ? (int) $payload['instrument_id'] : null,
                        'strategy_id' => $strategyId,
                        'event_type' => 'INVALID_ORDER_QUANTITY',
                        'decision' => 'REJECTED',
                        'reason' => 'Quantity must be a positive whole integer share count.',
                        'risk_snapshot' => [
                            'attempted_quantity' => $rawQuantity,
                            'idempotency_key' => $idempotencyKey,
                        ],
                        'logged_at' => Carbon::now(),
                    ]);

                    $rejectionMessage = 'Quantity must be a positive whole integer share count (minimum 1).';

                    return null;
                }

                $portfolioDataMode = strtoupper((string) ($lockedPortfolio->data_mode ?: 'DEMO'));
                if ($replayExecutionPriceOverride !== null) {
                    if ($portfolioDataMode !== 'HISTORICAL_REPLAY') {
                        throw new InvalidArgumentException('Execution price override is strictly restricted to HISTORICAL_REPLAY portfolios.');
                    }
                    if ($replayExecutionPriceOverride <= 0.0 || ! is_finite($replayExecutionPriceOverride)) {
                        throw new InvalidArgumentException('Replay execution price override must be a finite positive number.');
                    }
                }

                $this->portfolioService->resetDailyLossTrackingIfNewDay($lockedPortfolio);

                // Prevent duplicate execution within the same portfolio for identical idempotency keys.
                $existingOrder = PaperOrder::query()
                    ->where('portfolio_id', $lockedPortfolio->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingOrder !== null) {
                    return $existingOrder;
                }

                $instrument = Instrument::query()
                    ->whereKey((int) $payload['instrument_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($portfolioDataMode === 'LIVE_MARKET_PAPER' && ! app(ExchangeCalendarService::class)->isMarketOpen()) {
                    throw new PaperOrderRejectedException('MARKET_CLOSED');
                }

                $tick = $instrument->executionTickSize();
                if ($limitPrice !== null && $limitPrice > 0) {
                    $limitPrice = $this->chargesService->alignToTick($limitPrice, $tick, $side);
                }
                if ($stopLossPrice !== null && $stopLossPrice > 0) {
                    $stopLossPrice = $this->chargesService->alignToTick($stopLossPrice, $tick, OrderSide::Sell);
                }
                if ($targetPrice !== null && $targetPrice > 0) {
                    $targetPrice = $this->chargesService->alignToTick($targetPrice, $tick, OrderSide::Sell);
                }
                $marketPrice = $replayExecutionPriceOverride !== null
                    ? round($replayExecutionPriceOverride, 4)
                    : $this->portfolioService->resolveMarketPrice($instrument, $lockedPortfolio->user_id, $lockedPortfolio);
                $requestedPrice = $orderType === OrderType::Limit && $limitPrice !== null
                    ? $limitPrice
                    : $marketPrice;

                $openPosition = PaperPosition::query()
                    ->where('portfolio_id', $lockedPortfolio->id)
                    ->where('instrument_id', $instrument->id)
                    ->where('trading_style', $style->value)
                    ->where('status', PositionStatus::Open->value)
                    ->lockForUpdate()
                    ->first();

                // A price can change between the monitor signal and the portfolio lock.
                if ($portfolioDataMode === 'LIVE_MARKET_PAPER' && $side === OrderSide::Sell
                    && in_array($exitReason, ['STOP_LOSS', 'TARGET'], true)) {
                    $stillTriggered = $marketPrice > 0 && $openPosition !== null && match ($exitReason) {
                        'STOP_LOSS' => $marketPrice <= (float) $openPosition->stop_loss_price,
                        'TARGET' => $openPosition->target_price !== null && $marketPrice >= (float) $openPosition->target_price,
                    };
                    if (! $stillTriggered) {
                        throw new PaperOrderRejectedException('Protective exit requires a fresh price still crossing the configured level.');
                    }
                }

                if ($portfolioDataMode === 'LIVE_MARKET_PAPER' && $marketPrice <= 0) {
                    throw new PaperOrderRejectedException('Fresh market quote unavailable. Paper order rejected.');
                }
                $execSim = $this->chargesService->simulateExecutionPrice(
                    side: $side,
                    orderType: $orderType,
                    marketPrice: $marketPrice,
                    quantity: max(1, $quantity),
                    limitPrice: $limitPrice,
                    tickSize: $tick,
                    applyMarketableLimitSlippage: true,
                );

                $chargesPreview = $this->chargesService->calculateCharges(
                    side: $side,
                    style: $style,
                    executedPrice: $execSim['executed_price'],
                    quantity: max(1, $quantity),
                );

                $riskResult = $this->riskService->validateOrder(
                    portfolio: $lockedPortfolio,
                    instrument: $instrument,
                    side: $side,
                    orderType: $orderType,
                    style: $style,
                    quantity: $quantity,
                    referencePrice: $marketPrice,
                    limitPrice: $limitPrice,
                    stopLossPrice: $stopLossPrice,
                    targetPrice: $targetPrice,
                    requiredNetCash: $chargesPreview['net_value'],
                    openPosition: $openPosition,
                    estimatedEntryCharges: $chargesPreview['total_charges'],
                    estimatedEntrySlippage: $execSim['slippage_amount'],
                );

                $now = Carbon::now();

                if (! $riskResult['passed']) {
                    $rejectedOrder = PaperOrder::query()->create([
                        'portfolio_id' => $lockedPortfolio->id,
                        'instrument_id' => $instrument->id,
                        'strategy_id' => $strategyId,
                        'idempotency_key' => $idempotencyKey,
                        'execution_mode' => 'PAPER',
                        'data_mode' => $lockedPortfolio->data_mode ?: 'DEMO',
                        'data_source' => $this->resolveEffectiveDataSource($lockedPortfolio, $instrument),
                        'side' => $side->value,
                        'order_type' => $orderType->value,
                        'trading_style' => $style->value,
                        'quantity' => max(1, $quantity),
                        'filled_quantity' => 0,
                        'limit_price' => $limitPrice,
                        'stop_loss_price' => $stopLossPrice,
                        'target_price' => $targetPrice,
                        'requested_price' => $requestedPrice,
                        'status' => OrderStatus::Rejected->value,
                        'rejection_reason' => $riskResult['reason'],
                        'notes' => $notes,
                        'placed_at' => $now,
                    ]);

                    TradeDecisionLog::query()->create([
                        'portfolio_id' => $lockedPortfolio->id,
                        'instrument_id' => $instrument->id,
                        'order_id' => $rejectedOrder->id,
                        'position_id' => $openPosition?->id,
                        'strategy_id' => $strategyId,
                        'event_type' => 'RISK_CHECK_FAILED',
                        'decision' => 'REJECTED',
                        'reason' => $riskResult['reason'],
                        'risk_snapshot' => $riskResult['snapshot'],
                        'charges_snapshot' => $chargesPreview,
                        'market_snapshot' => [
                            'symbol' => $instrument->symbol,
                            'last_price' => $marketPrice,
                            'is_demo_data' => (bool) $instrument->is_demo_data,
                        ],
                        'logged_at' => $now,
                    ]);

                    $rejectionMessage = $riskResult['reason'] ?? 'Order rejected by risk management.';

                    return null;
                }

                $isImmediatelyMarketable = $orderType === OrderType::Market
                    || ($side === OrderSide::Buy && $limitPrice !== null && $limitPrice >= $marketPrice)
                    || ($side === OrderSide::Sell && $limitPrice !== null && $limitPrice <= $marketPrice);

                if (! $isImmediatelyMarketable) {
                    return $this->createOpenLimitOrder(
                        portfolio: $lockedPortfolio,
                        instrument: $instrument,
                        side: $side,
                        style: $style,
                        quantity: $quantity,
                        limitPrice: (float) $limitPrice,
                        stopLossPrice: $stopLossPrice,
                        targetPrice: $targetPrice,
                        marketPrice: $marketPrice,
                        chargesPreview: $chargesPreview,
                        riskSnapshot: $riskResult['snapshot'],
                        openPosition: $openPosition,
                        idempotencyKey: $idempotencyKey,
                        strategyId: $strategyId,
                        notes: $notes,
                        now: $now,
                    );
                }

                if ($side === OrderSide::Buy) {
                    return $this->executeBuyFill(
                        portfolio: $lockedPortfolio,
                        instrument: $instrument,
                        orderType: $orderType,
                        style: $style,
                        quantity: $quantity,
                        limitPrice: $limitPrice,
                        stopLossPrice: (float) $stopLossPrice,
                        targetPrice: $targetPrice,
                        requestedPrice: $requestedPrice,
                        execSim: $execSim,
                        charges: $chargesPreview,
                        riskSnapshot: $riskResult['snapshot'],
                        openPosition: $openPosition,
                        idempotencyKey: $idempotencyKey,
                        strategyId: $strategyId,
                        notes: $notes,
                        now: $now,
                        markPriceOverride: $replayExecutionPriceOverride,
                    );
                }

                return $this->executeSellFill(
                    portfolio: $lockedPortfolio,
                    instrument: $instrument,
                    orderType: $orderType,
                    style: $style,
                    quantity: $quantity,
                    limitPrice: $limitPrice,
                    requestedPrice: $requestedPrice,
                    execSim: $execSim,
                    charges: $chargesPreview,
                    riskSnapshot: $riskResult['snapshot'],
                    openPosition: $openPosition,
                    idempotencyKey: $idempotencyKey,
                    strategyId: $strategyId,
                    notes: $notes,
                    exitReason: $exitReason,
                    now: $now,
                    markPriceOverride: $replayExecutionPriceOverride,
                );
            }, 5);
        } catch (UniqueConstraintViolationException $e) {
            $existingWinner = PaperOrder::query()
                ->where('portfolio_id', $portfolio->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existingWinner !== null) {
                return $existingWinner;
            }

            throw $e;
        }

        if ($rejectedOrder !== null || $rejectionMessage !== null) {
            throw new PaperOrderRejectedException((string) ($rejectionMessage ?? 'Order rejected.'), $rejectedOrder);
        }

        return $resultOrder;
    }

    /**
     * Cancel an OPEN pending limit order and release any reserved cash or reserved SELL shares.
     */
    public function cancelOrder(PaperOrder $order, string $reason = 'Manual order cancellation by user.'): PaperOrder
    {
        return DB::transaction(function () use ($order, $reason): PaperOrder {
            // Consistent lock ordering: PaperPortfolio FIRST -> PaperOrder -> PaperPosition (prevents ABBA deadlocks).
            $lockedPortfolio = PaperPortfolio::query()
                ->whereKey($order->portfolio_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedOrder = PaperOrder::query()
                ->whereKey($order->id)
                ->where('portfolio_id', $lockedPortfolio->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->status !== OrderStatus::Open) {
                throw new InvalidArgumentException('Only OPEN orders can be cancelled.');
            }

            if ($lockedOrder->side === OrderSide::Buy) {
                $orderReserved = (float) ($lockedOrder->reserved_cash_amount ?? 0.0);
                if ($orderReserved <= 0.0 && (int) $lockedOrder->filled_quantity === 0) {
                    $orderReserved = (float) $lockedOrder->net_value;
                }
                $reservedToRelease = min($orderReserved, (float) $lockedPortfolio->reserved_cash);
                $lockedPortfolio->reserved_cash = DecimalMath::sub((float) $lockedPortfolio->reserved_cash, $reservedToRelease);
                $lockedPortfolio->available_cash = DecimalMath::add((float) $lockedPortfolio->available_cash, $reservedToRelease);
                $lockedPortfolio->save();
                $lockedOrder->reserved_cash_amount = 0.0000;
            } else {
                $unfilledQty = max(0, (int) $lockedOrder->quantity - (int) $lockedOrder->filled_quantity);
                $openPosition = PaperPosition::query()
                    ->where('portfolio_id', $lockedPortfolio->id)
                    ->where('instrument_id', $lockedOrder->instrument_id)
                    ->where('trading_style', $lockedOrder->trading_style->value)
                    ->where('status', PositionStatus::Open->value)
                    ->lockForUpdate()
                    ->first();

                if ($openPosition !== null && $unfilledQty > 0) {
                    $releaseQty = min($unfilledQty, (int) ($openPosition->reserved_quantity ?? 0));
                    $openPosition->reserved_quantity = max(0, (int) $openPosition->reserved_quantity - $releaseQty);
                    $openPosition->save();
                }
            }

            $now = Carbon::now();
            $lockedOrder->status = OrderStatus::Cancelled->value;
            $lockedOrder->cancelled_at = $now;
            $lockedOrder->save();

            TradeDecisionLog::query()->create([
                'portfolio_id' => $lockedPortfolio->id,
                'instrument_id' => $lockedOrder->instrument_id,
                'order_id' => $lockedOrder->id,
                'event_type' => 'ORDER_CANCELLED',
                'decision' => 'CANCELLED',
                'reason' => $reason,
                'logged_at' => $now,
            ]);

            return $lockedOrder->fresh();
        }, 5);
    }

    /**
     * Fill (partially or completely) a previously OPEN limit order when price crosses its limit price.
     */
    public function fillOpenLimitOrder(
        PaperOrder $order,
        ?float $overrideMarketPrice = null,
        ?int $fillQuantity = null,
    ): PaperOrder {
        return DB::transaction(function () use ($order, $overrideMarketPrice, $fillQuantity): PaperOrder {
            // Consistent lock ordering: PaperPortfolio FIRST -> PaperOrder -> Instrument -> PaperPosition.
            $lockedPortfolio = PaperPortfolio::query()
                ->whereKey($order->portfolio_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedOrder = PaperOrder::query()
                ->whereKey($order->id)
                ->where('portfolio_id', $lockedPortfolio->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->status !== OrderStatus::Open) {
                throw new InvalidArgumentException('Only OPEN limit orders can be filled.');
            }

            $remainingOrderQty = max(0, (int) $lockedOrder->quantity - (int) $lockedOrder->filled_quantity);
            if ($remainingOrderQty <= 0) {
                throw new InvalidArgumentException('Order has no remaining unfilled quantity.');
            }

            $execQty = $fillQuantity ?? $remainingOrderQty;
            if ($execQty <= 0 || $execQty > $remainingOrderQty) {
                throw new InvalidArgumentException(
                    sprintf('Fill quantity %d must be between 1 and %d.', $execQty, $remainingOrderQty)
                );
            }

            $this->portfolioService->resetDailyLossTrackingIfNewDay($lockedPortfolio);

            $instrument = Instrument::query()
                ->whereKey($lockedOrder->instrument_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (strtoupper((string) $lockedPortfolio->data_mode) === 'LIVE_MARKET_PAPER') {
                if (! app(ExchangeCalendarService::class)->isMarketOpen()) {
                    throw new PaperOrderRejectedException('MARKET_CLOSED');
                }

                $overrideMarketPrice = null;
            }

            $marketPrice = $overrideMarketPrice ?? $this->portfolioService->resolveMarketPrice($instrument, $lockedPortfolio->user_id, $lockedPortfolio);
            if (! is_finite($marketPrice) || $marketPrice <= 0) {
                throw new InvalidArgumentException('Market price unavailable for limit fill.');
            }

            $side = $lockedOrder->side;
            $limitPrice = $this->chargesService->alignToTick((float) $lockedOrder->limit_price, $instrument->executionTickSize(), $side);
            $style = $lockedOrder->trading_style;

            $canFill = ($side === OrderSide::Buy && $marketPrice <= $limitPrice)
                || ($side === OrderSide::Sell && $marketPrice >= $limitPrice);

            if (! $canFill) {
                throw new InvalidArgumentException(
                    sprintf('Market price ₹%.2f has not reached limit price ₹%.2f.', $marketPrice, $limitPrice)
                );
            }

            if ($side === OrderSide::Buy) {
                $currentReserved = (float) ($lockedOrder->reserved_cash_amount ?? 0.0);
                if ($currentReserved <= 0.0 && (int) $lockedOrder->filled_quantity === 0) {
                    $currentReserved = (float) $lockedOrder->net_value;
                }

                $reservedRelease = $execQty >= $remainingOrderQty
                    ? $currentReserved
                    : DecimalMath::mul($currentReserved, DecimalMath::div($execQty, $remainingOrderQty, 8));
                $reservedRelease = min($reservedRelease, (float) $lockedPortfolio->reserved_cash);

                $lockedPortfolio->reserved_cash = DecimalMath::sub((float) $lockedPortfolio->reserved_cash, $reservedRelease);
                $lockedPortfolio->available_cash = DecimalMath::add((float) $lockedPortfolio->available_cash, $reservedRelease);
                $lockedPortfolio->save();
                $lockedOrder->reserved_cash_amount = max(0.0, DecimalMath::sub($currentReserved, $reservedRelease));
                $lockedOrder->save();
            }

            $execSim = $this->chargesService->simulateExecutionPrice(
                side: $side,
                orderType: OrderType::Limit,
                marketPrice: $marketPrice,
                quantity: $execQty,
                limitPrice: $limitPrice,
                tickSize: $instrument->executionTickSize(),
                applyMarketableLimitSlippage: false,
            );

            $charges = $this->chargesService->calculateCharges(
                side: $side,
                style: $style,
                executedPrice: $execSim['executed_price'],
                quantity: $execQty,
            );

            $openPosition = PaperPosition::query()
                ->where('portfolio_id', $lockedPortfolio->id)
                ->where('instrument_id', $instrument->id)
                ->where('trading_style', $style->value)
                ->where('status', PositionStatus::Open->value)
                ->lockForUpdate()
                ->first();

            $now = Carbon::now();

            if ($side === OrderSide::Buy) {
                $riskResult = $this->riskService->validateOrder(
                    portfolio: $lockedPortfolio,
                    instrument: $instrument,
                    side: $side,
                    orderType: OrderType::Limit,
                    style: $style,
                    quantity: $execQty,
                    referencePrice: $marketPrice,
                    limitPrice: $limitPrice,
                    stopLossPrice: $lockedOrder->stop_loss_price !== null ? (float) $lockedOrder->stop_loss_price : null,
                    targetPrice: $lockedOrder->target_price !== null ? (float) $lockedOrder->target_price : null,
                    requiredNetCash: $charges['net_value'],
                    openPosition: $openPosition,
                    estimatedEntryCharges: $charges['total_charges'],
                    estimatedEntrySlippage: $execSim['slippage_amount'],
                    excludeOrderId: $lockedOrder->id,
                );

                if (! $riskResult['passed']) {
                    throw new InvalidArgumentException($riskResult['reason'] ?? 'Risk validation failed for BUY limit fill.');
                }

                return $this->applyBuyFillToExistingOrder(
                    order: $lockedOrder,
                    portfolio: $lockedPortfolio,
                    instrument: $instrument,
                    style: $style,
                    fillQuantity: $execQty,
                    stopLossPrice: (float) $lockedOrder->stop_loss_price,
                    targetPrice: $lockedOrder->target_price !== null ? (float) $lockedOrder->target_price : null,
                    execSim: $execSim,
                    charges: $charges,
                    openPosition: $openPosition,
                    now: $now,
                    riskSnapshot: $riskResult['snapshot'],
                );
            }

            if ($openPosition === null || $openPosition->quantity < $execQty) {
                throw new InvalidArgumentException('Insufficient open position quantity to fill SELL limit order.');
            }

            $releasedShares = min($execQty, (int) ($openPosition->reserved_quantity ?? 0));
            $openPosition->reserved_quantity = max(0, (int) $openPosition->reserved_quantity - $releasedShares);
            $openPosition->save();

            return $this->applySellFillToExistingOrder(
                order: $lockedOrder,
                portfolio: $lockedPortfolio,
                instrument: $instrument,
                style: $style,
                fillQuantity: $execQty,
                execSim: $execSim,
                charges: $charges,
                openPosition: $openPosition,
                exitReason: 'LIMIT_SELL',
                now: $now,
            );
        }, 5);
    }

    /**
     * Persist an OPEN non-marketable limit order (reserving cash for BUY or shares for SELL).
     *
     * @param  array<string, float>  $chargesPreview
     * @param  array<string, mixed>  $riskSnapshot
     */
    private function createOpenLimitOrder(
        PaperPortfolio $portfolio,
        Instrument $instrument,
        OrderSide $side,
        TradingStyle $style,
        int $quantity,
        float $limitPrice,
        ?float $stopLossPrice,
        ?float $targetPrice,
        float $marketPrice,
        array $chargesPreview,
        array $riskSnapshot,
        ?PaperPosition $openPosition,
        string $idempotencyKey,
        ?int $strategyId,
        ?string $notes,
        Carbon $now,
    ): PaperOrder {
        $reservedCashAmount = 0.0;
        if ($side === OrderSide::Buy) {
            $reservedCashAmount = $chargesPreview['net_value'];
            $portfolio->available_cash = DecimalMath::sub((float) $portfolio->available_cash, $reservedCashAmount);
            $portfolio->reserved_cash = DecimalMath::add((float) $portfolio->reserved_cash, $reservedCashAmount);
            $portfolio->save();
        } elseif ($openPosition !== null) {
            $openPosition->reserved_quantity = (int) ($openPosition->reserved_quantity ?? 0) + $quantity;
            $openPosition->save();
        }

        $order = PaperOrder::query()->create([
            'portfolio_id' => $portfolio->id,
            'instrument_id' => $instrument->id,
            'strategy_id' => $strategyId,
            'idempotency_key' => $idempotencyKey,
            'execution_mode' => 'PAPER',
            'data_mode' => $portfolio->data_mode ?: 'DEMO',
            'data_source' => $this->resolveEffectiveDataSource($portfolio, $instrument),
            'side' => $side->value,
            'order_type' => OrderType::Limit->value,
            'trading_style' => $style->value,
            'quantity' => $quantity,
            'filled_quantity' => 0,
            'limit_price' => $limitPrice,
            'stop_loss_price' => $stopLossPrice,
            'target_price' => $targetPrice,
            'requested_price' => $limitPrice,
            'brokerage' => $chargesPreview['brokerage'],
            'taxes_and_charges' => $chargesPreview['taxes_and_charges'],
            'total_charges' => $chargesPreview['total_charges'],
            'gross_value' => $chargesPreview['gross_value'],
            'net_value' => $chargesPreview['net_value'],
            'reserved_cash_amount' => $reservedCashAmount,
            'status' => OrderStatus::Open->value,
            'notes' => $notes,
            'placed_at' => $now,
        ]);

        TradeDecisionLog::query()->create([
            'portfolio_id' => $portfolio->id,
            'instrument_id' => $instrument->id,
            'order_id' => $order->id,
            'position_id' => $openPosition?->id,
            'strategy_id' => $strategyId,
            'event_type' => 'LIMIT_ORDER_OPENED',
            'decision' => 'APPROVED',
            'reason' => sprintf('LIMIT %s order placed at ₹%.2f (current LTP ₹%.2f).', $side->value, $limitPrice, $marketPrice),
            'risk_snapshot' => $riskSnapshot,
            'charges_snapshot' => $chargesPreview,
            'market_snapshot' => [
                'symbol' => $instrument->symbol,
                'last_price' => $marketPrice,
                'is_demo_data' => (bool) $instrument->is_demo_data,
            ],
            'logged_at' => $now,
        ]);

        return $order;
    }

    /**
     * Create and immediately fill a BUY order.
     *
     * @param  array{executed_price: float, slippage_per_unit: float, slippage_amount: float}  $execSim
     * @param  array<string, float>  $charges
     * @param  array<string, mixed>  $riskSnapshot
     */
    private function executeBuyFill(
        PaperPortfolio $portfolio,
        Instrument $instrument,
        OrderType $orderType,
        TradingStyle $style,
        int $quantity,
        ?float $limitPrice,
        float $stopLossPrice,
        ?float $targetPrice,
        float $requestedPrice,
        array $execSim,
        array $charges,
        array $riskSnapshot,
        ?PaperPosition $openPosition,
        string $idempotencyKey,
        ?int $strategyId,
        ?string $notes,
        Carbon $now,
        ?float $markPriceOverride = null,
    ): PaperOrder {
        $order = PaperOrder::query()->create([
            'portfolio_id' => $portfolio->id,
            'instrument_id' => $instrument->id,
            'strategy_id' => $strategyId,
            'idempotency_key' => $idempotencyKey,
            'execution_mode' => 'PAPER',
            'data_mode' => $portfolio->data_mode ?: 'DEMO',
            'data_source' => $this->resolveEffectiveDataSource($portfolio, $instrument),
            'side' => OrderSide::Buy->value,
            'order_type' => $orderType->value,
            'trading_style' => $style->value,
            'quantity' => $quantity,
            'filled_quantity' => 0,
            'limit_price' => $limitPrice,
            'stop_loss_price' => $stopLossPrice,
            'target_price' => $targetPrice,
            'requested_price' => $requestedPrice,
            'status' => OrderStatus::Pending->value,
            'notes' => $notes,
            'placed_at' => $now,
        ]);

        return $this->applyBuyFillToExistingOrder(
            order: $order,
            portfolio: $portfolio,
            instrument: $instrument,
            style: $style,
            fillQuantity: $quantity,
            stopLossPrice: $stopLossPrice,
            targetPrice: $targetPrice,
            execSim: $execSim,
            charges: $charges,
            openPosition: $openPosition,
            now: $now,
            riskSnapshot: $riskSnapshot,
            markPriceOverride: $markPriceOverride,
        );
    }

    /**
     * Apply BUY execution updates (partial or complete) to order, position, portfolio balances, and audit logs.
     *
     * @param  array{executed_price: float, slippage_per_unit: float, slippage_amount: float}  $execSim
     * @param  array<string, float>  $charges
     * @param  array<string, mixed>|null  $riskSnapshot
     */
    private function applyBuyFillToExistingOrder(
        PaperOrder $order,
        PaperPortfolio $portfolio,
        Instrument $instrument,
        TradingStyle $style,
        int $fillQuantity,
        float $stopLossPrice,
        ?float $targetPrice,
        array $execSim,
        array $charges,
        ?PaperPosition $openPosition,
        Carbon $now,
        ?array $riskSnapshot = null,
        ?float $markPriceOverride = null,
    ): PaperOrder {
        $executedPrice = $execSim['executed_price'];
        $grossValue = $charges['gross_value'];
        $totalCharges = $charges['total_charges'];
        $netDebit = $charges['net_value'];

        $priorFilled = (int) $order->filled_quantity;
        $newTotalFilled = $priorFilled + $fillQuantity;

        if ($priorFilled === 0) {
            $order->executed_price = $executedPrice;
            $order->slippage_amount = $execSim['slippage_amount'];
            $order->brokerage = $charges['brokerage'];
            $order->taxes_and_charges = $charges['taxes_and_charges'];
            $order->total_charges = $totalCharges;
            $order->gross_value = $grossValue;
            $order->net_value = $netDebit;
        } else {
            $combinedGross = DecimalMath::add((float) $order->gross_value, $grossValue);
            $order->executed_price = DecimalMath::div($combinedGross, $newTotalFilled);
            $order->slippage_amount = DecimalMath::add((float) $order->slippage_amount, $execSim['slippage_amount']);
            $order->brokerage = DecimalMath::add((float) $order->brokerage, $charges['brokerage']);
            $order->taxes_and_charges = DecimalMath::add((float) $order->taxes_and_charges, $charges['taxes_and_charges']);
            $order->total_charges = DecimalMath::add((float) $order->total_charges, $totalCharges);
            $order->gross_value = $combinedGross;
            $order->net_value = DecimalMath::add((float) $order->net_value, $netDebit);
        }

        $order->filled_quantity = $newTotalFilled;
        $isComplete = $newTotalFilled >= (int) $order->quantity;
        $order->status = $isComplete ? OrderStatus::Filled->value : OrderStatus::Open->value;
        if ($isComplete) {
            $order->reserved_cash_amount = 0.0000;
            $order->executed_at = $now;
        }
        $order->save();

        $marketPrice = $markPriceOverride !== null && strtoupper((string) ($portfolio->data_mode ?: 'DEMO')) === 'HISTORICAL_REPLAY'
            ? round($markPriceOverride, 4)
            : $this->portfolioService->resolveMarketPrice($instrument, $portfolio->user_id, $portfolio);

        if ($openPosition !== null) {
            $newQuantity = $openPosition->quantity + $fillQuantity;
            $newInvested = DecimalMath::add((float) $openPosition->invested_value, $grossValue);
            $avgEntry = DecimalMath::div($newInvested, $newQuantity);

            $openPosition->quantity = $newQuantity;
            $openPosition->average_entry_price = $avgEntry;
            $openPosition->invested_value = $newInvested;
            $openPosition->stop_loss_price = $stopLossPrice;
            if ($targetPrice !== null) {
                $openPosition->target_price = $targetPrice;
            }
            $openPosition->current_price = $marketPrice;
            $openPosition->total_charges = DecimalMath::add((float) $openPosition->total_charges, $totalCharges);
            $openPosition->unrealised_pnl = DecimalMath::mul(DecimalMath::sub($marketPrice, $avgEntry), $newQuantity);
            $openPosition->save();
        } else {
            $openPosition = PaperPosition::query()->create([
                'portfolio_id' => $portfolio->id,
                'instrument_id' => $instrument->id,
                'strategy_id' => $order->strategy_id,
                'trading_style' => $style->value,
                'side' => 'LONG',
                'quantity' => $fillQuantity,
                'reserved_quantity' => 0,
                'average_entry_price' => $executedPrice,
                'invested_value' => $grossValue,
                'stop_loss_price' => $stopLossPrice,
                'target_price' => $targetPrice,
                'current_price' => $marketPrice,
                'unrealised_pnl' => DecimalMath::mul(DecimalMath::sub($marketPrice, $executedPrice), $fillQuantity),
                'realised_pnl' => 0.0000,
                'total_charges' => $totalCharges,
                'status' => PositionStatus::Open->value,
                'data_mode' => $portfolio->data_mode ?: 'DEMO',
                'data_source' => $this->resolveEffectiveDataSource($portfolio, $instrument),
                'opened_at' => $now,
            ]);
        }

        if ($netDebit > (float) $portfolio->available_cash) {
            throw new PaperOrderRejectedException(sprintf(
                'Insufficient available cash (₹%.2f) for BUY fill debit (₹%.2f).',
                (float) $portfolio->available_cash,
                $netDebit
            ));
        }

        $portfolio->available_cash = DecimalMath::sub((float) $portfolio->available_cash, $netDebit);
        $portfolio->total_charges = DecimalMath::add((float) $portfolio->total_charges, $totalCharges);
        $this->recomputePortfolioAggregateBalances($portfolio);

        TradeDecisionLog::query()->create([
            'portfolio_id' => $portfolio->id,
            'instrument_id' => $instrument->id,
            'order_id' => $order->id,
            'position_id' => $openPosition->id,
            'strategy_id' => $order->strategy_id,
            'event_type' => $isComplete ? 'ORDER_FILLED' : 'ORDER_PARTIALLY_FILLED',
            'decision' => 'EXECUTED',
            'reason' => sprintf(
                'Paper BUY %d %s (%s) filled at ₹%.2f (SL ₹%.2f).',
                $fillQuantity,
                $instrument->symbol,
                $style->value,
                $executedPrice,
                $stopLossPrice
            ),
            'risk_snapshot' => $riskSnapshot,
            'charges_snapshot' => $charges,
            'market_snapshot' => [
                'symbol' => $instrument->symbol,
                'last_price' => $marketPrice,
                'slippage_amount' => $execSim['slippage_amount'],
                'is_demo_data' => (bool) $instrument->is_demo_data,
                'fill_quantity' => $fillQuantity,
                'fill_price' => $executedPrice,
                'fill_charges' => $totalCharges,
            ],
            'logged_at' => $now,
        ]);

        // Preserve this fill's cumulative quantity even when another fill shares the transaction.
        $fillSnapshot = clone $order;
        DB::afterCommit(static function () use ($fillSnapshot): void {
            app(TelegramNotificationService::class)->dispatchForPaperExecution($fillSnapshot);
        });

        return $order->fresh();
    }

    /**
     * Create and immediately fill a SELL order.
     *
     * @param  array{executed_price: float, slippage_per_unit: float, slippage_amount: float}  $execSim
     * @param  array<string, float>  $charges
     * @param  array<string, mixed>  $riskSnapshot
     */
    private function executeSellFill(
        PaperPortfolio $portfolio,
        Instrument $instrument,
        OrderType $orderType,
        TradingStyle $style,
        int $quantity,
        ?float $limitPrice,
        float $requestedPrice,
        array $execSim,
        array $charges,
        array $riskSnapshot,
        PaperPosition $openPosition,
        string $idempotencyKey,
        ?int $strategyId,
        ?string $notes,
        string $exitReason,
        Carbon $now,
        ?float $markPriceOverride = null,
    ): PaperOrder {
        $order = PaperOrder::query()->create([
            'portfolio_id' => $portfolio->id,
            'instrument_id' => $instrument->id,
            'strategy_id' => $strategyId,
            'idempotency_key' => $idempotencyKey,
            'execution_mode' => 'PAPER',
            'data_mode' => $portfolio->data_mode ?: 'DEMO',
            'data_source' => $this->resolveEffectiveDataSource($portfolio, $instrument),
            'side' => OrderSide::Sell->value,
            'order_type' => $orderType->value,
            'trading_style' => $style->value,
            'quantity' => $quantity,
            'filled_quantity' => 0,
            'limit_price' => $limitPrice,
            'stop_loss_price' => $openPosition->stop_loss_price,
            'target_price' => $openPosition->target_price,
            'requested_price' => $requestedPrice,
            'status' => OrderStatus::Pending->value,
            'notes' => $notes,
            'placed_at' => $now,
        ]);

        return $this->applySellFillToExistingOrder(
            order: $order,
            portfolio: $portfolio,
            instrument: $instrument,
            style: $style,
            fillQuantity: $quantity,
            execSim: $execSim,
            charges: $charges,
            openPosition: $openPosition,
            exitReason: $exitReason,
            now: $now,
            riskSnapshot: $riskSnapshot,
            markPriceOverride: $markPriceOverride,
        );
    }

    /**
     * Apply SELL execution updates (partial or complete) to order, position, trade history, portfolio balances, and audit logs.
     *
     * @param  array{executed_price: float, slippage_per_unit: float, slippage_amount: float}  $execSim
     * @param  array<string, float>  $charges
     * @param  array<string, mixed>|null  $riskSnapshot
     */
    private function applySellFillToExistingOrder(
        PaperOrder $order,
        PaperPortfolio $portfolio,
        Instrument $instrument,
        TradingStyle $style,
        int $fillQuantity,
        array $execSim,
        array $charges,
        PaperPosition $openPosition,
        string $exitReason,
        Carbon $now,
        ?array $riskSnapshot = null,
        ?float $markPriceOverride = null,
    ): PaperOrder {
        $sellQty = $fillQuantity;
        $executedPrice = $execSim['executed_price'];
        $grossSaleValue = $charges['gross_value'];
        $sellCharges = $charges['total_charges'];
        $netCredit = $charges['net_value'];

        $buyAllocations = $this->computeFifoBuyAllocations($openPosition, $sellQty);

        if ($buyAllocations !== [] && array_sum(array_column($buyAllocations, 'quantity')) === $sellQty) {
            $entryCostClosed = 0.0;
            $entryChargesClosed = 0.0;
            foreach ($buyAllocations as $allocation) {
                $entryCostClosed = DecimalMath::add(
                    $entryCostClosed,
                    DecimalMath::mul((int) $allocation['quantity'], (float) $allocation['executed_price'])
                );
                $entryChargesClosed = DecimalMath::add(
                    $entryChargesClosed,
                    (float) ($allocation['charges_allocated'] ?? 0.0)
                );
            }
            $fifoEntryPrice = DecimalMath::div($entryCostClosed, max(1, $sellQty));
        } else {
            $proportionClosed = DecimalMath::div($sellQty, max(1, (int) $openPosition->quantity), 8);
            $entryCostClosed = DecimalMath::mul((float) $openPosition->invested_value, $proportionClosed);
            $entryChargesClosed = DecimalMath::mul((float) $openPosition->total_charges, $proportionClosed);
            $fifoEntryPrice = (float) $openPosition->average_entry_price;
        }

        $grossPnl = DecimalMath::sub($grossSaleValue, $entryCostClosed);
        $combinedTradeCharges = DecimalMath::add($entryChargesClosed, $sellCharges);
        $netPnl = DecimalMath::sub($grossPnl, $combinedTradeCharges);
        $returnPct = $entryCostClosed > 0.0
            ? DecimalMath::mul(DecimalMath::div($netPnl, $entryCostClosed, 8), 100.0)
            : 0.0;

        $priorFilled = (int) $order->filled_quantity;
        $newTotalFilled = $priorFilled + $sellQty;

        if ($priorFilled === 0) {
            $order->executed_price = $executedPrice;
            $order->slippage_amount = $execSim['slippage_amount'];
            $order->brokerage = $charges['brokerage'];
            $order->taxes_and_charges = $charges['taxes_and_charges'];
            $order->total_charges = $sellCharges;
            $order->gross_value = $grossSaleValue;
            $order->net_value = $netCredit;
        } else {
            $combinedGross = DecimalMath::add((float) $order->gross_value, $grossSaleValue);
            $order->executed_price = DecimalMath::div($combinedGross, $newTotalFilled);
            $order->slippage_amount = DecimalMath::add((float) $order->slippage_amount, $execSim['slippage_amount']);
            $order->brokerage = DecimalMath::add((float) $order->brokerage, $charges['brokerage']);
            $order->taxes_and_charges = DecimalMath::add((float) $order->taxes_and_charges, $charges['taxes_and_charges']);
            $order->total_charges = DecimalMath::add((float) $order->total_charges, $sellCharges);
            $order->gross_value = $combinedGross;
            $order->net_value = DecimalMath::add((float) $order->net_value, $netCredit);
        }

        $order->filled_quantity = $newTotalFilled;
        $isComplete = $newTotalFilled >= (int) $order->quantity;
        $order->status = $isComplete ? OrderStatus::Filled->value : OrderStatus::Open->value;
        if ($isComplete) {
            $order->executed_at = $now;
        }
        $order->save();

        $primaryBuyOrderId = $buyAllocations[0]['buy_order_id'] ?? PaperOrder::query()
            ->where('portfolio_id', $portfolio->id)
            ->where('instrument_id', $instrument->id)
            ->where('side', OrderSide::Buy->value)
            ->where('trading_style', $style->value)
            ->where('filled_quantity', '>', 0)
            ->latest('id')
            ->value('id');

        $holdingSeconds = max(0, (int) $openPosition->opened_at->diffInSeconds($now));

        $trade = PaperTrade::query()->create([
            'portfolio_id' => $portfolio->id,
            'instrument_id' => $instrument->id,
            'position_id' => $openPosition->id,
            'buy_order_id' => $primaryBuyOrderId,
            'buy_order_allocations' => $buyAllocations !== [] ? $buyAllocations : null,
            'sell_order_id' => $order->id,
            'strategy_id' => $order->strategy_id ?? $openPosition->strategy_id,
            'trading_style' => $style->value,
            'quantity' => $sellQty,
            'entry_price' => $fifoEntryPrice,
            'exit_price' => $executedPrice,
            'stop_loss_price' => $openPosition->stop_loss_price,
            'target_price' => $openPosition->target_price,
            'gross_pnl' => $grossPnl,
            'total_charges' => $combinedTradeCharges,
            'net_pnl' => $netPnl,
            'return_pct' => $returnPct,
            'holding_seconds' => $holdingSeconds,
            'exit_reason' => $exitReason,
            'data_mode' => $portfolio->data_mode ?: 'DEMO',
            'data_source' => $this->resolveEffectiveDataSource($portfolio, $instrument),
            'entered_at' => $openPosition->opened_at,
            'exited_at' => $now,
        ]);

        $remainingQty = $openPosition->quantity - $sellQty;
        $marketPrice = $markPriceOverride !== null && strtoupper((string) ($portfolio->data_mode ?: 'DEMO')) === 'HISTORICAL_REPLAY'
            ? round($markPriceOverride, 4)
            : $this->portfolioService->resolveMarketPrice($instrument, $portfolio->user_id, $portfolio);

        $openPosition->realised_pnl = DecimalMath::add((float) $openPosition->realised_pnl, $netPnl);
        if ($remainingQty <= 0) {
            $openPosition->quantity = 0;
            $openPosition->reserved_quantity = 0;
            $openPosition->invested_value = 0.0000;
            $openPosition->total_charges = 0.0000;
            $openPosition->unrealised_pnl = 0.0000;
            $openPosition->current_price = $marketPrice;
            $openPosition->status = PositionStatus::Closed->value;
            $openPosition->closed_at = $now;
        } else {
            $openPosition->quantity = $remainingQty;
            $openPosition->reserved_quantity = min((int) ($openPosition->reserved_quantity ?? 0), $remainingQty);
            $remainingInvested = max(0.0, DecimalMath::sub((float) $openPosition->invested_value, $entryCostClosed));
            $openPosition->invested_value = $remainingInvested;
            $openPosition->average_entry_price = DecimalMath::div($remainingInvested, $remainingQty);
            $openPosition->total_charges = max(0.0, DecimalMath::sub((float) $openPosition->total_charges, $entryChargesClosed));
            $openPosition->current_price = $marketPrice;
            $openPosition->unrealised_pnl = DecimalMath::mul(
                DecimalMath::sub($marketPrice, (float) $openPosition->average_entry_price),
                $remainingQty
            );
        }
        $openPosition->save();

        $portfolio->available_cash = DecimalMath::add((float) $portfolio->available_cash, $netCredit);
        $portfolio->realised_pnl = DecimalMath::add((float) $portfolio->realised_pnl, $netPnl);
        $portfolio->daily_realised_pnl = DecimalMath::add((float) $portfolio->daily_realised_pnl, $netPnl);
        $portfolio->total_charges = DecimalMath::add((float) $portfolio->total_charges, $sellCharges);
        $this->recomputePortfolioAggregateBalances($portfolio);

        TradeDecisionLog::query()->create([
            'portfolio_id' => $portfolio->id,
            'instrument_id' => $instrument->id,
            'order_id' => $order->id,
            'position_id' => $openPosition->id,
            'trade_id' => $trade->id,
            'strategy_id' => $order->strategy_id ?? $openPosition->strategy_id,
            'event_type' => $remainingQty <= 0 ? 'POSITION_CLOSED' : ($isComplete ? 'ORDER_FILLED' : 'ORDER_PARTIALLY_FILLED'),
            'decision' => 'EXECUTED',
            'reason' => sprintf(
                'Paper SELL %d %s (%s) filled at ₹%.2f. Net P&L: ₹%.2f (Charges ₹%.2f).',
                $sellQty,
                $instrument->symbol,
                $style->value,
                $executedPrice,
                $netPnl,
                $combinedTradeCharges
            ),
            'risk_snapshot' => $riskSnapshot,
            'charges_snapshot' => $charges,
            'market_snapshot' => [
                'symbol' => $instrument->symbol,
                'last_price' => $marketPrice,
                'slippage_amount' => $execSim['slippage_amount'],
                'is_demo_data' => (bool) $instrument->is_demo_data,
            ],
            'logged_at' => $now,
        ]);

        InvestigateCompletedTradeJob::dispatch($trade->id)->afterCommit();

        $orderId = $order->id;
        $tradeId = $trade->id;
        DB::afterCommit(static function () use ($orderId, $tradeId): void {
            if (! (bool) config('telegram.enabled', false)) {
                return;
            }

            $freshOrder = PaperOrder::query()->find($orderId);
            $freshTrade = PaperTrade::query()->find($tradeId);
            if ($freshOrder !== null) {
                app(TelegramNotificationService::class)->dispatchForPaperExecution($freshOrder, $freshTrade);
            }
        });

        return $order->fresh();
    }

    /**
     * Compute FIFO BUY-lot allocations for a partial or full SELL on an open position
     * without altering any existing historical trade rows.
     *
     * @return array<int, array{buy_order_id: int, quantity: int, executed_price: float, charges_allocated: float}>
     */
    private function computeFifoBuyAllocations(PaperPosition $position, int $sellQty): array
    {
        $positionFillLogs = TradeDecisionLog::query()
            ->with('order:id,side')
            ->where('position_id', $position->id)
            ->whereIn('event_type', ['ORDER_FILLED', 'ORDER_PARTIALLY_FILLED'])
            ->where('decision', 'EXECUTED')
            ->whereNotNull('order_id')
            ->orderBy('id')
            ->get()
            ->filter(static fn (TradeDecisionLog $log): bool => $log->order?->side === OrderSide::Buy)
            ->values();

        $buyLots = [];

        $hasCompleteTrancheMetadata = $positionFillLogs->isNotEmpty()
            && $positionFillLogs->every(static fn (TradeDecisionLog $log): bool => isset($log->market_snapshot['fill_quantity'], $log->market_snapshot['fill_price']));

        if ($hasCompleteTrancheMetadata) {
            foreach ($positionFillLogs as $log) {
                $trancheQty = (int) ($log->market_snapshot['fill_quantity'] ?? 0);
                if ($trancheQty <= 0) {
                    continue;
                }

                $buyLots[] = [
                    'buy_order_id' => (int) $log->order_id,
                    'quantity' => $trancheQty,
                    'executed_price' => (float) $log->market_snapshot['fill_price'],
                    'total_charges' => (float) ($log->market_snapshot['fill_charges'] ?? 0.0),
                ];
            }
        } else {
            $positionOrderIds = $positionFillLogs->pluck('order_id')->unique()->all();

            $buyOrders = $positionOrderIds !== []
                ? PaperOrder::query()
                    ->whereIn('id', $positionOrderIds)
                    ->where('side', OrderSide::Buy->value)
                    ->where('filled_quantity', '>', 0)
                    ->orderBy('id')
                    ->get()
                : PaperOrder::query()
                    ->where('portfolio_id', $position->portfolio_id)
                    ->where('instrument_id', $position->instrument_id)
                    ->where('trading_style', $position->trading_style->value)
                    ->where('side', OrderSide::Buy->value)
                    ->where('filled_quantity', '>', 0)
                    ->where('placed_at', '>=', $position->opened_at->copy()->subSecond())
                    ->orderBy('id')
                    ->get();

            foreach ($buyOrders as $buyOrder) {
                $buyLots[] = [
                    'buy_order_id' => (int) $buyOrder->id,
                    'quantity' => (int) $buyOrder->filled_quantity,
                    'executed_price' => (float) ($buyOrder->executed_price ?? $position->average_entry_price),
                    'total_charges' => (float) $buyOrder->total_charges,
                ];
            }
        }

        if ($buyLots === []) {
            return [];
        }

        $previouslySoldQty = (int) PaperTrade::query()
            ->where('position_id', $position->id)
            ->sum('quantity');

        $skipRemaining = $previouslySoldQty;
        $needed = $sellQty;
        $allocations = [];

        foreach ($buyLots as $lot) {
            $lotQty = (int) $lot['quantity'];
            if ($skipRemaining >= $lotQty) {
                $skipRemaining -= $lotQty;

                continue;
            }

            $availableInLot = $lotQty - $skipRemaining;
            $skipRemaining = 0;

            $takeQty = min($needed, $availableInLot);
            if ($takeQty <= 0) {
                break;
            }

            $chargesAllocated = DecimalMath::mul(
                (float) $lot['total_charges'],
                DecimalMath::div($takeQty, max(1, $lotQty), 8)
            );

            $allocations[] = [
                'buy_order_id' => (int) $lot['buy_order_id'],
                'quantity' => $takeQty,
                'executed_price' => (float) $lot['executed_price'],
                'charges_allocated' => $chargesAllocated,
            ];

            $needed -= $takeQty;
            if ($needed <= 0) {
                break;
            }
        }

        return $allocations;
    }

    /**
     * Recompute invested capital, unrealised P&L, and virtual balance from open positions.
     */
    private function recomputePortfolioAggregateBalances(PaperPortfolio $portfolio): void
    {
        $openPositions = PaperPosition::query()
            ->where('portfolio_id', $portfolio->id)
            ->where('status', PositionStatus::Open->value)
            ->get();

        $invested = 0.0;
        $unrealised = 0.0;

        foreach ($openPositions as $pos) {
            $invested += (float) $pos->invested_value;
            $unrealised += (float) $pos->unrealised_pnl;
        }

        $portfolio->invested_capital = round($invested, 4);
        $portfolio->unrealised_pnl = round($unrealised, 4);
        $portfolio->virtual_balance = round(
            (float) $portfolio->available_cash
            + (float) $portfolio->reserved_cash
            + $invested,
            4
        );
        $portfolio->save();
    }

    private function resolveEffectiveDataSource(PaperPortfolio $portfolio, Instrument $instrument): string
    {
        $mode = strtoupper((string) ($portfolio->data_mode ?: 'DEMO'));
        if ($mode === 'DEMO') {
            return 'demo_simulated';
        }
        if ($mode === 'LIVE_MARKET_PAPER') {
            $src = strtolower(trim((string) ($instrument->data_source ?: '')));

            return (! $instrument->is_demo_data && $src !== '' && $src !== 'demo' && $src !== 'demo_simulated')
                ? (string) $instrument->data_source
                : (string) config('trading.market_data.primary_provider', 'upstox');
        }

        return $instrument->is_demo_data ? 'demo_simulated' : ($instrument->data_source ?: 'historical_replay');
    }
}
