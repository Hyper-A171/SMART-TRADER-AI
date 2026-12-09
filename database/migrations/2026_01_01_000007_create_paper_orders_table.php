<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paper_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('portfolio_id')->constrained('paper_portfolios')->cascadeOnDelete();
            $table->foreignId('instrument_id')->constrained('instruments')->restrictOnDelete();
            $table->foreignId('strategy_id')->nullable()->constrained('trading_strategies')->nullOnDelete();
            $table->foreignId('parent_order_id')->nullable()->constrained('paper_orders')->nullOnDelete();
            $table->string('idempotency_key', 64)->nullable()->unique('paper_orders_idempotency_unique');
            $table->string('execution_mode', 16)->default('PAPER');
            $table->string('side', 8);
            $table->string('order_type', 16);
            $table->string('trading_style', 16)->default('INTRADAY');
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('filled_quantity')->default(0);
            $table->decimal('limit_price', 16, 4)->nullable();
            $table->decimal('stop_loss_price', 16, 4)->nullable();
            $table->decimal('target_price', 16, 4)->nullable();
            $table->decimal('requested_price', 16, 4)->nullable();
            $table->decimal('executed_price', 16, 4)->nullable();
            $table->decimal('slippage_amount', 16, 4)->default(0.0000);
            $table->decimal('brokerage', 16, 4)->default(0.0000);
            $table->decimal('taxes_and_charges', 16, 4)->default(0.0000);
            $table->decimal('total_charges', 16, 4)->default(0.0000);
            $table->decimal('gross_value', 16, 4)->default(0.0000);
            $table->decimal('net_value', 16, 4)->default(0.0000);
            $table->string('status', 24)->default('PENDING');
            $table->string('rejection_reason', 255)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('placed_at')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['portfolio_id', 'status', 'created_at'], 'paper_orders_port_status_idx');
            $table->index(['instrument_id', 'status'], 'paper_orders_inst_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paper_orders');
    }
};
