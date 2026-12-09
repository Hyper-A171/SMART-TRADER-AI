<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trading_strategies', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name', 120);
            $table->string('trading_style', 16)->default('INTRADAY');
            $table->string('status', 24)->default('DRAFT');
            $table->boolean('is_experimental')->default(true);
            $table->boolean('is_auto_enabled')->default(false);
            $table->text('description')->nullable();
            $table->json('parameters')->nullable();
            $table->json('risk_rules')->nullable();
            $table->timestamps();

            $table->index(['status', 'is_auto_enabled'], 'strategies_status_auto_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trading_strategies');
    }
};
