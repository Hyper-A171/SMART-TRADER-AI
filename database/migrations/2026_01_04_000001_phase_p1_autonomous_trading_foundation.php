<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paper_portfolios', function (Blueprint $table): void {
            $table->string('data_mode', 24)->default('DEMO')->after('is_paper_only');
            $table->timestamp('replay_cursor_at')->nullable()->after('data_mode');
            $table->boolean('automation_enabled')->default(false)->after('is_active');
            $table->boolean('automation_paused')->default(false)->after('automation_enabled');
            $table->string('automation_pause_reason', 255)->nullable()->after('automation_paused');
            $table->boolean('emergency_stop_active')->default(false)->after('automation_pause_reason');
            $table->string('emergency_stop_reason', 255)->nullable()->after('emergency_stop_active');
            $table->timestamp('emergency_stopped_at')->nullable()->after('emergency_stop_reason');
        });

        Schema::table('user_strategy_settings', function (Blueprint $table): void {
            $table->json('allowed_timeframes')->nullable()->after('custom_parameters');
            $table->json('allowed_instrument_ids')->nullable()->after('allowed_timeframes');
            $table->string('preferred_trading_style', 16)->nullable()->after('allowed_instrument_ids');
            $table->string('scan_scope', 32)->default('WATCHLIST')->after('preferred_trading_style');
        });

        Schema::create('automation_heartbeats', function (Blueprint $table): void {
            $table->id();
            $table->string('runner_key', 64)->unique();
            $table->string('status', 24)->default('IDLE');
            $table->timestamp('last_started_at')->nullable();
            $table->timestamp('last_finished_at')->nullable();
            $table->timestamp('next_due_at')->nullable();
            $table->unsignedInteger('last_duration_ms')->nullable();
            $table->json('last_summary_json')->nullable();
            $table->text('last_error')->nullable();
            $table->boolean('global_emergency_stop')->default(false);
            $table->string('emergency_reason', 255)->nullable();
            $table->timestamp('emergency_activated_at')->nullable();
            $table->foreignId('emergency_activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('automation_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('run_uuid', 64);
            $table->foreignId('portfolio_id')->constrained('paper_portfolios')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('strategy_id')->nullable()->constrained('trading_strategies')->nullOnDelete();
            $table->foreignId('instrument_id')->nullable()->constrained('instruments')->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('paper_orders')->nullOnDelete();
            $table->string('strategy_version', 32)->nullable();
            $table->string('execution_mode', 24)->default('DEMO');
            $table->string('data_source', 32)->nullable();
            $table->string('timeframe', 16)->nullable();
            $table->timestamp('candle_time')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('decision', 24);
            $table->string('rejection_code', 48)->nullable();
            $table->text('reason')->nullable();
            $table->text('error_message')->nullable();
            $table->json('indicators_json')->nullable();
            $table->json('risk_json')->nullable();
            $table->timestamps();

            $table->index('run_uuid', 'automation_logs_run_uuid_idx');
            $table->index(['portfolio_id', 'created_at'], 'automation_logs_port_created_idx');
            $table->index(['user_id', 'decision', 'created_at'], 'automation_logs_user_dec_idx');
            $table->index(
                ['portfolio_id', 'strategy_id', 'instrument_id', 'timeframe', 'candle_time'],
                'automation_logs_dedup_idx'
            );
        });

        // Deduplicate any legacy trade_error_reports by trade_id before enforcing uniqueness.
        $duplicateTradeIds = DB::table('trade_error_reports')
            ->select('trade_id')
            ->groupBy('trade_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('trade_id');

        foreach ($duplicateTradeIds as $tradeId) {
            $keepId = DB::table('trade_error_reports')
                ->where('trade_id', $tradeId)
                ->orderBy('id')
                ->value('id');

            DB::table('trade_error_reports')
                ->where('trade_id', $tradeId)
                ->where('id', '!=', $keepId)
                ->delete();
        }

        if (! Schema::hasIndex('trade_error_reports', 'trade_error_reports_trade_unique')) {
            Schema::table('trade_error_reports', function (Blueprint $table): void {
                $table->unique('trade_id', 'trade_error_reports_trade_unique');
            });
        }

        if (Schema::hasIndex('trade_error_reports', 'trade_error_reports_trade_id_idx')) {
            Schema::table('trade_error_reports', function (Blueprint $table): void {
                $table->dropIndex('trade_error_reports_trade_id_idx');
            });
        }
    }

    public function down(): void
    {
        // Create replacement index supporting `trade_id` FK BEFORE dropping `trade_error_reports_trade_unique`
        // so MariaDB/MySQL InnoDB never throws Error 1553.
        if (! Schema::hasIndex('trade_error_reports', 'trade_error_reports_trade_id_idx')) {
            Schema::table('trade_error_reports', function (Blueprint $table): void {
                $table->index('trade_id', 'trade_error_reports_trade_id_idx');
            });
        }

        if (Schema::hasIndex('trade_error_reports', 'trade_error_reports_trade_unique')) {
            Schema::table('trade_error_reports', function (Blueprint $table): void {
                $table->dropUnique('trade_error_reports_trade_unique');
            });
        }

        Schema::dropIfExists('automation_logs');
        Schema::dropIfExists('automation_heartbeats');

        Schema::table('user_strategy_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'allowed_timeframes',
                'allowed_instrument_ids',
                'preferred_trading_style',
                'scan_scope',
            ]);
        });

        Schema::table('paper_portfolios', function (Blueprint $table): void {
            $table->dropColumn([
                'data_mode',
                'replay_cursor_at',
                'automation_enabled',
                'automation_paused',
                'automation_pause_reason',
                'emergency_stop_active',
                'emergency_stop_reason',
                'emergency_stopped_at',
            ]);
        });
    }
};
