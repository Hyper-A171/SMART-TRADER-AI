<?php

namespace App\Console\Commands;

use App\Exceptions\TelegramApiException;
use App\Services\Telegram\TelegramApiClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class TelegramDiagnosticCommand extends Command
{
    protected $signature = 'trading:telegram-check';

    protected $description = 'Read-only verification of Telegram bot configuration, live Bot API getMe/getWebhookInfo, and queue/schema readiness.';

    public function handle(TelegramApiClient $apiClient): int
    {
        $enabled = (bool) config('telegram.enabled', false);
        $hasToken = trim((string) config('telegram.bot_token', '')) !== '';
        $hasSecret = trim((string) config('telegram.webhook_secret', '')) !== '';
        $botUsernameCfg = (string) config('telegram.bot_username', '');

        $this->line('telegram.enabled='.(string) ($enabled ? 'true' : 'false'));
        $this->line('telegram.bot_token='.($hasToken ? 'CONFIGURED' : 'MISSING'));
        $this->line('telegram.webhook_secret='.($hasSecret ? 'CONFIGURED' : 'MISSING'));
        $this->line('telegram.bot_username_config='.($botUsernameCfg !== '' ? $botUsernameCfg : 'UNSET'));
        $this->line('queue.default='.(string) config('queue.default'));

        try {
            $tablesReady = Schema::hasTable('telegram_links')
                && Schema::hasTable('telegram_link_tokens')
                && Schema::hasTable('telegram_webhook_updates')
                && Schema::hasTable('telegram_notification_logs');
            $this->line('schema.telegram_tables='.($tablesReady ? 'READY' : 'PENDING_MIGRATION'));
        } catch (\Throwable $e) {
            $this->line('schema.telegram_tables=ERROR: '.$e->getMessage());
        }

        if (! $hasToken) {
            $this->warn('Skipping Bot API checks: TELEGRAM_BOT_TOKEN is missing.');

            return self::SUCCESS;
        }

        try {
            $me = $apiClient->getMe();
            $this->line(sprintf(
                'api.getMe=OK id=%s is_bot=%s username=%s',
                (string) ($me['id'] ?? 'null'),
                $me['is_bot'] ? 'true' : 'false',
                (string) ($me['username'] ?? 'null')
            ));

            $wh = $apiClient->getWebhookInfo();
            $this->line(sprintf(
                'api.getWebhookInfo=OK has_url=%s scheme=%s host=%s pending=%d last_error=%s',
                $wh['has_webhook_url'] ? 'true' : 'false',
                (string) ($wh['webhook_scheme'] ?? 'none'),
                (string) ($wh['webhook_host'] ?? 'none'),
                $wh['pending_update_count'],
                (string) ($wh['last_error_message'] ?? 'none')
            ));
        } catch (TelegramApiException $e) {
            $this->error('Telegram Bot API error: '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
