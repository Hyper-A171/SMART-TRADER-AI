<?php

namespace App\Jobs;

use App\Models\TradingViewWebhookEvent;
use App\Services\TradingView\TradingViewSignalCrossValidationService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ProcessTradingViewSignalJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 120;

    /**
     * @var array<int, int>
     */
    public array $backoff = [10, 30, 60];

    public function __construct(
        public readonly int $webhookEventId,
    ) {}

    public function uniqueId(): string
    {
        return 'tv-webhook-event:'.$this->webhookEventId;
    }

    public function handle(TradingViewSignalCrossValidationService $crossValidator): void
    {
        $event = TradingViewWebhookEvent::query()->find($this->webhookEventId);
        if ($event === null || $event->processing_status === 'PROCESSED') {
            return;
        }

        $crossValidator->processEvent($event);
    }

    public function failed(Throwable $exception): void
    {
        TradingViewWebhookEvent::query()
            ->whereKey($this->webhookEventId)
            ->update([
                'processing_status' => 'FAILED',
                'error_message' => $exception->getMessage(),
                'processed_at' => now(),
            ]);
    }
}
