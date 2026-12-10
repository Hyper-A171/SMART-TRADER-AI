<?php

namespace App\Services\TradingView;

use App\Enums\OrderSide;
use App\Enums\OrderType;
use App\Enums\PositionStatus;
use App\Exceptions\PaperOrderRejectedException;
use App\Models\ExternalStrategySignal;
use App\Models\Instrument;
use App\Models\MarketDataProviderConnection;
use App\Models\PaperPortfolio;
use App\Models\PaperPosition;
use App\Models\TradingStrategy;
use App\Models\TradingViewWebhookEvent;
use App\Models\UserStrategySetting;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\MarketData\MarketDataService;
use App\Services\Strategy\StrategySignalEvaluator;
use App\Services\Trading\AutomationControlService;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\RiskManagementService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class TradingViewSignalCrossValidationService
{
    public function __construct(
        private readonly MarketDataService $marketDataService,
        private readonly StrategySignalEvaluator $signalEvaluator,
        private readonly RiskManagementService $riskService,
        private readonly ManualPaperTradingEngine $engine,
        private readonly VirtualPortfolioService $portfolioService,
        private readonly ExchangeCalendarService $calendarService,
        private readonly AutomationControlService $controlService,
    ) {}

    /**
     * Validate an untrusted TradingView payload structure cleanly.
     *
     * @param  array<string, mixed>  $payload
     * @return array{ok: bool, data: array<string, mixed>, errors: array<int, string>}
     */
    public function validatePayloadStructure(array $payload): array
    {
        $validator = Validator::make($payload, [
            'event_id' => ['required', 'string', 'max:120'],
            'symbol' => ['required', 'string', 'max:32'],
            'exchange' => ['required', 'string', 'in:NSE,nse'],
            'strategy_code' => ['required', 'string', 'max:64'],
            'timeframe' => ['required', 'string', 'in:1m,5m,15m,1h,1d'],
            'action' => ['required', 'string', 'in:BUY,SELL,HOLD,buy,sell,hold'],
            'signal_price' => ['required', 'numeric', 'gt:0'],
            'candle_timestamp' => ['required', 'string'],
            'alert_timestamp' => ['required', 'string'],
            'proposed_stop_loss' => ['nullable', 'numeric', 'gt:0'],
            'proposed_target' => ['nullable', 'numeric', 'gt:0'],
            'schema_version' => ['required', 'string', 'max:16'],
        ]);

        if ($validator->fails()) {
            return [
                'ok' => false,
                'data' => [],
                'errors' => $validator->errors()->all(),
            ];
        }

        return [
            'ok' => true,
            'data' => $validator->validated(),
            'errors' => [],
        ];
    }

    /**
     * Cross-validate a verified TradingView webhook event against internal indicators,
     * authorized backend market data, risk limits, and shadow-mode controls.
     */
    public function processEvent(TradingViewWebhookEvent $event): TradingViewWebhookEvent
    {
        $payload = $event->sanitized_payload ?? [];
        $check = $this->validatePayloadStructure($payload);
        if (! $check['ok']) {
            $event->update([
                'processing_status' => 'REJECTED',
                'rejection_reason' => 'Payload schema invalid: '.implode('; ', $check['errors']),
                'processed_at' => Carbon::now(),
            ]);

            return $event->fresh();
        }

        $data = $check['data'];
        $symbol = strtoupper((string) $data['symbol']);
        $exchange = strtoupper((string) $data['exchange']);
        $externalAction = strtoupper((string) $data['action']);
        $timeframe = (string) $data['timeframe'];
        $strategyCode = strtoupper((string) $data['strategy_code']);

        $instrument = Instrument::query()
            ->where('exchange', $exchange)
            ->where('symbol', $symbol)
            ->where('is_active', true)
            ->first();

        if ($instrument === null) {
            $event->update([
                'processing_status' => 'REJECTED',
                'rejection_reason' => sprintf('Unknown or inactive NSE instrument "%s".', $symbol),
                'processed_at' => Carbon::now(),
            ]);

            return $event->fresh();
        }

        $strategy = TradingStrategy::query()
            ->where('code', $strategyCode)
            ->first();

        if ($strategy === null || $strategy->status !== 'ACTIVE' || $strategy->is_experimental) {
            $reason = $strategy === null
                ? sprintf('Strategy "%s" not found.', $strategyCode)
                : sprintf('Strategy "%s" is inactive/experimental and blocked from external signals.', $strategyCode);
            $event->update([
                'processing_status' => 'REJECTED',
                'rejection_reason' => $reason,
                'processed_at' => Carbon::now(),
            ]);

            return $event->fresh();
        }

        $shadowMode = $this->isShadowModeEnabled();
        $portfolios = PaperPortfolio::query()
            ->where('is_active', true)
            ->where('is_paper_only', true)
            ->get();

        $userSettings = UserStrategySetting::query()
            ->where('strategy_id', $strategy->id)
            ->get()
            ->keyBy('user_id');

        $globalEmergency = $this->controlService->isGlobalEmergencyStopped();
        $sessionOpen = $this->calendarService->isMarketOpen();

        foreach ($portfolios as $portfolio) {
            $setting = $userSettings->get($portfolio->user_id);
            $enabled = $setting !== null ? (bool) $setting->is_auto_enabled : (bool) $strategy->is_auto_enabled;
            if (! $enabled) {
                continue;
            }

            $effectiveStrategy = $strategy;
            if ($setting !== null && is_array($setting->custom_parameters) && $setting->custom_parameters !== []) {
                $effectiveStrategy = $strategy->replicate();
                $effectiveStrategy->id = $strategy->id;
                $effectiveStrategy->parameters = $setting->custom_parameters;
            }

            $minBars = $this->signalEvaluator->warmupBarsRequired($effectiveStrategy);
            $feed = $this->marketDataService->fetchEligibleFeedForPortfolio(
                portfolio: $portfolio,
                instrument: $instrument,
                timeframe: $timeframe,
                minBars: $minBars,
                asOf: null,
                validateStaleness: true,
            );

            $internalAction = null;
            $internalSignal = null;
            if ($feed['ok']) {
                $internalSignal = $this->signalEvaluator->evaluate($effectiveStrategy, $feed['candles'], null, $timeframe);
                $internalAction = strtoupper((string) $internalSignal['action']);
            }

            $crossStatus = match (true) {
                ! $feed['ok'] => 'SKIPPED',
                $internalAction === $externalAction => 'AGREED',
                default => 'DISAGREED',
            };

            $executionStatus = 'SHADOW_RECORDED';
            $orderId = null;
            $reason = sprintf('Shadow mode: external=%s vs internal=%s (%s).', $externalAction, $internalAction ?? 'UNAVAILABLE', $crossStatus);

            if (! $shadowMode) {
                if (config('trading.real_trading_enabled', false) !== false || ! config('trading.paper_only', true)) {
                    $executionStatus = 'REJECTED';
                    $reason = 'Real trading safety check blocked execution.';
                } elseif ($globalEmergency || $portfolio->emergency_stop_active || $portfolio->automation_paused || ! $portfolio->automation_enabled) {
                    $executionStatus = 'REJECTED';
                    $reason = 'Blocked by portfolio pause, disabled automation, or emergency stop.';
                } elseif (! $sessionOpen) {
                    $executionStatus = 'REJECTED';
                    $reason = 'Blocked outside NSE trading session hours.';
                } elseif (! $feed['ok']) {
                    $executionStatus = 'REJECTED';
                    $reason = 'Internal data validation failed: '.$feed['reason'];
                } elseif ($crossStatus !== 'AGREED') {
                    $executionStatus = 'REJECTED';
                    $reason = sprintf('Internal strategy (%s) disagreed with external TradingView signal (%s); entry blocked.', $internalAction, $externalAction);
                } elseif ($externalAction === 'HOLD') {
                    $executionStatus = 'SHADOW_RECORDED';
                    $reason = 'HOLD signal recorded with no order action.';
                } elseif ($externalAction === 'BUY') {
                    $marketPrice = $this->portfolioService->resolveMarketPrice($instrument, $portfolio->user_id, $portfolio);
                    $stopLoss = (float) ($internalSignal['stop_loss_price'] ?? 0.0);

                    if ($marketPrice <= 0.0 || $stopLoss <= 0.0 || $stopLoss >= $marketPrice) {
                        $executionStatus = 'REJECTED';
                        $reason = 'Fresh market price unavailable or invalid internal stop-loss.';
                    } else {
                        $qty = $this->riskService->calculateSafeOrderQuantity(
                            portfolio: $portfolio,
                            instrument: $instrument,
                            style: $strategy->trading_style,
                            orderType: OrderType::Market,
                            referencePrice: $marketPrice,
                            stopLossPrice: $stopLoss,
                        );
                        if ($qty < 1) {
                            $executionStatus = 'REJECTED';
                            $reason = 'Risk sizing & capital engine computed quantity 0.';
                        } else {
                            try {
                                $order = $this->engine->placeOrder($portfolio, [
                                    'instrument_id' => $instrument->id,
                                    'strategy_id' => $strategy->id,
                                    'side' => OrderSide::Buy->value,
                                    'order_type' => OrderType::Market->value,
                                    'trading_style' => $strategy->trading_style->value,
                                    'quantity' => $qty,
                                    'stop_loss_price' => $stopLoss,
                                    'target_price' => $internalSignal['target_price'] ?? null,
                                    'idempotency_key' => sprintf('tv:%d:%s:BUY', $portfolio->id, $event->event_id),
                                    'notes' => sprintf('TradingView + Internal cross-validated BUY (%s)', $event->event_id),
                                ]);
                                $orderId = $order->id;
                                $executionStatus = 'EXECUTED';
                                $reason = sprintf('Cross-validated BUY %d %s executed at ₹%.2f.', $qty, $instrument->symbol, (float) $order->executed_price);
                            } catch (PaperOrderRejectedException $e) {
                                $executionStatus = 'REJECTED';
                                $reason = $e->getMessage();
                            }
                        }
                    }
                } elseif ($externalAction === 'SELL') {
                    $openPos = PaperPosition::query()
                        ->where('portfolio_id', $portfolio->id)
                        ->where('instrument_id', $instrument->id)
                        ->where('trading_style', $strategy->trading_style->value)
                        ->where('status', PositionStatus::Open->value)
                        ->first();

                    if ($openPos === null) {
                        $executionStatus = 'REJECTED';
                        $reason = 'No open long position exists to SELL (shorting disabled).';
                    } else {
                        try {
                            $order = $this->engine->placeOrder($portfolio, [
                                'instrument_id' => $instrument->id,
                                'strategy_id' => $strategy->id,
                                'side' => OrderSide::Sell->value,
                                'order_type' => OrderType::Market->value,
                                'trading_style' => $strategy->trading_style->value,
                                'quantity' => $openPos->quantity,
                                'idempotency_key' => sprintf('tv:%d:%s:SELL', $portfolio->id, $event->event_id),
                                'exit_reason' => 'STRATEGY_EXIT',
                                'notes' => sprintf('TradingView + Internal cross-validated SELL (%s)', $event->event_id),
                            ]);
                            $orderId = $order->id;
                            $executionStatus = 'EXECUTED';
                            $reason = sprintf('Cross-validated SELL %d %s executed at ₹%.2f.', $order->quantity, $instrument->symbol, (float) $order->executed_price);
                        } catch (PaperOrderRejectedException $e) {
                            $executionStatus = 'REJECTED';
                            $reason = $e->getMessage();
                        }
                    }
                }
            }

            ExternalStrategySignal::query()->create([
                'webhook_event_id' => $event->id,
                'portfolio_id' => $portfolio->id,
                'user_id' => $portfolio->user_id,
                'instrument_id' => $instrument->id,
                'strategy_id' => $strategy->id,
                'order_id' => $orderId,
                'source' => 'TRADINGVIEW',
                'timeframe' => $timeframe,
                'external_action' => $externalAction,
                'internal_action' => $internalAction,
                'cross_validation_status' => $crossStatus,
                'shadow_mode' => $shadowMode,
                'execution_status' => $executionStatus,
                'signal_price' => (float) $data['signal_price'],
                'proposed_stop_loss' => isset($data['proposed_stop_loss']) ? (float) $data['proposed_stop_loss'] : null,
                'proposed_target' => isset($data['proposed_target']) ? (float) $data['proposed_target'] : null,
                'data_source' => $feed['data_source'] ?? null,
                'candle_time' => Carbon::parse((string) $data['candle_timestamp']),
                'reason' => $reason,
                'details_json' => [
                    'internal_reasons' => $internalSignal['reasons'] ?? [],
                    'feed_ok' => $feed['ok'],
                ],
            ]);
        }

        $event->update([
            'processing_status' => 'PROCESSED',
            'processed_at' => Carbon::now(),
        ]);

        return $event->fresh();
    }

    public function isShadowModeEnabled(): bool
    {
        if (Schema::hasTable('market_data_provider_connections')) {
            $conn = MarketDataProviderConnection::query()
                ->where('provider_code', 'tradingview_webhook')
                ->first();
            if ($conn !== null) {
                $creds = $conn->encrypted_credentials_json ?? [];
                if (array_key_exists('shadow_mode', $creds)) {
                    return (bool) $creds['shadow_mode'];
                }
            }
        }

        return (bool) config('trading.webhook.shadow_mode', true);
    }
}
