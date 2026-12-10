<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'symbol',
    'exchange',
    'provider_code',
    'provider_instrument_id',
    'name',
    'isin',
    'series',
    'instrument_type',
    'sector',
    'lot_size',
    'tick_size',
    'last_price',
    'previous_close',
    'is_watchlist',
    'is_active',
    'is_demo_data',
    'data_source',
    'price_updated_at',
    'last_synced_at',
])]
class Instrument extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'lot_size' => 'integer',
            'tick_size' => 'decimal:4',
            'last_price' => 'decimal:4',
            'previous_close' => 'decimal:4',
            'is_watchlist' => 'boolean',
            'is_active' => 'boolean',
            'is_demo_data' => 'boolean',
            'price_updated_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeWatchlist(Builder $query): Builder
    {
        return $query->where('is_watchlist', true);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(PaperOrder::class);
    }

    public function positions(): HasMany
    {
        return $this->hasMany(PaperPosition::class);
    }

    public function trades(): HasMany
    {
        return $this->hasMany(PaperTrade::class);
    }

    public function marketCandles(): HasMany
    {
        return $this->hasMany(MarketCandle::class);
    }

    public function technicalIndicators(): HasMany
    {
        return $this->hasMany(TechnicalIndicator::class);
    }
}
