<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'prediction_uuid',
    'dedup_scope_key',
    'user_id',
    'portfolio_id',
    'strategy_id',
    'model_version_id',
    'instrument_id',
    'automation_log_id',
    'learning_memory_id',
    'data_mode',
    'timeframe',
    'horizon_code',
    'horizon_bars',
    'market_regime',
    'predicted_action',
    'direction_label',
    'is_shadow_mode',
    'was_executed',
    'is_strategy_specific',
    'entry_reference_price',
    'stop_loss_price',
    'target_price',
    'prob_bullish',
    'prob_bearish',
    'prob_sideways',
    'prob_trend_continuation',
    'prob_reversal',
    'prob_breakout',
    'prob_false_breakout',
    'prob_target_before_sl',
    'prob_sl_before_target',
    'prob_timeout_neutral',
    'expected_move_pct',
    'expected_move_std_pct',
    'realized_volatility_pct',
    'expected_win_amount',
    'expected_loss_amount',
    'estimated_trading_costs',
    'expected_value_amount',
    'calibrated_confidence',
    'uncertainty_score',
    'features_json',
    'reasoning_json',
    'explanation',
    'predicted_at',
    'predicted_candle_time',
    'evaluate_after_at',
    'status',
    'actual_outcome',
    'actual_direction',
    'actual_price',
    'actual_high_price',
    'actual_low_price',
    'actual_return_pct',
    'direction_correct',
    'brier_score',
    'log_loss',
    'prediction_error',
    'resolved_at',
])]
class MarketPrediction extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_shadow_mode' => 'boolean',
            'was_executed' => 'boolean',
            'is_strategy_specific' => 'boolean',
            'entry_reference_price' => 'decimal:4',
            'stop_loss_price' => 'decimal:4',
            'target_price' => 'decimal:4',
            'prob_bullish' => 'decimal:4',
            'prob_bearish' => 'decimal:4',
            'prob_sideways' => 'decimal:4',
            'prob_trend_continuation' => 'decimal:4',
            'prob_reversal' => 'decimal:4',
            'prob_breakout' => 'decimal:4',
            'prob_false_breakout' => 'decimal:4',
            'prob_target_before_sl' => 'decimal:4',
            'prob_sl_before_target' => 'decimal:4',
            'prob_timeout_neutral' => 'decimal:4',
            'expected_move_pct' => 'decimal:4',
            'expected_move_std_pct' => 'decimal:4',
            'realized_volatility_pct' => 'decimal:4',
            'expected_win_amount' => 'decimal:4',
            'expected_loss_amount' => 'decimal:4',
            'estimated_trading_costs' => 'decimal:4',
            'expected_value_amount' => 'decimal:4',
            'calibrated_confidence' => 'decimal:4',
            'uncertainty_score' => 'decimal:4',
            'features_json' => 'array',
            'reasoning_json' => 'array',
            'predicted_at' => 'datetime',
            'predicted_candle_time' => 'datetime',
            'evaluate_after_at' => 'datetime',
            'actual_price' => 'decimal:4',
            'actual_high_price' => 'decimal:4',
            'actual_low_price' => 'decimal:4',
            'actual_return_pct' => 'decimal:4',
            'direction_correct' => 'boolean',
            'brier_score' => 'decimal:6',
            'log_loss' => 'decimal:6',
            'prediction_error' => 'decimal:4',
            'resolved_at' => 'datetime',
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

    public function learningMemory(): BelongsTo
    {
        return $this->belongsTo(LearningMemory::class, 'learning_memory_id');
    }

    public function modelVersion(): BelongsTo
    {
        return $this->belongsTo(ModelVersion::class, 'model_version_id');
    }
}
