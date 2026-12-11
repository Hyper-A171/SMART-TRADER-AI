<?php

namespace App\Http\Controllers;

use App\Jobs\BackfillWatchlistCandlesJob;
use App\Jobs\QueueHealthDiagnosticJob;
use App\Models\AutomationHeartbeat;
use App\Models\Instrument;
use App\Models\MarketDataProviderConnection;
use App\Models\MarketDataQualityLog;
use App\Models\MarketDataSyncRun;
use App\Models\MarketQuote;
use App\Models\TradingStrategy;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
        $schedBeat = Schema::hasTable('automation_heartbeats')
            ? AutomationHeartbeat::query()->where('runner_key', 'monitor')->first()
            : null;
        $syncBeat = Schema::hasTable('automation_heartbeats')
            ? AutomationHeartbeat::query()->where('runner_key', 'market_data_sync')->first()
            : null;
        $workerBeat = Schema::hasTable('automation_heartbeats')
            ? AutomationHeartbeat::query()->where('runner_key', 'queue_worker')->first()
            : null;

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
            'schedBeat' => $schedBeat,
            'syncBeat' => $syncBeat,
            'workerBeat' => $workerBeat,
            'dbDriver' => DB::connection()->getDriverName(),
            'autoSyncEnabled' => (bool) config('trading.market_data.auto_sync_enabled', false),
            'batchStatus' => Cache::get('integrations:backfill_batch_latest'),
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
            $connection->last_authenticated_at = Carbon::now(config('app.timezone', 'UTC'));
            $connection->token_warning_sent_at = null;
            $connection->cooldown_until = null;
            $expiresIst = ! empty($validated['token_expires_at'])
                ? Carbon::createFromFormat('Y-m-d', Carbon::parse((string) $validated['token_expires_at'])->format('Y-m-d'), 'Asia/Kolkata')->endOfDay()
                : ($this->extractJwtExpiryIst($newAnalyticsToken)
                    ?? Carbon::now('Asia/Kolkata')->addDays((int) config('trading.market_data.upstox.analytics_token_validity_days', 365))->endOfDay());
            $connection->token_expires_at = $expiresIst->copy()->timezone(config('app.timezone', 'UTC'));
            $connection->connection_status = 'CONNECTED';
        } elseif ($newAccessToken !== '') {
            $creds['access_token'] = $newAccessToken;
            $connection->last_authenticated_at = Carbon::now(config('app.timezone', 'UTC'));
            $connection->cooldown_until = null;
            $expiresIst = ! empty($validated['token_expires_at'])
                ? Carbon::createFromFormat('Y-m-d', Carbon::parse((string) $validated['token_expires_at'])->format('Y-m-d'), 'Asia/Kolkata')->endOfDay()
                : Carbon::now('Asia/Kolkata')->addDay()->setTime(3, 30, 0);
            $connection->token_expires_at = $expiresIst->copy()->timezone(config('app.timezone', 'UTC'));
            $connection->connection_status = 'CONNECTED';
        } elseif (! empty($validated['token_expires_at'])) {
            $expiresIst = Carbon::createFromFormat('Y-m-d', Carbon::parse((string) $validated['token_expires_at'])->format('Y-m-d'), 'Asia/Kolkata')->endOfDay();
            $connection->token_expires_at = $expiresIst->copy()->timezone(config('app.timezone', 'UTC'));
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

    public function backfillAll(
        Request $request,
        MarketDataHealthService $healthService,
    ): RedirectResponse {
        $this->authorizeAdmin();

        $validated = $request->validate([
            'timeframe' => ['required', 'string', Rule::in(MarketDataService::SUPPORTED_TIMEFRAMES)],
            'lookback_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $connection = $healthService->getPrimaryConnection();
        if ($connection === null || ! $connection->isConnectedAndUsable()) {
            return back()->withErrors(['provider' => 'Provider is disconnected or token expired; connect before queuing batch backfill.']);
        }

        $timeframe = $validated['timeframe'];
        $lookback = (int) ($validated['lookback_days'] ?? ($timeframe === '1d' ? 90 : 30));
        $watchlist = Instrument::query()
            ->active()
            ->watchlist()
            ->whereNotNull('provider_instrument_id')
            ->orderBy('symbol')
            ->get();

        if ($watchlist->isEmpty()) {
            return back()->withErrors(['provider' => 'No mapped watchlist instruments found. Click Sync NSE Instruments first.']);
        }

        $batchId = (string) Str::uuid();
        Cache::put('integrations:backfill_batch_latest', [
            'batch_id' => $batchId,
            'status' => 'QUEUED',
            'timeframe' => $timeframe,
            'lookback_days' => $lookback,
            'total_instruments' => $watchlist->count(),
            'completed_instruments' => 0,
            'candles_upserted' => 0,
            'candles_rejected' => 0,
            'failed_instruments' => [],
            'started_at_ist' => Carbon::now('Asia/Kolkata')->format('d M Y, H:i:s \I\S\T'),
            'finished_at_ist' => null,
        ], now()->addDays(2));

        foreach ($watchlist as $index => $inst) {
            BackfillWatchlistCandlesJob::dispatch(
                instrumentId: $inst->id,
                timeframe: $timeframe,
                lookbackDays: $lookback,
                batchId: $batchId,
                actorId: Auth::id(),
            )->delay(now()->addSeconds($index * 2));
        }

        return back()->with('status', sprintf(
            'Queued batch %s historical backfill (%dd lookback) for %d mapped watchlist instrument(s). Ensure queue:work is running to process jobs.',
            $timeframe,
            $lookback,
            $watchlist->count()
        ));
    }

    public function retryFailedBackfill(MarketDataHealthService $healthService): RedirectResponse
    {
        $this->authorizeAdmin();

        $connection = $healthService->getPrimaryConnection();
        if ($connection === null || ! $connection->isConnectedAndUsable()) {
            return back()->withErrors(['provider' => 'Provider must be connected before retrying failed instruments.']);
        }

        $prev = Cache::get('integrations:backfill_batch_latest');
        $failed = is_array($prev['failed_instruments'] ?? null) ? $prev['failed_instruments'] : [];
        if ($failed === []) {
            return back()->with('status', 'No failed instruments recorded in the latest batch.');
        }

        $timeframe = (string) ($prev['timeframe'] ?? '15m');
        $lookback = (int) ($prev['lookback_days'] ?? 30);
        $batchId = (string) Str::uuid();

        Cache::put('integrations:backfill_batch_latest', [
            'batch_id' => $batchId,
            'status' => 'QUEUED',
            'timeframe' => $timeframe,
            'lookback_days' => $lookback,
            'total_instruments' => count($failed),
            'completed_instruments' => 0,
            'candles_upserted' => 0,
            'candles_rejected' => 0,
            'failed_instruments' => [],
            'started_at_ist' => Carbon::now('Asia/Kolkata')->format('d M Y, H:i:s \I\S\T'),
            'finished_at_ist' => null,
        ], now()->addDays(2));

        foreach (array_values($failed) as $idx => $entry) {
            BackfillWatchlistCandlesJob::dispatch(
                instrumentId: (int) $entry['instrument_id'],
                timeframe: $timeframe,
                lookbackDays: $lookback,
                batchId: $batchId,
                actorId: Auth::id(),
            )->delay(now()->addSeconds($idx * 2));
        }

        return back()->with('status', sprintf('Re-queued %d failed instrument(s) for %s backfill.', count($failed), $timeframe));
    }

    public function dispatchQueueDiagnostic(): RedirectResponse
    {
        $this->authorizeAdmin();

        $diagnosticId = (string) Str::uuid();
        $dispatchedAt = Carbon::now();
        $tz = (string) config('trading.timezone', 'Asia/Kolkata');

        $beat = AutomationHeartbeat::query()->firstOrNew(['runner_key' => 'queue_worker']);
        $prevSummary = is_array($beat->last_summary_json) ? $beat->last_summary_json : [];
        $beat->status = $beat->last_finished_at !== null ? $beat->status : 'PENDING_WORKER';
        $beat->last_summary_json = array_merge($prevSummary, [
            'latest_dispatched_id' => $diagnosticId,
            'latest_dispatched_at_ist' => $dispatchedAt->copy()->timezone($tz)->format('d M Y, H:i:s \I\S\T'),
        ]);
        $beat->save();

        QueueHealthDiagnosticJob::dispatch($diagnosticId, $dispatchedAt->toIso8601String(), 'admin-ui');

        return back()->with('status', sprintf(
            'Dispatched QueueHealthDiagnosticJob [%s] onto "%s" queue. Active queue:work will pick it up and update Worker Health.',
            $diagnosticId,
            (string) config('queue.default')
        ));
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
        $strategies = TradingStrategy::query()->where('status', 'ACTIVE')->where('is_experimental', false)->get();
        $watchlist = Instrument::query()->active()->watchlist()->orderBy('symbol')->get();

        $evaluated = 0;
        $buy = 0;
        $sell = 0;
        $hold = 0;
        $noData = 0;

        $skippedDetails = [];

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
                    if (count($skippedDetails) < 5) {
                        $skippedDetails[] = $inst->symbol.': '.$feed['reason'];
                    }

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
                } catch (Throwable $e) {
                    $noData++;
                    if (count($skippedDetails) < 5) {
                        $skippedDetails[] = $inst->symbol.': '.$e->getMessage();
                    }
                }
            }
        }

        $summary = sprintf(
            'Internal Dry-Run Scanner (%s, Webhooks NOT required, 0 orders created): %d evaluations | BUY: %d | SELL: %d | HOLD: %d | Skipped/Insufficient Data: %d.%s',
            $timeframe,
            $evaluated,
            $buy,
            $sell,
            $hold,
            $noData,
            $skippedDetails !== [] ? ' Notes: '.implode(' | ', $skippedDetails) : ''
        );
        Cache::put('integrations:last_scanner_test', $summary.' (Checked '.Carbon::now('Asia/Kolkata')->format('d M Y, H:i:s \I\S\T').')', now()->addDays(7));

        return back()->with('status', $summary);
    }

    public function runDiagnostics(
        ProductionReadinessService $readinessService,
        VirtualPortfolioService $portfolioService,
    ): RedirectResponse {
        $this->authorizeAdmin();

        $portfolio = $portfolioService->getOrCreateDefaultPortfolio(Auth::user());
        $readiness = $readinessService->evaluate($portfolio);
        $nowStr = Carbon::now('Asia/Kolkata')->format('d M Y, H:i:s \I\S\T');
        Cache::put('integrations:last_diagnostic_at', $nowStr, now()->addDays(7));

        return back()->with('status', sprintf(
            'Safe Readiness Diagnostics completed at %s: %d / %d required gates passing (%d / %d technical gates ready; Optional TradingView webhooks: NOT required).',
            $nowStr,
            $readiness['passed_count'],
            $readiness['total_required'],
            $readiness['technical_passed_count'],
            $readiness['technical_total']
        ));
    }

    /**
     * Extract non-secret JWT `exp` claim timestamp in IST when user leaves explicit expiry blank.
     */
    private function extractJwtExpiryIst(string $token): ?Carbon
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || $parts[1] === '') {
            return null;
        }

        $b64 = strtr($parts[1], '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad > 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }

        $decoded = base64_decode($b64, true);
        if ($decoded === false) {
            return null;
        }

        $payload = json_decode($decoded, true);
        if (! is_array($payload) || ! isset($payload['exp']) || ! is_numeric($payload['exp'])) {
            return null;
        }

        return Carbon::createFromTimestamp((int) $payload['exp'], 'Asia/Kolkata');
    }

    private function authorizeAdmin(): void
    {
        if (! Auth::user()?->isAdmin()) {
            abort(403, 'Only administrators may manage market-data provider credentials and master sync.');
        }
    }
}
