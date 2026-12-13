<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'instrument_id',
    'timeframe',
    'candle_time',
    'candle_end_time',
    'open',
    'high',
    'low',
    'close',
    'volume',
    'source',
    'provider',
    'is_demo',
    'is_completed',
    'is_adjusted',
    'adjustment_factor',
    'quality_status',
    'ingested_at',
])]
class MarketCandle extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'candle_time' => 'datetime',
            'candle_end_time' => 'datetime',
            'open' => 'decimal:4',
            'high' => 'decimal:4',
            'low' => 'decimal:4',
            'close' => 'decimal:4',
            'volume' => 'integer',
            'is_demo' => 'boolean',
            'is_completed' => 'boolean',
            'is_adjusted' => 'boolean',
            'adjustment_factor' => 'decimal:6',
            'ingested_at' => 'datetime',
        ];
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }

    /**
     * Interpret the exchange-time candle_time in Asia/Kolkata and return canonical UTC.
     */
    public function candleTimeUtc(): Carbon
    {
        $tz = (string) config('trading.timezone', 'Asia/Kolkata');

        return Carbon::createFromFormat('Y-m-d H:i:s', $this->candle_time->format('Y-m-d H:i:s'), $tz)->utc();
    }

    /**
     * Interpret optional candle_end_time in Asia/Kolkata and return canonical UTC.
     */
    public function candleEndTimeUtc(): ?Carbon
    {
        if ($this->candle_end_time === null) {
            return null;
        }

        $tz = (string) config('trading.timezone', 'Asia/Kolkata');

        return Carbon::createFromFormat('Y-m-d H:i:s', $this->candle_end_time->format('Y-m-d H:i:s'), $tz)->utc();
    }
}
