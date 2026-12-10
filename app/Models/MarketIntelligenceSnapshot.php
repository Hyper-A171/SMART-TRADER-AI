<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'instrument_id',
    'timeframe',
    'data_mode',
    'data_source',
    'is_demo',
    'candle_time',
    'regime',
    'supertrend_direction',
    'fear_greed_score',
    'z_score',
    'obv',
    'sortino_ratio',
    'breadth_ratio',
    'panic_selling_flag',
    'fomo_buying_flag',
    'metrics_json',
    'computed_at',
])]
class MarketIntelligenceSnapshot extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_demo' => 'boolean',
            'candle_time' => 'datetime',
            'supertrend_direction' => 'integer',
            'fear_greed_score' => 'decimal:2',
            'z_score' => 'decimal:4',
            'obv' => 'decimal:4',
            'sortino_ratio' => 'decimal:4',
            'breadth_ratio' => 'decimal:4',
            'panic_selling_flag' => 'boolean',
            'fomo_buying_flag' => 'boolean',
            'metrics_json' => 'array',
            'computed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }
}
