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
use App\Services\Strategy\StrategySignalEvaluator;
use App\Services\Trading\AutomationControlService;
use App\Services\Trading\ProductionReadinessService;
use App\Services\Trading\RiskManagementService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

class MarketDataConnectionController extends Controller
{
    public function integrations(
        Request $request,
        MarketDataHealthService $healthService,
        ProductionReadinessService $readinessService,
        VirtualPortfolioService $portfolioService,
        AutomationControlService $controlService,
    ): View {
        $this->authorizeAdmin();

        $user = Auth::user();
        $portfolio = $portfolioService->getOrCreateDefaultPortfolio($user);
        $health = $healthService->getHealthSnapshot();
        $connection = $healthService->getPrimaryConnection();
        $readiness = $readinessService->evaluate($portfolio);
        $agentSnapshot = $controlService->getAgentStatusSnapshot($portfolio);

        $watchlist = Instrument::query()->active()->watchlist()->orderBy('symbol')->get();
        $syncRuns = MarketDataSyncRun::query()->with('triggeredBy')->latest('id')->limit(15)->get();
        $qualityLogs = MarketDataQualityLog::query()->with('instrument')->latest('id')->limit(15)->get();
        $latestQuotes = MarketQuote::query()->with('instrument')->latest('received_at')->limit(15)->get();
        $tvConnection = MarketDataProviderConnection::query()->where('provider_code', 'tradingview_webhook')->first();

        return view('settings.integrations', [
            'health' => $health,
            'connection' => $connection,
            'readiness' => $readiness,
            'agentSnapshot' => $agentSnapshot,
            'watchlist' => $watchlist,
            'syncRuns' => $syncRuns,
            'qualityLogs' => $qualityLogs,
            'latestQuotes' => $latestQuotes,
            'tvConnection' => $tvConnection,
            'lastDiagnosticAt' => Cache::get('integrations:last_diagnostic_at'),
            'lastScannerTest' => Cache::get('integrations:last_scanner_test'),
        ]);
    }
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
            'auth_mode' => ['required', 'string', Rule::in(['analytics_token', 'oauth2', 'token'])],
            'analytics_token' => ['nullable', 'string', 'max:2500'],
            'token_expires_at' => ['nullable', 'date'],
            'replace_token' => ['nullable', 'boolean'],
            'client_id' => ['nullable', 'string', 'max:200'],
            'client_secret' => ['nullable', 'string', 'max:400'],
            'access_token' => ['nullable', 'string', 'max:2500'],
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

        $newAnalyticsToken = trim((string) ($validated['analytics_token'] ?? ''));
        $newAccessToken = trim((string) ($validated['access_token'] ?? ''));
        $hasExistingValidToken = $connection->exists
            && ! $connection->isTokenExpired()
            && (! empty($creds['analytics_token']) || ! empty($creds['access_token']));

        if ($newAnalyticsToken !== '') {
            if ($hasExistingValidToken && ! $request->boolean('replace_token')) {
                return back()->withErrors([
                    'analytics_token' => 'An active non-expired token is already saved. Tick "Replace Existing Valid Token" explicitly to overwrite it.',
                ]);
            }

            $creds['analytics_token'] = $newAnalyticsToken;
            $connection->last_authenticated_at = Carbon::now();
            $connection->token_warning_sent_at = null;
            $connection->cooldown_until = null;
            $connection->token_expires_at = ! empty($validated['token_expires_at'])
                ? Carbon::parse((string) $validated['token_expires_at'], 'Asia/Kolkata')->endOfDay()
                : Carbon::now('Asia/Kolkata')->addDays((int) config('trading.market_data.upstox.analytics_token_validity_days', 365));
            $connection->connection_status = 'CONNECTED';
        } elseif ($newAccessToken !== '') {
            $creds['access_token'] = $newAccessToken;
            $connection->last_authenticated_at = Carbon::now();
            $connection->cooldown_until = null;
            $connection->token_expires_at = ! empty($validated['token_expires_at'])
                ? Carbon::parse((string) $validated['token_expires_at'], 'Asia/Kolkata')->endOfDay()
                : Carbon::now('Asia/Kolkata')->addDay()->setTime(3, 30, 0);
            $connection->connection_status = 'CONNECTED';
        } elseif (! empty($validated['token_expires_at'])) {
            $connection->token_expires_at = Carbon::parse((string) $validated['token_expires_at'], 'Asia/Kolkata')->endOfDay();
        }

        $connection->display_name = match ($code) {
            'upstox' => 'Upstox Analytics Token / Market Data (NSE Read-Only)',
            'historical_replay' => 'Local Historical Replay Store',
            default => 'Simulated Demo Provider',
        };
        $connection->auth_mode = $validated['auth_mode'];
        $connection->is_enabled = (bool) ($validated['is_enabled'] ?? $connection->is_enabled ?? true);
        $connection->encrypted_credentials_json = $creds;
        $connection->updated_by = Auth::id();
        $connection->owner_user_id = $connection->owner_user_id ?? Auth::id();
        $connection->save();

        return back()->with('status', 'Encrypted provider settings saved cleanly (Analytics Token masked and never logged).');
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
            unset($creds['analytics_token'], $creds['access_token'], $creds['refresh_token']);
            $connection->update([
                'is_enabled' => false,
                'connection_status' => 'DISCONNECTED',
                'encrypted_credentials_json' => $creds,
                'token_expires_at' => null,
                'cooldown_until' => null,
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

    public function testScanner(
        Request $request,
        MarketDataService $marketDataService,
        StrategySignalEvaluator $signalEvaluator,
        VirtualPortfolioService $portfolioService,
        RiskManagementService $riskService,
    ): RedirectResponse {
        $this->authorizeAdmin();

        $portfolio = $portfolioService->getOrCreateDefaultPortfolio(Auth::user());
        $timeframe = (string) $request->input('timeframe', '15m');
        $strategies = \App\Models\TradingStrategy::query()->where('status', 'ACTIVE')->where('is_experimental', false)->get();
        $watchlist = Instrument::query()->active()->watchlist()->orderBy('symbol')->get();

        $evaluated = 0;
        $buy = 0;
        $sell = 0;
        $hold = 0;
        $noData = 0;

        foreach ($strategies as $strategy) {
            $minBars = $signalEvaluator->warmupBarsRequired($strategy);
            foreach ($watchlist as $inst) {
                $feed = $marketDataService->fetchEligibleFeedForPortfolio(
                    portfolio: $portfolio,
                    instrument: $inst,
                    timeframe: $timeframe,
                    minBars: $minBars,
                    asOf: null,
                    validateStaleness: false,
                );
                if (! $feed['ok']) {
                    $noData++;
                    continue;
                }

                try {
                    $sig = $signalEvaluator->evaluate($strategy, $feed['candles'], null, $timeframe);
                    $evaluated++;
                    match (strtoupper((string) $sig['action'])) {
                        'BUY' => $buy++,
                        'SELL' => $sell++,
                        default => $hold++,
                    };
                } catch (Throwable) {
                    $noData++;
                }
            }
        }

        $summary = sprintf(
            'Internal Dry-Run Scanner (%s, Webhooks NOT required): %d evaluations | BUY: %d | SELL: %d | HOLD: %d | Skipped/Insufficient Data: %d.',
            $timeframe,
            $evaluated,
            $buy,
            $sell,
            $hold,
            $noData
        );
        Cache::put('integrations:last_scanner_test', $summary.' (Checked '.Carbon::now('Asia/Kolkata')->format('d M H:i:s IST').')', now()->addDays(7));

        return back()->with('status', $summary);
    }

    public function runDiagnostics(
        ProductionReadinessService $readinessService,
        VirtualPortfolioService $portfolioService,
    ): RedirectResponse {
        $this->authorizeAdmin();

        $portfolio = $portfolioService->getOrCreateDefaultPortfolio(Auth::user());
        $readiness = $readinessService->evaluate($portfolio);
        $nowStr = Carbon::now('Asia/Kolkata')->format('d M Y H:i:s IST');
        Cache::put('integrations:last_diagnostic_at', $nowStr, now()->addDays(7));

        return back()->with('status', sprintf(
            'Safe Readiness Diagnostics completed at %s: %d / %d required gates passing (Optional TradingView webhooks: NOT required).',
            $nowStr,
            $readiness['passed_count'],
            $readiness['total_required']
        ));
    }

    private function authorizeAdmin(): void
    {
        if (! Auth::user()?->isAdmin()) {
            abort(403, 'Only administrators may manage market-data provider credentials and master sync.');
        }
    }
}
