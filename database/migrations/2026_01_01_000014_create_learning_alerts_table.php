<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learning_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('strategy_id')->nullable()->constrained('trading_strategies')->nullOnDelete();
            $table->foreignId('error_report_id')->nullable()->constrained('trade_error_reports')->nullOnDelete();
            $table->foreignId('experiment_id')->nullable()->constrained('learning_experiments')->nullOnDelete();
            $table->string('alert_type', 40);
            $table->string('severity', 16)->default('INFO');
            $table->string('title', 160);
            $table->text('message');
            $table->json('context_json')->nullable();
            $table->boolean('is_read')->default(false);
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['is_read', 'severity', 'created_at'], 'learning_alerts_unread_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('learning_alerts');
    }
};
