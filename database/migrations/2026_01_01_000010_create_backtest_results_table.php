<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backtest_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('strategy_id')->constrained('trading_strategies')->cascadeOnDelete();
            $table->foreignId('instrument_id')->nullable()->constrained('instruments')->nullOnDelete();
            $table->string('timeframe', 10);
            $table->dateTime('period_start');
            $table->dateTime('period_end');
            $table->decimal('initial_capital', 16, 4)->default(1000.0000);
            $table->decimal('final_capital', 16, 4)->default(1000.0000);
            $table->unsignedInteger('total_trades')->default(0);
            $table->decimal('win_rate', 10, 4)->default(0.0000);
            $table->decimal('profit_factor', 10, 4)->default(0.0000);
            $table->decimal('max_drawdown_pct', 10, 4)->default(0.0000);
            $table->decimal('sharpe_ratio', 10, 4)->default(0.0000);
            $table->decimal('expectancy', 16, 4)->default(0.0000);
            $table->json('equity_curve')->nullable();
            $table->json('metrics_json')->nullable();
            $table->boolean('is_out_of_sample')->default(false);
            $table->timestamps();

            $table->index(['strategy_id', 'created_at'], 'backtest_strategy_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backtest_results');
    }
};
