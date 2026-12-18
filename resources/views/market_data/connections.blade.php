@extends('layouts.app')

@section('title', 'Market Data Connection Center')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h3 class="fw-bold mb-0">Market Data Connection Center</h3>
        <div class="text-muted small">
            Authorized NSE read-only market data configuration, encrypted credentials, instrument master sync &amp; quality telemetry.
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('settings.integrations') }}" class="btn btn-primary btn-sm">Analytics Token Wizard &amp; Readiness</a>
        <a href="{{ route('dashboard') }}" class="btn btn-outline-secondary btn-sm">Back to Dashboard</a>
    </div>
</div>

{{-- Provider Health Summary --}}
@php
    $connBadge = match ($health['connection_status']) {
        'CONNECTED' => 'bg-success',
        'TOKEN_EXPIRED', 'ERROR' => 'bg-danger',
        'DISCONNECTED', 'NOT_CONNECTED' => 'bg-warning text-dark',
        default => 'bg-secondary',
    };
@endphp
<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-white border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <h5 class="mb-0 fw-bold">{{ $health['display_name'] }}</h5>
            <span class="badge {{ $connBadge }}">{{ $health['connection_status'] }}</span>
            <span class="badge bg-info-subtle text-info-emphasis border">Feed: {{ $health['feed_mode'] }}</span>
            <span class="badge bg-light text-dark border">Read-Only Data Only (Broker Order Execution Disabled)</span>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="{{ route('market-data.oauth.redirect') }}" class="btn btn-primary btn-sm">Connect via OAuth</a>
            <form method="POST" action="{{ route('market-data.connections.test') }}">
                @csrf
                <button type="submit" class="btn btn-outline-success btn-sm">Test Connection</button>
            </form>
            <form method="POST" action="{{ route('market-data.connections.sync-instruments') }}">
                @csrf
                <button type="submit" class="btn btn-outline-primary btn-sm">Sync NSE Instruments</button>
            </form>
            <form method="POST" action="{{ route('market-data.connections.refresh-quotes') }}">
                @csrf
                <button type="submit" class="btn btn-outline-info btn-sm">Refresh Quotes</button>
            </form>
            <form method="POST" action="{{ route('market-data.connections.disconnect') }}" onsubmit="return confirm('Disconnect Upstox market data feed?');">
                @csrf
                <button type="submit" class="btn btn-outline-danger btn-sm">Disconnect</button>
            </form>
        </div>
    </div>
    <div class="card-body">
        <div class="row g-3 small mono">
            <div class="col-md-3">
                <div class="text-muted">Auth Mode / Token Expiry</div>
                <div class="fw-semibold">{{ strtoupper($health['auth_mode']) }}</div>
                <div class="{{ $health['token_expired'] ? 'text-danger fw-bold' : 'text-muted' }}">
                    Expires: {{ $health['token_expires_at'] ? \Carbon\Carbon::parse($health['token_expires_at'])->timezone('Asia/Kolkata')->format('d M Y, H:i \I\S\T') : 'Not Connected' }}
                </div>
            </div>
            <div class="col-md-3">
                <div class="text-muted">Entitlement &amp; WebSocket Status</div>
                <div class="fw-semibold">{{ $health['entitlement_status'] }}</div>
                <div class="text-muted">WS: {{ $health['websocket_status'] }}</div>
            </div>
            <div class="col-md-3">
                <div class="text-muted">Sync &amp; Candle Freshness</div>
                <div>Last Sync: {{ $health['last_synced_at'] ? \Carbon\Carbon::parse($health['last_synced_at'])->timezone('Asia/Kolkata')->format('d M Y, H:i \I\S\T') : 'Never' }}</div>
                <div>Last Quote: {{ $health['last_quote_at'] ? \Carbon\Carbon::parse($health['last_quote_at'])->timezone('Asia/Kolkata')->format('d M Y, H:i:s \I\S\T') : 'Never' }}</div>
            </div>
            <div class="col-md-3">
                <div class="text-muted">API Errors / Rate Limit / Latency</div>
                <div>Errors: <strong>{{ $health['api_error_count'] }}</strong> &bull; Quality Issues Today: <strong>{{ $health['quality_issues_today'] }}</strong></div>
                <div>Latency: {{ $health['last_latency_ms'] !== null ? $health['last_latency_ms'].' ms' : '—' }} &bull; Cap: {{ $health['capabilities']['rate_limit_per_minute'] }}/min</div>
            </div>
        </div>
        @if ($health['last_error'])
            <div class="alert alert-danger small mt-3 mb-0">
                <strong>Latest Provider Error:</strong> {{ $health['last_error'] }}
            </div>
        @endif
    </div>
</div>

<div class="row g-4 mb-4">
    {{-- Encrypted Credentials Form --}}
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-header bg-white border-bottom py-3">
                <h5 class="mb-0 fw-bold">Encrypted Provider Credentials</h5>
            </div>
            <div class="card-body">
                <form method="POST" action="{{ route('market-data.connections.save') }}" class="small">
                    @csrf
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label fw-semibold">Primary Provider</label>
                            <select name="provider_code" class="form-select form-select-sm">
                                <option value="upstox" @selected($health['provider_code'] === 'upstox')>Upstox API v2 (NSE)</option>
                                <option value="historical_replay" @selected($health['provider_code'] === 'historical_replay')>Historical Replay Store</option>
                                <option value="demo" @selected($health['provider_code'] === 'demo')>Simulated Demo Provider</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-semibold">Auth Method</label>
                            <select name="auth_mode" class="form-select form-select-sm">
                                <option value="analytics_token" @selected($health['auth_mode'] === 'analytics_token')>Upstox Analytics Token (Free 1-Year)</option>
                                <option value="oauth2" @selected($health['auth_mode'] === 'oauth2')>OAuth 2.0 Redirect (Optional)</option>
                                <option value="token" @selected($health['auth_mode'] === 'token')>Manual Read-Only Access Token</option>
                            </select>
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label fw-semibold">Analytics Token (Preferred — 1 Year Validity)</label>
                        <input type="password" name="analytics_token" class="form-control form-control-sm" placeholder="Leave blank to keep stored encrypted token">
                    </div>
                    <div class="mb-2">
                        <label class="form-label fw-semibold">API Client Key / ID</label>
                        <input type="text" name="client_id" class="form-control form-control-sm" placeholder="Leave blank to keep stored encrypted client_id">
                    </div>
                    <div class="mb-2">
                        <label class="form-label fw-semibold">API Client Secret</label>
                        <input type="password" name="client_secret" class="form-control form-control-sm" placeholder="Leave blank to keep stored encrypted secret">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Direct Access Token (Optional if using OAuth Redirect)</label>
                        <input type="password" name="access_token" class="form-control form-control-sm" placeholder="Paste daily read-only token if needed">
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="is_enabled" value="1" id="providerEnabledCheck" @checked($connection?->is_enabled)>
                        <label class="form-check-label" for="providerEnabledCheck">Enable provider for read-only sync &amp; LIVE_MARKET_PAPER quotes</label>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm">Save Encrypted Credentials</button>
                </form>
            </div>
        </div>
    </div>

    {{-- Historical Backfill Form --}}
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-header bg-white border-bottom py-3">
                <h5 class="mb-0 fw-bold">Backfill Historical NSE Candles</h5>
            </div>
            <div class="card-body">
                <form method="POST" action="{{ route('market-data.connections.backfill') }}" class="small">
                    @csrf
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Mapped Watchlist Instrument</label>
                        <select name="instrument_id" class="form-select form-select-sm" required>
                            @foreach ($watchlist as $inst)
                                <option value="{{ $inst->id }}">
                                    {{ $inst->symbol }} — {{ $inst->provider_instrument_id ?: 'UNMAPPED' }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label fw-semibold">Timeframe</label>
                            <select name="timeframe" class="form-select form-select-sm">
                                <option value="1m">1m (1-Minute)</option>
                                <option value="5m">5m</option>
                                <option value="15m" selected>15m</option>
                                <option value="1h">1h</option>
                                <option value="1d">1d (Daily)</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-semibold">Lookback Days (1–365)</label>
                            <input type="number" name="lookback_days" value="30" min="1" max="365" class="form-control form-control-sm" required>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-success btn-sm">Ingest Genuine Historical Candles</button>
                </form>
                <div class="alert alert-light border small mt-3 mb-0">
                    Idempotent source-aware upsert (`is_demo=0`, `source={{ $health['provider_code'] }}`): never overwrites existing synthetic demo bars and automatically rejects invalid/incomplete bars.
                </div>
            </div>
        </div>
    </div>
</div>

{{-- Instrument Master Search & Watchlist Approvals --}}
<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-white border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h5 class="mb-0 fw-bold">NSE Instrument Mappings &amp; Approved Watchlist</h5>
        <form method="GET" action="{{ route('market-data.connections') }}" class="d-flex gap-2">
            <input type="text" name="q" value="{{ $search }}" class="form-control form-control-sm" placeholder="Search symbol/name...">
            <button type="submit" class="btn btn-sm btn-outline-primary">Search</button>
        </form>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
            <tr>
                <th>Symbol</th>
                <th>Name</th>
                <th>ISIN</th>
                <th>Provider Key</th>
                <th class="text-end">Tick / Lot</th>
                <th>Last Synced</th>
                <th class="text-end">Watchlist</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($instruments as $inst)
                <tr>
                    <td class="fw-bold">{{ $inst->symbol }}</td>
                    <td>{{ $inst->name }}</td>
                    <td class="mono">{{ $inst->isin ?? '—' }}</td>
                    <td class="mono">{{ $inst->provider_instrument_id ?? 'Not mapped' }}</td>
                    <td class="text-end mono">{{ number_format((float) $inst->tick_size, 2) }} / {{ $inst->lot_size }}</td>
                    <td class="text-muted">{{ $inst->last_synced_at?->format('d M H:i') ?? '—' }}</td>
                    <td class="text-end">
                        <form method="POST" action="{{ route('market-data.watchlist.toggle', $inst) }}">
                            @csrf
                            <button type="submit" class="btn btn-sm {{ $inst->is_watchlist ? 'btn-success' : 'btn-outline-secondary' }}">
                                {{ $inst->is_watchlist ? 'Approved' : 'Add to Watchlist' }}
                            </button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-center text-muted py-3">No matching NSE instruments found.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

{{-- Recent Sync Runs & Data Quality Logs --}}
<div class="row g-4">
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm rounded-3">
            <div class="card-header bg-white border-bottom py-3">
                <h5 class="mb-0 fw-bold">Recent Ingestion Runs ({{ $syncRuns->count() }})</h5>
            </div>
            <div class="table-responsive">
                <table class="table table-sm mb-0 small">
                    <thead class="table-light">
                    <tr>
                        <th>Time</th>
                        <th>Type</th>
                        <th>Status</th>
                        <th class="text-end">Fetched / Upserted / Rej</th>
                        <th>Note</th>
                    </tr>
                    </thead>
                    <tbody>
                    @forelse ($syncRuns as $run)
                        <tr>
                            <td class="text-muted mono">{{ $run->started_at->format('d M H:i') }}</td>
                            <td>{{ $run->sync_type }} {{ $run->timeframe }}</td>
                            <td><span class="badge {{ $run->status === 'OK' ? 'bg-success' : 'bg-warning text-dark' }}">{{ $run->status }}</span></td>
                            <td class="text-end mono">{{ $run->records_fetched }} / {{ $run->records_upserted }} / {{ $run->records_rejected }}</td>
                            <td class="text-danger">{{ $run->error_message }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-center text-muted py-3">No sync runs executed yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm rounded-3">
            <div class="card-header bg-white border-bottom py-3">
                <h5 class="mb-0 fw-bold">Data Quality Quarantine Logs ({{ $qualityLogs->count() }})</h5>
            </div>
            <div class="table-responsive">
                <table class="table table-sm mb-0 small">
                    <thead class="table-light">
                    <tr>
                        <th>Time</th>
                        <th>Symbol</th>
                        <th>Code</th>
                        <th>Reason</th>
                    </tr>
                    </thead>
                    <tbody>
                    @forelse ($qualityLogs as $ql)
                        <tr>
                            <td class="text-muted mono">{{ $ql->detected_at->format('d M H:i:s') }}</td>
                            <td class="fw-semibold">{{ $ql->symbol ?? '—' }}</td>
                            <td><code class="text-danger">{{ $ql->rejection_code }}</code></td>
                            <td>{{ $ql->reason }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-center text-muted py-3">No malformed or rejected market payloads recorded.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
