<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validates Telegram webhook secret authenticity using constant-time comparison
 * against X-Telegram-Bot-Api-Secret-Token and enforces size/enabled guards.
 */
class VerifyTelegramWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('telegram.enabled', false)) {
            return response()->json(['error' => 'Telegram bot integration is disabled.'], 403);
        }

        $secret = trim((string) config('telegram.webhook_secret', ''));
        if ($secret === '') {
            return response()->json(['error' => 'Telegram webhook secret is not configured.'], 500);
        }

        $provided = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');
        if ($provided === '' || ! hash_equals($secret, $provided)) {
            return response()->json(['error' => 'Invalid Telegram webhook secret token.'], 401);
        }

        $maxBytes = max(1024, (int) config('telegram.max_payload_bytes', 32768));
        if (strlen($request->getContent()) > $maxBytes) {
            return response()->json(['error' => 'Webhook payload exceeds maximum allowed size.'], 413);
        }

        return $next($request);
    }
}
