<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trade_error_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trade_id')->constrained('paper_trades')->cascadeOnDelete();
            $table->foreignId('strategy_id')->nullable()->constrained('trading_strategies')->nullOnDelete();
            $table->string('outcome_type', 24);
            $table->string('root_cause_category', 64);
            $table->string('severity', 16)->default('MEDIUM');
            $table->decimal('predicted_return_pct', 10, 4)->nullable();
            $table->decimal('actual_return_pct', 10, 4);
            $table->text('summary');
            $table->json('findings_json')->nullable();
            $table->json('market_conditions_json')->nullable();
            $table->timestamp('investigated_at');
            $table->timestamps();

            $table->index(['strategy_id', 'root_cause_category'], 'error_reports_strat_cat_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trade_error_reports');
    }
};
