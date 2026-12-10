<?php

namespace App\Models;

use App\Enums\PositionStatus;
use App\Enums\TradingStyle;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'portfolio_id',
    'instrument_id',
    'strategy_id',
    'trading_style',
    'side',
    'quantity',
    'reserved_quantity',
    'average_entry_price',
    'invested_value',
    'stop_loss_price',
    'target_price',
    'current_price',
    'unrealised_pnl',
    'realised_pnl',
    'total_charges',
    'status',
    'data_mode',
    'data_source',
    'opened_at',
    'closed_at',
])]
class PaperPosition extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'trading_style' => TradingStyle::class,
            'status' => PositionStatus::class,
            'quantity' => 'integer',
            'reserved_quantity' => 'integer',
            'average_entry_price' => 'decimal:4',
            'invested_value' => 'decimal:4',
            'stop_loss_price' => 'decimal:4',
            'target_price' => 'decimal:4',
            'current_price' => 'decimal:4',
            'unrealised_pnl' => 'decimal:4',
            'realised_pnl' => 'decimal:4',
            'total_charges' => 'decimal:4',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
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

    public function strategy(): BelongsTo
    {
        return $this->belongsTo(TradingStrategy::class, 'strategy_id');
    }

    public function trades(): HasMany
    {
        return $this->hasMany(PaperTrade::class, 'position_id');
    }

    /**
     * Recalculate unrealised P&L for an open LONG position given a market price.
     */
    public function calculateUnrealisedPnl(float $marketPrice): float
    {
        if ($this->status !== PositionStatus::Open || $this->quantity <= 0) {
            return 0.0;
        }

        return round(($marketPrice - (float) $this->average_entry_price) * $this->quantity, 4);
    }

    /**
     * Quantity currently available to sell after subtracting shares reserved by pending SELL orders.
     */
    public function availableSellableQuantity(): int
    {
        if ($this->status !== PositionStatus::Open || $this->quantity <= 0) {
            return 0;
        }

        return max(0, (int) $this->quantity - (int) ($this->reserved_quantity ?? 0));
    }
}
