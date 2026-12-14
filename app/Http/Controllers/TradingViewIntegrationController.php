<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessTradingViewSignalJob;
use App\Models\ExternalStrategySignal;
use App\Models\MarketDataProviderConnection;
use App\Models\TradingViewWebhookEvent;
use App\Services\TradingView\TradingViewSignalCrossValidationService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TradingViewIntegrationController extends Controller
{
    public function index(TradingViewSignalCrossValidationService $crossValidator): View
    {
        $user = Auth::user();
        $conn = MarketDataProviderConnection::query()
            ->where('provider_code', 'tradingview_webhook')
            ->first();

        $creds = $conn?->encrypted_credentials_json ?? [];
        $webhookEnabled = (bool) config('trading.webhook.enabled', false) || (bool) ($conn?->is_enabled ?? false);
        $shadowMode = $crossValidator->isShadowModeEnabled();
        $authMode = (string) ($creds['auth_mode'] ?? config('trading.webhook.auth_mode', 'NATIVE_SECRET'));
        $hasSecret = trim((string) config('trading.webhook.secret', '')) !== '' || trim((string) ($creds['webhook_secret'] ?? '')) !== '';

        $isAdmin = $user->isAdmin();

        $events = $isAdmin
            ? TradingViewWebhookEvent::query()->latest('id')->paginate(15, ['*'], 'events_page')->withQueryString()
            : new LengthAwarePaginator([], 0, 15, 1, ['path' => request()->url(), 'pageName' => 'events_page']);

        $signalsQuery = ExternalStrategySignal::query()->with(['instrument', 'strategy']);
        if (! $isAdmin) {
            $signalsQuery->where('user_id', $user->id);
        }
        $signals = $signalsQuery->latest('id')->paginate(15, ['*'], 'signals_page')->withQueryString();

        $counts = [
            'accepted' => $isAdmin ? TradingViewWebhookEvent::query()->where('auth_status', 'ACCEPTED')->count() : 0,
            'rejected' => $isAdmin ? TradingViewWebhookEvent::query()->where('processing_status', 'REJECTED')->count() : 0,
            'duplicate' => $isAdmin ? TradingViewWebhookEvent::query()->where('processing_status', 'DUPLICATE')->count() : 0,
            'agreed' => (clone $signalsQuery)->where('cross_validation_status', 'AGREED')->count(),
            'disagreed' => (clone $signalsQuery)->where('cross_validation_status', 'DISAGREED')->count(),
        ];

        $lastEvent = $isAdmin ? TradingViewWebhookEvent::query()->latest('id')->first() : null;
        $lastError = $isAdmin
            ? TradingViewWebhookEvent::query()
                ->where(fn ($q) => $q->whereNotNull('error_message')->orWhereNotNull('rejection_reason'))
                ->latest('id')
                ->first()
            : null;

        $pinePath = base_path('docs/pinescript/ema_rsi_momentum_v6.pine');
        $pineScript = file_exists($pinePath) ? (string) file_get_contents($pinePath) : '';

        return view('tradingview.index', [
            'webhookUrl' => url('/api/webhooks/tradingview'),
            'webhookEnabled' => $webhookEnabled,
            'shadowMode' => $shadowMode,
            'authMode' => $authMode,
            'hasSecret' => $hasSecret,
            'counts' => $counts,
            'lastEvent' => $lastEvent,
            'lastError' => $lastError,
            'events' => $events,
            'signals' => $signals,
            'pineScript' => $pineScript,
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $this->authorizeAdmin();

        $validated = $request->validate([
            'is_enabled' => ['nullable', 'boolean'],
            'shadow_mode' => ['nullable', 'boolean'],
            'auth_mode' => ['required', 'string', Rule::in(['NATIVE_SECRET', 'HMAC_RELAY'])],
            'webhook_secret' => ['nullable', 'string', 'min:12', 'max:200'],
            'rotate_secret' => ['nullable', 'boolean'],
        ]);

        $conn = MarketDataProviderConnection::query()->firstOrNew(['provider_code' => 'tradingview_webhook']);
        $creds = is_array($conn->encrypted_credentials_json) ? $conn->encrypted_credentials_json : [];

        $creds['shadow_mode'] = $request->boolean('shadow_mode');
        $creds['auth_mode'] = $validated['auth_mode'];

        $rotatedSecret = null;
        if (! empty($validated['rotate_secret'])) {
            $rotatedSecret = Str::random(32);
            $creds['webhook_secret'] = $rotatedSecret;
        } elseif (! empty($validated['webhook_secret'])) {
            $creds['webhook_secret'] = trim((string) $validated['webhook_secret']);
        }

        $conn->display_name = 'TradingView Alert Webhook';
        $conn->auth_mode = $validated['auth_mode'];
        $conn->is_enabled = $request->boolean('is_enabled');
        $conn->connection_status = $conn->is_enabled ? 'CONNECTED' : 'DISABLED';
        $conn->encrypted_credentials_json = $creds;
        $conn->updated_by = Auth::id();
        $conn->save();

        $redirect = back()->with('status', 'TradingView integration settings updated.');
        if ($rotatedSecret !== null) {
            $redirect->with('tv_rotated_secret', $rotatedSecret);
        }

        return $redirect;
    }

    public function sendTestWebhook(Request $request): RedirectResponse
    {
        $this->authorizeAdmin();

        $validated = $request->validate([
            'symbol' => ['required', 'string', 'max:32'],
            'strategy_code' => ['required', 'string', 'max:64'],
            'timeframe' => ['required', 'string', Rule::in(['1m', '5m', '15m', '1h', '1d'])],
            'action' => ['required', 'string', Rule::in(['BUY', 'SELL', 'HOLD'])],
            'signal_price' => ['required', 'numeric', 'gt:0'],
        ]);

        $now = Carbon::now('Asia/Kolkata');
        $eventId = 'tv-admin-test-'.(string) Str::uuid();
        $payload = [
            'schema_version' => '1.0',
            'event_id' => $eventId,
            'symbol' => strtoupper($validated['symbol']),
            'exchange' => 'NSE',
            'strategy_code' => strtoupper($validated['strategy_code']),
            'timeframe' => $validated['timeframe'],
            'action' => strtoupper($validated['action']),
            'signal_price' => (float) $validated['signal_price'],
            'candle_timestamp' => $now->format('Y-m-d H:i:s'),
            'alert_timestamp' => $now->format('Y-m-d H:i:s'),
        ];

        $event = TradingViewWebhookEvent::query()->create([
            'event_id' => $eventId,
            'provider_mode' => 'ADMIN_TEST',
            'auth_status' => 'ACCEPTED',
            'processing_status' => 'QUEUED',
            'symbol' => $payload['symbol'],
            'exchange' => 'NSE',
            'timeframe' => $payload['timeframe'],
            'action' => $payload['action'],
            'strategy_code' => $payload['strategy_code'],
            'schema_version' => '1.0',
            'signal_price' => $payload['signal_price'],
            'candle_timestamp' => $now,
            'alert_timestamp' => $now,
            'source_ip' => (string) $request->ip(),
            'payload_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
            'sanitized_payload' => $payload,
            'received_at' => $now,
        ]);

        ProcessTradingViewSignalJob::dispatchSync($event->id);

        return back()->with('status', sprintf('Test TradingView signal (%s %s) processed through cross-validator in event #%d.', $payload['action'], $payload['symbol'], $event->id));
    }

    private function authorizeAdmin(): void
    {
        if (! Auth::user()?->isAdmin()) {
            abort(403, 'Only administrators may modify TradingView webhook secrets and integration state.');
        }
    }
}
