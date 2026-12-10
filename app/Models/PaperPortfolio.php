<?php

namespace App\Models;

use App\Enums\PositionStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id',
    'name',
    'currency',
    'starting_capital',
    'virtual_balance',
    'available_cash',
    'reserved_cash',
    'invested_capital',
    'realised_pnl',
    'unrealised_pnl',
    'total_charges',
    'daily_start_equity',
    'daily_realised_pnl',
    'daily_loss_date',
    'risk_per_trade_pct',
    'max_daily_loss_pct',
    'is_paper_only',
    'data_mode',
    'replay_cursor_at',
    'is_active',
    'automation_enabled',
    'automation_paused',
    'automation_pause_reason',
    'emergency_stop_active',
    'emergency_stop_reason',
    'emergency_stopped_at',
])]
class PaperPortfolio extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starting_capital' => 'decimal:4',
            'virtual_balance' => 'decimal:4',
            'available_cash' => 'decimal:4',
            'reserved_cash' => 'decimal:4',
            'invested_capital' => 'decimal:4',
            'realised_pnl' => 'decimal:4',
            'unrealised_pnl' => 'decimal:4',
            'total_charges' => 'decimal:4',
            'daily_start_equity' => 'decimal:4',
            'daily_realised_pnl' => 'decimal:4',
            'daily_loss_date' => 'date',
            'risk_per_trade_pct' => 'decimal:4',
            'max_daily_loss_pct' => 'decimal:4',
            'is_paper_only' => 'boolean',
            'data_mode' => 'string',
            'replay_cursor_at' => 'datetime',
            'is_active' => 'boolean',
            'automation_enabled' => 'boolean',
            'automation_paused' => 'boolean',
            'emergency_stop_active' => 'boolean',
            'emergency_stopped_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(PaperOrder::class, 'portfolio_id');
    }

    public function positions(): HasMany
    {
        return $this->hasMany(PaperPosition::class, 'portfolio_id');
    }

    public function openPositions(): HasMany
    {
        return $this->hasMany(PaperPosition::class, 'portfolio_id')
            ->where('status', PositionStatus::Open->value);
    }

    public function trades(): HasMany
    {
        return $this->hasMany(PaperTrade::class, 'portfolio_id');
    }

    public function decisionLogs(): HasMany
    {
        return $this->hasMany(TradeDecisionLog::class, 'portfolio_id');
    }

    public function automationLogs(): HasMany
    {
        return $this->hasMany(AutomationLog::class, 'portfolio_id');
    }

    public function isAutomationRunnable(): bool
    {
        return $this->is_active
            && $this->is_paper_only
            && $this->automation_enabled
            && ! $this->automation_paused
            && ! $this->emergency_stop_active;
    }

    /**
     * Total portfolio equity = available cash + reserved cash + invested capital + unrealised P&L.
     */
    public function totalPortfolioValue(): float
    {
        return round(
            (float) $this->available_cash
            + (float) $this->reserved_cash
            + (float) $this->invested_capital
            + (float) $this->unrealised_pnl,
            4
        );
    }

    /**
     * Total P&L for the current trading day (realised today + current open unrealised).
     */
    public function dailyPnl(): float
    {
        return round((float) $this->daily_realised_pnl + (float) $this->unrealised_pnl, 4);
    }

    /**
     * Maximum rupee risk allowed per single trade (1% of current portfolio equity).
     */
    public function maxRiskPerTradeAmount(): float
    {
        $equity = max($this->totalPortfolioValue(), 0.0);

        return round($equity * ((float) $this->risk_per_trade_pct / 100.0), 4);
    }

    /**
     * Maximum rupee loss allowed in a single day (3% of daily starting equity).
     */
    public function maxDailyLossAmount(): float
    {
        $baseEquity = (float) $this->daily_start_equity > 0
            ? (float) $this->daily_start_equity
            : (float) $this->starting_capital;

        return round($baseEquity * ((float) $this->max_daily_loss_pct / 100.0), 4);
    }
}
