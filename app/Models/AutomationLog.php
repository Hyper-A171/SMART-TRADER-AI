<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'run_uuid',
    'portfolio_id',
    'user_id',
    'strategy_id',
    'instrument_id',
    'order_id',
    'strategy_version',
    'execution_mode',
    'data_source',
    'timeframe',
    'candle_time',
    'duration_ms',
    'decision',
    'rejection_code',
    'reason',
    'error_message',
    'indicators_json',
    'risk_json',
])]
class AutomationLog extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'candle_time' => 'datetime',
            'duration_ms' => 'integer',
            'indicators_json' => 'array',
            'risk_json' => 'array',
        ];
    }

    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(PaperPortfolio::class, 'portfolio_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function strategy(): BelongsTo
    {
        return $this->belongsTo(TradingStrategy::class, 'strategy_id');
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PaperOrder::class, 'order_id');
    }
}
