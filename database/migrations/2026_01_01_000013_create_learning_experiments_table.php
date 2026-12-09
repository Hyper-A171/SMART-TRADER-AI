<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learning_experiments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('strategy_id')->constrained('trading_strategies')->cascadeOnDelete();
            $table->foreignId('baseline_model_version_id')->nullable()->constrained('model_versions')->nullOnDelete();
            $table->foreignId('candidate_model_version_id')->nullable()->constrained('model_versions')->nullOnDelete();
            $table->string('title', 140);
            $table->string('status', 24)->default('PROPOSED');
            $table->text('hypothesis');
            $table->json('proposed_changes_json');
            $table->json('validation_results_json')->nullable();
            $table->boolean('passed_unseen_validation')->default(false);
            $table->boolean('requires_manual_approval')->default(true);
            $table->timestamp('validated_at')->nullable();
            $table->timestamps();

            $table->index(['strategy_id', 'status'], 'learning_exp_strat_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('learning_experiments');
    }
};
