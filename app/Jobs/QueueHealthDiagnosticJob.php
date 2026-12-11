<?php

namespace App\Jobs;

use App\Models\AutomationHeartbeat;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class QueueHealthDiagnosticJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 30;

    public function __construct(
        public readonly string $diagnosticId,
        public readonly string $dispatchedAtIso,
        public readonly string $dispatchedBy = 'artisan',
    ) {}

    public function handle(): void
    {
        $startedAt = microtime(true);
        $tz = (string) config('trading.timezone', 'Asia/Kolkata');
        $startedCarbon = Carbon::now();
        $dispatchedAt = Carbon::parse($this->dispatchedAtIso);

        $existing = AutomationHeartbeat::query()->firstOrCreate(
            ['runner_key' => 'queue_worker'],
            ['status' => 'RUNNING']
        );

        $finishedCarbon = Carbon::now();
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000.0);
        $pickupLatencySeconds = max(0, (int) $dispatchedAt->diffInSeconds($startedCarbon, false));

        $existing->update([
            'status' => 'COMPLETED',
            'last_started_at' => $startedCarbon,
            'last_finished_at' => $finishedCarbon,
            'next_due_at' => $finishedCarbon->copy()->addMinutes(5),
            'last_duration_ms' => max(1, $durationMs),
            'last_error' => null,
            'last_summary_json' => [
                'diagnostic_id' => $this->diagnosticId,
                'dispatched_by' => $this->dispatchedBy,
                'queue_connection' => (string) config('queue.default'),
                'dispatched_at_ist' => $dispatchedAt->copy()->timezone($tz)->format('d M Y, H:i:s \I\S\T'),
                'started_at_ist' => $startedCarbon->copy()->timezone($tz)->format('d M Y, H:i:s \I\S\T'),
                'finished_at_ist' => $finishedCarbon->copy()->timezone($tz)->format('d M Y, H:i:s \I\S\T'),
                'pickup_latency_seconds' => $pickupLatencySeconds,
                'worker_pid' => getmypid() ?: null,
            ],
        ]);
    }
}
