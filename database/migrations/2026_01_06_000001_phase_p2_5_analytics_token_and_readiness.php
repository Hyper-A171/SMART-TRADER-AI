<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_data_provider_connections', function (Blueprint $table): void {
            $table->foreignId('owner_user_id')->nullable()->after('updated_by')->constrained('users')->nullOnDelete();
            $table->timestamp('cooldown_until')->nullable()->after('rate_limit_reset_at');
            $table->timestamp('token_warning_sent_at')->nullable()->after('token_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('market_data_provider_connections', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('owner_user_id');
            $table->dropColumn(['cooldown_until', 'token_warning_sent_at']);
        });
    }
};
