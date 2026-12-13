<?php

namespace App\Services\Telegram;

use App\Exceptions\TelegramApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class TelegramApiClient
{
    /**
     * Send a plain-text or Markdown-safe Telegram Bot API message with strict token redaction.
     *
     * @return array{ok: bool, http_status: int, message_id: ?int}
     */
    public function sendMessage(string|int $chatId, string $text): array
    {
        $token = trim((string) config('telegram.bot_token', ''));
        if ($token === '') {
            throw new TelegramApiException(
                'Telegram bot token is not configured.',
                httpStatus: null,
                isRetryable: false
            );
        }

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
