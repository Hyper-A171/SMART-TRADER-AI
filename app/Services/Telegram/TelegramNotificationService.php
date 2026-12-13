<?php

namespace App\Services\Telegram;

use App\Jobs\SendTelegramNotificationJob;
use App\Models\LearningAlert;
use App\Models\PaperOrder;
use App\Models\PaperTrade;
use App\Models\TelegramLink;
use App\Models\TelegramNotificationLog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class TelegramNotificationService
{
    private const SYSTEM_ALERT_PREFIXES = [
        'PROVIDER_',
        'EMERGENCY_',
        'RISK_',
        'LEARNING_INVESTIGATION_FAILED',
        'DAILY_LOSS_',
    ];

    public function dispatchForLearningAlert(LearningAlert $alert): ?TelegramNotificationLog
    {
        if (! (bool) config('telegram.enabled', false) || $alert->user_id === null) {
            return null;
        }

        $link = TelegramLink::query()
            ->where('user_id', $alert->user_id)
            ->where('is_active', true)
            ->whereNotNull('verified_at')
            ->first();

        if ($link === null || ! $link->isVerified()) {
            return null;
        }

        $channel = $this->isSystemAlertType((string) $alert->alert_type) ? 'system' : 'learning';
        if (! $link->wantsNotification($channel)) {
            return null;
        }

        $preview = sprintf(
            "[%s] %s\n%s\nMode: PAPER ONLY",
            $alert->severity,
            $alert->title,
            mb_substr($alert->message, 0, 500)
        );

        return $this->queueNotification(
            userId: (int) $alert->user_id,
            link: $link,
            eventType: (string) $alert->alert_type,
            dedupKey: 'tg:alert:'.$alert->id,
            messageText: $preview,
        );
    }

    public function dispatchForPaperExecution(PaperOrder $order, ?PaperTrade $trade = null): ?TelegramNotificationLog
    {
        if (! (bool) config('telegram.enabled', false)) {
            return null;
        }

        $order->loadMissing(['portfolio', 'instrument']);
        $portfolio = $order->portfolio;
        if ($portfolio === null || $portfolio->user_id === null) {
            return null;
        }

        $link = TelegramLink::query()
            ->where('user_id', $portfolio->user_id)
            ->where('is_active', true)
            ->whereNotNull('verified_at')
            ->first();

        if ($link === null || ! $link->wantsNotification('executions')) {
            return null;
        }

        $symbol = $order->instrument?->symbol ?? 'NSE';
        $side = $order->side->value;
        $qty = (int) ($order->filled_quantity ?: $order->quantity);
        $price = (float) ($order->executed_price ?? 0.0);

        if ($trade !== null) {
            $message = sprintf(
                "Paper Trade Closed (%s)\n%s SELL %d %s @ ₹%.2f\nNet P&L: ₹%.2f | Charges: ₹%.2f | Reason: %s",
                (string) $trade->data_mode,
                (string) $trade->trading_style->value,
                (int) $trade->quantity,
                $symbol,
                (float) $trade->exit_price,
                (float) $trade->net_pnl,
                (float) $trade->total_charges,
                (string) $trade->exit_reason
            );
            $eventType = 'PAPER_TRADE_CLOSED';
            $dedupKey = 'tg:trade:'.$trade->id;
        } else {
            $message = sprintf(
                "Paper Order Filled (%s)\n%s %d %s @ ₹%.2f | Mode: PAPER ONLY",
                (string) ($portfolio->data_mode ?: 'DEMO'),
                $side,
                $qty,
                $symbol,
                $price
            );
            $eventType = 'PAPER_ORDER_FILLED';
            $dedupKey = 'tg:order:'.$order->id.':filled';
        }

        return $this->queueNotification(
            userId: (int) $portfolio->user_id,
            link: $link,
            eventType: $eventType,
            dedupKey: $dedupKey,
            messageText: $message,
        );
    }

    private function queueNotification(
        int $userId,
        TelegramLink $link,
        string $eventType,
        string $dedupKey,
        string $messageText,
    ): ?TelegramNotificationLog {
        $existing = TelegramNotificationLog::query()->where('dedup_key', $dedupKey)->first();
        if ($existing !== null) {
            return $existing;
        }

        try {
            $log = DB::transaction(fn (): TelegramNotificationLog => TelegramNotificationLog::query()->create([
                'user_id' => $userId,
                'telegram_link_id' => $link->id,
                'event_type' => mb_substr($eventType, 0, 48),
                'dedup_key' => mb_substr($dedupKey, 0, 120),
                'status' => 'QUEUED',
                'attempts' => 0,
                'message_preview' => mb_substr($messageText, 0, 1000),
            ]));
        } catch (UniqueConstraintViolationException) {
            return TelegramNotificationLog::query()->where('dedup_key', $dedupKey)->first();
        }

        SendTelegramNotificationJob::dispatch($log->id, $messageText)->afterCommit();

        return $log;
    }

    private function isSystemAlertType(string $alertType): bool
    {
        $upper = strtoupper($alertType);
        foreach (self::SYSTEM_ALERT_PREFIXES as $prefix) {
            if (str_starts_with($upper, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
