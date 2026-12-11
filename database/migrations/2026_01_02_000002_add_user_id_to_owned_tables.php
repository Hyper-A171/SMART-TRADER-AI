<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backtest_results', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('id')->constrained('users')->nullOnDelete();
            $table->index(['user_id', 'created_at'], 'backtest_user_created_idx');
        });

        Schema::table('learning_experiments', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('id')->constrained('users')->nullOnDelete();
            $table->index(['user_id', 'status'], 'learning_exp_user_status_idx');
        });

        Schema::table('trade_error_reports', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('id')->constrained('users')->nullOnDelete();
            $table->index(['user_id', 'investigated_at'], 'error_reports_user_inv_idx');
        });

        Schema::table('trading_strategies', function (Blueprint $table) {
            $table->foreignId('created_by_user_id')->nullable()->after('id')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('trading_strategies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by_user_id');
        });

        Schema::table('trade_error_reports', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropIndex('error_reports_user_inv_idx');
            $table->dropColumn('user_id');
        });

        Schema::table('learning_experiments', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropIndex('learning_exp_user_status_idx');
            $table->dropColumn('user_id');
        });

        Schema::table('backtest_results', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropIndex('backtest_user_created_idx');
            $table->dropColumn('user_id');
        });
    }
};
