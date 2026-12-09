<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_demo_quotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('instrument_id')->constrained('instruments')->cascadeOnDelete();
            $table->decimal('demo_price', 16, 4);
            $table->timestamps();

            $table->unique(['user_id', 'instrument_id'], 'user_demo_quotes_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_demo_quotes');
    }
};
