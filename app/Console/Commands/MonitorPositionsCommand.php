<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Enums\PositionStatus;
use App\Jobs\MonitorPaperPositionsJob;
use App\Models\PaperPortfolio;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\Trading\AutomationControlService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class MonitorPositionsCommand extends Command
{
    protected $signature = 'trading:monitor-positions {--queued : Dispatch monitoring jobs to queue instead of sync}';

    protected $description = 'Scheduled heartbeat & position monitor: checks SL/Target exits, pending LIMIT fills, and intraday square-off.';

    public function handle(
        AutomationControlService $controlService,
        ExchangeCalendarService $calendarService,
    ): int {
        if (config('trading.real_trading_enabled', false) !== false || ! config('trading.paper_only', true)) {
            $this->error('Real trading is permanently disabled.');

            return self::FAILURE;
        }

        $lock = Cache::lock('trading:lock:monitor', 55);
        if (! $lock->get()) {
            return self::SUCCESS;
        }

        $startedAt = microtime(true);
        $runUuid = (string) Str::uuid();
        $nextDueAt = Carbon::now()->addMinute();
        $useQueue = (bool) $this->option('queued');

        $controlService->recordHeartbeatStart('scheduler', $nextDueAt);
        $controlService->recordHeartbeatStart('monitor', $nextDueAt);

        try {
            if (! (bool) config('trading.automation.enabled_in_environment', false)) {
                $duration = (int) round((microtime(true) - $startedAt) * 1000.0);
                $summary = [
                    'run_uuid' => $runUuid,
                    'skipped' => 'automation_runner_disabled',
                    'queued' => $useQueue,
                ];
                $controlService->recordHeartbeatFinish('monitor', 'IDLE', $duration, $summary, null, $nextDueAt);
                $controlService->recordHeartbeatFinish('scheduler', 'IDLE', $duration, $summary, null, $nextDueAt);
                $this->info('Automation runner disabled in environment configuration; monitor heartbeat recorded without dispatching jobs.');

                return self::SUCCESS;
            }

            $portfolios = PaperPortfolio::query()
                ->where('is_active', true)
                ->where('is_paper_only', true)
                ->where(function ($q): void {
                    $q->where('automation_enabled', true)
                        ->orWhereHas('positions', fn ($p) => $p->where('status', PositionStatus::Open->value))
                        ->orWhereHas('orders', fn ($o) => $o->where('status', OrderStatus::Open->value));
                })
                ->get();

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
            }

            $duration = (int) round((microtime(true) - $startedAt) * 1000.0);
            $summary = ['run_uuid' => $runUuid, 'monitored_portfolios' => $portfolios->count(), 'queued' => $useQueue];
            $controlService->recordHeartbeatFinish('monitor', 'OK', $duration, $summary, null, $nextDueAt);
            $controlService->recordHeartbeatFinish('scheduler', 'OK', $duration, $summary, null, $nextDueAt);

            return self::SUCCESS;
        } catch (Throwable $e) {
            $duration = (int) round((microtime(true) - $startedAt) * 1000.0);
            $controlService->recordHeartbeatFinish('monitor', 'ERROR', $duration, ['run_uuid' => $runUuid], $e->getMessage(), $nextDueAt);
            $controlService->recordHeartbeatFinish('scheduler', 'ERROR', $duration, ['run_uuid' => $runUuid], $e->getMessage(), $nextDueAt);
            $this->error('Monitor run failed: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
