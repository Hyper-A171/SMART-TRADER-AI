<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_intelligence_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('instrument_id')->constrained('instruments')->cascadeOnDelete();
            $table->string('timeframe', 16)->default('1d');
            $table->string('data_mode', 24)->default('DEMO');
            $table->string('data_source', 40)->default('demo_simulated');
            $table->boolean('is_demo')->default(true);
            $table->dateTime('candle_time');
            $table->string('regime', 40);
            $table->smallInteger('supertrend_direction')->nullable();
            $table->decimal('fear_greed_score', 6, 2);
            $table->decimal('z_score', 10, 4)->nullable();
            $table->decimal('obv', 20, 4)->nullable();
            $table->decimal('sortino_ratio', 10, 4)->nullable();
            $table->decimal('breadth_ratio', 6, 4)->nullable();
            $table->boolean('panic_selling_flag')->default(false);
            $table->boolean('fomo_buying_flag')->default(false);
            $table->json('metrics_json')->nullable();
            $table->timestamp('computed_at');
            $table->timestamps();

            $table->index(['instrument_id', 'timeframe', 'is_demo', 'computed_at'], 'intel_inst_tf_demo_idx');
            $table->index(['user_id', 'created_at'], 'intel_user_created_idx');
        });

        Schema::table('learning_experiments', function (Blueprint $table): void {
            $table->json('walk_forward_json')->nullable()->after('validation_results_json');
        });
    }

    public function down(): void
    {
        Schema::table('learning_experiments', function (Blueprint $table): void {
            $table->dropColumn('walk_forward_json');
        });

        Schema::dropIfExists('market_intelligence_snapshots');
    }
};
