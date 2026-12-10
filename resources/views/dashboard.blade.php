@extends('layouts.app')

@section('title', 'Paper Trading Dashboard')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h3 class="fw-bold mb-0">{{ $portfolio->name }}</h3>
        <div class="text-muted small">
            Market: <strong>NSE Equities</strong> &bull;
            Risk/Trade Limit: <strong>{{ number_format((float) $portfolio->risk_per_trade_pct, 2) }}% (₹{{ number_format($summary['max_risk_per_trade'], 2) }})</strong> &bull;
            Max Daily Loss: <strong>{{ number_format((float) $portfolio->max_daily_loss_pct, 2) }}% (₹{{ number_format($summary['max_daily_loss'], 2) }})</strong> &bull;
            Stop-Loss: <strong>Mandatory</strong>
        </div>
    </div>
    <div class="d-flex align-items-center gap-2">
        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning">
            DEMO REFERENCE PRICES (Simulated — Not Live NSE Feed)
        </span>
        <form method="POST" action="{{ route('portfolio.reset-demo') }}"
              onsubmit="return confirm('Reset virtual portfolio back to ₹1,000.00 and clear all demo orders/positions/trades?');">
            @csrf
            <button type="submit" class="btn btn-outline-secondary btn-sm">Reset ₹1,000 Portfolio</button>
        </form>
    </div>
</div>

@if ($summary['daily_loss_halted'])
    <div class="alert alert-danger fw-semibold">
        Daily Loss Circuit Breaker Triggered: Today's P&L (₹{{ number_format($summary['daily_pnl'], 2) }}) has reached the {{ number_format((float) $portfolio->max_daily_loss_pct, 2) }}% daily loss cap (-₹{{ number_format($summary['max_daily_loss'], 2) }}). New BUY orders are blocked today.
    </div>
@endif

{{-- Portfolio Summary KPIs --}}
<div class="row g-3 mb-4">
    <div class="col-6 col-md-4 col-xl-2">
        <div class="kpi-card p-3 h-100">
            <div class="kpi-label">Total Portfolio Value</div>
            <div class="kpi-value mono">₹{{ number_format($summary['total_portfolio_value'], 2) }}</div>
            <div class="small text-muted">Start: ₹{{ number_format($summary['starting_capital'], 2) }}</div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="kpi-card p-3 h-100">
            <div class="kpi-label">Available Cash</div>
            <div class="kpi-value mono">₹{{ number_format($summary['available_cash'], 2) }}</div>
            <div class="small text-muted">Reserved: ₹{{ number_format($summary['reserved_cash'], 2) }}</div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="kpi-card p-3 h-100">
            <div class="kpi-label">Invested Capital</div>
            <div class="kpi-value mono">₹{{ number_format($summary['invested_capital'], 2) }}</div>
            <div class="small text-muted">Open Positions: {{ $summary['open_positions_count'] }}</div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="kpi-card p-3 h-100">
            <div class="kpi-label">Realised / Unrealised P&L</div>
            <div class="kpi-value mono {{ $summary['realised_pnl'] >= 0 ? 'text-success' : 'text-danger' }}">
                {{ $summary['realised_pnl'] >= 0 ? '+' : '' }}₹{{ number_format($summary['realised_pnl'], 2) }}
            </div>
            <div class="small mono {{ $summary['unrealised_pnl'] >= 0 ? 'text-success' : 'text-danger' }}">
                Unrealised: {{ $summary['unrealised_pnl'] >= 0 ? '+' : '' }}₹{{ number_format($summary['unrealised_pnl'], 2) }}
            </div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="kpi-card p-3 h-100">
            <div class="kpi-label">Daily P&L</div>
            <div class="kpi-value mono {{ $summary['daily_pnl'] >= 0 ? 'text-success' : 'text-danger' }}">
                {{ $summary['daily_pnl'] >= 0 ? '+' : '' }}₹{{ number_format($summary['daily_pnl'], 2) }}
            </div>
            <div class="progress mt-2" style="height: 6px;" title="Daily loss limit usage">
                <div class="progress-bar {{ $summary['daily_loss_used_pct'] >= 80 ? 'bg-danger' : 'bg-warning' }}"
                     style="width: {{ $summary['daily_loss_used_pct'] }}%"></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="kpi-card p-3 h-100">
            <div class="kpi-label">Performance</div>
            <div class="kpi-value mono">{{ number_format($summary['win_rate'], 1) }}% Win</div>
            <div class="small text-muted mono">
                PF: {{ number_format($summary['profit_factor'], 2) }} &bull; DD: {{ number_format($summary['max_drawdown_pct'], 2) }}%
            </div>
        </div>
    </div>
</div>

{{-- Autonomous Agent Control Center --}}
@php
    $statusBadgeMap = [
        'RUNNING' => 'bg-success',
        'SIMULATION_MODE' => 'bg-info text-dark',
        'PAUSED' => 'bg-warning text-dark',
        'MARKET_CLOSED' => 'bg-secondary',
        'DATA_UNAVAILABLE' => 'bg-warning text-dark',
        'RISK_LIMIT_REACHED' => 'bg-danger',
        'WORKER_OFFLINE' => 'bg-danger',
        'EMERGENCY_STOP' => 'bg-danger',
    ];
    $agentBadgeClass = $statusBadgeMap[$agentSnapshot['agent_status']] ?? 'bg-secondary';
@endphp
<div class="card border-0 shadow-sm rounded-3 mb-4" id="agentControlCenter">
    <div class="card-header bg-white border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <h5 class="mb-0 fw-bold">Agent Control Center</h5>
            <span class="badge {{ $agentBadgeClass }}" id="agentStatusBadge">{{ $agentSnapshot['agent_status'] }}</span>
            <span class="badge bg-light text-dark border" id="agentSessionBadge">
                {{ $agentSnapshot['session']['status'] }} ({{ $agentSnapshot['session']['ist_time'] }})
            </span>
            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning" id="agentDataModeBadge">
                Mode: {{ $agentSnapshot['data_mode'] }} &bull; Source: {{ $agentSnapshot['data_source'] }}
            </span>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            @if (! $agentSnapshot['automation_enabled'])
                <form method="POST" action="{{ route('automation.start') }}">
                    @csrf
                    <button type="submit" class="btn btn-success btn-sm fw-semibold">Start Automation</button>
                </form>
            @elseif ($agentSnapshot['automation_paused'])
                <form method="POST" action="{{ route('automation.resume') }}">
                    @csrf
                    <button type="submit" class="btn btn-success btn-sm fw-semibold">Resume Automation</button>
                </form>
            @else
                <form method="POST" action="{{ route('automation.pause') }}">
                    @csrf
                    <button type="submit" class="btn btn-warning btn-sm fw-semibold">Pause New Entries</button>
                </form>
            @endif

            <form method="POST" action="{{ route('automation.scan-now') }}" class="d-flex align-items-center gap-1">
                @csrf
                <input type="hidden" name="timeframe" value="{{ $chartTimeframe }}">
                <button type="submit" class="btn btn-outline-primary btn-sm">Run Scan Now</button>
            </form>

            @if (! $agentSnapshot['portfolio_emergency_stop'])
                <form method="POST" action="{{ route('automation.emergency-stop') }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-danger btn-sm fw-semibold">Emergency Stop</button>
                </form>
            @else
                <form method="POST" action="{{ route('automation.emergency-clear') }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-success btn-sm">Clear Emergency Stop</button>
                </form>
            @endif

            <form method="POST" action="{{ route('automation.close-all') }}"
                  onsubmit="return confirm('Liquidate all open paper positions at current market quotes?');">
                @csrf
                <button type="submit" class="btn btn-outline-dark btn-sm">Close All Positions</button>
            </form>

            <a href="{{ route('automation.logs') }}" class="btn btn-outline-secondary btn-sm">View Agent Logs</a>

            @if (Auth::user()?->isAdmin())
                @if (! $agentSnapshot['global_emergency_stop'])
                    <form method="POST" action="{{ route('automation.global-emergency-stop') }}">
                        @csrf
                        <button type="submit" class="btn btn-danger btn-sm">Global Emergency Stop</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('automation.global-emergency-clear') }}">
                        @csrf
                        <button type="submit" class="btn btn-success btn-sm">Clear Global Stop</button>
                    </form>
                @endif
            @endif
        </div>
    </div>

    <div class="card-body py-3">
        @if ($agentSnapshot['global_emergency_stop'] || $agentSnapshot['portfolio_emergency_stop'])
            <div class="alert alert-danger py-2 small mb-3">
                <strong>EMERGENCY STOP ACTIVE:</strong> {{ $agentSnapshot['emergency_reason'] ?: 'Automated entries halted cleanly; protective SL/Target monitoring remains active.' }}
            </div>
        @elseif ($agentSnapshot['automation_paused'] && $agentSnapshot['pause_reason'])
            <div class="alert alert-warning py-2 small mb-3">
                <strong>New Entries Paused:</strong> {{ $agentSnapshot['pause_reason'] }}
            </div>
        @endif

        <div class="row g-3 small">
            <div class="col-6 col-md-3">
                <div class="text-muted">Scheduler &amp; Worker Health</div>
                <div class="fw-semibold mono">
                    Scheduler: <span id="agentSchedulerStatus">{{ $agentSnapshot['scheduler_status'] }}</span> &bull;
                    Worker: <span id="agentWorkerStatus">{{ $agentSnapshot['worker_status'] }}</span>
                </div>
                <div class="text-muted mono">
                    Last Beat: <span id="agentLastHeartbeat">{{ $agentSnapshot['last_heartbeat_at'] ? \Carbon\Carbon::parse($agentSnapshot['last_heartbeat_at'])->format('d M H:i:s') : 'Not recorded' }}</span><br>
                    Last Scan: <span id="agentLastScan">{{ $agentSnapshot['last_scan_at'] ? \Carbon\Carbon::parse($agentSnapshot['last_scan_at'])->format('d M H:i:s') : '—' }}</span> &bull;
                    Next: <span id="agentNextScan">{{ $agentSnapshot['next_scan_at'] ? \Carbon\Carbon::parse($agentSnapshot['next_scan_at'])->format('H:i') : '—' }}</span>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="text-muted">Queue &amp; Today's Scan Counts</div>
                <div class="fw-semibold mono" id="agentScanSummary">
                    Eval: {{ $agentSnapshot['metrics']['evaluated_count'] }} |
                    BUY: {{ $agentSnapshot['metrics']['buy_signals'] }} |
                    SELL: {{ $agentSnapshot['metrics']['sell_signals'] }} |
                    HOLD: {{ $agentSnapshot['metrics']['hold_decisions'] }} |
                    Rej: {{ $agentSnapshot['metrics']['rejected_signals'] }}
                </div>
                <div class="text-muted mono" id="agentQueueSummary">
                    Orders Exec: {{ $agentSnapshot['metrics']['executed_orders'] }} &bull;
                    Queued Jobs: {{ $agentSnapshot['queue_pending_jobs'] }} &bull;
                    Failed Jobs: {{ $agentSnapshot['queue_failed_jobs'] }}
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="text-muted">Aggregate Open Risk Utilization</div>
                <div class="fw-semibold mono" id="agentRiskNumbers">
                    ₹{{ number_format($agentSnapshot['metrics']['aggregate_open_risk'], 2) }} / ₹{{ number_format($agentSnapshot['metrics']['max_aggregate_risk'], 2) }}
                    ({{ number_format($agentSnapshot['metrics']['risk_utilization_pct'], 1) }}%)
                </div>
                <div class="progress mt-1" style="height: 7px;">
                    <div class="progress-bar {{ $agentSnapshot['metrics']['risk_utilization_pct'] >= 80 ? 'bg-danger' : 'bg-primary' }}"
                         id="agentRiskBar"
                         style="width: {{ $agentSnapshot['metrics']['risk_utilization_pct'] }}%"></div>
                </div>
                <div class="text-muted mt-1">{{ $agentSnapshot['session']['reason'] }}</div>
            </div>
            <div class="col-6 col-md-3">
                <div class="text-muted">Simulation Clock &amp; Latest Error</div>
                <form method="POST" action="{{ route('automation.simulation-mode') }}" class="d-flex flex-wrap gap-1 mt-1">
                    @csrf
                    <select name="data_mode" class="form-select form-select-sm" style="width: auto;">
                        <option value="DEMO" @selected($agentSnapshot['data_mode'] === 'DEMO')>DEMO</option>
                        <option value="HISTORICAL_REPLAY" @selected($agentSnapshot['data_mode'] === 'HISTORICAL_REPLAY')>HISTORICAL_REPLAY</option>
                    </select>
                    <input type="hidden" name="timeframe" value="{{ $chartTimeframe }}">
                    <button type="submit" class="btn btn-sm btn-outline-secondary">Apply</button>
                    @if ($agentSnapshot['data_mode'] === 'HISTORICAL_REPLAY')
                        <button type="submit" name="advance_replay" value="1" class="btn btn-sm btn-outline-info">Step Bar</button>
                    @endif
                </form>
                <div class="text-danger small mono mt-1" id="agentLatestError">
                    {{ $agentSnapshot['latest_error'] ? Str::limit($agentSnapshot['latest_error'], 75) : 'No errors logged' }}
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row g-4">
    {{-- Manual Paper Order Ticket --}}
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm rounded-3">
            <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                <h5 class="mb-0 fw-bold">Manual Paper Order</h5>
                <span class="badge bg-success-subtle text-success-emphasis">PAPER MODE</span>
            </div>
            <div class="card-body">
                <form method="POST" action="{{ route('paper-orders.store') }}" id="paperOrderForm">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">

                    <div class="mb-3">
                        <label for="instrument_id" class="form-label fw-semibold">NSE Stock (Demo Quote)</label>
                        <select name="instrument_id" id="instrument_id" class="form-select" required>
                            @foreach ($instruments as $inst)
                                <option value="{{ $inst->id }}"
                                        data-price="{{ (float) $inst->last_price }}"
                                        data-symbol="{{ $inst->symbol }}"
                                        @selected((int) old('instrument_id') === $inst->id)>
                                    {{ $inst->symbol }} — ₹{{ number_format((float) $inst->last_price, 2) }} ({{ $inst->sector }})
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label for="side" class="form-label fw-semibold">Side</label>
                            <select name="side" id="side" class="form-select" required>
                                <option value="BUY" @selected(old('side', 'BUY') === 'BUY')>BUY</option>
                                <option value="SELL" @selected(old('side') === 'SELL')>SELL</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label for="trading_style" class="form-label fw-semibold">Style</label>
                            <select name="trading_style" id="trading_style" class="form-select" required>
                                <option value="INTRADAY" @selected(old('trading_style', 'INTRADAY') === 'INTRADAY')>INTRADAY</option>
                                <option value="SWING" @selected(old('trading_style') === 'SWING')>SWING</option>
                            </select>
                        </div>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label for="order_type" class="form-label fw-semibold">Order Type</label>
                            <select name="order_type" id="order_type" class="form-select" required>
                                <option value="MARKET" @selected(old('order_type', 'MARKET') === 'MARKET')>MARKET</option>
                                <option value="LIMIT" @selected(old('order_type') === 'LIMIT')>LIMIT</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label for="quantity" class="form-label fw-semibold">Quantity</label>
                            <input type="number" min="1" step="1" name="quantity" id="quantity"
                                   value="{{ old('quantity', 1) }}" class="form-control" required>
                        </div>
                    </div>

                    <div class="mb-3" id="limitPriceGroup" style="display: none;">
                        <label for="limit_price" class="form-label fw-semibold">Limit Price (₹)</label>
                        <input type="number" step="0.05" min="0.05" name="limit_price" id="limit_price"
                               value="{{ old('limit_price') }}" class="form-control">
                    </div>

                    <div class="row g-2 mb-3" id="riskLevelsGroup">
                        <div class="col-6">
                            <label for="stop_loss_price" class="form-label fw-semibold">
                                Stop-Loss (₹) <span class="text-danger">*</span>
                            </label>
                            <input type="number" step="0.05" min="0.05" name="stop_loss_price" id="stop_loss_price"
                                   value="{{ old('stop_loss_price') }}" class="form-control">
                        </div>
                        <div class="col-6">
                            <label for="target_price" class="form-label fw-semibold">Target (₹)</label>
                            <input type="number" step="0.05" min="0.05" name="target_price" id="target_price"
                                   value="{{ old('target_price') }}" class="form-control">
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="notes" class="form-label fw-semibold">Trade Rationale (Optional)</label>
                        <input type="text" name="notes" id="notes" value="{{ old('notes') }}"
                               placeholder="e.g., Breakout test with 1% risk" class="form-control form-control-sm">
                    </div>

                    <div class="bg-light border rounded-3 p-2 mb-3 small mono" id="riskPreviewBox">
                        <div>Est. Order Value: <strong id="previewOrderValue">₹0.00</strong></div>
                        <div>Est. Trade Risk: <strong id="previewRiskValue">₹0.00</strong> / Max ₹{{ number_format($summary['max_risk_per_trade'], 2) }} (1%)</div>
                        <div class="text-muted">Suggested Max Qty at SL: <strong id="previewMaxQty">—</strong></div>
                    </div>

                    <button type="submit" class="btn btn-primary w-100 fw-semibold" id="submitOrderBtn">
                        Place Paper BUY Order
                    </button>
                </form>
            </div>
        </div>
    </div>

    {{-- NSE Watchlist & Open Positions --}}
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm rounded-3 mb-4">
            <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                <h5 class="mb-0 fw-bold">Open Positions ({{ $openPositions->count() }})</h5>
                <span class="small text-muted">Virtual Balance: ₹{{ number_format($summary['virtual_balance'], 2) }}</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead class="table-light">
                    <tr>
                        <th>Symbol</th>
                        <th>Style</th>
                        <th class="text-end">Qty</th>
                        <th class="text-end">Avg Entry</th>
                        <th class="text-end">LTP (Demo)</th>
                        <th class="text-end">SL / Target</th>
                        <th class="text-end">Unrealised P&L</th>
                        <th class="text-end">Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    @forelse ($openPositions as $pos)
                        <tr>
                            <td class="fw-bold">{{ $pos->instrument->symbol }}</td>
                            <td><span class="badge bg-secondary-subtle text-secondary-emphasis">{{ $pos->trading_style->value }}</span></td>
                            <td class="text-end mono">
                                {{ $pos->quantity }}
                                @if (($pos->reserved_quantity ?? 0) > 0)
                                    <div class="small text-muted">Avail: {{ $pos->availableSellableQuantity() }} (Res: {{ $pos->reserved_quantity }})</div>
                                @endif
                            </td>
                            <td class="text-end mono">₹{{ number_format((float) $pos->average_entry_price, 2) }}</td>
                            <td class="text-end mono">₹{{ number_format((float) $pos->current_price, 2) }}</td>
                            <td class="text-end mono">
                                ₹{{ number_format((float) $pos->stop_loss_price, 2) }} /
                                {{ $pos->target_price ? '₹' . number_format((float) $pos->target_price, 2) : '—' }}
                            </td>
                            <td class="text-end mono fw-semibold {{ (float) $pos->unrealised_pnl >= 0 ? 'text-success' : 'text-danger' }}">
                                {{ (float) $pos->unrealised_pnl >= 0 ? '+' : '' }}₹{{ number_format((float) $pos->unrealised_pnl, 2) }}
                            </td>
                            <td class="text-end">
                                @if ($pos->availableSellableQuantity() > 0)
                                    <form method="POST" action="{{ route('paper-orders.store') }}" class="d-inline">
                                        @csrf
                                        <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                        <input type="hidden" name="instrument_id" value="{{ $pos->instrument_id }}">
                                        <input type="hidden" name="side" value="SELL">
                                        <input type="hidden" name="order_type" value="MARKET">
                                        <input type="hidden" name="trading_style" value="{{ $pos->trading_style->value }}">
                                        <input type="hidden" name="quantity" value="{{ $pos->availableSellableQuantity() }}">
                                        <button type="submit" class="btn btn-sm btn-outline-danger">Square Off</button>
                                    </form>
                                @else
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis">All Reserved</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center text-muted py-4">
                                No open paper positions. Place a BUY order with a mandatory stop-loss to begin.
                            </td>
                        </tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card border-0 shadow-sm rounded-3">
            <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                <h5 class="mb-0 fw-bold">NSE Watchlist (Simulated Demo Quotes)</h5>
                <span class="badge bg-warning-subtle text-warning-emphasis">DEMO DATA</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead class="table-light">
                    <tr>
                        <th>Symbol</th>
                        <th>Company</th>
                        <th class="text-end">Demo LTP</th>
                        <th class="text-end">Prev Close</th>
                        @if (config('trading.allow_demo_price_override'))
                            <th class="text-end">Simulate Price</th>
                        @endif
                        <th class="text-end">Order</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($instruments as $inst)
                        <tr>
                            <td class="fw-bold">{{ $inst->symbol }}</td>
                            <td>
                                {{ $inst->name }}
                                <span class="text-muted">({{ $inst->sector }})</span>
                            </td>
                            <td class="text-end mono fw-semibold">₹{{ number_format((float) $inst->last_price, 2) }}</td>
                            <td class="text-end mono text-muted">₹{{ number_format((float) $inst->previous_close, 2) }}</td>
                            @if (config('trading.allow_demo_price_override'))
                                <td class="text-end">
                                    <form method="POST" action="{{ route('watchlist.demo-price', $inst) }}" class="d-inline-flex gap-1 justify-content-end">
                                        @csrf
                                        <input type="number" step="0.05" min="0.05" name="demo_price"
                                               value="{{ number_format((float) $inst->last_price, 2, '.', '') }}"
                                               class="form-control form-control-sm mono" style="width: 90px;">
                                        <button type="submit" class="btn btn-sm btn-outline-secondary">Set</button>
                                    </form>
                                </td>
                            @endif
                            <td class="text-end">
                                <button type="button" class="btn btn-sm btn-outline-primary select-instrument-btn"
                                        data-id="{{ $inst->id }}"
                                        data-price="{{ (float) $inst->last_price }}">
                                    Select
                                </button>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

{{-- Autonomous Agent Control Center --}}
@php
    $statusBadgeMap = [
        'RUNNING' => 'bg-success',
        'SIMULATION_MODE' => 'bg-info text-dark',
        'PAUSED' => 'bg-warning text-dark',
        'MARKET_CLOSED' => 'bg-secondary',
        'DATA_UNAVAILABLE' => 'bg-warning text-dark',
        'RISK_LIMIT_REACHED' => 'bg-danger',
        'WORKER_OFFLINE' => 'bg-danger',
        'EMERGENCY_STOP' => 'bg-danger',
    ];
    $agentBadgeClass = $statusBadgeMap[$agentSnapshot['agent_status']] ?? 'bg-secondary';
@endphp
<div class="card border-0 shadow-sm rounded-3 mb-4" id="agentControlCenter">
    <div class="card-header bg-white border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <h5 class="mb-0 fw-bold">Agent Control Center</h5>
            <span class="badge {{ $agentBadgeClass }}" id="agentStatusBadge">{{ $agentSnapshot['agent_status'] }}</span>
            <span class="badge bg-light text-dark border" id="agentSessionBadge">
                {{ $agentSnapshot['session']['status'] }} ({{ $agentSnapshot['session']['ist_time'] }})
            </span>
            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning" id="agentDataModeBadge">
                Mode: {{ $agentSnapshot['data_mode'] }} &bull; Source: {{ $agentSnapshot['data_source'] }}
            </span>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            @if (! $agentSnapshot['automation_enabled'])
                <form method="POST" action="{{ route('automation.start') }}">
                    @csrf
                    <button type="submit" class="btn btn-success btn-sm fw-semibold">Start Automation</button>
                </form>
            @elseif ($agentSnapshot['automation_paused'])
                <form method="POST" action="{{ route('automation.resume') }}">
                    @csrf
                    <button type="submit" class="btn btn-success btn-sm fw-semibold">Resume Automation</button>
                </form>
            @else
                <form method="POST" action="{{ route('automation.pause') }}">
                    @csrf
                    <button type="submit" class="btn btn-warning btn-sm fw-semibold">Pause New Entries</button>
                </form>
            @endif

            <form method="POST" action="{{ route('automation.scan-now') }}" class="d-flex align-items-center gap-1">
                @csrf
                <input type="hidden" name="timeframe" value="{{ $chartTimeframe }}">
                <button type="submit" class="btn btn-outline-primary btn-sm">Run Scan Now</button>
            </form>

            @if (! $agentSnapshot['portfolio_emergency_stop'])
                <form method="POST" action="{{ route('automation.emergency-stop') }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-danger btn-sm fw-semibold">Emergency Stop</button>
                </form>
            @else
                <form method="POST" action="{{ route('automation.emergency-clear') }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-success btn-sm">Clear Emergency Stop</button>
                </form>
            @endif

            <form method="POST" action="{{ route('automation.close-all') }}"
                  onsubmit="return confirm('Liquidate all open paper positions at current market quotes?');">
                @csrf
                <button type="submit" class="btn btn-outline-dark btn-sm">Close All Positions</button>
            </form>

            <a href="{{ route('automation.logs') }}" class="btn btn-outline-secondary btn-sm">View Agent Logs</a>

            @if (Auth::user()?->isAdmin())
                @if (! $agentSnapshot['global_emergency_stop'])
                    <form method="POST" action="{{ route('automation.global-emergency-stop') }}">
                        @csrf
                        <button type="submit" class="btn btn-danger btn-sm">Global Emergency Stop</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('automation.global-emergency-clear') }}">
                        @csrf
                        <button type="submit" class="btn btn-success btn-sm">Clear Global Stop</button>
                    </form>
                @endif
            @endif
        </div>
    </div>

    <div class="card-body py-3">
        @if ($agentSnapshot['global_emergency_stop'] || $agentSnapshot['portfolio_emergency_stop'])
            <div class="alert alert-danger py-2 small mb-3">
                <strong>EMERGENCY STOP ACTIVE:</strong> {{ $agentSnapshot['emergency_reason'] ?: 'Automated entries halted cleanly; protective SL/Target monitoring remains active.' }}
            </div>
        @elseif ($agentSnapshot['automation_paused'] && $agentSnapshot['pause_reason'])
            <div class="alert alert-warning py-2 small mb-3">
                <strong>New Entries Paused:</strong> {{ $agentSnapshot['pause_reason'] }}
            </div>
        @endif

        <div class="row g-3 small">
            <div class="col-6 col-md-3">
                <div class="text-muted">Scheduler &amp; Worker Health</div>
                <div class="fw-semibold mono">
                    Scheduler: <span id="agentSchedulerStatus">{{ $agentSnapshot['scheduler_status'] }}</span> &bull;
                    Worker: <span id="agentWorkerStatus">{{ $agentSnapshot['worker_status'] }}</span>
                </div>
                <div class="text-muted mono">
                    Last Beat: <span id="agentLastHeartbeat">{{ $agentSnapshot['last_heartbeat_at'] ? \Carbon\Carbon::parse($agentSnapshot['last_heartbeat_at'])->format('d M H:i:s') : 'Not recorded' }}</span><br>
                    Last Scan: <span id="agentLastScan">{{ $agentSnapshot['last_scan_at'] ? \Carbon\Carbon::parse($agentSnapshot['last_scan_at'])->format('d M H:i:s') : '—' }}</span> &bull;
                    Next: <span id="agentNextScan">{{ $agentSnapshot['next_scan_at'] ? \Carbon\Carbon::parse($agentSnapshot['next_scan_at'])->format('H:i') : '—' }}</span>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="text-muted">Queue &amp; Today's Scan Counts</div>
                <div class="fw-semibold mono" id="agentScanSummary">
                    Eval: {{ $agentSnapshot['metrics']['evaluated_count'] }} |
                    BUY: {{ $agentSnapshot['metrics']['buy_signals'] }} |
                    SELL: {{ $agentSnapshot['metrics']['sell_signals'] }} |
                    HOLD: {{ $agentSnapshot['metrics']['hold_decisions'] }} |
                    Rej: {{ $agentSnapshot['metrics']['rejected_signals'] }}
                </div>
                <div class="text-muted mono" id="agentQueueSummary">
                    Orders Exec: {{ $agentSnapshot['metrics']['executed_orders'] }} &bull;
                    Queued Jobs: {{ $agentSnapshot['queue_pending_jobs'] }} &bull;
                    Failed Jobs: {{ $agentSnapshot['queue_failed_jobs'] }}
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="text-muted">Aggregate Open Risk Utilization</div>
                <div class="fw-semibold mono" id="agentRiskNumbers">
                    ₹{{ number_format($agentSnapshot['metrics']['aggregate_open_risk'], 2) }} / ₹{{ number_format($agentSnapshot['metrics']['max_aggregate_risk'], 2) }}
                    ({{ number_format($agentSnapshot['metrics']['risk_utilization_pct'], 1) }}%)
                </div>
                <div class="progress mt-1" style="height: 7px;">
                    <div class="progress-bar {{ $agentSnapshot['metrics']['risk_utilization_pct'] >= 80 ? 'bg-danger' : 'bg-primary' }}"
                         id="agentRiskBar"
                         style="width: {{ $agentSnapshot['metrics']['risk_utilization_pct'] }}%"></div>
                </div>
                <div class="text-muted mt-1">{{ $agentSnapshot['session']['reason'] }}</div>
            </div>
            <div class="col-6 col-md-3">
                <div class="text-muted">Simulation Clock &amp; Latest Error</div>
                <form method="POST" action="{{ route('automation.simulation-mode') }}" class="d-flex flex-wrap gap-1 mt-1">
                    @csrf
                    <select name="data_mode" class="form-select form-select-sm" style="width: auto;">
                        <option value="DEMO" @selected($agentSnapshot['data_mode'] === 'DEMO')>DEMO</option>
                        <option value="HISTORICAL_REPLAY" @selected($agentSnapshot['data_mode'] === 'HISTORICAL_REPLAY')>HISTORICAL_REPLAY</option>
                    </select>
                    <input type="hidden" name="timeframe" value="{{ $chartTimeframe }}">
                    <button type="submit" class="btn btn-sm btn-outline-secondary">Apply</button>
                    @if ($agentSnapshot['data_mode'] === 'HISTORICAL_REPLAY')
                        <button type="submit" name="advance_replay" value="1" class="btn btn-sm btn-outline-info">Step Bar</button>
                    @endif
                </form>
                <div class="text-danger small mono mt-1" id="agentLatestError">
                    {{ $agentSnapshot['latest_error'] ? Str::limit($agentSnapshot['latest_error'], 75) : 'No errors logged' }}
                </div>
            </div>
        </div>
    </div>
</div>

{{-- Chart.js Candlestick & Technical Indicators --}}
<div class="card border-0 shadow-sm rounded-3 mt-4" id="chartSection">
    <div class="card-header bg-white border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex align-items-center gap-2">
            <h5 class="mb-0 fw-bold">Candlestick &amp; Technical Indicators</h5>
            <span class="badge {{ ($chartPayload['is_demo_candles'] ?? true) ? 'bg-warning-subtle text-warning-emphasis' : 'bg-success-subtle text-success-emphasis' }}" id="chartSourceBadge">
                {{ ($chartPayload['is_demo_candles'] ?? true) ? 'DEMO CANDLES' : 'IMPORTED CSV' }}
            </span>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <select id="chartInstrumentSelect" class="form-select form-select-sm" style="width: auto;">
                @foreach ($instruments as $inst)
                    <option value="{{ $inst->id }}" @selected($chartInstrument?->id === $inst->id)>
                        {{ $inst->symbol }}
                    </option>
                @endforeach
            </select>
            <select id="chartTimeframeSelect" class="form-select form-select-sm" style="width: auto;">
                @foreach (['5m', '15m', '1h', '1d'] as $tf)
                    <option value="{{ $tf }}" @selected($chartTimeframe === $tf)>{{ strtoupper($tf) }}</option>
                @endforeach
            </select>
            <select id="oscillatorSelect" class="form-select form-select-sm" style="width: auto;">
                <option value="rsi">RSI (14)</option>
                <option value="macd">MACD (12,26,9)</option>
                <option value="volume">Volume &amp; RVOL</option>
            </select>
            @if (Auth::user()?->isAdmin())
                <button class="btn btn-outline-secondary btn-sm" type="button" data-bs-toggle="collapse" data-bs-target="#csvImportCollapse">
                    Import CSV Candles
                </button>
            @endif
        </div>
    </div>
    @if (Auth::user()?->isAdmin())
    <div class="collapse border-bottom bg-light" id="csvImportCollapse">
        <div class="p-3">
            <form method="POST" action="{{ route('market-data.import-csv') }}" enctype="multipart/form-data" class="row g-2 align-items-end small">
                @csrf
                <div class="col-md-3">
                    <label class="form-label fw-semibold mb-1">Stock</label>
                    <select name="instrument_id" class="form-select form-select-sm">
                        @foreach ($instruments as $inst)
                            <option value="{{ $inst->id }}" @selected($chartInstrument?->id === $inst->id)>{{ $inst->symbol }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold mb-1">Timeframe</label>
                    <select name="timeframe" class="form-select form-select-sm">
                        @foreach (['5m', '15m', '1h', '1d'] as $tf)
                            <option value="{{ $tf }}" @selected($chartTimeframe === $tf)>{{ $tf }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-5">
                    <label class="form-label fw-semibold mb-1">OHLCV CSV (columns: candle_time/date, open, high, low, close, volume)</label>
                    <input type="file" name="csv_file" accept=".csv,.txt" class="form-control form-control-sm" required>
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary btn-sm w-100">Upload CSV</button>
                </div>
            </form>
        </div>
    </div>
    @endif
    <div class="card-body">
        <div class="d-flex flex-wrap gap-3 mb-2 small">
            <div class="form-check form-check-inline">
                <input class="form-check-input overlay-toggle" type="checkbox" id="toggleSma20" checked>
                <label class="form-check-label" for="toggleSma20">SMA (20)</label>
            </div>
            <div class="form-check form-check-inline">
                <input class="form-check-input overlay-toggle" type="checkbox" id="toggleEma9" checked>
                <label class="form-check-label" for="toggleEma9">EMA (9)</label>
            </div>
            <div class="form-check form-check-inline">
                <input class="form-check-input overlay-toggle" type="checkbox" id="toggleVwap">
                <label class="form-check-label" for="toggleVwap">VWAP</label>
            </div>
            <div class="form-check form-check-inline">
                <input class="form-check-input overlay-toggle" type="checkbox" id="toggleBollinger" checked>
                <label class="form-check-label" for="toggleBollinger">Bollinger (20,2)</label>
            </div>
        </div>
        <div style="height: 340px; position: relative;">
            <canvas id="candlestickChart"></canvas>
        </div>
        <div style="height: 140px; position: relative;" class="mt-3">
            <canvas id="oscillatorChart"></canvas>
        </div>
        <div class="row g-2 mt-3 pt-2 border-top small mono text-muted" id="indicatorTelemetry">
            <div class="col-6 col-md-3 col-xl-2">SMA 20: <strong class="text-dark" id="telSma20">—</strong></div>
            <div class="col-6 col-md-3 col-xl-2">EMA 9 / 21: <strong class="text-dark" id="telEma">—</strong></div>
            <div class="col-6 col-md-3 col-xl-2">RSI (14): <strong class="text-dark" id="telRsi">—</strong></div>
            <div class="col-6 col-md-3 col-xl-2">MACD: <strong class="text-dark" id="telMacd">—</strong></div>
            <div class="col-6 col-md-3 col-xl-2">ATR / ADX: <strong class="text-dark" id="telAtrAdx">—</strong></div>
            <div class="col-6 col-md-3 col-xl-2">RVOL / Slope: <strong class="text-dark" id="telRvolSlope">—</strong></div>
        </div>
    </div>
</div>

{{-- Autonomous Agent Control Center --}}
@php
    $statusBadgeMap = [
        'RUNNING' => 'bg-success',
        'SIMULATION_MODE' => 'bg-info text-dark',
        'PAUSED' => 'bg-warning text-dark',
        'MARKET_CLOSED' => 'bg-secondary',
        'DATA_UNAVAILABLE' => 'bg-warning text-dark',
        'RISK_LIMIT_REACHED' => 'bg-danger',
        'WORKER_OFFLINE' => 'bg-danger',
        'EMERGENCY_STOP' => 'bg-danger',
    ];
    $agentBadgeClass = $statusBadgeMap[$agentSnapshot['agent_status']] ?? 'bg-secondary';
@endphp
<div class="card border-0 shadow-sm rounded-3 mb-4" id="agentControlCenter">
    <div class="card-header bg-white border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <h5 class="mb-0 fw-bold">Agent Control Center</h5>
            <span class="badge {{ $agentBadgeClass }}" id="agentStatusBadge">{{ $agentSnapshot['agent_status'] }}</span>
            <span class="badge bg-light text-dark border" id="agentSessionBadge">
                {{ $agentSnapshot['session']['status'] }} ({{ $agentSnapshot['session']['ist_time'] }})
            </span>
            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning" id="agentDataModeBadge">
                Mode: {{ $agentSnapshot['data_mode'] }} &bull; Source: {{ $agentSnapshot['data_source'] }}
            </span>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            @if (! $agentSnapshot['automation_enabled'])
                <form method="POST" action="{{ route('automation.start') }}">
                    @csrf
                    <button type="submit" class="btn btn-success btn-sm fw-semibold">Start Automation</button>
                </form>
            @elseif ($agentSnapshot['automation_paused'])
                <form method="POST" action="{{ route('automation.resume') }}">
                    @csrf
                    <button type="submit" class="btn btn-success btn-sm fw-semibold">Resume Automation</button>
                </form>
            @else
                <form method="POST" action="{{ route('automation.pause') }}">
                    @csrf
                    <button type="submit" class="btn btn-warning btn-sm fw-semibold">Pause New Entries</button>
                </form>
            @endif

            <form method="POST" action="{{ route('automation.scan-now') }}" class="d-flex align-items-center gap-1">
                @csrf
                <input type="hidden" name="timeframe" value="{{ $chartTimeframe }}">
                <button type="submit" class="btn btn-outline-primary btn-sm">Run Scan Now</button>
            </form>

            @if (! $agentSnapshot['portfolio_emergency_stop'])
                <form method="POST" action="{{ route('automation.emergency-stop') }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-danger btn-sm fw-semibold">Emergency Stop</button>
                </form>
            @else
                <form method="POST" action="{{ route('automation.emergency-clear') }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-success btn-sm">Clear Emergency Stop</button>
                </form>
            @endif

            <form method="POST" action="{{ route('automation.close-all') }}"
                  onsubmit="return confirm('Liquidate all open paper positions at current market quotes?');">
                @csrf
                <button type="submit" class="btn btn-outline-dark btn-sm">Close All Positions</button>
            </form>

            <a href="{{ route('automation.logs') }}" class="btn btn-outline-secondary btn-sm">View Agent Logs</a>

            @if (Auth::user()?->isAdmin())
                @if (! $agentSnapshot['global_emergency_stop'])
                    <form method="POST" action="{{ route('automation.global-emergency-stop') }}">
                        @csrf
                        <button type="submit" class="btn btn-danger btn-sm">Global Emergency Stop</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('automation.global-emergency-clear') }}">
                        @csrf
                        <button type="submit" class="btn btn-success btn-sm">Clear Global Stop</button>
                    </form>
                @endif
            @endif
        </div>
    </div>

    <div class="card-body py-3">
        @if ($agentSnapshot['global_emergency_stop'] || $agentSnapshot['portfolio_emergency_stop'])
            <div class="alert alert-danger py-2 small mb-3">
                <strong>EMERGENCY STOP ACTIVE:</strong> {{ $agentSnapshot['emergency_reason'] ?: 'Automated entries halted cleanly; protective SL/Target monitoring remains active.' }}
            </div>
        @elseif ($agentSnapshot['automation_paused'] && $agentSnapshot['pause_reason'])
            <div class="alert alert-warning py-2 small mb-3">
                <strong>New Entries Paused:</strong> {{ $agentSnapshot['pause_reason'] }}
            </div>
        @endif

        <div class="row g-3 small">
            <div class="col-6 col-md-3">
                <div class="text-muted">Scheduler &amp; Worker Health</div>
                <div class="fw-semibold mono">
                    Scheduler: <span id="agentSchedulerStatus">{{ $agentSnapshot['scheduler_status'] }}</span> &bull;
                    Worker: <span id="agentWorkerStatus">{{ $agentSnapshot['worker_status'] }}</span>
                </div>
                <div class="text-muted mono">
                    Last Beat: <span id="agentLastHeartbeat">{{ $agentSnapshot['last_heartbeat_at'] ? \Carbon\Carbon::parse($agentSnapshot['last_heartbeat_at'])->format('d M H:i:s') : 'Not recorded' }}</span><br>
                    Last Scan: <span id="agentLastScan">{{ $agentSnapshot['last_scan_at'] ? \Carbon\Carbon::parse($agentSnapshot['last_scan_at'])->format('d M H:i:s') : '—' }}</span> &bull;
                    Next: <span id="agentNextScan">{{ $agentSnapshot['next_scan_at'] ? \Carbon\Carbon::parse($agentSnapshot['next_scan_at'])->format('H:i') : '—' }}</span>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="text-muted">Queue &amp; Today's Scan Counts</div>
                <div class="fw-semibold mono" id="agentScanSummary">
                    Eval: {{ $agentSnapshot['metrics']['evaluated_count'] }} |
                    BUY: {{ $agentSnapshot['metrics']['buy_signals'] }} |
                    SELL: {{ $agentSnapshot['metrics']['sell_signals'] }} |
                    HOLD: {{ $agentSnapshot['metrics']['hold_decisions'] }} |
                    Rej: {{ $agentSnapshot['metrics']['rejected_signals'] }}
                </div>
                <div class="text-muted mono" id="agentQueueSummary">
                    Orders Exec: {{ $agentSnapshot['metrics']['executed_orders'] }} &bull;
                    Queued Jobs: {{ $agentSnapshot['queue_pending_jobs'] }} &bull;
                    Failed Jobs: {{ $agentSnapshot['queue_failed_jobs'] }}
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="text-muted">Aggregate Open Risk Utilization</div>
                <div class="fw-semibold mono" id="agentRiskNumbers">
                    ₹{{ number_format($agentSnapshot['metrics']['aggregate_open_risk'], 2) }} / ₹{{ number_format($agentSnapshot['metrics']['max_aggregate_risk'], 2) }}
                    ({{ number_format($agentSnapshot['metrics']['risk_utilization_pct'], 1) }}%)
                </div>
                <div class="progress mt-1" style="height: 7px;">
                    <div class="progress-bar {{ $agentSnapshot['metrics']['risk_utilization_pct'] >= 80 ? 'bg-danger' : 'bg-primary' }}"
                         id="agentRiskBar"
                         style="width: {{ $agentSnapshot['metrics']['risk_utilization_pct'] }}%"></div>
                </div>
                <div class="text-muted mt-1">{{ $agentSnapshot['session']['reason'] }}</div>
            </div>
            <div class="col-6 col-md-3">
                <div class="text-muted">Simulation Clock &amp; Latest Error</div>
                <form method="POST" action="{{ route('automation.simulation-mode') }}" class="d-flex flex-wrap gap-1 mt-1">
                    @csrf
                    <select name="data_mode" class="form-select form-select-sm" style="width: auto;">
                        <option value="DEMO" @selected($agentSnapshot['data_mode'] === 'DEMO')>DEMO</option>
                        <option value="HISTORICAL_REPLAY" @selected($agentSnapshot['data_mode'] === 'HISTORICAL_REPLAY')>HISTORICAL_REPLAY</option>
                    </select>
                    <input type="hidden" name="timeframe" value="{{ $chartTimeframe }}">
                    <button type="submit" class="btn btn-sm btn-outline-secondary">Apply</button>
                    @if ($agentSnapshot['data_mode'] === 'HISTORICAL_REPLAY')
                        <button type="submit" name="advance_replay" value="1" class="btn btn-sm btn-outline-info">Step Bar</button>
                    @endif
                </form>
                <div class="text-danger small mono mt-1" id="agentLatestError">
                    {{ $agentSnapshot['latest_error'] ? Str::limit($agentSnapshot['latest_error'], 75) : 'No errors logged' }}
                </div>
            </div>
        </div>
    </div>
</div>

{{-- Orders, Completed Trades & Audit Logs --}}
<div class="card border-0 shadow-sm rounded-3 mt-4">
    <div class="card-header bg-white border-bottom pt-3 pb-0">
        <ul class="nav nav-tabs card-header-tabs" role="tablist">
            <li class="nav-item">
                <button class="nav-link active fw-semibold" data-bs-toggle="tab" data-bs-target="#tab-orders" type="button">
                    Recent Orders ({{ $recentOrders->count() }})
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#tab-trades" type="button">
                    Completed Trades ({{ $completedTrades->count() }})
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#tab-logs" type="button">
                    Audit Decision Logs ({{ $decisionLogs->count() }})
                </button>
            </li>
        </ul>
    </div>
    <div class="card-body p-0">
        <div class="tab-content">
            <div class="tab-pane fade show active" id="tab-orders">
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0 small">
                        <thead class="table-light">
                        <tr>
                            <th>#</th>
                            <th>Time</th>
                            <th>Symbol</th>
                            <th>Side</th>
                            <th>Type / Style</th>
                            <th class="text-end">Qty</th>
                            <th class="text-end">Exec / Limit</th>
                            <th class="text-end">SL / Target</th>
                            <th class="text-end">Charges</th>
                            <th>Status</th>
                            <th class="text-end">Actions</th>
                        </tr>
                        </thead>
                        <tbody>
                        @forelse ($recentOrders as $order)
                            <tr>
                                <td class="mono">#{{ $order->id }}</td>
                                <td class="text-muted">{{ $order->created_at->format('d M H:i:s') }}</td>
                                <td class="fw-semibold">{{ $order->instrument->symbol }}</td>
                                <td>
                                    <span class="badge {{ $order->side->value === 'BUY' ? 'bg-primary' : 'bg-danger' }}">
                                        {{ $order->side->value }}
                                    </span>
                                </td>
                                <td>{{ $order->order_type->value }} / {{ $order->trading_style->value }}</td>
                                <td class="text-end mono">{{ $order->filled_quantity }}/{{ $order->quantity }}</td>
                                <td class="text-end mono">
                                    {{ $order->executed_price ? '₹' . number_format((float) $order->executed_price, 2) : ($order->limit_price ? 'Lmt ₹' . number_format((float) $order->limit_price, 2) : '—') }}
                                </td>
                                <td class="text-end mono">
                                    {{ $order->stop_loss_price ? '₹' . number_format((float) $order->stop_loss_price, 2) : '—' }}
                                    /
                                    {{ $order->target_price ? '₹' . number_format((float) $order->target_price, 2) : '—' }}
                                </td>
                                <td class="text-end mono">₹{{ number_format((float) $order->total_charges, 2) }}</td>
                                <td>
                                    @php
                                        $badgeClass = match ($order->status->value) {
                                            'FILLED' => 'bg-success',
                                            'OPEN' => 'bg-info text-dark',
                                            'CANCELLED' => 'bg-secondary',
                                            'REJECTED' => 'bg-danger',
                                            default => 'bg-warning text-dark',
                                        };
                                    @endphp
                                    <span class="badge {{ $badgeClass }}">{{ $order->status->value }}</span>
                                    @if ($order->rejection_reason)
                                        <div class="text-danger small">{{ $order->rejection_reason }}</div>
                                    @endif
                                </td>
                                <td class="text-end">
                                    @if ($order->status->value === 'OPEN')
                                        <form method="POST" action="{{ route('paper-orders.fill-demo', $order) }}" class="d-inline">
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-outline-success">Fill at LTP</button>
                                        </form>
                                        <form method="POST" action="{{ route('paper-orders.cancel', $order) }}" class="d-inline">
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-outline-secondary">Cancel</button>
                                        </form>
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="11" class="text-center text-muted py-4">No paper orders placed yet.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="tab-pane fade" id="tab-trades">
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0 small">
                        <thead class="table-light">
                        <tr>
                            <th>#</th>
                            <th>Exited</th>
                            <th>Symbol</th>
                            <th>Style</th>
                            <th class="text-end">Qty</th>
                            <th class="text-end">Entry</th>
                            <th class="text-end">Exit</th>
                            <th class="text-end">Gross P&L</th>
                            <th class="text-end">Charges</th>
                            <th class="text-end">Net P&L</th>
                            <th class="text-end">Return %</th>
                        </tr>
                        </thead>
                        <tbody>
                        @forelse ($completedTrades as $trade)
                            <tr>
                                <td class="mono">#{{ $trade->id }}</td>
                                <td class="text-muted">{{ $trade->exited_at->format('d M H:i:s') }}</td>
                                <td class="fw-semibold">{{ $trade->instrument->symbol }}</td>
                                <td>{{ $trade->trading_style->value }}</td>
                                <td class="text-end mono">{{ $trade->quantity }}</td>
                                <td class="text-end mono">₹{{ number_format((float) $trade->entry_price, 2) }}</td>
                                <td class="text-end mono">₹{{ number_format((float) $trade->exit_price, 2) }}</td>
                                <td class="text-end mono">₹{{ number_format((float) $trade->gross_pnl, 2) }}</td>
                                <td class="text-end mono">₹{{ number_format((float) $trade->total_charges, 2) }}</td>
                                <td class="text-end mono fw-bold {{ (float) $trade->net_pnl >= 0 ? 'text-success' : 'text-danger' }}">
                                    {{ (float) $trade->net_pnl >= 0 ? '+' : '' }}₹{{ number_format((float) $trade->net_pnl, 2) }}
                                </td>
                                <td class="text-end mono {{ (float) $trade->return_pct >= 0 ? 'text-success' : 'text-danger' }}">
                                    {{ number_format((float) $trade->return_pct, 2) }}%
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="11" class="text-center text-muted py-4">No completed round-trip trades yet.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="tab-pane fade" id="tab-logs">
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0 small">
                        <thead class="table-light">
                        <tr>
                            <th>Time</th>
                            <th>Event</th>
                            <th>Decision</th>
                            <th>Symbol</th>
                            <th>Reason</th>
                        </tr>
                        </thead>
                        <tbody>
                        @forelse ($decisionLogs as $log)
                            <tr>
                                <td class="text-muted">{{ $log->logged_at->format('d M H:i:s') }}</td>
                                <td><code>{{ $log->event_type }}</code></td>
                                <td>
                                    <span class="badge {{ $log->decision === 'REJECTED' ? 'bg-danger' : ($log->decision === 'EXECUTED' ? 'bg-success' : 'bg-secondary') }}">
                                        {{ $log->decision }}
                                    </span>
                                </td>
                                <td class="fw-semibold">{{ $log->instrument?->symbol ?? '—' }}</td>
                                <td>{{ $log->reason }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted py-4">No decision logs recorded yet.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

{{-- Autonomous Agent Control Center --}}
@php
    $statusBadgeMap = [
        'RUNNING' => 'bg-success',
        'SIMULATION_MODE' => 'bg-info text-dark',
        'PAUSED' => 'bg-warning text-dark',
        'MARKET_CLOSED' => 'bg-secondary',
        'DATA_UNAVAILABLE' => 'bg-warning text-dark',
        'RISK_LIMIT_REACHED' => 'bg-danger',
        'WORKER_OFFLINE' => 'bg-danger',
        'EMERGENCY_STOP' => 'bg-danger',
    ];
    $agentBadgeClass = $statusBadgeMap[$agentSnapshot['agent_status']] ?? 'bg-secondary';
@endphp
<div class="card border-0 shadow-sm rounded-3 mb-4" id="agentControlCenter">
    <div class="card-header bg-white border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <h5 class="mb-0 fw-bold">Agent Control Center</h5>
            <span class="badge {{ $agentBadgeClass }}" id="agentStatusBadge">{{ $agentSnapshot['agent_status'] }}</span>
            <span class="badge bg-light text-dark border" id="agentSessionBadge">
                {{ $agentSnapshot['session']['status'] }} ({{ $agentSnapshot['session']['ist_time'] }})
            </span>
            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning" id="agentDataModeBadge">
                Mode: {{ $agentSnapshot['data_mode'] }} &bull; Source: {{ $agentSnapshot['data_source'] }}
            </span>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            @if (! $agentSnapshot['automation_enabled'])
                <form method="POST" action="{{ route('automation.start') }}">
                    @csrf
                    <button type="submit" class="btn btn-success btn-sm fw-semibold">Start Automation</button>
                </form>
            @elseif ($agentSnapshot['automation_paused'])
                <form method="POST" action="{{ route('automation.resume') }}">
                    @csrf
                    <button type="submit" class="btn btn-success btn-sm fw-semibold">Resume Automation</button>
                </form>
            @else
                <form method="POST" action="{{ route('automation.pause') }}">
                    @csrf
                    <button type="submit" class="btn btn-warning btn-sm fw-semibold">Pause New Entries</button>
                </form>
            @endif

            <form method="POST" action="{{ route('automation.scan-now') }}" class="d-flex align-items-center gap-1">
                @csrf
                <input type="hidden" name="timeframe" value="{{ $chartTimeframe }}">
                <button type="submit" class="btn btn-outline-primary btn-sm">Run Scan Now</button>
            </form>

            @if (! $agentSnapshot['portfolio_emergency_stop'])
                <form method="POST" action="{{ route('automation.emergency-stop') }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-danger btn-sm fw-semibold">Emergency Stop</button>
                </form>
            @else
                <form method="POST" action="{{ route('automation.emergency-clear') }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-success btn-sm">Clear Emergency Stop</button>
                </form>
            @endif

            <form method="POST" action="{{ route('automation.close-all') }}"
                  onsubmit="return confirm('Liquidate all open paper positions at current market quotes?');">
                @csrf
                <button type="submit" class="btn btn-outline-dark btn-sm">Close All Positions</button>
            </form>

            <a href="{{ route('automation.logs') }}" class="btn btn-outline-secondary btn-sm">View Agent Logs</a>

            @if (Auth::user()?->isAdmin())
                @if (! $agentSnapshot['global_emergency_stop'])
                    <form method="POST" action="{{ route('automation.global-emergency-stop') }}">
                        @csrf
                        <button type="submit" class="btn btn-danger btn-sm">Global Emergency Stop</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('automation.global-emergency-clear') }}">
                        @csrf
                        <button type="submit" class="btn btn-success btn-sm">Clear Global Stop</button>
                    </form>
                @endif
            @endif
        </div>
    </div>

    <div class="card-body py-3">
        @if ($agentSnapshot['global_emergency_stop'] || $agentSnapshot['portfolio_emergency_stop'])
            <div class="alert alert-danger py-2 small mb-3">
                <strong>EMERGENCY STOP ACTIVE:</strong> {{ $agentSnapshot['emergency_reason'] ?: 'Automated entries halted cleanly; protective SL/Target monitoring remains active.' }}
            </div>
        @elseif ($agentSnapshot['automation_paused'] && $agentSnapshot['pause_reason'])
            <div class="alert alert-warning py-2 small mb-3">
                <strong>New Entries Paused:</strong> {{ $agentSnapshot['pause_reason'] }}
            </div>
        @endif

        <div class="row g-3 small">
            <div class="col-6 col-md-3">
                <div class="text-muted">Scheduler &amp; Worker Health</div>
                <div class="fw-semibold mono">
                    Scheduler: <span id="agentSchedulerStatus">{{ $agentSnapshot['scheduler_status'] }}</span> &bull;
                    Worker: <span id="agentWorkerStatus">{{ $agentSnapshot['worker_status'] }}</span>
                </div>
                <div class="text-muted mono">
                    Last Beat: <span id="agentLastHeartbeat">{{ $agentSnapshot['last_heartbeat_at'] ? \Carbon\Carbon::parse($agentSnapshot['last_heartbeat_at'])->format('d M H:i:s') : 'Not recorded' }}</span><br>
                    Last Scan: <span id="agentLastScan">{{ $agentSnapshot['last_scan_at'] ? \Carbon\Carbon::parse($agentSnapshot['last_scan_at'])->format('d M H:i:s') : '—' }}</span> &bull;
                    Next: <span id="agentNextScan">{{ $agentSnapshot['next_scan_at'] ? \Carbon\Carbon::parse($agentSnapshot['next_scan_at'])->format('H:i') : '—' }}</span>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="text-muted">Queue &amp; Today's Scan Counts</div>
                <div class="fw-semibold mono" id="agentScanSummary">
                    Eval: {{ $agentSnapshot['metrics']['evaluated_count'] }} |
                    BUY: {{ $agentSnapshot['metrics']['buy_signals'] }} |
                    SELL: {{ $agentSnapshot['metrics']['sell_signals'] }} |
                    HOLD: {{ $agentSnapshot['metrics']['hold_decisions'] }} |
                    Rej: {{ $agentSnapshot['metrics']['rejected_signals'] }}
                </div>
                <div class="text-muted mono" id="agentQueueSummary">
                    Orders Exec: {{ $agentSnapshot['metrics']['executed_orders'] }} &bull;
                    Queued Jobs: {{ $agentSnapshot['queue_pending_jobs'] }} &bull;
                    Failed Jobs: {{ $agentSnapshot['queue_failed_jobs'] }}
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="text-muted">Aggregate Open Risk Utilization</div>
                <div class="fw-semibold mono" id="agentRiskNumbers">
                    ₹{{ number_format($agentSnapshot['metrics']['aggregate_open_risk'], 2) }} / ₹{{ number_format($agentSnapshot['metrics']['max_aggregate_risk'], 2) }}
                    ({{ number_format($agentSnapshot['metrics']['risk_utilization_pct'], 1) }}%)
                </div>
                <div class="progress mt-1" style="height: 7px;">
                    <div class="progress-bar {{ $agentSnapshot['metrics']['risk_utilization_pct'] >= 80 ? 'bg-danger' : 'bg-primary' }}"
                         id="agentRiskBar"
                         style="width: {{ $agentSnapshot['metrics']['risk_utilization_pct'] }}%"></div>
                </div>
                <div class="text-muted mt-1">{{ $agentSnapshot['session']['reason'] }}</div>
            </div>
            <div class="col-6 col-md-3">
                <div class="text-muted">Simulation Clock &amp; Latest Error</div>
                <form method="POST" action="{{ route('automation.simulation-mode') }}" class="d-flex flex-wrap gap-1 mt-1">
                    @csrf
                    <select name="data_mode" class="form-select form-select-sm" style="width: auto;">
                        <option value="DEMO" @selected($agentSnapshot['data_mode'] === 'DEMO')>DEMO</option>
                        <option value="HISTORICAL_REPLAY" @selected($agentSnapshot['data_mode'] === 'HISTORICAL_REPLAY')>HISTORICAL_REPLAY</option>
                    </select>
                    <input type="hidden" name="timeframe" value="{{ $chartTimeframe }}">
                    <button type="submit" class="btn btn-sm btn-outline-secondary">Apply</button>
                    @if ($agentSnapshot['data_mode'] === 'HISTORICAL_REPLAY')
                        <button type="submit" name="advance_replay" value="1" class="btn btn-sm btn-outline-info">Step Bar</button>
                    @endif
                </form>
                <div class="text-danger small mono mt-1" id="agentLatestError">
                    {{ $agentSnapshot['latest_error'] ? Str::limit($agentSnapshot['latest_error'], 75) : 'No errors logged' }}
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/luxon@3.5.0/build/global/luxon.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chartjs-adapter-luxon@1.3.1/dist/chartjs-adapter-luxon.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chartjs-chart-financial@0.2.1/dist/chartjs-chart-financial.min.js"></script>
<script>
    (function () {
        const maxRiskAllowed = {{ (float) $summary['max_risk_per_trade'] }};
        const instrumentEl = document.getElementById('instrument_id');
        const sideEl = document.getElementById('side');
        const orderTypeEl = document.getElementById('order_type');
        const qtyEl = document.getElementById('quantity');
        const limitGroup = document.getElementById('limitPriceGroup');
        const limitEl = document.getElementById('limit_price');
        const riskGroup = document.getElementById('riskLevelsGroup');
        const slEl = document.getElementById('stop_loss_price');
        const targetEl = document.getElementById('target_price');
        const submitBtn = document.getElementById('submitOrderBtn');
        const orderValEl = document.getElementById('previewOrderValue');
        const riskValEl = document.getElementById('previewRiskValue');
        const maxQtyEl = document.getElementById('previewMaxQty');

        function getSelectedMarketPrice() {
            const opt = instrumentEl.options[instrumentEl.selectedIndex];
            return opt ? parseFloat(opt.getAttribute('data-price') || '0') : 0;
        }

        function suggestDefaultLevels(force) {
            const price = getSelectedMarketPrice();
            if (!price) return;
            if (force || !slEl.value) {
                slEl.value = Math.max(0.05, Math.round((price * 0.98) * 20) / 20).toFixed(2);
            }
            if (force || !limitEl.value) {
                limitEl.value = price.toFixed(2);
            }
            if (force && !targetEl.value) {
                targetEl.value = (Math.round((price * 1.04) * 20) / 20).toFixed(2);
            }
        }

        function updateFormUi() {
            const isBuy = sideEl.value === 'BUY';
            const isLimit = orderTypeEl.value === 'LIMIT';

            limitGroup.style.display = isLimit ? 'block' : 'none';
            limitEl.required = isLimit;

            riskGroup.style.display = isBuy ? 'flex' : 'none';
            slEl.required = isBuy;

            submitBtn.textContent = isBuy ? 'Place Paper BUY Order' : 'Place Paper SELL Order';
            submitBtn.className = isBuy ? 'btn btn-primary w-100 fw-semibold' : 'btn btn-danger w-100 fw-semibold';

            const marketPrice = getSelectedMarketPrice();
            const entryPrice = isLimit && limitEl.value ? parseFloat(limitEl.value) : marketPrice;
            const qty = Math.max(0, parseInt(qtyEl.value || '0', 10));
            const sl = parseFloat(slEl.value || '0');

            orderValEl.textContent = '₹' + (entryPrice * qty).toFixed(2);

            if (isBuy && entryPrice > 0 && sl > 0 && entryPrice > sl) {
                const riskPerShare = entryPrice - sl;
                const totalRisk = riskPerShare * qty;
                riskValEl.textContent = '₹' + totalRisk.toFixed(2);
                riskValEl.className = totalRisk > maxRiskAllowed ? 'text-danger' : 'text-success';
                maxQtyEl.textContent = Math.floor(maxRiskAllowed / riskPerShare) + ' shares';
            } else {
                riskValEl.textContent = isBuy ? 'Invalid SL' : 'N/A (Exit)';
                riskValEl.className = isBuy ? 'text-danger' : '';
                maxQtyEl.textContent = '—';
            }
        }

        document.querySelectorAll('.select-instrument-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const instId = btn.getAttribute('data-id');
                instrumentEl.value = instId;
                suggestDefaultLevels(true);
                updateFormUi();
                const chartInstSelect = document.getElementById('chartInstrumentSelect');
                if (chartInstSelect && chartInstSelect.value !== instId) {
                    chartInstSelect.value = instId;
                    loadChartData();
                }
                window.scrollTo({ top: 0, behavior: 'smooth' });
            });
        });

        instrumentEl.addEventListener('change', function () {
            suggestDefaultLevels(true);
            updateFormUi();
        });
        sideEl.addEventListener('change', updateFormUi);
        orderTypeEl.addEventListener('change', updateFormUi);
        qtyEl.addEventListener('input', updateFormUi);
        limitEl.addEventListener('input', updateFormUi);
        slEl.addEventListener('input', updateFormUi);

        suggestDefaultLevels(false);
        updateFormUi();

        // Chart.js Candlestick & Technical Indicators
        let currentPayload = @json($chartPayload);
        let mainChart = null;
        let oscChart = null;

        const chartInstEl = document.getElementById('chartInstrumentSelect');
        const chartTfEl = document.getElementById('chartTimeframeSelect');
        const oscSelectEl = document.getElementById('oscillatorSelect');
        const sourceBadgeEl = document.getElementById('chartSourceBadge');

        function formatNum(val, digits = 2) {
            return val === null || val === undefined ? '—' : Number(val).toFixed(digits);
        }

        function mapSeries(candles, values) {
            return candles.map((c, idx) => ({
                x: c.x,
                y: values && values[idx] !== undefined ? values[idx] : null
            }));
        }

        function renderCharts(payload) {
            if (!payload || !payload.candles || !payload.candles.length) {
                return;
            }
            currentPayload = payload;
            const candles = payload.candles;
            const ind = payload.indicators;
            const latest = payload.latest || {};

            sourceBadgeEl.textContent = payload.is_demo_candles ? 'DEMO CANDLES' : 'IMPORTED CSV';
            sourceBadgeEl.className = payload.is_demo_candles
                ? 'badge bg-warning-subtle text-warning-emphasis'
                : 'badge bg-success-subtle text-success-emphasis';

            document.getElementById('telSma20').textContent = '₹' + formatNum(latest.sma_20);
            document.getElementById('telEma').textContent = formatNum(latest.ema_9) + ' / ' + formatNum(latest.ema_21);
            document.getElementById('telRsi').textContent = formatNum(latest.rsi_14);
            document.getElementById('telMacd').textContent = formatNum(latest.macd, 3) + ' (Sig ' + formatNum(latest.macd_signal, 3) + ')';
            document.getElementById('telAtrAdx').textContent = formatNum(latest.atr_14) + ' / ' + formatNum(latest.adx_14);
            document.getElementById('telRvolSlope').textContent = formatNum(latest.rvol_20) + 'x / ' + formatNum(latest.regression_slope, 3);

            const datasets = [
                {
                    label: payload.instrument.symbol + ' (' + payload.timeframe.toUpperCase() + ')',
                    type: 'candlestick',
                    data: candles.map(c => ({ x: c.x, o: c.o, h: c.h, l: c.l, c: c.c })),
                    color: { up: '#198754', down: '#dc3545', unchanged: '#6c757d' }
                }
            ];

            if (document.getElementById('toggleSma20').checked) {
                datasets.push({
                    label: 'SMA 20',
                    type: 'line',
                    data: mapSeries(candles, ind.sma_20),
                    borderColor: '#0d6efd',
                    borderWidth: 1.5,
                    pointRadius: 0
                });
            }
            if (document.getElementById('toggleEma9').checked) {
                datasets.push({
                    label: 'EMA 9',
                    type: 'line',
                    data: mapSeries(candles, ind.ema_9),
                    borderColor: '#fd7e14',
                    borderWidth: 1.5,
                    pointRadius: 0
                });
            }
            if (document.getElementById('toggleVwap').checked) {
                datasets.push({
                    label: 'VWAP',
                    type: 'line',
                    data: mapSeries(candles, ind.vwap),
                    borderColor: '#6f42c1',
                    borderWidth: 1.5,
                    borderDash: [4, 4],
                    pointRadius: 0
                });
            }
            if (document.getElementById('toggleBollinger').checked && ind.bollinger) {
                datasets.push({
                    label: 'BB Upper',
                    type: 'line',
                    data: mapSeries(candles, ind.bollinger.upper),
                    borderColor: 'rgba(13, 202, 240, 0.75)',
                    borderWidth: 1,
                    pointRadius: 0
                });
                datasets.push({
                    label: 'BB Lower',
                    type: 'line',
                    data: mapSeries(candles, ind.bollinger.lower),
                    borderColor: 'rgba(13, 202, 240, 0.75)',
                    borderWidth: 1,
                    pointRadius: 0
                });
            }

            if (mainChart) mainChart.destroy();
            mainChart = new Chart(document.getElementById('candlestickChart').getContext('2d'), {
                type: 'candlestick',
                data: { datasets: datasets },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    plugins: { legend: { position: 'top', labels: { boxWidth: 12, font: { size: 11 } } } },
                    scales: {
                        x: { type: 'time', time: { tooltipFormat: 'dd MMM yyyy HH:mm' } },
                        y: { position: 'right' }
                    }
                }
            });

            renderOscillatorChart();
        }

        function renderOscillatorChart() {
            if (!currentPayload || !currentPayload.candles) return;
            const candles = currentPayload.candles;
            const ind = currentPayload.indicators;
            const mode = oscSelectEl.value;
            let oscDatasets = [];

            if (mode === 'rsi') {
                oscDatasets = [{
                    label: 'RSI (14)',
                    type: 'line',
                    data: mapSeries(candles, ind.rsi_14),
                    borderColor: '#6f42c1',
                    borderWidth: 1.6,
                    pointRadius: 0
                }];
            } else if (mode === 'macd') {
                oscDatasets = [
                    {
                        label: 'MACD',
                        type: 'line',
                        data: mapSeries(candles, ind.macd.macd),
                        borderColor: '#0d6efd',
                        borderWidth: 1.5,
                        pointRadius: 0
                    },
                    {
                        label: 'Signal',
                        type: 'line',
                        data: mapSeries(candles, ind.macd.signal),
                        borderColor: '#fd7e14',
                        borderWidth: 1.5,
                        pointRadius: 0
                    },
                    {
                        label: 'Histogram',
                        type: 'bar',
                        data: mapSeries(candles, ind.macd.histogram),
                        backgroundColor: candles.map((_, i) => (ind.macd.histogram[i] || 0) >= 0 ? 'rgba(25,135,84,0.5)' : 'rgba(220,53,69,0.5)')
                    }
                ];
            } else {
                oscDatasets = [{
                    label: 'Volume',
                    type: 'bar',
                    data: candles.map(c => ({ x: c.x, y: c.volume })),
                    backgroundColor: candles.map(c => c.c >= c.o ? 'rgba(25,135,84,0.55)' : 'rgba(220,53,69,0.55)')
                }];
            }

            if (oscChart) oscChart.destroy();
            oscChart = new Chart(document.getElementById('oscillatorChart').getContext('2d'), {
                type: 'line',
                data: { datasets: oscDatasets },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { position: 'top', labels: { boxWidth: 12, font: { size: 11 } } } },
                    scales: {
                        x: { type: 'time' },
                        y: { position: 'right' }
                    }
                }
            });
        }

        async function loadChartData() {
            const url = `{{ route('market-data.candles') }}?instrument_id=${chartInstEl.value}&timeframe=${chartTfEl.value}`;
            const resp = await fetch(url, { headers: { 'Accept': 'application/json' } });
            if (resp.ok) {
                const payload = await resp.json();
                renderCharts(payload);
            }
        }

        if (chartInstEl && chartTfEl) {
            chartInstEl.addEventListener('change', loadChartData);
            chartTfEl.addEventListener('change', loadChartData);
            oscSelectEl.addEventListener('change', renderOscillatorChart);
            document.querySelectorAll('.overlay-toggle').forEach(cb => cb.addEventListener('change', () => renderCharts(currentPayload)));
            if (currentPayload) {
                renderCharts(currentPayload);
            }
        }

        const pollSeconds = {{ max(5, (int) config('trading.automation.polling_interval_seconds', 15)) }};
        async function refreshAgentTelemetry() {
            if (document.hidden) return;
            try {
                const resp = await fetch('{{ route('automation.status') }}', { headers: { 'Accept': 'application/json' } });
                if (!resp.ok) return;
                const d = await resp.json();
                const statusEl = document.getElementById('agentStatusBadge');
                const schedEl = document.getElementById('agentSchedulerStatus');
                const workerEl = document.getElementById('agentWorkerStatus');
                const scanEl = document.getElementById('agentScanSummary');
                const riskEl = document.getElementById('agentRiskNumbers');
                const riskBar = document.getElementById('agentRiskBar');
                const errEl = document.getElementById('agentLatestError');
                if (statusEl) statusEl.textContent = d.agent_status;
                if (schedEl) schedEl.textContent = d.scheduler_status;
                if (workerEl) workerEl.textContent = d.worker_status;
                if (scanEl && d.metrics) {
                    scanEl.textContent = `Eval: ${d.metrics.evaluated_count} | BUY: ${d.metrics.buy_signals} | SELL: ${d.metrics.sell_signals} | HOLD: ${d.metrics.hold_decisions} | Rej: ${d.metrics.rejected_signals}`;
                }
                if (riskEl && d.metrics) {
                    riskEl.textContent = `₹${Number(d.metrics.aggregate_open_risk).toFixed(2)} / ₹${Number(d.metrics.max_aggregate_risk).toFixed(2)} (${Number(d.metrics.risk_utilization_pct).toFixed(1)}%)`;
                }
                if (riskBar && d.metrics) {
                    riskBar.style.width = `${d.metrics.risk_utilization_pct}%`;
                }
                if (errEl) {
                    errEl.textContent = d.latest_error ? d.latest_error.slice(0, 75) : 'No errors logged';
                }
            } catch (_) {
                // Keep UI quiet on transient network hiccups.
            }
        }
        setInterval(refreshAgentTelemetry, pollSeconds * 1000);
    })();
</script>
@endpush
