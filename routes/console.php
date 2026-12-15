<?php

use Carbon\Carbon;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

$timezone = (string) config('trading.timezone', 'Asia/Kolkata');

$dailySync = Carbon::parse((string) config('trading.nse_calendar.close_time', '15:30'), $timezone)
    ->addMinutes(max(0, (int) config('trading.nse_calendar.post_close_delay_minutes', 10)));
$dailyScan = Carbon::parse((string) config('trading.automation.daily_scan_time_ist', '15:40'), $timezone)
    ->max($dailySync->copy()->addMinutes(2));

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('trading:sync-market-data --mode=quotes')
    ->everyMinute()
    ->timezone($timezone)
    ->withoutOverlapping(2)
    ->name('nse-market-data-sync-quotes');

Schedule::command('trading:monitor-positions --queued')
    ->everyMinute()
    ->timezone($timezone)
    ->withoutOverlapping(2)
    ->name('nse-paper-monitor');

// Supplement the normal minute cycle only for live-data paper positions.
if (config('trading.market_data.fast_protection') && config('trading.market_data.auto_sync_enabled')) {
    Schedule::call(function (): void {
        if (now()->second < 12 || ! app(\App\Services\MarketData\ExchangeCalendarService::class)->isMarketOpen()
            || ! app(\App\Services\Trading\AutomationControlService::class)->isEnvironmentRunnerEnabled()) {
            return;
        }
        $ids = \App\Models\PaperPortfolio::query()->where('is_active', true)->where('is_paper_only', true)
            ->where('data_mode', 'LIVE_MARKET_PAPER')
            ->whereHas('positions', fn ($q) => $q->where('status', 'OPEN'))->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }
        $run = (string) \Illuminate\Support\Str::uuid();
        try {
            Artisan::call('trading:sync-market-data', ['--mode' => 'quotes']);
        } finally {
            // A failed fetch still needs a monitoring check and an incident if unsafe.
            foreach ($ids as $id) {
                \App\Jobs\MonitorPaperPositionsJob::dispatch($id, false, null, $run, true);
            }
        }
    })->name('nse-paper-protection-refresh')->everyFifteenSeconds()->withoutOverlapping(2);
}

Schedule::command('trading:sync-market-data --mode=candles --timeframe=15m')
    ->everyFifteenMinutes()
    ->timezone($timezone)
    ->withoutOverlapping(5)
    ->name('nse-market-data-sync-15m');

Schedule::command('trading:sync-market-data --mode=candles --timeframe=1d')
    ->dailyAt($dailySync->format('H:i'))
    ->timezone($timezone)
    ->withoutOverlapping(5)
    ->name('nse-market-data-sync-1d');

Schedule::command('trading:run-automation --timeframe=15m --queued')
    ->cron('2,17,32,47 * * * *')
    ->timezone($timezone)
    ->withoutOverlapping(5)
    ->name('nse-paper-scanner-15m');

Schedule::command('trading:run-automation --timeframe=1d --queued')
    ->dailyAt($dailyScan->format('H:i'))
    ->timezone($timezone)
    ->withoutOverlapping(5)
    ->name('nse-paper-scanner-1d');

Schedule::command('trading:prune-automation-logs')
    ->dailyAt('02:00')
    ->timezone($timezone)
    ->withoutOverlapping(10)
    ->name('nse-paper-prune-logs');

Schedule::command('trading:queue-diagnostic')
    ->everyFiveMinutes()
    ->timezone($timezone)
    ->withoutOverlapping(2)
    ->name('queue-worker-heartbeat-diagnostic');

Schedule::command('trading:telegram-sync')
    ->hourly()
    ->timezone($timezone)
    ->withoutOverlapping(5)
    ->name('telegram-webhook-auto-sync');

Schedule::command('trading:telegram-daily-summary')
    ->dailyAt('15:45')
    ->timezone($timezone)
    ->withoutOverlapping(10)
    ->name('telegram-daily-summary');
