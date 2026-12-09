<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security middleware prepared for future TradingView / external signal webhooks (Phase 7).
 *
 * Enforces:
 * 1. Explicit feature enablement (`config('trading.webhook.enabled') === true`).
 * 2. Configured non-empty HMAC shared secret (`TRADINGVIEW_WEBHOOK_SECRET`).
 * 3. Timestamp freshness validation against replay tolerance (`max_age_seconds`).
 * 4. Unique nonce replay protection backed by cache lock (`Cache::add`).
 * 5. Timing-safe HMAC-SHA256 signature verification (`hash_equals`).
 */
class VerifyWebhookSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('trading.webhook.enabled', false)) {
            return response()->json(['error' => 'Webhooks are disabled.'], 403);
        }

        $secret = (string) config('trading.webhook.secret', '');
        if ($secret === '') {
            return response()->json(['error' => 'Webhook secret is not configured.'], 500);
        }

        $sigHeader = (string) config('trading.webhook.signature_header', 'X-Webhook-Signature');
        $tsHeader = (string) config('trading.webhook.timestamp_header', 'X-Webhook-Timestamp');
        $nonceHeader = (string) config('trading.webhook.nonce_header', 'X-Webhook-Nonce');

        $signature = (string) $request->header($sigHeader, '');
        $timestampRaw = (string) $request->header($tsHeader, '');
        $nonce = (string) $request->header($nonceHeader, '');

        if ($signature === '' || $timestampRaw === '' || $nonce === '' || ! ctype_digit($timestampRaw)) {
            return response()->json(['error' => 'Missing or malformed webhook authentication headers.'], 401);
        }

        $timestamp = (int) $timestampRaw;
        $maxAge = (int) config('trading.webhook.max_age_seconds', 60);
        if (abs(time() - $timestamp) > $maxAge) {
            return response()->json(['error' => 'Webhook timestamp expired or outside clock skew window.'], 401);
        }

        $expected = hash_hmac('sha256', $timestampRaw.'.'.$nonce.'.'.$request->getContent(), $secret);
        if (! hash_equals($expected, $signature)) {
            return response()->json(['error' => 'Invalid webhook signature.'], 401);
        }

        $replayTtl = (int) config('trading.webhook.replay_cache_ttl_seconds', 300);
        $cacheKey = 'webhook:nonce:'.hash('sha256', $nonce);
        if (! Cache::add($cacheKey, true, $replayTtl)) {
            return response()->json(['error' => 'Replay detected: webhook nonce already used.'], 409);
        }

        return $next($request);
    }
}
