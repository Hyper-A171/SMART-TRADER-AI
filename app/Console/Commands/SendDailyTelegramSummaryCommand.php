<?php

namespace App\Console\Commands;

use App\Models\TelegramLink;
use App\Services\Telegram\TelegramNotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SendDailyTelegramSummaryCommand extends Command
{
    protected $signature = 'trading:telegram-daily-summary
        {--date= : Optional IST date YYYY-MM-DD (defaults to today in Asia/Kolkata)}';

    protected $description = 'Dispatch post-close paper trading daily summaries to verified Telegram users who opted into daily summaries.';

    public function handle(TelegramNotificationService $notificationService): int
    {
        if (! (bool) config('telegram.enabled', false)) {
            $this->info('Telegram integration is disabled; daily summaries skipped.');

            return self::SUCCESS;
        }

        $tz = (string) config('trading.timezone', 'Asia/Kolkata');
        $dateOption = $this->option('date');
        $date = ($dateOption !== null && trim((string) $dateOption) !== '')
            ? Carbon::parse((string) $dateOption, $tz)->format('Y-m-d')
            : Carbon::now($tz)->format('Y-m-d');

        $links = TelegramLink::query()
            ->with('user')
            ->where('is_active', true)
            ->where('notify_daily_summary', true)
            ->whereNotNull('verified_at')
            ->get();

        $queued = 0;
        foreach ($links as $link) {
            $queued += $notificationService->dispatchDailySummaryForLink($link, $date);
        }

        $this->info(sprintf('Daily Telegram summary (%s IST): queued %d message(s) across %d opted-in link(s).', $date, $queued, $links->count()));

        return self::SUCCESS;
    }
}
