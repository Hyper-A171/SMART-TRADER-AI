<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trade_decision_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('portfolio_id')->constrained('paper_portfolios')->cascadeOnDelete();
            $table->foreignId('instrument_id')->nullable()->constrained('instruments')->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('paper_orders')->nullOnDelete();
            $table->foreignId('position_id')->nullable()->constrained('paper_positions')->nullOnDelete();
            $table->foreignId('trade_id')->nullable()->constrained('paper_trades')->nullOnDelete();
            $table->foreignId('strategy_id')->nullable()->constrained('trading_strategies')->nullOnDelete();
            $table->string('event_type', 48);
            $table->string('decision', 24);
            $table->text('reason')->nullable();
            $table->json('risk_snapshot')->nullable();
            $table->json('charges_snapshot')->nullable();
            $table->json('market_snapshot')->nullable();
            $table->timestamp('logged_at');
            $table->timestamps();

            $table->index(['portfolio_id', 'logged_at'], 'decision_logs_port_time_idx');
            $table->index(['order_id', 'event_type'], 'decision_logs_order_event_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trade_decision_logs');
    }
};
