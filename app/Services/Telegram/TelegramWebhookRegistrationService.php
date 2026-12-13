<?php

namespace App\Services\Telegram;

use App\Services\Trading\ProductionReadinessService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registers Telegram webhooks ONLY for non-production local development tunnels
 * after verifying zero pending migrations, verified queue-worker health, paper-only safety flags,
 * valid bot token + webhook secret, and public HTTPS URL constraints.
 */
class TelegramWebhookRegistrationService
{
    public function __construct(
        private readonly ProductionReadinessService $readinessService,
        private readonly TelegramApiClient $apiClient,
    ) {}

    /**
     * Evaluate all prerequisites before any Telegram setWebhook API call is allowed.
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
        $blockers = [];
        $checks = [];

        // 1. Non-production environment & paper-only safety invariants
        $isProdEnv = app()->isProduction() || strtolower((string) config('app.env', 'local')) === 'production';
        $paperOnly = config('trading.paper_only', true) === true
            && config('trading.real_trading_enabled', false) === false;
        $nonProdOk = ! $isProdEnv && $paperOnly;

        $checks['non_production_paper_safety'] = [
            'ok' => $nonProdOk,
            'status' => $nonProdOk ? 'PASS' : 'BLOCKED',
            'detail' => $isProdEnv
                ? 'Refusing automatic webhook registration in production environment.'
                : ($paperOnly ? 'Non-production environment with TRADING_PAPER_ONLY=true and real trading disabled.' : 'Paper-only safety flags out of bounds.'),
        ];
        if (! $nonProdOk) {
            $blockers[] = $checks['non_production_paper_safety']['detail'];
        }

        // 2. Database readiness & pending migrations (via ProductionReadinessService + Telegram tables check)
        $readiness = $this->readinessService->evaluate();
        $statuses = $readiness['component_statuses'] ?? [];
        $checkMap = [];
        foreach ($readiness['checks'] ?? [] as $item) {
            $checkMap[$item['key']] = $item;
        }

        $dbDriver = DB::connection()->getDriverName();
        $dbName = (string) DB::connection()->getDatabaseName();
        $isProtectedHostDb = $dbName === 'u223765582_sta_trader';
        $migrationsHealthy = ($statuses['database_migrations'] ?? 'FAILED') === 'HEALTHY';

        $tgTablesReady = false;
        if ($migrationsHealthy) {
            $tgTablesReady = Schema::hasTable('telegram_links')
                && Schema::hasTable('telegram_link_tokens')
                && Schema::hasTable('telegram_webhook_updates')
                && Schema::hasTable('telegram_notification_logs');
        }

        $dbMigrationOk = $migrationsHealthy && $tgTablesReady && ! $isProtectedHostDb;
        $checks['database_and_migrations'] = [
            'ok' => $dbMigrationOk,
            'status' => $dbMigrationOk ? 'PASS' : 'BLOCKED',
            'detail' => $isProtectedHostDb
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

        // 5. Public local-tunnel HTTPS URL check & production domain guard
        $normalized = $this->normalizeWebhookUrl($candidateUrl ?? (string) config('telegram.webhook_url', ''));
        $urlAssessment = $this->validateLocalTunnelWebhookUrl($normalized);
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
     * Automatically register the Telegram webhook ONLY if all local readiness gates pass.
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
    private function validateLocalTunnelWebhookUrl(string $url): array
    {
        if ($url === '') {
            return [
                'ok' => false,
                'host' => null,
                'detail' => 'No HTTPS tunnel URL configured (pass --url=https://<tunnel-host> or set TELEGRAM_WEBHOOK_URL).',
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
                'detail' => sprintf('Host "%s" is local-only and unreachable by Telegram; use an HTTPS tunnel host.', $host),
            ];
        }

        $blockedProdHosts = array_map(
            static fn (string $h): string => strtolower(trim($h)),
            (array) config('telegram.blocked_production_hosts', ['sta.techdwar.com'])
        );
        if (in_array($host, $blockedProdHosts, true)) {
            return [
                'ok' => false,
                'host' => $host,
                'detail' => sprintf('Refusing webhook registration against production host "%s".', $host),
            ];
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
            'detail' => sprintf('Valid local HTTPS webhook target (%s/api/webhooks/telegram).', $host),
        ];
    }
}
