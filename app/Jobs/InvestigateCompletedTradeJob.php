<?php

namespace App\Jobs;

use App\Models\PaperTrade;
use App\Services\Learning\PostTradeInvestigationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class InvestigateCompletedTradeJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $tradeId,
    ) {}

    public function handle(PostTradeInvestigationService $investigationService): void
    {
        $trade = PaperTrade::query()->find($this->tradeId);
        if ($trade === null) {
            return;
        }

        $investigationService->investigate($trade);
    }
}
