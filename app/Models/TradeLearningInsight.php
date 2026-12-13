<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'portfolio_id',
    'investigation_id',
    'trade_id',
    'strategy_id',
    'instrument_id',
    'insight_type',
    'category_code',
    'classification',
    'confidence_score',
    'market_regime',
    'is_reusable_pattern',
    'evidence_json',
    'description',
])]
class TradeLearningInsight extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'confidence_score' => 'decimal:4',
            'is_reusable_pattern' => 'boolean',
            'evidence_json' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(PaperPortfolio::class, 'portfolio_id');
    }

    public function investigation(): BelongsTo
    {
        return $this->belongsTo(TradeInvestigation::class, 'investigation_id');
    }

    public function trade(): BelongsTo
    {
        return $this->belongsTo(PaperTrade::class, 'trade_id');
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
