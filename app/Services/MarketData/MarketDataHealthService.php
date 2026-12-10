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
        $status = match (true) {
            $conn === null || ! $conn->is_enabled => 'NOT_CONNECTED',
            $tokenExpired => 'TOKEN_EXPIRED',
            default => $conn->connection_status,
        };

        $latestQuote = Schema::hasTable('market_quotes')
            ? MarketQuote::query()->where('provider_code', $code)->latest('received_at')->first()
            : null;

        $qualityIssuesToday = Schema::hasTable('market_data_quality_logs')
            ? MarketDataQualityLog::query()->where('detected_at', '>=', Carbon::now()->startOfDay())->count()
            : 0;

        return [
            'provider_code' => $code,
            'display_name' => $conn?->display_name ?? 'Upstox API v2 (NSE Read-Only)',
            'connection_status' => $status,
            'is_usable' => $conn?->isConnectedAndUsable() ?? false,
            'auth_mode' => $conn?->auth_mode ?? 'oauth2',
            'token_expires_at' => $conn?->token_expires_at?->toIso8601String(),
            'token_expired' => $tokenExpired,
            'entitlement_status' => $conn?->entitlement_status ?? 'UNKNOWN',
            'feed_mode' => $latestQuote?->freshness_status ?? ($status === 'CONNECTED' ? 'REST_POLLING' : 'DISCONNECTED'),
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
            'capabilities' => $caps,
        ];
    }
}
