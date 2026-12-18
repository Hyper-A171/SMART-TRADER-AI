<?php

namespace App\Services\Trading;

use App\Enums\OrderSide;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PositionStatus;
use App\Enums\TradingStyle;
use App\Exceptions\PaperOrderRejectedException;
use App\Models\AutomationLog;
use App\Models\Instrument;
use App\Models\LearningAlert;
use App\Models\MarketCandle;
use App\Models\MarketIntelligenceSnapshot;
use App\Models\ModelVersion;
use App\Models\PaperOrder;
use App\Models\PaperPortfolio;
use App\Models\PaperPosition;
use App\Models\QueuedStrategySignal;
use App\Models\TradingStrategy;
use App\Models\UserStrategySetting;
use App\Services\Intelligence\MarketIntelligenceService;
use App\Services\Learning\MarketPredictionService;
use App\Services\Learning\StrategySelectorService;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\MarketData\MarketDataAccessService;
use App\Services\MarketData\MarketDataHealthService;
use App\Services\MarketData\MarketDataService;
use App\Services\Strategy\StrategySignalEvaluator;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class AutomatedTradingService
{
    public function __construct(
        private readonly MarketDataService $marketDataService,
        private readonly StrategySignalEvaluator $signalEvaluator,
        private readonly RiskManagementService $riskService,
        private readonly ManualPaperTradingEngine $engine,
        private readonly VirtualPortfolioService $portfolioService,
        private readonly ExchangeCalendarService $calendarService,
        private readonly AutomationControlService $controlService,
        private readonly MarketDataHealthService $healthService,
        private readonly MarketDataAccessService $accessService,
    ) {}

    /**
     * Evaluate a strategy signal on an instrument and execute an automated paper order if eligible,
     * persisting a full mathematical decision intelligence log row.
     *
     * @return array{status: string, action: string, order_id: ?int, message: string, rejection_code?: ?string}
     */
    public function evaluateAndExecute(
        PaperPortfolio $portfolio,
        TradingStrategy $strategy,
        Instrument $instrument,
        string $timeframe = '15m',
        bool $enforceScheduleGates = false,
        ?Carbon $asOf = null,
        ?string $runUuid = null,
    ): array {
        $startedAt = microtime(true);
        $runUuid ??= (string) Str::uuid();
        $portfolio->refresh();
        $dataMode = strtoupper((string) ($portfolio->data_mode ?: 'DEMO'));
        $clock = $this->resolveSimulationClock($portfolio, $asOf);
        $strategyVersion = $this->resolveStrategyVersionLabel($strategy);

        if (! $this->controlService->isPaperOnlyRuntimeValid() || ! $portfolio->is_paper_only) {
            $reason = 'Real trading is disabled; only paper portfolios are supported.';
            $this->logDecision(
                runUuid: $runUuid,
                portfolio: $portfolio,
                strategy: $strategy,
                instrument: $instrument,
                orderId: null,
                strategyVersion: $strategyVersion,
                executionMode: $dataMode,
                dataSource: null,
                timeframe: $timeframe,
                candleTime: null,
                durationMs: $this->elapsedMs($startedAt),
                decision: 'REJECTED',
                rejectionCode: 'STRATEGY_NOT_ELIGIBLE',
                reason: $reason,
            );

            return [
                'status' => 'BLOCKED',
                'action' => 'HOLD',
                'order_id' => null,
                'message' => $reason,
                'rejection_code' => 'STRATEGY_NOT_ELIGIBLE',
            ];
        }

        if (! $this->controlService->isEnvironmentRunnerEnabled()) {
            $reason = $this->controlService->environmentRunnerBlockedReason();
            $this->logDecision(
                runUuid: $runUuid,
                portfolio: $portfolio,
                strategy: $strategy,
                instrument: $instrument,
                orderId: null,
                strategyVersion: $strategyVersion,
                executionMode: $dataMode,
                dataSource: null,
                timeframe: $timeframe,
                candleTime: null,
                durationMs: $this->elapsedMs($startedAt),
                decision: 'BLOCKED',
                rejectionCode: 'RUNNER_DISABLED',
                reason: $reason,
            );

            return [
                'status' => 'BLOCKED',
                'action' => 'HOLD',
                'order_id' => null,
                'message' => $reason,
                'rejection_code' => 'RUNNER_DISABLED',
            ];
        }

        if ($this->controlService->isGlobalEmergencyStopped() || $portfolio->emergency_stop_active) {
            $reason = $portfolio->emergency_stop_reason ?: 'Emergency stop is active; new automated scans/entries are blocked.';
            $this->logDecision(
                runUuid: $runUuid,
                portfolio: $portfolio,
                strategy: $strategy,
                instrument: $instrument,
                orderId: null,
                strategyVersion: $strategyVersion,
                executionMode: $dataMode,
                dataSource: null,
                timeframe: $timeframe,
                candleTime: null,
                durationMs: $this->elapsedMs($startedAt),
                decision: 'REJECTED',
                rejectionCode: 'EMERGENCY_STOP',
                reason: $reason,
            );

            return [
                'status' => 'BLOCKED',
                'action' => 'HOLD',
                'order_id' => null,
                'message' => $reason,
                'rejection_code' => 'EMERGENCY_STOP',
            ];
        }

        $queueNextSessionOnPostClose = false;

        if ($enforceScheduleGates) {
            if (! $portfolio->automation_enabled) {
                $reason = 'Portfolio autonomous runner is currently disabled.';
                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: $strategy,
                    instrument: $instrument,
                    orderId: null,
                    strategyVersion: $strategyVersion,
                    executionMode: $dataMode,
                    dataSource: null,
                    timeframe: $timeframe,
                    candleTime: null,
                    durationMs: $this->elapsedMs($startedAt),
                    decision: 'SKIPPED',
                    rejectionCode: 'PAUSED',
                    reason: $reason,
                );

                return [
                    'status' => 'SKIPPED',
                    'action' => 'HOLD',
                    'order_id' => null,
                    'message' => $reason,
                    'rejection_code' => 'PAUSED',
                ];
            }

            $session = $this->calendarService->sessionDetails($clock);
            if (! ($session['is_open'] ?? false)) {
                $allowDailyPostCloseQueue = ($session['is_session_available'] ?? true)
                    && $timeframe === '1d'
                    && $this->calendarService->isDailySessionCompleted($clock);
                if (! $allowDailyPostCloseQueue) {
                    $this->recordConsolidatedSessionSkip($portfolio, $timeframe, $session, $runUuid, $clock);

                    return [
                        'status' => 'SKIPPED',
                        'action' => 'HOLD',
                        'order_id' => null,
                        'message' => $session['reason'],
                        'rejection_code' => $session['status'],
                    ];
                }

                $queueNextSessionOnPostClose = true;
            }
        }

        $userSetting = UserStrategySetting::query()
            ->where('user_id', $portfolio->user_id)
            ->where('strategy_id', $strategy->id)
            ->first();

        $isAutoEnabledForUser = $userSetting !== null
            ? (bool) $userSetting->is_auto_enabled
            : (bool) $strategy->is_auto_enabled;

        if (! $isAutoEnabledForUser || $strategy->status !== 'ACTIVE' || $strategy->is_experimental) {
            $reason = sprintf('Strategy %s is not active and auto-enabled for live paper execution.', $strategy->code);
            $this->logDecision(
                runUuid: $runUuid,
                portfolio: $portfolio,
                strategy: $strategy,
                instrument: $instrument,
                orderId: null,
                strategyVersion: $strategyVersion,
                executionMode: $dataMode,
                dataSource: null,
                timeframe: $timeframe,
                candleTime: null,
                durationMs: $this->elapsedMs($startedAt),
                decision: 'SKIPPED',
                rejectionCode: 'STRATEGY_NOT_ELIGIBLE',
                reason: $reason,
            );

            return [
                'status' => 'SKIPPED',
                'action' => 'HOLD',
                'order_id' => null,
                'message' => $reason,
                'rejection_code' => 'STRATEGY_NOT_ELIGIBLE',
            ];
        }

        // Per-strategy user scope filtering (allowed timeframes / allowed instruments / trading style).
        if ($userSetting !== null) {
            if (is_array($userSetting->allowed_timeframes) && $userSetting->allowed_timeframes !== [] && ! in_array($timeframe, $userSetting->allowed_timeframes, true)) {
                $reason = sprintf('Timeframe %s excluded by user strategy settings for %s.', $timeframe, $strategy->code);
                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: $strategy,
                    instrument: $instrument,
                    orderId: null,
                    strategyVersion: $strategyVersion,
                    executionMode: $dataMode,
                    dataSource: null,
                    timeframe: $timeframe,
                    candleTime: null,
                    durationMs: $this->elapsedMs($startedAt),
                    decision: 'SKIPPED',
                    rejectionCode: 'STRATEGY_NOT_ELIGIBLE',
                    reason: $reason,
                );

                return [
                    'status' => 'SKIPPED',
                    'action' => 'HOLD',
                    'order_id' => null,
                    'message' => $reason,
                    'rejection_code' => 'STRATEGY_NOT_ELIGIBLE',
                ];
            }

            if (is_array($userSetting->allowed_instrument_ids) && $userSetting->allowed_instrument_ids !== []) {
                $allowedIds = array_map('intval', $userSetting->allowed_instrument_ids);
                if (! in_array((int) $instrument->id, $allowedIds, true)) {
                    $reason = sprintf('Instrument %s excluded by user strategy watchlist scope.', $instrument->symbol);
                    $this->logDecision(
                        runUuid: $runUuid,
                        portfolio: $portfolio,
                        strategy: $strategy,
                        instrument: $instrument,
                        orderId: null,
                        strategyVersion: $strategyVersion,
                        executionMode: $dataMode,
                        dataSource: null,
                        timeframe: $timeframe,
                        candleTime: null,
                        durationMs: $this->elapsedMs($startedAt),
                        decision: 'SKIPPED',
                        rejectionCode: 'STRATEGY_NOT_ELIGIBLE',
                        reason: $reason,
                    );

                    return [
                        'status' => 'SKIPPED',
                        'action' => 'HOLD',
                        'order_id' => null,
                        'message' => $reason,
                        'rejection_code' => 'STRATEGY_NOT_ELIGIBLE',
                    ];
                }
            }
        }

        $style = $this->resolveEffectiveTradingStyle($strategy, $userSetting);

        if ($dataMode === 'LIVE_MARKET_PAPER') {
            $portfolio->loadMissing('user');
            if (! $this->accessService->isAuthorizedOwner($portfolio->user)) {
                $reason = $this->accessService->denialReason();
                $this->controlService->autoPausePortfolio($portfolio, $reason, 'DATA_ENTITLEMENT_REQUIRED');
                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: $strategy,
                    instrument: $instrument,
                    orderId: null,
                    strategyVersion: $strategyVersion,
                    executionMode: $dataMode,
                    dataSource: null,
                    timeframe: $timeframe,
                    candleTime: null,
                    durationMs: $this->elapsedMs($startedAt),
                    decision: 'NO_TRADE',
                    rejectionCode: 'DATA_ENTITLEMENT_REQUIRED',
                    reason: $reason,
                );

                return [
                    'status' => 'BLOCKED',
                    'action' => 'HOLD',
                    'order_id' => null,
                    'message' => $reason,
                    'rejection_code' => 'DATA_ENTITLEMENT_REQUIRED',
                ];
            }

            $health = $this->healthService->getHealthSnapshot();
            if (! ($health['is_usable'] ?? false)) {
                $reason = sprintf('Market data provider unavailable (%s); new LIVE_MARKET_PAPER entries auto-paused.', (string) ($health['connection_status'] ?? 'NOT_CONNECTED'));
                $this->controlService->autoPausePortfolio($portfolio, $reason, 'PROVIDER_DISCONNECTED');
                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: $strategy,
                    instrument: $instrument,
                    orderId: null,
                    strategyVersion: $strategyVersion,
                    executionMode: $dataMode,
                    dataSource: $health['provider_code'] ?? null,
                    timeframe: $timeframe,
                    candleTime: null,
                    durationMs: $this->elapsedMs($startedAt),
                    decision: 'NO_TRADE',
                    rejectionCode: 'PROVIDER_DISCONNECTED',
                    reason: $reason,
                );

                return [
                    'status' => 'BLOCKED',
                    'action' => 'HOLD',
                    'order_id' => null,
                    'message' => $reason,
                    'rejection_code' => 'PROVIDER_DISCONNECTED',
                ];
            }
        }

        $effectiveStrategy = $strategy;
        if ($userSetting !== null && is_array($userSetting->custom_parameters) && $userSetting->custom_parameters !== []) {
            $effectiveStrategy = $strategy->replicate();
            $effectiveStrategy->id = $strategy->id;
            $effectiveStrategy->parameters = $userSetting->custom_parameters;
        } elseif ($dataMode === 'LIVE_MARKET_PAPER' && config('trading.learning.paper_adaptation')) {
            $learned = app(\App\Services\Learning\PaperLearningService::class)
                ->selection($portfolio, $strategy, $instrument, $timeframe);
            if ($learned !== null) {
                $effectiveStrategy = clone $strategy;
                $effectiveStrategy->parameters = $learned['parameters'];
                $strategyVersion = $learned['version'];
            }
        }

        try {
            $minBars = $this->signalEvaluator->warmupBarsRequired($effectiveStrategy);
        } catch (Throwable $e) {
            $this->controlService->autoPausePortfolio($portfolio, 'Critical strategy parameter error: '.$e->getMessage(), 'STRATEGY_NOT_ELIGIBLE');
            $this->logDecision(
                runUuid: $runUuid,
                portfolio: $portfolio,
                strategy: $strategy,
                instrument: $instrument,
                orderId: null,
                strategyVersion: $strategyVersion,
                executionMode: $dataMode,
                dataSource: null,
                timeframe: $timeframe,
                candleTime: null,
                durationMs: $this->elapsedMs($startedAt),
                decision: 'ERROR',
                rejectionCode: 'STRATEGY_NOT_ELIGIBLE',
                reason: $e->getMessage(),
                errorMessage: $e->getMessage(),
            );

            return [
                'status' => 'ERROR',
                'action' => 'HOLD',
                'order_id' => null,
                'message' => $e->getMessage(),
                'rejection_code' => 'STRATEGY_NOT_ELIGIBLE',
            ];
        }

        $feed = $this->marketDataService->fetchEligibleFeedForPortfolio(
            portfolio: $portfolio,
            instrument: $instrument,
            timeframe: $timeframe,
            minBars: $minBars,
            asOf: $clock,
            validateStaleness: $enforceScheduleGates,
        );

        if (! $feed['ok']) {
            $this->logDecision(
                runUuid: $runUuid,
                portfolio: $portfolio,
                strategy: $strategy,
                instrument: $instrument,
                orderId: null,
                strategyVersion: $strategyVersion,
                executionMode: $dataMode,
                dataSource: $feed['data_source'],
                timeframe: $timeframe,
                candleTime: $feed['latest_candle_time'],
                durationMs: $this->elapsedMs($startedAt),
                decision: 'NO_TRADE',
                rejectionCode: $feed['rejection_code'],
                reason: $feed['reason'],
            );

            return [
                'status' => 'SKIPPED',
                'action' => 'HOLD',
                'order_id' => null,
                'message' => $feed['reason'],
                'rejection_code' => $feed['rejection_code'],
            ];
        }

        $candles = $feed['candles'];
        $latestCandleTime = $feed['latest_candle_time'];

        if ($enforceScheduleGates && $latestCandleTime !== null) {
            $alreadyScanned = AutomationLog::query()
                ->where('portfolio_id', $portfolio->id)
                ->where('strategy_id', $strategy->id)
                ->where('instrument_id', $instrument->id)
                ->where('timeframe', $timeframe)
                ->where('candle_time', $latestCandleTime->format('Y-m-d H:i:s'))
                ->whereIn('decision', ['BUY', 'SELL', 'HOLD', 'REJECTED', 'NO_TRADE'])
                ->exists();

            if ($alreadyScanned) {
                return [
                    'status' => 'SKIPPED',
                    'action' => 'HOLD',
                    'order_id' => null,
                    'message' => sprintf('Candle %s already evaluated for %s (%s).', $latestCandleTime->format('Y-m-d H:i'), $instrument->symbol, $strategy->code),
                ];
            }
        }

        try {
            $signal = $this->signalEvaluator->evaluate($effectiveStrategy, $candles, null, $timeframe);
        } catch (Throwable $e) {
            $this->controlService->autoPausePortfolio($portfolio, 'Signal computation failure: '.$e->getMessage(), 'ERROR');
            $this->logDecision(
                runUuid: $runUuid,
                portfolio: $portfolio,
                strategy: $strategy,
                instrument: $instrument,
                orderId: null,
                strategyVersion: $strategyVersion,
                executionMode: $dataMode,
                dataSource: $feed['data_source'],
                timeframe: $timeframe,
                candleTime: $latestCandleTime,
                durationMs: $this->elapsedMs($startedAt),
                decision: 'ERROR',
                rejectionCode: 'ERROR',
                reason: $e->getMessage(),
                errorMessage: $e->getMessage(),
            );

            return [
                'status' => 'ERROR',
                'action' => 'HOLD',
                'order_id' => null,
                'message' => $e->getMessage(),
            ];
        }

        $adaptiveContext = app(\App\Services\Learning\AdaptiveDecisionService::class)->evaluateDecisionContext(
            portfolio: $portfolio,
            strategy: $effectiveStrategy,
            instrument: $instrument,
            timeframe: $timeframe,
            candles: $candles,
            signal: $signal,
            strategyVersion: $strategyVersion,
        );
        $signal['confidence'] = $adaptiveContext['calibrated_confidence'];

        $predictiveForecast = null;
        $recordedPrediction = null;
        $predictiveShadowMode = (bool) config('trading.learning.predictive.shadow_mode', true);

        if ((bool) config('trading.learning.predictive.enabled', true)) {
            $predictionSvc = app(\App\Services\Learning\MarketPredictionService::class);
            $predictiveForecast = $predictionSvc->predictForInstrument(
                instrument: $instrument,
                timeframe: $timeframe,
                portfolio: $portfolio,
                strategy: $effectiveStrategy,
                candlesOverride: $candles,
                stopLossPrice: isset($signal['stop_loss_price']) ? (float) $signal['stop_loss_price'] : null,
                targetPrice: isset($signal['target_price']) ? (float) $signal['target_price'] : null,
                horizonCode: $timeframe === '1d' ? '1d' : '15m',
                asOf: $clock,
            );
            $recordedPrediction = $predictionSvc->recordPrediction(
                forecast: $predictiveForecast,
                instrument: $instrument,
                portfolio: $portfolio,
                strategy: $strategy,
                modelVersionId: null,
                automationLogId: null,
                wasExecuted: false,
                shadowModeOverride: $predictiveShadowMode,
                predictedAt: $clock?->copy()->utc(),
            );
        }

        $candleKey = preg_replace('/[^0-9]/', '', (string) ($signal['candle_time'] ?? 'latest'));
        $indicatorPayload = [
            'strategy_code' => $strategy->code,
            'strategy_version' => $strategyVersion,
            'calibrated_confidence' => $adaptiveContext['calibrated_confidence'],
            'learning_evidence' => $adaptiveContext,
            'predictive_shadow_mode' => $predictiveShadowMode,
            'predictive_forecast' => $predictiveForecast,
            'indicators' => $signal['indicators'] ?? [],
            'conditions_satisfied' => $signal['conditions_satisfied'] ?? $signal['reasons'] ?? [],
            'conditions_rejected' => $signal['conditions_rejected'] ?? [],
        ];

        $openPosition = PaperPosition::query()
            ->where('portfolio_id', $portfolio->id)
            ->where('instrument_id', $instrument->id)
            ->where('trading_style', $style->value)
            ->where('status', PositionStatus::Open->value)
            ->first();

        // Always trigger fail-safe auto-pause if daily loss circuit breaker was hit.
        if ($portfolio->dailyPnl() <= -$portfolio->maxDailyLossAmount()) {
            $this->controlService->autoPausePortfolio(
                $portfolio,
                sprintf('Daily loss limit of %.2f%% (₹%.2f) reached.', (float) $portfolio->max_daily_loss_pct, $portfolio->maxDailyLossAmount()),
                'RISK_LIMIT_EXCEEDED'
            );
            $portfolio->refresh();
        }

        if ($signal['action'] === 'BUY' && $openPosition === null) {
            if (! ($adaptiveContext['allow_buy'] ?? true)) {
                $reason = (string) ($adaptiveContext['reason'] ?? 'Adaptive learning memory recommended HOLD.');
                $rejCode = (string) ($adaptiveContext['rejection_code'] ?? 'LOW_LEARNING_CONFIDENCE');
                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: $strategy,
                    instrument: $instrument,
                    orderId: null,
                    strategyVersion: $strategyVersion,
                    executionMode: $dataMode,
                    dataSource: $feed['data_source'],
                    timeframe: $timeframe,
                    candleTime: $latestCandleTime,
                    durationMs: $this->elapsedMs($startedAt),
                    decision: 'HOLD',
                    rejectionCode: $rejCode,
                    reason: $reason,
                    indicators: $indicatorPayload,
                );

                return [
                    'status' => 'HOLD',
                    'action' => 'HOLD',
                    'order_id' => null,
                    'message' => $reason,
                    'rejection_code' => $rejCode,
                ];
            }

            if (
                ! $predictiveShadowMode
                && is_array($predictiveForecast)
                && ! ($predictiveForecast['is_tradeable'] ?? false)
            ) {
                $predRejCode = (string) ($predictiveForecast['rejection_code'] ?? 'NEGATIVE_EXPECTED_VALUE');
                $predReason = (string) ($predictiveForecast['explanation'] ?? 'Predictive intelligence rejected entry due to insufficient edge/EV.');
                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: $strategy,
                    instrument: $instrument,
                    orderId: null,
                    strategyVersion: $strategyVersion,
                    executionMode: $dataMode,
                    dataSource: $feed['data_source'],
                    timeframe: $timeframe,
                    candleTime: $latestCandleTime,
                    durationMs: $this->elapsedMs($startedAt),
                    decision: 'HOLD',
                    rejectionCode: $predRejCode,
                    reason: $predReason,
                    indicators: $indicatorPayload,
                );

                return [
                    'status' => 'HOLD',
                    'action' => 'HOLD',
                    'order_id' => null,
                    'message' => $predReason,
                    'rejection_code' => $predRejCode,
                ];
            }

            if ($portfolio->automation_paused) {
                $reason = $portfolio->automation_pause_reason ?: 'Automation paused; new BUY entries blocked.';
                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: $strategy,
                    instrument: $instrument,
                    orderId: null,
                    strategyVersion: $strategyVersion,
                    executionMode: $dataMode,
                    dataSource: $feed['data_source'],
                    timeframe: $timeframe,
                    candleTime: $latestCandleTime,
                    durationMs: $this->elapsedMs($startedAt),
                    decision: 'REJECTED',
                    rejectionCode: 'PAUSED',
                    reason: $reason,
                    indicators: $indicatorPayload,
                );

                return [
                    'status' => 'SKIPPED',
                    'action' => 'HOLD',
                    'order_id' => null,
                    'message' => $reason,
                    'rejection_code' => 'PAUSED',
                ];
            }

            if ($enforceScheduleGates && $style === TradingStyle::Intraday && ! $this->calendarService->isNewIntradayEntryAllowed($clock)) {
                $reason = sprintf('Intraday entry cutoff reached at %s IST; no new intraday entries permitted.', $clock?->format('H:i') ?? '15:00');
                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: $strategy,
                    instrument: $instrument,
                    orderId: null,
                    strategyVersion: $strategyVersion,
                    executionMode: $dataMode,
                    dataSource: $feed['data_source'],
                    timeframe: $timeframe,
                    candleTime: $latestCandleTime,
                    durationMs: $this->elapsedMs($startedAt),
                    decision: 'REJECTED',
                    rejectionCode: 'MARKET_CLOSED',
                    reason: $reason,
                    indicators: $indicatorPayload,
                );

                return [
                    'status' => 'SKIPPED',
                    'action' => 'HOLD',
                    'order_id' => null,
                    'message' => $reason,
                    'rejection_code' => 'MARKET_CLOSED',
                ];
            }

            if ($queueNextSessionOnPostClose && $latestCandleTime !== null) {
                $expiresAt = $this->calendarService->nextTradingSessionClose($clock);
                $marketRef = (float) ($feed['latest_price'] ?? $instrument->last_price ?? 0.0);

                QueuedStrategySignal::query()->updateOrCreate(
                    [
                        'portfolio_id' => $portfolio->id,
                        'strategy_id' => $strategy->id,
                        'instrument_id' => $instrument->id,
                        'timeframe' => $timeframe,
                        'signal_candle_time' => $latestCandleTime->format('Y-m-d H:i:s'),
                    ],
                    [
                        'user_id' => $portfolio->user_id,
                        'action' => 'BUY',
                        'signal_close_price' => $marketRef,
                        'stop_loss_price' => $signal['stop_loss_price'],
                        'target_price' => $signal['target_price'],
                        'data_source' => $feed['data_source'],
                        'execution_mode' => $dataMode,
                        'status' => 'QUEUED',
                        'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
                        'reason' => (isset($learned) ? '['.$strategyVersion.'] ' : '').'Post-close daily candle BUY queued for next-session validation: '.implode('; ', $signal['reasons']),
                    ]
                );

                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: $strategy,
                    instrument: $instrument,
                    orderId: null,
                    strategyVersion: $strategyVersion,
                    executionMode: $dataMode,
                    dataSource: $feed['data_source'],
                    timeframe: $timeframe,
                    candleTime: $latestCandleTime,
                    durationMs: $this->elapsedMs($startedAt),
                    decision: 'QUEUED_NEXT_SESSION',
                    rejectionCode: null,
                    reason: 'Daily signal queued after close for next NSE open revalidation.',
                    indicators: $indicatorPayload,
                );

                return [
                    'status' => 'QUEUED',
                    'action' => 'BUY',
                    'order_id' => null,
                    'message' => sprintf('Post-close daily BUY on %s queued for next trading session open.', $instrument->symbol),
                ];
            }

            $marketPrice = $dataMode === 'HISTORICAL_REPLAY' && $feed['latest_price'] !== null
                ? (float) $feed['latest_price']
                : $this->portfolioService->resolveMarketPrice($instrument, $portfolio->user_id, $portfolio);
            $stopLoss = (float) ($signal['stop_loss_price'] ?? 0.0);
            $targetPrice = $signal['target_price'] !== null ? (float) $signal['target_price'] : null;

            if ($marketPrice <= 0.0 || $stopLoss <= 0.0 || $stopLoss >= $marketPrice) {
                $reason = 'Invalid stop-loss computed by signal evaluator.';
                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: $strategy,
                    instrument: $instrument,
                    orderId: null,
                    strategyVersion: $strategyVersion,
                    executionMode: $dataMode,
                    dataSource: $feed['data_source'],
                    timeframe: $timeframe,
                    candleTime: $latestCandleTime,
                    durationMs: $this->elapsedMs($startedAt),
                    decision: 'REJECTED',
                    rejectionCode: 'RISK_LIMIT_EXCEEDED',
                    reason: $reason,
                    indicators: $indicatorPayload,
                );

                return [
                    'status' => 'SKIPPED',
                    'action' => 'HOLD',
                    'order_id' => null,
                    'message' => $reason,
                    'rejection_code' => 'RISK_LIMIT_EXCEEDED',
                ];
            }

            $sizing = $this->riskService->evaluateSafeOrderQuantityDetails(
                portfolio: $portfolio,
                instrument: $instrument,
                style: $style,
                orderType: OrderType::Market,
                referencePrice: $marketPrice,
                stopLossPrice: $stopLoss,
                limitPrice: null,
                targetPrice: $targetPrice,
            );

            $qty = (int) $sizing['quantity'];
            $evalSnap = $sizing['evaluation']['snapshot'] ?? [];
            $riskDistance = max(0.0, $marketPrice - $stopLoss);
            $rewardDistance = $targetPrice !== null ? max(0.0, $targetPrice - $marketPrice) : 0.0;
            $riskPayload = [
                'proposed_entry_price' => $marketPrice,
                'stop_loss_price' => $stopLoss,
                'target_price' => $targetPrice,
                'calculated_quantity' => $qty,
                'estimated_risk' => $evalSnap['planned_trade_risk'] ?? round($riskDistance * max(1, $qty), 2),
                'estimated_reward' => round($rewardDistance * max(1, $qty), 2),
                'risk_reward_ratio' => $riskDistance > 0.0 ? round($rewardDistance / $riskDistance, 2) : null,
                'estimated_charges' => $sizing['evaluation']['charges_preview']['total_charges'] ?? null,
                'available_capital' => (float) $portfolio->available_cash,
            ];

            if ($qty < 1) {
                $rejectionCode = $sizing['failure_category'] ?: 'QUANTITY_ZERO';
                $reason = $sizing['failure_reason']
                    ?: sprintf('Signal BUY on %s skipped: affordable quantity within risk & charge limits is 0.', $instrument->symbol);

                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: $strategy,
                    instrument: $instrument,
                    orderId: null,
                    strategyVersion: $strategyVersion,
                    executionMode: $dataMode,
                    dataSource: $feed['data_source'],
                    timeframe: $timeframe,
                    candleTime: $latestCandleTime,
                    durationMs: $this->elapsedMs($startedAt),
                    decision: 'REJECTED',
                    rejectionCode: $rejectionCode,
                    reason: $reason,
                    indicators: $indicatorPayload,
                    risk: $riskPayload,
                );

                return [
                    'status' => 'SKIPPED',
                    'action' => 'BUY',
                    'order_id' => null,
                    'message' => $reason,
                    'rejection_code' => $rejectionCode,
                ];
            }

            $idempotencyKey = sprintf('auto:%d:%d:%d:%s:%s:BUY', $portfolio->id, $strategy->id, $instrument->id, $timeframe, $candleKey);
            $replayOverride = $dataMode === 'HISTORICAL_REPLAY' && $marketPrice > 0.0 ? $marketPrice : null;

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
                ], $replayOverride);

                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: $strategy,
                    instrument: $instrument,
                    orderId: $order->id,
                    strategyVersion: $strategyVersion,
                    executionMode: $dataMode,
                    dataSource: $feed['data_source'],
                    timeframe: $timeframe,
                    candleTime: $latestCandleTime,
                    durationMs: $this->elapsedMs($startedAt),
                    decision: 'BUY',
                    rejectionCode: null,
                    reason: implode('; ', $signal['reasons']),
                    indicators: $indicatorPayload,
                    risk: $riskPayload,
                );

                if ($recordedPrediction !== null) {
                    $recordedPrediction->update(['was_executed' => true]);
                }

                return [
                    'status' => 'EXECUTED',
                    'action' => 'BUY',
                    'order_id' => $order->id,
                    'message' => sprintf('Automated BUY %d %s filled at ₹%.2f.', $qty, $instrument->symbol, (float) $order->executed_price),
                ];
            } catch (PaperOrderRejectedException $e) {
                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: $strategy,
                    instrument: $instrument,
                    orderId: $e->order?->id,
                    strategyVersion: $strategyVersion,
                    executionMode: $dataMode,
                    dataSource: $feed['data_source'],
                    timeframe: $timeframe,
                    candleTime: $latestCandleTime,
                    durationMs: $this->elapsedMs($startedAt),
                    decision: 'REJECTED',
                    rejectionCode: 'EXECUTION_REJECTED',
                    reason: $e->getMessage(),
                    indicators: $indicatorPayload,
                    risk: $riskPayload,
                );

                return [
                    'status' => 'REJECTED',
                    'action' => 'BUY',
                    'order_id' => $e->order?->id,
                    'message' => $e->getMessage(),
                    'rejection_code' => 'EXECUTION_REJECTED',
                ];
            }
        }

        if ($signal['action'] === 'SELL' && $openPosition !== null && ($openPosition->strategy_id === $strategy->id || $openPosition->strategy_id === null)) {
            if ($queueNextSessionOnPostClose && $latestCandleTime !== null) {
                $expiresAt = $this->calendarService->nextTradingSessionClose($clock);
                QueuedStrategySignal::query()->updateOrCreate(
                    [
                        'portfolio_id' => $portfolio->id,
                        'strategy_id' => $strategy->id,
                        'instrument_id' => $instrument->id,
                        'timeframe' => $timeframe,
                        'signal_candle_time' => $latestCandleTime->format('Y-m-d H:i:s'),
                    ],
                    [
                        'user_id' => $portfolio->user_id,
                        'action' => 'SELL',
                        'signal_close_price' => (float) ($feed['latest_price'] ?? $instrument->last_price ?? 0.0),
                        'stop_loss_price' => null,
                        'target_price' => null,
                        'data_source' => $feed['data_source'],
                        'execution_mode' => $dataMode,
                        'status' => 'QUEUED',
                        'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
                        'reason' => 'Post-close daily candle SELL queued for next-session exit: '.implode('; ', $signal['reasons']),
                    ]
                );

                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: $strategy,
                    instrument: $instrument,
                    orderId: null,
                    strategyVersion: $strategyVersion,
                    executionMode: $dataMode,
                    dataSource: $feed['data_source'],
                    timeframe: $timeframe,
                    candleTime: $latestCandleTime,
                    durationMs: $this->elapsedMs($startedAt),
                    decision: 'QUEUED_NEXT_SESSION',
                    rejectionCode: null,
                    reason: 'Daily SELL exit queued after close for next NSE open revalidation.',
                    indicators: $indicatorPayload,
                );

                return [
                    'status' => 'QUEUED',
                    'action' => 'SELL',
                    'order_id' => null,
                    'message' => sprintf('Post-close daily SELL exit on %s queued for next trading session open.', $instrument->symbol),
                ];
            }

            $idempotencyKey = sprintf('auto:%d:%d:%d:%s:%s:SELL', $portfolio->id, $strategy->id, $instrument->id, $timeframe, $candleKey);
            $replayOverride = $dataMode === 'HISTORICAL_REPLAY' && ($feed['latest_price'] ?? null) !== null && (float) $feed['latest_price'] > 0.0
                ? (float) $feed['latest_price']
                : null;

            // Release any pending SELL limit reservations before automatic strategy exit.
            $this->cancelPendingSellOrders($portfolio, $openPosition, 'Released prior to automated STRATEGY_EXIT.');

            try {
                $order = $this->engine->placeOrder($portfolio->fresh(), [
                    'instrument_id' => $instrument->id,
                    'strategy_id' => $strategy->id,
                    'side' => OrderSide::Sell->value,
                    'order_type' => OrderType::Market->value,
                    'trading_style' => $style->value,
                    'quantity' => $openPosition->quantity,
                    'idempotency_key' => $idempotencyKey,
                    'exit_reason' => 'STRATEGY_EXIT',
                    'notes' => 'Auto exit ('.$strategy->code.'): '.implode('; ', $signal['reasons']),
                ], $replayOverride);

                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: $strategy,
                    instrument: $instrument,
                    orderId: $order->id,
                    strategyVersion: $strategyVersion,
                    executionMode: $dataMode,
                    dataSource: $feed['data_source'],
                    timeframe: $timeframe,
                    candleTime: $latestCandleTime,
                    durationMs: $this->elapsedMs($startedAt),
                    decision: 'SELL',
                    rejectionCode: null,
                    reason: implode('; ', $signal['reasons']),
                    indicators: $indicatorPayload,
                );

                return [
                    'status' => 'EXECUTED',
                    'action' => 'SELL',
                    'order_id' => $order->id,
                    'message' => sprintf('Automated SELL %d %s filled at ₹%.2f.', $order->quantity, $instrument->symbol, (float) $order->executed_price),
                ];
            } catch (PaperOrderRejectedException $e) {
                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: $strategy,
                    instrument: $instrument,
                    orderId: $e->order?->id,
                    strategyVersion: $strategyVersion,
                    executionMode: $dataMode,
                    dataSource: $feed['data_source'],
                    timeframe: $timeframe,
                    candleTime: $latestCandleTime,
                    durationMs: $this->elapsedMs($startedAt),
                    decision: 'REJECTED',
                    rejectionCode: 'EXECUTION_REJECTED',
                    reason: $e->getMessage(),
                    indicators: $indicatorPayload,
                );

                return [
                    'status' => 'REJECTED',
                    'action' => 'SELL',
                    'order_id' => $e->order?->id,
                    'message' => $e->getMessage(),
                    'rejection_code' => 'EXECUTION_REJECTED',
                ];
            }
        }

        $rejectionCode = null;
        $decision = 'HOLD';
        $holdReason = implode('; ', $signal['reasons']);

        if ($signal['action'] === 'BUY' && $openPosition !== null) {
            $rejectionCode = 'POSITION_ALREADY_OPEN';
            $holdReason = sprintf(
                'BUY signal acknowledged for %s, but an open %s position (#%d qty %d) already exists; no duplicate entry placed. Signals: %s',
                $instrument->symbol,
                $style->value,
                $openPosition->id,
                (int) $openPosition->quantity,
                $holdReason
            );
        } elseif ($signal['action'] === 'SELL' && $openPosition !== null && $openPosition->strategy_id !== null && $openPosition->strategy_id !== $strategy->id) {
            $rejectionCode = 'STRATEGY_NOT_ELIGIBLE';
            $holdReason = sprintf(
                'SELL signal from %s skipped because open position #%d belongs to another strategy (#%d). Signals: %s',
                $strategy->code,
                $openPosition->id,
                $openPosition->strategy_id,
                $holdReason
            );
        }

        $this->logDecision(
            runUuid: $runUuid,
            portfolio: $portfolio,
            strategy: $strategy,
            instrument: $instrument,
            orderId: null,
            strategyVersion: $strategyVersion,
            executionMode: $dataMode,
            dataSource: $feed['data_source'],
            timeframe: $timeframe,
            candleTime: $latestCandleTime,
            durationMs: $this->elapsedMs($startedAt),
            decision: $decision,
            rejectionCode: $rejectionCode,
            reason: $holdReason,
            indicators: $indicatorPayload,
        );

        return [
            'status' => 'HOLD',
            'action' => $signal['action'],
            'order_id' => null,
            'message' => $holdReason,
            'rejection_code' => $rejectionCode,
        ];
    }

    /**
     * Monitor open positions for Stop-Loss / Target triggers and fill crossed OPEN limit orders.
     * Protective monitoring remains active even when new entries are paused or under emergency stop.
     *
     * @return array{stop_loss_exits: int, target_exits: int, limit_fills: int, stale_skipped: int}
     */
    public function monitorOpenPositionsAndLimitOrders(
        PaperPortfolio $portfolio,
        ?Carbon $asOf = null,
        ?string $runUuid = null,
        bool $protectionOnly = false,
    ): array {
        $stopLossExits = 0;
        $targetExits = 0;
        $limitFills = 0;
        $staleSkipped = 0;
        $runUuid ??= (string) Str::uuid();
        $portfolio->refresh();

        if (! $this->controlService->isEnvironmentRunnerEnabled() || ! $portfolio->is_paper_only) {
            return [
                'stop_loss_exits' => 0,
                'target_exits' => 0,
                'limit_fills' => 0,
                'stale_skipped' => 0,
            ];
        }

        $dataMode = strtoupper((string) ($portfolio->data_mode ?: 'DEMO'));
        $clock = $this->resolveSimulationClock($portfolio, $asOf);

        if ($dataMode === 'LIVE_MARKET_PAPER' && ! $this->calendarService->isMarketOpen($clock)) {
            return ['stop_loss_exits' => 0, 'target_exits' => 0, 'limit_fills' => 0, 'stale_skipped' => 0];
        }

        // 1. Check OPEN LIMIT orders (block filling OPEN BUY entries if paused/emergency stop is active).
        $blockNewEntries = $portfolio->emergency_stop_active
            || $portfolio->automation_paused
            || $this->controlService->isGlobalEmergencyStopped();

        $openOrders = $protectionOnly ? [] : PaperOrder::query()
            ->with('instrument')
            ->where('portfolio_id', $portfolio->id)
            ->where('status', OrderStatus::Open->value)
            ->where('order_type', OrderType::Limit->value)
            ->get();

        foreach ($openOrders as $order) {
            if ($order->side === OrderSide::Buy && $blockNewEntries) {
                continue;
            }

            if ($order->instrument === null) {
                continue;
            }

            $ltp = $this->resolveEligibleSpotOrReplayPrice($portfolio, $order->instrument, $clock);
            if ($ltp <= 0.0) {
                $staleSkipped++;

                continue;
            }

            $limit = (float) $order->limit_price;
            $crossed = ($order->side === OrderSide::Buy && $ltp <= $limit)
                || ($order->side === OrderSide::Sell && $ltp >= $limit);

            if (! $crossed) {
                continue;
            }

            try {
                $this->engine->fillOpenLimitOrder($order, $ltp);
                $limitFills++;
            } catch (InvalidArgumentException|PaperOrderRejectedException) {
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
            if ($position->instrument === null || $position->quantity <= 0) {
                continue;
            }

            $barCheck = $this->evaluatePositionExitOnLatestPriceOrReplayCandle($portfolio, $position, $clock);
            if ($barCheck['stale']) {
                $staleSkipped++;
                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: null,
                    instrument: $position->instrument,
                    orderId: null,
                    strategyVersion: null,
                    executionMode: 'MONITOR',
                    dataSource: $barCheck['data_source'],
                    timeframe: null,
                    candleTime: $barCheck['candle_time'],
                    durationMs: 0,
                    decision: 'NO_TRADE',
                    rejectionCode: 'STALE_MARKET_DATA',
                    reason: sprintf('Skipped monitor on %s: eligible price missing or stale.', $position->instrument->symbol),
                );

                continue;
            }

            if ($barCheck['exit_reason'] === null) {
                continue;
            }

            $exitReason = $barCheck['exit_reason'];
            $triggerPrice = (float) $barCheck['execution_price'];
            $idempotencyKey = sprintf('risk:%d:%s:%d:%d', $portfolio->id, $exitReason, $position->id, $position->quantity);

            $this->cancelPendingSellOrders(
                $portfolio,
                $position,
                sprintf('Released automatically prior to protective %s exit at ₹%.2f.', $exitReason, $triggerPrice)
            );

            $replayOverride = ($dataMode === 'HISTORICAL_REPLAY' && $triggerPrice > 0.0) ? $triggerPrice : null;

            try {
                $order = $this->engine->placeOrder($portfolio->fresh(), [
                    'instrument_id' => $position->instrument_id,
                    'strategy_id' => $position->strategy_id,
                    'side' => OrderSide::Sell->value,
                    'order_type' => OrderType::Market->value,
                    'trading_style' => $position->trading_style->value,
                    'quantity' => $position->quantity,
                    'idempotency_key' => $idempotencyKey,
                    'exit_reason' => $exitReason,
                    'notes' => sprintf('Auto protective %s trigger at ₹%.2f (%s policy).', $exitReason, $triggerPrice, $barCheck['policy']),
                ], $replayOverride);

                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: null,
                    instrument: $position->instrument,
                    orderId: $order->id,
                    strategyVersion: null,
                    executionMode: 'MONITOR',
                    dataSource: $barCheck['data_source'],
                    timeframe: null,
                    candleTime: $barCheck['candle_time'],
                    durationMs: 0,
                    decision: 'EXIT',
                    rejectionCode: null,
                    reason: sprintf('Protective %s exit executed at ₹%.2f.', $exitReason, (float) $order->executed_price),
                );

                if ($exitReason === 'STOP_LOSS') {
                    $stopLossExits++;
                } else {
                    $targetExits++;
                }
            } catch (PaperOrderRejectedException $e) {
                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: null,
                    instrument: $position->instrument,
                    orderId: $e->order?->id,
                    strategyVersion: null,
                    executionMode: 'MONITOR',
                    dataSource: $barCheck['data_source'],
                    timeframe: null,
                    candleTime: $barCheck['candle_time'],
                    durationMs: 0,
                    decision: 'REJECTED',
                    rejectionCode: 'EXECUTION_REJECTED',
                    reason: $e->getMessage(),
                );
            }
        }

        $existingJobMeta = Cache::get('paper-monitor:last:'.$portfolio->id);
        if (($existingJobMeta['status'] ?? null) !== 'RUNNING') {
            $finishedIso = Carbon::now()->utc()->toIso8601String();
            Cache::put('paper-monitor:last:'.$portfolio->id, [
                'run' => $runUuid,
                'started' => $finishedIso,
                'attempt' => 1,
                'queue_delay_seconds' => 0,
                'status' => 'COMPLETED',
                'finished' => $finishedIso,
            ], 86400);
        }

        return [
            'stop_loss_exits' => $stopLossExits,
            'target_exits' => $targetExits,
            'limit_fills' => $limitFills,
            'stale_skipped' => $staleSkipped,
        ];
    }

    /**
     * Automatically square off open INTRADAY positions during the configured square-off window
     * while preserving SWING positions and cancelling incompatible pending INTRADAY BUY entries.
     *
     * @return array{closed: int, unresolved: int, cancelled_entries: int}
     */
    public function squareOffIntradayPositions(
        PaperPortfolio $portfolio,
        ?Carbon $asOf = null,
        ?string $runUuid = null,
    ): array {
        if (! $this->controlService->isEnvironmentRunnerEnabled() || ! $portfolio->is_paper_only) {
            return ['closed' => 0, 'unresolved' => 0, 'cancelled_entries' => 0];
        }

        $clock = $this->resolveSimulationClock($portfolio, $asOf);
        if (! $this->calendarService->isIntradaySquareOffWindow($clock)) {
            return ['closed' => 0, 'unresolved' => 0, 'cancelled_entries' => 0];
        }

        $runUuid ??= (string) Str::uuid();
        $closed = 0;
        $unresolved = 0;
        $cancelledEntries = 0;
        $istDate = $this->calendarService->nowIst($clock)->format('Y-m-d');

        // 1. Cancel any incompatible OPEN INTRADAY BUY limit entries during square-off window.
        $openIntradayBuys = PaperOrder::query()
            ->where('portfolio_id', $portfolio->id)
            ->where('side', OrderSide::Buy->value)
            ->where('trading_style', TradingStyle::Intraday->value)
            ->where('status', OrderStatus::Open->value)
            ->get();

        foreach ($openIntradayBuys as $buyOrder) {
            try {
                $this->engine->cancelOrder($buyOrder, 'Cancelled during NSE INTRADAY square-off window.');
                $cancelledEntries++;
            } catch (InvalidArgumentException) {
                // Already filled/cancelled.
            }
        }

        // 2. Square off only INTRADAY positions; SWING positions remain untouched.
        $intradayPositions = PaperPosition::query()
            ->with('instrument')
            ->where('portfolio_id', $portfolio->id)
            ->where('status', PositionStatus::Open->value)
            ->where('trading_style', TradingStyle::Intraday->value)
            ->get();

        foreach ($intradayPositions as $position) {
            if ($position->instrument === null || $position->quantity <= 0) {
                continue;
            }

            $ltp = $this->resolveEligibleSpotOrReplayPrice($portfolio, $position->instrument, $clock);
            if ($ltp <= 0.0) {
                $unresolved++;
                $msg = sprintf(
                    'Unresolved INTRADAY position #%d (%s qty %d): valid price unavailable during square-off window.',
                    $position->id,
                    $position->instrument->symbol,
                    $position->quantity
                );

                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: null,
                    instrument: $position->instrument,
                    orderId: null,
                    strategyVersion: null,
                    executionMode: 'SQUARE_OFF',
                    dataSource: null,
                    timeframe: null,
                    candleTime: $clock,
                    durationMs: 0,
                    decision: 'REJECTED',
                    rejectionCode: 'STALE_MARKET_DATA',
                    reason: $msg,
                );

                LearningAlert::query()->create([
                    'user_id' => $portfolio->user_id,
                    'strategy_id' => $position->strategy_id,
                    'alert_type' => 'INTRADAY_SQUARE_OFF_UNRESOLVED',
                    'severity' => 'HIGH',
                    'title' => sprintf('Unresolved Intraday Position: %s', $position->instrument->symbol),
                    'message' => $msg,
                    'is_read' => false,
                ]);

                continue;
            }

            $this->cancelPendingSellOrders($portfolio, $position, 'Released automatically for INTRADAY_SQUARE_OFF.');

            $idempotencyKey = sprintf('sqoff:%d:%s:%d:%d', $portfolio->id, $istDate, $position->id, $position->quantity);

            $replayOverride = strtoupper((string) ($portfolio->data_mode ?: 'DEMO')) === 'HISTORICAL_REPLAY' && $ltp > 0.0
                ? $ltp
                : null;

            try {
                $order = $this->engine->placeOrder($portfolio->fresh(), [
                    'instrument_id' => $position->instrument_id,
                    'strategy_id' => $position->strategy_id,
                    'side' => OrderSide::Sell->value,
                    'order_type' => OrderType::Market->value,
                    'trading_style' => TradingStyle::Intraday->value,
                    'quantity' => $position->quantity,
                    'idempotency_key' => $idempotencyKey,
                    'exit_reason' => 'INTRADAY_SQUARE_OFF',
                    'notes' => sprintf('Automatic NSE intraday square-off at %s IST.', $this->calendarService->nowIst($clock)->format('H:i')),
                ], $replayOverride);

                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: null,
                    instrument: $position->instrument,
                    orderId: $order->id,
                    strategyVersion: null,
                    executionMode: 'SQUARE_OFF',
                    dataSource: $portfolio->data_mode === 'HISTORICAL_REPLAY' ? 'historical_replay_store' : 'demo_simulated',
                    timeframe: null,
                    candleTime: $clock,
                    durationMs: 0,
                    decision: 'EXIT',
                    rejectionCode: null,
                    reason: sprintf('Intraday square-off filled at ₹%.2f.', (float) $order->executed_price),
                );

                $closed++;
            } catch (PaperOrderRejectedException $e) {
                $unresolved++;
                $this->logDecision(
                    runUuid: $runUuid,
                    portfolio: $portfolio,
                    strategy: null,
                    instrument: $position->instrument,
                    orderId: $e->order?->id,
                    strategyVersion: null,
                    executionMode: 'SQUARE_OFF',
                    dataSource: null,
                    timeframe: null,
                    candleTime: $clock,
                    durationMs: 0,
                    decision: 'REJECTED',
                    rejectionCode: 'EXECUTION_REJECTED',
                    reason: $e->getMessage(),
                );
            }
        }

        return [
            'closed' => $closed,
            'unresolved' => $unresolved,
            'cancelled_entries' => $cancelledEntries,
        ];
    }

    /**
     * Evaluate a portfolio across all eligible active strategies & watchlist instruments.
     *
     * @return array{evaluated: int, executed: int, rejected: int, hold: int, monitor: array<string, int>, square_off: array<string, int>}
     */
    public function scanPortfolio(
        PaperPortfolio $portfolio,
        string $timeframe = '15m',
        bool $enforceScheduleGates = true,
        ?Carbon $asOf = null,
        ?string $runUuid = null,
    ): array {
        $runUuid ??= (string) Str::uuid();
        if (! $this->controlService->isEnvironmentRunnerEnabled() || ! $portfolio->is_paper_only) {
            return [
                'blocked' => true,
                'rejection_code' => ! $this->controlService->isPaperOnlyRuntimeValid() || ! $portfolio->is_paper_only
                    ? 'STRATEGY_NOT_ELIGIBLE'
                    : 'RUNNER_DISABLED',
                'message' => ! $portfolio->is_paper_only
                    ? 'Real trading is disabled; only paper portfolios are supported.'
                    : $this->controlService->environmentRunnerBlockedReason(),
                'evaluated' => 0,
                'executed' => 0,
                'rejected' => 0,
                'hold' => 0,
                'monitor' => [
                    'stop_loss_exits' => 0,
                    'target_exits' => 0,
                    'limit_fills' => 0,
                    'stale_skipped' => 0,
                ],
                'queued' => [
                    'executed' => 0,
                    'expired' => 0,
                    'rejected' => 0,
                ],
                'square_off' => [
                    'closed' => 0,
                    'unresolved' => 0,
                    'cancelled_entries' => 0,
                ],
            ];
        }

        $clock = $this->resolveSimulationClock($portfolio, $asOf);

        $monitorStats = $this->monitorOpenPositionsAndLimitOrders($portfolio, $clock, $runUuid);
        $queuedStats = $this->processQueuedNextSessionSignals($portfolio->fresh(), $clock, $runUuid);
        $squareOffStats = $this->squareOffIntradayPositions($portfolio->fresh(), $clock, $runUuid);

        $portfolio = $portfolio->fresh();
        $dataMode = strtoupper((string) ($portfolio->data_mode ?: 'DEMO'));

        if ($this->controlService->isGlobalEmergencyStopped() || $portfolio->emergency_stop_active) {
            $reason = $portfolio->emergency_stop_reason ?: 'Emergency stop is active; new automated scans/entries are blocked.';

            return [
                'blocked' => true,
                'rejection_code' => 'EMERGENCY_STOP',
                'message' => $reason,
                'evaluated' => 0,
                'executed' => 0,
                'rejected' => 0,
                'hold' => 0,
                'monitor' => $monitorStats,
                'queued' => $queuedStats,
                'square_off' => $squareOffStats,
            ];
        }

        if ($enforceScheduleGates) {
            if (! $portfolio->automation_enabled) {
                $reason = 'Portfolio autonomous runner is currently disabled.';
                $this->recordConsolidatedPortfolioSkip($portfolio, $timeframe, 'SKIPPED', 'PAUSED', $reason, $runUuid);

                return [
                    'skipped' => true,
                    'rejection_code' => 'PAUSED',
                    'message' => $reason,
                    'evaluated' => 0,
                    'executed' => 0,
                    'rejected' => 0,
                    'hold' => 0,
                    'monitor' => $monitorStats,
                    'queued' => $queuedStats,
                    'square_off' => $squareOffStats,
                ];
            }

            $session = $this->calendarService->sessionDetails($clock);
            $allowDailyPostCloseQueue = ($session['is_session_available'] ?? true)
                && $timeframe === '1d'
                && $this->calendarService->isDailySessionCompleted($clock);

            if (! ($session['is_open'] ?? false) && ! $allowDailyPostCloseQueue) {
                $this->recordConsolidatedSessionSkip($portfolio, $timeframe, $session, $runUuid, $clock);

                return [
                    'skipped' => true,
                    'skipped_reason' => 'MARKET_CLOSED',
                    'session_status' => $session['status'],
                    'next_open_at' => $session['next_open_at'],
                    'rejection_code' => $session['status'],
                    'message' => $session['reason'],
                    'evaluated' => 0,
                    'executed' => 0,
                    'rejected' => 0,
                    'hold' => 0,
                    'monitor' => $monitorStats,
                    'queued' => $queuedStats,
                    'square_off' => $squareOffStats,
                ];
            }
        }

        if ($dataMode === 'LIVE_MARKET_PAPER') {
            $portfolio->loadMissing('user');
            if (! $this->accessService->isAuthorizedOwner($portfolio->user)) {
                $reason = $this->accessService->denialReason();
                $this->controlService->autoPausePortfolio($portfolio, $reason, 'DATA_ENTITLEMENT_REQUIRED');
                $this->recordConsolidatedPortfolioSkip($portfolio, $timeframe, 'NO_TRADE', 'DATA_ENTITLEMENT_REQUIRED', $reason, $runUuid);

                return [
                    'blocked' => true,
                    'rejection_code' => 'DATA_ENTITLEMENT_REQUIRED',
                    'message' => $reason,
                    'evaluated' => 0,
                    'executed' => 0,
                    'rejected' => 0,
                    'hold' => 0,
                    'monitor' => $monitorStats,
                    'queued' => $queuedStats,
                    'square_off' => $squareOffStats,
                ];
            }

            $health = $this->healthService->getHealthSnapshot();
            if (! ($health['is_usable'] ?? false)) {
                $reason = sprintf('Market data provider unavailable (%s); new LIVE_MARKET_PAPER entries auto-paused.', (string) ($health['connection_status'] ?? 'NOT_CONNECTED'));
                $this->controlService->autoPausePortfolio($portfolio, $reason, 'PROVIDER_DISCONNECTED');
                $this->recordConsolidatedPortfolioSkip($portfolio, $timeframe, 'NO_TRADE', 'PROVIDER_DISCONNECTED', $reason, $runUuid, $health['provider_code'] ?? null);

                return [
                    'blocked' => true,
                    'rejection_code' => 'PROVIDER_DISCONNECTED',
                    'message' => $reason,
                    'evaluated' => 0,
                    'executed' => 0,
                    'rejected' => 0,
                    'hold' => 0,
                    'monitor' => $monitorStats,
                    'queued' => $queuedStats,
                    'square_off' => $squareOffStats,
                ];
            }
        }

        $strategies = TradingStrategy::query()
            ->where('status', 'ACTIVE')
            ->where('is_experimental', false)
            ->orderBy('id')
            ->get();

        $userSettings = UserStrategySetting::query()
            ->where('user_id', $portfolio->user_id)
            ->get()
            ->keyBy('strategy_id');

        $enabledStrategies = $strategies->filter(function (TradingStrategy $strategy) use ($userSettings): bool {
            $setting = $userSettings->get($strategy->id);

            return $setting !== null ? (bool) $setting->is_auto_enabled : (bool) $strategy->is_auto_enabled;
        });

        if ($enabledStrategies->isEmpty()) {
            return [
                'evaluated' => 0,
                'executed' => 0,
                'rejected' => 0,
                'hold' => 0,
                'monitor' => $monitorStats,
                'queued' => $queuedStats,
                'square_off' => $squareOffStats,
            ];
        }

        $instruments = Instrument::query()->active()->watchlist()->orderBy('id')->get();
        $evaluated = 0;
        $executed = 0;
        $rejected = 0;
        $hold = 0;
        $useSelector = (bool) config('trading.learning.predictive.strategy_selection_enabled', true);

        if ($useSelector) {
            foreach ($instruments as $instrument) {
                $res = $this->evaluateInstrumentWithSelector(
                    portfolio: $portfolio->fresh(),
                    instrument: $instrument,
                    timeframe: $timeframe,
                    enforceScheduleGates: $enforceScheduleGates,
                    asOf: $clock,
                    runUuid: $runUuid,
                );
                $evaluated++;

                if ($res['status'] === 'EXECUTED') {
                    $executed++;
                } elseif (in_array($res['status'], ['REJECTED', 'SKIPPED', 'BLOCKED', 'ERROR'], true)) {
                    $rejected++;
                } else {
                    $hold++;
                }
            }
        } else {
            foreach ($enabledStrategies as $strategy) {
                foreach ($instruments as $instrument) {
                    $res = $this->evaluateAndExecute(
                        portfolio: $portfolio->fresh(),
                        strategy: $strategy,
                        instrument: $instrument,
                        timeframe: $timeframe,
                        enforceScheduleGates: $enforceScheduleGates,
                        asOf: $clock,
                        runUuid: $runUuid,
                    );
                    $evaluated++;

                    if ($res['status'] === 'EXECUTED') {
                        $executed++;
                    } elseif (in_array($res['status'], ['REJECTED', 'SKIPPED', 'BLOCKED', 'ERROR'], true)) {
                        $rejected++;
                    } else {
                        $hold++;
                    }
                }
            }
        }

        return [
            'evaluated' => $evaluated,
            'executed' => $executed,
            'rejected' => $rejected,
            'hold' => $hold,
            'monitor' => $monitorStats,
            'queued' => $queuedStats,
            'square_off' => $squareOffStats,
        ];
    }

    /**
     * Evaluate an instrument cohesively across all enabled strategies via StrategySelectorService,
     * persisting a single strategy-agnostic prediction + market intelligence snapshot, handling
     * any open-position strategy exits, and executing at most one ranked BUY candidate per candle.
     *
     * @return array{status: string, action: string, order_id: ?int, message: string, rejection_code?: ?string, selection?: array<string, mixed>}
     */
    public function evaluateInstrumentWithSelector(
        PaperPortfolio $portfolio,
        Instrument $instrument,
        string $timeframe = '15m',
        bool $enforceScheduleGates = false,
        ?Carbon $asOf = null,
        ?string $runUuid = null,
    ): array {
        $startedAt = microtime(true);
        $runUuid ??= (string) Str::uuid();
        $portfolio->refresh();
        $dataMode = strtoupper((string) ($portfolio->data_mode ?: 'DEMO'));
        $clock = $this->resolveSimulationClock($portfolio, $asOf);

        if (! $this->controlService->isPaperOnlyRuntimeValid() || ! $portfolio->is_paper_only || ! $this->controlService->isEnvironmentRunnerEnabled()) {
            return [
                'status' => 'BLOCKED',
                'action' => 'HOLD',
                'order_id' => null,
                'message' => 'Paper runner or runtime safety check blocked execution.',
                'rejection_code' => 'RUNNER_DISABLED',
            ];
        }

        if ($this->controlService->isGlobalEmergencyStopped() || $portfolio->emergency_stop_active) {
            return [
                'status' => 'BLOCKED',
                'action' => 'HOLD',
                'order_id' => null,
                'message' => $portfolio->emergency_stop_reason ?: 'Emergency stop is active.',
                'rejection_code' => 'EMERGENCY_STOP',
            ];
        }

        if ($enforceScheduleGates && ! $portfolio->automation_enabled) {
            return [
                'status' => 'SKIPPED',
                'action' => 'HOLD',
                'order_id' => null,
                'message' => 'Portfolio automation disabled.',
                'rejection_code' => 'PAUSED',
            ];
        }

        // First allow any existing open position's owning strategy (or active exit-capable strategy) to execute SELL exits.
        $openPos = PaperPosition::query()
            ->where('portfolio_id', $portfolio->id)
            ->where('instrument_id', $instrument->id)
            ->where('status', PositionStatus::Open->value)
            ->first();

        if ($openPos !== null) {
            $ownerStrategyId = PaperOrder::query()
                ->where('portfolio_id', $portfolio->id)
                ->where('instrument_id', $instrument->id)
                ->where('side', OrderSide::Buy->value)
                ->where('status', OrderStatus::Filled->value)
                ->whereNotNull('strategy_id')
                ->latest('id')
                ->value('strategy_id');

            $exitStrategy = $ownerStrategyId !== null
                ? TradingStrategy::query()->whereKey($ownerStrategyId)->where('status', 'ACTIVE')->first()
                : null;

            if ($exitStrategy !== null) {
                return $this->evaluateAndExecute(
                    portfolio: $portfolio,
                    strategy: $exitStrategy,
                    instrument: $instrument,
                    timeframe: $timeframe,
                    enforceScheduleGates: $enforceScheduleGates,
                    asOf: $asOf,
                    runUuid: $runUuid,
                );
            }
        }

        $feed = $this->marketDataService->fetchEligibleFeedForPortfolio(
            portfolio: $portfolio,
            instrument: $instrument,
            timeframe: $timeframe,
            minBars: 20,
            asOf: $clock,
            validateStaleness: $enforceScheduleGates,
        );

        if (! ($feed['ok'] ?? false)) {
            return [
                'status' => 'SKIPPED',
                'action' => 'HOLD',
                'order_id' => null,
                'message' => (string) ($feed['reason'] ?? 'Insufficient market feed.'),
                'rejection_code' => $feed['rejection_code'] ?? 'INSUFFICIENT_DATA',
            ];
        }

        $candles = $feed['candles'];
        $latestCandleTime = $feed['latest_candle_time'];

        // Persist MarketIntelligenceSnapshot idempotently once per candle when data is eligible.
        if ($latestCandleTime !== null && count($candles) >= 21) {
            $snapshotExists = MarketIntelligenceSnapshot::query()
                ->where('instrument_id', $instrument->id)
                ->where('timeframe', $timeframe)
                ->where('data_mode', $dataMode)
                ->where('candle_time', $latestCandleTime->format('Y-m-d H:i:s'))
                ->exists();
            if (! $snapshotExists) {
                try {
                    app(MarketIntelligenceService::class)->persistSnapshot($instrument, $timeframe, $portfolio->user, $portfolio);
                } catch (Throwable) {
                    // Telemetry snapshot failure must never abort trading scan.
                }
            }
        }

        $predictiveShadowMode = (bool) config('trading.learning.predictive.shadow_mode', true);
        $baselineForecast = null;
        if ((bool) config('trading.learning.predictive.enabled', true)) {
            $predSvc = app(MarketPredictionService::class);
            $baselineForecast = $predSvc->predictForInstrument(
                instrument: $instrument,
                timeframe: $timeframe,
                portfolio: $portfolio,
                strategy: null,
                candlesOverride: $candles,
                horizonCode: $timeframe === '1d' ? '1d' : '15m',
                asOf: $clock,
            );
            $predSvc->recordPrediction(
                forecast: $baselineForecast,
                instrument: $instrument,
                portfolio: $portfolio,
                strategy: null,
                wasExecuted: false,
                shadowModeOverride: $predictiveShadowMode,
                predictedAt: $clock?->copy()->utc(),
            );
        }

        $selection = app(StrategySelectorService::class)->selectBestStrategy(
            portfolio: $portfolio,
            instrument: $instrument,
            timeframe: $timeframe,
            candles: $candles,
            asOf: $clock,
            enforcePredictiveFilter: ! $predictiveShadowMode,
        );

        $selectedStrategyId = $selection['selected_strategy_id'] ?? null;
        if ($selection['decision'] === 'BUY' && $selectedStrategyId !== null) {
            $chosen = TradingStrategy::query()->find($selectedStrategyId);
            if ($chosen !== null) {
                $execResult = $this->evaluateAndExecute(
                    portfolio: $portfolio,
                    strategy: $chosen,
                    instrument: $instrument,
                    timeframe: $timeframe,
                    enforceScheduleGates: $enforceScheduleGates,
                    asOf: $asOf,
                    runUuid: $runUuid,
                );
                $execResult['selection'] = $selection;

                return $execResult;
            }
        }

        $anchorStrategy = TradingStrategy::query()
            ->where('status', 'ACTIVE')
            ->where('is_experimental', false)
            ->orderBy('id')
            ->first();

        if ($anchorStrategy !== null) {
            $this->logDecision(
                runUuid: $runUuid,
                portfolio: $portfolio,
                strategy: $anchorStrategy,
                instrument: $instrument,
                orderId: null,
                strategyVersion: $this->resolveStrategyVersionLabel($anchorStrategy),
                executionMode: $dataMode,
                dataSource: $feed['data_source'] ?? $this->resolveEffectiveDataSource($portfolio, $instrument),
                timeframe: $timeframe,
                candleTime: $latestCandleTime,
                durationMs: $this->elapsedMs($startedAt),
                decision: 'HOLD',
                rejectionCode: 'NO_QUALIFYING_STRATEGY',
                reason: (string) ($selection['reason'] ?? 'StrategySelector recommended HOLD.'),
                indicators: [
                    'predictive_shadow_mode' => $predictiveShadowMode,
                    'predictive_forecast' => $baselineForecast,
                    'strategy_selection' => $selection,
                ],
            );
        }

        return [
            'status' => 'HOLD',
            'action' => 'HOLD',
            'order_id' => null,
            'message' => (string) ($selection['reason'] ?? 'StrategySelector recommended HOLD.'),
            'rejection_code' => 'NO_QUALIFYING_STRATEGY',
            'selection' => $selection,
        ];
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

    /**
     * Expire stale post-close daily signals and execute valid queued next-session signals
     * once the NSE session opens and fresh market price + risk checks succeed.
     *
     * @return array{executed: int, expired: int, rejected: int}
     */
    public function processQueuedNextSessionSignals(
        PaperPortfolio $portfolio,
        ?Carbon $asOf = null,
        ?string $runUuid = null,
    ): array {
        if (! $this->controlService->isEnvironmentRunnerEnabled() || ! $portfolio->is_paper_only) {
            return ['executed' => 0, 'expired' => 0, 'rejected' => 0];
        }

        $clock = $this->resolveSimulationClock($portfolio, $asOf);
        $istNow = $this->calendarService->nowIst($clock);
        $runUuid ??= (string) Str::uuid();

        $expired = QueuedStrategySignal::query()
            ->where('portfolio_id', $portfolio->id)
            ->where('status', 'QUEUED')
            ->where('expires_at', '<=', $istNow->format('Y-m-d H:i:s'))
            ->update([
                'status' => 'EXPIRED',
                'reason' => 'Next-session signal expired unexecuted at session close.',
            ]);

        $session = $this->calendarService->sessionDetails($istNow);
        if (
            ! $session['is_open']
            || $portfolio->emergency_stop_active
            || $portfolio->automation_paused
            || ! $portfolio->automation_enabled
            || $this->controlService->isGlobalEmergencyStopped()
        ) {
            return ['executed' => 0, 'expired' => $expired, 'rejected' => 0];
        }

        $queued = QueuedStrategySignal::query()
            ->with(['strategy', 'instrument'])
            ->where('portfolio_id', $portfolio->id)
            ->where('status', 'QUEUED')
            ->orderBy('id')
            ->get();

        $userSettings = UserStrategySetting::query()
            ->where('user_id', $portfolio->user_id)
            ->get()
            ->keyBy('strategy_id');

        $executed = 0;
        $rejected = 0;

        foreach ($queued as $sig) {
            if ($sig->strategy === null || $sig->instrument === null || $sig->strategy->status !== 'ACTIVE' || $sig->strategy->is_experimental) {
                $sig->update(['status' => 'REJECTED', 'reason' => 'Strategy no longer active/eligible at session open.']);
                $rejected++;

                continue;
            }

            $setting = $userSettings->get($sig->strategy_id);
            $isAutoEnabledForUser = $setting !== null
                ? (bool) $setting->is_auto_enabled
                : (bool) $sig->strategy->is_auto_enabled;

            if (! $isAutoEnabledForUser) {
                $sig->update(['status' => 'REJECTED', 'reason' => 'Strategy automation disabled in user strategy settings before session open.']);
                $rejected++;

                continue;
            }

            if ($setting !== null && is_array($setting->allowed_timeframes) && $setting->allowed_timeframes !== [] && ! in_array($sig->timeframe, $setting->allowed_timeframes, true)) {
                $sig->update(['status' => 'REJECTED', 'reason' => sprintf('Timeframe %s excluded by user strategy settings.', $sig->timeframe)]);
                $rejected++;

                continue;
            }

            if ($setting !== null && is_array($setting->allowed_instrument_ids) && $setting->allowed_instrument_ids !== []) {
                $allowedIds = array_map('intval', $setting->allowed_instrument_ids);
                if (! in_array((int) $sig->instrument_id, $allowedIds, true)) {
                    $sig->update(['status' => 'REJECTED', 'reason' => sprintf('Instrument %s excluded by user strategy watchlist scope.', $sig->instrument->symbol)]);
                    $rejected++;

                    continue;
                }
            }

            $effectiveStyle = $this->resolveEffectiveTradingStyle($sig->strategy, $setting);
            $isReplayMode = strtoupper((string) ($portfolio->data_mode ?: 'DEMO')) === 'HISTORICAL_REPLAY';
            if ($sig->action === 'BUY' && preg_match('/^\[(paper-exp-\d+)\]/', (string) $sig->reason, $version)) {
                $current = app(\App\Services\Learning\PaperLearningService::class)
                    ->selection($portfolio, $sig->strategy, $sig->instrument, $sig->timeframe);
                if (($current['version'] ?? null) !== $version[1]) {
                    $sig->update(['status' => 'REJECTED', 'reason' => 'Paper learning rule no longer eligible at open.']);
                    $rejected++;

                    continue;
                }
            }
            $marketPrice = $this->resolveEligibleSpotOrReplayPrice($portfolio, $sig->instrument, $clock);
            if ($marketPrice <= 0.0) {
                continue;
            }
            $replayOverride = $isReplayMode ? $marketPrice : null;

            if ($sig->action === 'BUY') {
                $sl = (float) ($sig->stop_loss_price ?? 0.0);
                if ($sl <= 0.0 || $sl >= $marketPrice) {
                    $sig->update(['status' => 'REJECTED', 'reason' => sprintf('Gap or open price ₹%.2f invalidated stop-loss ₹%.2f.', $marketPrice, $sl)]);
                    $rejected++;

                    continue;
                }

                $qty = $this->riskService->calculateSafeOrderQuantity(
                    portfolio: $portfolio->fresh(),
                    instrument: $sig->instrument,
                    style: $effectiveStyle,
                    orderType: OrderType::Market,
                    referencePrice: $marketPrice,
                    stopLossPrice: $sl,
                );
                if ($qty < 1) {
                    $sig->update(['status' => 'REJECTED', 'reason' => 'Revalidated open risk/capital sizing yielded quantity 0.']);
                    $rejected++;

                    continue;
                }

                try {
                    $order = $this->engine->placeOrder($portfolio->fresh(), [
                        'instrument_id' => $sig->instrument_id,
                        'strategy_id' => $sig->strategy_id,
                        'side' => OrderSide::Buy->value,
                        'order_type' => OrderType::Market->value,
                        'trading_style' => $effectiveStyle->value,
                        'quantity' => $qty,
                        'stop_loss_price' => $sl,
                        'target_price' => $sig->target_price,
                        'idempotency_key' => sprintf('qsig:%d:BUY', $sig->id),
                        'notes' => 'Next-session execution of queued daily BUY signal #'.$sig->id,
                    ], $replayOverride);
                    $sig->update(['status' => 'EXECUTED', 'order_id' => $order->id]);
                    $executed++;
                } catch (PaperOrderRejectedException $e) {
                    $sig->update(['status' => 'REJECTED', 'reason' => $e->getMessage()]);
                    $rejected++;
                }
            } elseif ($sig->action === 'SELL') {
                $openPos = PaperPosition::query()
                    ->where('portfolio_id', $portfolio->id)
                    ->where('instrument_id', $sig->instrument_id)
                    ->where('trading_style', $effectiveStyle->value)
                    ->where('status', PositionStatus::Open->value)
                    ->first();

                if ($openPos === null) {
                    $sig->update(['status' => 'CANCELLED', 'reason' => 'Position already closed before next session open.']);

                    continue;
                }

                $this->cancelPendingSellOrders($portfolio, $openPos, 'Released prior to queued next-session STRATEGY_EXIT.');

                try {
                    $order = $this->engine->placeOrder($portfolio->fresh(), [
                        'instrument_id' => $sig->instrument_id,
                        'strategy_id' => $sig->strategy_id,
                        'side' => OrderSide::Sell->value,
                        'order_type' => OrderType::Market->value,
                        'trading_style' => $effectiveStyle->value,
                        'quantity' => $openPos->quantity,
                        'idempotency_key' => sprintf('qsig:%d:SELL', $sig->id),
                        'exit_reason' => 'STRATEGY_EXIT',
                        'notes' => 'Next-session execution of queued daily SELL signal #'.$sig->id,
                    ], $replayOverride);
                    $sig->update(['status' => 'EXECUTED', 'order_id' => $order->id]);
                    $executed++;
                } catch (PaperOrderRejectedException $e) {
                    $sig->update(['status' => 'REJECTED', 'reason' => $e->getMessage()]);
                    $rejected++;
                }
            }
        }

        return ['executed' => $executed, 'expired' => $expired, 'rejected' => $rejected];
    }

    private function resolveSimulationClock(PaperPortfolio $portfolio, ?Carbon $asOf = null): ?Carbon
    {
        $tz = $this->calendarService->timezone();

        if ($asOf !== null) {
            return $asOf->copy()->timezone($tz);
        }

        if ($portfolio->data_mode === 'HISTORICAL_REPLAY' && $portfolio->replay_cursor_at !== null) {
            return Carbon::createFromFormat('Y-m-d H:i:s', $portfolio->replay_cursor_at->format('Y-m-d H:i:s'), $tz);
        }

        return null;
    }

    private function resolveEffectiveTradingStyle(TradingStrategy $strategy, ?UserStrategySetting $setting): TradingStyle
    {
        if ($setting !== null && is_string($setting->preferred_trading_style)) {
            $requested = TradingStyle::tryFrom($setting->preferred_trading_style);
            if ($requested !== null) {
                return $requested;
            }
        }

        return $strategy->trading_style;
    }

    private function resolveStrategyVersionLabel(TradingStrategy $strategy): ?string
    {
        return ModelVersion::query()
            ->where('strategy_id', $strategy->id)
            ->where('is_promoted', true)
            ->latest('id')
            ->value('version');
    }

    private function resolveEligibleSpotOrReplayPrice(PaperPortfolio $portfolio, Instrument $instrument, ?Carbon $clock): float
    {
        if ($portfolio->data_mode === 'HISTORICAL_REPLAY' && $clock !== null) {
            $query = MarketCandle::query()
                ->where('instrument_id', $instrument->id)
                ->where('candle_time', '<=', $clock->format('Y-m-d H:i:s'));

            if (! $instrument->is_demo_data) {
                $query->where('is_demo', false);
            }

            $bar = $query->orderByDesc('candle_time')->first();

            return $bar !== null && (float) $bar->close > 0.0 ? (float) $bar->close : 0.0;
        }

        return $this->portfolioService->resolveMarketPrice($instrument, $portfolio->user_id, $portfolio);
    }

    /**
     * Evaluate Stop-Loss or Target triggers using conservative worst-case candle policy in replay mode
     * (SL executes before Target if both are breached in the same historical bar, using gap-down open price if gapped).
     *
     * @return array{stale: bool, exit_reason: ?string, execution_price: ?float, policy: string, data_source: ?string, candle_time: ?Carbon}
     */
    private function evaluatePositionExitOnLatestPriceOrReplayCandle(
        PaperPortfolio $portfolio,
        PaperPosition $position,
        ?Carbon $clock,
    ): array {
        $tz = $this->calendarService->timezone();
        if ($portfolio->data_mode === 'HISTORICAL_REPLAY' && $clock !== null) {
            $query = MarketCandle::query()
                ->where('instrument_id', $position->instrument_id)
                ->where('candle_time', '<=', $clock->format('Y-m-d H:i:s'));

            if (! $position->instrument->is_demo_data) {
                $query->where('is_demo', false);
            }

            $bar = $query->orderByDesc('candle_time')->first();
            if ($bar === null || (float) $bar->close <= 0.0) {
                return [
                    'stale' => true,
                    'exit_reason' => null,
                    'execution_price' => null,
                    'policy' => 'REPLAY_MISSING_BAR',
                    'data_source' => null,
                    'candle_time' => null,
                ];
            }

            $sl = (float) $position->stop_loss_price;
            $tp = $position->target_price !== null ? (float) $position->target_price : null;
            $barOpen = (float) $bar->open;
            $barLow = (float) $bar->low;
            $barHigh = (float) $bar->high;

            $hitSl = $sl > 0.0 && $barLow <= $sl;
            $hitTp = $tp !== null && $barHigh >= $tp;

            // Conservative policy: if both SL and TP hit in same candle, SL resolves first; gap below SL executes at bar open.
            if ($hitSl) {
                return [
                    'stale' => false,
                    'exit_reason' => 'STOP_LOSS',
                    'execution_price' => $barOpen < $sl ? $barOpen : $sl,
                    'policy' => 'CONSERVATIVE_SL_FIRST_GAP_AWARE',
                    'data_source' => (string) $bar->source,
                    'candle_time' => Carbon::parse($bar->candle_time->format('Y-m-d H:i:s'), $tz),
                ];
            }

            if ($hitTp) {
                return [
                    'stale' => false,
                    'exit_reason' => 'TARGET',
                    'execution_price' => $tp,
                    'policy' => 'TARGET_FILLED',
                    'data_source' => (string) $bar->source,
                    'candle_time' => Carbon::parse($bar->candle_time->format('Y-m-d H:i:s'), $tz),
                ];
            }

            return [
                'stale' => false,
                'exit_reason' => null,
                'execution_price' => (float) $bar->close,
                'policy' => 'HOLD_WITHIN_BANDS',
                'data_source' => (string) $bar->source,
                'candle_time' => Carbon::parse($bar->candle_time->format('Y-m-d H:i:s'), $tz),
            ];
        }

        $ltp = $portfolio->data_mode === 'LIVE_MARKET_PAPER'
            ? app(PositionMonitoringStateService::class)->observe($portfolio, $position)
            : $this->portfolioService->resolveMarketPrice($position->instrument, $portfolio->user_id, $portfolio);

        if ($ltp <= 0.0) {
            return [
                'stale' => true,
                'exit_reason' => null,
                'execution_price' => null,
                'policy' => 'SPOT_PRICE_MISSING',
                'data_source' => null,
                'candle_time' => null,
            ];
        }

        $sl = (float) $position->stop_loss_price;
        $tp = $position->target_price !== null ? (float) $position->target_price : null;

        $spotSource = $this->resolveEffectiveDataSource($portfolio, $position->instrument);

        if ($sl > 0.0 && $ltp <= $sl) {
            return [
                'stale' => false,
                'exit_reason' => 'STOP_LOSS',
                'execution_price' => $ltp,
                'policy' => 'SPOT_LTP_TRIGGER',
                'data_source' => $spotSource,
                'candle_time' => $clock,
            ];
        }

        if ($tp !== null && $ltp >= $tp) {
            return [
                'stale' => false,
                'exit_reason' => 'TARGET',
                'execution_price' => $ltp,
                'policy' => 'SPOT_LTP_TRIGGER',
                'data_source' => $spotSource,
                'candle_time' => $clock,
            ];
        }

        return [
            'stale' => false,
            'exit_reason' => null,
            'execution_price' => $ltp,
            'policy' => 'SPOT_HOLD',
            'data_source' => $spotSource,
            'candle_time' => $clock,
        ];
    }

    private function cancelPendingSellOrders(PaperPortfolio $portfolio, PaperPosition $position, string $reason): void
    {
        $conflictingSellOrders = PaperOrder::query()
            ->where('portfolio_id', $portfolio->id)
            ->where('instrument_id', $position->instrument_id)
            ->where('trading_style', $position->trading_style->value)
            ->where('side', OrderSide::Sell->value)
            ->where('status', OrderStatus::Open->value)
            ->get();

        foreach ($conflictingSellOrders as $pendingSell) {
            try {
                $this->engine->cancelOrder($pendingSell, $reason);
            } catch (InvalidArgumentException) {
                // Already filled or cancelled concurrently.
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $indicators
     * @param  array<string, mixed>|null  $risk
     */
    private function logDecision(
        string $runUuid,
        PaperPortfolio $portfolio,
        ?TradingStrategy $strategy,
        ?Instrument $instrument,
        ?int $orderId,
        ?string $strategyVersion,
        string $executionMode,
        ?string $dataSource,
        ?string $timeframe,
        ?Carbon $candleTime,
        int $durationMs,
        string $decision,
        ?string $rejectionCode,
        ?string $reason = null,
        ?string $errorMessage = null,
        ?array $indicators = null,
        ?array $risk = null,
    ): void {
        AutomationLog::query()->create([
            'run_uuid' => $runUuid,
            'portfolio_id' => $portfolio->id,
            'user_id' => $portfolio->user_id,
            'strategy_id' => $strategy?->id,
            'instrument_id' => $instrument?->id,
            'order_id' => $orderId,
            'strategy_version' => $strategyVersion,
            'execution_mode' => $executionMode,
            'data_source' => $dataSource,
            'timeframe' => $timeframe,
            'candle_time' => $candleTime,
            'duration_ms' => max(0, $durationMs),
            'decision' => $decision,
            'rejection_code' => $rejectionCode,
            'reason' => $reason,
            'error_message' => $errorMessage,
            'indicators_json' => $indicators,
            'risk_json' => $risk,
        ]);
    }

    /**
     * Record a single consolidated, deduplicated market-session skip log per portfolio, data mode,
     * timeframe, and exchange session window instead of spamming symbol-wise MARKET_CLOSED entries.
     *
     * @param  array<string, mixed>  $session
     */
    public function recordConsolidatedSessionSkip(
        PaperPortfolio $portfolio,
        string $timeframe,
        array $session,
        ?string $runUuid = null,
        ?Carbon $clock = null,
    ): bool {
        $dataMode = strtoupper((string) ($portfolio->data_mode ?: 'DEMO'));
        $rejectionCode = (string) ($session['status'] ?? 'MARKET_CLOSED');
        $nextOpenAt = (string) ($session['next_open_at'] ?? 'Unavailable');
        $dedupKey = sprintf('%d:%s:%s:%s:%s', $portfolio->id, $dataMode, $timeframe, $rejectionCode, $nextOpenAt);

        $lock = Cache::lock('automation:session_log:'.sha1($dedupKey), 5);
        $acquired = $lock->get();

        try {
            $latest = AutomationLog::query()
                ->where('portfolio_id', $portfolio->id)
                ->whereNull('strategy_id')
                ->whereNull('instrument_id')
                ->where('execution_mode', $dataMode)
                ->where('timeframe', $timeframe)
                ->where('decision', 'NO_TRADE')
                ->where('rejection_code', $rejectionCode)
                ->latest('id')
                ->first();

            if (($latest?->indicators_json['session_context']['dedup_key'] ?? null) === $dedupKey) {
                return false;
            }

            $baseReason = trim((string) ($session['reason'] ?? 'NSE market closed.'));
            $reason = str_contains($baseReason, 'Entry scanning skipped')
                ? $baseReason
                : sprintf('%s Entry scanning skipped across watchlist/strategies.', $baseReason);

            $this->logDecision(
                runUuid: $runUuid ?? (string) Str::uuid(),
                portfolio: $portfolio,
                strategy: null,
                instrument: null,
                orderId: null,
                strategyVersion: null,
                executionMode: $dataMode,
                dataSource: null,
                timeframe: $timeframe,
                candleTime: $clock,
                durationMs: 0,
                decision: 'NO_TRADE',
                rejectionCode: $rejectionCode,
                reason: $reason,
                indicators: [
                    'session_context' => [
                        'dedup_key' => $dedupKey,
                        'session_status' => $rejectionCode,
                        'session_phase' => $session['session_phase'] ?? $rejectionCode,
                        'ist_time' => $session['ist_time'] ?? null,
                        'next_open_at' => $nextOpenAt,
                        'next_open_display' => $session['next_open_display'] ?? $nextOpenAt,
                        'next_session_label' => $session['next_session_label'] ?? 'Regular NSE Session',
                        'is_holiday' => (bool) ($session['is_holiday'] ?? false),
                        'is_weekend' => (bool) ($session['is_weekend'] ?? false),
                        'is_exceptional_session' => (bool) ($session['is_exceptional_session'] ?? false),
                        'is_session_available' => (bool) ($session['is_session_available'] ?? true),
                        'consolidated' => true,
                    ],
                ],
            );

            return true;
        } finally {
            if ($acquired) {
                $lock->release();
            }
        }
    }

    private function recordConsolidatedPortfolioSkip(
        PaperPortfolio $portfolio,
        string $timeframe,
        string $decision,
        string $rejectionCode,
        string $reason,
        ?string $runUuid = null,
        ?string $dataSource = null,
    ): bool {
        $dataMode = strtoupper((string) ($portfolio->data_mode ?: 'DEMO'));
        $latest = AutomationLog::query()
            ->where('portfolio_id', $portfolio->id)
            ->whereNull('strategy_id')
            ->whereNull('instrument_id')
            ->where('execution_mode', $dataMode)
            ->where('timeframe', $timeframe)
            ->where('decision', $decision)
            ->where('rejection_code', $rejectionCode)
            ->latest('id')
            ->first();

        if ($latest !== null && $latest->reason === $reason && $latest->created_at !== null && $latest->created_at->gt(Carbon::now()->subHours(12))) {
            return false;
        }

        $this->logDecision(
            runUuid: $runUuid ?? (string) Str::uuid(),
            portfolio: $portfolio,
            strategy: null,
            instrument: null,
            orderId: null,
            strategyVersion: null,
            executionMode: $dataMode,
            dataSource: $dataSource,
            timeframe: $timeframe,
            candleTime: null,
            durationMs: 0,
            decision: $decision,
            rejectionCode: $rejectionCode,
            reason: $reason,
        );

        return true;
    }

    private function elapsedMs(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000.0);
    }
}
