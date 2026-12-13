<?php

namespace App\Services\Trading;

use App\Models\AutomationHeartbeat;
use App\Models\Instrument;
use App\Models\LearningExperiment;
use App\Models\LearningHypothesis;
use App\Models\MarketCandle;
use App\Models\MarketQuote;
use App\Models\PaperPortfolio;
use App\Models\PaperTrade;
use App\Models\TradeInvestigation;
use App\Models\TradingStrategy;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\MarketData\MarketDataAccessService;
use App\Services\MarketData\MarketDataHealthService;
use App\Services\Strategy\StrategySignalEvaluator;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Backend-enforced Production Readiness Gate for Phase P2.5 Free-First NSE paper trading.
 * Optional paid TradingView webhooks are intentionally excluded from mandatory readiness gates.
 */
class ProductionReadinessService
{
    public function __construct(
        private readonly MarketDataHealthService $healthService,
        private readonly MarketDataAccessService $accessService,
        private readonly AutomationControlService $controlService,
        private readonly ExchangeCalendarService $calendarService,
        private readonly StrategySignalEvaluator $signalEvaluator,
    ) {}

    /**
     * Evaluate all readiness gates cleanly from actual DB/config/runtime state.
     *
     * @return array{
     *     is_ready: bool,
     *     passed_count: int,
     *     total_required: int,
     *     blockers: array<int, string>,
     *     checks: array<int, array{key: string, label: string, status: string, required: bool, detail: string, action: string}>
     * }
     */
    public function evaluate(?PaperPortfolio $portfolio = null): array
    {
        $health = $this->healthService->getHealthSnapshot();
        $conn = $this->healthService->getPrimaryConnection();
        $driver = DB::connection()->getDriverName();
        $tz = (string) config('trading.timezone', 'Asia/Kolkata');

        // 1. Provider authentication
        $authOk = ($health['is_usable'] ?? false) === true;
        $authStatus = match (true) {
            $authOk => 'PASS',
            ($health['connection_status'] ?? '') === 'TOKEN_EXPIRED' => 'ACTION_REQUIRED',
            default => 'ACTION_REQUIRED',
        };
        $authDetail = $authOk
            ? sprintf(
                'Authenticated (%s). Expires: %s.',
                strtoupper((string) ($health['auth_mode'] ?? 'analytics_token')),
                $health['token_expires_at'] ? Carbon::parse($health['token_expires_at'])->timezone($tz)->format('d M Y') : 'N/A'
            )
            : sprintf('Provider status: %s. Save & test a valid free Upstox Analytics Token.', (string) ($health['connection_status'] ?? 'NOT_CONNECTED'));

        // 2. Owner-only licensing check
        $ownerOk = $this->accessService->isOwnerOnly()
            && ($conn === null || ($conn->owner_user_id ?? $conn->updated_by) !== null);
        $ownerStatus = $ownerOk ? 'PASS' : 'ACTION_REQUIRED';
        $ownerDetail = $ownerOk
            ? 'OWNER_ONLY access isolation active; personal token data restricted to authorized owner.'
            : 'Assign/save provider connection as the authorized owner with MARKET_DATA_ACCESS_MODE=OWNER_ONLY.';

        // 3. Watchlist mapping & fresh non-demo quotes (respecting NSE market session state without fabricating quotes)
        $mappedWatchlist = Instrument::query()->active()->watchlist()->whereNotNull('provider_instrument_id')->orderBy('symbol')->get();
        $mappedCount = $mappedWatchlist->count();
        $latestQuote = Schema::hasTable('market_quotes')
            ? MarketQuote::query()->where('is_demo', false)->latest('received_at')->first()
            : null;
        $maxAge = (int) config('trading.market_data.max_quote_age_seconds', 120);
        $istNow = $this->calendarService->nowIst();
        $marketSession = $this->calendarService->sessionDetails($istNow);
        $isMarketOpen = (bool) ($marketSession['is_open'] ?? false);

        if ($isMarketOpen) {
            $quoteFresh = $latestQuote !== null
                && ! in_array($latestQuote->freshness_status, ['STALE', 'UNAVAILABLE', 'DISCONNECTED'], true)
                && $latestQuote->received_at !== null
                && $latestQuote->received_at->gte(Carbon::now()->subSeconds($maxAge));
        } else {
            // Outside NSE hours: require genuine non-demo quote stored within the most recent 24h/trading window without fabricating live ticks.
            $latestWindowStart = $istNow->copy()->subDays(4)->startOfDay();
            $quoteFresh = $latestQuote !== null
                && ! in_array($latestQuote->freshness_status, ['UNAVAILABLE', 'DISCONNECTED'], true)
                && $latestQuote->received_at !== null
                && $latestQuote->received_at->timezone($tz)->gte($latestWindowStart);
        }

        $quotesOk = $mappedCount > 0 && $quoteFresh;
        $quoteTimeStr = $latestQuote?->received_at?->timezone($tz)->format('d M Y, H:i:s \I\S\T') ?? 'Never';
        $quotesDetail = $mappedCount === 0
            ? 'No NSE watchlist instruments mapped to provider instrument keys yet (run Sync NSE Instruments).'
            : ($latestQuote === null
                ? sprintf('%d watchlist instrument(s) mapped, but zero genuine quotes fetched yet.', $mappedCount)
                : ($isMarketOpen
                    ? sprintf('Mapped: %d | Session: OPEN | Latest genuine quote: %s (%s).', $mappedCount, $latestQuote->freshness_status, $quoteTimeStr)
                    : sprintf('Mapped: %d | Session: %s | Last genuine quote: %s (%s).', $mappedCount, $marketSession['status'], $latestQuote->freshness_status, $quoteTimeStr)));

        // 4. Indicator history depth across mapped watchlist instruments, required timeframes (15m & 1d), and active strategy warmups
        $activeStrategies = Schema::hasTable('trading_strategies')
            ? TradingStrategy::query()->where('status', 'ACTIVE')->where('is_experimental', false)->get()
            : collect();
        $requiredBars = 35;
        foreach ($activeStrategies as $strat) {
            $warmup = $this->signalEvaluator->warmupBarsRequired($strat);
            if ($warmup > $requiredBars) {
                $requiredBars = $warmup;
            }
        }

        $allWatchlist = Instrument::query()->active()->watchlist()->orderBy('symbol')->get();
        $historyMatrix = [];
        $readySymbols = [];
        $blockedSymbols = [];
        $totalGenuine = 0;
        $totalCompletedGenuine = 0;

        foreach ($allWatchlist as $inst) {
            $row15m = $this->countInstrumentTimeframeHistory($inst->id, '15m', $requiredBars);
            $row1d = $this->countInstrumentTimeframeHistory($inst->id, '1d', $requiredBars);

            $totalGenuine += $row15m['total_genuine'] + $row1d['total_genuine'];
            $totalCompletedGenuine += $row15m['completed_valid'] + $row1d['completed_valid'];

            $missingReasons = [];
            if (empty($inst->provider_instrument_id)) {
                $missingReasons[] = 'Missing Upstox mapping';
            }
            if ($row15m['completed_valid'] < $requiredBars) {
                $missingReasons[] = sprintf('15m: %d/%d', $row15m['completed_valid'], $requiredBars);
            }
            if ($row1d['completed_valid'] < $requiredBars) {
                $missingReasons[] = sprintf('1d: %d/%d', $row1d['completed_valid'], $requiredBars);
            }

            $instReady = empty($inst->provider_instrument_id) === false
                && $row15m['completed_valid'] >= $requiredBars
                && $row1d['completed_valid'] >= $requiredBars;

            if ($instReady) {
                $readySymbols[] = $inst->symbol;
            } else {
                $blockedSymbols[] = sprintf('%s (%s)', $inst->symbol, implode(', ', $missingReasons));
            }

            $historyMatrix[] = [
                'instrument_id' => $inst->id,
                'symbol' => $inst->symbol,
                'mapped' => ! empty($inst->provider_instrument_id),
                'total_genuine_15m' => $row15m['total_genuine'],
                'completed_15m' => $row15m['completed_valid'],
                'last_15m' => $row15m['last_completed_at'],
                'total_genuine_1d' => $row1d['total_genuine'],
                'completed_1d' => $row1d['completed_valid'],
                'last_1d' => $row1d['last_completed_at'],
                'required_bars' => $requiredBars,
                'is_ready' => $instReady,
                'blocking_reason' => $instReady ? 'READY' : implode('; ', $missingReasons),
            ];
        }

        $totalWatchlistCount = $allWatchlist->count();
        $readyCount = count($readySymbols);
        $historyOk = $totalWatchlistCount > 0 && $readyCount === $totalWatchlistCount;
        $historyStatus = match (true) {
            $historyOk => 'PASS',
            $readyCount > 0 => 'PARTIAL',
            default => 'ACTION_REQUIRED',
        };
        $historyDetail = match (true) {
            $historyOk => sprintf(
                'All %d/%d watchlist instruments ready (required >= %d bars; %d total completed genuine candles stored).',
                $readyCount,
                $totalWatchlistCount,
                $requiredBars,
                $totalCompletedGenuine
            ),
            $readyCount > 0 => sprintf(
                '%d/%d instrument(s) ready [%s] (%d completed genuine candles stored); %d blocked awaiting backfill (%s).',
                $readyCount,
                $totalWatchlistCount,
                implode(', ', $readySymbols),
                $totalCompletedGenuine,
                count($blockedSymbols),
                implode('; ', array_slice($blockedSymbols, 0, 3)).(count($blockedSymbols) > 3 ? '…' : '')
            ),
            default => sprintf(
                '0/%d watchlist instruments meet >= %d completed non-demo 15m+1d bars (%d genuine candles stored).',
                $totalWatchlistCount,
                $requiredBars,
                $totalCompletedGenuine
            ),
        };

        // 5. Database connectivity, migration state, and MySQL/InnoDB concurrency verification
        $dbConnected = false;
        $pendingMigrations = [];
        try {
            DB::connection()->getPdo();
            $dbConnected = true;
            if (Schema::hasTable('migrations')) {
                $ran = DB::table('migrations')->pluck('migration')->all();
                $diskMigrations = collect(File::glob(database_path('migrations/*.php')))
                    ->map(fn (string $path): string => pathinfo($path, PATHINFO_FILENAME))
                    ->values()
                    ->all();
                $pendingMigrations = array_values(array_diff($diskMigrations, $ran));
            }
        } catch (Throwable) {
            $dbConnected = false;
        }

        $pendingCount = count($pendingMigrations);
        $migrationsOk = $dbConnected && $pendingCount === 0;
        $migrationsHealth = ! $dbConnected ? 'FAILED' : ($pendingCount > 0 ? 'FAILED' : 'HEALTHY');
        $migrationsStatus = $migrationsOk ? 'PASS' : 'ACTION_REQUIRED';
        $migrationsDetail = ! $dbConnected
            ? sprintf('Database connection failed for driver "%s".', $driver)
            : ($pendingCount > 0
                ? sprintf('%d pending migration(s) detected on "%s": %s.', $pendingCount, $driver, implode(', ', array_slice($pendingMigrations, 0, 3)).($pendingCount > 3 ? '…' : ''))
                : sprintf('Connected cleanly (%s); all schema migrations applied.', $driver));

        $mysqlRecorded = Cache::get('readiness:mysql_verified_at');
        $mysqlOk = $driver === 'mysql' && $migrationsOk && $mysqlRecorded !== null;
        $mysqlHealth = $driver !== 'mysql'
            ? 'NOT_VERIFIED'
            : ($mysqlRecorded !== null ? 'HEALTHY' : 'NOT_VERIFIED');
        $mysqlStatus = $driver === 'mysql' ? ($mysqlRecorded !== null ? 'PASS' : 'PARTIAL') : 'ACTION_REQUIRED';
        $mysqlDetail = $driver === 'mysql'
            ? sprintf('Running MySQL driver.%s', $mysqlRecorded ? ' Verified at '.$mysqlRecorded.'.' : ' Concurrency suite NOT YET VERIFIED (run php artisan test --group=mysql-concurrency on isolated u223765582_sta_test).')
            : sprintf('Current driver is "%s"; MariaDB/MySQL concurrency remains NOT_VERIFIED.', $driver);

        // 6. Scheduler & Real Queue Worker Health
        $monitorBeat = Schema::hasTable('automation_heartbeats')
            ? AutomationHeartbeat::query()->where('runner_key', 'monitor')->first()
            : null;
        $schedOk = $monitorBeat !== null && $monitorBeat->last_finished_at !== null && $monitorBeat->last_finished_at->gte(Carbon::now()->subMinutes(5));

        $queueTablesReady = Schema::hasTable('jobs') && Schema::hasTable('failed_jobs');
        $failedJobs = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;
        $pendingJobs = Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0;
        $oldestCreatedAt = Schema::hasTable('jobs') ? DB::table('jobs')->min('created_at') : null;
        $oldestPendingAgeSec = $oldestCreatedAt !== null ? max(0, time() - (int) $oldestCreatedAt) : 0;

        $workerBeat = Schema::hasTable('automation_heartbeats')
            ? AutomationHeartbeat::query()->where('runner_key', 'queue_worker')->first()
            : null;
        $staleMinutes = max(5, (int) config('trading.market_data.queue_worker_stale_minutes', 15));
        $workerFresh = $workerBeat !== null
            && $workerBeat->last_finished_at !== null
            && $workerBeat->last_finished_at->gte(Carbon::now()->subMinutes($staleMinutes));
        $queueStalled = $pendingJobs > 0 && $oldestPendingAgeSec > 120;
        $queueOk = $queueTablesReady && $failedJobs === 0 && ! $queueStalled && $workerFresh;
        $queueHealth = match (true) {
            ! $queueTablesReady || $failedJobs > 0 || $queueStalled => 'FAILED',
            ! $workerFresh => 'NOT_VERIFIED',
            default => 'HEALTHY',
        };

        $queueSummary = is_array($workerBeat?->last_summary_json) ? $workerBeat->last_summary_json : [];
        $queueDetail = match (true) {
            ! $queueTablesReady => 'Queue tables (jobs / failed_jobs) are missing; run database migrations.',
            $failedJobs > 0 => sprintf('Connection: %s | Failed jobs: %d (inspect & fix before continuing).', (string) config('queue.default'), $failedJobs),
            $queueStalled => sprintf('Connection: %s | STALLED: %d pending job(s), oldest %ds old; start queue:work.', (string) config('queue.default'), $pendingJobs, $oldestPendingAgeSec),
            ! $workerFresh => sprintf(
                'Connection: %s | Pending: %d | Failed: %d | Last verified worker job: %s (queue connectivity alone does not prove worker execution; run queue:work & dispatch diagnostic).',
                (string) config('queue.default'),
                $pendingJobs,
                $failedJobs,
                $workerBeat?->last_finished_at?->timezone($tz)->format('d M Y, H:i:s \I\S\T') ?? 'Never'
            ),
            default => sprintf(
                'Connection: %s | Worker executed %s (ID: %s) | Pending: %d | Failed: %d.',
                (string) config('queue.default'),
                $workerBeat->last_finished_at->timezone($tz)->format('d M Y, H:i:s \I\S\T'),
                (string) ($queueSummary['diagnostic_id'] ?? 'verified'),
                $pendingJobs,
                $failedJobs
            ),
        };

        // 6b. Paper-trading, Post-Trade Investigation & Self-Learning Pipeline Health
        $tradesCount = Schema::hasTable('paper_trades') ? PaperTrade::query()->count() : 0;
        $recentTrades24h = Schema::hasTable('paper_trades')
            ? PaperTrade::query()->where('exited_at', '>=', Carbon::now()->subDay())->count()
            : 0;
        $invTableReady = Schema::hasTable('trade_investigations');
        $failedInvestigations = $invTableReady
            ? TradeInvestigation::query()->where('status', 'FAILED')->count()
            : 0;
        $uninvestigatedTrades = ($invTableReady && Schema::hasTable('paper_trades'))
            ? PaperTrade::query()->whereNotIn('id', TradeInvestigation::query()->select('trade_id'))->count()
            : 0;

        $invHealth = match (true) {
            ! $invTableReady => 'NOT_CONFIGURED',
            $failedInvestigations > 0 => 'FAILED',
            $uninvestigatedTrades > 0 => 'WARNING',
            default => 'HEALTHY',
        };
        $invStatus = match ($invHealth) {
            'FAILED', 'NOT_CONFIGURED' => 'ACTION_REQUIRED',
            'WARNING' => 'PARTIAL',
            default => 'PASS',
        };
        $invDetail = ! $invTableReady
            ? 'trade_investigations table not migrated yet (run Phase 2 migrations).'
            : sprintf(
                'Completed trades: %d (24h: %d) | Failed investigations: %d | Pending un-investigated: %d.',
                $tradesCount,
                $recentTrades24h,
                $failedInvestigations,
                $uninvestigatedTrades
            );

        $hypothesesTableReady = Schema::hasTable('learning_hypotheses') && Schema::hasTable('learning_experiments');
        $openHypotheses = $hypothesesTableReady ? LearningHypothesis::query()->count() : 0;
        $proposedExperiments = $hypothesesTableReady ? LearningExperiment::query()->where('status', 'PROPOSED')->count() : 0;
        $validatedExperiments = $hypothesesTableReady ? LearningExperiment::query()->where('status', 'VALIDATED')->count() : 0;
        $learningHealth = $hypothesesTableReady ? 'HEALTHY' : 'NOT_CONFIGURED';
        $learningStatus = $hypothesesTableReady ? 'PASS' : 'ACTION_REQUIRED';
        $learningDetail = ! $hypothesesTableReady
            ? 'Self-learning hypothesis tables missing; run Phase 2 migrations.'
            : sprintf(
                'Hypotheses: %d | Proposed experiments: %d | Validated awaiting manual review: %d.',
                $openHypotheses,
                $proposedExperiments,
                $validatedExperiments
            );

        // 7. Risk & Paper-only safety
        $riskOk = config('trading.paper_only', true) === true
            && config('trading.real_trading_enabled', false) === false
            && (float) config('trading.initial_capital', 1000.0) > 0
            && (float) config('trading.risk_per_trade_pct', 1.0) <= 1.0
            && (float) config('trading.max_daily_loss_pct', 3.0) <= 3.0;

        // 8. Emergency Stop availability
        $globalStopped = $this->controlService->isGlobalEmergencyStopped();
        $emergencyOk = ! $globalStopped && ($portfolio === null || ! $portfolio->emergency_stop_active);

        // 9. Explicit Owner Activation
        $runnerEnabled = (bool) config('trading.automation.enabled_in_environment', false);
        $activationOk = $runnerEnabled && ($portfolio === null || (bool) $portfolio->automation_enabled);

        // Optional TradingView webhooks (never blocks readiness!)
        $tvEnabled = (bool) config('trading.webhook.enabled', false);

        $checks = [
            [
                'key' => 'provider_auth',
                'label' => 'Upstox Analytics Token / Auth',
                'status' => $authStatus,
                'health_status' => $authOk ? 'HEALTHY' : (($health['connection_status'] ?? 'NOT_CONNECTED') === 'NOT_CONNECTED' ? 'NOT_CONFIGURED' : 'FAILED'),
                'required' => true,
                'detail' => $authDetail,
                'action' => 'Save valid 1-year Analytics Token and click Test Connection.',
            ],
            [
                'key' => 'owner_licensing',
                'label' => 'Private OWNER_ONLY Data Licensing',
                'status' => $ownerStatus,
                'health_status' => $ownerOk ? 'HEALTHY' : 'NOT_CONFIGURED',
                'required' => true,
                'detail' => $ownerDetail,
                'action' => 'Ensure MARKET_DATA_ACCESS_MODE=OWNER_ONLY and save token as owner.',
            ],
            [
                'key' => 'fresh_quotes',
                'label' => 'NSE Mapping & Fresh Quotes',
                'status' => $quotesOk ? 'PASS' : 'ACTION_REQUIRED',
                'health_status' => $quotesOk ? 'HEALTHY' : ($mappedCount === 0 ? 'NOT_CONFIGURED' : 'WARNING'),
                'required' => true,
                'detail' => $quotesDetail,
                'action' => 'Run Sync NSE Instruments and Refresh Quotes during/after session.',
            ],
            [
                'key' => 'indicator_history',
                'label' => sprintf('Indicator Historical Candles (>= %d bars per watchlist stock)', $requiredBars),
                'status' => $historyStatus,
                'health_status' => $historyOk ? 'HEALTHY' : ($totalWatchlistCount === 0 ? 'NOT_CONFIGURED' : 'WARNING'),
                'required' => true,
                'detail' => $historyDetail,
                'action' => 'Run Backfill All Watchlist Instruments (15m=30d, 1d=90d) from /settings/integrations.',
            ],
            [
                'key' => 'database_migrations',
                'label' => 'Database Connectivity & Migration State',
                'status' => $migrationsStatus,
                'health_status' => $migrationsHealth,
                'required' => true,
                'detail' => $migrationsDetail,
                'action' => 'Verify database credentials and run php artisan migrate when ready.',
            ],
            [
                'key' => 'mysql_concurrency',
                'label' => 'MariaDB / MySQL Migration & Concurrency',
                'status' => $mysqlStatus,
                'health_status' => $mysqlHealth,
                'required' => true,
                'detail' => $mysqlDetail,
                'action' => 'Configure .env.testing for isolated u223765582_sta_test and run MySqlConcurrencyAndMigrationTest.',
            ],
            [
                'key' => 'scheduler_heartbeat',
                'label' => 'Scheduler Heartbeat (1m / 15m / 15:40 IST)',
                'status' => $schedOk ? 'PASS' : 'ACTION_REQUIRED',
                'health_status' => $schedOk ? 'HEALTHY' : 'NOT_VERIFIED',
                'required' => true,
                'detail' => $schedOk
                    ? 'Last monitor beat: '.$monitorBeat->last_finished_at->timezone($tz)->format('d M Y, H:i:s \I\S\T')
                    : 'No recent 5-minute scheduler heartbeat recorded; run schedule:work locally or 1-min cron on Hostinger.',
                'action' => 'Run php artisan schedule:work (local) or * * * * * php artisan schedule:run (Hostinger).',
            ],
            [
                'key' => 'queue_worker',
                'label' => 'Laravel Queue Worker Health',
                'status' => $queueOk ? 'PASS' : 'ACTION_REQUIRED',
                'health_status' => $queueHealth,
                'required' => true,
                'detail' => $queueDetail,
                'action' => 'Start queue:work (or Hostinger cron queue:work --stop-when-empty) and click Dispatch Queue Diagnostic.',
            ],
            [
                'key' => 'investigation_health',
                'label' => 'Post-Trade Investigation Processing Health',
                'status' => $invStatus,
                'health_status' => $invHealth,
                'required' => true,
                'detail' => $invDetail,
                'action' => 'Investigate any pending or failed trades in /learning.',
            ],
            [
                'key' => 'learning_pipeline',
                'label' => 'Self-Learning Pipeline & Activity Health',
                'status' => $learningStatus,
                'health_status' => $learningHealth,
                'required' => true,
                'detail' => $learningDetail,
                'action' => 'Ensure Phase 2 migrations are applied and validate any proposed experiments out-of-sample.',
            ],
            [
                'key' => 'risk_paper_safety',
                'label' => 'Paper-Only & Risk Bounds (₹1,000 / 1% / 3%)',
                'status' => $riskOk ? 'PASS' : 'BLOCKED',
                'health_status' => $riskOk ? 'HEALTHY' : 'FAILED',
                'required' => true,
                'detail' => $riskOk
                    ? 'TRADING_PAPER_ONLY=true, TRADING_REAL_ENABLED=false, Risk/Trade=1%, Max Loss=3%.'
                    : 'Risk or paper-only safety configuration out of approved bounds.',
                'action' => 'Keep TRADING_PAPER_ONLY=true and TRADING_REAL_ENABLED=false.',
            ],
            [
                'key' => 'emergency_stop',
                'label' => 'Emergency Stop Control',
                'status' => $emergencyOk ? 'PASS' : 'BLOCKED',
                'health_status' => $emergencyOk ? 'HEALTHY' : 'WARNING',
                'required' => true,
                'detail' => $emergencyOk ? 'Emergency stop clear and armed cleanly.' : 'An emergency stop is currently active.',
                'action' => 'Clear emergency stop intentionally only after reviewing open positions.',
            ],
            [
                'key' => 'owner_activation',
                'label' => 'Explicit Owner Environment Activation',
                'status' => $activationOk ? 'PASS' : 'ACTION_REQUIRED',
                'health_status' => $activationOk ? 'HEALTHY' : 'NOT_CONFIGURED',
                'required' => true,
                'detail' => $runnerEnabled
                    ? 'TRADING_AUTOMATION_RUNNER_ENABLED=true.'
                    : 'TRADING_AUTOMATION_RUNNER_ENABLED=false (safe standby until all checks pass).',
                'action' => 'Flip TRADING_AUTOMATION_RUNNER_ENABLED=true only after verifying all gates above.',
            ],
            [
                'key' => 'tradingview_optional',
                'label' => 'TradingView External Webhooks (Optional)',
                'status' => 'OPTIONAL_NOT_REQUIRED',
                'health_status' => $tvEnabled ? 'HEALTHY' : 'NOT_CONFIGURED',
                'required' => false,
                'detail' => $tvEnabled
                    ? 'Optional webhooks enabled (Shadow Mode: '.(config('trading.webhook.shadow_mode', true) ? 'ON' : 'OFF').').'
                    : 'Disabled by default (free core system uses Lightweight Charts + internal engine with ₹0 cost).',
                'action' => 'No action required for Free-First operation.',
            ],
        ];

        $componentStatuses = [];
        foreach ($checks as $c) {
            $componentStatuses[$c['key']] = $c['health_status'];
        }

        $required = array_filter($checks, fn (array $c): bool => $c['required']);
        $passed = array_filter($required, fn (array $c): bool => $c['status'] === 'PASS');
        $blockers = array_values(array_map(
            fn (array $c): string => $c['label'].': '.$c['detail'],
            array_filter($required, fn (array $c): bool => $c['status'] !== 'PASS')
        ));

        $technicalRequired = array_filter($required, fn (array $c): bool => $c['key'] !== 'owner_activation');
        $technicalPassed = array_filter($technicalRequired, fn (array $c): bool => $c['status'] === 'PASS');

        return [
            'is_ready' => count($passed) === count($required),
            'passed_count' => count($passed),
            'total_required' => count($required),
            'technical_passed_count' => count($technicalPassed),
            'technical_total' => count($technicalRequired),
            'owner_activated' => $activationOk,
            'component_statuses' => $componentStatuses,
            'market_session' => $marketSession,
            'history_summary' => [
                'total_genuine_candles' => $totalGenuine,
                'completed_genuine_candles' => $totalCompletedGenuine,
                'ready_instruments' => $readyCount,
                'total_watchlist' => $totalWatchlistCount,
                'required_bars' => $requiredBars,
            ],
            'history_matrix' => $historyMatrix,
            'queue_health' => [
                'connection' => (string) config('queue.default'),
                'pending_jobs' => $pendingJobs,
                'oldest_pending_age_seconds' => $oldestPendingAgeSec,
                'failed_jobs' => $failedJobs,
                'worker_fresh' => $workerFresh,
                'last_worker_completed_at' => $workerBeat?->last_finished_at?->timezone($tz)->format('d M Y, H:i:s \I\S\T'),
                'diagnostic_id' => $queueSummary['diagnostic_id'] ?? null,
            ],
            'blockers' => $blockers,
            'checks' => $checks,
        ];
    }

    /**
     * @return array{total_genuine: int, completed_valid: int, missing_bars: int, last_completed_at: ?string}
     */
    private function countInstrumentTimeframeHistory(int $instrumentId, string $timeframe, int $requiredBars): array
    {
        $totalGenuine = MarketCandle::query()
            ->where('instrument_id', $instrumentId)
            ->where('timeframe', $timeframe)
            ->where('is_demo', false)
            ->count();

        $completedQuery = MarketCandle::query()
            ->where('instrument_id', $instrumentId)
            ->where('timeframe', $timeframe)
            ->where('is_demo', false)
            ->where('is_completed', true)
            ->where(function ($q): void {
                $q->whereNull('quality_status')->orWhere('quality_status', 'VALID');
            });

        $completedValid = (clone $completedQuery)->count();
        $lastTime = (clone $completedQuery)->max('candle_time');

        return [
            'total_genuine' => $totalGenuine,
            'completed_valid' => $completedValid,
            'missing_bars' => max(0, $requiredBars - $completedValid),
            'last_completed_at' => $lastTime ? (string) $lastTime : null,
        ];
    }
}
