<?php

namespace App\Http\Controllers;

use App\Models\Instrument;
use App\Models\MarketDataProviderConnection;
use App\Models\MarketDataQualityLog;
use App\Models\MarketDataSyncRun;
use App\Models\MarketQuote;
use App\Services\MarketData\MarketDataHealthService;
use App\Services\MarketData\MarketDataIngestionService;
use App\Services\MarketData\MarketDataProviderManager;
use App\Services\MarketData\MarketDataService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MarketDataConnectionController extends Controller
{
    public function index(Request $request, MarketDataHealthService $healthService): View
    {
        $this->authorizeAdmin();

        $health = $healthService->getHealthSnapshot();
        $connection = $healthService->getPrimaryConnection();

        $search = trim((string) $request->query('q', ''));
        $instruments = Instrument::query()
            ->where('exchange', 'NSE')
            ->when($search !== '', fn ($q) => $q->where(function ($sub) use ($search): void {
                $sub->where('symbol', 'like', '%'.strtoupper($search).'%')
                    ->orWhere('name', 'like', '%'.$search.'%');
            }))
            ->orderByDesc('is_watchlist')
            ->orderBy('symbol')
            ->limit(60)
            ->get();

        $watchlist = Instrument::query()->active()->watchlist()->orderBy('symbol')->get();
        $syncRuns = MarketDataSyncRun::query()->with('triggeredBy')->latest('id')->limit(20)->get();
        $qualityLogs = MarketDataQualityLog::query()->with('instrument')->latest('id')->limit(25)->get();
        $latestQuotes = MarketQuote::query()->with('instrument')->latest('received_at')->limit(25)->get();

        return view('market_data.connections', [
            'health' => $health,
            'connection' => $connection,
            'instruments' => $instruments,
            'watchlist' => $watchlist,
            'syncRuns' => $syncRuns,
            'qualityLogs' => $qualityLogs,
            'latestQuotes' => $latestQuotes,
            'search' => $search,
        ]);
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $this->authorizeAdmin();

        $validated = $request->validate([
            'provider_code' => ['required', 'string', Rule::in(['upstox', 'demo', 'historical_replay'])],
            'auth_mode' => ['required', 'string', Rule::in(['oauth2', 'token'])],
            'client_id' => ['nullable', 'string', 'max:200'],
            'client_secret' => ['nullable', 'string', 'max:400'],
            'access_token' => ['nullable', 'string', 'max:2000'],
            'is_enabled' => ['nullable', 'boolean'],
        ]);

        $code = strtolower($validated['provider_code']);
        $connection = MarketDataProviderConnection::query()->firstOrNew(['provider_code' => $code]);
        $creds = is_array($connection->encrypted_credentials_json) ? $connection->encrypted_credentials_json : [];

        if (! empty($validated['client_id'])) {
            $creds['client_id'] = trim((string) $validated['client_id']);
        }
        if (! empty($validated['client_secret'])) {
            $creds['client_secret'] = trim((string) $validated['client_secret']);
        }
        if (! empty($validated['access_token'])) {
            $creds['access_token'] = trim((string) $validated['access_token']);
            $connection->last_authenticated_at = Carbon::now();
            $connection->token_expires_at = Carbon::now('Asia/Kolkata')->addDay()->setTime(3, 30, 0);
            $connection->connection_status = 'CONNECTED';
        }

        $connection->display_name = match ($code) {
            'upstox' => 'Upstox API v2 (NSE Read-Only)',
            'historical_replay' => 'Local Historical Replay Store',
            default => 'Simulated Demo Provider',
        };
        $connection->auth_mode = $validated['auth_mode'];
        $connection->is_enabled = (bool) ($validated['is_enabled'] ?? $connection->is_enabled ?? true);
        $connection->encrypted_credentials_json = $creds;
        $connection->updated_by = Auth::id();
        $connection->save();

        return back()->with('status', 'Encrypted provider settings saved cleanly (credentials masked and never logged).');
    }

    public function redirectOAuth(
        Request $request,
        MarketDataHealthService $healthService,
        MarketDataProviderManager $providerManager,
    ): RedirectResponse {
        $this->authorizeAdmin();

        if (! app()->environment(['local', 'testing']) && ! $request->isSecure()) {
            abort(403, 'HTTPS is required for OAuth provider authentication.');
        }

        $connection = $healthService->getPrimaryConnection();
        if ($connection === null) {
            return back()->withErrors(['provider' => 'Configure provider client_id before initiating OAuth login.']);
        }

        $state = Str::random(40);
        $request->session()->put('md_oauth_state', $state);
        $redirectUri = route('market-data.oauth.callback');
        $url = $providerManager->provider($connection->provider_code)->authorizationUrl($connection, $state, $redirectUri);

        if ($url === null) {
            return back()->withErrors(['provider' => 'Missing client_id or provider does not support OAuth authorization redirect.']);
        }

        return redirect()->away($url);
    }

    public function handleOAuthCallback(
        Request $request,
        MarketDataHealthService $healthService,
        MarketDataProviderManager $providerManager,
    ): RedirectResponse {
        $this->authorizeAdmin();

        $expectedState = (string) $request->session()->pull('md_oauth_state', '');
        $receivedState = (string) $request->query('state', '');
        $code = trim((string) $request->query('code', ''));

        if ($expectedState === '' || ! hash_equals($expectedState, $receivedState) || $code === '') {
            return redirect()->route('market-data.connections')
                ->withErrors(['provider' => 'Invalid OAuth state or missing authorization code.']);
        }

        $connection = $healthService->getPrimaryConnection();
        if ($connection === null) {
            return redirect()->route('market-data.connections')->withErrors(['provider' => 'Provider connection record not found.']);
        }

        $res = $providerManager->provider($connection->provider_code)->exchangeAuthorizationCode(
            $connection,
            $code,
            route('market-data.oauth.callback')
        );

        if (! $res['ok']) {
            $connection->update([
                'connection_status' => 'ERROR',
                'last_error' => $res['error'],
                'api_error_count' => $connection->api_error_count + 1,
            ]);

            return redirect()->route('market-data.connections')->withErrors(['provider' => $res['error']]);
        }

        $creds = is_array($connection->encrypted_credentials_json) ? $connection->encrypted_credentials_json : [];
        $creds['access_token'] = $res['access_token'];
        if ($res['refresh_token'] !== null) {
            $creds['refresh_token'] = $res['refresh_token'];
        }

        $connection->update([
            'is_enabled' => true,
            'connection_status' => 'CONNECTED',
            'entitlement_status' => $res['entitlement_status'],
            'encrypted_credentials_json' => $creds,
            'token_expires_at' => $res['expires_at'],
            'last_authenticated_at' => Carbon::now(),
            'last_error' => null,
            'updated_by' => Auth::id(),
        ]);

        return redirect()->route('market-data.connections')->with('status', 'Provider OAuth authentication succeeded and encrypted token stored.');
    }

    public function disconnect(MarketDataHealthService $healthService): RedirectResponse
    {
        $this->authorizeAdmin();

        $connection = $healthService->getPrimaryConnection();
        if ($connection !== null) {
            $creds = is_array($connection->encrypted_credentials_json) ? $connection->encrypted_credentials_json : [];
            unset($creds['access_token'], $creds['refresh_token']);
            $connection->update([
                'is_enabled' => false,
                'connection_status' => 'DISCONNECTED',
                'encrypted_credentials_json' => $creds,
                'token_expires_at' => null,
                'updated_by' => Auth::id(),
            ]);
        }

        return back()->with('status', 'Market-data provider disconnected and stored access token revoked locally.');
    }

    public function testConnection(
        MarketDataHealthService $healthService,
        MarketDataProviderManager $providerManager,
    ): RedirectResponse {
        $this->authorizeAdmin();

        $connection = $healthService->getPrimaryConnection();
        if ($connection === null) {
            return back()->withErrors(['provider' => 'Provider is not configured yet.']);
        }

        $res = $providerManager->provider($connection->provider_code)->validateAuthentication($connection);
        $connection->update([
            'connection_status' => $res['status'],
            'entitlement_status' => $res['entitlement_status'],
            'last_latency_ms' => $res['latency_ms'],
            'last_error' => $res['ok'] ? null : $res['message'],
            'api_error_count' => $res['ok'] ? $connection->api_error_count : $connection->api_error_count + 1,
        ]);

        if (! $res['ok']) {
            return back()->withErrors(['provider' => sprintf('[%s] %s', $res['rejection_code'] ?? 'ERROR', $res['message'])]);
        }

        return back()->with('status', sprintf('%s (Latency: %d ms).', $res['message'], $res['latency_ms']));
    }

    public function syncInstruments(
        MarketDataHealthService $healthService,
        MarketDataIngestionService $ingestionService,
    ): RedirectResponse {
        $this->authorizeAdmin();

        $connection = $healthService->getPrimaryConnection();
        if ($connection === null) {
            return back()->withErrors(['provider' => 'Configure a provider connection before syncing NSE instrument master.']);
        }

        $run = $ingestionService->syncInstrumentMaster($connection, Auth::user(), seedWatchlistOnly: true);

        return $run->status === 'FAILED'
            ? back()->withErrors(['provider' => $run->error_message])
            : back()->with('status', sprintf('Instrument sync (%s): fetched %d NSE records, mapped %d instrument(s).', $run->status, $run->records_fetched, $run->records_upserted));
    }

    public function backfill(
        Request $request,
        MarketDataHealthService $healthService,
        MarketDataIngestionService $ingestionService,
    ): RedirectResponse {
        $this->authorizeAdmin();

        $validated = $request->validate([
            'instrument_id' => ['required', 'integer', 'exists:instruments,id'],
            'timeframe' => ['required', 'string', Rule::in(MarketDataService::SUPPORTED_TIMEFRAMES)],
            'lookback_days' => ['required', 'integer', 'min:1', 'max:365'],
        ]);

        $connection = $healthService->getPrimaryConnection();
        if ($connection === null || ! $connection->isConnectedAndUsable()) {
            return back()->withErrors(['provider' => 'Provider is disconnected or token expired; connect before backfilling.']);
        }

        $instrument = Instrument::query()->findOrFail((int) $validated['instrument_id']);
        $to = Carbon::now('Asia/Kolkata');
        $from = $to->copy()->subDays((int) $validated['lookback_days']);

        $run = $ingestionService->syncHistoricalCandles(
            $connection,
            $instrument,
            $validated['timeframe'],
            $from,
            $to,
            Auth::user()
        );

        return $run->status === 'FAILED'
            ? back()->withErrors(['provider' => $run->error_message])
            : back()->with('status', sprintf('Backfill %s %s (%s): upserted %d candles, rejected %d.', $instrument->symbol, $validated['timeframe'], $run->status, $run->records_upserted, $run->records_rejected));
    }

    public function refreshQuotes(
        MarketDataHealthService $healthService,
        MarketDataIngestionService $ingestionService,
    ): RedirectResponse {
        $this->authorizeAdmin();

        $connection = $healthService->getPrimaryConnection();
        if ($connection === null || ! $connection->isConnectedAndUsable()) {
            return back()->withErrors(['provider' => 'Provider is not connected; cannot refresh real-time/delayed quotes.']);
        }

        $watchlist = Instrument::query()->active()->watchlist()->get();
        $run = $ingestionService->syncMarketQuotes($connection, $watchlist, Auth::user());

        return $run->status === 'FAILED'
            ? back()->withErrors(['provider' => $run->error_message])
            : back()->with('status', sprintf('Quote refresh (%s): updated %d quote(s), rejected %d.', $run->status, $run->records_upserted, $run->records_rejected));
    }

    public function toggleWatchlist(Instrument $instrument): RedirectResponse
    {
        $this->authorizeAdmin();

        $instrument->is_watchlist = ! (bool) $instrument->is_watchlist;
        $instrument->save();

        return back()->with('status', sprintf(
            'Instrument %s %s approved watchlist.',
            $instrument->symbol,
            $instrument->is_watchlist ? 'added to' : 'removed from'
        ));
    }

    private function authorizeAdmin(): void
    {
        if (! Auth::user()?->isAdmin()) {
            abort(403, 'Only administrators may manage market-data provider credentials and master sync.');
        }
    }
}
