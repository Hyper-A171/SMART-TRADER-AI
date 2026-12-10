<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'provider_code',
    'sync_type',
    'status',
    'timeframe',
    'records_fetched',
    'records_upserted',
    'records_rejected',
    'duration_ms',
    'summary_json',
    'error_message',
    'triggered_by',
    'started_at',
    'finished_at',
])]
class MarketDataSyncRun extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'records_fetched' => 'integer',
            'records_upserted' => 'integer',
            'records_rejected' => 'integer',
            'duration_ms' => 'integer',
            'summary_json' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }
}
