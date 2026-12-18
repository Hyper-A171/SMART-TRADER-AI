<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('market_predictions')) {
            Schema::table('market_predictions', function (Blueprint $table): void {
                if (! Schema::hasColumn('market_predictions', 'is_strategy_specific')) {
                    $table->boolean('is_strategy_specific')->default(false)->after('was_executed');
                }
                if (! Schema::hasColumn('market_predictions', 'dedup_scope_key')) {
                    $table->string('dedup_scope_key', 120)->nullable()->unique('uniq_mp_dedup_scope')->after('prediction_uuid');
                }
            });
        }

        if (Schema::hasTable('learning_memories')) {
            Schema::table('learning_memories', function (Blueprint $table): void {
                if (! Schema::hasColumn('learning_memories', 'horizon_code')) {
                    $table->string('horizon_code', 16)->nullable()->after('market_regime');
                }
                $table->index(
                    ['owner_scope_id', 'data_mode', 'strategy_id', 'instrument_id', 'horizon_code'],
                    'idx_lm_scope_strat_inst_hor'
                );
            });
        }

        if (Schema::hasTable('paper_trades')) {
            Schema::table('paper_trades', function (Blueprint $table): void {
                if (! Schema::hasColumn('paper_trades', 'hypothetical_corrected_entry_price')) {
                    $table->decimal('hypothetical_corrected_entry_price', 14, 4)->nullable()->after('exited_at');
                }
                if (! Schema::hasColumn('paper_trades', 'hypothetical_corrected_exit_price')) {
                    $table->decimal('hypothetical_corrected_exit_price', 14, 4)->nullable()->after('hypothetical_corrected_entry_price');
                }
                if (! Schema::hasColumn('paper_trades', 'hypothetical_corrected_gross_pnl')) {
                    $table->decimal('hypothetical_corrected_gross_pnl', 14, 4)->nullable()->after('hypothetical_corrected_exit_price');
                }
                if (! Schema::hasColumn('paper_trades', 'hypothetical_corrected_charges')) {
                    $table->decimal('hypothetical_corrected_charges', 14, 4)->nullable()->after('hypothetical_corrected_gross_pnl');
                }
                if (! Schema::hasColumn('paper_trades', 'hypothetical_corrected_net_pnl')) {
                    $table->decimal('hypothetical_corrected_net_pnl', 14, 4)->nullable()->after('hypothetical_corrected_charges');
                }
                if (! Schema::hasColumn('paper_trades', 'historical_tick_status')) {
                    $table->string('historical_tick_status', 40)->nullable()->after('hypothetical_corrected_net_pnl');
                }
                if (! Schema::hasColumn('paper_trades', 'hypothetical_audit_notes')) {
                    $table->json('hypothetical_audit_notes')->nullable()->after('historical_tick_status');
                }
            });
        }

        if (Schema::hasTable('learning_experiments')) {
            Schema::table('learning_experiments', function (Blueprint $table): void {
                if (! Schema::hasColumn('learning_experiments', 'statistical_audit_status')) {
                    $table->string('statistical_audit_status', 40)->nullable()->after('rollback_locked_until');
                }
                if (! Schema::hasColumn('learning_experiments', 'statistical_audit_notes')) {
                    $table->json('statistical_audit_notes')->nullable()->after('statistical_audit_status');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('learning_experiments')) {
            Schema::table('learning_experiments', function (Blueprint $table): void {
                $cols = array_values(array_filter(
                    ['statistical_audit_status', 'statistical_audit_notes'],
                    static fn (string $c): bool => Schema::hasColumn('learning_experiments', $c)
                ));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('paper_trades')) {
            Schema::table('paper_trades', function (Blueprint $table): void {
                $cols = array_values(array_filter([
                    'hypothetical_corrected_entry_price',
                    'hypothetical_corrected_exit_price',
                    'hypothetical_corrected_gross_pnl',
                    'hypothetical_corrected_charges',
                    'hypothetical_corrected_net_pnl',
                    'historical_tick_status',
                    'hypothetical_audit_notes',
                ], static fn (string $c): bool => Schema::hasColumn('paper_trades', $c)));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('learning_memories')) {
            Schema::table('learning_memories', function (Blueprint $table): void {
                $table->dropIndex('idx_lm_scope_strat_inst_hor');
                if (Schema::hasColumn('learning_memories', 'horizon_code')) {
                    $table->dropColumn('horizon_code');
                }
            });
        }

        if (Schema::hasTable('market_predictions')) {
            Schema::table('market_predictions', function (Blueprint $table): void {
                if (Schema::hasColumn('market_predictions', 'dedup_scope_key')) {
                    $table->dropUnique('uniq_mp_dedup_scope');
                    $table->dropColumn('dedup_scope_key');
                }
                if (Schema::hasColumn('market_predictions', 'is_strategy_specific')) {
                    $table->dropColumn('is_strategy_specific');
                }
            });
        }
    }
};
