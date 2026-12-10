<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

$timezone = (string) config('trading.timezone', 'Asia/Kolkata');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('trading:monitor-positions')
    ->everyMinute()
    ->timezone($timezone)
    ->withoutOverlapping(2)
    ->name('nse-paper-monitor');

Schedule::command('trading:run-automation --timeframe=15m')
    ->everyFifteenMinutes()
    ->timezone($timezone)
    ->withoutOverlapping(5)
    ->name('nse-paper-scanner-15m');

Schedule::command('trading:run-automation --timeframe=1d')
    ->dailyAt((string) config('trading.automation.daily_scan_time_ist', '15:25'))
    ->timezone($timezone)
    ->withoutOverlapping(5)
    ->name('nse-paper-scanner-1d');

Schedule::command('trading:prune-automation-logs')
    ->dailyAt('02:00')
    ->timezone($timezone)
    ->withoutOverlapping(10)
    ->name('nse-paper-prune-logs');
