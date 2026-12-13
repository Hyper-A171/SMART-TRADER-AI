<?php

namespace App\Jobs;

use App\Models\AutomationLog;
use App\Models\PaperPortfolio;
use App\Services\Trading\AutomatedTradingService;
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
    ) {}

    public function uniqueId(): string
    {
        return 'monitor:'.$this->portfolioId;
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

    public function handle(AutomatedTradingService $automatedTrading): void
    {
        if (config('trading.real_trading_enabled', false) !== false || ! config('trading.paper_only', true)) {
            return;
        }

        if (! (bool) config('trading.automation.enabled_in_environment', false)) {
            return;
        }

        $portfolio = PaperPortfolio::query()->find($this->portfolioId);
        if ($portfolio === null || ! $portfolio->is_active || ! $portfolio->is_paper_only) {
            return;
        }

        $asOf = $this->asOfIso !== null ? Carbon::parse($this->asOfIso) : null;

        $automatedTrading->monitorOpenPositionsAndLimitOrders($portfolio, $asOf, $this->runUuid);
        $automatedTrading->processQueuedNextSessionSignals($portfolio->fresh(), $asOf, $this->runUuid);

        if ($this->includeIntradaySquareOff) {
            $automatedTrading->squareOffIntradayPositions($portfolio->fresh(), $asOf, $this->runUuid);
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
