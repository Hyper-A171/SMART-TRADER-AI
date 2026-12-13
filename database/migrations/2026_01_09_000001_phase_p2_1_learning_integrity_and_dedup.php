<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learning_hypotheses', function (Blueprint $table): void {
            $table->unsignedBigInteger('owner_scope_id')->default(0)->after('user_id');
        });

        DB::table('learning_hypotheses')->update([
            'owner_scope_id' => DB::raw('COALESCE(user_id, 0)'),
        ]);

        // Deduplicate any null-user collisions before enforcing composite non-null uniqueness.
        $dupHyp = DB::table('learning_hypotheses')
            ->select('owner_scope_id', 'dedup_key')
            ->groupBy('owner_scope_id', 'dedup_key')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($dupHyp as $dup) {
            $keepId = DB::table('learning_hypotheses')
                ->where('owner_scope_id', $dup->owner_scope_id)
                ->where('dedup_key', $dup->dedup_key)
                ->orderBy('id')
                ->value('id');

            DB::table('learning_hypotheses')
                ->where('owner_scope_id', $dup->owner_scope_id)
                ->where('dedup_key', $dup->dedup_key)
                ->where('id', '!=', $keepId)
                ->delete();
        }

        Schema::table('learning_hypotheses', function (Blueprint $table): void {
            $table->unique(['owner_scope_id', 'dedup_key'], 'learning_hyp_owner_scope_dedup_unique');
        });

        Schema::table('learning_alerts', function (Blueprint $table): void {
            $table->unsignedBigInteger('owner_scope_id')->default(0)->after('user_id');
        });

        DB::table('learning_alerts')->update([
            'owner_scope_id' => DB::raw('COALESCE(user_id, 0)'),
        ]);

        $dupAlerts = DB::table('learning_alerts')
            ->select('owner_scope_id', 'alert_type', 'dedup_key')
            ->whereNotNull('dedup_key')
            ->groupBy('owner_scope_id', 'alert_type', 'dedup_key')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($dupAlerts as $dup) {
            $keepId = DB::table('learning_alerts')
                ->where('owner_scope_id', $dup->owner_scope_id)
                ->where('alert_type', $dup->alert_type)
                ->where('dedup_key', $dup->dedup_key)
                ->orderBy('id')
                ->value('id');

            DB::table('learning_alerts')
                ->where('owner_scope_id', $dup->owner_scope_id)
                ->where('alert_type', $dup->alert_type)
                ->where('dedup_key', $dup->dedup_key)
                ->where('id', '!=', $keepId)
                ->delete();
        }

        Schema::table('learning_alerts', function (Blueprint $table): void {
            $table->unique(['owner_scope_id', 'alert_type', 'dedup_key'], 'learning_alerts_owner_scope_type_dedup_unique');
        });
    }

    public function down(): void
    {
        Schema::table('learning_alerts', function (Blueprint $table): void {
            $table->dropUnique('learning_alerts_owner_scope_type_dedup_unique');
            $table->dropColumn('owner_scope_id');
        });

        Schema::table('learning_hypotheses', function (Blueprint $table): void {
            $table->dropUnique('learning_hyp_owner_scope_dedup_unique');
            $table->dropColumn('owner_scope_id');
        });
    }
};
