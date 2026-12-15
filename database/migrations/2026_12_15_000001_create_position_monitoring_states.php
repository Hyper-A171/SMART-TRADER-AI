<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('position_monitoring_states', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('portfolio_id')->constrained('paper_portfolios')->cascadeOnDelete();
            $table->foreignId('instrument_id')->constrained('instruments')->cascadeOnDelete();
            $table->string('provider_code', 32);
            $table->string('execution_mode', 16);
            $table->string('data_mode', 32);
            $table->string('status', 24);
            $table->uuid('incident_id')->nullable()->unique();
            $table->string('failure_reason', 64)->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            foreach (['last_checked_at', 'last_valid_quote_at', 'outage_started_at', 'last_warning_at', 'recovered_at'] as $column) {
                $table->timestamp($column)->nullable();
            }
            $table->unique(['portfolio_id', 'instrument_id', 'provider_code', 'execution_mode', 'data_mode'], 'monitor_feed_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('position_monitoring_states');
    }
};
