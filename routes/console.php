<?php

use Carbon\Carbon;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

$timezone = (string) config('trading.timezone', 'Asia/Kolkata');

if (config('trading.learning.paper_adaptation')) {
    Schedule::call(function (): void {
        app(\App\Services\Learning\PostTradeInvestigationService::class)->reassessUnknownInvestigations();
        app(\App\Services\Learning\MarketPredictionService::class)->resolvePendingPredictions();
        app(\App\Services\Learning\PaperLearningService::class)->reviewPending();
        app(\App\Services\Learning\ParameterOptimizationService::class)->discoverProposalsForActivePortfolios();
        app(\App\Services\Learning\SelfCorrectionService::class)->monitorAndCorrect();
    })->name('paper-learning-review')->dailyAt('16:15')->timezone($timezone)->withoutOverlapping(120);
}

if (config('trading.learning.predictive.enabled', true)) {
    Schedule::call(fn () => app(\App\Services\Learning\MarketPredictionService::class)->resolvePendingPredictions())
        ->name('predictive-outcome-resolution')->everyFifteenMinutes()->timezone($timezone)->withoutOverlapping(5);
}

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
if (config('trading.market_data.fast_protection') && config('trading.market_data.auto_sync_enabled')
    && config('trading.automation.enabled_in_environment')) {
    Schedule::call(fn () => app(\App\Services\Trading\PaperProtectionCycle::class)->run())
        ->name('nse-paper-protection-refresh')->everyFifteenSeconds()->withoutOverlapping(2);
}

Schedule::command('trading:sync-market-data --mode=candles --timeframe=15m')
    ->everyFifteenMinutes()
    ->timezone($timezone)
    ->withoutOverlapping(5)
    ->name('nse-market-data-sync-15m');

Schedule::command('trading:sync-market-data --mode=candles --timeframe=15m')
    ->dailyAt('15:35')
    ->timezone($timezone)
    ->withoutOverlapping(5)
    ->name('nse-market-data-sync-15m-close');

Schedule::command('trading:sync-market-data --mode=candles --timeframe=1d')
    ->dailyAt($dailySync->format('H:i'))
    ->timezone($timezone)
    ->withoutOverlapping(5)
    ->name('nse-market-data-sync-1d');

Schedule::command('trading:sync-market-data --mode=candles --timeframe=1d')
    ->dailyAt('16:05')
    ->timezone($timezone)
    ->withoutOverlapping(5)
    ->name('nse-market-data-sync-1d-retry');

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
