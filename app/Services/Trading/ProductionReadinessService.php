<?php

namespace App\Services\Trading;

use App\Models\AutomationHeartbeat;
use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\MarketDataProviderConnection;
use App\Models\MarketQuote;
use App\Models\PaperPortfolio;
use App\Services\MarketData\MarketDataAccessService;
use App\Services\MarketData\MarketDataHealthService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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

        // 3. Watchlist mapping & fresh non-demo quotes
        $mappedCount = Instrument::query()->active()->watchlist()->whereNotNull('provider_instrument_id')->count();
        $latestQuote = Schema::hasTable('market_quotes')
            ? MarketQuote::query()->where('is_demo', false)->latest('received_at')->first()
            : null;
        $maxAge = (int) config('trading.market_data.max_quote_age_seconds', 120);
        $quoteFresh = $latestQuote !== null
            && ! in_array($latestQuote->freshness_status, ['STALE', 'UNAVAILABLE', 'DISCONNECTED'], true)
            && $latestQuote->received_at !== null
            && $latestQuote->received_at->gte(Carbon::now()->subSeconds($maxAge));
        $quotesOk = $mappedCount > 0 && $quoteFresh;
        $quotesDetail = $mappedCount === 0
            ? 'No NSE watchlist instruments mapped to provider instrument keys yet (run Sync Instruments).'
            : ($latestQuote === null
                ? sprintf('%d watchlist instrument(s) mapped, but zero genuine quotes fetched yet.', $mappedCount)
                : sprintf('Mapped: %d | Latest quote: %s (%s).', $mappedCount, $latestQuote->freshness_status, $latestQuote->received_at?->timezone($tz)->format('d M H:i:s')));

        // 4. Indicator history depth (minimum 35 completed non-demo bars on at least 1 mapped stock)
        $historyCount = 0;
        $firstMapped = Instrument::query()->active()->watchlist()->whereNotNull('provider_instrument_id')->first();
        if ($firstMapped !== null) {
            $historyCount = MarketCandle::query()
                ->where('instrument_id', $firstMapped->id)
                ->where('is_demo', false)
                ->where('is_completed', true)
                ->count();
        }
        $historyOk = $historyCount >= 35;
        $historyDetail = $historyOk
            ? sprintf('%s has %d completed non-demo candle(s) ready for strategy warmup.', $firstMapped?->symbol ?? 'NSE', $historyCount)
            : sprintf('Only %d completed non-demo candle(s) stored (need >= 35; run Historical Backfill).', $historyCount);

        // 5. MySQL database verification
        $mysqlRecorded = Cache::get('readiness:mysql_verified_at');
        $mysqlOk = $driver === 'mysql' && ($mysqlRecorded !== null || Schema::hasTable('market_data_provider_connections'));
        $mysqlStatus = $driver === 'mysql' ? ($mysqlRecorded !== null ? 'PASS' : 'PARTIAL') : 'ACTION_REQUIRED';
        $mysqlDetail = $driver === 'mysql'
            ? sprintf('Running MySQL driver.%s', $mysqlRecorded ? ' Verified at '.$mysqlRecorded.'.' : ' Run php artisan test --group=mysql-concurrency on smart_trader_ai_test.')
            : sprintf('Current driver is "%s"; production readiness requires MySQL 8.x/InnoDB + concurrency test pass.', $driver);

        // 6. Scheduler & Queue worker heartbeats
        $monitorBeat = Schema::hasTable('automation_heartbeats')
            ? AutomationHeartbeat::query()->where('runner_key', 'monitor')->first()
            : null;
        $schedOk = $monitorBeat !== null && $monitorBeat->last_finished_at !== null && $monitorBeat->last_finished_at->gte(Carbon::now()->subMinutes(5));
        $failedJobs = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;
        $queueOk = $failedJobs === 0 && config('queue.default') !== null;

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
                'required' => true,
                'detail' => $authDetail,
                'action' => 'Save valid 1-year Analytics Token and click Test Connection.',
            ],
            [
                'key' => 'owner_licensing',
                'label' => 'Private OWNER_ONLY Data Licensing',
                'status' => $ownerStatus,
                'required' => true,
                'detail' => $ownerDetail,
                'action' => 'Ensure MARKET_DATA_ACCESS_MODE=OWNER_ONLY and save token as owner.',
            ],
            [
                'key' => 'fresh_quotes',
                'label' => 'NSE Mapping & Fresh Quotes',
                'status' => $quotesOk ? 'PASS' : 'ACTION_REQUIRED',
                'required' => true,
                'detail' => $quotesDetail,
                'action' => 'Run Sync NSE Instruments and Refresh Quotes during/after session.',
            ],
            [
                'key' => 'indicator_history',
                'label' => 'Indicator Historical Candles (>= 35 bars)',
                'status' => $historyOk ? 'PASS' : 'ACTION_REQUIRED',
                'required' => true,
                'detail' => $historyDetail,
                'action' => 'Backfill 15m and 1d historical candles from /settings/integrations.',
            ],
            [
                'key' => 'mysql_concurrency',
                'label' => 'MySQL 8.4 Migration & Concurrency',
                'status' => $mysqlStatus,
                'required' => true,
                'detail' => $mysqlDetail,
                'action' => 'Run php artisan test --group=mysql-concurrency on isolated smart_trader_ai_test.',
            ],
            [
                'key' => 'scheduler_heartbeat',
                'label' => 'Scheduler Heartbeat (1m / 15m / 15:40 IST)',
                'status' => $schedOk ? 'PASS' : 'ACTION_REQUIRED',
                'required' => true,
                'detail' => $schedOk
                    ? 'Last monitor beat: '.$monitorBeat->last_finished_at->timezone($tz)->format('d M H:i:s IST')
                    : 'No recent 5-minute scheduler heartbeat recorded; configure Hostinger 1-minute cron.',
                'action' => 'Configure * * * * * php artisan schedule:run on Hostinger.',
            ],
            [
                'key' => 'queue_worker',
                'label' => 'Laravel Queue Worker Health',
                'status' => $queueOk ? 'PASS' : 'ACTION_REQUIRED',
                'required' => true,
                'detail' => sprintf('Connection: %s | Failed jobs: %d.', (string) config('queue.default'), $failedJobs),
                'action' => 'Run php artisan queue:work --stop-when-empty via cron/worker and clear failed jobs.',
            ],
            [
                'key' => 'risk_paper_safety',
                'label' => 'Paper-Only & Risk Bounds (₹1,000 / 1% / 3%)',
                'status' => $riskOk ? 'PASS' : 'BLOCKED',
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
                'required' => true,
                'detail' => $emergencyOk ? 'Emergency stop clear and armed cleanly.' : 'An emergency stop is currently active.',
                'action' => 'Clear emergency stop intentionally only after reviewing open positions.',
            ],
            [
                'key' => 'owner_activation',
                'label' => 'Explicit Owner Environment Activation',
                'status' => $activationOk ? 'PASS' : 'ACTION_REQUIRED',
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
                'required' => false,
                'detail' => $tvEnabled
                    ? 'Optional webhooks enabled (Shadow Mode: '.(config('trading.webhook.shadow_mode', true) ? 'ON' : 'OFF').').'
                    : 'Disabled by default (free core system uses Lightweight Charts + internal engine with ₹0 cost).',
                'action' => 'No action required for Free-First operation.',
            ],
        ];

        $required = array_filter($checks, fn (array $c): bool => $c['required']);
        $passed = array_filter($required, fn (array $c): bool => $c['status'] === 'PASS');
        $blockers = array_values(array_map(
            fn (array $c): string => $c['label'].': '.$c['detail'],
            array_filter($required, fn (array $c): bool => $c['status'] !== 'PASS')
        ));

        return [
            'is_ready' => count($passed) === count($required),
            'passed_count' => count($passed),
            'total_required' => count($required),
            'blockers' => $blockers,
            'checks' => $checks,
        ];
    }
}
