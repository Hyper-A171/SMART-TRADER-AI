<?php

namespace App\Jobs;

use App\Models\Instrument;
use App\Models\TradingStrategy;
use App\Services\Backtesting\BacktestService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RunStrategyBacktestJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $strategyId,
        public readonly int $instrumentId,
        public readonly string $timeframe = '1d',
        public readonly bool $outOfSampleOnly = false,
        public readonly ?int $userId = null,
        public readonly ?bool $onlyDemo = null,
        public readonly ?string $dataMode = null,
    ) {}

    public function handle(BacktestService $backtestService): void
    {
        $strategy = TradingStrategy::query()->find($this->strategyId);
        $instrument = Instrument::query()->find($this->instrumentId);

        if ($strategy === null || $instrument === null) {
            return;
        }

        $backtestService->run(
            strategy: $strategy,
            instrument: $instrument,
            timeframe: $this->timeframe,
            outOfSampleOnly: $this->outOfSampleOnly,
            userId: $this->userId,
            onlyDemo: $this->onlyDemo,
            dataMode: $this->dataMode,
        );
    }
}
