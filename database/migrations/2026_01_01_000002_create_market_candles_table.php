<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_candles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('instrument_id')->constrained('instruments')->cascadeOnDelete();
            $table->string('timeframe', 10);
            $table->dateTime('candle_time');
            $table->decimal('open', 16, 4);
            $table->decimal('high', 16, 4);
            $table->decimal('low', 16, 4);
            $table->decimal('close', 16, 4);
            $table->unsignedBigInteger('volume')->default(0);
            $table->string('source', 40)->default('demo');
            $table->boolean('is_demo')->default(true);
            $table->timestamps();

            $table->unique(['instrument_id', 'timeframe', 'candle_time'], 'candles_inst_tf_time_unique');
            $table->index(['timeframe', 'candle_time'], 'candles_tf_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_candles');
    }
};
