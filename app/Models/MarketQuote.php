<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'instrument_id',
    'provider_code',
    'data_source',
    'last_price',
    'open_price',
    'high_price',
    'low_price',
    'close_price',
    'volume',
    'bid_price',
    'ask_price',
    'bid_qty',
    'ask_qty',
    'market_status',
    'freshness_status',
    'exchange_timestamp',
    'provider_timestamp',
    'received_at',
    'is_demo',
])]
class MarketQuote extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_price' => 'decimal:4',
            'open_price' => 'decimal:4',
            'high_price' => 'decimal:4',
            'low_price' => 'decimal:4',
            'close_price' => 'decimal:4',
            'volume' => 'integer',
            'bid_price' => 'decimal:4',
            'ask_price' => 'decimal:4',
            'bid_qty' => 'integer',
            'ask_qty' => 'integer',
            'exchange_timestamp' => 'datetime',
            'provider_timestamp' => 'datetime',
            'received_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }
}
