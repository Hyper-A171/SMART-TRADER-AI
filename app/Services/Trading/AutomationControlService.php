<?php

namespace App\Services\Trading;

use App\Enums\OrderSide;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PositionStatus;
use App\Models\AutomationHeartbeat;
use App\Models\AutomationLog;
use App\Models\LearningAlert;
use App\Models\PaperOrder;
use App\Models\PaperPortfolio;
use App\Models\PaperPosition;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Models\UserStrategySetting;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\MarketData\MarketDataHealthService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

class AutomationControlService
{
    public function __construct(
        private readonly ManualPaperTradingEngine $engine,
        private readonly VirtualPortfolioService $portfolioService,
        private readonly ExchangeCalendarService $calendarService,
        private readonly RiskManagementService $riskService,
        private readonly MarketDataHealthService $healthService,
    ) {}

    /** @return list<TradingStrategy> */
    public function enabledScannerStrategies(int $userId): array
    {
        $settings = UserStrategySetting::query()->where('user_id', $userId)->get()->keyBy('strategy_id');
        $strategies = TradingStrategy::query()->where('status', 'ACTIVE')
            ->where('is_experimental', false)->orderBy('id')->get();
        $enabled = [];
        foreach ($strategies as $strategy) {
            $setting = $settings->get($strategy->id);
            if ($setting !== null ? (bool) $setting->is_auto_enabled : (bool) $strategy->is_auto_enabled) {
                $enabled[] = $strategy;
            }
        }

        return $enabled;
    }

    public function isPaperOnlyRuntimeValid(): bool
    {
        return config('trading.real_trading_enabled', false) === false
            && config('trading.paper_only', true) === true;
    }

    public function isEnvironmentRunnerEnabled(): bool
    {
        return $this->isPaperOnlyRuntimeValid()
            && (bool) config('trading.automation.enabled_in_environment', false);
    }

    public function environmentRunnerBlockedReason(): string
    {
        if (! $this->isPaperOnlyRuntimeValid()) {
            return 'Real trading is permanently disabled; only paper portfolios are supported.';
        }

        if (! (bool) config('trading.automation.enabled_in_environment', false)) {
            return 'Automated paper-trading execution is disabled in this environment (TRADING_AUTOMATION_RUNNER_ENABLED=false). Manual paper orders, read-only diagnostics, and backtesting remain available.';
        }

        return '';
    }

    public function isGlobalEmergencyStopped(): bool
    {
        if (! Schema::hasTable('automation_heartbeats')) {
            return false;
        }

        return (bool) AutomationHeartbeat::query()
            ->where('runner_key', 'global_control')
            ->value('global_emergency_stop');
    }

    public function activateGlobalEmergencyStop(User $admin, string $reason = 'Global emergency stop activated by administrator.'): AutomationHeartbeat
    {
        if (! $admin->isAdmin()) {
            throw new InvalidArgumentException('Only administrators may activate the global emergency stop.');
        }

        $now = Carbon::now();
        $control = AutomationHeartbeat::query()->updateOrCreate(
            ['runner_key' => 'global_control'],
            [
                'status' => 'EMERGENCY_STOP',
                'global_emergency_stop' => true,
                'emergency_reason' => $reason,
                'emergency_activated_at' => $now,
                'emergency_activated_by' => $admin->id,
                'last_finished_at' => $now,
            ]
        );

        // Cancel all OPEN automated BUY entry orders across active portfolios while keeping positions intact for SL/Target monitoring.
        $openAutoBuys = PaperOrder::query()
            ->where('side', OrderSide::Buy->value)
            ->where('status', OrderStatus::Open->value)
            ->where('idempotency_key', 'like', 'auto:%')
            ->get();

        foreach ($openAutoBuys as $order) {
            try {
                $this->engine->cancelOrder($order, 'Cancelled automatically due to Global Emergency Stop.');
            } catch (InvalidArgumentException) {
                // Ignore orders already cancelled/filled concurrently.
            }
        }

        return $control->fresh();
    }

    public function clearGlobalEmergencyStop(User $admin): AutomationHeartbeat
    {
        if (! $admin->isAdmin()) {
            throw new InvalidArgumentException('Only administrators may clear the global emergency stop.');
        }

        $now = Carbon::now();

        return AutomationHeartbeat::query()->updateOrCreate(
            ['runner_key' => 'global_control'],
            [
                'status' => 'OK',
                'global_emergency_stop' => false,
                'emergency_reason' => null,
                'emergency_activated_at' => null,
                'emergency_activated_by' => null,
                'last_finished_at' => $now,
            ]
        )->fresh();
    }

    public function startAutomation(PaperPortfolio $portfolio): PaperPortfolio
    {
        if (config('trading.real_trading_enabled', false) !== false || ! config('trading.paper_only', true) || ! $portfolio->is_paper_only) {
            throw new InvalidArgumentException('Paper-only safeguards forbid starting automation on non-paper portfolios.');
        }

        if (! $this->isEnvironmentRunnerEnabled()) {
            throw new InvalidArgumentException($this->environmentRunnerBlockedReason());
        }

        if ($this->isGlobalEmergencyStopped() || $portfolio->emergency_stop_active) {
            throw new InvalidArgumentException('Emergency stop is active. Clear the emergency stop explicitly before starting automation.');
        }

        $portfolio->automation_enabled = true;
        $portfolio->automation_paused = false;
        $portfolio->automation_pause_reason = null;
        $portfolio->save();

        return $portfolio->fresh();
    }

    public function pauseNewEntries(PaperPortfolio $portfolio, string $reason = 'Paused manually by user.'): PaperPortfolio
    {
        $portfolio->automation_paused = true;
        $portfolio->automation_pause_reason = $reason;
        $portfolio->save();

        return $portfolio->fresh();
    }

    public function resumeAutomation(PaperPortfolio $portfolio): PaperPortfolio
    {
        if (! $this->isEnvironmentRunnerEnabled()) {
            throw new InvalidArgumentException($this->environmentRunnerBlockedReason());
        }

        if ($this->isGlobalEmergencyStopped() || $portfolio->emergency_stop_active) {
            throw new InvalidArgumentException('Cannot resume while Emergency Stop is active. Clear Emergency Stop explicitly first.');
        }

        $portfolio->automation_enabled = true;
        $portfolio->automation_paused = false;
        $portfolio->automation_pause_reason = null;
        $portfolio->save();

        return $portfolio->fresh();
    }

    public function activatePortfolioEmergencyStop(
        PaperPortfolio $portfolio,
        string $reason = 'Portfolio emergency stop activated by user.'
    ): PaperPortfolio {
        $now = Carbon::now();

        $portfolio->emergency_stop_active = true;
        $portfolio->emergency_stop_reason = $reason;
        $portfolio->emergency_stopped_at = $now;
        $portfolio->automation_paused = true;
        $portfolio->automation_pause_reason = $reason;
        $portfolio->save();

        $openAutoBuys = PaperOrder::query()
            ->where('portfolio_id', $portfolio->id)
            ->where('side', OrderSide::Buy->value)
            ->where('status', OrderStatus::Open->value)
            ->where('idempotency_key', 'like', 'auto:%')
            ->get();

        foreach ($openAutoBuys as $order) {
            try {
                $this->engine->cancelOrder($order, 'Cancelled due to Portfolio Emergency Stop.');
            } catch (InvalidArgumentException) {
                // Already filled/cancelled.
            }
        }

        AutomationLog::query()->create([
            'run_uuid' => (string) Str::uuid(),
            'portfolio_id' => $portfolio->id,
            'user_id' => $portfolio->user_id,
            'execution_mode' => $portfolio->data_mode ?: 'DEMO',
            'decision' => 'REJECTED',
            'rejection_code' => 'EMERGENCY_STOP',
            'reason' => $reason,
        ]);

        return $portfolio->fresh();
    }

    public function clearPortfolioEmergencyStop(PaperPortfolio $portfolio): PaperPortfolio
    {
        if ($this->isGlobalEmergencyStopped()) {
            throw new InvalidArgumentException('Global administrator emergency stop is still active.');
        }

        $portfolio->emergency_stop_active = false;
        $portfolio->emergency_stop_reason = null;
        $portfolio->emergency_stopped_at = null;
        // Require explicit resume or keep paused until user confirms resumption cleanly.
        $portfolio->automation_paused = false;
        $portfolio->automation_pause_reason = null;
        $portfolio->save();

        return $portfolio->fresh();
    }

    public function autoPausePortfolio(PaperPortfolio $portfolio, string $reason, string $rejectionCode = 'RISK_LIMIT_EXCEEDED'): PaperPortfolio
    {
        if (! $portfolio->automation_paused || $portfolio->automation_pause_reason !== $reason) {
            $portfolio->automation_paused = true;
            $portfolio->automation_pause_reason = $reason;
            $portfolio->save();

            AutomationLog::query()->create([
                'run_uuid' => (string) Str::uuid(),
                'portfolio_id' => $portfolio->id,
                'user_id' => $portfolio->user_id,
                'execution_mode' => $portfolio->data_mode ?: 'DEMO',
                'decision' => 'REJECTED',
                'rejection_code' => $rejectionCode,
                'reason' => 'Fail-safe auto-pause triggered: '.$reason,
            ]);

            LearningAlert::query()->create([
                'user_id' => $portfolio->user_id,
                'alert_type' => 'FAILSAFE_AUTO_PAUSE',
                'severity' => 'HIGH',
                'title' => 'Automation Auto-Paused ('.$rejectionCode.')',
                'message' => $reason,
                'is_read' => false,
            ]);
        }

        return $portfolio->fresh();
    }

    /**
     * Separate explicit action to close all open paper positions at resolved market prices.
     *
     * @return array{closed_positions: int, skipped_positions: int}
     */
    public function closeAllOpenPositions(PaperPortfolio $portfolio, string $exitReason = 'MANUAL_EXIT'): array
    {
        $closed = 0;
        $skipped = 0;
        $runUuid = (string) Str::uuid();

        $positions = PaperPosition::query()
            ->with('instrument')
            ->where('portfolio_id', $portfolio->id)
            ->where('status', PositionStatus::Open->value)
            ->get();

        foreach ($positions as $position) {
            if ($position->instrument === null || $position->quantity <= 0) {
                $skipped++;

                continue;
            }

            $ltp = $this->portfolioService->resolveMarketPrice($position->instrument, $portfolio->user_id, $portfolio);
            if ($ltp <= 0.0) {
                $skipped++;
                AutomationLog::query()->create([
                    'run_uuid' => $runUuid,
                    'portfolio_id' => $portfolio->id,
                    'user_id' => $portfolio->user_id,
                    'strategy_id' => $position->strategy_id,
                    'instrument_id' => $position->instrument_id,
                    'execution_mode' => $portfolio->data_mode ?: 'DEMO',
                    'decision' => 'SKIPPED',
                    'rejection_code' => 'STALE_MARKET_DATA',
                    'reason' => sprintf(
                        'Skipped close-all on %s: fresh %s quote unavailable.',
                        $position->instrument->symbol,
                        $portfolio->data_mode ?: 'DEMO'
                    ),
                ]);

                continue;
            }

            // Release any pending SELL orders on this position so liquidation never conflicts.
            $pendingSells = PaperOrder::query()
                ->where('portfolio_id', $portfolio->id)
                ->where('instrument_id', $position->instrument_id)
                ->where('trading_style', $position->trading_style->value)
                ->where('side', OrderSide::Sell->value)
                ->where('status', OrderStatus::Open->value)
                ->get();

            foreach ($pendingSells as $sell) {
                try {
                    $this->engine->cancelOrder($sell, 'Released prior to explicit Close-All-Positions action.');
                } catch (InvalidArgumentException) {
                    // Ignore.
                }
            }

            try {
                $order = $this->engine->placeOrder($portfolio->fresh(), [
                    'instrument_id' => $position->instrument_id,
                    'strategy_id' => $position->strategy_id,
                    'side' => OrderSide::Sell->value,
                    'order_type' => OrderType::Market->value,
                    'trading_style' => $position->trading_style->value,
                    'quantity' => $position->quantity,
                    'idempotency_key' => sprintf('closeall:%s:%d', $runUuid, $position->id),
                    'exit_reason' => $exitReason,
                    'notes' => 'Explicit close-all-paper-positions request.',
                ]);

                AutomationLog::query()->create([
                    'run_uuid' => $runUuid,
                    'portfolio_id' => $portfolio->id,
                    'user_id' => $portfolio->user_id,
                    'strategy_id' => $position->strategy_id,
                    'instrument_id' => $position->instrument_id,
                    'order_id' => $order->id,
                    'execution_mode' => $portfolio->data_mode ?: 'DEMO',
                    'decision' => 'EXIT',
                    'reason' => sprintf('Explicit close-all exit executed at ₹%.2f (%s).', (float) $order->executed_price, $exitReason),
                ]);

                $closed++;
            } catch (\Throwable $e) {
                $skipped++;
                AutomationLog::query()->create([
                    'run_uuid' => $runUuid,
                    'portfolio_id' => $portfolio->id,
                    'user_id' => $portfolio->user_id,
                    'strategy_id' => $position->strategy_id,
                    'instrument_id' => $position->instrument_id,
                    'execution_mode' => $portfolio->data_mode ?: 'DEMO',
                    'decision' => 'ERROR',
                    'error_message' => $e->getMessage(),
                ]);
            }
        }

        return [
            'closed_positions' => $closed,
            'skipped_positions' => $skipped,
        ];
    }

    public function recordHeartbeatStart(string $runnerKey, ?Carbon $nextDueAt = null): AutomationHeartbeat
    {
        return AutomationHeartbeat::query()->updateOrCreate(
            ['runner_key' => $runnerKey],
            [
                'status' => 'RUNNING',
                'last_started_at' => Carbon::now(),
                'next_due_at' => $nextDueAt,
                'last_error' => null,
            ]
        );
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    public function recordHeartbeatFinish(
        string $runnerKey,
        string $status,
        int $durationMs,
        array $summary = [],
        ?string $error = null,
        ?Carbon $nextDueAt = null,
    ): AutomationHeartbeat {
        return AutomationHeartbeat::query()->updateOrCreate(
            ['runner_key' => $runnerKey],
            [
                'status' => $status,
                'last_finished_at' => Carbon::now(),
                'next_due_at' => $nextDueAt,
                'last_duration_ms' => max(0, $durationMs),
                'last_summary_json' => $summary,
                'last_error' => $error,
            ]
        );
    }

    /**
     * Build live Agent Control Center snapshot directly from database state.
     *
     * @return array<string, mixed>
     */
    public function getAgentStatusSnapshot(PaperPortfolio $portfolio): array
    {
        $portfolio->refresh();
        $tz = $this->calendarService->timezone();
        $clock = ($portfolio->data_mode === 'HISTORICAL_REPLAY' && $portfolio->replay_cursor_at !== null)
            ? Carbon::createFromFormat('Y-m-d H:i:s', $portfolio->replay_cursor_at->format('Y-m-d H:i:s'), $tz)
            : null;

        $session = $this->calendarService->sessionDetails($clock);
        $globalControl = AutomationHeartbeat::query()->where('runner_key', 'global_control')->first();
        $schedulerBeat = AutomationHeartbeat::query()->where('runner_key', 'scheduler')->first();
        $scannerBeat = AutomationHeartbeat::query()->where('runner_key', 'scanner_15m')->first();

        $globalEmergency = (bool) ($globalControl?->global_emergency_stop ?? false);
        $pendingJobs = Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0;
        $failedJobs = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;

        $todayStart = Carbon::now($this->calendarService->timezone())->startOfDay()->utc();
        $logsQuery = AutomationLog::query()
            ->where('portfolio_id', $portfolio->id)
            ->where('created_at', '>=', $todayStart);

        $evaluatedCount = (clone $logsQuery)->whereIn('decision', ['BUY', 'SELL', 'HOLD', 'QUEUED_NEXT_SESSION'])->count();
        $buyCount = (clone $logsQuery)->where('decision', 'BUY')->count();
        $sellCount = (clone $logsQuery)->where('decision', 'SELL')->count();
        $holdCount = (clone $logsQuery)->where('decision', 'HOLD')->count();
        $queuedCount = (clone $logsQuery)->where('decision', 'QUEUED_NEXT_SESSION')->count();
        $rejectedCount = (clone $logsQuery)->where('decision', 'REJECTED')->count();
        $blockedCount = (clone $logsQuery)->whereIn('decision', ['NO_TRADE', 'BLOCKED'])->count();
        $executedCount = PaperOrder::query()
            ->where('portfolio_id', $portfolio->id)
            ->where('status', 'FILLED')
            ->whereIn('id', (clone $logsQuery)->select('order_id')->whereNotNull('order_id'))
            ->count();

        $latestDataLog = AutomationLog::query()
            ->where('portfolio_id', $portfolio->id)
            ->whereNotNull('data_source')
            ->latest('id')
            ->first();

        $latestErrorLog = AutomationLog::query()
            ->where('portfolio_id', $portfolio->id)
            ->whereNotNull('error_message')
            ->latest('id')
            ->first();

        $lastMonitorJob = Cache::get('paper-monitor:last:'.$portfolio->id);
        $workerMinutes = max(5, (int) config('trading.market_data.queue_worker_stale_minutes', 15));
        $monitorBeat = AutomationHeartbeat::query()->where('runner_key', 'monitor')->first();
        $activeLatestError = null;
        if ($latestErrorLog !== null && $latestErrorLog->created_at !== null && $latestErrorLog->created_at->gte(Carbon::now()->subMinutes($workerMinutes))) {
            $recoveredByJob = ($lastMonitorJob['status'] ?? null) === 'COMPLETED'
                && ! empty($lastMonitorJob['finished'])
                && Carbon::parse((string) $lastMonitorJob['finished'], 'UTC')->gt($latestErrorLog->created_at);
            $recoveredByBeat = $monitorBeat !== null
                && $monitorBeat->status === 'OK'
                && $monitorBeat->last_finished_at !== null
                && $monitorBeat->last_finished_at->gt($latestErrorLog->created_at);

            if (! ($latestErrorLog->execution_mode === 'MONITOR' && ($recoveredByJob || $recoveredByBeat))) {
                $activeLatestError = $latestErrorLog->error_message;
            }
        }
        $beatError = ($scannerBeat !== null && in_array($scannerBeat->status, ['FAILED', 'ERROR'], true) ? $scannerBeat->last_error : null)
            ?? ($schedulerBeat !== null && in_array($schedulerBeat->status, ['FAILED', 'ERROR'], true) ? $schedulerBeat->last_error : null);

        $summary = $this->portfolioService->getSummary($portfolio);
        $openRisk = $this->riskService->computeOtherOpenExposure($portfolio)['entry_to_sl_risk'];
        $maxRiskBudget = round($portfolio->totalPortfolioValue() * ((float) config('trading.max_aggregate_open_risk_pct', 3.0) / 100.0), 2);
        $riskUtilizationPct = $maxRiskBudget > 0.0
            ? min(100.0, round(($openRisk / $maxRiskBudget) * 100.0, 2))
            : 0.0;

        $workerBeat = AutomationHeartbeat::query()->where('runner_key', 'queue_worker')->first();
        $workerMinutes = max(5, (int) config('trading.market_data.queue_worker_stale_minutes', 15));
        $recentFailures = $failedJobs > 0
            ? DB::table('failed_jobs')->where('failed_at', '>=', now()->subMinutes($workerMinutes))->count() : 0;
        $workerStatus = match (true) {
            $workerBeat?->last_finished_at === null => 'UNVERIFIED',
            $workerBeat->last_finished_at->lt(Carbon::now()->subMinutes($workerMinutes)) => 'STALE',
            $recentFailures > 0 || in_array($workerBeat->status, ['FAILED', 'ERROR'], true) => 'DEGRADED',
            default => 'READY',
        };
        $schedulerStatus = match (true) {
            $schedulerBeat?->last_finished_at === null => 'UNVERIFIED',
            $schedulerBeat->last_finished_at->lt(Carbon::now()->subMinutes(5)) => 'STALE',
            default => $schedulerBeat->status,
        };

        $envRunnerEnabled = $this->isEnvironmentRunnerEnabled();
        $envBlockedReason = $this->environmentRunnerBlockedReason();

        $strategyCount = count($this->enabledScannerStrategies($portfolio->user_id));
        $agentStatus = match (true) {
            $globalEmergency || $portfolio->emergency_stop_active => 'EMERGENCY_STOP',
            ! $envRunnerEnabled => 'DISABLED',
            $summary['daily_loss_halted'] => 'RISK_LIMIT_REACHED',
            $portfolio->automation_paused => 'PAUSED',
            ! $portfolio->automation_enabled => 'AUTOMATION_OFF',
            $strategyCount === 0 => 'NO_ENABLED_STRATEGY',
            ! ($session['is_session_available'] ?? true) => 'SESSION_UNAVAILABLE',
            ($session['status'] ?? '') === 'PRE_OPEN' => 'PRE_OPEN',
            ! $session['is_open'] => 'MARKET_CLOSED',
            in_array($schedulerStatus, ['UNVERIFIED', 'STALE', 'ERROR', 'FAILED'], true) => 'SCHEDULER_'.$schedulerStatus,
            $workerStatus !== 'READY' => 'WORKER_'.$workerStatus,
            $portfolio->automation_enabled && ($portfolio->data_mode === 'HISTORICAL_REPLAY' || $portfolio->data_mode === 'DEMO') => 'SIMULATION_MODE',
            $portfolio->automation_enabled => 'RUNNING',
            default => 'PAUSED',
        };

        $dataSource = $latestDataLog?->data_source
            ?? ($portfolio->data_mode === 'LIVE_MARKET_PAPER'
                ? (string) config('trading.market_data.primary_provider', 'upstox')
                : ($portfolio->data_mode === 'HISTORICAL_REPLAY' ? 'historical_replay_store' : 'demo_simulated'));

        $providerHealth = $this->healthService->getHealthSnapshot();

        if ($agentStatus === 'RUNNING' && strtoupper((string) $portfolio->data_mode) === 'LIVE_MARKET_PAPER' && ! ($providerHealth['is_usable'] ?? false)) {
            $agentStatus = 'DATA_UNAVAILABLE';
        }

        $monitor = app(PositionMonitoringStateService::class);
        $quotes = $monitor->quoteSnapshot($portfolio);

        $nextEligibleScan = $this->calendarService->nextEligibleScannerRunAt($clock);
        $nextScanAtIso = ($session['is_open'] ?? false)
            ? ($scannerBeat?->next_due_at?->toIso8601String() ?? $schedulerBeat?->next_due_at?->toIso8601String())
            : ($nextEligibleScan?->toIso8601String() ?? $scannerBeat?->next_due_at?->toIso8601String());

        return [
            'snapshot_at' => now()->utc()->toIso8601String(),
            'quotes' => $quotes,
            'agent_status' => $agentStatus,
            'enabled_strategy_count' => $strategyCount,
            'environment_runner_enabled' => $envRunnerEnabled,
            'environment_blocked_reason' => $envBlockedReason !== '' ? $envBlockedReason : null,
            'provider_health' => $providerHealth,
            'automation_enabled' => (bool) $portfolio->automation_enabled,
            'automation_paused' => (bool) $portfolio->automation_paused,
            'pause_reason' => $portfolio->automation_pause_reason,
            'global_emergency_stop' => $globalEmergency,
            'portfolio_emergency_stop' => (bool) $portfolio->emergency_stop_active,
            'emergency_reason' => $portfolio->emergency_stop_reason ?? $globalControl?->emergency_reason,
            'data_mode' => $portfolio->data_mode ?: 'DEMO',
            'data_source' => $dataSource,
            'replay_cursor_at' => $portfolio->replay_cursor_at?->format('Y-m-d H:i:s'),
            'session' => $session,
            'next_session_at' => $session['next_open_at'] ?? null,
            'next_session_display' => $session['next_open_display'] ?? null,
            'next_session_label' => $session['next_session_label'] ?? null,
            'next_eligible_scan_at' => $nextEligibleScan?->toIso8601String(),
            'position_monitoring' => $monitor->snapshot($portfolio, $quotes),
            'monitoring_history_available' => $portfolio->data_mode !== 'LIVE_MARKET_PAPER'
                || app(PositionMonitoringStateService::class)->historyAvailable(),
            'scheduler_status' => $schedulerStatus,
            'last_heartbeat_at' => $schedulerBeat?->last_finished_at?->toIso8601String(),
            'last_scan_at' => $scannerBeat?->last_finished_at?->toIso8601String(),
            'next_scan_at' => $nextScanAtIso,
            'queue_pending_jobs' => $pendingJobs,
            'queue_failed_jobs' => $failedJobs,
            'recent_failed_jobs' => $recentFailures,
            'worker_status' => $workerStatus,
            'last_monitor_job' => $lastMonitorJob,
            'metrics' => [
                'evaluated_count' => $evaluatedCount,
                'buy_signals' => $buyCount,
                'sell_signals' => $sellCount,
                'hold_decisions' => $holdCount,
                'queued_signals' => $queuedCount,
                'rejected_signals' => $rejectedCount,
                'blocked_count' => $blockedCount,
                'executed_orders' => $executedCount,
                'open_positions' => $summary['open_positions_count'],
                'available_cash' => $summary['available_cash'],
                'reserved_cash' => $summary['reserved_cash'],
                'aggregate_open_risk' => round($openRisk, 2),
                'max_aggregate_risk' => $maxRiskBudget,
                'risk_utilization_pct' => $riskUtilizationPct,
            ],
            'latest_error' => $activeLatestError ?? $beatError,
        ];
    }
}
