<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('market_predictions')) {
            Schema::create('market_predictions', function (Blueprint $table): void {
                $table->id();
                $table->string('prediction_uuid', 64)->unique();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('portfolio_id')->nullable()->constrained('paper_portfolios')->nullOnDelete();
                $table->foreignId('strategy_id')->nullable()->constrained('trading_strategies')->nullOnDelete();
                $table->foreignId('model_version_id')->nullable()->constrained('model_versions')->nullOnDelete();
                $table->foreignId('instrument_id')->constrained('instruments')->cascadeOnDelete();
                $table->unsignedBigInteger('automation_log_id')->nullable();
                $table->foreignId('learning_memory_id')->nullable()->constrained('learning_memories')->nullOnDelete();

                $table->string('data_mode', 24)->default('LIVE_MARKET_PAPER');
                $table->string('timeframe', 16)->default('15m');
                $table->string('horizon_code', 16)->default('15m');
                $table->unsignedInteger('horizon_bars')->default(1);
                $table->string('market_regime', 40)->nullable();
                $table->string('predicted_action', 16)->default('HOLD');
                $table->string('direction_label', 16)->default('SIDEWAYS');
                $table->boolean('is_shadow_mode')->default(true);
                $table->boolean('was_executed')->default(false);

                $table->decimal('entry_reference_price', 14, 4)->default(0);
                $table->decimal('stop_loss_price', 14, 4)->nullable();
                $table->decimal('target_price', 14, 4)->nullable();

                $table->decimal('prob_bullish', 7, 4)->default(0);
                $table->decimal('prob_bearish', 7, 4)->default(0);
                $table->decimal('prob_sideways', 7, 4)->default(0);
                $table->decimal('prob_trend_continuation', 7, 4)->default(0);
                $table->decimal('prob_reversal', 7, 4)->default(0);
                $table->decimal('prob_breakout', 7, 4)->default(0);
                $table->decimal('prob_false_breakout', 7, 4)->default(0);
                $table->decimal('prob_target_before_sl', 7, 4)->default(0);
                $table->decimal('prob_sl_before_target', 7, 4)->default(0);
                $table->decimal('prob_timeout_neutral', 7, 4)->default(0);

                $table->decimal('expected_move_pct', 9, 4)->default(0);
                $table->decimal('expected_move_std_pct', 9, 4)->default(0);
                $table->decimal('realized_volatility_pct', 9, 4)->default(0);
                $table->decimal('expected_win_amount', 12, 4)->default(0);
                $table->decimal('expected_loss_amount', 12, 4)->default(0);
                $table->decimal('estimated_trading_costs', 12, 4)->default(0);
                $table->decimal('expected_value_amount', 12, 4)->default(0);
                $table->decimal('calibrated_confidence', 7, 4)->default(0);
                $table->decimal('uncertainty_score', 7, 4)->default(0);

                $table->json('features_json')->nullable();
                $table->json('reasoning_json')->nullable();
                $table->text('explanation')->nullable();

                $table->timestamp('predicted_at');
                $table->timestamp('predicted_candle_time')->nullable();
                $table->timestamp('evaluate_after_at');

                $table->string('status', 24)->default('PENDING');
                $table->string('actual_outcome', 24)->nullable();
                $table->string('actual_direction', 16)->nullable();
                $table->decimal('actual_price', 14, 4)->nullable();
                $table->decimal('actual_high_price', 14, 4)->nullable();
                $table->decimal('actual_low_price', 14, 4)->nullable();
                $table->decimal('actual_return_pct', 9, 4)->nullable();
                $table->boolean('direction_correct')->nullable();
                $table->decimal('brier_score', 8, 6)->nullable();
                $table->decimal('log_loss', 10, 6)->nullable();
                $table->decimal('prediction_error', 9, 4)->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'data_mode', 'status'], 'idx_mp_user_mode_status');
                $table->index(['portfolio_id', 'status', 'evaluate_after_at'], 'idx_mp_port_eval');
                $table->index(['instrument_id', 'horizon_code', 'status'], 'idx_mp_inst_hor_status');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('market_predictions');
    }
};
