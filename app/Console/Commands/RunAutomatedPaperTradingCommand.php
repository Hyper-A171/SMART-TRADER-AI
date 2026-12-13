<?php

namespace App\Console\Commands;

use App\Jobs\MonitorPaperPositionsJob;
use App\Jobs\RunAutomatedStrategyJob;
use App\Models\Instrument;
use App\Models\PaperPortfolio;
use App\Models\TradingStrategy;
use App\Models\UserStrategySetting;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\MarketData\MarketDataService;
use App\Services\Trading\AutomationControlService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class RunAutomatedPaperTradingCommand extends Command
{
    protected $signature = 'trading:run-automation
        {--timeframe=15m : Candle timeframe to evaluate (5m, 15m, 1h, 1d)}
        {--portfolio= : Specific portfolio ID to scan}
        {--queued : Dispatch evaluation jobs asynchronously to Laravel Queue instead of synchronous execution}';

    protected $description = 'Autonomous scheduled NSE paper trading scanner: enforces exchange calendar, risk limits, and decision logging.';

    public function handle(
        AutomationControlService $controlService,
        ExchangeCalendarService $calendarService,
    ): int {
        if (config('trading.real_trading_enabled', false) !== false || ! config('trading.paper_only', true)) {
            $this->error('Real trading is permanently disabled.');

            return self::FAILURE;
        }

        if (! (bool) config('trading.automation.enabled_in_environment', false)) {
            $this->info('Automation runner disabled in environment configuration.');

            return self::SUCCESS;
        }

        $timeframe = (string) $this->option('timeframe');
        if (! in_array($timeframe, MarketDataService::SUPPORTED_TIMEFRAMES, true)) {
            $this->error(sprintf('Unsupported timeframe "%s".', $timeframe));

            return self::FAILURE;
        }

        $runnerKey = 'scanner_'.$timeframe;
        $lock = Cache::lock('trading:lock:'.$runnerKey, 120);
        if (! $lock->get()) {
            $this->warn(sprintf('Previous %s automation scan is still running; overlap skipped.', $timeframe));

            return self::SUCCESS;
        }

        $startedAt = microtime(true);
        $runUuid = (string) Str::uuid();
        $intervalMinutes = $timeframe === '1d' ? 1440 : max(5, (int) config('trading.automation.scan_interval_minutes', 15));
        $nextDueAt = Carbon::now()->addMinutes($intervalMinutes);

        $controlService->recordHeartbeatStart('scheduler', Carbon::now()->addMinute());
        $controlService->recordHeartbeatStart($runnerKey, $nextDueAt);

        try {
            if ($controlService->isGlobalEmergencyStopped()) {
                $controlService->recordHeartbeatFinish($runnerKey, 'EMERGENCY_STOP', $this->elapsedMs($startedAt), ['skipped' => 'global_emergency_stop'], null, $nextDueAt);
                $controlService->recordHeartbeatFinish('scheduler', 'EMERGENCY_STOP', $this->elapsedMs($startedAt), ['skipped' => 'global_emergency_stop'], null, Carbon::now()->addMinute());
                $this->warn('Global Emergency Stop is active; scanner entries skipped cleanly.');

                return self::SUCCESS;
            }

            $portfolioQuery = PaperPortfolio::query()
                ->where('is_active', true)
                ->where('is_paper_only', true)
                ->where('automation_enabled', true);

            $portfolioOption = $this->option('portfolio');
            if ($portfolioOption !== null && $portfolioOption !== '') {
                $portfolioQuery->whereKey((int) $portfolioOption);
            }

            $portfolios = $portfolioQuery->get();
            $strategies = TradingStrategy::query()
                ->where('status', 'ACTIVE')
                ->where('is_experimental', false)
                ->orderBy('id')
                ->get();

            $instruments = Instrument::query()->active()->watchlist()->orderBy('id')->get();
            $useQueue = (bool) $this->option('queued');
            $dispatched = 0;

            foreach ($portfolios as $portfolio) {
                $clock = ($portfolio->data_mode === 'HISTORICAL_REPLAY' && $portfolio->replay_cursor_at !== null)
                    ? $portfolio->replay_cursor_at->copy()->timezone($calendarService->timezone())
                    : null;
                $asOfIso = $clock?->toIso8601String();

                if ($useQueue) {
                    MonitorPaperPositionsJob::dispatch($portfolio->id, true, $asOfIso, $runUuid);
                } else {
                    MonitorPaperPositionsJob::dispatchSync($portfolio->id, true, $asOfIso, $runUuid);
                }

                $portfolio->refresh();
                if ($portfolio->emergency_stop_active) {
                    continue;
                }

                $userSettings = UserStrategySetting::query()
                    ->where('user_id', $portfolio->user_id)
                    ->get()
                    ->keyBy('strategy_id');

                foreach ($strategies as $strategy) {
                    $setting = $userSettings->get($strategy->id);
                    $enabled = $setting !== null ? (bool) $setting->is_auto_enabled : (bool) $strategy->is_auto_enabled;

                    if (! $enabled) {
                        continue;
                    }

                    foreach ($instruments as $instrument) {
                        $dispatched++;
                        if ($useQueue) {
                            RunAutomatedStrategyJob::dispatch(
                                $portfolio->id,
                                $strategy->id,
                                $instrument->id,
                                $timeframe,
                                true,
                                $asOfIso,
                                $runUuid
                            );
                        } else {
                            RunAutomatedStrategyJob::dispatchSync(
                                $portfolio->id,
                                $strategy->id,
                                $instrument->id,
                                $timeframe,
                                true,
                                $asOfIso,
                                $runUuid
                            );
                        }
                    }
                }
            }

            $summary = [
                'run_uuid' => $runUuid,
                'timeframe' => $timeframe,
                'portfolios' => $portfolios->count(),
                'evaluations_dispatched' => $dispatched,
                'instruments' => $instruments->count(),
                'queued' => $useQueue,
            ];

            $duration = $this->elapsedMs($startedAt);
            $controlService->recordHeartbeatFinish($runnerKey, 'OK', $duration, $summary, null, $nextDueAt);
            $controlService->recordHeartbeatFinish('scheduler', 'OK', $duration, $summary, null, Carbon::now()->addMinute());

            $this->info(sprintf(
                'Automation scan (%s) completed: %d portfolio(s), %d evaluation(s), %d watchlist stock(s).',
                $timeframe,
                $portfolios->count(),
                $dispatched,
                $instruments->count()
            ));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $duration = $this->elapsedMs($startedAt);
            $controlService->recordHeartbeatFinish($runnerKey, 'ERROR', $duration, ['run_uuid' => $runUuid], $e->getMessage(), $nextDueAt);
            $controlService->recordHeartbeatFinish('scheduler', 'ERROR', $duration, ['run_uuid' => $runUuid], $e->getMessage(), Carbon::now()->addMinute());
            $this->error('Automation scan failed: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }

    private function elapsedMs(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000.0);
    }
}
