<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

$timezone = (string) config('trading.timezone', 'Asia/Kolkata');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('trading:sync-market-data --mode=quotes')
    ->everyMinute()
    ->timezone($timezone)
    ->withoutOverlapping(2)
    ->name('nse-market-data-sync-quotes');

Schedule::command('trading:sync-market-data --mode=candles --timeframe=15m')
    ->everyFifteenMinutes()
    ->timezone($timezone)
    ->withoutOverlapping(5)
    ->name('nse-market-data-sync-15m');

Schedule::command('trading:sync-market-data --mode=candles --timeframe=1d')
    ->dailyAt('15:35')
    ->timezone($timezone)
    ->withoutOverlapping(5)
    ->name('nse-market-data-sync-1d');

Schedule::command('trading:monitor-positions --queued')
    ->everyMinute()
    ->timezone($timezone)
    ->withoutOverlapping(2)
    ->name('nse-paper-monitor');

Schedule::command('trading:run-automation --timeframe=15m --queued')
    ->cron('2,17,32,47 * * * *')
    ->timezone($timezone)
    ->withoutOverlapping(5)
    ->name('nse-paper-scanner-15m');

Schedule::command('trading:run-automation --timeframe=1d --queued')
    ->dailyAt((string) config('trading.automation.daily_scan_time_ist', '15:40'))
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
