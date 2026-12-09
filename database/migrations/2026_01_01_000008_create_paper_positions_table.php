<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paper_positions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('portfolio_id')->constrained('paper_portfolios')->cascadeOnDelete();
            $table->foreignId('instrument_id')->constrained('instruments')->restrictOnDelete();
            $table->foreignId('strategy_id')->nullable()->constrained('trading_strategies')->nullOnDelete();
            $table->string('trading_style', 16)->default('INTRADAY');
            $table->string('side', 8)->default('LONG');
            $table->unsignedInteger('quantity');
            $table->decimal('average_entry_price', 16, 4);
            $table->decimal('invested_value', 16, 4);
            $table->decimal('stop_loss_price', 16, 4);
            $table->decimal('target_price', 16, 4)->nullable();
            $table->decimal('current_price', 16, 4);
            $table->decimal('unrealised_pnl', 16, 4)->default(0.0000);
            $table->decimal('realised_pnl', 16, 4)->default(0.0000);
            $table->decimal('total_charges', 16, 4)->default(0.0000);
            $table->string('status', 16)->default('OPEN');
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['portfolio_id', 'status'], 'paper_pos_port_status_idx');
            $table->index(['portfolio_id', 'instrument_id', 'trading_style', 'status'], 'paper_pos_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paper_positions');
    }
};
