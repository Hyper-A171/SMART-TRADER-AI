<?php

namespace App\Jobs;

use App\Models\Instrument;
use App\Models\User;
use App\Services\MarketData\MarketDataHealthService;
use App\Services\MarketData\MarketDataIngestionService;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

class BackfillWatchlistCandlesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 90;

    public function __construct(
        public readonly int $instrumentId,
        public readonly string $timeframe,
        public readonly int $lookbackDays,
        public readonly string $batchId,
        public readonly ?int $actorId = null,
    ) {}

    public function handle(
        MarketDataHealthService $healthService,
        MarketDataIngestionService $ingestionService,
    ): void {
        $connection = $healthService->getPrimaryConnection();
        $instrument = Instrument::query()->find($this->instrumentId);
        $actor = $this->actorId !== null ? User::query()->find($this->actorId) : null;

        if ($connection === null || ! $connection->isConnectedAndUsable() || $instrument === null) {
            $this->recordResult(
                symbol: $instrument?->symbol ?? ('#'.$this->instrumentId),
                instrumentId: $this->instrumentId,
                upserted: 0,
                rejected: 0,
                failedReason: $connection === null ? 'Provider not configured' : 'Provider disconnected or instrument missing'
            );

            return;
        }

        $to = Carbon::now('Asia/Kolkata');
        $from = $to->copy()->subDays(max(1, $this->lookbackDays));

        try {
            $run = $ingestionService->syncHistoricalCandles(
                connection: $connection,
                instrument: $instrument,
                timeframe: $this->timeframe,
                from: $from,
                to: $to,
                actor: $actor,
            );

            $failedReason = $run->status === 'FAILED' ? ($run->error_message ?: 'Backfill failed') : null;
            $this->recordResult(
                symbol: $instrument->symbol,
                instrumentId: $instrument->id,
                upserted: (int) $run->records_upserted,
                rejected: (int) $run->records_rejected,
                failedReason: $failedReason
            );
        } catch (Throwable $e) {
            $this->recordResult(
                symbol: $instrument->symbol,
                instrumentId: $instrument->id,
                upserted: 0,
                rejected: 0,
                failedReason: $e->getMessage()
            );

            throw $e;
        }
    }

    private function recordResult(
        string $symbol,
        int $instrumentId,
        int $upserted,
        int $rejected,
        ?string $failedReason,
    ): void {
        $lock = Cache::lock('lock:backfill_batch:'.$this->batchId, 10);
        $lock->block(5, function () use ($symbol, $instrumentId, $upserted, $rejected, $failedReason): void {
            $key = 'integrations:backfill_batch_latest';
            $state = Cache::get($key, []);
            if (! is_array($state) || ($state['batch_id'] ?? '') !== $this->batchId) {
                return;
            }

            $state['completed_instruments'] = (int) ($state['completed_instruments'] ?? 0) + 1;
            $state['candles_upserted'] = (int) ($state['candles_upserted'] ?? 0) + $upserted;
            $state['candles_rejected'] = (int) ($state['candles_rejected'] ?? 0) + $rejected;

            $failed = is_array($state['failed_instruments'] ?? null) ? $state['failed_instruments'] : [];
            if ($failedReason !== null) {
                $failed[$instrumentId] = [
                    'instrument_id' => $instrumentId,
                    'symbol' => $symbol,
                    'reason' => $failedReason,
                ];
            } else {
                unset($failed[$instrumentId]);
            }
            $state['failed_instruments'] = $failed;

            $total = max(1, (int) ($state['total_instruments'] ?? 1));
            if ($state['completed_instruments'] >= $total) {
                $state['status'] = count($failed) > 0 ? 'PARTIAL' : 'COMPLETED';
                $state['finished_at_ist'] = Carbon::now('Asia/Kolkata')->format('d M Y, H:i:s \I\S\T');
            } else {
                $state['status'] = 'RUNNING';
            }

            Cache::put($key, $state, now()->addDays(2));
        });
    }
}
