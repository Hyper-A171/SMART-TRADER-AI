<?php

namespace App\Models;

use App\Enums\TradingStyle;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'portfolio_id',
    'instrument_id',
    'position_id',
    'buy_order_id',
    'buy_order_allocations',
    'sell_order_id',
    'strategy_id',
    'trading_style',
    'quantity',
    'entry_price',
    'exit_price',
    'stop_loss_price',
    'target_price',
    'gross_pnl',
    'total_charges',
    'net_pnl',
    'return_pct',
    'holding_seconds',
    'exit_reason',
    'data_mode',
    'data_source',
    'entered_at',
    'exited_at',
    'hypothetical_corrected_entry_price',
    'hypothetical_corrected_exit_price',
    'hypothetical_corrected_gross_pnl',
    'hypothetical_corrected_charges',
    'hypothetical_corrected_net_pnl',
    'historical_tick_status',
    'hypothetical_audit_notes',
])]
class PaperTrade extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'trading_style' => TradingStyle::class,
            'quantity' => 'integer',
            'buy_order_allocations' => 'array',
            'entry_price' => 'decimal:4',
            'exit_price' => 'decimal:4',
            'stop_loss_price' => 'decimal:4',
            'target_price' => 'decimal:4',
            'gross_pnl' => 'decimal:4',
            'total_charges' => 'decimal:4',
            'net_pnl' => 'decimal:4',
            'return_pct' => 'decimal:4',
            'holding_seconds' => 'integer',
            'entered_at' => 'datetime',
            'exited_at' => 'datetime',
            'hypothetical_corrected_entry_price' => 'decimal:4',
            'hypothetical_corrected_exit_price' => 'decimal:4',
            'hypothetical_corrected_gross_pnl' => 'decimal:4',
            'hypothetical_corrected_charges' => 'decimal:4',
            'hypothetical_corrected_net_pnl' => 'decimal:4',
            'hypothetical_audit_notes' => 'array',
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

    public function position(): BelongsTo
    {
        return $this->belongsTo(PaperPosition::class, 'position_id');
    }

    public function buyOrder(): BelongsTo
    {
        return $this->belongsTo(PaperOrder::class, 'buy_order_id');
    }

    public function sellOrder(): BelongsTo
    {
        return $this->belongsTo(PaperOrder::class, 'sell_order_id');
    }

    public function strategy(): BelongsTo
    {
        return $this->belongsTo(TradingStrategy::class, 'strategy_id');
    }

    public function investigation(): HasOne
    {
        return $this->hasOne(TradeInvestigation::class, 'trade_id');
    }

    public function errorReport(): HasOne
    {
        return $this->hasOne(TradeErrorReport::class, 'trade_id');
    }
}
