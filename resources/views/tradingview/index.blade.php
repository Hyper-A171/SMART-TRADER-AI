@extends('layouts.app')

@section('title', 'TradingView Integration & Cross-Validation')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h3 class="fw-bold mb-0">TradingView Integration &amp; Webhook Cross-Validation</h3>
        <div class="text-muted small">
            Shadow-first external alert verification reconciled against authorized backend NSE data &amp; risk rules.
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        @if (Auth::user()?->isAdmin())
            <a href="{{ route('settings.integrations') }}" class="btn btn-outline-primary btn-sm">Free-First Integrations Center</a>
        @endif
        <a href="{{ route('dashboard') }}" class="btn btn-outline-secondary btn-sm">Back to Dashboard</a>
    </div>
</div>

@if (session('tv_rotated_secret') && Auth::user()?->isAdmin())
    <div class="alert alert-warning border-warning shadow-sm small mb-4">
        <div class="fw-bold mb-1">One-Time Rotated TradingView Webhook Secret (Shown Once)</div>
        <code class="d-block p-2 bg-dark text-white rounded small mono">{{ session('tv_rotated_secret') }}</code>
        <div class="text-muted mt-1">Copy this secret into your TradingView Alert webhook JSON payload immediately. It will not be displayed again.</div>
    </div>
@endif

<div class="alert alert-info py-2 small mb-4">
    <strong>OPTIONAL ADVANCED INTEGRATION (NOT REQUIRED):</strong> TradingView Pine Script alert webhooks require a paid TradingView plan. Smart Trader AI's Free-First core architecture (<strong>Upstox Analytics Token + Lightweight Charts™ + Internal Laravel Strategy Engine</strong>) runs completely independently at ₹0 additional cost with webhooks disabled.
</div>

{{-- Status & Telemetry Cards --}}
<div class="row g-3 mb-4 small">
    <div class="col-md-3">
        <div class="kpi-card p-3 h-100">
            <div class="kpi-label">Webhook Endpoint Status</div>
            <div class="mt-1">
                <span class="badge {{ $webhookEnabled ? 'bg-success' : 'bg-secondary' }}">{{ $webhookEnabled ? 'ENABLED' : 'DISABLED' }}</span>
                <span class="badge {{ $shadowMode ? 'bg-info text-dark' : 'bg-warning text-dark' }}">{{ $shadowMode ? 'SHADOW MODE (SAFE)' : 'LIVE PAPER CROSS-EXEC' }}</span>
            </div>
            <div class="text-muted mono mt-2 text-break" id="tvWebhookUrlText">{{ $webhookUrl }}</div>
            <button type="button" class="btn btn-outline-secondary btn-sm mt-2" data-copy-target="#tvWebhookUrlText">Copy Webhook URL</button>
        </div>
    </div>
    <div class="col-md-3">
        <div class="kpi-card p-3 h-100">
            <div class="kpi-label">Webhook Authentication</div>
            <div class="fw-bold mt-1">{{ $authMode }}</div>
            <div class="{{ $hasSecret ? 'text-success' : 'text-danger' }} small">
                Secret: {{ $hasSecret ? 'Configured (Encrypted / Masked)' : 'Missing Secret' }}
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="kpi-card p-3 h-100">
            <div class="kpi-label">{{ Auth::user()?->isAdmin() ? 'Accepted / Rejected / Dup Events' : 'Your Cross-Validated Signals' }}</div>
            @if (Auth::user()?->isAdmin())
                <div class="kpi-value mono">{{ $counts['accepted'] }} / {{ $counts['rejected'] }} / {{ $counts['duplicate'] }}</div>
                <div class="text-muted">Last Alert: {{ $lastEvent?->received_at?->timezone('Asia/Kolkata')->format('d M H:i:s') ?? 'Never' }} IST</div>
            @else
                <div class="kpi-value mono">{{ $signals->total() }} Signal(s)</div>
                <div class="text-muted">Global webhook logs are restricted to administrators.</div>
            @endif
        </div>
    </div>
    <div class="col-md-3">
        <div class="kpi-card p-3 h-100">
            <div class="kpi-label">Signal Agreements vs Disagreements</div>
            <div class="kpi-value mono">{{ $counts['agreed'] }} Agreed / {{ $counts['disagreed'] }} Disagreed</div>
            <div class="text-danger small">{{ $lastError ? \Illuminate\Support\Str::limit($lastError->rejection_reason ?? $lastError->error_message, 55) : 'No errors' }}</div>
        </div>
    </div>
</div>

@if (Auth::user()?->isAdmin())
<div class="row g-4 mb-4">
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-header bg-white border-bottom py-3">
                <h5 class="mb-0 fw-bold">Admin Webhook Controls &amp; Secret Rotation</h5>
            </div>
            <div class="card-body small">
                <form method="POST" action="{{ route('tradingview.settings') }}">
                    @csrf
                    <div class="mb-2">
                        <label class="form-label fw-semibold">Authentication Architecture</label>
                        <select name="auth_mode" class="form-select form-select-sm">
                            <option value="NATIVE_SECRET" @selected($authMode === 'NATIVE_SECRET')>NATIVE_SECRET (TradingView Alert JSON Secret + Optional IP Allowlist)</option>
                            <option value="HMAC_RELAY" @selected($authMode === 'HMAC_RELAY')>HMAC_RELAY (Signed Relay Headers X-Webhook-Signature / Timestamp / Nonce)</option>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label fw-semibold">Webhook Shared Secret (masked once saved)</label>
                        <input type="password" name="webhook_secret" class="form-control form-control-sm" placeholder="Enter >= 12 chars or check Rotate below">
                    </div>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" name="rotate_secret" value="1" id="rotateSecret">
                        <label class="form-check-label" for="rotateSecret">Generate &amp; rotate random 32-character secret now</label>
                    </div>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" name="is_enabled" value="1" id="tvEnabled" @checked($webhookEnabled)>
                        <label class="form-check-label" for="tvEnabled">Enable POST /api/webhooks/tradingview ingestion</label>
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="shadow_mode" value="1" id="tvShadow" @checked($shadowMode)>
                        <label class="form-check-label" for="tvShadow">Keep Shadow Mode Active (Recommended: cross-validate &amp; log without order execution)</label>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm">Save Webhook Settings</button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-header bg-white border-bottom py-3">
                <h5 class="mb-0 fw-bold">Test Cross-Validation Pipeline (Admin)</h5>
            </div>
            <div class="card-body small">
                <form method="POST" action="{{ route('tradingview.test-webhook') }}" class="row g-2">
                    @csrf
                    <div class="col-4">
                        <label class="form-label fw-semibold">Symbol</label>
                        <input type="text" name="symbol" value="NHPC" class="form-control form-control-sm" required>
                    </div>
                    <div class="col-8">
                        <label class="form-label fw-semibold">Strategy Code</label>
                        <input type="text" name="strategy_code" value="EMA_RSI_MOMENTUM" class="form-control form-control-sm" required>
                    </div>
                    <div class="col-4">
                        <label class="form-label fw-semibold">Timeframe</label>
                        <select name="timeframe" class="form-select form-select-sm">
                            <option value="15m">15m</option>
                            <option value="1d">1d</option>
                        </select>
                    </div>
                    <div class="col-4">
                        <label class="form-label fw-semibold">Action</label>
                        <select name="action" class="form-select form-select-sm">
                            <option value="BUY">BUY</option>
                            <option value="SELL">SELL</option>
                            <option value="HOLD">HOLD</option>
                        </select>
                    </div>
                    <div class="col-4">
                        <label class="form-label fw-semibold">Signal Price</label>
                        <input type="number" step="0.01" name="signal_price" value="88.50" class="form-control form-control-sm" required>
                    </div>
                    <div class="col-12 mt-3">
                        <button type="submit" class="btn btn-outline-primary btn-sm">Dispatch Simulated TradingView Alert</button>
                    </div>
                </form>
                <div class="alert alert-light border mt-3 mb-0">
                    Untrusted alert prices/quantities are never executed blindly: every external alert is verified against our backend indicators and `RiskManagementService`.
                </div>
            </div>
        </div>
    </div>
</div>
@endif

{{-- Cross-Validation Signals Audit Table --}}
<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-white border-bottom py-3">
        <h5 class="mb-0 fw-bold">External Signal Cross-Validation Log ({{ $signals->total() }})</h5>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover mb-0 small">
            <thead class="table-light">
            <tr>
                <th>Time</th>
                <th>Symbol / TF</th>
                <th>Strategy</th>
                <th>External vs Internal</th>
                <th>Cross-Check</th>
                <th>Status</th>
                <th>Reason</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($signals as $sig)
                <tr>
                    <td class="mono text-muted">{{ $sig->created_at->timezone('Asia/Kolkata')->format('d M H:i:s') }}</td>
                    <td class="fw-semibold">{{ $sig->instrument?->symbol }} / {{ $sig->timeframe }}</td>
                    <td>{{ $sig->strategy?->code }}</td>
                    <td class="mono">{{ $sig->external_action }} vs {{ $sig->internal_action ?? 'N/A' }}</td>
                    <td>
                        <span class="badge {{ $sig->cross_validation_status === 'AGREED' ? 'bg-success' : 'bg-warning text-dark' }}">
                            {{ $sig->cross_validation_status }}
                        </span>
                    </td>
                    <td><span class="badge bg-info text-dark">{{ $sig->execution_status }}</span></td>
                    <td>{{ $sig->reason }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-center text-muted py-3">No cross-validated TradingView signals recorded yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer bg-white py-2">{{ $signals->links() }}</div>
</div>

{{-- Webhook Audit Events + Pine Script v6 Reference --}}
<div class="row g-4">
    @if (Auth::user()?->isAdmin())
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm rounded-3">
            <div class="card-header bg-white border-bottom py-3">
                <h5 class="mb-0 fw-bold">Raw Webhook Audit Log ({{ $events->total() }})</h5>
            </div>
            <div class="table-responsive">
                <table class="table table-sm mb-0 small">
                    <thead class="table-light">
                    <tr>
                        <th>Event ID</th>
                        <th>Auth</th>
                        <th>Status</th>
                        <th>Symbol</th>
                        <th>Note</th>
                    </tr>
                    </thead>
                    <tbody>
                    @forelse ($events as $ev)
                        <tr>
                            <td class="mono small">{{ \Illuminate\Support\Str::limit($ev->event_id, 22) }}</td>
                            <td><span class="badge {{ $ev->auth_status === 'ACCEPTED' ? 'bg-success' : 'bg-danger' }}">{{ $ev->auth_status }}</span></td>
                            <td>{{ $ev->processing_status }}</td>
                            <td>{{ $ev->symbol ?? '—' }}</td>
                            <td class="text-danger">{{ $ev->rejection_reason ?? $ev->error_message }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-center text-muted py-3">No webhook requests received yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            <div class="card-footer bg-white py-2">{{ $events->links() }}</div>
        </div>
    </div>
    @endif

    <div class="{{ Auth::user()?->isAdmin() ? 'col-lg-6' : 'col-12' }}">
        <div class="card border-0 shadow-sm rounded-3">
            <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                <h5 class="mb-0 fw-bold">Pine Script v6 Reference (`EMA_RSI_MOMENTUM`)</h5>
                <span class="badge bg-light text-dark border">barstate.isconfirmed (Non-Repainting)</span>
            </div>
            <div class="card-body">
                <p class="small text-muted mb-2">
                    <strong>Alert Setup:</strong> Requires TradingView Paid Plan for Webhooks. Paste Webhook URL <code>{{ $webhookUrl }}</code> in Alert Notifications, keep custom headers empty, and embed your secret cleanly inside the JSON alert payload below.
                </p>
                <pre class="bg-dark text-light p-2 rounded small mono" style="max-height: 260px; overflow: auto;">{{ $pineScript }}</pre>
            </div>
        </div>
    </div>
</div>
@endsection
