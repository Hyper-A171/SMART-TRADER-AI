<?php

namespace App\Console\Commands;

use App\Jobs\QueueHealthDiagnosticJob;
use App\Models\AutomationHeartbeat;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class QueueDiagnosticCommand extends Command
{
    protected $signature = 'trading:queue-diagnostic
        {--sync-check : Only report current queue worker diagnostic health without dispatching a new job}';

    protected $description = 'Dispatch a harmless diagnostic job to prove real background queue worker execution and inspect queue health.';

    public function handle(): int
    {
        $tz = (string) config('trading.timezone', 'Asia/Kolkata');
        $pendingCount = Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0;
        $failedCount = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;
        $oldestCreatedAt = Schema::hasTable('jobs') ? DB::table('jobs')->min('created_at') : null;
        $oldestPendingAgeSec = $oldestCreatedAt !== null ? max(0, time() - (int) $oldestCreatedAt) : 0;

        if (! $this->option('sync-check')) {
            $diagnosticId = (string) Str::uuid();
            $dispatchedAt = Carbon::now();

            $beat = AutomationHeartbeat::query()->firstOrNew(['runner_key' => 'queue_worker']);
            $prevSummary = is_array($beat->last_summary_json) ? $beat->last_summary_json : [];
            $beat->status = $beat->last_finished_at !== null ? $beat->status : 'PENDING_WORKER';
            $beat->last_summary_json = array_merge($prevSummary, [
                'latest_dispatched_id' => $diagnosticId,
                'latest_dispatched_at_ist' => $dispatchedAt->copy()->timezone($tz)->format('d M Y, H:i:s \I\S\T'),
            ]);
            $beat->save();

            QueueHealthDiagnosticJob::dispatch($diagnosticId, $dispatchedAt->toIso8601String(), 'cli');

            $this->info(sprintf(
                'Dispatched QueueHealthDiagnosticJob [%s] onto "%s" queue at %s.',
                $diagnosticId,
                (string) config('queue.default'),
                $dispatchedAt->copy()->timezone($tz)->format('d M Y, H:i:s \I\S\T')
            ));
        }

        $beat = AutomationHeartbeat::query()->where('runner_key', 'queue_worker')->first();
        $this->line(sprintf(
            'Queue Status: connection=%s | pending_jobs=%d (oldest=%ds) | failed_jobs=%d | last_worker_completed=%s',
            (string) config('queue.default'),
            $pendingCount,
            $oldestPendingAgeSec,
            $failedCount,
            $beat?->last_finished_at?->copy()->timezone($tz)->format('d M Y, H:i:s \I\S\T') ?? 'NEVER'
        ));

        return self::SUCCESS;
    }
}
