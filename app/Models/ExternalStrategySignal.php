<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'webhook_event_id',
    'portfolio_id',
    'user_id',
    'instrument_id',
    'strategy_id',
    'order_id',
    'source',
    'timeframe',
    'external_action',
    'internal_action',
    'cross_validation_status',
    'shadow_mode',
    'execution_status',
    'signal_price',
    'proposed_stop_loss',
    'proposed_target',
    'data_source',
    'candle_time',
    'expires_at',
    'reason',
    'details_json',
])]
class ExternalStrategySignal extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'shadow_mode' => 'boolean',
            'signal_price' => 'decimal:4',
            'proposed_stop_loss' => 'decimal:4',
            'proposed_target' => 'decimal:4',
            'candle_time' => 'datetime',
            'expires_at' => 'datetime',
            'details_json' => 'array',
        ];
    }

    public function webhookEvent(): BelongsTo
    {
        return $this->belongsTo(TradingViewWebhookEvent::class, 'webhook_event_id');
    }

    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(PaperPortfolio::class, 'portfolio_id');
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }

    public function strategy(): BelongsTo
    {
        return $this->belongsTo(TradingStrategy::class, 'strategy_id');
    }
}
