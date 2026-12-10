<?php

namespace App\Http\Middleware;

use App\Models\MarketDataProviderConnection;
use App\Models\TradingViewWebhookEvent;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * TradingView webhook authentication middleware supporting:
 * - NATIVE_SECRET mode: TradingView alert JSON body secret authentication (since TradingView alerts do not support custom HTTP headers),
 *   combined with optional TradingView IP allowlist, timestamp skew check, size limit, and event_id replay protection.
 * - HMAC_RELAY mode: Full X-Webhook-Signature / X-Webhook-Timestamp / X-Webhook-Nonce HMAC-SHA256 verification via trusted relay.
 */
class VerifyTradingViewWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('trading.webhook.enabled', false)) {
            $dbEnabled = Schema::hasTable('market_data_provider_connections')
                ? (bool) MarketDataProviderConnection::query()->where('provider_code', 'tradingview_webhook')->value('is_enabled')
                : false;

            if (! $dbEnabled) {
                return response()->json(['error' => 'TradingView webhooks are disabled.'], 403);
            }
        }

        $maxBytes = (int) config('trading.webhook.max_payload_bytes', 16384);
        $rawBody = $request->getContent();
        if (strlen($rawBody) > $maxBytes) {
            $this->logRejected($request, 'NATIVE_SECRET', 'Payload exceeds maximum allowed size.', 413);

            return response()->json(['error' => 'Payload exceeds maximum allowed size.'], 413);
        }

        if ((bool) config('trading.webhook.enforce_ip_allowlist', false)) {
            $allowedIps = (array) config('trading.webhook.allowed_ips', []);
            if ($allowedIps !== [] && ! in_array((string) $request->ip(), $allowedIps, true)) {
                $this->logRejected($request, 'NATIVE_SECRET', 'Untrusted source IP: '.(string) $request->ip(), 403);

                return response()->json(['error' => 'Unauthorized webhook source IP.'], 403);
            }
        }

        $authMode = strtoupper((string) config('trading.webhook.auth_mode', 'NATIVE_SECRET'));
        $secret = $this->resolveWebhookSecret();

        if ($secret === '') {
            return response()->json(['error' => 'Webhook secret is not configured.'], 500);
        }

        if ($authMode === 'HMAC_RELAY' || $request->hasHeader((string) config('trading.webhook.signature_header', 'X-Webhook-Signature'))) {
            return $this->verifyHmacRelay($request, $next, $secret, $rawBody);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            $this->logRejected($request, 'NATIVE_SECRET', 'Malformed JSON webhook payload.', 400);

            return response()->json(['error' => 'Malformed JSON payload.'], 400);
        }

        $providedSecret = (string) ($payload['secret'] ?? '');
        if ($providedSecret === '' || ! hash_equals($secret, $providedSecret)) {
            $this->logRejected($request, 'NATIVE_SECRET', 'Invalid or missing webhook secret.', 401, $payload);

            return response()->json(['error' => 'Invalid or missing webhook secret.'], 401);
        }

        $tsRaw = $payload['alert_timestamp'] ?? $payload['timestamp'] ?? null;
        if ($tsRaw !== null && $tsRaw !== '') {
            try {
                $tsUnix = is_numeric($tsRaw)
                    ? ((int) $tsRaw > 1000000000000 ? intdiv((int) $tsRaw, 1000) : (int) $tsRaw)
                    : Carbon::parse((string) $tsRaw)->timestamp;
                $maxAge = (int) config('trading.webhook.max_age_seconds', 120);
                if (abs(time() - $tsUnix) > $maxAge) {
                    $this->logRejected($request, 'NATIVE_SECRET', 'Webhook timestamp expired or outside skew window.', 401, $payload);

                    return response()->json(['error' => 'Webhook timestamp expired or outside tolerance window.'], 401);
                }
            } catch (\Throwable) {
                $this->logRejected($request, 'NATIVE_SECRET', 'Malformed alert timestamp.', 401, $payload);

                return response()->json(['error' => 'Malformed alert timestamp.'], 401);
            }
        }

        $eventId = trim((string) ($payload['event_id'] ?? ''));
        if ($eventId !== '') {
            $replayTtl = (int) config('trading.webhook.replay_cache_ttl_seconds', 300);
            $cacheKey = 'tv:event:'.hash('sha256', $eventId);
            if (! Cache::add($cacheKey, true, $replayTtl)) {
                $this->logRejected($request, 'NATIVE_SECRET', 'Duplicate / replayed TradingView event_id.', 409, $payload);

                return response()->json(['error' => 'Duplicate event_id detected.'], 409);
            }
        }

        $request->attributes->set('tv_auth_mode', 'NATIVE_SECRET');

        return $next($request);
    }

    private function verifyHmacRelay(Request $request, Closure $next, string $secret, string $rawBody): Response
    {
        $sigHeader = (string) config('trading.webhook.signature_header', 'X-Webhook-Signature');
        $tsHeader = (string) config('trading.webhook.timestamp_header', 'X-Webhook-Timestamp');
        $nonceHeader = (string) config('trading.webhook.nonce_header', 'X-Webhook-Nonce');

        $signature = (string) $request->header($sigHeader, '');
        $timestampRaw = (string) $request->header($tsHeader, '');
        $nonce = (string) $request->header($nonceHeader, '');

        if ($signature === '' || $timestampRaw === '' || $nonce === '' || ! ctype_digit($timestampRaw)) {
            $this->logRejected($request, 'HMAC_RELAY', 'Missing or malformed HMAC authentication headers.', 401);

            return response()->json(['error' => 'Missing or malformed HMAC webhook headers.'], 401);
        }

        $maxAge = (int) config('trading.webhook.max_age_seconds', 120);
        if (abs(time() - (int) $timestampRaw) > $maxAge) {
            $this->logRejected($request, 'HMAC_RELAY', 'HMAC webhook timestamp expired.', 401);

            return response()->json(['error' => 'HMAC timestamp expired.'], 401);
        }

        $expected = hash_hmac('sha256', $timestampRaw.'.'.$nonce.'.'.$rawBody, $secret);
        if (! hash_equals($expected, $signature)) {
            $this->logRejected($request, 'HMAC_RELAY', 'Invalid HMAC signature.', 401);

            return response()->json(['error' => 'Invalid HMAC signature.'], 401);
        }

        $replayTtl = (int) config('trading.webhook.replay_cache_ttl_seconds', 300);
        $cacheKey = 'webhook:nonce:'.hash('sha256', $nonce);
        if (! Cache::add($cacheKey, true, $replayTtl)) {
            $this->logRejected($request, 'HMAC_RELAY', 'Replay detected on HMAC nonce.', 409);

            return response()->json(['error' => 'Replay detected: webhook nonce already used.'], 409);
        }

        $request->attributes->set('tv_auth_mode', 'HMAC_RELAY');

        return $next($request);
    }

    private function resolveWebhookSecret(): string
    {
        $configSecret = trim((string) config('trading.webhook.secret', ''));
        if ($configSecret !== '') {
            return $configSecret;
        }

        if (Schema::hasTable('market_data_provider_connections')) {
            $conn = MarketDataProviderConnection::query()
                ->where('provider_code', 'tradingview_webhook')
                ->first();
            $creds = $conn?->encrypted_credentials_json ?? [];
            $dbSecret = trim((string) ($creds['webhook_secret'] ?? ''));
            if ($dbSecret !== '') {
                return $dbSecret;
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>|null  $rawPayload
     */
    private function logRejected(
        Request $request,
        string $mode,
        string $reason,
        int $statusCode,
        ?array $rawPayload = null,
    ): void {
        if (! Schema::hasTable('tradingview_webhook_events')) {
            return;
        }

        $sanitized = is_array($rawPayload) ? $this->sanitizePayload($rawPayload) : null;

        TradingViewWebhookEvent::query()->create([
            'event_id' => 'rej-'.(string) Str::uuid(),
            'provider_mode' => $mode,
            'auth_status' => 'REJECTED',
            'processing_status' => 'REJECTED',
            'symbol' => isset($sanitized['symbol']) ? strtoupper((string) $sanitized['symbol']) : null,
            'exchange' => isset($sanitized['exchange']) ? strtoupper((string) $sanitized['exchange']) : null,
            'timeframe' => isset($sanitized['timeframe']) ? (string) $sanitized['timeframe'] : null,
            'action' => isset($sanitized['action']) ? strtoupper((string) $sanitized['action']) : null,
            'strategy_code' => isset($sanitized['strategy_code']) ? (string) $sanitized['strategy_code'] : null,
            'source_ip' => (string) $request->ip(),
            'sanitized_payload' => $sanitized,
            'rejection_reason' => sprintf('[HTTP %d] %s', $statusCode, $reason),
            'received_at' => Carbon::now(),
            'processed_at' => Carbon::now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sanitizePayload(array $payload): array
    {
        $out = [];
        foreach ($payload as $k => $v) {
            if (in_array(strtolower((string) $k), ['secret', 'token', 'password', 'api_key'], true)) {
                $out[$k] = '[REDACTED]';
            } else {
                $out[$k] = $v;
            }
        }

        return $out;
    }
}
