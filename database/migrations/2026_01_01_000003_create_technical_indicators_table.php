<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('technical_indicators', function (Blueprint $table) {
            $table->id();
            $table->foreignId('instrument_id')->constrained('instruments')->cascadeOnDelete();
            $table->string('timeframe', 10);
            $table->dateTime('candle_time');
            $table->string('indicator_name', 40);
            $table->string('params_hash', 64);
            $table->decimal('value', 18, 6)->nullable();
            $table->json('values_json')->nullable();
            $table->timestamps();

            $table->unique(
                ['instrument_id', 'timeframe', 'candle_time', 'indicator_name', 'params_hash'],
                'tech_ind_unique'
            );
            $table->index(['instrument_id', 'indicator_name', 'candle_time'], 'tech_ind_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('technical_indicators');
    }
};
