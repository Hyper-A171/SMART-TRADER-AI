<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('trade_investigations')) {
            Schema::table('trade_investigations', function (Blueprint $table): void {
                if (! Schema::hasColumn('trade_investigations', 'decision_quality_category')) {
                    $table->string('decision_quality_category', 40)->nullable()->after('primary_classification');
                }
                if (! Schema::hasColumn('trade_investigations', 'bayesian_posterior_prob')) {
                    $table->decimal('bayesian_posterior_prob', 6, 4)->nullable()->after('confidence_score');
                }
                if (! Schema::hasColumn('trade_investigations', 'math_evidence_json')) {
                    $table->json('math_evidence_json')->nullable()->after('exit_indicators_json');
                }
                if (! Schema::hasColumn('trade_investigations', 'reassessed_at')) {
                    $table->timestamp('reassessed_at')->nullable()->after('investigated_at');
                }
            });
        }

        if (Schema::hasTable('model_versions')) {
            Schema::table('model_versions', function (Blueprint $table): void {
                if (! Schema::hasColumn('model_versions', 'parent_model_version_id')) {
                    $table->foreignId('parent_model_version_id')->nullable()->after('strategy_id')->constrained('model_versions')->nullOnDelete();
                }
                if (! Schema::hasColumn('model_versions', 'portfolio_id')) {
                    $table->foreignId('portfolio_id')->nullable()->after('parent_model_version_id')->constrained('paper_portfolios')->nullOnDelete();
                }
                if (! Schema::hasColumn('model_versions', 'data_mode')) {
                    $table->string('data_mode', 24)->nullable()->after('portfolio_id');
                }
                if (! Schema::hasColumn('model_versions', 'rolled_back_at')) {
                    $table->timestamp('rolled_back_at')->nullable()->after('promoted_at');
                }
                if (! Schema::hasColumn('model_versions', 'rollback_reason')) {
                    $table->text('rollback_reason')->nullable()->after('rolled_back_at');
                }
                if (! Schema::hasColumn('model_versions', 'applied_correction_count')) {
                    $table->unsignedInteger('applied_correction_count')->default(0)->after('rollback_reason');
                }
            });
        }

        if (Schema::hasTable('learning_experiments')) {
            Schema::table('learning_experiments', function (Blueprint $table): void {
                if (! Schema::hasColumn('learning_experiments', 'experiment_type')) {
                    $table->string('experiment_type', 32)->default('RULE_PARAMETER_TUNING')->after('title');
                }
                if (! Schema::hasColumn('learning_experiments', 'optimization_evidence_json')) {
                    $table->json('optimization_evidence_json')->nullable()->after('proposed_changes_json');
                }
                if (! Schema::hasColumn('learning_experiments', 'statistical_confidence_json')) {
                    $table->json('statistical_confidence_json')->nullable()->after('walk_forward_json');
                }
                if (! Schema::hasColumn('learning_experiments', 'rollback_locked_until')) {
                    $table->timestamp('rollback_locked_until')->nullable()->after('validated_at');
                }
            });
        }

        if (! Schema::hasTable('learning_memories')) {
            Schema::create('learning_memories', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedBigInteger('owner_scope_id')->default(0);
                $table->foreignId('portfolio_id')->nullable()->constrained('paper_portfolios')->cascadeOnDelete();
                $table->string('data_mode', 24)->default('DEMO');
                $table->foreignId('strategy_id')->nullable()->constrained('trading_strategies')->nullOnDelete();
                $table->foreignId('instrument_id')->nullable()->constrained('instruments')->nullOnDelete();
                $table->foreignId('strategy_version_id')->nullable()->constrained('model_versions')->nullOnDelete();
                $table->foreignId('experiment_id')->nullable()->constrained('learning_experiments')->nullOnDelete();
                $table->string('memory_type', 32);
                $table->string('market_regime', 40)->default('ANY');
                $table->string('memory_key', 140);
                $table->unsignedInteger('sample_size')->default(0);
                $table->unsignedInteger('win_count')->default(0);
                $table->unsignedInteger('loss_count')->default(0);
                $table->decimal('bayesian_alpha', 10, 4)->default(2.0000);
                $table->decimal('bayesian_beta', 10, 4)->default(2.0000);
                $table->decimal('posterior_win_prob', 6, 4)->default(0.5000);
                $table->decimal('confidence_low', 6, 4)->default(0.0000);
                $table->decimal('confidence_high', 6, 4)->default(1.0000);
                $table->decimal('expectancy', 16, 4)->default(0.0000);
                $table->decimal('profit_factor', 10, 4)->default(0.0000);
                $table->decimal('max_drawdown_pct', 8, 4)->default(0.0000);
                $table->decimal('sharpe_ratio', 10, 4)->nullable();
                $table->decimal('sortino_ratio', 10, 4)->nullable();
                $table->decimal('avg_slippage', 12, 4)->default(0.0000);
                $table->decimal('avg_charges', 12, 4)->default(0.0000);
                $table->json('evidence_json')->nullable();
                $table->text('notes')->nullable();
                $table->timestamp('last_observed_at')->nullable();
                $table->timestamps();

                $table->unique(['owner_scope_id', 'data_mode', 'memory_key'], 'learning_mem_scope_mode_key_unique');
                $table->index(['strategy_id', 'data_mode', 'market_regime'], 'learning_mem_strat_mode_reg_idx');
                $table->index(['portfolio_id', 'memory_type'], 'learning_mem_port_type_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('learning_memories');

        if (Schema::hasTable('learning_experiments')) {
            Schema::table('learning_experiments', function (Blueprint $table): void {
                $cols = array_values(array_filter([
                    Schema::hasColumn('learning_experiments', 'experiment_type') ? 'experiment_type' : null,
                    Schema::hasColumn('learning_experiments', 'optimization_evidence_json') ? 'optimization_evidence_json' : null,
                    Schema::hasColumn('learning_experiments', 'statistical_confidence_json') ? 'statistical_confidence_json' : null,
                    Schema::hasColumn('learning_experiments', 'rollback_locked_until') ? 'rollback_locked_until' : null,
                ]));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('model_versions')) {
            Schema::table('model_versions', function (Blueprint $table): void {
                if (Schema::hasColumn('model_versions', 'parent_model_version_id')) {
                    $table->dropForeign(['parent_model_version_id']);
                }
                if (Schema::hasColumn('model_versions', 'portfolio_id')) {
                    $table->dropForeign(['portfolio_id']);
                }
                $cols = array_values(array_filter([
                    Schema::hasColumn('model_versions', 'parent_model_version_id') ? 'parent_model_version_id' : null,
                    Schema::hasColumn('model_versions', 'portfolio_id') ? 'portfolio_id' : null,
                    Schema::hasColumn('model_versions', 'data_mode') ? 'data_mode' : null,
                    Schema::hasColumn('model_versions', 'rolled_back_at') ? 'rolled_back_at' : null,
                    Schema::hasColumn('model_versions', 'rollback_reason') ? 'rollback_reason' : null,
                    Schema::hasColumn('model_versions', 'applied_correction_count') ? 'applied_correction_count' : null,
                ]));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('trade_investigations')) {
            Schema::table('trade_investigations', function (Blueprint $table): void {
                $cols = array_values(array_filter([
                    Schema::hasColumn('trade_investigations', 'decision_quality_category') ? 'decision_quality_category' : null,
                    Schema::hasColumn('trade_investigations', 'bayesian_posterior_prob') ? 'bayesian_posterior_prob' : null,
                    Schema::hasColumn('trade_investigations', 'math_evidence_json') ? 'math_evidence_json' : null,
                    Schema::hasColumn('trade_investigations', 'reassessed_at') ? 'reassessed_at' : null,
                ]));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
