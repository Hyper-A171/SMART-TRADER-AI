@extends('layouts.app')

@section('title', 'Free-First Integration Setup Center')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h3 class="fw-bold mb-0">Free-First Integration Setup &amp; Production Readiness Center</h3>
        <div class="text-muted small">
            Mandatory API Budget: <strong>₹0</strong> &bull; Preferred Auth: <strong>Upstox Analytics Token (1-Year Read-Only, No Static IP Needed)</strong> &bull; Access Mode: <strong>{{ $health['access_mode'] ?? 'OWNER_ONLY' }}</strong>
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('market-data.connections') }}" class="btn btn-outline-primary btn-sm">Instrument Mapping &amp; Logs</a>
        <a href="{{ route('automation.logs') }}" class="btn btn-outline-secondary btn-sm">View Agent Logs</a>
        <a href="{{ route('dashboard') }}" class="btn btn-outline-dark btn-sm">Back to Dashboard</a>
    </div>
</div>

{{-- Safety & Licensing Banners --}}
<div class="alert alert-success py-2 small mb-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
    <div>
        <strong>FREE-FIRST ARCHITECTURE ACTIVE:</strong>
        Upstox Analytics Token &rarr; Laravel Validation &rarr; MySQL Storage &rarr; Technical Indicators &rarr; Internal Strategy Engine &rarr; Paper Execution &amp; Lightweight Charts™.
        <strong>No TradingView paid subscription or API key required.</strong>
    </div>
    <span class="badge bg-dark">PAPER TRADING ONLY (REAL BROKER DISABLED)</span>
</div>

@if (! empty($health['token_expired']))
    <div class="alert alert-danger py-2 small mb-3">
        <strong>ACTION REQUIRED — UPSTOX TOKEN EXPIRED:</strong> Generate a replacement read-only Analytics Token from Upstox Developer Apps and save it below.
    </div>
@elseif (! empty($health['is_expiring_soon']))
    <div class="alert alert-warning py-2 small mb-3">
        <strong>TOKEN EXPIRING SOON ({{ $health['days_until_expiry'] }} day(s) remaining):</strong> Plan replacement before {{ \Carbon\Carbon::parse($health['token_expires_at'])->timezone('Asia/Kolkata')->format('d M Y') }}.
    </div>
@endif

{{-- Backend-Enforced Production Readiness Scorecard --}}
<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-white border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex align-items-center gap-2">
            <h5 class="mb-0 fw-bold">Production Readiness Gate</h5>
            <span class="badge {{ $readiness['is_ready'] ? 'bg-success' : 'bg-warning text-dark' }}">
                {{ $readiness['passed_count'] }} / {{ $readiness['total_required'] }} Required Gates Passed
            </span>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <form method="POST" action="{{ route('settings.integrations.diagnostics') }}" class="m-0">
                @csrf
                <button type="submit" class="btn btn-outline-primary btn-sm">Run Safe Diagnostics</button>
            </form>
            <form method="POST" action="{{ route('settings.integrations.test-scanner') }}" class="m-0">
                @csrf
                <button type="submit" class="btn btn-outline-success btn-sm">Test Internal Scanner (Dry-Run)</button>
            </form>
        </div>
    </div>
    <div class="card-body">
        @if ($lastDiagnosticAt)
            <div class="small text-muted mb-2 mono">Last Safe Diagnostic Run: <strong>{{ $lastDiagnosticAt }}</strong></div>
        @endif
        @if ($lastScannerTest)
            <div class="alert alert-info py-2 small mb-3 mono">{{ $lastScannerTest }}</div>
        @endif
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0 small">
                <thead class="table-light">
                <tr>
                    <th>Gate / Subsystem</th>
                    <th>Status</th>
                    <th>Verification Evidence</th>
                    <th>Required Action</th>
                </tr>
                </thead>
                <tbody>
                @foreach ($readiness['checks'] as $chk)
                    @php
                        $gateClass = match ($chk['status']) {
                            'PASS' => 'bg-success',
                            'OPTIONAL_NOT_REQUIRED' => 'bg-info text-dark',
                            'PARTIAL' => 'bg-warning text-dark',
                            'BLOCKED' => 'bg-danger',
                            default => 'bg-secondary',
                        };
                    @endphp
                    <tr>
                        <td class="fw-semibold">{{ $chk['label'] }}</td>
                        <td><span class="badge {{ $gateClass }}">{{ $chk['status'] }}</span></td>
                        <td>{{ $chk['detail'] }}</td>
                        <td class="text-muted">{{ $chk['action'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="row g-4 mb-4">
    {{-- Upstox Analytics Token & Connection Configuration --}}
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                <h5 class="mb-0 fw-bold">Upstox Analytics Token Configuration</h5>
                <span class="badge {{ $health['is_usable'] ? 'bg-success' : 'bg-warning text-dark' }}">{{ $health['connection_status'] }}</span>
            </div>
            <div class="card-body">
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <form method="POST" action="{{ route('market-data.connections.test') }}">
                        @csrf
                        <button type="submit" class="btn btn-success btn-sm">Test Connection</button>
                    </form>
                    <form method="POST" action="{{ route('market-data.connections.sync-instruments') }}">
                        @csrf
                        <button type="submit" class="btn btn-outline-primary btn-sm">Sync NSE Instruments</button>
                    </form>
                    <form method="POST" action="{{ route('market-data.connections.refresh-quotes') }}">
                        @csrf
                        <button type="submit" class="btn btn-outline-info btn-sm">Refresh Quotes</button>
                    </form>
                    <form method="POST" action="{{ route('market-data.connections.disconnect') }}">
                        @csrf
                        <button type="submit" class="btn btn-outline-danger btn-sm">Disconnect</button>
                    </form>
                </div>

                <form method="POST" action="{{ route('market-data.connections.save') }}" class="small">
                    @csrf
                    <input type="hidden" name="provider_code" value="upstox">
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Authentication Method</label>
                        <select name="auth_mode" id="authModeSelect" class="form-select form-select-sm">
                            <option value="analytics_token" @selected(($health['auth_mode'] ?? 'analytics_token') === 'analytics_token')>
                                Upstox Analytics Token (Recommended — Free, 1-Year, Read-Only, No Static IP)
                            </option>
                            <option value="oauth2" @selected(($health['auth_mode'] ?? '') === 'oauth2')>
                                Optional Upstox OAuth 2.0 Daily Login
                            </option>
                            <option value="token" @selected(($health['auth_mode'] ?? '') === 'token')>
                                Manual Daily Access Token
                            </option>
                        </select>
                    </div>

                    <div class="mb-2">
                        <label class="form-label fw-semibold">Analytics Token (Encrypted DB Storage — Leave blank to keep existing valid token)</label>
                        <input type="password" name="analytics_token" autocomplete="off" class="form-control form-control-sm" placeholder="Paste read-only Upstox Analytics Token (never exposed back in UI)">
                    </div>

                    <div class="row g-2 mb-2">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Token Expiry Date (Defaults to +1 Year)</label>
                            <input type="date" name="token_expires_at" value="{{ $connection?->token_expires_at?->timezone('Asia/Kolkata')->format('Y-m-d') }}" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-6 d-flex align-items-end">
                            <div class="form-check mb-1">
                                <input class="form-check-input" type="checkbox" name="replace_token" value="1" id="replaceTokenCheck">
                                <label class="form-check-label" for="replaceTokenCheck">Replace Existing Valid Token</label>
                            </div>
                        </div>
                    </div>

                    <details class="mb-3 border rounded p-2 bg-light">
                        <summary class="fw-semibold" style="cursor: pointer;">Optional OAuth API Key / Secret (Not Required for Analytics Token)</summary>
                        <div class="mt-2">
                            <div class="mb-2">
                                <label class="form-label mb-1">API Key (Optional)</label>
                                <input type="text" name="client_id" class="form-control form-control-sm" placeholder="Only needed if using OAuth 2.0 daily login">
                            </div>
                            <div class="mb-2">
                                <label class="form-label mb-1">API Secret (Optional)</label>
                                <input type="password" name="client_secret" class="form-control form-control-sm" placeholder="Only needed if using OAuth 2.0 daily login">
                            </div>
                            <a href="{{ route('market-data.oauth.redirect') }}" class="btn btn-outline-secondary btn-sm">Connect via Optional OAuth Redirect</a>
                        </div>
                    </details>

                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="is_enabled" value="1" id="upstoxEnableCheck" @checked($connection?->is_enabled ?? true)>
                        <label class="form-check-label fw-semibold" for="upstoxEnableCheck">Enable Upstox Read-Only Market Data Sync</label>
                    </div>

                    <button type="submit" class="btn btn-primary btn-sm fw-semibold">Save Token Securely</button>
                </form>

                <hr>
                <div class="row g-2 small mono text-muted">
                    <div class="col-6">Last Sync: <strong>{{ $health['last_synced_at'] ? \Carbon\Carbon::parse($health['last_synced_at'])->timezone('Asia/Kolkata')->format('d M H:i IST') : 'Never' }}</strong></div>
                    <div class="col-6">Last Quote: <strong>{{ $health['last_quote_at'] ? \Carbon\Carbon::parse($health['last_quote_at'])->timezone('Asia/Kolkata')->format('d M H:i:s IST') : 'Never' }}</strong></div>
                    <div class="col-6">Latency: <strong>{{ $health['last_latency_ms'] !== null ? $health['last_latency_ms'].' ms' : '—' }}</strong></div>
                    <div class="col-6">Errors / Mode: <strong>{{ $health['api_error_count'] }} / {{ $health['feed_mode'] }}</strong></div>
                </div>
                @if ($health['last_error'])
                    <div class="alert alert-danger py-2 small mt-2 mb-0">
                        <strong>Latest Provider Error:</strong> {{ $health['last_error'] }}
                    </div>
                @endif
            </div>
        </div>
    </div>

    {{-- Beginner-Friendly 13-Step Setup Wizard --}}
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-header bg-white border-bottom py-3">
                <h5 class="mb-0 fw-bold">Beginner-Friendly Analytics Token Setup Wizard (13 Steps)</h5>
            </div>
            <div class="card-body small">
                <ol class="mb-3 ps-3" style="line-height: 1.55;">
                    <li>Sign in to the Upstox account (<a href="https://account.upstox.com" target="_blank" rel="noopener">Upstox Account</a>).</li>
                    <li>Open the Upstox Developer Apps page (<a href="https://account.upstox.com/developer/apps" target="_blank" rel="noopener">Developer Apps Console</a>).</li>
                    <li>Navigate to the <strong>Analytics</strong> tab.</li>
                    <li>Click <strong>Generate Token</strong>.</li>
                    <li>Confirm token generation (only 1 active Analytics Token per account; generating a new one invalidates the old one).</li>
                    <li>Copy the generated <strong>Analytics Token</strong> immediately.</li>
                    <li>Return to Smart Trader AI (this page: <code>/settings/integrations</code>).</li>
                    <li>Paste the token into the secure <strong>Analytics Token</strong> field on the left.</li>
                    <li>Click <strong>Save Token Securely</strong> (stored encrypted in MySQL; expires in ~1 year, no static IP needed for market data).</li>
                    <li>Click <strong>Test Connection</strong> and confirm green <code>CONNECTED</code> status.</li>
                    <li>Click <strong>Sync NSE Instruments</strong> to map your NSE watchlist symbols.</li>
                    <li>Use the Backfill panel below to download historical <code>15m</code> &amp; <code>1d</code> market data.</li>
                    <li>Click <strong>Refresh Quotes</strong> &amp; open the Dashboard to verify market-data freshness and Lightweight Charts™ rendering.</li>
                </ol>
                <div class="alert alert-light border py-2 mb-2">
                    <strong>Official Documentation Links:</strong>
                    <a href="https://upstox.com/developer/api-documentation/analytics-token/" target="_blank" rel="noopener">Analytics Token</a> &bull;
                    <a href="https://upstox.com/developer/api-documentation/" target="_blank" rel="noopener">API Docs</a> &bull;
                    <a href="https://upstox.com/developer/api-documentation/api-usage-policy/" target="_blank" rel="noopener">Usage Policy</a> &bull;
                    <a href="https://upstox.com/developer/api-documentation/rate-limiting/" target="_blank" rel="noopener">Rate Limits</a>
                </div>
                <div class="alert alert-warning py-2 mb-0">
                    <strong>Private Usage Notice:</strong> Your Analytics Token is licensed strictly for private single-owner analytical/paper usage (<code>OWNER_ONLY</code> enforced in backend). Do not share your token or redistribute Upstox data publicly.
                </div>
            </div>
        </div>
    </div>
</div>

{{-- Subsystems Row: Historical Backfill + Charts/Signal Engine + Optional TradingView --}}
<div class="row g-4 mb-4">
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-header bg-white border-bottom py-3">
                <h5 class="mb-0 fw-bold">Historical Candle Backfill</h5>
            </div>
            <div class="card-body small">
                <form method="POST" action="{{ route('market-data.connections.backfill') }}">
                    @csrf
                    <div class="mb-2">
                        <label class="form-label fw-semibold">Mapped Watchlist Instrument</label>
                        <select name="instrument_id" class="form-select form-select-sm" required>
                            @foreach ($watchlist as $inst)
                                <option value="{{ $inst->id }}">{{ $inst->symbol }} — {{ $inst->provider_instrument_id ?: 'UNMAPPED' }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label fw-semibold">Timeframe</label>
                            <select name="timeframe" class="form-select form-select-sm">
                                <option value="1m">1m</option>
                                <option value="5m">5m</option>
                                <option value="15m" selected>15m</option>
                                <option value="1h">1h</option>
                                <option value="1d">1d</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-semibold">Lookback Days</label>
                            <input type="number" name="lookback_days" value="30" min="1" max="365" class="form-control form-control-sm" required>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-success btn-sm w-100">Download Historical Candles</button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-header bg-white border-bottom py-3">
                <h5 class="mb-0 fw-bold">Free Charting &amp; Internal Signal Engine</h5>
            </div>
            <div class="card-body small">
                <p class="mb-2"><strong>Charting:</strong> <span class="badge bg-success">TradingView Lightweight Charts™ (Free / Apache-2.0)</span> with Chart.js fallback.</p>
                <p class="mb-2"><strong>Signal Engine:</strong> Laravel <code>StrategySignalEvaluator</code> (EMA 9/21 + RSI Momentum, Bollinger Mean Reversion, SMA + ADX Breakout) computes all BUY/SELL/HOLD decisions independently from backend candles.</p>
                <p class="mb-0 text-muted">Zero TradingView login, zero TradingView API key, zero paid chart subscriptions required.</p>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                <h5 class="mb-0 fw-bold">Optional Advanced Integration</h5>
                <span class="badge bg-info text-dark">OPTIONAL / NOT REQUIRED</span>
            </div>
            <div class="card-body small">
                <p class="mb-2"><strong>TradingView External Webhooks:</strong> {{ ($tvConnection?->is_enabled ?? config('trading.webhook.enabled', false)) ? 'Enabled' : 'Disabled by Default' }} &bull; Shadow Mode: <strong>{{ config('trading.webhook.shadow_mode', true) ? 'ON' : 'OFF' }}</strong></p>
                <p class="mb-3 text-muted">Requires a paid TradingView plan only if you choose to send external Pine Script webhooks. Core Free-First paper trading works completely without it.</p>
                <a href="{{ route('tradingview.index') }}" class="btn btn-outline-secondary btn-sm">Open Optional TradingView Settings</a>
            </div>
        </div>
    </div>
</div>

{{-- Hostinger Cron, Queue & Verification Summary --}}
<div class="card border-0 shadow-sm rounded-3">
    <div class="card-header bg-white border-bottom py-3">
        <h5 class="mb-0 fw-bold">Database, Scheduler &amp; Hostinger Verification Commands</h5>
    </div>
    <div class="card-body small">
        <div class="row g-3">
            <div class="col-md-6">
                <div class="fw-semibold mb-1">Hostinger Production Cron &amp; Worker Commands</div>
                <pre class="bg-light border rounded p-2 mb-0"><code>* * * * * cd /path/to/smart-trader-ai &amp;&amp; php artisan schedule:run &gt;&gt; /dev/null 2&gt;&amp;1
php artisan queue:work --stop-when-empty
php artisan trading:sync-market-data --mode=quotes
php artisan trading:monitor-positions</code></pre>
            </div>
            <div class="col-md-6">
                <div class="fw-semibold mb-1">Host MySQL Concurrency &amp; Pint Style Verification</div>
                <pre class="bg-light border rounded p-2 mb-0"><code>php artisan test --group=mysql-concurrency
php artisan test
php vendor/bin/pint --test</code></pre>
            </div>
        </div>
    </div>
</div>
@endsection
