<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('technical_indicators', 'is_demo')) {
            Schema::table('technical_indicators', function (Blueprint $table): void {
                $table->boolean('is_demo')->default(true)->after('timeframe');
            });
        }

        Schema::table('technical_indicators', function (Blueprint $table): void {
            $table->dropUnique('tech_ind_unique');
            $table->unique(
                ['instrument_id', 'timeframe', 'is_demo', 'candle_time', 'indicator_name', 'params_hash'],
                'tech_ind_unique'
            );
            $table->index(['instrument_id', 'timeframe', 'is_demo', 'candle_time'], 'tech_ind_demo_lookup_idx');
        });

        Schema::table('backtest_results', function (Blueprint $table): void {
            $table->decimal('profit_factor', 10, 4)->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('backtest_results')->whereNull('profit_factor')->update(['profit_factor' => 0.0]);
        Schema::table('backtest_results', function (Blueprint $table): void {
            $table->decimal('profit_factor', 10, 4)->default(0.0000)->change();
        });
        Schema::table('technical_indicators', function (Blueprint $table): void {
            $table->dropIndex('tech_ind_demo_lookup_idx');
            $table->dropUnique('tech_ind_unique');
            $table->unique(
                ['instrument_id', 'timeframe', 'candle_time', 'indicator_name', 'params_hash'],
                'tech_ind_unique'
            );
            if (Schema::hasColumn('technical_indicators', 'is_demo')) {
                $table->dropColumn('is_demo');
            }
        });
    }
};
