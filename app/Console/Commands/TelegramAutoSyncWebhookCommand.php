<?php

namespace App\Console\Commands;

use App\Exceptions\TelegramApiException;
use App\Services\Telegram\TelegramWebhookRegistrationService;
use Illuminate\Console\Command;

class TelegramAutoSyncWebhookCommand extends Command
{
    protected $signature = 'trading:telegram-sync
        {--url= : Optional webhook URL override (HTTPS)}
        {--force : Re-register even if getWebhookInfo already matches}
        {--dry-run : Evaluate gates without calling Telegram API}';

    protected $description = 'Idempotently auto-registers and self-heals the Telegram webhook (local or opted-in production) only when all readiness checks pass.';

    public function handle(TelegramWebhookRegistrationService $registrationService): int
    {
        if (! (bool) config('telegram.enabled', false)) {
            $this->line('Telegram integration disabled; webhook sync skipped cleanly.');

            return self::SUCCESS;
        }

        $autoEnabled = (bool) config('telegram.auto_register_enabled', false);
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');

        if (! $autoEnabled && ! $force && ! $dryRun) {
            $this->line('TELEGRAM_AUTO_REGISTER_WEBHOOK=false; automatic webhook sync skipped.');

            return self::SUCCESS;
        }

        $urlOption = $this->option('url');
        $candidateUrl = is_string($urlOption) && trim($urlOption) !== '' ? trim($urlOption) : null;
        $allowProd = (bool) config('telegram.allow_production_webhook_registration', false);

        try {
            $result = $registrationService->ensureWebhookSynced(
                candidateUrl: $candidateUrl,
                allowProduction: $allowProd,
                force: $force,
                dryRun: $dryRun,
            );
        } catch (TelegramApiException $e) {
            $this->error('Telegram webhook sync failed: '.$e->getMessage());

            return self::FAILURE;
        }

        foreach ($result['assessment']['checks'] as $key => $chk) {
            $this->line(sprintf('[%s] %s: %s', $chk['status'], $key, $chk['detail']));
        }

        if ($result['status'] === 'BLOCKED') {
            $this->warn('Telegram webhook auto-sync paused until readiness blockers are resolved.');

            return self::FAILURE;
        }

        $this->info('Telegram webhook sync status: '.$result['status']);

        return self::SUCCESS;
    }
}
