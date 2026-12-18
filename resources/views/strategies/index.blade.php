@extends('layouts.app')

@section('title', 'Strategies & Backtesting')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h3 class="fw-bold mb-0">Automated Strategies &amp; Backtesting</h3>
        <div class="text-muted small">
            Paper-only strategy execution &amp; historical simulation with 1% risk sizing, 3% daily loss cap, and NSE charges.
        </div>
    </div>
    <form method="POST" action="{{ route('strategies.run-automation') }}" class="d-flex align-items-center gap-2">
        @csrf
        <select name="timeframe" class="form-select form-select-sm" style="width: auto;">
            <option value="15m">15m Scan</option>
            <option value="1d">1d Scan</option>
        </select>
        <button type="submit" class="btn btn-success btn-sm fw-semibold">
            Run Auto Scan &amp; Risk Monitor
        </button>
    </form>
</div>

<div class="row g-4">
    {{-- Strategy Catalog --}}
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                <h5 class="mb-0 fw-bold">Trading Strategies</h5>
                <span class="badge bg-info-subtle text-info-emphasis">Experimental Blocked From Auto-Trade</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead class="table-light">
                    <tr>
                        <th>Strategy</th>
                        <th>Style</th>
                        <th>Status</th>
                        <th class="text-end">Paper Trades / P&amp;L</th>
                        <th class="text-end">Auto Paper</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($strategies as $strategy)
                        <tr>
                            <td>
                                <div class="fw-bold">{{ $strategy->name }}</div>
                                <div class="text-muted small">{{ $strategy->description }}</div>
                            </td>
                            <td><span class="badge bg-secondary-subtle text-secondary-emphasis">{{ $strategy->trading_style->value }}</span></td>
                            <td>
                                <span class="badge {{ $strategy->status === 'ACTIVE' ? 'bg-success' : 'bg-warning text-dark' }}">
                                    {{ $strategy->status }}
                                </span>
                            </td>
                            <td class="text-end mono">
                                <div>{{ $strategy->portfolio_trades_count ?? 0 }} trades</div>
                                <div class="{{ ((float) ($strategy->portfolio_net_pnl ?? 0)) >= 0 ? 'text-success' : 'text-danger' }}">
                                    ₹{{ number_format((float) ($strategy->portfolio_net_pnl ?? 0), 2) }}
                                </div>
                            </td>
                            <td class="text-end">
                                @php
                                    $userAuto = (bool) ($strategy->user_auto_enabled ?? $strategy->is_auto_enabled);
                                    $userSetting = $strategy->user_setting ?? null;
                                    $effectiveParams = $strategy->effective_parameters ?? ($strategy->parameters ?? []);
                                    $selectedTimeframes = $userSetting?->allowed_timeframes ?? ['15m', '1d'];
                                @endphp
                                <div class="d-flex justify-content-end gap-1">
                                    <form method="POST" action="{{ route('strategies.toggle-auto', $strategy) }}">
                                        @csrf
                                        <button type="submit"
                                                class="btn btn-sm {{ $userAuto ? 'btn-success' : 'btn-outline-secondary' }}"
                                                @disabled($strategy->is_experimental || $strategy->status !== 'ACTIVE')>
                                            {{ $userAuto ? 'Enabled' : 'Disabled' }}
                                        </button>
                                    </form>
                                    @if (! $strategy->is_experimental && $strategy->status === 'ACTIVE')
                                        <button class="btn btn-sm btn-outline-primary" type="button"
                                                data-bs-toggle="collapse" data-bs-target="#strategyConfig{{ $strategy->id }}">
                                            Configure
                                        </button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                        @if (! $strategy->is_experimental && $strategy->status === 'ACTIVE')
                            <tr class="collapse bg-light" id="strategyConfig{{ $strategy->id }}">
                                <td colspan="5" class="p-3">
                                    <form method="POST" action="{{ route('strategies.update-settings', $strategy) }}" class="row g-2 align-items-end small">
                                        @csrf
                                        <div class="col-md-3">
                                            <label class="form-label fw-semibold mb-1">Timeframes</label>
                                            <div class="d-flex flex-wrap gap-2">
                                                @foreach (['5m', '15m', '1h', '1d'] as $tfOpt)
                                                    <div class="form-check">
                                                        <input class="form-check-input" type="checkbox" name="allowed_timeframes[]"
                                                               value="{{ $tfOpt }}" id="tf_{{ $strategy->id }}_{{ $tfOpt }}"
                                                               @checked(in_array($tfOpt, $selectedTimeframes, true))>
                                                        <label class="form-check-label" for="tf_{{ $strategy->id }}_{{ $tfOpt }}">{{ $tfOpt }}</label>
                                                    </div>
                                                @endforeach
                                            </div>
                                        </div>
                                        <div class="col-md-2">
                                            <label class="form-label fw-semibold mb-1">Style Mode</label>
                                            <select name="preferred_trading_style" class="form-select form-select-sm">
                                                <option value="">Default ({{ $strategy->trading_style->value }})</option>
                                                <option value="INTRADAY" @selected($userSetting?->preferred_trading_style === 'INTRADAY')>INTRADAY</option>
                                                <option value="SWING" @selected($userSetting?->preferred_trading_style === 'SWING')>SWING</option>
                                            </select>
                                        </div>
                                        <div class="col-md-2">
                                            <label class="form-label fw-semibold mb-1">Scan Scope</label>
                                            <select name="scan_scope" class="form-select form-select-sm">
                                                <option value="WATCHLIST" @selected(($userSetting?->scan_scope ?? 'WATCHLIST') === 'WATCHLIST')>All Watchlist</option>
                                                <option value="SELECTED" @selected(($userSetting?->scan_scope ?? '') === 'SELECTED')>Selected Stocks</option>
                                            </select>
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label fw-semibold mb-1">Validated Parameters</label>
                                            <div class="d-flex flex-wrap gap-1">
                                                @foreach ($effectiveParams as $pKey => $pVal)
                                                    <div class="input-group input-group-sm" style="width: 110px;">
                                                        <span class="input-group-text px-1">{{ $pKey }}</span>
                                                        <input type="text" name="custom_parameters[{{ $pKey }}]" value="{{ $pVal }}" class="form-control px-1 mono">
                                                    </div>
                                                @endforeach
                                            </div>
                                        </div>
                                        <div class="col-md-2 text-end">
                                            <button type="submit" class="btn btn-primary btn-sm w-100">Save User Settings</button>
                                        </div>
                                    </form>
                                </td>
                            </tr>
                        @endif
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    {{-- Backtest Runner --}}
    <div class="col-lg-5">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-header bg-white border-bottom py-3">
                <h5 class="mb-0 fw-bold">Run Historical Backtest</h5>
            </div>
            <div class="card-body">
                <form method="POST" action="{{ route('backtests.run') }}">
                    @csrf
                    <div class="mb-3">
                        <label for="strategy_id" class="form-label fw-semibold">Strategy</label>
                        <select name="strategy_id" id="strategy_id" class="form-select" required>
                            @foreach ($strategies as $strategy)
                                <option value="{{ $strategy->id }}">{{ $strategy->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-7">
                            <label for="instrument_id" class="form-label fw-semibold">NSE Instrument</label>
                            <select name="instrument_id" id="instrument_id" class="form-select" required>
                                @foreach ($instruments as $inst)
                                    <option value="{{ $inst->id }}">{{ $inst->symbol }} (₹{{ number_format((float) $inst->last_price, 2) }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-5">
                            <label for="timeframe" class="form-label fw-semibold">Timeframe</label>
                            <select name="timeframe" id="timeframe" class="form-select" required>
                                <option value="1d">1d (Daily)</option>
                                <option value="15m">15m (Intraday)</option>
                                <option value="1h">1h</option>
                                <option value="5m">5m</option>
                            </select>
                        </div>
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" value="1" name="out_of_sample_only" id="out_of_sample_only">
                        <label class="form-check-label small" for="out_of_sample_only">
                            Evaluate strictly on unseen out-of-sample window (last 30% of candles)
                        </label>
                    </div>
                    <button type="submit" class="btn btn-primary w-100 fw-semibold">Run Backtest (₹1,000 Capital)</button>
                </form>
            </div>
        </div>
    </div>
</div>

{{-- Selected Backtest Equity Curve --}}
@if ($selectedBacktest)
    <div class="card border-0 shadow-sm rounded-3 mt-4">
        <div class="card-header bg-white border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h5 class="mb-0 fw-bold">
                    Backtest #{{ $selectedBacktest->id }}: {{ $selectedBacktest->strategy->code }} on {{ $selectedBacktest->instrument->symbol }} ({{ $selectedBacktest->timeframe }})
                </h5>
                <div class="small text-muted">
                    Period: {{ $selectedBacktest->period_start->format('d M Y') }} – {{ $selectedBacktest->period_end->format('d M Y') }}
                    @if ($selectedBacktest->is_out_of_sample)
                        <span class="badge bg-info text-dark ms-1">OUT-OF-SAMPLE</span>
                    @endif
                    @if ($selectedBacktest->metrics_json['is_demo_candles'] ?? false)
                        <span class="badge bg-warning-subtle text-warning-emphasis ms-1">DEMO CANDLES</span>
                    @endif
                </div>
            </div>
            <div class="d-flex gap-3 small mono">
                <span>Final: <strong>₹{{ number_format((float) $selectedBacktest->final_capital, 2) }}</strong></span>
                <span>Win Rate: <strong>{{ number_format((float) $selectedBacktest->win_rate, 1) }}%</strong></span>
                <span>PF: <strong>{{ $selectedBacktest->profit_factor !== null ? number_format((float) $selectedBacktest->profit_factor, 2) : (($selectedBacktest->metrics_json['gross_profit'] ?? 0) > 0 ? '∞ (No Loss)' : '0.00') }}</strong></span>
                <span>MDD: <strong>{{ number_format((float) $selectedBacktest->max_drawdown_pct, 2) }}%</strong></span>
                <span>Sharpe: <strong>{{ number_format((float) $selectedBacktest->sharpe_ratio, 2) }}</strong></span>
            </div>
        </div>
        <div class="card-body">
            @php($diag = $selectedBacktest->metrics_json['diagnostics'] ?? null)
            @if (is_array($diag))
                <div class="alert {{ ($selectedBacktest->total_trades ?? 0) > 0 ? 'alert-light border' : 'alert-warning' }} small mb-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
                        <div>
                            <span class="badge {{ ($diag['zero_trade_status'] ?? '') === 'EXECUTED' ? 'bg-success' : 'bg-warning text-dark' }} me-1">
                                {{ $diag['zero_trade_status'] ?? 'INFO' }}
                            </span>
                            <strong>{{ $diag['explanation'] ?? '' }}</strong>
                        </div>
                        <span class="text-muted mono">Source: {{ $diag['data_source'] ?? 'DEMO' }}</span>
                    </div>
                    <div class="d-flex flex-wrap gap-3 text-muted mono mt-2">
                        <span>Total Bars: <strong>{{ $diag['total_candles'] ?? 0 }}</strong></span>
                        <span>Warm-up: <strong>{{ $diag['warmup_candles'] ?? 0 }}</strong></span>
                        <span>Evaluated: <strong>{{ $diag['candles_evaluated'] ?? 0 }}</strong></span>
                        <span>BUY Signals: <strong>{{ $diag['buy_signals'] ?? 0 }}</strong></span>
                        <span>SELL Signals: <strong>{{ $diag['sell_signals'] ?? 0 }}</strong></span>
                        <span>Qty=0 Rejects: <strong>{{ $diag['rejected_zero_quantity'] ?? 0 }}</strong></span>
                        <span>Capital Rejects: <strong>{{ $diag['rejected_insufficient_capital'] ?? 0 }}</strong></span>
                        <span>Risk Rejects: <strong>{{ $diag['rejected_risk_limits'] ?? 0 }}</strong></span>
                    </div>
                </div>
            @endif
            <div style="height: 240px;">
                <canvas id="backtestEquityChart"></canvas>
            </div>
        </div>
    </div>
@endif

{{-- Backtest History Table --}}
<div class="card border-0 shadow-sm rounded-3 mt-4">
    <div class="card-header bg-white border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h5 class="mb-0 fw-bold">Backtest Results History ({{ $backtests->count() }})</h5>
        <input type="search" class="form-control form-control-sm" style="max-width: 210px;" placeholder="Filter backtests..." aria-label="Filter backtests" data-table-filter="#backtestHistoryTable">
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small" id="backtestHistoryTable">
            <thead class="table-light">
            <tr>
                <th>#</th>
                <th>Strategy</th>
                <th>Symbol / TF</th>
                <th>Mode</th>
                <th class="text-end">Trades</th>
                <th class="text-end">Final Capital</th>
                <th class="text-end">Win Rate</th>
                <th class="text-end">Profit Factor</th>
                <th class="text-end">Max DD</th>
                <th class="text-end">Expectancy</th>
                <th class="text-end">Sharpe</th>
                <th class="text-end">View</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($backtests as $bt)
                <tr>
                    <td class="mono">#{{ $bt->id }}</td>
                    <td class="fw-semibold">{{ $bt->strategy->code }}</td>
                    <td>{{ $bt->instrument?->symbol }} / {{ $bt->timeframe }}</td>
                    <td>
                        <span class="badge {{ $bt->is_out_of_sample ? 'bg-info text-dark' : 'bg-light text-dark border' }}">
                            {{ $bt->is_out_of_sample ? 'Out-of-Sample' : 'Full' }}
                        </span>
                    </td>
                    <td class="text-end mono">
                        {{ $bt->total_trades }}
                        @if ($bt->total_trades === 0 && isset($bt->metrics_json['diagnostics']['zero_trade_status']))
                            <div class="small text-warning-emphasis">{{ $bt->metrics_json['diagnostics']['zero_trade_status'] }}</div>
                        @endif
                    </td>
                    <td class="text-end mono fw-semibold {{ (float) $bt->final_capital >= (float) $bt->initial_capital ? 'text-success' : 'text-danger' }}">
                        ₹{{ number_format((float) $bt->final_capital, 2) }}
                    </td>
                    <td class="text-end mono">{{ number_format((float) $bt->win_rate, 1) }}%</td>
                    <td class="text-end mono">{{ $bt->profit_factor !== null ? number_format((float) $bt->profit_factor, 2) : (($bt->metrics_json['gross_profit'] ?? 0) > 0 ? '∞' : '0.00') }}</td>
                    <td class="text-end mono">{{ number_format((float) $bt->max_drawdown_pct, 2) }}%</td>
                    <td class="text-end mono">₹{{ number_format((float) $bt->expectancy, 2) }}</td>
                    <td class="text-end mono">{{ number_format((float) $bt->sharpe_ratio, 2) }}</td>
                    <td class="text-end">
                        <a href="{{ route('strategies.index', ['backtest_id' => $bt->id]) }}" class="btn btn-sm btn-outline-primary">Chart</a>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="12" class="text-center text-muted py-4">No backtests run yet.</td>
                </tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection

@push('scripts')
@if ($selectedBacktest)
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
<script>
    (function () {
        const curve = @json($selectedBacktest->equity_curve ?? []);
        if (!curve.length) return;
        new Chart(document.getElementById('backtestEquityChart').getContext('2d'), {
            type: 'line',
            data: {
                labels: curve.map(p => p.time),
                datasets: [{
                    label: 'Portfolio Equity (₹)',
                    data: curve.map(p => p.equity),
                    borderColor: '#0d6efd',
                    backgroundColor: 'rgba(13, 110, 253, 0.08)',
                    fill: true,
                    borderWidth: 2,
                    pointRadius: 0
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    x: { ticks: { maxTicksLimit: 10 } },
                    y: { position: 'right' }
                }
            }
        });
    })();
</script>
@endif
@endpush
