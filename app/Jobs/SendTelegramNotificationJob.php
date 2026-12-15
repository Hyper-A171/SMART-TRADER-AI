<?php

namespace App\Jobs;

use App\Exceptions\TelegramApiException;
use App\Models\TelegramNotificationLog;
use App\Services\Telegram\TelegramApiClient;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class SendTelegramNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [5, 15, 45];

    public function __construct(
        public readonly int $notificationLogId,
        public readonly string $messageText,
    ) {}

    public function handle(TelegramApiClient $apiClient): void
    {
        if (! (bool) config('telegram.enabled', false)) {
            return;
        }

        $log = TelegramNotificationLog::query()->with('link')->find($this->notificationLogId);
        if ($log === null || in_array($log->status, ['SENT', 'SKIPPED'], true)) {
            return;
        }

        if (TelegramNotificationLog::isDashboardOnly((string) $log->event_type)) {
            $log->update(['status' => 'SKIPPED', 'error_message' => 'Recovery recorded in dashboard only.']);

            return;
        }

        if (str_starts_with((string) $log->dedup_key, 'tg:incident:')) {
            $incident = substr($log->dedup_key, strlen('tg:incident:'));
            $active = DB::table('position_monitoring_states as s')
                ->join('paper_portfolios as p', 'p.id', '=', 's.portfolio_id')
                ->join('paper_positions as pos', 'pos.portfolio_id', '=', 'p.id')
                ->whereColumn('pos.instrument_id', 's.instrument_id')
                ->where('pos.status', 'OPEN')->where('p.user_id', $log->user_id)
                ->where('s.incident_id', $incident)->where('s.status', 'UNAVAILABLE')->exists();
            if (! $active) {
                $log->update(['status' => 'SKIPPED', 'error_message' => 'Monitoring incident no longer active.']);

                return;
            }
        }

        $link = $log->link;
        if ($link === null || $link->user_id !== $log->user_id || ! $link->isVerified()) {
            $log->update([
                'status' => 'SKIPPED',
                'error_message' => 'Telegram link inactive or unverified at send time.',
            ]);

            return;
        }

        $log->increment('attempts');

        try {
            $result = $apiClient->sendMessage((string) $link->telegram_chat_id, $this->messageText);
            $log->update([
                'status' => 'SENT',
                'http_status' => $result['http_status'],
                'error_message' => null,
                'sent_at' => Carbon::now(),
            ]);
        } catch (TelegramApiException $e) {
            $log->update([
                'status' => $e->isRetryable ? 'RETRYING' : 'FAILED',
                'http_status' => $e->httpStatus,
                'error_message' => mb_substr($e->getMessage(), 0, 500),
            ]);

            if ($e->isRetryable) {
                throw $e;
            }
        }
    }

    public function failed(Throwable $exception): void
    {
        $log = TelegramNotificationLog::query()->find($this->notificationLogId);
        if ($log !== null && $log->status !== 'SENT') {
            $token = (string) config('telegram.bot_token', '');
            $msg = $token !== '' ? str_replace($token, '[REDACTED_BOT_TOKEN]', $exception->getMessage()) : $exception->getMessage();

            $log->update([
                'status' => 'FAILED',
                'http_status' => $exception instanceof TelegramApiException ? $exception->httpStatus : $log->http_status,
                'error_message' => mb_substr($msg, 0, 500),
            ]);
        }
    }
}
