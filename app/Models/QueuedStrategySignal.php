<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'portfolio_id',
    'user_id',
    'strategy_id',
    'instrument_id',
    'order_id',
    'timeframe',
    'action',
    'signal_candle_time',
    'signal_close_price',
    'stop_loss_price',
    'target_price',
    'data_source',
    'execution_mode',
    'status',
    'expires_at',
    'reason',
])]
class QueuedStrategySignal extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'signal_candle_time' => 'datetime',
            'signal_close_price' => 'decimal:4',
            'stop_loss_price' => 'decimal:4',
            'target_price' => 'decimal:4',
            'expires_at' => 'datetime',
        ];
    }

    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(PaperPortfolio::class, 'portfolio_id');
    }

    public function strategy(): BelongsTo
    {
        return $this->belongsTo(TradingStrategy::class, 'strategy_id');
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }
}
