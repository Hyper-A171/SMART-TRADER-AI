<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'trade_id',
    'strategy_id',
    'outcome_type',
    'root_cause_category',
    'severity',
    'predicted_return_pct',
    'actual_return_pct',
    'summary',
    'findings_json',
    'market_conditions_json',
    'investigated_at',
])]
class TradeErrorReport extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'predicted_return_pct' => 'decimal:4',
            'actual_return_pct' => 'decimal:4',
            'findings_json' => 'array',
            'market_conditions_json' => 'array',
            'investigated_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function trade(): BelongsTo
    {
        return $this->belongsTo(PaperTrade::class, 'trade_id');
    }

    public function strategy(): BelongsTo
    {
        return $this->belongsTo(TradingStrategy::class, 'strategy_id');
    }
}
