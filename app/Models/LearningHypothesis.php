<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'owner_scope_id',
    'portfolio_id',
    'strategy_id',
    'experiment_id',
    'pattern_code',
    'hypothesis_type',
    'status',
    'supporting_trade_count',
    'total_relevant_trades',
    'support_ratio',
    'statistical_support_json',
    'proposed_adjustment_json',
    'title',
    'statement',
    'dedup_key',
])]
class LearningHypothesis extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::saving(function (self $model): void {
            $model->owner_scope_id = (int) ($model->user_id ?? 0);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'owner_scope_id' => 'integer',
            'supporting_trade_count' => 'integer',
            'total_relevant_trades' => 'integer',
            'support_ratio' => 'decimal:4',
            'statistical_support_json' => 'array',
            'proposed_adjustment_json' => 'array',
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

    public function strategy(): BelongsTo
    {
        return $this->belongsTo(TradingStrategy::class, 'strategy_id');
    }

    public function experiment(): BelongsTo
    {
        return $this->belongsTo(LearningExperiment::class, 'experiment_id');
    }
}
