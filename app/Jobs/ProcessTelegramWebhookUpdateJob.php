<?php

namespace App\Jobs;

use App\Exceptions\TelegramApiException;
use App\Models\TelegramWebhookUpdate;
use App\Services\Telegram\TelegramApiClient;
use App\Services\Telegram\TelegramCommandService;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ProcessTelegramWebhookUpdateJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 120;

    /**
     * @var array<int, int>
     */
    public array $backoff = [5, 15, 30];

    public function __construct(
        public readonly int $webhookUpdateId,
    ) {}

    public function uniqueId(): string
    {
        return 'telegram-update:'.$this->webhookUpdateId;
    }

    public function handle(TelegramCommandService $commandService, TelegramApiClient $apiClient): void
    {
        $record = TelegramWebhookUpdate::query()->find($this->webhookUpdateId);
        if ($record === null || $record->processing_status === 'PROCESSED') {
            return;
        }

        $payload = is_array($record->sanitized_payload_json) ? $record->sanitized_payload_json : [];
        $text = (string) ($payload['text'] ?? '');
        $username = isset($payload['username']) ? (string) $payload['username'] : null;
        $chatId = (string) ($record->telegram_chat_id ?? '');
        $tgUserId = (string) ($record->telegram_user_id ?? '');

        $outcome = $commandService->handle($chatId, $tgUserId, $text, $username);

        $record->update([
            'user_id' => $outcome['user_id'],
            'command' => mb_substr($outcome['command'], 0, 40),
            'processing_status' => 'QUEUED',
            'processed_at' => null,
        ]);

        if ($chatId === '' || ! config('telegram.enabled')) {
            $record->update([
                'processing_status' => 'FAILED',
                'error_message' => 'Telegram disabled or reply destination unavailable.',
                'processed_at' => Carbon::now(),
            ]);

            return;
        }

        try {
            $apiClient->sendMessage($chatId, $outcome['reply']);
            $record->update([
                'processing_status' => $outcome['status'],
                'processed_at' => Carbon::now(),
                'error_message' => null,
            ]);
        } catch (TelegramApiException $e) {
            $record->update([
                'processing_status' => $e->isRetryable ? 'RETRYING' : 'FAILED',
                'error_message' => mb_substr($e->getMessage(), 0, 500),
                'processed_at' => $e->isRetryable ? null : Carbon::now(),
            ]);

            if ($e->isRetryable) {
                throw $e;
            }
        }
    }

    public function failed(Throwable $exception): void
    {
        $record = TelegramWebhookUpdate::query()->find($this->webhookUpdateId);
        if ($record !== null) {
            $token = (string) config('telegram.bot_token', '');
            $msg = $token !== '' ? str_replace($token, '[REDACTED_BOT_TOKEN]', $exception->getMessage()) : $exception->getMessage();

            $record->update([
                'processing_status' => 'FAILED',
                'error_message' => mb_substr($msg, 0, 500),
                'processed_at' => Carbon::now(),
            ]);
        }
    }
}
