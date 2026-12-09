<?php

namespace App\Jobs;

use App\Models\PaperPortfolio;
use App\Services\Trading\AutomatedTradingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class MonitorPaperPositionsJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $portfolioId,
    ) {}

    public function handle(AutomatedTradingService $automatedTrading): void
    {
        $portfolio = PaperPortfolio::query()->find($this->portfolioId);
        if ($portfolio === null || ! $portfolio->is_active || ! $portfolio->is_paper_only) {
            return;
        }

        $automatedTrading->monitorOpenPositionsAndLimitOrders($portfolio);
    }
}
