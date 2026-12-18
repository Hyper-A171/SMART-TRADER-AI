@extends('layouts.app')

@section('title', 'Autonomous Agent Logs & Decision Intelligence')

@section('content')
@php
    $sessionStatus = $session['status'] ?? 'MARKET_CLOSED';
    $sessionBadge = match ($sessionStatus) {
        'OPEN' => 'bg-success',
        'SQUARE_OFF_WINDOW', 'PRE_OPEN' => 'bg-info text-dark',
        'SESSION_UNAVAILABLE' => 'bg-danger',
        default => 'bg-secondary',
    };
@endphp

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h3 class="fw-bold mb-0">Autonomous Scanner &amp; Execution Logs</h3>
        <div class="text-muted small">
            Portfolio-scoped mathematical decision logs, consolidated market-session gates, risk/charge checks, and execution audits.
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2 align-items-center">
        @if (isset($portfolios) && $portfolios->count() > 1 && ! $showAll)
            <form method="GET" action="{{ route('automation.logs') }}" class="d-inline-flex align-items-center gap-1">
                <select name="portfolio_id" class="form-select form-select-sm" style="width: auto;" aria-label="Select Portfolio" onchange="this.form.submit()">
                    @foreach ($portfolios as $pOption)
                        <option value="{{ $pOption->id }}" @selected($portfolio->id === $pOption->id)>
                            #{{ $pOption->id }} {{ $pOption->name }} ({{ $pOption->data_mode ?: 'DEMO' }})
                        </option>
                    @endforeach
                </select>
            </form>
        @endif
        <a href="{{ route('dashboard') }}" class="btn btn-outline-secondary btn-sm">Back to Dashboard</a>
        @if (Auth::user()?->isAdmin())
            <a href="{{ route('automation.logs', $showAll ? [] : ['scope' => 'all']) }}" class="btn btn-outline-dark btn-sm">
                {{ $showAll ? 'View My Portfolio Only' : 'Admin: View All Portfolios' }}
            </a>
        @endif
    </div>
</div>

{{-- Market Session & Log Optimization Status Card --}}
<div class="row g-3 mb-4 small">
    <div class="col-md-4">
        <div class="kpi-card p-3 h-100">
            <div class="kpi-label">Exchange Session Status</div>
            <div class="d-flex align-items-center gap-2 mt-1">
                <span class="badge {{ $sessionBadge }}">{{ $sessionStatus }}</span>
                <span class="text-muted mono">{{ $session['ist_time'] ?? '—' }}</span>
            </div>
            <div class="text-muted mt-2">{{ $session['reason'] ?? 'Market session telemetry active.' }}</div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="kpi-card p-3 h-100">
            <div class="kpi-label">Next Scheduled Trading Session</div>
            <div class="fw-bold mono fs-6 mt-1">{{ $session['next_open_display'] ?? $session['next_open_at'] ?? '—' }}</div>
            <div class="text-muted mt-1">{{ $session['next_session_label'] ?? 'Regular NSE Session' }} ({{ $session['open_time'] ?? '09:15' }}–{{ $session['close_time'] ?? '15:30' }} IST)</div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="kpi-card p-3 h-100">
            <div class="kpi-label">Active Scope &amp; Deduplication</div>
            <div class="fw-bold mt-1">
                {{ $showAll ? 'All Portfolios (Admin Audit)' : '#'.$portfolio->id.' '.$portfolio->name.' ('.($portfolio->data_mode ?: 'DEMO').')' }}
            </div>
            <div class="text-muted mt-1">
                Closed-session scans skip symbol/strategy loops and emit 1 consolidated session gate log per closed window while preserving historical audits.
            </div>
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-body py-2">
        <form method="GET" action="{{ route('automation.logs') }}" class="row g-2 align-items-end small">
            @if ($showAll)
                <input type="hidden" name="scope" value="all">
            @elseif (request()->filled('portfolio_id'))
                <input type="hidden" name="portfolio_id" value="{{ request('portfolio_id') }}">
            @endif
            <div class="col-md-2">
                <label class="form-label mb-1 fw-semibold">Decision</label>
                <select name="decision" class="form-select form-select-sm">
                    <option value="">All Decisions</option>
                    @foreach (['BUY', 'SELL', 'HOLD', 'QUEUED_NEXT_SESSION', 'REJECTED', 'NO_TRADE', 'SKIPPED', 'EXIT', 'ERROR'] as $dec)
                        <option value="{{ $dec }}" @selected(request('decision') === $dec)>{{ $dec }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label mb-1 fw-semibold">Rejection / Gate Code</label>
                <select name="rejection_code" class="form-select form-select-sm">
                    <option value="">Any</option>
                    @foreach (['MARKET_CLOSED', 'PRE_OPEN', 'SESSION_UNAVAILABLE', 'INSUFFICIENT_CAPITAL', 'QUANTITY_ZERO', 'RISK_LIMIT_EXCEEDED', 'INSUFFICIENT_CANDLES', 'STALE_MARKET_DATA', 'STRATEGY_NOT_ELIGIBLE', 'PROVIDER_DISCONNECTED', 'DATA_ENTITLEMENT_REQUIRED', 'EMERGENCY_STOP', 'PAUSED'] as $code)
                        <option value="{{ $code }}" @selected(request('rejection_code') === $code)>{{ $code }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label mb-1 fw-semibold">Mode</label>
                <select name="execution_mode" class="form-select form-select-sm">
                    <option value="">All Modes</option>
                    @foreach (['LIVE_MARKET_PAPER', 'HISTORICAL_REPLAY', 'DEMO', 'MONITOR', 'SQUARE_OFF'] as $mode)
                        <option value="{{ $mode }}" @selected(request('execution_mode') === $mode)>{{ $mode }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label mb-1 fw-semibold">Timeframe</label>
                <select name="timeframe" class="form-select form-select-sm">
                    <option value="">All</option>
                    @foreach (['5m', '15m', '1h', '1d'] as $tf)
                        <option value="{{ $tf }}" @selected(request('timeframe') === $tf)>{{ $tf }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                <a href="{{ route('automation.logs') }}" class="btn btn-outline-secondary btn-sm">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card border-0 shadow-sm rounded-3">
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
            <tr>
                <th>Time (IST)</th>
                <th>Portfolio / Mode</th>
                <th>Symbol / TF</th>
                <th>Strategy / Ver</th>
                <th>Decision</th>
                <th>Indicators / Session Context</th>
                <th>Risk &amp; Charges</th>
                <th>Explanation / Rejection</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($logs as $log)
                @php
                    $badge = match ($log->decision) {
                        'BUY', 'EXIT' => 'bg-success',
                        'SELL', 'QUEUED_NEXT_SESSION' => 'bg-primary',
                        'HOLD', 'SKIPPED' => 'bg-secondary',
                        'REJECTED', 'NO_TRADE' => 'bg-warning text-dark',
                        'ERROR' => 'bg-danger',
                        default => 'bg-light text-dark border',
                    };
                    $ind = $log->indicators_json['indicators'] ?? [];
                    $sessionCtx = $log->indicators_json['session_context'] ?? null;
                    $risk = $log->risk_json ?? [];
                @endphp
                <tr>
                    <td class="mono text-muted">
                        <div>{{ $log->created_at->timezone('Asia/Kolkata')->format('d M H:i:s') }}</div>
                        <div class="small">Bar: {{ $log->candle_time?->format('d M H:i') ?? '—' }} ({{ $log->duration_ms }} ms)</div>
                    </td>
                    <td>
                        <div class="fw-semibold">#{{ $log->portfolio_id }} ({{ $log->execution_mode }})</div>
                        <div class="text-muted">{{ $log->data_source ?? '—' }}</div>
                    </td>
                    <td class="mono">
                        <strong>{{ $log->instrument?->symbol ?? ($sessionCtx ? 'SESSION_GATE' : 'PORTFOLIO') }}</strong> / {{ $log->timeframe ?? '—' }}
                    </td>
                    <td>
                        <div>{{ $log->strategy?->code ?? ($sessionCtx ? 'Calendar Gate' : '—') }}</div>
                        <div class="text-muted mono">{{ $log->strategy_version ?? ($sessionCtx ? 'consolidated' : 'default') }}</div>
                    </td>
                    <td>
                        <span class="badge {{ $badge }}">{{ $log->decision }}</span>
                        @if ($log->rejection_code)
                            <div class="text-danger mono small mt-1">{{ $log->rejection_code }}</div>
                        @endif
                        @if ($log->order_id)
                            <div class="text-success mono small">Order #{{ $log->order_id }}</div>
                        @endif
                    </td>
                    <td class="mono small">
                        @if (! empty($ind))
                            Close: {{ isset($ind['close']) ? number_format((float) $ind['close'], 2) : '—' }} |
                            RSI: {{ isset($ind['rsi']) && $ind['rsi'] !== null ? number_format((float) $ind['rsi'], 1) : '—' }} |
                            ADX: {{ isset($ind['adx']) && $ind['adx'] !== null ? number_format((float) $ind['adx'], 1) : '—' }}<br>
                            EMA: {{ isset($ind['ema_fast']) && $ind['ema_fast'] !== null ? number_format((float) $ind['ema_fast'], 1) : '—' }}/{{ isset($ind['ema_slow']) && $ind['ema_slow'] !== null ? number_format((float) $ind['ema_slow'], 1) : '—' }} |
                            VWAP: {{ isset($ind['vwap']) && $ind['vwap'] !== null ? number_format((float) $ind['vwap'], 1) : '—' }} |
                            ATR: {{ isset($ind['atr_14']) && $ind['atr_14'] !== null ? number_format((float) $ind['atr_14'], 2) : '—' }}
                        @elseif (is_array($sessionCtx))
                            <span class="badge bg-light text-dark border">{{ $sessionCtx['session_phase'] ?? 'CLOSED' }}</span><br>
                            Next Open: <strong>{{ $sessionCtx['next_open_display'] ?? $sessionCtx['next_open_at'] ?? '—' }}</strong>
                        @else
                            —
                        @endif
                    </td>
                    <td class="mono small">
                        @if (! empty($risk))
                            Qty: <strong>{{ $risk['calculated_quantity'] ?? 0 }}</strong> |
                            SL: ₹{{ number_format((float) ($risk['stop_loss_price'] ?? 0), 2) }}<br>
                            Risk: ₹{{ number_format((float) ($risk['estimated_risk'] ?? 0), 2) }} |
                            R:R {{ $risk['risk_reward_ratio'] ?? '—' }}
                        @else
                            —
                        @endif
                    </td>
                    <td>
                        <div>{{ $log->reason }}</div>
                        @if ($log->error_message)
                            <div class="text-danger">{{ $log->error_message }}</div>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-center text-muted py-4">No automation scanner logs recorded yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer bg-white py-2">
        {{ $logs->links() }}
    </div>
</div>
@endsection
