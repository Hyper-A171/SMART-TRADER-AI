<?php

namespace App\Services\MarketData;

use App\Models\MarketDataProviderConnection;
use App\Models\MarketDataQualityLog;
use App\Models\MarketQuote;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

class MarketDataHealthService
{
    public function __construct(
        private readonly MarketDataProviderManager $providerManager,
        private readonly MarketDataAccessService $accessService,
    ) {}

    public function getPrimaryConnection(): ?MarketDataProviderConnection
    {
        if (! Schema::hasTable('market_data_provider_connections')) {
            return null;
        }

        $code = strtolower((string) config('trading.market_data.primary_provider', 'upstox'));

        return MarketDataProviderConnection::query()
            ->where('provider_code', $code)
            ->first();
    }

    /**
     * Build safe UI/telemetry snapshot for Market Data Connection Center & Dashboard Agent Control Center.
     * NEVER exposes secrets or raw credentials.
     *
     * @return array<string, mixed>
     */
    public function getHealthSnapshot(): array
    {
        $code = strtolower((string) config('trading.market_data.primary_provider', 'upstox'));
        $conn = $this->getPrimaryConnection();
        $provider = $this->providerManager->provider($code);
        $caps = $provider->capabilities();

        $tokenExpired = $conn?->isTokenExpired() ?? false;
        $warningDays = (int) config('trading.market_data.token_expiry_warning_days', 14);
        $expiringSoon = $conn?->isTokenExpiringSoon($warningDays) ?? false;
        $daysUntilExpiry = $conn?->token_expires_at !== null
            ? (int) floor(Carbon::now()->diffInDays($conn->token_expires_at, false))
            : null;
        $inCooldown = $conn?->isInCooldown() ?? false;

        $status = match (true) {
            $conn === null || ! $conn->is_enabled => 'NOT_CONNECTED',
            $tokenExpired => 'TOKEN_EXPIRED',
            $inCooldown => 'RATE_LIMITED',
            default => $conn->connection_status,
        };

        $latestQuote = Schema::hasTable('market_quotes')
            ? MarketQuote::query()->where('provider_code', $code)->latest('received_at')->first()
            : null;

        $feedMode = match (true) {
            $status !== 'CONNECTED' => 'DISCONNECTED',
            $latestQuote === null => 'REST_POLLING',
            default => $latestQuote->currentFreshness(),
        };

        $qualityIssuesToday = Schema::hasTable('market_data_quality_logs')
            ? MarketDataQualityLog::query()->where('detected_at', '>=', Carbon::now()->startOfDay())->count()
            : 0;
        $timestampAnomalies = $this->detectHistoricalTimestampAnomalies($code);

        $rawAuthMode = strtolower((string) ($conn?->auth_mode ?? config('trading.market_data.default_auth_mode', 'analytics_token')));
        $safeAuthMode = in_array($rawAuthMode, ['analytics_token', 'oauth2', 'token'], true) ? $rawAuthMode : 'analytics_token';

        return [
            'provider_code' => $code,
            'display_name' => $conn?->display_name ?? 'Upstox Analytics Token / Market Data (NSE Read-Only)',
            'connection_status' => $status,
            'is_usable' => ($conn?->isConnectedAndUsable() ?? false) && ! $inCooldown,
            'auth_mode' => $safeAuthMode,
            'access_mode' => $this->accessService->accessMode(),
            'owner_user_id' => $conn?->owner_user_id ?? $conn?->updated_by,
            'token_expires_at' => $conn?->token_expires_at?->toIso8601String(),
            'token_expired' => $tokenExpired,
            'is_expiring_soon' => $expiringSoon,
            'days_until_expiry' => $daysUntilExpiry,
            'cooldown_until' => $conn?->cooldown_until?->toIso8601String(),
            'in_cooldown' => $inCooldown,
            'entitlement_status' => $conn?->entitlement_status ?? 'UNKNOWN',
            'feed_mode' => $feedMode,
            'last_synced_at' => $conn?->last_synced_at?->toIso8601String(),
            'last_quote_at' => $conn?->last_quote_at?->toIso8601String(),
            'last_completed_candle_at' => $conn?->last_completed_candle_at?->toIso8601String(),
            'api_error_count' => (int) ($conn?->api_error_count ?? 0),
            'rate_limit_remaining' => $conn?->rate_limit_remaining,
            'rate_limit_reset_at' => $conn?->rate_limit_reset_at?->toIso8601String(),
            'websocket_status' => $conn?->websocket_status ?? 'UNAVAILABLE_ON_SHARED_HOSTING',
            'last_latency_ms' => $conn?->last_latency_ms,
            'last_error' => $conn?->last_error,
            'quality_issues_today' => $qualityIssuesToday,
            'timestamp_anomalies' => $timestampAnomalies,
            'capabilities' => $caps,
        ];
    }

    /**
     * Read-only detector for legacy timezone mismatches where stored exchange_timestamp exceeds received_at.
     * Never modifies existing database records.
     *
     * @return array{count: int, symbols: array<int, string>}
     */
    public function detectHistoricalTimestampAnomalies(?string $providerCode = null): array
    {
        if (! Schema::hasTable('market_quotes')) {
            return ['count' => 0, 'symbols' => []];
        }

        $query = MarketQuote::query()
            ->with('instrument:id,symbol')
            ->whereNotNull('exchange_timestamp')
            ->whereNotNull('received_at')
            ->whereColumn('exchange_timestamp', '>', 'received_at');

        if ($providerCode !== null && $providerCode !== '') {
            $query->where('provider_code', strtolower($providerCode));
        }

        $rows = $query->get();

        return [
            'count' => $rows->count(),
            'symbols' => $rows
                ->map(static fn (MarketQuote $q): ?string => $q->instrument?->symbol)
                ->filter()
                ->unique()
                ->values()
                ->all(),
        ];
    }
}
