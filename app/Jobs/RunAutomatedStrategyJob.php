<?php

namespace App\Jobs;

use App\Models\AutomationLog;
use App\Models\Instrument;
use App\Models\PaperPortfolio;
use App\Models\TradingStrategy;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\AutomationControlService;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

class RunAutomatedStrategyJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 60;

    /**
     * @var array<int, int>
     */
    public array $backoff = [10, 30, 60];

    public function __construct(
        public readonly int $portfolioId,
        public readonly int $strategyId,
        public readonly int $instrumentId,
        public readonly string $timeframe = '15m',
        public readonly bool $enforceScheduleGates = true,
        public readonly ?string $asOfIso = null,
        public readonly ?string $runUuid = null,
    ) {}

    public function uniqueId(): string
    {
        return sprintf('%d:%d:%d:%s', $this->portfolioId, $this->strategyId, $this->instrumentId, $this->timeframe);
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('strategy:'.$this->uniqueId()))->expireAfter(120),
        ];
    }

    public function handle(
        AutomatedTradingService $automatedTrading,
        AutomationControlService $controlService,
        ExchangeCalendarService $calendarService,
    ): void {
        if (! $controlService->isEnvironmentRunnerEnabled()) {
            return;
        }

        // Re-check emergency stop and pause flags at worker execution time so queued jobs cannot bypass stops.
        if ($controlService->isGlobalEmergencyStopped()) {
            return;
        }

        $portfolio = PaperPortfolio::query()->find($this->portfolioId);
        if ($portfolio === null || $portfolio->emergency_stop_active || ! $portfolio->is_active || ! $portfolio->is_paper_only) {
            return;
        }

        $asOf = $this->asOfIso !== null ? Carbon::parse($this->asOfIso) : null;
        $clock = $asOf?->copy()->timezone($calendarService->timezone());
        if ($clock === null && $portfolio->data_mode === 'HISTORICAL_REPLAY' && $portfolio->replay_cursor_at !== null) {
            $clock = Carbon::createFromFormat('Y-m-d H:i:s', $portfolio->replay_cursor_at->format('Y-m-d H:i:s'), $calendarService->timezone());
        }

        if ($this->enforceScheduleGates) {
            if (! $portfolio->automation_enabled) {
                return;
            }

            $session = $calendarService->sessionDetails($clock);
            $allowDailyPostCloseQueue = ($session['is_session_available'] ?? true)
                && $this->timeframe === '1d'
                && $calendarService->isDailySessionCompleted($clock);

            if (! ($session['is_open'] ?? false) && ! $allowDailyPostCloseQueue) {
                $automatedTrading->recordConsolidatedSessionSkip($portfolio, $this->timeframe, $session, $this->runUuid, $clock);

                return;
            }
        }

        if ($this->strategyId <= 0) {
            $instrument = Instrument::query()->find($this->instrumentId);
            if ($instrument === null) {
                return;
            }

            $automatedTrading->evaluateInstrumentWithSelector(
                portfolio: $portfolio,
                instrument: $instrument,
                timeframe: $this->timeframe,
                enforceScheduleGates: $this->enforceScheduleGates,
                asOf: $asOf,
                runUuid: $this->runUuid,
            );

            return;
        }

        $strategy = TradingStrategy::query()->find($this->strategyId);
        $instrument = Instrument::query()->find($this->instrumentId);

        if ($strategy === null || $instrument === null) {
            return;
        }

        $automatedTrading->evaluateAndExecute(
            portfolio: $portfolio,
            strategy: $strategy,
            instrument: $instrument,
            timeframe: $this->timeframe,
            enforceScheduleGates: $this->enforceScheduleGates,
            asOf: $asOf,
            runUuid: $this->runUuid,
        );
    }

    public function failed(Throwable $exception): void
    {
        $portfolio = PaperPortfolio::query()->find($this->portfolioId);
        if ($portfolio === null) {
            Log::error('Queued strategy job failed without existing portfolio.', [
                'run_uuid' => $this->runUuid ?? 'queue-fail',
                'portfolio_id' => $this->portfolioId,
                'strategy_id' => $this->strategyId,
                'instrument_id' => $this->instrumentId,
                'error' => $exception->getMessage(),
            ]);

            return;
        }

        $strategyId = TradingStrategy::query()->whereKey($this->strategyId)->exists() ? $this->strategyId : null;
        $instrumentId = Instrument::query()->whereKey($this->instrumentId)->exists() ? $this->instrumentId : null;

        AutomationLog::query()->create([
            'run_uuid' => $this->runUuid ?? 'queue-fail',
            'portfolio_id' => $portfolio->id,
            'user_id' => $portfolio->user_id,
            'strategy_id' => $strategyId,
            'instrument_id' => $instrumentId,
            'execution_mode' => 'QUEUE_WORKER',
            'timeframe' => $this->timeframe,
            'decision' => 'ERROR',
            'error_message' => 'Queued strategy job failed: '.$exception->getMessage(),
        ]);
    }
}
