<?php

namespace App\Console\Commands;

use App\Exceptions\TelegramApiException;
use App\Services\Telegram\TelegramWebhookRegistrationService;
use Illuminate\Console\Command;

class TelegramRegisterLocalWebhookCommand extends Command
{
    protected $signature = 'trading:telegram-register-local
        {--url= : Public HTTPS tunnel URL (e.g. https://abc.trycloudflare.com)}
        {--dry-run : Evaluate readiness gates without calling Telegram setWebhook}';

    protected $description = 'Safely register a local HTTPS Telegram webhook ONLY after migrations, queue worker health, and non-production paper-only gates pass.';

    public function handle(TelegramWebhookRegistrationService $registrationService): int
    {
        $urlOption = $this->option('url');
        $candidateUrl = is_string($urlOption) && trim($urlOption) !== '' ? trim($urlOption) : null;
        $dryRun = (bool) $this->option('dry-run');

        try {
            $result = $registrationService->registerIfReady($candidateUrl, $dryRun);
        } catch (TelegramApiException $e) {
            $this->error('Telegram webhook registration failed: '.$e->getMessage());

            return self::FAILURE;
        }

        foreach ($result['assessment']['checks'] as $key => $chk) {
            $this->line(sprintf('[%s] %s: %s', $chk['status'], $key, $chk['detail']));
        }

        if ($result['status'] === 'BLOCKED') {
            $this->error('Webhook registration BLOCKED: resolve the failing readiness gates above.');

            return self::FAILURE;
        }

        if ($result['status'] === 'DRY_RUN_READY') {
            $this->info(sprintf('DRY RUN PASSED: ready to register webhook on host %s.', (string) $result['assessment']['target_host']));

            return self::SUCCESS;
        }

        $info = $result['webhook_info'] ?? [];
        $this->info(sprintf(
            'Webhook REGISTERED on https://%s/api/webhooks/telegram (pending_updates=%d).',
            (string) ($info['webhook_host'] ?? $result['assessment']['target_host']),
            (int) ($info['pending_update_count'] ?? 0)
        ));

        return self::SUCCESS;
    }
}
