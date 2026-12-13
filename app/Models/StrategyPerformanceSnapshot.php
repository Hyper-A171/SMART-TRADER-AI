<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'portfolio_id',
    'strategy_id',
    'model_version_id',
    'snapshot_scope',
    'total_trades',
    'win_rate',
    'expectancy',
    'profit_factor',
    'max_drawdown_pct',
    'avg_reward_risk',
    'trade_frequency_per_day',
    'total_charges',
    'net_pnl',
    'regime_breakdown_json',
    'captured_at',
])]
class StrategyPerformanceSnapshot extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_trades' => 'integer',
            'win_rate' => 'decimal:4',
            'expectancy' => 'decimal:4',
            'profit_factor' => 'decimal:4',
            'max_drawdown_pct' => 'decimal:4',
            'avg_reward_risk' => 'decimal:4',
            'trade_frequency_per_day' => 'decimal:4',
            'total_charges' => 'decimal:4',
            'net_pnl' => 'decimal:4',
            'regime_breakdown_json' => 'array',
            'captured_at' => 'datetime',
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

    public function modelVersion(): BelongsTo
    {
        return $this->belongsTo(ModelVersion::class, 'model_version_id');
    }
}
