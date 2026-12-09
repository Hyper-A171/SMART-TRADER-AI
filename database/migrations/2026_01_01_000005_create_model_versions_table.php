<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('model_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('strategy_id')->nullable()->constrained('trading_strategies')->nullOnDelete();
            $table->string('version', 40);
            $table->string('model_type', 48);
            $table->string('status', 24)->default('CANDIDATE');
            $table->boolean('is_validated')->default(false);
            $table->boolean('is_promoted')->default(false);
            $table->json('hyperparameters')->nullable();
            $table->json('validation_metrics')->nullable();
            $table->string('artifact_path', 255)->nullable();
            $table->timestamp('validated_at')->nullable();
            $table->timestamp('promoted_at')->nullable();
            $table->timestamps();

            $table->unique(['strategy_id', 'version'], 'model_versions_strategy_ver_unique');
            $table->index(['status', 'is_promoted'], 'model_versions_status_promoted_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('model_versions');
    }
};
