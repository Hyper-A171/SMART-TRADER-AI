<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paper_trades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('portfolio_id')->constrained('paper_portfolios')->cascadeOnDelete();
            $table->foreignId('instrument_id')->constrained('instruments')->restrictOnDelete();
            $table->foreignId('position_id')->nullable()->constrained('paper_positions')->nullOnDelete();
            $table->foreignId('buy_order_id')->nullable()->constrained('paper_orders')->nullOnDelete();
            $table->foreignId('sell_order_id')->nullable()->constrained('paper_orders')->nullOnDelete();
            $table->foreignId('strategy_id')->nullable()->constrained('trading_strategies')->nullOnDelete();
            $table->string('trading_style', 16)->default('INTRADAY');
            $table->unsignedInteger('quantity');
            $table->decimal('entry_price', 16, 4);
            $table->decimal('exit_price', 16, 4);
            $table->decimal('stop_loss_price', 16, 4)->nullable();
            $table->decimal('target_price', 16, 4)->nullable();
            $table->decimal('gross_pnl', 16, 4);
            $table->decimal('total_charges', 16, 4)->default(0.0000);
            $table->decimal('net_pnl', 16, 4);
            $table->decimal('return_pct', 10, 4)->default(0.0000);
            $table->unsignedInteger('holding_seconds')->default(0);
            $table->string('exit_reason', 32)->default('MANUAL_SELL');
            $table->timestamp('entered_at');
            $table->timestamp('exited_at');
            $table->timestamps();

            $table->index(['portfolio_id', 'exited_at'], 'paper_trades_port_exited_idx');
            $table->index(['instrument_id', 'exited_at'], 'paper_trades_inst_exited_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paper_trades');
    }
};
