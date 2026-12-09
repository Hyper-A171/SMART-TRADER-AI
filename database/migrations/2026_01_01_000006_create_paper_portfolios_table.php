<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paper_portfolios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 80)->default('Primary NSE Paper Portfolio');
            $table->string('currency', 8)->default('INR');
            $table->decimal('starting_capital', 16, 4)->default(1000.0000);
            $table->decimal('virtual_balance', 16, 4)->default(1000.0000);
            $table->decimal('available_cash', 16, 4)->default(1000.0000);
            $table->decimal('reserved_cash', 16, 4)->default(0.0000);
            $table->decimal('invested_capital', 16, 4)->default(0.0000);
            $table->decimal('realised_pnl', 16, 4)->default(0.0000);
            $table->decimal('unrealised_pnl', 16, 4)->default(0.0000);
            $table->decimal('total_charges', 16, 4)->default(0.0000);
            $table->decimal('daily_start_equity', 16, 4)->default(1000.0000);
            $table->decimal('daily_realised_pnl', 16, 4)->default(0.0000);
            $table->date('daily_loss_date')->nullable();
            $table->decimal('risk_per_trade_pct', 8, 4)->default(1.0000);
            $table->decimal('max_daily_loss_pct', 8, 4)->default(3.0000);
            $table->boolean('is_paper_only')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['user_id', 'is_active'], 'paper_portfolios_user_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paper_portfolios');
    }
};
