<?php

namespace App\Jobs;

use App\Models\AutomationLog;
use App\Models\PaperPortfolio;
use App\Models\MarketQuote;
use App\Services\MarketData\ExchangeCalendarService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\AutomationControlService;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

class MonitorPaperPositionsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 45;

    /**
     * @var array<int, int>
     */
    public array $backoff = [5, 15, 30];

    public function __construct(
        public readonly int $portfolioId,
        public readonly bool $includeIntradaySquareOff = true,
        public readonly ?string $asOfIso = null,
        public readonly ?string $runUuid = null,
        public readonly bool $protectionOnly = false,
    ) {}

    public function uniqueId(): string
    {
        return 'monitor:'.$this->portfolioId.(($this->protectionOnly ?? false) ? ':protection' : '');
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('monitor:'.$this->portfolioId))->expireAfter(90),
        ];
    }

    public function handle(AutomatedTradingService $automatedTrading, AutomationControlService $controlService): void
    {
        if (! $controlService->isEnvironmentRunnerEnabled()) {
            return;
        }

        $portfolio = PaperPortfolio::query()->find($this->portfolioId);
        if ($portfolio === null || ! $portfolio->is_active || ! $portfolio->is_paper_only) {
            return;
        }

        $protectionOnly = $this->protectionOnly ?? false;
        if ($protectionOnly && ($portfolio->data_mode !== 'LIVE_MARKET_PAPER' || ! app(ExchangeCalendarService::class)->isMarketOpen())) {
            return;
        }

        $asOf = $this->asOfIso !== null ? Carbon::parse($this->asOfIso) : null;

        if ($portfolio->data_mode === 'LIVE_MARKET_PAPER') {
            $asOf = null;
            if (! app(ExchangeCalendarService::class)->isMarketOpen()) {
                $automatedTrading->processQueuedNextSessionSignals($portfolio, null, $this->runUuid);

                return;
            }

            try {
                if (! $protectionOnly) {
                    $this->refreshDelayedQuotes($portfolio);
                }
            } catch (Throwable $error) {
                // The monitor must still record the outage if synchronization failed.
                report($error);
            }
        }

        $started = now()->utc();
        $meta = [
            'run' => $this->runUuid,
            'started' => $started->toIso8601String(),
            'attempt' => $this->attempts(),
            'queue_delay_seconds' => isset($this->job) && isset($this->job->payload()['createdAt'])
                ? max(0, $started->timestamp - (int) $this->job->payload()['createdAt']) : null,
        ];
        $key = 'paper-monitor:last:'.$portfolio->id;
        Cache::put($key, $meta + ['status' => 'RUNNING'], 86400);
        try {
            $automatedTrading->monitorOpenPositionsAndLimitOrders($portfolio, $asOf, $this->runUuid, $protectionOnly);
        } catch (Throwable $error) {
            Cache::put($key, $meta + ['status' => 'FAILED', 'finished' => now()->utc()->toIso8601String()], 86400);
            throw $error;
        }
        Cache::put($key, $meta + ['status' => 'COMPLETED', 'finished' => now()->utc()->toIso8601String()], 86400);
        if ($protectionOnly) {
            return;
        }
        $automatedTrading->processQueuedNextSessionSignals($portfolio->fresh(), $asOf, $this->runUuid);

        if ($this->includeIntradaySquareOff) {
            $automatedTrading->squareOffIntradayPositions($portfolio->fresh(), $asOf, $this->runUuid);
        }
    }

    private function refreshDelayedQuotes(PaperPortfolio $portfolio): void
    {
        if (! config('trading.market_data.auto_sync_enabled', false)) {
            return;
        }

        $provider = (string) config('trading.market_data.primary_provider', 'upstox');
        $ids = $portfolio->positions()->where('status', 'OPEN')->pluck('instrument_id')
            ->merge($portfolio->orders()->where('status', 'OPEN')->pluck('instrument_id'))->unique();
        if ($ids->isEmpty()) {
            return;
        }

        $quotes = MarketQuote::query()->where('provider_code', $provider)->where('is_demo', false)
            ->whereIn('instrument_id', $ids)->get();
        if ($quotes->count() === $ids->count() && $quotes->every(fn (MarketQuote $quote): bool => $quote->currentFreshness() === 'REALTIME')) {
            return;
        }

        // Wait briefly for an in-flight batch instead of reading the previous snapshot.
        $sync = Cache::lock('market-data:quotes:'.$provider, 5);
        if (! $sync->get()) {
            $sync->block(3, static fn (): bool => true);

            return;
        }
        $sync->release();

        // Coalesce catch-up requests across portfolios. The command retains cooldown and token guards.
        if (Cache::add('monitor:refresh:'.$provider, true, 30)) {
            Artisan::call('trading:sync-market-data', ['--mode' => 'quotes']);
        }
    }

    public function failed(Throwable $exception): void
    {
        $userId = PaperPortfolio::query()->whereKey($this->portfolioId)->value('user_id');
        if ($userId !== null) {
            AutomationLog::query()->create([
                'run_uuid' => $this->runUuid ?? 'monitor-fail',
                'portfolio_id' => $this->portfolioId,
                'user_id' => $userId,
                'execution_mode' => 'MONITOR',
                'decision' => 'ERROR',
                'error_message' => 'Position monitoring job failed: '.$exception->getMessage(),
            ]);
        }
    }
}
