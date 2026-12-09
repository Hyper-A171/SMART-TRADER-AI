<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'portfolio_id',
    'instrument_id',
    'order_id',
    'position_id',
    'trade_id',
    'strategy_id',
    'event_type',
    'decision',
    'reason',
    'risk_snapshot',
    'charges_snapshot',
    'market_snapshot',
    'logged_at',
])]
class TradeDecisionLog extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'risk_snapshot' => 'array',
            'charges_snapshot' => 'array',
            'market_snapshot' => 'array',
            'logged_at' => 'datetime',
        ];
    }

    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(PaperPortfolio::class, 'portfolio_id');
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PaperOrder::class, 'order_id');
    }
}
