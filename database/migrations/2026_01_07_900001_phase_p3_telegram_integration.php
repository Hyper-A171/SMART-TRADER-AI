<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('telegram_chat_id', 64)->nullable();
            $table->string('telegram_user_id', 64)->nullable();
            $table->string('telegram_username', 64)->nullable();
            $table->boolean('is_active')->default(false);
            $table->boolean('notify_executions')->default(true);
            $table->boolean('notify_learning_alerts')->default(true);
            $table->boolean('notify_system_alerts')->default(true);
            $table->boolean('notify_daily_summary')->default(false);
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('unlinked_at')->nullable();
            $table->timestamp('last_interaction_at')->nullable();
            $table->timestamps();

            $table->unique('user_id', 'telegram_links_user_unique');
            $table->unique('telegram_chat_id', 'telegram_links_chat_unique');
            $table->unique('telegram_user_id', 'telegram_links_tg_user_unique');
            $table->index(['is_active', 'telegram_chat_id'], 'telegram_links_active_chat_idx');
        });

        Schema::create('telegram_link_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('token_hash', 64);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->string('consumed_chat_id', 64)->nullable();
            $table->timestamps();

            $table->unique('token_hash', 'telegram_link_tokens_hash_unique');
            $table->index(['user_id', 'consumed_at', 'expires_at'], 'telegram_link_tokens_lookup_idx');
        });

        Schema::create('telegram_webhook_updates', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('update_id');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('telegram_chat_id', 64)->nullable();
            $table->string('telegram_user_id', 64)->nullable();
            $table->string('command', 40)->nullable();
            $table->string('processing_status', 24)->default('QUEUED');
            $table->string('error_message', 500)->nullable();
            $table->json('sanitized_payload_json')->nullable();
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique('update_id', 'telegram_updates_update_id_unique');
            $table->index(['processing_status', 'received_at'], 'telegram_updates_status_time_idx');
        });

        Schema::create('telegram_notification_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('telegram_link_id')->nullable()->constrained('telegram_links')->nullOnDelete();
            $table->string('event_type', 48);
            $table->string('dedup_key', 120)->nullable();
            $table->string('status', 24)->default('QUEUED');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('error_message', 500)->nullable();
            $table->text('message_preview');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique('dedup_key', 'telegram_notif_dedup_unique');
            $table->index(['user_id', 'status', 'created_at'], 'telegram_notif_user_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_notification_logs');
        Schema::dropIfExists('telegram_webhook_updates');
        Schema::dropIfExists('telegram_link_tokens');
        Schema::dropIfExists('telegram_links');
    }
};
