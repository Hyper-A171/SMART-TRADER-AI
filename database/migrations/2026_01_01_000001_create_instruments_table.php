<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instruments', function (Blueprint $table) {
            $table->id();
            $table->string('symbol', 32);
            $table->string('exchange', 16)->default('NSE');
            $table->string('name', 120);
            $table->string('isin', 20)->nullable();
            $table->string('series', 16)->default('EQ');
            $table->string('sector', 64)->nullable();
            $table->unsignedInteger('lot_size')->default(1);
            $table->decimal('tick_size', 10, 4)->default(0.0500);
            $table->decimal('last_price', 16, 4)->nullable();
            $table->decimal('previous_close', 16, 4)->nullable();
            $table->boolean('is_watchlist')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_demo_data')->default(false);
            $table->timestamp('price_updated_at')->nullable();
            $table->timestamps();

            $table->unique(['exchange', 'symbol'], 'instruments_exchange_symbol_unique');
            $table->index(['is_active', 'is_watchlist'], 'instruments_active_watchlist_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instruments');
    }
};
