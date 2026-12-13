<?php

namespace App\Http\Controllers;

use App\Models\TelegramLink;
use App\Models\TelegramNotificationLog;
use App\Services\Telegram\TelegramAccountLinkService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TelegramSettingsController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $link = TelegramLink::query()->where('user_id', $user->id)->first();
        $logs = TelegramNotificationLog::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(20)
            ->get();

        return view('settings.telegram', [
            'enabled' => (bool) config('telegram.enabled', false),
            'botUsername' => (string) config('telegram.bot_username', ''),
            'link' => $link,
            'logs' => $logs,
            'tokenTtlMinutes' => (int) config('telegram.link_token_ttl_minutes', 15),
        ]);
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
