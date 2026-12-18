<?php

namespace App\Console\Commands;

use App\Jobs\MonitorPaperPositionsJob;
use App\Jobs\RunAutomatedStrategyJob;
use App\Models\Instrument;
use App\Models\PaperPortfolio;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\MarketData\MarketDataAccessService;
use App\Services\MarketData\MarketDataHealthService;
use App\Services\MarketData\MarketDataService;
use App\Services\Trading\AutomatedTradingService;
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
        AutomatedTradingService $automatedTrading,
        MarketDataAccessService $accessService,
        MarketDataHealthService $healthService,
    ): int {
        if (! $controlService->isPaperOnlyRuntimeValid()) {
            $this->error('Real trading is permanently disabled.');

            return self::FAILURE;
        }

        if (! $controlService->isEnvironmentRunnerEnabled()) {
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
                ->where('automation_enabled', true)
                ->orderByRaw("CASE WHEN data_mode = 'LIVE_MARKET_PAPER' THEN 0 ELSE 1 END")
                ->orderBy('id');

            $portfolioOption = $this->option('portfolio');
            if ($portfolioOption !== null && $portfolioOption !== '') {
                $portfolioQuery->whereKey((int) $portfolioOption);
            }

            $portfolios = $portfolioQuery->get();
            $strategiesByUser = [];
            $withoutStrategy = 0;

            $instruments = null;
            $useQueue = (bool) $this->option('queued');
            $dispatched = 0;
            $skippedClosedPortfolios = 0;
            $lastClosedSession = null;
            $liveHealthSnapshot = null;

            foreach ($portfolios as $portfolio) {
                $clock = ($portfolio->data_mode === 'HISTORICAL_REPLAY' && $portfolio->replay_cursor_at !== null)
                    ? Carbon::createFromFormat('Y-m-d H:i:s', $portfolio->replay_cursor_at->format('Y-m-d H:i:s'), $calendarService->timezone())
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

                $session = $calendarService->sessionDetails($clock);
                $allowDailyPostCloseQueue = ($session['is_session_available'] ?? true)
                    && $timeframe === '1d'
                    && $calendarService->isDailySessionCompleted($clock);

                if (! ($session['is_open'] ?? false) && ! $allowDailyPostCloseQueue) {
                    $automatedTrading->recordConsolidatedSessionSkip($portfolio, $timeframe, $session, $runUuid, $clock);
                    $skippedClosedPortfolios++;
                    $lastClosedSession = $session;

                    continue;
                }

                if (strtoupper((string) ($portfolio->data_mode ?: 'DEMO')) === 'LIVE_MARKET_PAPER') {
                    $portfolio->loadMissing('user');
                    if (! $accessService->isAuthorizedOwner($portfolio->user)) {
                        $controlService->autoPausePortfolio($portfolio, $accessService->denialReason(), 'DATA_ENTITLEMENT_REQUIRED');

                        continue;
                    }

                    $liveHealthSnapshot ??= $healthService->getHealthSnapshot();
                    if (! ($liveHealthSnapshot['is_usable'] ?? false)) {
                        $reason = sprintf(
                            'Market data provider unavailable (%s); new LIVE_MARKET_PAPER entries auto-paused.',
                            (string) ($liveHealthSnapshot['connection_status'] ?? 'NOT_CONNECTED')
                        );
                        $controlService->autoPausePortfolio($portfolio, $reason, 'PROVIDER_DISCONNECTED');

                        continue;
                    }
                }

                $strategies = $strategiesByUser[$portfolio->user_id] ??= $controlService->enabledScannerStrategies($portfolio->user_id);
                if ($strategies === []) {
                    $withoutStrategy++;

                    continue;
                }

                $instruments ??= Instrument::query()->active()->watchlist()->orderBy('id')->get();
                $useSelector = (bool) config('trading.learning.predictive.strategy_selection_enabled', true);

                if ($useSelector) {
                    foreach ($instruments as $instrument) {
                        $dispatched++;
                        if ($useQueue) {
                            RunAutomatedStrategyJob::dispatch(
                                $portfolio->id,
                                0,
                                $instrument->id,
                                $timeframe,
                                true,
                                $asOfIso,
                                $runUuid
                            );
                        } else {
                            RunAutomatedStrategyJob::dispatchSync(
                                $portfolio->id,
                                0,
                                $instrument->id,
                                $timeframe,
                                true,
                                $asOfIso,
                                $runUuid
                            );
                        }
                    }
                } else {
                    foreach ($strategies as $strategy) {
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
            }

            if ($dispatched === 0 && $skippedClosedPortfolios > 0) {
                $nextEligible = $calendarService->nextEligibleScannerRunAt(null, $timeframe);
                if ($nextEligible !== null) {
                    $nextDueAt = $nextEligible->copy()->utc();
                }
            }

            $instrumentCount = $instruments !== null ? $instruments->count() : 0;
            $summary = [
                'run_uuid' => $runUuid,
                'timeframe' => $timeframe,
                'portfolios' => $portfolios->count(),
                'skipped_closed_portfolios' => $skippedClosedPortfolios,
                'session_status' => $lastClosedSession['status'] ?? null,
                'next_session_at' => $lastClosedSession['next_open_at'] ?? null,
                'evaluations_dispatched' => $dispatched,
                'portfolios_without_enabled_strategy' => $withoutStrategy,
                'instruments' => $instrumentCount,
                'queued' => $useQueue,
            ];

            $duration = $this->elapsedMs($startedAt);
            $controlService->recordHeartbeatFinish($runnerKey, 'OK', $duration, $summary, null, $nextDueAt);
            $controlService->recordHeartbeatFinish('scheduler', 'OK', $duration, $summary, null, Carbon::now()->addMinute());

            $this->info(sprintf(
                'Automation scan (%s) completed: %d portfolio(s), %d skipped (market closed), %d evaluation(s), %d watchlist stock(s).',
                $timeframe,
                $portfolios->count(),
                $skippedClosedPortfolios,
                $dispatched,
                $instrumentCount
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
