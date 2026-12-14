<?php

namespace App\Models;

use App\Enums\OrderSide;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TradingStyle;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'portfolio_id',
    'instrument_id',
    'strategy_id',
    'parent_order_id',
    'idempotency_key',
    'execution_mode',
    'data_mode',
    'data_source',
    'side',
    'order_type',
    'trading_style',
    'quantity',
    'filled_quantity',
    'limit_price',
    'stop_loss_price',
    'target_price',
    'requested_price',
    'executed_price',
    'slippage_amount',
    'brokerage',
    'taxes_and_charges',
    'total_charges',
    'gross_value',
    'net_value',
    'reserved_cash_amount',
    'status',
    'rejection_reason',
    'notes',
    'placed_at',
    'executed_at',
    'cancelled_at',
])]
class PaperOrder extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'side' => OrderSide::class,
            'order_type' => OrderType::class,
            'trading_style' => TradingStyle::class,
            'status' => OrderStatus::class,
            'quantity' => 'integer',
            'filled_quantity' => 'integer',
            'limit_price' => 'decimal:4',
            'stop_loss_price' => 'decimal:4',
            'target_price' => 'decimal:4',
            'requested_price' => 'decimal:4',
            'executed_price' => 'decimal:4',
            'slippage_amount' => 'decimal:4',
            'brokerage' => 'decimal:4',
            'taxes_and_charges' => 'decimal:4',
            'total_charges' => 'decimal:4',
            'gross_value' => 'decimal:4',
            'net_value' => 'decimal:4',
            'reserved_cash_amount' => 'decimal:4',
            'placed_at' => 'datetime',
            'executed_at' => 'datetime',
            'cancelled_at' => 'datetime',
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

    public function remainingQuantity(): int
    {
        return max(0, (int) $this->quantity - (int) $this->filled_quantity);
    }

    public function isPartiallyFilled(): bool
    {
        return $this->status === OrderStatus::Open
            && (int) $this->filled_quantity > 0
            && (int) $this->filled_quantity < (int) $this->quantity;
    }

    public function displayStatus(): string
    {
        return $this->isPartiallyFilled() ? 'PARTIALLY_FILLED' : $this->status->value;
    }
}
