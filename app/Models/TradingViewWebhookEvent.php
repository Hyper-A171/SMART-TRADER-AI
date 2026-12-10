<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'event_id',
    'provider_mode',
    'auth_status',
    'processing_status',
    'symbol',
    'exchange',
    'timeframe',
    'action',
    'strategy_code',
    'schema_version',
    'signal_price',
    'candle_timestamp',
    'alert_timestamp',
    'source_ip',
    'payload_hash',
    'sanitized_payload',
    'rejection_reason',
    'error_message',
    'received_at',
    'processed_at',
])]
class TradingViewWebhookEvent extends Model
{
    protected $table = 'tradingview_webhook_events';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'signal_price' => 'decimal:4',
            'candle_timestamp' => 'datetime',
            'alert_timestamp' => 'datetime',
            'sanitized_payload' => 'array',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    public function externalSignals(): HasMany
    {
        return $this->hasMany(ExternalStrategySignal::class, 'webhook_event_id');
    }
}
