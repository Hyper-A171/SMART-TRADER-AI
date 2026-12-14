<?php

namespace App\Http\Controllers;

use App\Models\TelegramLink;
use App\Models\TelegramNotificationLog;
use App\Models\TelegramWebhookUpdate;
use App\Services\Telegram\TelegramAccountLinkService;
use App\Services\Telegram\TelegramNotificationService;
use App\Services\Telegram\TelegramWebhookRegistrationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class TelegramSettingsController extends Controller
{
    public function index(Request $request, TelegramWebhookRegistrationService $registrationService): View
    {
        $user = $request->user();
        $tablesReady = Schema::hasTable('telegram_links') && Schema::hasTable('telegram_notification_logs');
        $link = $tablesReady ? TelegramLink::query()->where('user_id', $user->id)->first() : null;
        $logs = $tablesReady
            ? TelegramNotificationLog::query()
                ->where('user_id', $user->id)
                ->latest('id')
                ->limit(20)
                ->get()
            : collect();
        $allowProd = (bool) config('telegram.allow_production_webhook_registration', false);
        $webhookReadiness = $registrationService->evaluateReadiness(allowProduction: $allowProd);

        return view('settings.telegram', [
            'enabled' => (bool) config('telegram.enabled', false),
            'botUsername' => (string) config('telegram.bot_username', ''),
            'tablesReady' => $tablesReady,
            'link' => $link,
            'logs' => $logs,
            'lastCommand' => $link?->isVerified() && Schema::hasTable('telegram_webhook_updates')
                ? TelegramWebhookUpdate::query()->where('user_id', $user->id)
                    ->where('telegram_chat_id', $link->telegram_chat_id)->latest('id')->first()
                : null,
            'tokenTtlMinutes' => (int) config('telegram.link_token_ttl_minutes', 15),
            'webhookReadiness' => $webhookReadiness,
            'autoRegisterEnabled' => (bool) config('telegram.auto_register_enabled', false),
        ]);
    }

    public function sendTest(Request $request, TelegramNotificationService $notifications): RedirectResponse
    {
        $link = TelegramLink::query()->where('user_id', $request->user()->id)->first();
        if (! $link?->isVerified() || ! config('telegram.enabled') || ! filled(config('telegram.bot_token'))) {
            return back()->withErrors(['telegram' => 'Enable Telegram and verify your account before testing.']);
        }

        $notifications->dispatchTest($link);

        return back()->with('status', 'Test submitted. Refresh the delivery audit to check the result.');
    }

    public function syncWebhook(Request $request, TelegramWebhookRegistrationService $registrationService): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);

        $validated = $request->validate([
            'webhook_url' => ['nullable', 'string', 'max:255'],
        ]);

        $allowProd = (bool) config('telegram.allow_production_webhook_registration', false);
        $candidate = isset($validated['webhook_url']) && trim($validated['webhook_url']) !== ''
            ? trim($validated['webhook_url'])
            : null;

        $result = $registrationService->ensureWebhookSynced(
            candidateUrl: $candidate,
            allowProduction: $allowProd,
            force: true,
        );

        if ($result['status'] === 'BLOCKED') {
            return back()->withErrors(['telegram' => implode(' ', $result['assessment']['blockers'])]);
        }

        return redirect()->route('settings.telegram')->with(
            'status',
            sprintf('Telegram webhook status: %s (%s).', $result['status'], (string) ($result['assessment']['target_host'] ?? 'verified'))
        );
    }

    public function generateToken(Request $request, TelegramAccountLinkService $linkService): RedirectResponse
    {
        $issued = $linkService->issueVerificationToken($request->user());

        return redirect()->route('settings.telegram')
            ->with('status', sprintf('Single-use Telegram verification token generated (expires %s IST).', $issued['expires_at']->timezone('Asia/Kolkata')->format('H:i:s')))
            ->with('telegram_plain_token', $issued['plain_token'])
            ->with('telegram_token_expires_at', $issued['expires_at']->toIso8601String());
    }

    public function updatePreferences(Request $request, TelegramAccountLinkService $linkService): RedirectResponse
    {
        $linkService->updatePreferences($request->user(), [
            'notify_executions' => $request->boolean('notify_executions'),
            'notify_learning_alerts' => $request->boolean('notify_learning_alerts'),
            'notify_system_alerts' => $request->boolean('notify_system_alerts'),
            'notify_daily_summary' => $request->boolean('notify_daily_summary'),
        ]);

        return redirect()->route('settings.telegram')->with('status', 'Telegram notification preferences saved.');
    }

    public function unlink(Request $request, TelegramAccountLinkService $linkService): RedirectResponse
    {
        $linkService->unlink($request->user());

        return redirect()->route('settings.telegram')->with('status', 'Telegram account unlinked cleanly.');
    }
}
