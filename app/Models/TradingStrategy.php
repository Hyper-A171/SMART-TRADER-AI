<?php

namespace App\Models;

use App\Enums\TradingStyle;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'created_by_user_id',
    'code',
    'name',
    'trading_style',
    'status',
    'is_experimental',
    'is_auto_enabled',
    'description',
    'parameters',
    'risk_rules',
])]
class TradingStrategy extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'trading_style' => TradingStyle::class,
            'is_experimental' => 'boolean',
            'is_auto_enabled' => 'boolean',
            'parameters' => 'array',
            'risk_rules' => 'array',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function userSettings(): HasMany
    {
        return $this->hasMany(UserStrategySetting::class, 'strategy_id');
    }

    public function backtestResults(): HasMany
    {
        return $this->hasMany(BacktestResult::class, 'strategy_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(PaperOrder::class, 'strategy_id');
    }

    public function positions(): HasMany
    {
        return $this->hasMany(PaperPosition::class, 'strategy_id');
    }

    public function trades(): HasMany
    {
        return $this->hasMany(PaperTrade::class, 'strategy_id');
    }
}
