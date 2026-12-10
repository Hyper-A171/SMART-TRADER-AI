<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'strategy_id',
    'is_auto_enabled',
    'custom_parameters',
    'allowed_timeframes',
    'allowed_instrument_ids',
    'preferred_trading_style',
    'scan_scope',
])]
class UserStrategySetting extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_auto_enabled' => 'boolean',
            'custom_parameters' => 'array',
            'allowed_timeframes' => 'array',
            'allowed_instrument_ids' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function strategy(): BelongsTo
    {
        return $this->belongsTo(TradingStrategy::class, 'strategy_id');
    }
}
