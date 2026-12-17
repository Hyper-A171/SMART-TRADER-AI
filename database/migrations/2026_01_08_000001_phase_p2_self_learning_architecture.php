<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trade_investigations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('portfolio_id')->constrained('paper_portfolios')->cascadeOnDelete();
            $table->foreignId('trade_id')->constrained('paper_trades')->cascadeOnDelete();
            $table->foreignId('error_report_id')->nullable()->constrained('trade_error_reports')->nullOnDelete();
            $table->foreignId('strategy_id')->nullable()->constrained('trading_strategies')->nullOnDelete();
            $table->foreignId('instrument_id')->constrained('instruments')->restrictOnDelete();
            $table->string('status', 24)->default('COMPLETED');
            $table->string('outcome_type', 24);
            $table->string('exit_category', 24);
            $table->string('exit_reason', 32);
            $table->boolean('is_partial_close')->default(false);
            $table->unsignedInteger('fifo_lots_count')->default(1);
            $table->json('entry_decision_snapshot_json')->nullable();
            $table->json('entry_indicators_json')->nullable();
            $table->json('exit_indicators_json')->nullable();
            $table->string('entry_regime', 40)->nullable();
            $table->string('exit_regime', 40)->nullable();
            $table->string('primary_classification', 24)->default('POSSIBLE');
            $table->decimal('confidence_score', 5, 4)->default(0.5000);
            $table->decimal('slippage_estimate', 16, 4)->default(0.0000);
            $table->decimal('planned_risk_reward', 10, 4)->nullable();
            $table->decimal('realized_risk_reward', 10, 4)->nullable();
            $table->text('analysis_summary')->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamp('investigated_at')->nullable();
            $table->timestamps();

            $table->unique('trade_id', 'trade_investigations_trade_unique');
            $table->index(['user_id', 'portfolio_id', 'investigated_at'], 'trade_inv_user_port_time_idx');
            $table->index(['strategy_id', 'outcome_type', 'status'], 'trade_inv_strat_outcome_idx');
            $table->index('status', 'trade_inv_status_idx');
        });

        Schema::create('trade_learning_insights', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('portfolio_id')->constrained('paper_portfolios')->cascadeOnDelete();
            $table->foreignId('investigation_id')->constrained('trade_investigations')->cascadeOnDelete();
            $table->foreignId('trade_id')->constrained('paper_trades')->cascadeOnDelete();
            $table->foreignId('strategy_id')->nullable()->constrained('trading_strategies')->nullOnDelete();
            $table->foreignId('instrument_id')->constrained('instruments')->restrictOnDelete();
            $table->string('insight_type', 24);
            $table->string('category_code', 64);
            $table->string('classification', 24);
            $table->decimal('confidence_score', 5, 4)->default(0.5000);
            $table->string('market_regime', 40)->nullable();
            $table->boolean('is_reusable_pattern')->default(false);
            $table->json('evidence_json')->nullable();
            $table->text('description');
            $table->timestamps();

            $table->index(['user_id', 'portfolio_id', 'insight_type'], 'learning_ins_user_port_type_idx');
            $table->index(['strategy_id', 'category_code', 'classification'], 'learning_ins_strat_cat_idx');
            $table->index(['is_reusable_pattern', 'user_id'], 'learning_ins_reusable_user_idx');
        });

        Schema::create('learning_hypotheses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('portfolio_id')->nullable()->constrained('paper_portfolios')->cascadeOnDelete();
            $table->foreignId('strategy_id')->nullable()->constrained('trading_strategies')->nullOnDelete();
            $table->foreignId('experiment_id')->nullable()->constrained('learning_experiments')->nullOnDelete();
            $table->string('pattern_code', 64);
            $table->string('hypothesis_type', 32);
            $table->string('status', 24)->default('OPEN');
            $table->unsignedInteger('supporting_trade_count')->default(0);
            $table->unsignedInteger('total_relevant_trades')->default(0);
            $table->decimal('support_ratio', 6, 4)->default(0.0000);
            $table->json('statistical_support_json')->nullable();
            $table->json('proposed_adjustment_json')->nullable();
            $table->string('title', 160);
            $table->text('statement');
            $table->string('dedup_key', 120);
            $table->timestamps();

            $table->index(['user_id', 'status'], 'learning_hyp_user_status_idx');
            $table->index(['strategy_id', 'pattern_code'], 'learning_hyp_strat_pattern_idx');
            $table->unique(['user_id', 'dedup_key'], 'learning_hyp_user_dedup_unique');
        });

        Schema::create('strategy_performance_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('portfolio_id')->nullable()->constrained('paper_portfolios')->cascadeOnDelete();
            $table->foreignId('strategy_id')->constrained('trading_strategies')->cascadeOnDelete();
            $table->foreignId('model_version_id')->nullable()->constrained('model_versions')->nullOnDelete();
            $table->string('snapshot_scope', 32)->default('PAPER_LIVE');
            $table->unsignedInteger('total_trades')->default(0);
            $table->decimal('win_rate', 8, 4)->default(0.0000);
            $table->decimal('expectancy', 16, 4)->default(0.0000);
            $table->decimal('profit_factor', 10, 4)->default(0.0000);
            $table->decimal('max_drawdown_pct', 8, 4)->default(0.0000);
            $table->decimal('avg_reward_risk', 10, 4)->nullable();
            $table->decimal('trade_frequency_per_day', 10, 4)->default(0.0000);
            $table->decimal('total_charges', 16, 4)->default(0.0000);
            $table->decimal('net_pnl', 16, 4)->default(0.0000);
            $table->json('regime_breakdown_json')->nullable();
            $table->timestamp('captured_at');
            $table->timestamps();

            $table->index(['user_id', 'portfolio_id', 'strategy_id'], 'strat_perf_user_port_strat_idx');
            $table->index(['strategy_id', 'snapshot_scope', 'captured_at'], 'strat_perf_scope_time_idx');
        });

        Schema::table('learning_experiments', function (Blueprint $table): void {
            $table->foreignId('portfolio_id')->nullable()->after('user_id')->constrained('paper_portfolios')->nullOnDelete();
            $table->foreignId('hypothesis_id')->nullable()->after('candidate_model_version_id')->constrained('learning_hypotheses')->nullOnDelete();
        });

        Schema::table('learning_alerts', function (Blueprint $table): void {
            $table->foreignId('investigation_id')->nullable()->after('experiment_id')->constrained('trade_investigations')->nullOnDelete();
            $table->string('dedup_key', 140)->nullable()->after('alert_type');
            $table->index(['user_id', 'alert_type', 'dedup_key'], 'learning_alerts_user_type_dedup_idx');
        });
    }

    public function down(): void
    {
        // Ensure a dedicated user_id index exists for the FK before dropping the composite index on MySQL/InnoDB.
        if (! Schema::hasIndex('learning_alerts', 'learning_alerts_user_id_foreign')) {
            Schema::table('learning_alerts', function (Blueprint $table): void {
                $table->index('user_id', 'learning_alerts_user_id_foreign');
            });
        }

        Schema::table('learning_alerts', function (Blueprint $table): void {
            if (Schema::hasIndex('learning_alerts', 'learning_alerts_user_type_dedup_idx')) {
                $table->dropIndex('learning_alerts_user_type_dedup_idx');
            }
            $table->dropForeign(['investigation_id']);
            $table->dropColumn(['investigation_id', 'dedup_key']);
        });

        Schema::table('learning_experiments', function (Blueprint $table): void {
            $table->dropForeign(['hypothesis_id']);
            $table->dropForeign(['portfolio_id']);
            $table->dropColumn(['hypothesis_id', 'portfolio_id']);
        });

        Schema::dropIfExists('strategy_performance_snapshots');
        Schema::dropIfExists('learning_hypotheses');
        Schema::dropIfExists('trade_learning_insights');
        Schema::dropIfExists('trade_investigations');
    }
};
