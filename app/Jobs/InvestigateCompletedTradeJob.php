<?php

namespace App\Jobs;

use App\Models\AutomationLog;
use App\Models\PaperTrade;
use App\Services\Learning\LearningPatternService;
use App\Services\Learning\PostTradeInvestigationService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class InvestigateCompletedTradeJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 120;

    /**
     * @var array<int, int>
     */
    public array $backoff = [15, 60, 180];

    public function __construct(
        public readonly int $tradeId,
    ) {}

    public function uniqueId(): string
    {
        return 'investigate-trade:'.$this->tradeId;
    }

    public function handle(PostTradeInvestigationService $investigationService): void
    {
        $trade = PaperTrade::query()->find($this->tradeId);
        if ($trade === null) {
            return;
        }

        $investigationService->investigate($trade);
    }

    public function failed(Throwable $exception): void
    {
        $trade = PaperTrade::query()->with('portfolio')->find($this->tradeId);
        if ($trade !== null && $trade->portfolio !== null) {
            AutomationLog::query()->create([
                'run_uuid' => 'investigate-fail-'.$this->tradeId,
                'portfolio_id' => $trade->portfolio_id,
                'user_id' => $trade->portfolio->user_id,
                'strategy_id' => $trade->strategy_id,
                'instrument_id' => $trade->instrument_id,
                'execution_mode' => 'LEARNING',
                'decision' => 'ERROR',
                'error_message' => sprintf('Post-trade investigation job failed for trade #%d: %s', $this->tradeId, $exception->getMessage()),
            ]);

            app(LearningPatternService::class)->recordFailure($trade, $exception);
        }
    }
}
