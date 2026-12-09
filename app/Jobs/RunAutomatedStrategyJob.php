<?php

namespace App\Jobs;

use App\Models\Instrument;
use App\Models\PaperPortfolio;
use App\Models\TradingStrategy;
use App\Services\Trading\AutomatedTradingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RunAutomatedStrategyJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $portfolioId,
        public readonly int $strategyId,
        public readonly int $instrumentId,
        public readonly string $timeframe = '15m',
    ) {}

    public function handle(AutomatedTradingService $automatedTrading): void
    {
        $portfolio = PaperPortfolio::query()->find($this->portfolioId);
        $strategy = TradingStrategy::query()->find($this->strategyId);
        $instrument = Instrument::query()->find($this->instrumentId);

        if ($portfolio === null || $strategy === null || $instrument === null) {
            return;
        }

        $automatedTrading->evaluateAndExecute($portfolio, $strategy, $instrument, $this->timeframe);
    }
}
