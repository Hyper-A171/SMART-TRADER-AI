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
    'data_mode',
    'strategy_id',
    'instrument_id',
    'strategy_version_id',
    'experiment_id',
    'memory_type',
    'market_regime',
    'horizon_code',
    'memory_key',
    'sample_size',
    'win_count',
    'loss_count',
    'bayesian_alpha',
    'bayesian_beta',
    'posterior_win_prob',
    'confidence_low',
    'confidence_high',
    'expectancy',
    'profit_factor',
    'max_drawdown_pct',
    'sharpe_ratio',
    'sortino_ratio',
    'avg_slippage',
    'avg_charges',
    'evidence_json',
    'notes',
    'last_observed_at',
])]
class LearningMemory extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'owner_scope_id' => 'integer',
            'sample_size' => 'integer',
            'win_count' => 'integer',
            'loss_count' => 'integer',
            'bayesian_alpha' => 'decimal:4',
            'bayesian_beta' => 'decimal:4',
            'posterior_win_prob' => 'decimal:4',
            'confidence_low' => 'decimal:4',
            'confidence_high' => 'decimal:4',
            'expectancy' => 'decimal:4',
            'profit_factor' => 'decimal:4',
            'max_drawdown_pct' => 'decimal:4',
            'sharpe_ratio' => 'decimal:4',
            'sortino_ratio' => 'decimal:4',
            'avg_slippage' => 'decimal:4',
            'avg_charges' => 'decimal:4',
            'evidence_json' => 'array',
            'last_observed_at' => 'datetime',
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

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }

    public function strategyVersion(): BelongsTo
    {
        return $this->belongsTo(ModelVersion::class, 'strategy_version_id');
    }

    public function experiment(): BelongsTo
    {
        return $this->belongsTo(LearningExperiment::class, 'experiment_id');
    }
}
