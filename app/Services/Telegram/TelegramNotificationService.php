<?php

namespace App\Services\Telegram;

use App\Jobs\SendTelegramNotificationJob;
use App\Models\LearningAlert;
use App\Models\PaperOrder;
use App\Models\PaperPortfolio;
use App\Models\PaperPosition;
use App\Models\PaperTrade;
use App\Models\TelegramLink;
use App\Models\TelegramNotificationLog;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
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
        if (! (bool) config('telegram.enabled', false) || $alert->user_id === null
            || TelegramNotificationLog::isDashboardOnly((string) $alert->alert_type)) {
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
            dedupKey: $alert->alert_type === 'PROVIDER_DATA_UNAVAILABLE' && ! empty($alert->context_json['incident_id'])
                ? 'tg:incident:'.$alert->context_json['incident_id']
                : 'tg:alert:'.$alert->id,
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
        if ($portfolio === null || $portfolio->user_id === null || ! $portfolio->is_paper_only
            || $order->execution_mode !== 'PAPER' || $order->portfolio_id !== $portfolio->id
            || $order->data_mode !== $portfolio->data_mode
            || ! in_array($order->status->value, ['OPEN', 'FILLED'], true)) {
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
        $qty = (int) $order->filled_quantity;
        if ($qty < 1 || ($side === 'SELL' && $trade === null)) {
            return null;
        }

        if ($trade !== null && ($side !== 'SELL' || $trade->sell_order_id !== $order->id || $trade->portfolio_id !== $portfolio->id || $trade->instrument_id !== $order->instrument_id || $trade->data_mode !== $order->data_mode)) {
            return null;
        }
        $price = (float) ($order->executed_price ?? 0.0);

        if ($trade !== null) {
            $message = sprintf(
                "PAPER | Paper Trade Closed (%s)\n%s SELL %d %s @ ₹%.2f\nEntry: INR %.2f | Gross: INR %.2f\nNet P&L: ₹%.2f | Charges: ₹%.2f | Reason: %s",
                (string) $trade->data_mode,
                (string) $trade->trading_style->value,
                (int) $trade->quantity,
                $symbol,
                (float) $trade->exit_price,
                (float) $trade->entry_price,
                (float) $trade->gross_pnl,
                (float) $trade->net_pnl,
                (float) $trade->total_charges,
                (string) $trade->exit_reason
            );
            $eventType = 'PAPER_TRADE_CLOSED';
            $dedupKey = 'tg:trade:'.$trade->id;
        } else {
            $message = sprintf(
                "PAPER | Paper Order Filled (%s)\n%s %d %s @ ₹%.2f | Mode: PAPER ONLY",
                (string) ($portfolio->data_mode ?: 'DEMO'),
                $side,
                $qty,
                $symbol,
                $price
            );
            $eventType = 'PAPER_ORDER_FILLED';
            $message .= sprintf("\nFilled total: %d/%d | Average: INR %.2f | Charges: INR %.2f", $qty, $order->quantity, $price, $order->total_charges);
            if ($order->stop_loss_price !== null) {
                $message .= sprintf("\nStop loss: INR %.2f", $order->stop_loss_price);
            }
            if ($order->target_price !== null) {
                $message .= sprintf(" | Target: INR %.2f", $order->target_price);
            }

            $dedupKey = 'tg:order:'.$order->id.($qty < $order->quantity ? ':partial:'.$qty : ':filled');
        }

        return $this->queueNotification(
            userId: (int) $portfolio->user_id,
            link: $link,
            eventType: $eventType,
            dedupKey: $dedupKey,
            messageText: $message,
        );
    }

    /**
     * Dispatch opt-in post-close daily paper portfolio summary for a verified Telegram link.
     */
    public function dispatchDailySummaryForLink(TelegramLink $link, ?string $istDate = null): int
    {
        if (! (bool) config('telegram.enabled', false) || ! $link->wantsNotification('daily') || $link->user === null) {
            return 0;
        }

        $tz = (string) config('trading.timezone', 'Asia/Kolkata');
        $targetIstDay = $istDate !== null
            ? Carbon::parse($istDate, $tz)
            : Carbon::now($tz);
        $dateKey = $targetIstDay->format('Y-m-d');
        $dayStartUtc = $targetIstDay->copy()->startOfDay()->utc();
        $dayEndUtc = $targetIstDay->copy()->endOfDay()->utc();

        $portfolios = PaperPortfolio::query()
            ->where('user_id', $link->user_id)
            ->where('is_active', true)
            ->where('is_paper_only', true)
            ->orderBy('id')
            ->get();

        if ($portfolios->isEmpty()) {
            return 0;
        }

        $portfolioService = app(VirtualPortfolioService::class);
        $dispatched = 0;

        foreach ($portfolios as $portfolio) {
            $summary = $portfolioService->getSummary($portfolio);
            $todayTrades = PaperTrade::query()
                ->where('portfolio_id', $portfolio->id)
                ->whereBetween('exited_at', [$dayStartUtc, $dayEndUtc])
                ->count();
            $openCount = PaperPosition::query()
                ->where('portfolio_id', $portfolio->id)
                ->where('status', 'OPEN')
                ->count();

            $message = implode("\n", [
                sprintf('PAPER | Daily Paper Summary (%s IST)', $dateKey),
                sprintf('Portfolio #%d: %s (%s)', $portfolio->id, $portfolio->name, (string) $portfolio->data_mode),
                sprintf('Equity: ₹%.2f | Cash: ₹%.2f', $summary['total_portfolio_value'], $summary['available_cash']),
                sprintf('Daily P&L: ₹%.2f | Realised Total: ₹%.2f | Unrealised: ₹%.2f', $summary['daily_pnl'], $summary['realised_pnl'], $summary['unrealised_pnl']),
                sprintf('Today Closed Trades: %d | Open Positions: %d | Mode: PAPER ONLY', $todayTrades, $openCount),
            ]);

            $log = $this->queueNotification(
                userId: (int) $link->user_id,
                link: $link,
                eventType: 'DAILY_PAPER_SUMMARY',
                dedupKey: sprintf('tg:daily:%d:%d:%s', $link->user_id, $portfolio->id, $dateKey),
                messageText: $message,
            );

            if ($log !== null) {
                $dispatched++;
            }
        }

        return $dispatched;
    }

    public function dispatchTest(TelegramLink $link): ?TelegramNotificationLog
    {
        return $this->queueNotification(
            userId: (int) $link->user_id,
            link: $link,
            eventType: 'TEST_NOTIFICATION',
            dedupKey: 'tg:test:'.$link->id.':'.bin2hex(random_bytes(12)),
            messageText: 'Smart Trader AI | Telegram delivery test. No order was placed.',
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
