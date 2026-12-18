@extends('layouts.app')

@section('title', 'Paper Trading Command Center')

@section('content')
@php
    $learningSummary = $learningSummary ?? ['total_investigated' => 0, 'completed_count' => 0, 'insufficient_data_count' => 0, 'win_rate_pct' => 0, 'avg_confidence_pct' => 0, 'experiment_counts' => ['proposed' => 0, 'validated' => 0, 'promoted' => 0, 'rejected' => 0, 'rolled_back' => 0], 'advanced_engine' => []];
    $adv = $learningSummary['advanced_engine'] ?? [];
    $predMetrics = $adv['prediction_metrics'] ?? [];
    $predictiveForecasts = $predictiveForecasts ?? [];
    $portfolioEquitySeries = $portfolioEquitySeries ?? [];
    $aiTimeline = $aiTimeline ?? collect();
    $systemHealthMatrix = $systemHealthMatrix ?? [];
    $latestAutoLog = $recentAutomationLogs->first();
    $latestAutoLearning = is_array($latestAutoLog?->indicators_json['learning_evidence'] ?? null) ? $latestAutoLog->indicators_json['learning_evidence'] : [];
    $isPredictiveShadow = (bool) config('trading.learning.predictive.shadow_mode', true);
@endphp

<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
    <div class="min-w-0">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <h3 class="fw-bold mb-0 text-truncate">#{{ $portfolio->id }} · {{ $portfolio->data_mode ?: 'DEMO' }} · {{ $portfolio->name }}</h3>
            <span class="badge {{ $portfolio->data_mode === 'LIVE_MARKET_PAPER' ? 'bg-success-subtle text-success-emphasis border border-success-subtle' : 'bg-warning-subtle text-warning-emphasis border border-warning' }}">
                {{ match ($portfolio->data_mode) {
                    'LIVE_MARKET_PAPER' => 'Upstox market data · Virtual orders only',
                    'HISTORICAL_REPLAY' => 'Historical replay · Virtual orders only',
                    default => 'DEMO REFERENCE PRICES (Simulated - Not Live NSE Feed)',
                } }}
            </span>
        </div>
        <div class="text-muted small">
            Market: <strong>NSE Equities</strong> &bull;
            Risk/Trade Limit: <strong>{{ number_format((float) $portfolio->risk_per_trade_pct, 2) }}% (₹{{ number_format($summary['max_risk_per_trade'], 2) }})</strong> &bull;
            Max Daily Loss: <strong>{{ number_format((float) $portfolio->max_daily_loss_pct, 2) }}% (₹{{ number_format($summary['max_daily_loss'], 2) }})</strong> &bull;
            Stop-Loss: <strong>Mandatory</strong> &bull;
            Paper Trading: <strong>{{ config('trading.paper_only', true) ? 'ENABLED' : 'OFF' }}</strong> &bull;
            Real Money: <strong>{{ config('trading.real_trading_enabled', false) ? 'ENABLED' : 'DISABLED' }}</strong> &bull;
            Predictive Shadow: <strong>{{ $isPredictiveShadow ? 'TRUE' : 'FALSE' }}</strong>
        </div>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-2">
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

{{-- AI Trading Command Center: AI Intelligence, Predictive Forecast & Self-Learning Summary --}}
<div class="row g-3 mb-4" id="aiCommandCenterGrid">
    {{-- C. AI Intelligence Center --}}
    <div class="col-12 col-xl-4">
        <section class="card h-100" aria-label="AI Intelligence Center">
            <div class="card-header py-2 d-flex justify-content-between align-items-center">
                <h6 class="mb-0 fw-bold">AI Intelligence Center</h6>
                <span class="badge bg-primary-subtle text-primary-emphasis">{{ $chartInstrument?->symbol ?? 'NSE' }} · {{ strtoupper($chartTimeframe) }}</span>
            </div>
            <div class="card-body small">
                @if ($latestAutoLog !== null)
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="text-muted">Latest Evaluation</span>
                        <span class="mono">{{ $latestAutoLog->created_at?->timezone('Asia/Kolkata')->format('d M H:i:s') }} IST</span>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                        <span class="badge {{ $latestAutoLog->decision === 'BUY' ? 'bg-success' : ($latestAutoLog->decision === 'SELL' ? 'bg-primary' : ($latestAutoLog->decision === 'REJECTED' ? 'bg-danger' : 'bg-secondary')) }}">
                            {{ $latestAutoLog->decision }}
                        </span>
                        <strong>{{ $latestAutoLog->strategy?->code ?? 'Strategy' }}</strong>
                        <span class="text-muted">Regime: <strong>{{ $latestAutoLearning['regime'] ?? ($intelligence['behaviour']['regime'] ?? '—') }}</strong></span>
                    </div>
                    <div class="row g-2 mono mb-2">
                        <div class="col-6">
                            <div class="p-2 rounded bg-light border">
                                <div class="text-muted" style="font-size:0.7rem;">Decision Confidence</div>
                                <strong>{{ isset($latestAutoLog->indicators_json['calibrated_confidence']) ? number_format((float) $latestAutoLog->indicators_json['calibrated_confidence'] * 100.0, 1).'%' : 'N/A' }}</strong>
                            </div>
                        </div>
                        <div class="col-6">
                            <div class="p-2 rounded bg-light border">
                                <div class="text-muted" style="font-size:0.7rem;">Memory Samples</div>
                                <strong>{{ (int) ($latestAutoLearning['memory_sample_size'] ?? 0) }} ({{ (int) ($latestAutoLearning['memory_wins'] ?? 0) }}W/{{ (int) ($latestAutoLearning['memory_losses'] ?? 0) }}L)</strong>
                            </div>
                        </div>
                    </div>
                    <div class="text-muted">{{ \Illuminate\Support\Str::limit((string) ($latestAutoLog->reason ?? 'Risk & regime verified.'), 140) }}</div>
                @else
                    <div class="text-muted py-3">No AI strategy evaluations recorded for this portfolio yet. Run a scan or enable automation during NSE hours (09:15–15:30 IST).</div>
                @endif
            </div>
        </section>
    </div>

    {{-- D. Predictive Intelligence Dashboard --}}
    <div class="col-12 col-xl-4">
        <section class="card h-100" aria-label="Predictive Intelligence Dashboard">
            <div class="card-header py-2 d-flex justify-content-between align-items-center">
                <h6 class="mb-0 fw-bold">Predictive Intelligence (15m/1h/1d)</h6>
                <span class="badge {{ $isPredictiveShadow ? 'bg-warning text-dark' : 'bg-success' }}">
                    {{ $isPredictiveShadow ? 'SHADOW MODE' : 'LIVE FILTER' }}
                </span>
            </div>
            <div class="card-body small">
                @php
                    $f15 = $predictiveForecasts['15m'] ?? null;
                @endphp
                @if (is_array($f15) && ($f15['status'] ?? '') === 'READY')
                    <div class="d-flex justify-content-between mb-1">
                        <span class="fw-semibold">{{ $chartInstrument?->symbol }} · {{ $f15['market_regime'] ?? 'NORMAL' }}</span>
                        <span class="mono">Conf: <strong>{{ number_format((float) $f15['calibrated_confidence'] * 100.0, 1) }}%</strong></span>
                    </div>
                    <div class="st-prob-bar mb-1" title="Bullish / Sideways / Bearish Probability">
                        <div class="st-prob-bull" style="width: {{ (float) $f15['prob_bullish'] * 100.0 }}%"></div>
                        <div class="st-prob-side" style="width: {{ (float) $f15['prob_sideways'] * 100.0 }}%"></div>
                        <div class="st-prob-bear" style="width: {{ (float) $f15['prob_bearish'] * 100.0 }}%"></div>
                    </div>
                    <div class="d-flex justify-content-between mono text-muted mb-2" style="font-size:0.74rem;">
                        <span class="text-success">Bull {{ number_format((float) $f15['prob_bullish'] * 100.0, 1) }}%</span>
                        <span>Side {{ number_format((float) $f15['prob_sideways'] * 100.0, 1) }}%</span>
                        <span class="text-danger">Bear {{ number_format((float) $f15['prob_bearish'] * 100.0, 1) }}%</span>
                    </div>
                    <div class="row g-2 mono mb-2">
                        <div class="col-4">
                            <div class="p-1 px-2 rounded bg-light border">
                                <div class="text-muted" style="font-size:0.68rem;">P(Target)</div>
                                <strong>{{ number_format((float) $f15['prob_target_before_sl'] * 100.0, 1) }}%</strong>
                            </div>
                        </div>
                        <div class="col-4">
                            <div class="p-1 px-2 rounded bg-light border">
                                <div class="text-muted" style="font-size:0.68rem;">EV (Net)</div>
                                <strong class="{{ (float) $f15['expected_value_amount'] >= 0 ? 'text-success' : 'text-danger' }}">₹{{ number_format((float) $f15['expected_value_amount'], 2) }}</strong>
                            </div>
                        </div>
                        <div class="col-4">
                            <div class="p-1 px-2 rounded bg-light border">
                                <div class="text-muted" style="font-size:0.68rem;">Vol / Move</div>
                                <strong>{{ number_format((float) $f15['realized_volatility_pct'], 2) }}%</strong>
                            </div>
                        </div>
                    </div>
                    @php $activeMvDash = $predMetrics['active_model_version'] ?? null; @endphp
                    <div class="d-flex flex-wrap gap-2 text-muted mono" style="font-size:0.74rem;">
                        <span>Breakout: {{ number_format((float) $f15['prob_breakout'] * 100.0, 0) }}%</span>
                        <span>&bull; False: {{ number_format((float) $f15['prob_false_breakout'] * 100.0, 0) }}%</span>
                        <span>&bull; Logged: {{ (int) ($predMetrics['total_predictions'] ?? 0) }} ({{ (int) ($predMetrics['resolved_count'] ?? 0) }} res)</span>
                        @if (is_array($activeMvDash))
                            <span>&bull; Model: {{ $activeMvDash['version'] }}</span>
                        @endif
                    </div>
                    @php $latestSelLog = ($adv['recent_strategy_selections'] ?? collect())->first(); @endphp
                    @if ($latestSelLog !== null)
                        @php $latestSel = $latestSelLog->indicators_json['strategy_selection'] ?? []; @endphp
                        <div class="mt-1 small text-muted" style="font-size:0.72rem;">
                            Selector: <strong>{{ $latestSel['selected_strategy_code'] ?? 'HOLD' }}</strong>
                            ({{ $latestSelLog->instrument?->symbol ?? 'NSE' }})
                        </div>
                    @endif
                @else
                    <div class="text-muted py-2">
                        {{ $f15['explanation'] ?? 'Insufficient historical candles (minimum 35) for quantitative probability prediction.' }}
                    </div>
                @endif
                <div class="mt-2 pt-2 border-top d-flex justify-content-between align-items-center" style="font-size:0.75rem;">
                    <span class="text-muted">Predictions &ne; Executed Orders</span>
                    <a href="{{ route('learning.index') }}#predictiveIntelligenceCard" class="fw-semibold text-decoration-none">Open Calibration &rarr;</a>
                </div>
            </div>
        </section>
    </div>

    {{-- E. Advanced Self-Learning Center --}}
    <div class="col-12 col-xl-4">
        <section class="card h-100" aria-label="Advanced Self-Learning Center">
            <div class="card-header py-2 d-flex justify-content-between align-items-center">
                <h6 class="mb-0 fw-bold">Self-Learning Center</h6>
                <span class="badge {{ ($adv['paper_adaptation_enabled'] ?? false) ? 'bg-success' : 'bg-secondary' }}">
                    {{ ($adv['paper_adaptation_enabled'] ?? false) ? 'ACTIVE' : 'PAUSED' }}
                </span>
            </div>
            <div class="card-body small">
                <div class="row g-2 mono mb-2">
                    <div class="col-4">
                        <div class="p-2 rounded bg-light border">
                            <div class="text-muted" style="font-size:0.7rem;">Memories</div>
                            <strong>{{ (int) ($adv['total_memories'] ?? 0) }}</strong>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="p-2 rounded bg-light border">
                            <div class="text-muted" style="font-size:0.7rem;">Investigated</div>
                            <strong>{{ (int) ($learningSummary['completed_count'] ?? 0) }}</strong>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="p-2 rounded bg-light border">
                            <div class="text-muted" style="font-size:0.7rem;">Unknown</div>
                            <strong>{{ (int) ($adv['unknown_count'] ?? 0) }}</strong>
                        </div>
                    </div>
                </div>
                <div class="text-muted mb-2 mono" style="font-size:0.75rem;">
                    Experiments: Prop {{ (int) ($learningSummary['experiment_counts']['proposed'] ?? 0) }} &bull;
                    Val {{ (int) ($learningSummary['experiment_counts']['validated'] ?? 0) }} &bull;
                    Prom {{ (int) ($learningSummary['experiment_counts']['promoted'] ?? 0) }} &bull;
                    RB {{ (int) ($learningSummary['experiment_counts']['rolled_back'] ?? 0) }}
                </div>
                <div class="text-muted" style="font-size:0.76rem;">
                    Next 16:15 IST Review: <strong>{{ $adv['next_review_ist'] ?? '16:15 IST' }}</strong>
                </div>
                <div class="mt-2 pt-2 border-top d-flex justify-content-between align-items-center" style="font-size:0.75rem;">
                    <span class="text-muted">Brier: {{ isset($predMetrics['mean_brier_score']) && $predMetrics['mean_brier_score'] !== null ? number_format((float) $predMetrics['mean_brier_score'], 4) : 'Insufficient sample' }}</span>
                    <a href="{{ route('learning.index') }}" class="fw-semibold text-decoration-none">Open Learning Hub &rarr;</a>
                </div>
            </div>
        </section>
    </div>
</div>

{{-- Autonomous Agent Control Center --}}
@php
    $statusBadgeMap = [
        'RUNNING' => 'bg-success',
        'SIMULATION_MODE' => 'bg-info text-dark',
        'PRE_OPEN' => 'bg-info text-dark',
        'PAUSED' => 'bg-warning text-dark',
        'MARKET_CLOSED' => 'bg-secondary',
        'SESSION_UNAVAILABLE' => 'bg-danger',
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
            @if (isset($portfolios) && $portfolios->count() > 1)
                <form method="POST" action="{{ route('automation.select-portfolio') }}" class="d-inline-flex align-items-center gap-1" id="portfolioSelectorForm">
                    @csrf
                    <select name="portfolio_id" class="form-select form-select-sm" style="width: auto;" aria-label="Active Paper Portfolio" onchange="this.form.submit()">
                        @foreach ($portfolios as $pOption)
                            <option value="{{ $pOption->id }}" @selected($portfolio->id === $pOption->id)>
                                #{{ $pOption->id }} {{ $pOption->name }} ({{ $pOption->data_mode ?: 'DEMO' }} &bull; ₹{{ number_format((float) $pOption->available_cash, 2) }})
                            </option>
                        @endforeach
                    </select>
                </form>
            @endif
            <span class="badge bg-dark" id="portfolioAutomation">Paper automation {{ ! $agentSnapshot['automation_enabled'] ? 'OFF' : ($agentSnapshot['automation_paused'] ? 'PAUSED' : 'ON') }}</span>
            <span class="badge {{ $agentBadgeClass }}" id="agentStatusBadge">{{ $agentSnapshot['agent_status'] }}</span>
            <span class="text-danger" role="status" id="refreshWarning"></span>
            <span class="badge bg-light text-dark border" id="agentSessionBadge">
                {{ $agentSnapshot['session']['status'] }} ({{ $agentSnapshot['session']['ist_time'] }})
            </span>
            <span class="badge {{ $agentSnapshot['data_mode'] === 'LIVE_MARKET_PAPER' ? 'bg-success-subtle text-success-emphasis border border-success' : 'bg-warning-subtle text-warning-emphasis border border-warning' }}" id="agentDataModeBadge">
                Mode: {{ $agentSnapshot['data_mode'] }} &bull; Source: {{ $agentSnapshot['data_source'] }}
            </span>
            <span class="badge {{ ($marketDataHealth['is_usable'] ?? false) ? 'bg-success-subtle text-success-emphasis border border-success' : 'bg-secondary-subtle text-secondary-emphasis border' }}" id="agentProviderBadge">
                Provider ({{ strtoupper($marketDataHealth['provider_code'] ?? 'upstox') }}): {{ $marketDataHealth['connection_status'] ?? 'NOT_CONNECTED' }}
                @if (! empty($marketDataHealth['last_latency_ms']))
                    &bull; {{ $marketDataHealth['last_latency_ms'] }}ms
                @endif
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
                <strong>EMERGENCY STOP ACTIVE:</strong> {{ $agentSnapshot['emergency_reason'] ?: 'Automated entries halted cleanly; SL/Target checks require fresh prices.' }}
            </div>
        @elseif ($agentSnapshot['automation_paused'] && $agentSnapshot['pause_reason'])
            <div class="alert alert-warning py-2 small mb-3">
                <strong>New Entries Paused:</strong> {{ $agentSnapshot['pause_reason'] }}
            </div>
        @endif

        @if ($agentSnapshot['data_mode'] === 'DEMO')
            <div class="alert alert-warning py-2 small mb-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span><strong>DEMO DATA ACTIVE:</strong> Synthetic simulation candles/prices are isolated to this DEMO portfolio and do not reflect live NSE quotes.</span>
                @if ($isAuthorizedOwner ?? true)
                    <form method="POST" action="{{ route('automation.live-paper-portfolio') }}" class="m-0">
                        @csrf
                        <button type="submit" class="btn btn-sm btn-outline-dark fw-semibold">Open Isolated LIVE_MARKET_PAPER Portfolio</button>
                    </form>
                @else
                    <span class="badge bg-secondary-subtle text-secondary-emphasis border">Private Market Data Reserved for Token Owner</span>
                @endif
            </div>
        @elseif ($agentSnapshot['data_mode'] === 'LIVE_MARKET_PAPER' && ! ($marketDataHealth['is_usable'] ?? false))
            <div id="feedNotice" class="alert alert-danger py-2 small mb-3">
                <strong>PROVIDER DISCONNECTED ({{ $marketDataHealth['connection_status'] ?? 'NOT_CONNECTED' }}):</strong> Live market quotes are unavailable; entries remain blocked rather than substituting DEMO data.
            </div>
        @elseif (($marketDataHealth['feed_mode'] ?? '') === 'DELAYED' || ($marketDataHealth['feed_mode'] ?? '') === 'STALE')
            <div id="feedNotice" class="alert alert-warning py-2 small mb-3">
                <strong>{{ $marketDataHealth['feed_mode'] }} MARKET DATA:</strong> Latest quote freshness is {{ $marketDataHealth['feed_mode'] }}. Verify provider rate limits or session status.
            </div>
        @endif

        @if ($portfolio->data_mode === 'LIVE_MARKET_PAPER' && ($marketDataHealth['is_usable'] ?? false) && !in_array($marketDataHealth['feed_mode'] ?? '', ['DELAYED','STALE']))
            <div id="feedNotice" class="alert alert-warning py-2 small mb-3" hidden></div>
        @endif
        @if (! ($agentSnapshot['session']['is_open'] ?? true))
            <div class="alert {{ ($agentSnapshot['session']['status'] ?? '') === 'SESSION_UNAVAILABLE' ? 'alert-danger' : (($agentSnapshot['session']['status'] ?? '') === 'PRE_OPEN' ? 'alert-info' : 'alert-secondary') }} py-2 small mb-3 d-flex flex-wrap justify-content-between align-items-center gap-2" id="agentSessionBanner">
                <div>
                    <strong>NSE {{ str_replace('_', ' ', $agentSnapshot['session']['status'] ?? 'MARKET_CLOSED') }}:</strong>
                    <span id="agentSessionReason">{{ $agentSnapshot['session']['reason'] }}</span>
                </div>
                <span class="badge bg-white text-dark border mono" id="agentNextSession">
                    Next Session: {{ $agentSnapshot['next_session_display'] ?? $agentSnapshot['session']['next_open_at'] ?? '—' }}
                </span>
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
                    Last Beat (IST): <span id="agentLastHeartbeat">{{ $agentSnapshot['last_heartbeat_at'] ? \Carbon\Carbon::parse($agentSnapshot['last_heartbeat_at'])->timezone('Asia/Kolkata')->format('d M H:i:s') : 'Not recorded' }}</span><br>
                    Server scan (IST): <span id="agentLastScan">{{ $agentSnapshot['last_scan_at'] ? \Carbon\Carbon::parse($agentSnapshot['last_scan_at'])->timezone('Asia/Kolkata')->format('d M H:i:s') : '—' }}</span> &bull;
                    Next: <span id="agentNextScan">{{ $agentSnapshot['next_scan_at'] ? \Carbon\Carbon::parse($agentSnapshot['next_scan_at'])->timezone('Asia/Kolkata')->format('H:i') : '—' }}</span>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="text-muted">Queue &amp; Today's Scan Counts</div>
                <div id="strategyCount">Enabled scanner strategies: {{ $agentSnapshot['enabled_strategy_count'] }}</div>
                <div class="fw-semibold mono" id="agentScanSummary">
                    Eval: {{ $agentSnapshot['metrics']['evaluated_count'] }} |
                    BUY: {{ $agentSnapshot['metrics']['buy_signals'] }} |
                    SELL: {{ $agentSnapshot['metrics']['sell_signals'] }} |
                    HOLD: {{ $agentSnapshot['metrics']['hold_decisions'] }} |
                    Rej: {{ $agentSnapshot['metrics']['rejected_signals'] }} | Blocked: {{ $agentSnapshot['metrics']['blocked_count'] }}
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
                <div class="text-muted">Data Mode, Clock &amp; Live Quote</div>
                <form method="POST" action="{{ route('automation.simulation-mode') }}" class="d-flex flex-wrap gap-1 mt-1">
                    @csrf
                    <select name="data_mode" class="form-select form-select-sm" style="width: auto;">
                        <option value="DEMO" @selected($agentSnapshot['data_mode'] === 'DEMO')>DEMO</option>
                        <option value="HISTORICAL_REPLAY" @selected($agentSnapshot['data_mode'] === 'HISTORICAL_REPLAY')>HISTORICAL_REPLAY</option>
                        @if ($isAuthorizedOwner ?? true)
                            <option value="LIVE_MARKET_PAPER" @selected($agentSnapshot['data_mode'] === 'LIVE_MARKET_PAPER')>LIVE_MARKET_PAPER</option>
                        @endif
                    </select>
                    <input type="hidden" name="timeframe" value="{{ $chartTimeframe }}">
                    <button type="submit" class="btn btn-sm btn-outline-secondary">Apply</button>
                    @if ($agentSnapshot['data_mode'] === 'HISTORICAL_REPLAY')
                        <button type="submit" name="advance_replay" value="1" class="btn btn-sm btn-outline-info">Step Bar</button>
                    @endif
                </form>
                @if ($latestChartQuote !== null && $portfolio->data_mode === 'LIVE_MARKET_PAPER')
                    <div class="text-muted mono mt-1" data-live-price="{{ $chartInstrument?->id }}">
                        Quote {{ $chartInstrument?->symbol }}: ₹{{ number_format((float) $latestChartQuote->last_price, 2) }} ({{ $latestChartQuote->currentFreshness() }} @ {{ $latestChartQuote->exchange_timestamp?->timezone('Asia/Kolkata')->format('d M H:i:s').' IST' }})
                    </div>
                @endif
                <div class="text-danger small mono mt-1" id="agentLatestError">
                    {{ $agentSnapshot['latest_error'] ? Str::limit($agentSnapshot['latest_error'], 75) : 'No errors logged' }}
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row g-4">
    @if ($portfolio->data_mode === 'LIVE_MARKET_PAPER')
        <div class="col-12">
            <section class="card border-0 shadow-sm rounded-3" aria-labelledby="feedHeading">
                <div class="card-body pb-1">
                    <div class="d-flex align-items-center gap-2">
                        <h5 class="mb-0 fw-bold" id="feedHeading">Position monitoring</h5>
                        <span class="badge bg-primary-subtle text-primary-emphasis">PAPER</span>
                    </div>
                    @if (! ($agentSnapshot['monitoring_history_available'] ?? false))
                        <p class="alert alert-warning mt-2" role="alert">Monitoring history unavailable. Last checks cannot be confirmed until the database migration completes.</p>
                    @endif
                    <p class="small text-muted mt-2 mb-2">Stop-loss and target checks require a fresh quote. Times are shown in IST. <span id="quoteSnapshotTime"></span></p>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle small mb-2">
                            <thead><tr><th>Instrument</th><th>Feed</th><th>Quote age</th><th>Status</th><th>Last check</th><th>Last valid quote</th><th>Outage since</th><th>Last recovery</th><th>SL / Target</th><th>Diagnostics</th></tr></thead>
                            <tbody id="feedHealthRows"></tbody>
                        </table>
                    </div>
                </div>
            </section>
        </div>
    @endif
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
                        <label for="instrument_id" class="form-label fw-semibold">NSE Stock ({{ $portfolio->data_mode }})</label>
                        <select name="instrument_id" id="instrument_id" class="form-select" required>
                            @foreach ($instruments as $inst)
                                <option value="{{ $inst->id }}"
                                        data-price="{{ (float) $inst->last_price }}"
                                        data-symbol="{{ $inst->symbol }}"
                                        @selected((int) old('instrument_id') === $inst->id)>
                                    {{ $inst->symbol }} - {{ $inst->quote_unavailable ? 'Unavailable' : '₹'.number_format((float) $inst->last_price, 2) }} ({{ $inst->sector }})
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
                        <th class="text-end">LTP ({{ $portfolio->data_mode === 'LIVE_MARKET_PAPER' ? 'Live Quote' : ($portfolio->data_mode === 'HISTORICAL_REPLAY' ? 'Replay' : 'Demo') }})</th>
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
                            <td class="text-end mono" data-live-price="{{ $pos->instrument_id }}" data-last="{{ $pos->current_price }}" data-position="{{ $pos->id }}" data-entry="{{ $pos->average_entry_price }}" data-qty="{{ $pos->quantity }}">@if($portfolio->data_mode === 'LIVE_MARKET_PAPER')LAST KNOWN PRICE @endif₹{{ number_format((float) $pos->current_price, 2) }}</td>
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

        @php
            $uiMode = strtoupper((string) ($portfolio->data_mode ?: 'DEMO'));
        @endphp
        <div class="card border-0 shadow-sm rounded-3">
            <div class="card-header bg-white border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div class="d-flex align-items-center gap-2">
                    <h5 class="mb-0 fw-bold">
                        NSE Watchlist
                        ({{ $uiMode === 'LIVE_MARKET_PAPER' ? 'Live Market Paper Quotes' : ($uiMode === 'HISTORICAL_REPLAY' ? 'Historical Replay Quotes' : 'Simulated Demo Quotes') }})
                    </h5>
                    <span class="badge {{ $uiMode === 'LIVE_MARKET_PAPER' ? 'bg-success-subtle text-success-emphasis' : ($uiMode === 'HISTORICAL_REPLAY' ? 'bg-info-subtle text-info-emphasis' : 'bg-warning-subtle text-warning-emphasis') }}">
                        {{ $uiMode === 'LIVE_MARKET_PAPER' ? 'LIVE QUOTE' : ($uiMode === 'HISTORICAL_REPLAY' ? 'REPLAY DATA' : 'DEMO DATA') }}
                    </span>
                </div>
                <input type="search" class="form-control form-control-sm" style="max-width: 190px;" placeholder="Filter stocks..." aria-label="Filter NSE watchlist stocks" data-table-filter="#watchlistTable">
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small" id="watchlistTable">
                    <thead class="table-light">
                    <tr>
                        <th>Symbol</th>
                        <th>Company</th>
                        <th class="text-end">{{ $uiMode === 'LIVE_MARKET_PAPER' ? 'Live LTP' : 'Demo LTP' }}</th>
                        <th class="text-end">Prev Close</th>
                        @if (config('trading.allow_demo_price_override'))
                            <th class="text-end">Simulate Price</th>
                        @endif
                        <th class="text-end">Order</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($instruments as $inst)
                        @php
                            $quoteMissing = (bool) $inst->getAttribute('quote_unavailable');
                        @endphp
                        <tr>
                            <td class="fw-bold">{{ $inst->symbol }}</td>
                            <td>
                                {{ $inst->name }}
                                <span class="text-muted">({{ $inst->sector }})</span>
                            </td>
                            <td class="text-end mono fw-semibold" data-live-price="{{ $inst->id }}">
                                @if ($quoteMissing)
                                    <span class="badge bg-danger-subtle text-danger-emphasis">Unavailable</span>
                                @else
                                    ₹{{ number_format((float) $inst->last_price, 2) }}
                                @endif
                            </td>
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

{{-- TradingView Lightweight Charts™, Chart.js Oscillators & External TradingView Widget --}}
<div class="card border-0 shadow-sm rounded-3 mt-4" id="chartSection">
    <div class="card-header bg-white border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <h5 class="mb-0 fw-bold">Candlestick &amp; Technical Indicators</h5>
            <span class="badge {{ ($chartPayload['is_demo_candles'] ?? true) ? 'bg-warning-subtle text-warning-emphasis' : 'bg-success-subtle text-success-emphasis' }}" id="chartSourceBadge">
                {{ ($chartPayload['is_demo_candles'] ?? true) ? 'DEMO CANDLES' : 'NSE / HISTORICAL DATA' }}
            </span>
            <ul class="nav nav-pills nav-sm ms-2" id="chartEngineTabs" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link active py-1 px-2 small" id="tab-lwc-btn" data-bs-toggle="pill" data-bs-target="#pane-lwc" type="button" role="tab">
                        Smart Trader AI (Lightweight Charts)
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link py-1 px-2 small" id="tab-tv-widget-btn" data-bs-toggle="pill" data-bs-target="#pane-tv-widget" type="button" role="tab">
                        External TradingView Widget (Comparison)
                    </button>
                </li>
            </ul>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <select id="chartInstrumentSelect" class="form-select form-select-sm" style="width: auto;">
                @foreach ($instruments as $inst)
                    <option value="{{ $inst->id }}" data-symbol="{{ $inst->symbol }}" @selected($chartInstrument?->id === $inst->id)>
                        {{ $inst->symbol }}
                    </option>
                @endforeach
            </select>
            <select id="chartTimeframeSelect" class="form-select form-select-sm" style="width: auto;">
                @foreach (['1m', '5m', '15m', '1h', '1d'] as $tf)
                    <option value="{{ $tf }}" @selected($chartTimeframe === $tf)>{{ strtoupper($tf) }}</option>
                @endforeach
            </select>
            <select id="oscillatorSelect" class="form-select form-select-sm" style="width: auto;">
                <option value="rsi">RSI (14)</option>
                <option value="macd">MACD (12,26,9)</option>
                <option value="obv">OBV (On-Balance Volume)</option>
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
        <div class="tab-content">
            <div class="tab-pane fade show active" id="pane-lwc" role="tabpanel">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-2 small">
                    <div class="d-flex flex-wrap gap-3">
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
                        <div class="form-check form-check-inline">
                            <input class="form-check-input overlay-toggle" type="checkbox" id="toggleSupertrend" checked>
                            <label class="form-check-label" for="toggleSupertrend">Supertrend (10,3)</label>
                        </div>
                    </div>
                    <div class="text-muted">Engine: <strong id="chartEngineStatus">TradingView Lightweight Charts™</strong> <span class="text-secondary">(Apache-2.0 — No Paid API, No Broker Execution)</span></div>
                </div>
                <div id="tvLightweightContainer" class="st-chart-canvas"></div>
                <div id="chartJsFallbackWrap" class="st-chart-canvas" style="display: none;">
                    <canvas id="candlestickChart"></canvas>
                </div>
                <div class="st-osc-canvas mt-3">
                    <canvas id="oscillatorChart"></canvas>
                </div>
            </div>
            <div class="tab-pane fade" id="pane-tv-widget" role="tabpanel">
                <div class="alert alert-info py-2 small mb-2">
                    <strong>External TradingView Reference Chart:</strong> Displayed directly by TradingView for visual inspection. Smart Trader AI's math, indicators, and paper trades ALWAYS execute from our own authenticated database candles (embedded widgets cannot export market data).
                </div>
                <div id="tvExternalWidgetBox" style="height: 460px; width: 100%;"></div>
            </div>
        </div>
        <div class="row g-2 mt-3 pt-2 border-top small mono text-muted" id="indicatorTelemetry">
            <div class="col-6 col-md-3 col-xl-2">SMA 20: <strong class="text-dark" id="telSma20">{{ isset($chartPayload['latest']['sma_20']) ? number_format((float) $chartPayload['latest']['sma_20'], 3) : 'N/A' }}</strong></div>
            <div class="col-6 col-md-3 col-xl-2">EMA 9 / 21: <strong class="text-dark" id="telEma">{{ isset($chartPayload['latest']['ema_9']) ? number_format((float) $chartPayload['latest']['ema_9'], 3) : 'N/A' }} / {{ isset($chartPayload['latest']['ema_21']) ? number_format((float) $chartPayload['latest']['ema_21'], 3) : 'N/A' }}</strong></div>
            <div class="col-6 col-md-3 col-xl-2">RSI (14): <strong class="text-dark" id="telRsi">{{ isset($chartPayload['latest']['rsi_14']) ? number_format((float) $chartPayload['latest']['rsi_14'], 3) : 'N/A' }}</strong></div>
            <div class="col-6 col-md-3 col-xl-2">MACD: <strong class="text-dark" id="telMacd">{{ isset($chartPayload['latest']['macd']) ? number_format((float) $chartPayload['latest']['macd'], 3) : 'N/A' }}</strong></div>
            <div class="col-6 col-md-3 col-xl-2">ATR / ADX: <strong class="text-dark" id="telAtrAdx">{{ isset($chartPayload['latest']['atr_14']) ? number_format((float) $chartPayload['latest']['atr_14'], 3) : 'N/A' }} / {{ isset($chartPayload['latest']['adx_14']) ? number_format((float) $chartPayload['latest']['adx_14'], 3) : 'N/A' }}</strong></div>
            <div class="col-6 col-md-3 col-xl-2">RVOL / Slope: <strong class="text-dark" id="telRvolSlope">{{ isset($chartPayload['latest']['rvol_20']) ? number_format((float) $chartPayload['latest']['rvol_20'], 3) : 'N/A' }} / {{ isset($chartPayload['latest']['regression_slope']) ? number_format((float) $chartPayload['latest']['regression_slope'], 3) : 'N/A' }}</strong></div>
        </div>

        {{-- Phase P3 Quantitative & Market Behaviour Intelligence Strip --}}
        @php
            $p3Ok = (bool) ($intelligence['ok'] ?? false);
            $p3Beh = $intelligence['behaviour'] ?? [];
            $p3Stats = $intelligence['statistics'] ?? [];
            $p3Ind = $intelligence['indicators'] ?? [];
            $p3Breadth = $intelligence['breadth'] ?? [];
            $p3Perf = $intelligence['portfolio_performance'] ?? [];
            $p3Meta = $intelligence['meta'] ?? [];
        @endphp
        <div class="mt-3 p-3 rounded-3 bg-light border small" id="p3IntelligencePanel">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                <div class="fw-bold text-dark">
                    P3 Quantitative &amp; Market Behaviour Proxies
                    <span class="badge bg-secondary-subtle text-dark border ms-1" id="p3RegimeBadge">{{ $p3Ok ? ($p3Beh['regime'] ?? '—') : 'INSUFFICIENT_DATA' }}</span>
                </div>
                <div class="text-muted mono" id="p3NoticeText">
                    {{ $p3Meta['p25_notice'] ?? 'P2.5 incomplete until owner adds Upstox Analytics Token; running safely on mock/historical paper data.' }}
                </div>
            </div>
            <div class="row g-2 mono text-muted">
                <div class="col-6 col-md-3 col-xl-2">Fear/Greed Proxy: <strong class="text-dark" id="p3FearGreed">{{ $p3Ok ? number_format((float) ($p3Beh['fear_greed_score'] ?? $p3Beh['fear_greed_index'] ?? 50), 1).' ('.($p3Beh['fear_greed_label'] ?? 'NEUTRAL').')' : '—' }}</strong></div>
                <div class="col-6 col-md-3 col-xl-2">Supertrend (10,3): <strong class="text-dark" id="p3Supertrend">{{ $p3Ok ? ($p3Ind['supertrend_label'] ?? '—') : '—' }}</strong></div>
                <div class="col-6 col-md-3 col-xl-2">Z-Score / Median: <strong class="text-dark" id="p3ZMedian">{{ $p3Ok ? number_format((float) ($p3Stats['z_score_close_20'] ?? 0), 2).' / ₹'.number_format((float) ($p3Stats['median_20'] ?? 0), 2) : '—' }}</strong></div>
                <div class="col-6 col-md-3 col-xl-2">Watchlist Breadth: <strong class="text-dark" id="p3Breadth">{{ ($p3Breadth['advancing'] ?? 0).'/'.($p3Breadth['watchlist_evaluated'] ?? 0).' Adv' }}</strong></div>
                <div class="col-6 col-md-3 col-xl-2">Panic / FOMO Flags: <strong class="text-dark" id="p3Flags">{{ $p3Ok ? ((($p3Beh['panic_selling_detected'] ?? false) ? 'PANIC ' : '').(($p3Beh['fomo_buying_detected'] ?? false) ? 'FOMO' : ((! ($p3Beh['panic_selling_detected'] ?? false)) ? 'None' : ''))) : '—' }}</strong></div>
                <div class="col-6 col-md-3 col-xl-2">Sortino (Portfolio): <strong class="text-dark" id="p3Sortino">{{ isset($p3Perf['period_sortino']) && $p3Perf['period_sortino'] !== null ? number_format((float) $p3Perf['period_sortino'], 2) : 'N/A (<2 trades)' }}</strong></div>
            </div>
        </div>
    </div>
</div>

{{-- Portfolio Performance Curve, AI Decision Timeline & System Health Center --}}
<div class="row g-3 mt-4">
    <div class="col-12 col-lg-4">
        <div class="card h-100">
            <div class="card-header py-2 d-flex justify-content-between align-items-center">
                <h6 class="mb-0 fw-bold">Portfolio Equity Curve</h6>
                <span class="small text-muted mono">{{ count($portfolioEquitySeries) }} closed trades</span>
            </div>
            <div class="card-body">
                @if (!empty($portfolioEquitySeries))
                    <div style="height: 210px; position: relative;">
                        <canvas id="portfolioEquityChart"></canvas>
                    </div>
                @else
                    <div class="text-muted small py-5 text-center border rounded bg-light">
                        No completed paper trades yet. Realized equity curve builds automatically as positions close.
                    </div>
                @endif
            </div>
        </div>
    </div>

    <div class="col-12 col-lg-4">
        <div class="card h-100">
            <div class="card-header py-2 d-flex justify-content-between align-items-center">
                <h6 class="mb-0 fw-bold">AI Decision Timeline</h6>
                <span class="small text-muted">Chronological</span>
            </div>
            <div class="list-group list-group-flush small" style="max-height: 265px; overflow-y: auto;">
                @forelse ($aiTimeline as $evt)
                    <div class="list-group-item py-2">
                        <div class="d-flex justify-content-between align-items-center gap-1">
                            <div>
                                <span class="badge {{ in_array($evt['type'], ['BUY','TARGET_HIT'], true) ? 'bg-success' : (in_array($evt['type'], ['REJECTED','ALERT'], true) ? 'bg-danger' : ($evt['type'] === 'PREDICTION' ? 'bg-primary' : 'bg-secondary')) }}">{{ $evt['type'] }}</span>
                                <strong class="ms-1">{{ $evt['symbol'] }}</strong>
                                @if ($evt['confidence'])
                                    <span class="text-muted mono ms-1">({{ $evt['confidence'] }})</span>
                                @endif
                            </div>
                            <span class="text-muted mono" style="font-size:0.72rem;">{{ $evt['ist_time'] }}</span>
                        </div>
                        <div class="text-muted mt-1" style="font-size:0.75rem;">{{ \Illuminate\Support\Str::limit($evt['reason'], 110) }}</div>
                    </div>
                @empty
                    <div class="p-4 text-center text-muted">No AI decisions or alerts recorded yet.</div>
                @endforelse
            </div>
        </div>
    </div>

    <div class="col-12 col-lg-4">
        <div class="card h-100">
            <div class="card-header py-2 d-flex justify-content-between align-items-center">
                <h6 class="mb-0 fw-bold">System Health Center</h6>
                <span class="small text-muted">Evidence-Only</span>
            </div>
            <div class="list-group list-group-flush small" style="max-height: 265px; overflow-y: auto;">
                @foreach ($systemHealthMatrix as $subsys)
                    @php
                        $sBadge = match (true) {
                            in_array($subsys['status'], ['HEALTHY','ACTIVE','RUNNING','LINKED'], true) => 'bg-success',
                            in_array($subsys['status'], ['SHADOW_MODE','STANDBY','PAUSED','UNLINKED'], true) => 'bg-warning text-dark',
                            default => 'bg-danger',
                        };
                    @endphp
                    <div class="list-group-item py-2 d-flex justify-content-between align-items-start gap-2">
                        <div class="min-w-0">
                            <div class="fw-semibold text-truncate">{{ $subsys['name'] }}</div>
                            <div class="text-muted" style="font-size:0.74rem;">{{ $subsys['detail'] }}</div>
                        </div>
                        <span class="badge {{ $sBadge }}">{{ $subsys['status'] }}</span>
                    </div>
                @endforeach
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
                                <td class="text-muted">{{ $order->created_at?->timezone('Asia/Kolkata')->format('d M H:i:s \I\S\T') }}</td>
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
                                        $displayOrderStatus = $order->displayStatus();
                                        $badgeClass = match ($displayOrderStatus) {
                                            'FILLED' => 'bg-success',
                                            'PARTIALLY_FILLED' => 'bg-primary',
                                            'OPEN' => 'bg-info text-dark',
                                            'CANCELLED' => 'bg-secondary',
                                            'REJECTED' => 'bg-danger',
                                            default => 'bg-warning text-dark',
                                        };
                                    @endphp
                                    <span class="badge {{ $badgeClass }}">{{ $displayOrderStatus }}</span>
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
                                <td class="text-muted">{{ $trade->exited_at?->timezone('Asia/Kolkata')->format('d M H:i:s \I\S\T') }}</td>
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
                                <td class="text-muted">{{ $log->logged_at?->timezone('Asia/Kolkata')->format('d M H:i:s \I\S\T') }}</td>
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
@endsection

@push('scripts')
<script src="https://unpkg.com/lightweight-charts@4.2.1/dist/lightweight-charts.standalone.production.js"></script>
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
            if (!(price > 0)) {
                if (force) {
                    slEl.value = limitEl.value = targetEl.value = '';
                }
                return;
            }
            if (force || !slEl.value) {
                slEl.value = Math.max(0.05, Math.round((price * 0.98) * 20) / 20).toFixed(2);
            }
            if (force || !limitEl.value) {
                limitEl.value = price.toFixed(2);
            }
            if (force) {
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
            submitBtn.disabled = !(marketPrice > 0);
            if (submitBtn.disabled) {
                submitBtn.textContent = 'Quote unavailable · Refresh before ordering';
                orderValEl.textContent = riskValEl.textContent = maxQtyEl.textContent = 'Unavailable';
                return;
            }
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

        // TradingView Lightweight Charts™ (with Chart.js fallback) & External TradingView Widget
        @php
            $openPositionChartMarkers = $openPositions->map(fn ($p): array => [
                'instrument_id' => $p->instrument_id,
                'average_entry_price' => (float) $p->average_entry_price,
                'stop_loss_price' => $p->stop_loss_price !== null ? (float) $p->stop_loss_price : null,
                'target_price' => $p->target_price !== null ? (float) $p->target_price : null,
                'quantity' => (int) $p->quantity,
            ])->values()->all();
        @endphp
        let currentPayload = @json($chartPayload);
        const openPositionsData = @json($openPositionChartMarkers);
        let lwcChart = null;
        let mainChart = null;
        let oscChart = null;

        const chartInstEl = document.getElementById('chartInstrumentSelect');
        const chartTfEl = document.getElementById('chartTimeframeSelect');
        const oscSelectEl = document.getElementById('oscillatorSelect');
        const sourceBadgeEl = document.getElementById('chartSourceBadge');
        const lwcContainer = document.getElementById('tvLightweightContainer');
        const chartJsFallbackWrap = document.getElementById('chartJsFallbackWrap');
        const chartEngineStatus = document.getElementById('chartEngineStatus');
        const tvExternalBox = document.getElementById('tvExternalWidgetBox');

        function formatNum(val, digits = 2) {
            return val === null || val === undefined ? '—' : Number(val).toFixed(digits);
        }

        function mapSeries(candles, values) {
            return candles.map((c, idx) => ({
                x: c.x,
                y: values && values[idx] !== undefined ? values[idx] : null
            }));
        }

        function normalizeCandlesForLwc(rawCandles, rawIndicators) {
            const seenTimes = new Map();
            (rawCandles || []).forEach((c, idx) => {
                const sec = Math.floor(Number(c.x) / 1000);
                if (!Number.isFinite(sec)) return;
                seenTimes.set(sec, { candle: c, idx: idx, sec: sec });
            });
            const ordered = Array.from(seenTimes.values()).sort((a, b) => a.sec - b.sec);
            return { ordered, rawIndicators };
        }

        function mapLwcSeriesFromOrdered(ordered, values) {
            const out = [];
            for (const entry of ordered) {
                const v = values && values[entry.idx] !== undefined ? values[entry.idx] : null;
                if (v !== null && Number.isFinite(Number(v))) {
                    out.push({ time: entry.sec, value: Number(v) });
                }
            }
            return out;
        }

        function mapLwcSeries(candles, values) {
            const out = [];
            const seen = new Set();
            for (let i = 0; i < candles.length; i++) {
                const sec = Math.floor(Number(candles[i].x) / 1000);
                const v = values && values[i] !== undefined ? values[i] : null;
                if (v !== null && Number.isFinite(Number(v)) && Number.isFinite(sec) && !seen.has(sec)) {
                    seen.add(sec);
                    out.push({ time: sec, value: Number(v) });
                }
            }
            return out.sort((a, b) => a.time - b.time);
        }

        function renderExternalTradingViewWidget() {
            if (!tvExternalBox || !chartInstEl) return;
            const opt = chartInstEl.options[chartInstEl.selectedIndex];
            const symbol = opt ? (opt.getAttribute('data-symbol') || 'RELIANCE') : 'RELIANCE';
            const tfMap = { '1m': '1', '5m': '5', '15m': '15', '1h': '60', '1d': 'D' };
            const interval = tfMap[chartTfEl?.value || '1d'] || 'D';
            tvExternalBox.innerHTML = '';

            const container = document.createElement('div');
            container.className = 'tradingview-widget-container';
            container.style.height = '100%';
            container.style.width = '100%';
            const widgetDiv = document.createElement('div');
            widgetDiv.className = 'tradingview-widget-container__widget';
            widgetDiv.style.height = '100%';
            widgetDiv.style.width = '100%';
            container.appendChild(widgetDiv);

            const script = document.createElement('script');
            script.type = 'text/javascript';
            script.src = 'https://s3.tradingview.com/external-embedding/embed-widget-advanced-chart.js';
            script.async = true;
            script.textContent = JSON.stringify({
                autosize: true,
                symbol: 'NSE:' + symbol,
                interval: interval,
                timezone: 'Asia/Kolkata',
                theme: 'light',
                style: '1',
                locale: 'en',
                allow_symbol_change: false,
                support_host: 'https://www.tradingview.com'
            });
            script.onerror = function () {
                tvExternalBox.innerHTML = '<div class="alert alert-warning small m-2">External TradingView comparison widget could not be loaded (network offline or blocked by browser extension). Your core Smart Trader AI Lightweight Chart continues working using local backend candles.</div>';
            };
            container.appendChild(script);
            tvExternalBox.appendChild(container);
        }

        function renderCharts(payload) {
            if (!payload) {
                return;
            }
            currentPayload = payload;
            const candles = payload.candles || [];
            const ind = payload.indicators || {};
            const latest = payload.latest || {};

            sourceBadgeEl.textContent = payload.is_demo_candles ? 'DEMO CANDLES' : (candles.length ? 'NSE / HISTORICAL DATA' : 'NO REAL CANDLES');
            sourceBadgeEl.className = payload.is_demo_candles
                ? 'badge bg-warning-subtle text-warning-emphasis'
                : (candles.length ? 'badge bg-success-subtle text-success-emphasis' : 'badge bg-danger-subtle text-danger-emphasis');

            document.getElementById('telSma20').textContent = '₹' + formatNum(latest.sma_20);
            document.getElementById('telEma').textContent = formatNum(latest.ema_9) + ' / ' + formatNum(latest.ema_21);
            document.getElementById('telRsi').textContent = formatNum(latest.rsi_14);
            document.getElementById('telMacd').textContent = formatNum(latest.macd, 3) + ' (Sig ' + formatNum(latest.macd_signal, 3) + ')';
            document.getElementById('telAtrAdx').textContent = formatNum(latest.atr_14) + ' / ' + formatNum(latest.adx_14);
            document.getElementById('telRvolSlope').textContent = formatNum(latest.rvol_20) + 'x / ' + formatNum(latest.regression_slope, 3);

            if (!candles.length) {
                if (lwcChart) {
                    lwcChart.remove();
                    lwcChart = null;
                }
                if (lwcContainer) {
                    lwcContainer.innerHTML = '<div class="d-flex align-items-center justify-content-center h-100 text-muted small border rounded">No authenticated historical candles available for this instrument &amp; timeframe yet.</div>';
                }
                return;
            }

            if (window.LightweightCharts && lwcContainer) {
                lwcContainer.style.display = 'block';
                if (chartJsFallbackWrap) chartJsFallbackWrap.style.display = 'none';
                if (chartEngineStatus) chartEngineStatus.textContent = 'TradingView Lightweight Charts™';
                lwcContainer.innerHTML = '';
                if (lwcChart) {
                    lwcChart.remove();
                    lwcChart = null;
                }
                const isDarkMode = document.documentElement.getAttribute('data-bs-theme') === 'dark';
                lwcChart = window.LightweightCharts.createChart(lwcContainer, {
                    layout: { background: { color: isDarkMode ? '#111827' : '#ffffff' }, textColor: isDarkMode ? '#cbd5e1' : '#334155' },
                    grid: { vertLines: { color: isDarkMode ? '#1f2937' : '#f1f5f9' }, horzLines: { color: isDarkMode ? '#1f2937' : '#f1f5f9' } },
                    rightPriceScale: { borderColor: isDarkMode ? '#334155' : '#cbd5e1' },
                    timeScale: { borderColor: isDarkMode ? '#334155' : '#cbd5e1', timeVisible: true, secondsVisible: false },
                    width: lwcContainer.clientWidth || 700,
                    height: lwcContainer.clientHeight || 340,
                });

                const candleSeries = lwcChart.addCandlestickSeries({
                    upColor: '#198754',
                    downColor: '#dc3545',
                    borderVisible: false,
                    wickUpColor: '#198754',
                    wickDownColor: '#dc3545',
                });
                const normalized = normalizeCandlesForLwc(candles, ind);
                const ordered = normalized.ordered;
                const lwcCandles = ordered.map(({ candle: c, sec }) => ({
                    time: sec,
                    open: Number(c.o),
                    high: Number(c.h),
                    low: Number(c.l),
                    close: Number(c.c),
                }));
                candleSeries.setData(lwcCandles);

                if (Array.isArray(payload.trade_markers) && payload.trade_markers.length) {
                    const sortedMarkers = [...payload.trade_markers].sort((a, b) => Number(a.time) - Number(b.time));
                    candleSeries.setMarkers(sortedMarkers);
                }

                const volSeries = lwcChart.addHistogramSeries({
                    priceFormat: { type: 'volume' },
                    priceScaleId: '',
                });
                lwcChart.priceScale('').applyOptions({ scaleMargins: { top: 0.8, bottom: 0 } });
                volSeries.setData(ordered.map(({ candle: c, sec }) => ({
                    time: sec,
                    value: Number(c.volume || 0),
                    color: Number(c.c) >= Number(c.o) ? 'rgba(25,135,84,0.28)' : 'rgba(220,53,69,0.28)',
                })));

                if (document.getElementById('toggleSma20').checked && ind.sma_20) {
                    const s = lwcChart.addLineSeries({ color: '#0d6efd', lineWidth: 1.5, title: 'SMA 20' });
                    s.setData(mapLwcSeriesFromOrdered(ordered, ind.sma_20));
                }
                if (document.getElementById('toggleEma9').checked && ind.ema_9) {
                    const s = lwcChart.addLineSeries({ color: '#fd7e14', lineWidth: 1.5, title: 'EMA 9' });
                    s.setData(mapLwcSeriesFromOrdered(ordered, ind.ema_9));
                }
                if (document.getElementById('toggleVwap').checked && ind.vwap) {
                    const s = lwcChart.addLineSeries({ color: '#6f42c1', lineWidth: 1.5, lineStyle: 2, title: 'VWAP' });
                    s.setData(mapLwcSeriesFromOrdered(ordered, ind.vwap));
                }
                if (document.getElementById('toggleBollinger').checked && ind.bollinger) {
                    const bu = lwcChart.addLineSeries({ color: 'rgba(13, 202, 240, 0.8)', lineWidth: 1, title: 'BB Upper' });
                    bu.setData(mapLwcSeriesFromOrdered(ordered, ind.bollinger.upper));
                    const bl = lwcChart.addLineSeries({ color: 'rgba(13, 202, 240, 0.8)', lineWidth: 1, title: 'BB Lower' });
                    bl.setData(mapLwcSeriesFromOrdered(ordered, ind.bollinger.lower));
                }
                if (document.getElementById('toggleSupertrend')?.checked && ind.supertrend && ind.supertrend.line) {
                    const st = lwcChart.addLineSeries({ color: '#198754', lineWidth: 2, lineStyle: 0, title: 'Supertrend (10,3)' });
                    st.setData(mapLwcSeriesFromOrdered(ordered, ind.supertrend.line));
                }

                // Overlay ALL open positions for this symbol (INTRADAY & SWING Entry / SL / Target levels)
                const matchingPositions = openPositionsData.filter(p => Number(p.instrument_id) === Number(payload.instrument.id));
                matchingPositions.forEach((pos) => {
                    const styleTag = pos.trading_style ? pos.trading_style + ' ' : '';
                    candleSeries.createPriceLine({ price: pos.average_entry_price, color: '#0d6efd', lineWidth: 1, lineStyle: 0, title: styleTag + 'Entry (' + pos.quantity + ')' });
                    if (pos.stop_loss_price) {
                        candleSeries.createPriceLine({ price: pos.stop_loss_price, color: '#dc3545', lineWidth: 1, lineStyle: 2, title: styleTag + 'SL' });
                    }
                    if (pos.target_price) {
                        candleSeries.createPriceLine({ price: pos.target_price, color: '#198754', lineWidth: 1, lineStyle: 2, title: styleTag + 'Tgt' });
                    }
                });

                lwcChart.timeScale().fitContent();
                renderOscillatorChart();
                return;
            }

            if (lwcContainer) lwcContainer.style.display = 'none';
            if (chartJsFallbackWrap) chartJsFallbackWrap.style.display = 'block';
            if (chartEngineStatus) chartEngineStatus.textContent = 'Chart.js Financial (Offline Fallback)';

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
            } else if (mode === 'obv' && ind.obv) {
                oscDatasets = [{
                    label: 'On-Balance Volume (OBV)',
                    type: 'line',
                    data: mapSeries(candles, ind.obv),
                    borderColor: '#0dcaf0',
                    borderWidth: 1.6,
                    pointRadius: 0
                }];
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

        let chartRequest = 0;
        async function loadChartData() {
            const requestId = ++chartRequest;
            const panel = document.getElementById('p3IntelligencePanel');
            const telemetry = document.getElementById('indicatorTelemetry');
            panel.hidden = true;
            telemetry.hidden = true;
            sourceBadgeEl.textContent = 'Loading candles…';
            currentPayload = null;
            if (lwcChart) lwcChart.remove();
            if (mainChart) mainChart.destroy();
            if (oscChart) oscChart.destroy();
            lwcChart = mainChart = oscChart = null;
            lwcContainer.replaceChildren();
            const activePortfolioId = {{ (int) $portfolio->id }};
            const url = `{{ route('market-data.candles') }}?instrument_id=${chartInstEl.value}&timeframe=${chartTfEl.value}&portfolio_id=${activePortfolioId}`;
            try {
                const resp = await fetch(url, { headers: { 'Accept': 'application/json' } });
                if (!resp.ok) throw new Error('Chart unavailable');
                const payload = await resp.json();
                if (requestId !== chartRequest) return;
                renderCharts(payload);
                telemetry.hidden = !payload.candles?.length;
            } catch (_) {
                if (requestId !== chartRequest) return;
                sourceBadgeEl.textContent = 'Chart unavailable. Retry the selection.';
                sourceBadgeEl.className = 'badge bg-danger';
                return;
            }

            try {
                const intelUrl = `{{ route('intelligence.snapshot') }}?instrument_id=${chartInstEl.value}&timeframe=${chartTfEl.value}&portfolio_id=${activePortfolioId}`;
                const iResp = await fetch(intelUrl, { headers: { 'Accept': 'application/json' } });
                if (iResp.ok) {
                    const intel = await iResp.json();
                    if (requestId !== chartRequest) return;
                    const reg = document.getElementById('p3RegimeBadge');
                    const fg = document.getElementById('p3FearGreed');
                    const st = document.getElementById('p3Supertrend');
                    const zm = document.getElementById('p3ZMedian');
                    const br = document.getElementById('p3Breadth');
                    const fl = document.getElementById('p3Flags');
                    const sr = document.getElementById('p3Sortino');
                    if (intel.ok) {
                        panel.hidden = false;
                        if (reg) reg.textContent = intel.behaviour.regime;
                        const fgVal = intel.behaviour.fear_greed_index ?? intel.behaviour.fear_greed_score ?? 50;
                        if (fg) fg.textContent = `${Number(fgVal).toFixed(1)} (${intel.behaviour.fear_greed_label})`;
                        if (st) st.textContent = intel.indicators.supertrend_label;
                        if (zm) zm.textContent = `${Number(intel.statistics.z_score_close_20).toFixed(2)} / ₹${Number(intel.statistics.median_20).toFixed(2)}`;
                        if (br) br.textContent = `${intel.breadth.advancing}/${intel.breadth.watchlist_evaluated} Adv`;
                        if (fl) {
                            const list = [];
                            if (intel.behaviour.panic_selling_detected) list.push('PANIC');
                            if (intel.behaviour.fomo_buying_detected) list.push('FOMO');
                            fl.textContent = list.length ? list.join(' + ') : 'None';
                        }
                        if (sr) sr.textContent = intel.portfolio_performance.period_sortino !== null ? Number(intel.portfolio_performance.period_sortino).toFixed(2) : 'N/A (<2 trades)';
                    }
                }
            } catch (_) {
                if (requestId === chartRequest) panel.hidden = true;
            }
        }

        if (chartInstEl && chartTfEl) {
            chartInstEl.addEventListener('change', () => {
                loadChartData();
                if (document.getElementById('pane-tv-widget')?.classList.contains('active')) {
                    renderExternalTradingViewWidget();
                }
            });
            chartTfEl.addEventListener('change', () => {
                loadChartData();
                if (document.getElementById('pane-tv-widget')?.classList.contains('active')) {
                    renderExternalTradingViewWidget();
                }
            });
            oscSelectEl.addEventListener('change', renderOscillatorChart);
            document.querySelectorAll('.overlay-toggle').forEach(cb => cb.addEventListener('change', () => renderCharts(currentPayload)));
            document.getElementById('tab-tv-widget-btn')?.addEventListener('shown.bs.tab', renderExternalTradingViewWidget);
            if (currentPayload) {
                try {
                    renderCharts(currentPayload);
                } catch (_) {
                    chartEngineStatus.textContent = 'Chart rendering failed. Indicator values shown separately.';
                }
            }
        }

        const pollSeconds = {{ max(5, (int) config('trading.automation.polling_interval_seconds', 15)) }};
        let updating = false;
        function renderFeedHealth(rows) {
            const body = document.getElementById('feedHealthRows');
            if (!body) return;
            body.replaceChildren();
            const time = value => value ? new Date(value).toLocaleString('en-IN', {
                timeZone: 'Asia/Kolkata', day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false
            }) : '-';
            if (!rows?.length) {
                const cell = body.insertRow().insertCell();
                cell.colSpan = 10;
                cell.textContent = rows ? 'No open paper positions' : 'Monitoring status unavailable';
                return;
            }
            for (const item of rows) {
                const row = body.insertRow();
                row.insertCell().textContent = item.symbol;
                row.insertCell().textContent = item.provider;
                row.insertCell().textContent = item.age === null || item.age < 0 ? '-' : item.age + 's';
                const status = row.insertCell();
                status.textContent = item.status.replaceAll('_', ' ');
                status.className = 'fw-semibold ' + (item.status === 'HEALTHY' ? 'text-success' : item.status === 'MARKET CLOSED' ? 'text-secondary' : 'text-danger');
                for (const value of [item.checked, item.last_valid, item.outage, item.recovered]) row.insertCell().textContent = time(value);
                row.insertCell().textContent = [item.sl_eligible, item.target_eligible].map(ok => ok ? 'Eligible' : 'Inactive').join(' / ');
                const details = document.createElement('details');
                const summary = document.createElement('summary');
                summary.textContent = '#' + item.portfolio_id + ' · ' + (item.reason || 'Checked');
                details.append(summary);
                for (const [key, value] of Object.entries({
                    Exchange: time(item.exchange), Received: time(item.received), 'Last OK batch': time(item.last_sync),
                    Job: item.job?.status, Run: item.job?.run, Attempt: item.job?.attempt, 'Queue delay (s)': item.job?.queue_delay_seconds,
                    Failures: item.failures, Incident: item.incident
                })) {
                    const line = document.createElement('div');
                    line.textContent = key + ' · ' + (value ?? '—');
                    details.append(line);
                }
                row.insertCell().append(details);
            }
        }
        function renderQuotes(quotes, rows) {
            if (!document.getElementById('feedHealthRows')) return;
            const money = n => '₹' + Number(n).toFixed(2);
            for (const cell of document.querySelectorAll('[data-live-price]')) {
                const q = quotes?.[cell.dataset.livePrice];
                const pos = cell.dataset.position;
                const match = rows?.find(r => String(r.position_id) === pos);
                const current = !pos || (match && Number(match.quantity) === Number(cell.dataset.qty) && Number(match.entry) === Number(cell.dataset.entry));
                const price = current && q?.price;
                if (price) cell.dataset.last = price;
                const label = cell.tagName === 'DIV' ? (q?.symbol || '') + ' ' : '';
                cell.textContent = label + (!current ? 'Refresh positions' : price ? money(price)
                    : (cell.dataset.last ? 'LAST KNOWN PRICE ' + money(cell.dataset.last) + ' · ' : '') + (q?.reason || 'Unavailable'));
                if (pos) {
                    const pnl = cell.nextElementSibling.nextElementSibling;
                    const net = (price - Number(cell.dataset.entry)) * Number(cell.dataset.qty);
                    pnl.textContent = price ? money(net) : '—';
                    pnl.classList.toggle('text-success', !!price && net >= 0);
                    pnl.classList.toggle('text-danger', !!price && net < 0);
                }
            }
            for (const opt of instrumentEl.options) {
                const q = quotes?.[opt.value];
                opt.dataset.price = q?.price || 0;
                opt.textContent = opt.dataset.symbol + ' · ' + (q?.price ? money(q.price) : q?.reason || 'Unavailable');
            }
            for (const btn of document.querySelectorAll('.select-instrument-btn')) {
                const q = quotes?.[btn.dataset.id];
                btn.dataset.price = q?.price || 0;
            }
            updateFormUi();
        }
        renderFeedHealth(@json($agentSnapshot['position_monitoring'] ?? null));
        renderQuotes(@json($agentSnapshot['quotes'] ?? []), @json($agentSnapshot['position_monitoring'] ?? []));
        async function refreshAgentTelemetry() {
            if (document.hidden || updating) return;
            updating = true;
            const warning = document.getElementById('refreshWarning');
            const controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 10000);
            try {
                const resp = await fetch('{{ route('automation.status') }}?portfolio_id={{ (int) $portfolio->id }}', { headers: { 'Accept': 'application/json' }, signal: controller.signal, cache: 'no-store' });
                if (!resp.ok) throw new Error('Status unavailable');
                const d = await resp.json();
                renderFeedHealth(d.position_monitoring);
                renderQuotes(d.quotes, d.position_monitoring);
                const notice = document.getElementById('feedNotice');
                if (notice) {
                    const mode = d.provider_health?.feed_mode;
                    const sessionOpen = !!d.session?.is_open;
                    notice.hidden = !sessionOpen || (!['DELAYED', 'STALE'].includes(mode) && !!d.provider_health?.is_usable);
                    notice.textContent = 'Provider feed · ' + (mode || 'Unavailable') + ' · See individual position checks below.';
                }
                const ist = value => value ? new Date(value).toLocaleString('en-IN', { timeZone: 'Asia/Kolkata', day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false }) : 'Not recorded';
                const stamp = document.getElementById('quoteSnapshotTime');
                if (stamp) stamp.textContent = 'Updated ' + ist(d.snapshot_at);
                document.getElementById('agentLastHeartbeat').textContent = ist(d.last_heartbeat_at);
                document.getElementById('agentLastScan').textContent = ist(d.last_scan_at);
                document.getElementById('agentNextScan').textContent = ist(d.next_scan_at);
                document.getElementById('agentSessionBadge').textContent = d.session.status + ' (' + d.session.ist_time + ')';
                const nextSessionEl = document.getElementById('agentNextSession');
                if (nextSessionEl) {
                    nextSessionEl.textContent = 'Next Session: ' + (d.next_session_display || d.session?.next_open_at || '—');
                }
                const sessionReasonEl = document.getElementById('agentSessionReason');
                if (sessionReasonEl && d.session?.reason) {
                    sessionReasonEl.textContent = d.session.reason;
                }
                document.getElementById('agentQueueSummary').textContent = 'Orders Exec: ' + d.metrics.executed_orders + ' · Queued Jobs: ' + d.queue_pending_jobs + ' · Recent failures: ' + d.recent_failed_jobs + ' · All failures: ' + d.queue_failed_jobs;
                const statusEl = document.getElementById('agentStatusBadge');
                const schedEl = document.getElementById('agentSchedulerStatus');
                const workerEl = document.getElementById('agentWorkerStatus');
                const scanEl = document.getElementById('agentScanSummary');
                const riskEl = document.getElementById('agentRiskNumbers');
                const riskBar = document.getElementById('agentRiskBar');
                const errEl = document.getElementById('agentLatestError');
                if (statusEl) statusEl.textContent = d.agent_status;
                document.getElementById('strategyCount').textContent = 'Enabled scanner strategies: ' + d.enabled_strategy_count;
                document.getElementById('portfolioAutomation').textContent = 'Paper automation ' + (!d.automation_enabled ? 'OFF' : (d.automation_paused ? 'PAUSED' : 'ON'));
                if (schedEl) schedEl.textContent = d.scheduler_status;
                if (workerEl) workerEl.textContent = d.worker_status;
                if (scanEl && d.metrics) {
                    scanEl.textContent = `Eval: ${d.metrics.evaluated_count} | BUY: ${d.metrics.buy_signals} | SELL: ${d.metrics.sell_signals} | HOLD: ${d.metrics.hold_decisions} | Rej: ${d.metrics.rejected_signals} | Blocked: ${d.metrics.blocked_count}`;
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
                warning.textContent = '';
            } catch (_) {
                renderFeedHealth(null);
                renderQuotes(null, null);
                warning.textContent = 'Status refresh failed. Showing last known values.';
            } finally {
                clearTimeout(timeout);
                updating = false;
            }
        }
        document.addEventListener('visibilitychange', refreshAgentTelemetry);
        setInterval(refreshAgentTelemetry, pollSeconds * 1000);

        window.addEventListener('resize', () => {
            if (lwcChart && lwcContainer && lwcContainer.clientWidth > 0) {
                lwcChart.applyOptions({ width: lwcContainer.clientWidth, height: lwcContainer.clientHeight || 340 });
            }
        });
        window.addEventListener('st:theme-changed', () => {
            if (currentPayload) {
                renderCharts(currentPayload);
            }
        });

        const eqSeries = @json($portfolioEquitySeries);
        const eqCanvas = document.getElementById('portfolioEquityChart');
        if (eqCanvas && window.Chart && Array.isArray(eqSeries) && eqSeries.length) {
            new Chart(eqCanvas.getContext('2d'), {
                type: 'line',
                data: {
                    labels: eqSeries.map(p => p.date),
                    datasets: [{
                        label: 'Virtual Equity (₹)',
                        data: eqSeries.map(p => p.equity),
                        borderColor: '#2563eb',
                        backgroundColor: 'rgba(37, 99, 235, 0.12)',
                        borderWidth: 2,
                        tension: 0.2,
                        fill: true,
                        pointRadius: 3
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: { x: { display: true, ticks: { maxTicksLimit: 6 } }, y: { ticks: { callback: v => '₹' + Number(v).toFixed(0) } } }
                }
            });
        }
    })();
</script>
@endpush
