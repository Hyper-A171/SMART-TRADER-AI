<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'strategy_id',
    'instrument_id',
    'timeframe',
    'period_start',
    'period_end',
    'initial_capital',
    'final_capital',
    'total_trades',
    'win_rate',
    'profit_factor',
    'max_drawdown_pct',
    'sharpe_ratio',
    'expectancy',
    'equity_curve',
    'metrics_json',
    'is_out_of_sample',
])]
class BacktestResult extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'initial_capital' => 'decimal:4',
            'final_capital' => 'decimal:4',
            'total_trades' => 'integer',
            'win_rate' => 'decimal:4',
            'profit_factor' => 'decimal:4',
            'max_drawdown_pct' => 'decimal:4',
            'sharpe_ratio' => 'decimal:4',
            'expectancy' => 'decimal:4',
            'equity_curve' => 'array',
            'metrics_json' => 'array',
            'is_out_of_sample' => 'boolean',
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

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }
}
