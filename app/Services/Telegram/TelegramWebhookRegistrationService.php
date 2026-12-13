<?php

namespace App\Services\Telegram;

use App\Services\Trading\ProductionReadinessService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registers and idempotently auto-syncs Telegram webhooks ONLY after checking:
 * - Zero pending migrations + Telegram schema tables present
 * - Queue worker verified HEALTHY
 * - Paper-only safeguards (real trading permanently disabled)
 * - Valid bot token + >= 16-char webhook secret
 * - Public HTTPS URL and explicit production opt-in when APP_ENV=production
 */
class TelegramWebhookRegistrationService
{
    public function __construct(
        private readonly ProductionReadinessService $readinessService,
        private readonly TelegramApiClient $apiClient,
    ) {}

    /**
     * Evaluate local-only prerequisites (blocks production env, production hosts, and u223765582_sta_trader).
     *
     * @return array{
     *     ready: bool,
     *     target_url: ?string,
     *     target_host: ?string,
     *     blockers: array<int, string>,
     *     checks: array<string, array{ok: bool, status: string, detail: string}>
     * }
     */
    public function assessLocalRegistrationReadiness(?string $candidateUrl = null): array
    {
        return $this->evaluateReadiness($candidateUrl, allowProduction: false);
    }

    /**
     * Evaluate prerequisites across local or explicitly opted-in production environments.
     *
     * @return array{
     *     ready: bool,
     *     target_url: ?string,
     *     target_host: ?string,
     *     blockers: array<int, string>,
     *     checks: array<string, array{ok: bool, status: string, detail: string}>
     * }
     */
    public function evaluateReadiness(?string $candidateUrl = null, bool $allowProduction = false): array
    {
        $blockers = [];
        $checks = [];

        // 1. Environment & Paper-only safety invariants
        $isProdEnv = app()->isProduction() || strtolower((string) config('app.env', 'local')) === 'production';
        $prodOptIn = $allowProduction && (bool) config('telegram.allow_production_webhook_registration', false);
        $paperOnly = config('trading.paper_only', true) === true
            && config('trading.real_trading_enabled', false) === false;
        $debugSafeInProd = ! $isProdEnv || config('app.debug', false) === false;

        $envOk = $paperOnly && $debugSafeInProd && (! $isProdEnv || $prodOptIn);
        $envDetail = match (true) {
            ! $paperOnly => 'Paper-only safety flags out of bounds.',
            $isProdEnv && ! $prodOptIn => 'Production webhook registration is disabled (requires TELEGRAM_ALLOW_PRODUCTION_WEBHOOK=true).',
            $isProdEnv && ! $debugSafeInProd => 'APP_DEBUG must be false in production before registering Telegram webhook.',
            $isProdEnv => 'Production opt-in active (APP_DEBUG=false, TRADING_PAPER_ONLY=true, real trading disabled).',
            default => 'Non-production environment with TRADING_PAPER_ONLY=true and real trading disabled.',
        };

        $checks['non_production_paper_safety'] = [
            'ok' => $envOk,
            'status' => $envOk ? 'PASS' : 'BLOCKED',
            'detail' => $envDetail,
        ];
        if (! $envOk) {
            $blockers[] = $envDetail;
        }

        // 2. Database readiness & pending migrations
        $readiness = $this->readinessService->evaluate();
        $statuses = $readiness['component_statuses'] ?? [];
        $checkMap = [];
        foreach ($readiness['checks'] ?? [] as $item) {
            $checkMap[$item['key']] = $item;
        }

        $dbDriver = DB::connection()->getDriverName();
        $dbName = (string) DB::connection()->getDatabaseName();
        $blockedHostDbInLocal = ! $prodOptIn && $dbName === 'u223765582_sta_trader';
        $migrationsHealthy = ($statuses['database_migrations'] ?? 'FAILED') === 'HEALTHY';

        $tgTablesReady = false;
        if ($migrationsHealthy) {
            $tgTablesReady = Schema::hasTable('telegram_links')
                && Schema::hasTable('telegram_link_tokens')
                && Schema::hasTable('telegram_webhook_updates')
                && Schema::hasTable('telegram_notification_logs');
        }

        $dbMigrationOk = $migrationsHealthy && $tgTablesReady && ! $blockedHostDbInLocal;
        $checks['database_and_migrations'] = [
            'ok' => $dbMigrationOk,
            'status' => $dbMigrationOk ? 'PASS' : 'BLOCKED',
            'detail' => $blockedHostDbInLocal
                ? sprintf('Active DB "%s" (%s) is the protected production schema; switch to an isolated local DB before local webhook registration.', $dbName, $dbDriver)
                : ($migrationsHealthy && $tgTablesReady
                    ? sprintf('DB "%s" (%s) connected with zero pending migrations and all Telegram tables applied.', $dbName, $dbDriver)
                    : ($checkMap['database_migrations']['detail'] ?? 'Database migrations or Telegram tables are pending.')),
        ];
        if (! $dbMigrationOk) {
            $blockers[] = $checks['database_and_migrations']['detail'];
        }

        // 3. Queue worker verification
        $queueHealth = (string) ($statuses['queue_worker'] ?? 'NOT_VERIFIED');
        $queueConnection = (string) config('queue.default', 'sync');
        $queueOk = $queueConnection === 'sync' || $queueHealth === 'HEALTHY';
        $checks['queue_worker'] = [
            'ok' => $queueOk,
            'status' => $queueOk ? 'PASS' : 'BLOCKED',
            'detail' => $queueOk
                ? sprintf('Queue connection "%s" verified (%s).', $queueConnection, $queueHealth)
                : ($checkMap['queue_worker']['detail'] ?? 'Queue worker has not verified execution yet.'),
        ];
        if (! $queueOk) {
            $blockers[] = $checks['queue_worker']['detail'];
        }

        // 4. Bot configuration (enabled, token, webhook secret — never exposing secrets)
        $enabled = (bool) config('telegram.enabled', false);
        $hasToken = trim((string) config('telegram.bot_token', '')) !== '';
        $secret = trim((string) config('telegram.webhook_secret', ''));
        $hasValidSecret = strlen($secret) >= 16;
        $configOk = $enabled && $hasToken && $hasValidSecret;

        $configProblems = [];
        if (! $enabled) {
            $configProblems[] = 'TELEGRAM_ENABLED=false';
        }
        if (! $hasToken) {
            $configProblems[] = 'TELEGRAM_BOT_TOKEN missing';
        }
        if (! $hasValidSecret) {
            $configProblems[] = 'TELEGRAM_WEBHOOK_SECRET missing or < 16 chars';
        }

        $checks['telegram_credentials'] = [
            'ok' => $configOk,
            'status' => $configOk ? 'PASS' : 'BLOCKED',
            'detail' => $configOk
                ? 'Telegram enabled with configured bot token and webhook secret.'
                : 'Telegram config incomplete: '.implode('; ', $configProblems).'.',
        ];
        if (! $configOk) {
            $blockers[] = $checks['telegram_credentials']['detail'];
        }

        // 5. Public HTTPS URL validation (auto-derives APP_URL fallback ONLY when explicit production mode active)
        $rawCandidate = trim((string) ($candidateUrl ?? config('telegram.webhook_url', '')));
        if ($rawCandidate === '' && $isProdEnv && $prodOptIn) {
            $rawCandidate = rtrim((string) config('app.url', ''), '/');
        }

        $normalized = $this->normalizeWebhookUrl($rawCandidate);
        $urlAssessment = $this->validateWebhookUrl($normalized, allowProductionHosts: $prodOptIn);
        $checks['https_webhook_url'] = [
            'ok' => $urlAssessment['ok'],
            'status' => $urlAssessment['ok'] ? 'PASS' : 'BLOCKED',
            'detail' => $urlAssessment['detail'],
        ];
        if (! $urlAssessment['ok']) {
            $blockers[] = $urlAssessment['detail'];
        }

        return [
            'ready' => $blockers === [],
            'target_url' => $urlAssessment['ok'] ? $normalized : null,
            'target_host' => $urlAssessment['host'],
            'blockers' => $blockers,
            'checks' => $checks,
        ];
    }

    /**
     * Register local webhook ONLY if all readiness gates pass.
     *
     * @return array{
     *     registered: bool,
     *     status: string,
     *     assessment: array<string, mixed>,
     *     webhook_info: ?array<string, mixed>
     * }
     */
    public function registerIfReady(?string $candidateUrl = null, bool $dryRun = false): array
    {
        $assessment = $this->assessLocalRegistrationReadiness($candidateUrl);
        if (! $assessment['ready'] || $assessment['target_url'] === null) {
            return [
                'registered' => false,
                'status' => 'BLOCKED',
                'assessment' => $assessment,
                'webhook_info' => null,
            ];
        }

        if ($dryRun) {
            return [
                'registered' => false,
                'status' => 'DRY_RUN_READY',
                'assessment' => $assessment,
                'webhook_info' => null,
            ];
        }

        $secret = trim((string) config('telegram.webhook_secret', ''));
        $this->apiClient->setWebhook($assessment['target_url'], $secret);
        $webhookInfo = $this->apiClient->getWebhookInfo();

        return [
            'registered' => true,
            'status' => 'REGISTERED',
            'assessment' => $assessment,
            'webhook_info' => $webhookInfo,
        ];
    }

    /**
     * Idempotently auto-sync Telegram webhook (for scheduled health or post-deploy use) without
     * hammering Telegram setWebhook if already synced cleanly to the same healthy host.
     *
     * @return array{
     *     registered: bool,
     *     status: string,
     *     assessment: array<string, mixed>,
     *     webhook_info: ?array<string, mixed>
     * }
     */
    public function ensureWebhookSynced(
        ?string $candidateUrl = null,
        bool $allowProduction = false,
        bool $force = false,
        bool $dryRun = false,
    ): array {
        $lock = Cache::lock('telegram:webhook-sync', 30);
        if (! $lock->get()) {
            $assessment = $this->evaluateReadiness($candidateUrl, $allowProduction);

            return [
                'registered' => false,
                'status' => 'LOCKED_SKIPPED',
                'assessment' => $assessment,
                'webhook_info' => null,
            ];
        }

        try {
            $assessment = $this->evaluateReadiness($candidateUrl, $allowProduction);
            if (! $assessment['ready'] || $assessment['target_url'] === null) {
                return [
                    'registered' => false,
                    'status' => 'BLOCKED',
                    'assessment' => $assessment,
                    'webhook_info' => null,
                ];
            }

            if ($dryRun) {
                return [
                    'registered' => false,
                    'status' => 'DRY_RUN_READY',
                    'assessment' => $assessment,
                    'webhook_info' => null,
                ];
            }

            $currentInfo = $this->apiClient->getWebhookInfo();
            $matchesHost = ($currentInfo['has_webhook_url'] ?? false) === true
                && strtolower((string) ($currentInfo['webhook_host'] ?? '')) === strtolower((string) $assessment['target_host'])
                && ($currentInfo['webhook_scheme'] ?? '') === 'https'
                && ($currentInfo['last_error_message'] ?? null) === null;

            if ($matchesHost && ! $force) {
                return [
                    'registered' => true,
                    'status' => 'ALREADY_SYNCED',
                    'assessment' => $assessment,
                    'webhook_info' => $currentInfo,
                ];
            }

            $secret = trim((string) config('telegram.webhook_secret', ''));
            $this->apiClient->setWebhook($assessment['target_url'], $secret);
            $updatedInfo = $this->apiClient->getWebhookInfo();

            return [
                'registered' => true,
                'status' => 'REGISTERED',
                'assessment' => $assessment,
                'webhook_info' => $updatedInfo,
            ];
        } finally {
            $lock->release();
        }
    }

    private function normalizeWebhookUrl(string $raw): string
    {
        $trimmed = rtrim(trim($raw), '/');
        if ($trimmed === '') {
            return '';
        }

        if (str_ends_with(strtolower($trimmed), '/api/webhooks/telegram')) {
            return $trimmed;
        }

        $parsed = parse_url($trimmed);
        $path = is_array($parsed) ? (string) ($parsed['path'] ?? '') : '';
        if ($path === '' || $path === '/') {
            return $trimmed.'/api/webhooks/telegram';
        }

        return $trimmed;
    }

    /**
     * @return array{ok: bool, host: ?string, detail: string}
     */
    private function validateWebhookUrl(string $url, bool $allowProductionHosts = false): array
    {
        if ($url === '') {
            return [
                'ok' => false,
                'host' => null,
                'detail' => 'No HTTPS webhook URL configured (pass --url=https://<host> or set TELEGRAM_WEBHOOK_URL).',
            ];
        }

        $parsed = parse_url($url);
        if (! is_array($parsed) || empty($parsed['scheme']) || empty($parsed['host'])) {
            return [
                'ok' => false,
                'host' => null,
                'detail' => 'Webhook URL is malformed.',
            ];
        }

        $scheme = strtolower((string) $parsed['scheme']);
        $host = strtolower((string) $parsed['host']);

        if ($scheme !== 'https') {
            return [
                'ok' => false,
                'host' => $host,
                'detail' => sprintf('Webhook URL scheme "%s" rejected; Telegram requires public HTTPS.', $scheme),
            ];
        }

        if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true)) {
            return [
                'ok' => false,
                'host' => $host,
                'detail' => sprintf('Host "%s" is local-only and unreachable by Telegram; use an HTTPS tunnel or domain.', $host),
            ];
        }

        if (! $allowProductionHosts) {
            $blockedProdHosts = array_map(
                static fn (string $h): string => strtolower(trim($h)),
                (array) config('telegram.blocked_production_hosts', ['sta.techdwar.com'])
            );
            if (in_array($host, $blockedProdHosts, true)) {
                return [
                    'ok' => false,
                    'host' => $host,
                    'detail' => sprintf('Refusing webhook registration against production host "%s" without explicit production opt-in.', $host),
                ];
            }
        }

        if (! str_ends_with(strtolower((string) ($parsed['path'] ?? '')), '/api/webhooks/telegram')) {
            return [
                'ok' => false,
                'host' => $host,
                'detail' => 'Webhook URL path must end with /api/webhooks/telegram.',
            ];
        }

        return [
            'ok' => true,
            'host' => $host,
            'detail' => sprintf('Valid public HTTPS webhook target (%s/api/webhooks/telegram).', $host),
        ];
    }
}
