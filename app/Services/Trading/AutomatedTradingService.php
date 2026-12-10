<?php

namespace App\Services\Trading;

use App\Enums\OrderSide;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PositionStatus;
use App\Exceptions\PaperOrderRejectedException;
use App\Models\Instrument;
use App\Models\PaperOrder;
use App\Models\PaperPortfolio;
use App\Models\PaperPosition;
use App\Models\TradingStrategy;
use App\Models\UserStrategySetting;
use App\Services\MarketData\MarketDataService;
use App\Services\Strategy\StrategySignalEvaluator;
use InvalidArgumentException;

class AutomatedTradingService
{
    public function __construct(
        private readonly MarketDataService $marketDataService,
        private readonly StrategySignalEvaluator $signalEvaluator,
        private readonly RiskManagementService $riskService,
        private readonly ManualPaperTradingEngine $engine,
        private readonly VirtualPortfolioService $portfolioService,
    ) {}

    /**
     * Evaluate a strategy signal on an instrument and execute an automated paper order if eligible.
     *
     * @return array{status: string, action: string, order_id: ?int, message: string}
     */
    public function evaluateAndExecute(
        PaperPortfolio $portfolio,
        TradingStrategy $strategy,
        Instrument $instrument,
        string $timeframe = '15m',
    ): array {
        if (config('trading.real_trading_enabled', false) !== false || ! config('trading.paper_only', true) || ! $portfolio->is_paper_only) {
            return [
                'status' => 'BLOCKED',
                'action' => 'HOLD',
                'order_id' => null,
                'message' => 'Real trading is disabled; only paper portfolios are supported.',
            ];
        }

        $userSetting = UserStrategySetting::query()
            ->where('user_id', $portfolio->user_id)
            ->where('strategy_id', $strategy->id)
            ->first();

        $isAutoEnabledForUser = $userSetting !== null
            ? (bool) $userSetting->is_auto_enabled
            : (bool) $strategy->is_auto_enabled;

        if (! $isAutoEnabledForUser || $strategy->status !== 'ACTIVE' || $strategy->is_experimental) {
            return [
                'status' => 'SKIPPED',
                'action' => 'HOLD',
                'order_id' => null,
                'message' => sprintf('Strategy %s is not active and auto-enabled for live paper execution.', $strategy->code),
            ];
        }

        $effectiveStrategy = $strategy;
        if ($userSetting !== null && is_array($userSetting->custom_parameters) && $userSetting->custom_parameters !== []) {
            $effectiveStrategy = $strategy->replicate();
            $effectiveStrategy->id = $strategy->id;
            $effectiveStrategy->parameters = $userSetting->custom_parameters;
        }

        $minBars = $this->signalEvaluator->warmupBarsRequired($effectiveStrategy);
        $candleCollection = $this->marketDataService->getCandles($instrument, $timeframe, max(120, $minBars + 20));
        if ($candleCollection->count() < $minBars) {
            return [
                'status' => 'SKIPPED',
                'action' => 'HOLD',
                'order_id' => null,
                'message' => sprintf('Insufficient %s candles for %s (need %d, found %d).', $timeframe, $instrument->symbol, $minBars, $candleCollection->count()),
            ];
        }

        $candles = $candleCollection->map(fn ($c): array => [
            'candle_time' => $c->candle_time->format('Y-m-d H:i:s'),
            'open' => (float) $c->open,
            'high' => (float) $c->high,
            'low' => (float) $c->low,
            'close' => (float) $c->close,
            'volume' => (int) $c->volume,
        ])->values()->all();

        $signal = $this->signalEvaluator->evaluate($effectiveStrategy, $candles, null, $timeframe);
        $candleKey = preg_replace('/[^0-9]/', '', (string) ($signal['candle_time'] ?? 'latest'));
        $style = $strategy->trading_style;

        $openPosition = PaperPosition::query()
            ->where('portfolio_id', $portfolio->id)
            ->where('instrument_id', $instrument->id)
            ->where('trading_style', $style->value)
            ->where('status', PositionStatus::Open->value)
            ->first();

        if ($signal['action'] === 'BUY' && $openPosition === null) {
            $marketPrice = $this->portfolioService->resolveMarketPrice($instrument, $portfolio->user_id);
            $stopLoss = (float) ($signal['stop_loss_price'] ?? 0.0);

            if ($marketPrice <= 0.0 || $stopLoss <= 0.0 || $stopLoss >= $marketPrice) {
                return [
                    'status' => 'SKIPPED',
                    'action' => 'HOLD',
                    'order_id' => null,
                    'message' => 'Invalid stop-loss computed by signal evaluator.',
                ];
            }

            $qty = $this->riskService->calculateSafeOrderQuantity(
                portfolio: $portfolio,
                instrument: $instrument,
                style: $style,
                orderType: OrderType::Market,
                referencePrice: $marketPrice,
                stopLossPrice: $stopLoss,
            );

            if ($qty < 1) {
                return [
                    'status' => 'SKIPPED',
                    'action' => 'BUY',
                    'order_id' => null,
                    'message' => sprintf('Signal BUY on %s skipped: affordable quantity within risk & charge limits is 0.', $instrument->symbol),
                ];
            }

            $idempotencyKey = sprintf('auto:%d:%d:%d:%s:BUY', $portfolio->id, $strategy->id, $instrument->id, $candleKey);

            try {
                $order = $this->engine->placeOrder($portfolio, [
                    'instrument_id' => $instrument->id,
                    'strategy_id' => $strategy->id,
                    'side' => OrderSide::Buy->value,
                    'order_type' => OrderType::Market->value,
                    'trading_style' => $style->value,
                    'quantity' => $qty,
                    'stop_loss_price' => $stopLoss,
                    'target_price' => $signal['target_price'],
                    'idempotency_key' => $idempotencyKey,
                    'notes' => 'Auto signal ('.$strategy->code.'): '.implode('; ', $signal['reasons']),
                ]);

                return [
                    'status' => 'EXECUTED',
                    'action' => 'BUY',
                    'order_id' => $order->id,
                    'message' => sprintf('Automated BUY %d %s filled at ₹%.2f.', $qty, $instrument->symbol, (float) $order->executed_price),
                ];
            } catch (PaperOrderRejectedException $e) {
                return [
                    'status' => 'REJECTED',
                    'action' => 'BUY',
                    'order_id' => $e->order->id,
                    'message' => $e->getMessage(),
                ];
            }
        }

        if ($signal['action'] === 'SELL' && $openPosition !== null && ($openPosition->strategy_id === $strategy->id || $openPosition->strategy_id === null)) {
            $idempotencyKey = sprintf('auto:%d:%d:%d:%s:SELL', $portfolio->id, $strategy->id, $instrument->id, $candleKey);

            try {
                $order = $this->engine->placeOrder($portfolio, [
                    'instrument_id' => $instrument->id,
                    'strategy_id' => $strategy->id,
                    'side' => OrderSide::Sell->value,
                    'order_type' => OrderType::Market->value,
                    'trading_style' => $style->value,
                    'quantity' => $openPosition->quantity,
                    'idempotency_key' => $idempotencyKey,
                    'exit_reason' => 'STRATEGY_SELL',
                    'notes' => 'Auto exit ('.$strategy->code.'): '.implode('; ', $signal['reasons']),
                ]);

                return [
                    'status' => 'EXECUTED',
                    'action' => 'SELL',
                    'order_id' => $order->id,
                    'message' => sprintf('Automated SELL %d %s filled at ₹%.2f.', $order->quantity, $instrument->symbol, (float) $order->executed_price),
                ];
            } catch (PaperOrderRejectedException $e) {
                return [
                    'status' => 'REJECTED',
                    'action' => 'SELL',
                    'order_id' => $e->order->id,
                    'message' => $e->getMessage(),
                ];
            }
        }

        return [
            'status' => 'HOLD',
            'action' => $signal['action'],
            'order_id' => null,
            'message' => implode('; ', $signal['reasons']),
        ];
    }

    /**
     * Monitor open positions for Stop-Loss / Target triggers and fill crossed OPEN limit orders.
     *
     * @return array{stop_loss_exits: int, target_exits: int, limit_fills: int}
     */
    public function monitorOpenPositionsAndLimitOrders(PaperPortfolio $portfolio): array
    {
        $stopLossExits = 0;
        $targetExits = 0;
        $limitFills = 0;

        // 1. Check OPEN LIMIT orders first.
        $openOrders = PaperOrder::query()
            ->with('instrument')
            ->where('portfolio_id', $portfolio->id)
            ->where('status', OrderStatus::Open->value)
            ->where('order_type', OrderType::Limit->value)
            ->get();

        foreach ($openOrders as $order) {
            $ltp = $order->instrument !== null
                ? $this->portfolioService->resolveMarketPrice($order->instrument, $portfolio->user_id)
                : 0.0;
            $limit = (float) $order->limit_price;
            $crossed = ($order->side === OrderSide::Buy && $ltp > 0.0 && $ltp <= $limit)
                || ($order->side === OrderSide::Sell && $ltp >= $limit);

            if (! $crossed) {
                continue;
            }

            try {
                $this->engine->fillOpenLimitOrder($order, $ltp);
                $limitFills++;
            } catch (InvalidArgumentException) {
                // Keep open if balance/position checks prevent filling right now.
            }
        }

        // 2. Check OPEN positions for mandatory Stop-Loss or Target triggers.
        $openPositions = PaperPosition::query()
            ->with('instrument')
            ->where('portfolio_id', $portfolio->id)
            ->where('status', PositionStatus::Open->value)
            ->get();

        foreach ($openPositions as $position) {
            $ltp = $position->instrument !== null
                ? $this->portfolioService->resolveMarketPrice($position->instrument, $portfolio->user_id)
                : 0.0;
            if ($ltp <= 0.0 || $position->quantity <= 0) {
                continue;
            }

            $hitStopLoss = $ltp <= (float) $position->stop_loss_price;
            $hitTarget = $position->target_price !== null && $ltp >= (float) $position->target_price;

            if (! $hitStopLoss && ! $hitTarget) {
                continue;
            }

            $exitReason = $hitStopLoss ? 'STOP_LOSS' : 'TARGET';
            $idempotencyKey = sprintf('risk:%d:%s:%d:%d', $portfolio->id, $exitReason, $position->id, $position->quantity);

            // Release any pending SELL limit reservations on this position so protective exits never conflict.
            $conflictingSellOrders = PaperOrder::query()
                ->where('portfolio_id', $portfolio->id)
                ->where('instrument_id', $position->instrument_id)
                ->where('trading_style', $position->trading_style->value)
                ->where('side', OrderSide::Sell->value)
                ->where('status', OrderStatus::Open->value)
                ->get();

            foreach ($conflictingSellOrders as $pendingSell) {
                try {
                    $this->engine->cancelOrder(
                        $pendingSell,
                        sprintf('Released automatically prior to protective %s exit at ₹%.2f.', $exitReason, $ltp)
                    );
                } catch (InvalidArgumentException) {
                    // Already filled or cancelled concurrently.
                }
            }

            try {
                $this->engine->placeOrder($portfolio, [
                    'instrument_id' => $position->instrument_id,
                    'strategy_id' => $position->strategy_id,
                    'side' => OrderSide::Sell->value,
                    'order_type' => OrderType::Market->value,
                    'trading_style' => $position->trading_style->value,
                    'quantity' => $position->quantity,
                    'idempotency_key' => $idempotencyKey,
                    'exit_reason' => $exitReason,
                    'notes' => sprintf('Automated %s exit triggered at LTP ₹%.2f.', $exitReason, $ltp),
                ]);

                if ($hitStopLoss) {
                    $stopLossExits++;
                } else {
                    $targetExits++;
                }
            } catch (PaperOrderRejectedException) {
                // Rejection already audited inside engine.
            }
        }

        $this->portfolioService->refreshPortfolioValuation($portfolio);

        return [
            'stop_loss_exits' => $stopLossExits,
            'target_exits' => $targetExits,
            'limit_fills' => $limitFills,
        ];
    }
}
