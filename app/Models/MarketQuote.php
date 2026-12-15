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

    public static function classifyAge(float $seconds): string
    {
        return match (true) {
            $seconds < 0 => 'UNAVAILABLE',
            $seconds > (int) config('trading.market_data.max_quote_age_seconds', 120) => 'STALE',
            $seconds > (int) config('trading.market_data.delayed_quote_threshold_seconds', 30) => 'DELAYED',
            default => 'REALTIME',
        };
    }

    public function currentFreshness(): string
    {
        $now = now();
        if (! $this->exchange_timestamp || ! $this->received_at
            || $this->exchange_timestamp->gt($now) || $this->received_at->gt($now)) {
            return 'UNAVAILABLE';
        }

        $age = max($this->exchange_timestamp->diffInSeconds($now), $this->received_at->diffInSeconds($now));
        $current = self::classifyAge($age);
        $stored = strtoupper((string) $this->freshness_status);
        if ($current === 'STALE' || $stored === 'STALE') {
            return 'STALE';
        }

        return in_array($stored, ['FRESH', 'REALTIME'], true) ? $current : $stored;
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }
}
