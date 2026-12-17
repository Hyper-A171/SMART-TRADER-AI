<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id',
    'portfolio_id',
    'trade_id',
    'error_report_id',
    'strategy_id',
    'instrument_id',
    'status',
    'outcome_type',
    'exit_category',
    'exit_reason',
    'is_partial_close',
    'fifo_lots_count',
    'entry_decision_snapshot_json',
    'entry_indicators_json',
    'exit_indicators_json',
    'entry_regime',
    'exit_regime',
    'primary_classification',
    'decision_quality_category',
    'confidence_score',
    'bayesian_posterior_prob',
    'slippage_estimate',
    'planned_risk_reward',
    'realized_risk_reward',
    'math_evidence_json',
    'analysis_summary',
    'failure_reason',
    'investigated_at',
    'reassessed_at',
])]
class TradeInvestigation extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_partial_close' => 'boolean',
            'fifo_lots_count' => 'integer',
            'entry_decision_snapshot_json' => 'array',
            'entry_indicators_json' => 'array',
            'exit_indicators_json' => 'array',
            'math_evidence_json' => 'array',
            'confidence_score' => 'decimal:4',
            'bayesian_posterior_prob' => 'decimal:4',
            'slippage_estimate' => 'decimal:4',
            'planned_risk_reward' => 'decimal:4',
            'realized_risk_reward' => 'decimal:4',
            'investigated_at' => 'datetime',
            'reassessed_at' => 'datetime',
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

    public function trade(): BelongsTo
    {
        return $this->belongsTo(PaperTrade::class, 'trade_id');
    }

    public function errorReport(): BelongsTo
    {
        return $this->belongsTo(TradeErrorReport::class, 'error_report_id');
    }

    public function strategy(): BelongsTo
    {
        return $this->belongsTo(TradingStrategy::class, 'strategy_id');
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }

    public function insights(): HasMany
    {
        return $this->hasMany(TradeLearningInsight::class, 'investigation_id');
    }
}
