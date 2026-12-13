<?php

namespace App\Services\Telegram;

use App\Exceptions\TelegramApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class TelegramApiClient
{
    /**
     * Query Telegram Bot API getMe (read-only identity verification, never exposes bot token).
     *
     * @return array{ok: bool, id: ?int, is_bot: bool, first_name: ?string, username: ?string}
     */
    public function getMe(): array
    {
        $json = $this->callGetEndpoint('getMe');
        $res = is_array($json['result'] ?? null) ? $json['result'] : [];

        return [
            'ok' => true,
            'id' => isset($res['id']) ? (int) $res['id'] : null,
            'is_bot' => (bool) ($res['is_bot'] ?? false),
            'first_name' => isset($res['first_name']) ? (string) $res['first_name'] : null,
            'username' => isset($res['username']) ? (string) $res['username'] : null,
        ];
    }

    /**
     * Query Telegram Bot API getWebhookInfo (read-only; redacts URL query/path tokens).
     *
     * @return array{
     *     ok: bool,
     *     has_webhook_url: bool,
     *     webhook_host: ?string,
     *     webhook_scheme: ?string,
     *     has_custom_certificate: bool,
     *     pending_update_count: int,
     *     last_error_date: ?int,
     *     last_error_message: ?string,
     *     max_connections: ?int
     * }
     */
    public function getWebhookInfo(): array
    {
        $json = $this->callGetEndpoint('getWebhookInfo');
        $res = is_array($json['result'] ?? null) ? $json['result'] : [];
        $rawUrl = trim((string) ($res['url'] ?? ''));
        $parsed = $rawUrl !== '' ? parse_url($rawUrl) : [];

        $token = trim((string) config('telegram.bot_token', ''));
        $lastErr = isset($res['last_error_message']) ? $this->redactToken((string) $res['last_error_message'], $token) : null;

        return [
            'ok' => true,
            'has_webhook_url' => $rawUrl !== '',
            'webhook_host' => is_array($parsed) && isset($parsed['host']) ? (string) $parsed['host'] : null,
            'webhook_scheme' => is_array($parsed) && isset($parsed['scheme']) ? (string) $parsed['scheme'] : null,
            'has_custom_certificate' => (bool) ($res['has_custom_certificate'] ?? false),
            'pending_update_count' => (int) ($res['pending_update_count'] ?? 0),
            'last_error_date' => isset($res['last_error_date']) ? (int) $res['last_error_date'] : null,
            'last_error_message' => $lastErr,
            'max_connections' => isset($res['max_connections']) ? (int) $res['max_connections'] : null,
        ];
    }

    /**
     * Register or update the Telegram webhook using the configured secret token.
     * Should only be invoked intentionally after endpoint HTTPS + secret verification.
     *
     * @return array{ok: bool, description: ?string}
     */
    public function setWebhook(string $httpsUrl, string $secretToken): array
    {
        $token = $this->requireToken();
        $cleanUrl = trim($httpsUrl);
        if (! str_starts_with(strtolower($cleanUrl), 'https://')) {
            throw new TelegramApiException('Telegram requires an HTTPS webhook URL.', isRetryable: false);
        }
        if (trim($secretToken) === '') {
            throw new TelegramApiException('Telegram webhook secret token cannot be empty.', isRetryable: false);
        }

        $baseUrl = rtrim((string) config('telegram.api_base_url', 'https://api.telegram.org'), '/');
        $timeout = max(2, (int) config('telegram.timeout_seconds', 10));
        $endpoint = sprintf('%s/bot%s/setWebhook', $baseUrl, $token);

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->asJson()
                ->post($endpoint, [
                    'url' => $cleanUrl,
                    'secret_token' => $secretToken,
                    'allowed_updates' => ['message', 'edited_message'],
                    'drop_pending_updates' => false,
                ]);
        } catch (ConnectionException $e) {
            throw new TelegramApiException(
                $this->redactToken('Telegram API connection error: '.$e->getMessage(), $token),
                isRetryable: true
            );
        }

        $status = $response->status();
        $json = $response->json();

        if (! $response->successful() || ! is_array($json) || ! ($json['ok'] ?? false)) {
            $description = is_array($json) ? (string) ($json['description'] ?? 'HTTP '.$status) : 'HTTP '.$status;

            throw new TelegramApiException(
                $this->redactToken(sprintf('Telegram setWebhook error (%d): %s', $status, $description), $token),
                httpStatus: $status,
                isRetryable: $status >= 500 || $status === 429
            );
        }

        return [
            'ok' => true,
            'description' => isset($json['description']) ? (string) $json['description'] : 'Webhook set cleanly.',
        ];
    }

    /**
     * Send a plain-text or Markdown-safe Telegram Bot API message with strict token redaction.
     *
     * @return array{ok: bool, http_status: int, message_id: ?int}
     */
    public function sendMessage(string|int $chatId, string $text): array
    {
        $token = $this->requireToken();

        $baseUrl = rtrim((string) config('telegram.api_base_url', 'https://api.telegram.org'), '/');
        $timeout = max(2, (int) config('telegram.timeout_seconds', 10));
        $endpoint = sprintf('%s/bot%s/sendMessage', $baseUrl, $token);

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->asJson()
                ->post($endpoint, [
                    'chat_id' => (string) $chatId,
                    'text' => $this->truncateMessage($text),
                    'disable_web_page_preview' => true,
                ]);
        } catch (ConnectionException $e) {
            throw new TelegramApiException(
                $this->redactToken('Telegram API connection error: '.$e->getMessage(), $token),
                httpStatus: null,
                isRetryable: true
            );
        }

        $status = $response->status();
        $json = $response->json();

        if ($status === 429) {
            $retryAfter = (int) ($json['parameters']['retry_after'] ?? $response->header('Retry-After') ?? 5);
            $retryAfter = max(1, min(300, $retryAfter));

            throw new TelegramApiException(
                sprintf('Telegram API rate limit (HTTP 429). Retry after %ds.', $retryAfter),
                httpStatus: 429,
                retryAfterSeconds: $retryAfter,
                isRateLimited: true,
                isRetryable: true
            );
        }

        if ($status >= 500 || ! $response->successful() || ! is_array($json) || ! ($json['ok'] ?? false)) {
            $description = is_array($json) ? (string) ($json['description'] ?? 'Unknown Telegram error') : 'HTTP '.$status;
            $retryable = $status >= 500 || $status === 408;

            throw new TelegramApiException(
                $this->redactToken(sprintf('Telegram API error (%d): %s', $status, $description), $token),
                httpStatus: $status,
                isRetryable: $retryable
            );
        }

        return [
            'ok' => true,
            'http_status' => $status,
            'message_id' => isset($json['result']['message_id']) ? (int) $json['result']['message_id'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function callGetEndpoint(string $method): array
    {
        $token = $this->requireToken();
        $baseUrl = rtrim((string) config('telegram.api_base_url', 'https://api.telegram.org'), '/');
        $timeout = max(2, (int) config('telegram.timeout_seconds', 10));
        $endpoint = sprintf('%s/bot%s/%s', $baseUrl, $token, ltrim($method, '/'));

        try {
            $response = Http::timeout($timeout)->acceptJson()->get($endpoint);
        } catch (ConnectionException $e) {
            throw new TelegramApiException(
                $this->redactToken('Telegram API connection error: '.$e->getMessage(), $token),
                isRetryable: true
            );
        }

        $status = $response->status();
        $json = $response->json();

        if (! $response->successful() || ! is_array($json) || ! ($json['ok'] ?? false)) {
            $description = is_array($json) ? (string) ($json['description'] ?? 'HTTP '.$status) : 'HTTP '.$status;

            throw new TelegramApiException(
                $this->redactToken(sprintf('Telegram %s error (%d): %s', $method, $status, $description), $token),
                httpStatus: $status,
                isRetryable: $status >= 500 || $status === 429
            );
        }

        return $json;
    }

    private function requireToken(): string
    {
        $token = trim((string) config('telegram.bot_token', ''));
        if ($token === '') {
            throw new TelegramApiException(
                'Telegram bot token is not configured.',
                httpStatus: null,
                isRetryable: false
            );
        }

        return $token;
    }

    private function truncateMessage(string $text): string
    {
        $clean = trim($text);
        if (mb_strlen($clean) <= 3900) {
            return $clean;
        }

        return mb_substr($clean, 0, 3897).'...';
    }

    private function redactToken(string $message, string $token): string
    {
        if ($token === '') {
            return $message;
        }

        return str_replace($token, '[REDACTED_BOT_TOKEN]', $message);
    }
}
