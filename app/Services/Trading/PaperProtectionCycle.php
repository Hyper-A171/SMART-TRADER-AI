<?php

namespace App\Services\Trading;

use App\Jobs\MonitorPaperPositionsJob;
use App\Models\PaperPortfolio;
use App\Services\MarketData\ExchangeCalendarService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Throwable;

class PaperProtectionCycle
{
    public function run(): void
    {
        if (! config('trading.paper_only') || config('trading.real_trading_enabled')
            || ! config('trading.market_data.fast_protection') || ! config('trading.market_data.auto_sync_enabled')
            || ! app(AutomationControlService::class)->isEnvironmentRunnerEnabled()
            || ! app(ExchangeCalendarService::class)->isMarketOpen()) {
            return;
        }

        $ids = PaperPortfolio::query()->where('is_active', true)->where('is_paper_only', true)
            ->where('data_mode', 'LIVE_MARKET_PAPER')
            ->whereHas('positions', fn ($q) => $q->where('status', 'OPEN'))->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }

        // The regular full sync runs first on the minute. Keep its worker-independent check.
        if (now()->second >= 12) {
            try {
                Artisan::call('trading:sync-market-data', ['--mode' => 'quotes', '--positions-only' => true]);
            } catch (Throwable $error) {
                report($error);
            }
        }

        $run = (string) Str::uuid();
        foreach ($ids as $id) {
            try {
                // Same per-portfolio lock as queued monitoring. Never run the entry scanner here.
                MonitorPaperPositionsJob::dispatchSync($id, false, null, $run, true);
            } catch (Throwable $error) {
                report($error);
            }
        }
    }
}
