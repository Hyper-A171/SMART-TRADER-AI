<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_strategy_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('strategy_id')->constrained('trading_strategies')->cascadeOnDelete();
            $table->boolean('is_auto_enabled')->default(false);
            $table->json('custom_parameters')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'strategy_id'], 'user_strategy_settings_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_strategy_settings');
    }
};
