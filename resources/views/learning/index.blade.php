@extends('layouts.app')

@section('title', 'Self-Learning & Error Investigation')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h3 class="fw-bold mb-0">Self-Learning &amp; Post-Trade Investigation</h3>
        <div class="text-muted small">
            Automatic root-cause audits after every completed trade, unseen out-of-sample experiment validation, and promotion gating.
        </div>
    </div>
    <form method="POST" action="{{ route('learning.investigate-pending') }}">
        @csrf
        <button type="submit" class="btn btn-outline-primary btn-sm fw-semibold">
            Investigate Pending Completed Trades
        </button>
    </form>
</div>

<section class="border rounded bg-white p-3 mb-3">
    <strong>Upstox market learning</strong>
    <span class="badge bg-primary">PAPER execution</span>
    <span class="badge bg-secondary">Real orders disabled</span>
    <div class="small mt-2">
        @if (config('trading.learning.paper_adaptation'))
            Automatic review scheduled for 16:15 IST. Repeated losses can propose entry filters.
            Only filters that pass independent testing can affect the matching portfolio, instrument and timeframe.
            Check the scanner version for <code>paper-exp-</code> to see actual use.
        @else
            Automatic paper adaptation is disabled. Existing strategies remain unchanged.
        @endif
    </div>
</section>

@php
    $a = $analytics ?? [
        'total_investigated' => 0,
        'completed_count' => 0,
        'insufficient_data_count' => 0,
        'failed_count' => 0,
        'winning_trades_count' => 0,
        'losing_trades_count' => 0,
        'win_rate_pct' => 0.0,
        'avg_confidence_pct' => 0.0,
        'top_loss_reasons' => collect(),
        'successful_patterns' => collect(),
        'recent_investigations' => collect(),
        'recent_insights' => collect(),
        'hypotheses' => collect(),
        'performance_snapshots' => collect(),
        'experiment_counts' => ['proposed' => 0, 'validated' => 0, 'promoted' => 0, 'rejected' => 0, 'insufficient_data' => 0, 'rolled_back' => 0],
        'advanced_engine' => [
            'paper_adaptation_enabled' => false,
            'optimization_enabled' => true,
            'statistical_min_trades' => 10,
            'full_statistical_sample_target' => 30,
            'unknown_count' => 0,
            'quality_breakdown' => [],
            'total_memories' => 0,
            'locked_memories_count' => 0,
            'memories' => collect(),
            'rollbacks' => collect(),
            'lineage' => collect(),
            'before_after_comparisons' => collect(),
            'last_learning_at' => null,
            'next_review_ist' => '16:15 IST',
        ],
    ];
    $adv = $a['advanced_engine'] ?? [];
@endphp

{{-- Advanced Mathematical Self-Learning Engine Telemetry --}}
<div class="card border-0 shadow-sm rounded-3 mb-4" id="advancedSelfLearningEngineCard">
    <div class="card-header bg-white border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <h5 class="mb-0 fw-bold">Autonomous Self-Learning Intelligence Engine</h5>
            <div class="small text-muted">Evidence-only Bayesian memory, bounded training optimization, OOS validation &amp; rollback protection</div>
        </div>
        <div class="d-flex flex-wrap gap-2 small">
            <span class="badge {{ ($adv['paper_adaptation_enabled'] ?? false) ? 'bg-success' : 'bg-secondary' }}">
                Paper Adaptation: {{ ($adv['paper_adaptation_enabled'] ?? false) ? 'ACTIVE' : 'PAUSED' }}
            </span>
            <span class="badge {{ ($adv['optimization_enabled'] ?? true) ? 'bg-primary' : 'bg-secondary' }}">
                Bounded Optimization: {{ ($adv['optimization_enabled'] ?? true) ? 'ON' : 'OFF' }}
            </span>
            <span class="badge bg-light text-dark border">
                Next Scheduled Cycle: {{ $adv['next_review_ist'] ?? '16:15 IST' }}
            </span>
        </div>
    </div>
    <div class="card-body">
        <div class="row g-3 small mb-3">
            <div class="col-6 col-md-3">
                <div class="p-2 rounded bg-light border">
                    <div class="text-muted">UNKNOWN / Pending Reassessment</div>
                    <div class="fs-5 fw-bold mono">{{ (int) ($adv['unknown_count'] ?? 0) }}</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="p-2 rounded bg-light border">
                    <div class="text-muted">Permanent Learning Memories</div>
                    <div class="fs-5 fw-bold mono">{{ (int) ($adv['total_memories'] ?? 0) }}</div>
                    <div class="text-muted">{{ (int) ($adv['locked_memories_count'] ?? 0) }} hash-locked cooldown(s)</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="p-2 rounded bg-light border">
                    <div class="text-muted">Statistical Sample Targets</div>
                    <div class="fs-6 fw-bold mono">{{ (int) ($adv['statistical_min_trades'] ?? 10) }} min / {{ (int) ($adv['full_statistical_sample_target'] ?? 30) }} full</div>
                    <div class="text-muted">Bonferroni + Wilson 95% CI</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="p-2 rounded bg-light border">
                    <div class="text-muted">Last Learning Update</div>
                    <div class="fw-bold mono">{{ $adv['last_learning_at'] ? \Carbon\Carbon::parse($adv['last_learning_at'])->timezone('Asia/Kolkata')->format('d M H:i') . ' IST' : 'No learning events yet' }}</div>
                    <div class="text-muted">Rollbacks: {{ (int) ($a['experiment_counts']['rolled_back'] ?? 0) }}</div>
                </div>
            </div>
        </div>

        @if (!empty($adv['quality_breakdown']))
            <div class="small">
                <strong class="me-2">Decision Quality Classification:</strong>
                @foreach ($adv['quality_breakdown'] as $category => $catCount)
                    <span class="badge bg-light text-dark border me-1">{{ $category }}: {{ $catCount }}</span>
                @endforeach
            </div>
        @endif
    </div>
</div>

@php
    $predStats = $adv['prediction_metrics'] ?? [];
    $recentPreds = $adv['recent_predictions'] ?? collect();
@endphp

{{-- Predictive Market Intelligence & Shadow-Mode Evaluation --}}
<div class="card border-0 shadow-sm rounded-3 mb-4" id="predictiveIntelligenceCard">
    <div class="card-header bg-white border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <h5 class="mb-0 fw-bold">Predictive Market Intelligence &amp; Expected Value Engine</h5>
            <div class="small text-muted">Actual DB-backed directional probabilities, target-before-SL estimates, EV after NSE costs, Brier calibration &amp; drift</div>
        </div>
        <div class="d-flex flex-wrap gap-2 small">
            <span class="badge bg-success-subtle text-success-emphasis border">
                Paper Trading: {{ config('trading.paper_only', true) ? 'ENABLED' : 'OFF' }}
            </span>
            <span class="badge bg-secondary-subtle text-secondary-emphasis border">
                Real Trading: {{ config('trading.real_trading_enabled', false) ? 'ENABLED' : 'DISABLED' }}
            </span>
            <span class="badge {{ ($adv['predictive_enabled'] ?? true) ? 'bg-primary' : 'bg-secondary' }}">
                Predictive Engine: {{ ($adv['predictive_enabled'] ?? true) ? 'ACTIVE' : 'OFF' }}
            </span>
            <span class="badge {{ ($adv['predictive_shadow_mode'] ?? true) ? 'bg-warning text-dark' : 'bg-success' }}">
                Mode: {{ ($adv['predictive_shadow_mode'] ?? true) ? 'SHADOW EVALUATION ONLY' : 'LIVE FILTERING' }}
            </span>
            @if (!empty($predStats['is_drifted']))
                <span class="badge bg-danger">DRIFT DETECTED</span>
            @endif
        </div>
    </div>
    <div class="card-body">
        <div class="row g-3 small mb-3">
            <div class="col-6 col-md-3">
                <div class="p-2 rounded bg-light border">
                    <div class="text-muted">Predictions Logged / Pending</div>
                    <div class="fs-5 fw-bold mono">{{ (int) ($predStats['total_predictions'] ?? 0) }} / {{ (int) ($predStats['pending_count'] ?? 0) }}</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="p-2 rounded bg-light border">
                    <div class="text-muted">Resolved (Correct / Incorrect)</div>
                    <div class="fs-5 fw-bold mono">
                        <span class="text-success">{{ (int) ($predStats['correct_count'] ?? 0) }}</span> /
                        <span class="text-danger">{{ (int) ($predStats['incorrect_count'] ?? 0) }}</span>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="p-2 rounded bg-light border">
                    <div class="text-muted">Direction Accuracy</div>
                    <div class="fs-5 fw-bold mono">{{ isset($predStats['direction_accuracy_pct']) && $predStats['direction_accuracy_pct'] !== null ? number_format((float) $predStats['direction_accuracy_pct'], 1) . '%' : 'Insufficient data' }}</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="p-2 rounded bg-light border">
                    <div class="text-muted">Brier Score / Log-Loss</div>
                    <div class="fw-bold mono">
                        {{ isset($predStats['mean_brier_score']) && $predStats['mean_brier_score'] !== null ? number_format((float) $predStats['mean_brier_score'], 4) : '—' }}
                        /
                        {{ isset($predStats['mean_log_loss']) && $predStats['mean_log_loss'] !== null ? number_format((float) $predStats['mean_log_loss'], 4) : '—' }}
                    </div>
                </div>
            </div>
        </div>

        @php
            $activeMv = $predStats['active_model_version'] ?? null;
            $featDrift = $predStats['feature_drift'] ?? [];
        @endphp
        <div class="row g-2 small mb-3">
            <div class="col-md-4">
                <div class="p-2 rounded border bg-light h-100">
                    <div class="fw-semibold text-muted mb-1">Active Predictive Model Version</div>
                    @if (is_array($activeMv))
                        <div class="mono fw-bold">{{ $activeMv['version'] }} ({{ $activeMv['model_type'] }})</div>
                        <div class="text-muted">
                            Eligibility: <span class="badge {{ ($activeMv['is_validated'] ?? false) ? 'bg-success-subtle text-success-emphasis' : 'bg-warning text-dark' }}">{{ ($activeMv['is_promoted'] ?? false) ? 'PROMOTED' : (($activeMv['is_validated'] ?? false) ? 'VALIDATED' : 'SHADOW_ONLY') }}</span>
                            &bull; Prev Acc: {{ isset($predStats['previous_accuracy_pct']) && $predStats['previous_accuracy_pct'] !== null ? number_format((float) $predStats['previous_accuracy_pct'], 1).'%' : '—' }}
                        </div>
                        <div class="text-muted">Validated: {{ !empty($activeMv['validated_at']) ? \Carbon\Carbon::parse($activeMv['validated_at'])->timezone('Asia/Kolkata')->format('d M H:i').' IST' : 'Pending' }}</div>
                    @else
                        <div class="mono text-muted">Statistical Ensemble (No ML ModelVersion promoted yet)</div>
                        <div class="text-muted">Promotion Eligibility: SHADOW_EVALUATION</div>
                    @endif
                </div>
            </div>
            <div class="col-md-4">
                <div class="p-2 rounded border bg-light h-100">
                    <div class="fw-semibold text-muted mb-1">Net Expected Value &amp; Baseline Edge</div>
                    <div class="mono">
                        Mean EV: <strong class="{{ ((float) ($predStats['avg_expected_value'] ?? 0.0)) >= 0 ? 'text-success' : 'text-danger' }}">
                            {{ isset($predStats['avg_expected_value']) && $predStats['avg_expected_value'] !== null ? '₹'.number_format((float) $predStats['avg_expected_value'], 2) : '—' }}
                        </strong>
                        &bull; Excess vs Naive: <strong>{{ isset($predStats['excess_over_baseline_pct']) && $predStats['excess_over_baseline_pct'] !== null ? ($predStats['excess_over_baseline_pct'] >= 0 ? '+' : '').number_format((float) $predStats['excess_over_baseline_pct'], 2).'%' : '—' }}</strong>
                    </div>
                    <div class="text-muted">Overdue pending: {{ (int) ($predStats['overdue_pending_count'] ?? 0) }} &bull; Expired: {{ (int) ($predStats['expired_count'] ?? 0) }}</div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="p-2 rounded border bg-light h-100">
                    <div class="fw-semibold text-muted mb-1">Feature &amp; Regime Drift Monitor (PSI)</div>
                    <div class="mono">
                        Status: <strong class="{{ ($predStats['is_drifted'] ?? false) ? 'text-danger' : 'text-success' }}">{{ ($predStats['is_drifted'] ?? false) ? 'DRIFT DETECTED' : 'STABLE' }}</strong>
                        &bull; Max PSI: <strong>{{ number_format((float) ($featDrift['max_psi'] ?? 0.0), 3) }}</strong>
                    </div>
                    <div class="text-muted">Max Z-Shift: {{ number_format((float) ($featDrift['max_z_shift'] ?? 0.0), 2) }} ({{ (int) ($featDrift['sample_count'] ?? 0) }} vecs)</div>
                </div>
            </div>
        </div>

        @if (!empty($predStats['insufficient_sample']))
            <div class="alert alert-light border small py-2 mb-3">
                <strong>Insufficient prediction sample:</strong>
                Only {{ (int) ($predStats['resolved_count'] ?? 0) }} resolved prediction(s) recorded (minimum {{ (int) ($predStats['drift_min_resolved'] ?? 15) }} required for statistical calibration/drift claims). No accuracy guarantees are implied.
            </div>
        @endif

        @if (!empty($predStats['drift_reasons']))
            <div class="alert alert-danger small py-2 mb-3">
                <strong>Active Drift Signals:</strong> {{ implode(' | ', $predStats['drift_reasons']) }}
            </div>
        @endif

        @if (($predStats['resolved_count'] ?? 0) > 0)
            <div class="row g-2 small mb-3">
                <div class="col-md-4">
                    <div class="p-2 rounded border bg-light h-100">
                        <div class="fw-semibold text-muted mb-1">Multiclass Quality vs Baseline</div>
                        <div class="mono">
                            BalAcc: <strong>{{ $predStats['balanced_accuracy_pct'] !== null ? number_format((float) $predStats['balanced_accuracy_pct'], 1).'%' : '—' }}</strong>
                            &bull; MacroF1: <strong>{{ $predStats['macro_f1'] !== null ? number_format((float) $predStats['macro_f1'], 3) : '—' }}</strong>
                            &bull; Baseline ({{ $predStats['majority_baseline_class'] ?? 'SIDEWAYS' }}): <strong>{{ $predStats['majority_baseline_pct'] !== null ? number_format((float) $predStats['majority_baseline_pct'], 1).'%' : '—' }}</strong>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="p-2 rounded border bg-light h-100">
                        <div class="fw-semibold text-muted mb-1">By Timeframe (15m / 1h / 1d)</div>
                        <div class="mono">
                            @foreach (['15m', '1h', '1d'] as $hz)
                                @php $hRow = $predStats['by_horizon'][$hz] ?? ['resolved' => 0, 'accuracy_pct' => null]; @endphp
                                <span class="me-2">{{ $hz }}: <strong>{{ $hRow['resolved'] > 0 && $hRow['accuracy_pct'] !== null ? number_format((float) $hRow['accuracy_pct'], 1).'%' : '0 res' }}</strong></span>
                            @endforeach
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="p-2 rounded border bg-light h-100">
                        <div class="fw-semibold text-muted mb-1">Bullish / Bearish / Sideways Precision</div>
                        <div class="mono">
                            @foreach (['BULLISH', 'BEARISH', 'SIDEWAYS'] as $clsName)
                                @php $cStat = $predStats['per_class'][$clsName] ?? ['precision' => 0, 'recall' => 0]; @endphp
                                <span class="me-2">{{ substr($clsName, 0, 4) }} P:{{ number_format((float) $cStat['precision'] * 100.0, 0) }}%/R:{{ number_format((float) $cStat['recall'] * 100.0, 0) }}%</span>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
        @endif

        @php $byStockRows = $predStats['by_stock'] ?? []; @endphp
        @if (!empty($byStockRows))
            <div class="mb-3">
                <div class="small fw-semibold text-muted mb-1">Stock-Wise Prediction Performance ({{ count($byStockRows) }} instruments)</div>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered mb-0 small">
                        <thead class="table-light">
                            <tr><th>Symbol</th><th class="text-end">Resolved</th><th class="text-end">Correct</th><th class="text-end">Accuracy</th><th class="text-end">Avg Conf</th><th class="text-end">Mean EV</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($byStockRows as $sRow)
                                <tr>
                                    <td class="fw-semibold">{{ $sRow['symbol'] }}</td>
                                    <td class="text-end mono">{{ $sRow['resolved'] }}</td>
                                    <td class="text-end mono">{{ $sRow['correct'] }}</td>
                                    <td class="text-end mono">{{ number_format((float) $sRow['accuracy_pct'], 1) }}%</td>
                                    <td class="text-end mono">{{ number_format((float) ($sRow['avg_confidence'] ?? 0.0) * 100.0, 1) }}%</td>
                                    <td class="text-end mono {{ ((float) ($sRow['avg_expected_value'] ?? 0.0)) >= 0 ? 'text-success' : 'text-danger' }}">₹{{ number_format((float) ($sRow['avg_expected_value'] ?? 0.0), 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @php $hypAudit = $adv['hypothetical_trade_audit'] ?? null; @endphp
        @if (is_array($hypAudit) && ($hypAudit['trades_count'] ?? 0) > 0)
            <div class="alert alert-light border small py-2 mb-3">
                <strong>Actual vs Hypothetical Tick-Audited P&amp;L ({{ $hypAudit['trades_count'] }} trades):</strong>
                Recorded Net: <span class="mono">₹{{ number_format((float) ($hypAudit['original_summary']['total_net_pnl'] ?? 0.0), 2) }}</span>
                &bull; Corrected Hypothetical: <span class="mono">₹{{ number_format((float) ($hypAudit['hypothetical_corrected_summary']['total_net_pnl'] ?? 0.0), 2) }}</span>
                &bull; Tick-Bug Affected: <span class="mono">{{ (int) ($hypAudit['tick_bug_affected_count'] ?? 0) }}</span>
            </div>
        @endif

        @if (!empty($adv['recent_strategy_selections']) && $adv['recent_strategy_selections']->isNotEmpty())
            <div class="mb-3">
                <div class="small fw-semibold text-muted mb-1">Recent Strategy Selection &amp; Rejection Audit</div>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered mb-0 small">
                        <thead class="table-light">
                            <tr><th>Symbol / TF</th><th>Selected Strategy</th><th>Decision / Evaluations</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($adv['recent_strategy_selections']->take(5) as $selLog)
                                @php $sel = $selLog->indicators_json['strategy_selection'] ?? []; @endphp
                                <tr>
                                    <td class="mono">{{ $selLog->instrument?->symbol ?? 'NSE' }} ({{ $selLog->timeframe }})</td>
                                    <td class="fw-semibold">{{ $sel['selected_strategy_code'] ?? 'NONE (HOLD)' }}</td>
                                    <td class="text-muted">{{ $sel['reason'] ?? ($selLog->reason ?? 'Evaluated') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @if (!empty($predStats['calibration_bins']))
            <div class="mb-3" style="height: 170px; position: relative;">
                <canvas id="predictionCalibrationChart"></canvas>
            </div>
        @endif

        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
            <span class="small fw-semibold text-muted">Recent Pre-Outcome Market Predictions</span>
            <input type="search" class="form-control form-control-sm" style="max-width: 210px;" placeholder="Filter predictions..." aria-label="Filter market predictions" data-table-filter="#predictionsTable">
        </div>

        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0 small" id="predictionsTable">
                <thead class="table-light">
                <tr>
                    <th>Mode / Horizon</th>
                    <th>Symbol &amp; Regime</th>
                    <th>Probabilities (Bull / Bear / Side)</th>
                    <th class="text-end">P(Target)</th>
                    <th class="text-end">EV (After Costs)</th>
                    <th>Action / Outcome</th>
                    <th>Reasoning</th>
                </tr>
                </thead>
                <tbody>
                @forelse ($recentPreds as $pred)
                    <tr>
                        <td>
                            <code>{{ $pred->data_mode }}</code>
                            <span class="badge bg-light text-dark border">{{ $pred->horizon_code }}</span>
                            @if ($pred->is_shadow_mode)
                                <span class="badge bg-warning-subtle text-dark border">SHADOW</span>
                            @endif
                        </td>
                        <td>
                            <strong>{{ $pred->instrument?->symbol ?? '—' }}</strong>
                            <div class="text-muted">{{ $pred->market_regime ?? '—' }}</div>
                        </td>
                        <td class="mono">
                            {{ number_format((float) $pred->prob_bullish * 100.0, 1) }}% /
                            {{ number_format((float) $pred->prob_bearish * 100.0, 1) }}% /
                            {{ number_format((float) $pred->prob_sideways * 100.0, 1) }}%
                        </td>
                        <td class="text-end mono">{{ number_format((float) $pred->prob_target_before_sl * 100.0, 1) }}%</td>
                        <td class="text-end mono {{ (float) $pred->expected_value_amount >= 0 ? 'text-success' : 'text-danger' }}">
                            ₹{{ number_format((float) $pred->expected_value_amount, 2) }}
                        </td>
                        <td>
                            <span class="badge bg-light text-dark border">{{ $pred->predicted_action }}</span>
                            <div class="text-muted">{{ $pred->actual_outcome ?? $pred->status }}</div>
                        </td>
                        <td class="text-muted">{{ $pred->explanation ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center text-muted py-3">No pre-outcome market predictions recorded yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

{{-- Phase 2 Self-Learning Summary Cards --}}
<div class="row g-3 mb-4" id="selfLearningSummaryCards">
    <div class="col-6 col-lg-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="small text-muted">Trades Investigated</div>
                <div class="fs-4 fw-bold mono">{{ $a['total_investigated'] }}</div>
                <div class="small text-muted">
                    Completed: {{ $a['completed_count'] }} &bull; Insufficient: {{ $a['insufficient_data_count'] }} &bull;
                    <span class="{{ $a['failed_count'] > 0 ? 'text-danger fw-semibold' : '' }}">Failures: {{ $a['failed_count'] }}</span>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="small text-muted">Winning vs Losing Trades</div>
                <div class="fs-4 fw-bold mono">
                    <span class="text-success">{{ $a['winning_trades_count'] }}W</span>
                    /
                    <span class="text-danger">{{ $a['losing_trades_count'] }}L</span>
                </div>
                <div class="small text-muted">Investigated Win Rate: {{ number_format((float) $a['win_rate_pct'], 1) }}%</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="small text-muted">Learning Confidence</div>
                <div class="fs-4 fw-bold mono">{{ number_format((float) $a['avg_confidence_pct'], 1) }}%</div>
                <div class="small text-muted">Point-in-time evidence score (correlation &ne; causation)</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="small text-muted">Experiments Pipeline</div>
                <div class="fs-6 fw-bold mono mt-1">
                    Proposed {{ $a['experiment_counts']['proposed'] }} &bull; Validated {{ $a['experiment_counts']['validated'] }}
                </div>
                <div class="small text-muted">
                    Accepted/Promoted: <span class="text-success fw-semibold">{{ $a['experiment_counts']['promoted'] }}</span>
                    &bull; Rejected: <span class="text-danger">{{ $a['experiment_counts']['rejected'] }}</span>
                </div>
            </div>
        </div>
    </div>
</div>

{{-- Loss Reasons & Successful Winning Patterns --}}
<div class="row g-3 mb-4">
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-bottom py-2 d-flex justify-content-between align-items-center">
                <h6 class="mb-0 fw-bold">Most Common Loss Reasons</h6>
                <span class="badge bg-danger-subtle text-danger-emphasis">CONFIRMED / LIKELY / POSSIBLE</span>
            </div>
            <div class="list-group list-group-flush small">
                @forelse ($a['top_loss_reasons'] as $reason)
                    <div class="list-group-item">
                        <div class="d-flex justify-content-between align-items-center">
                            <code>{{ $reason['category_code'] }}</code>
                            <span class="mono fw-semibold">{{ $reason['count'] }} trade(s) &bull; {{ number_format((float) $reason['avg_confidence'], 0) }}% conf</span>
                        </div>
                        <div class="text-muted mt-1">{{ $reason['sample_description'] }}</div>
                    </div>
                @empty
                    <div class="p-3 text-center text-muted">No recurring loss factors classified yet.</div>
                @endforelse
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-bottom py-2 d-flex justify-content-between align-items-center">
                <h6 class="mb-0 fw-bold">Successful Reusable Trading Patterns</h6>
                <span class="badge bg-success-subtle text-success-emphasis">WINNING TELEMETRY</span>
            </div>
            <div class="list-group list-group-flush small">
                @forelse ($a['successful_patterns'] as $pat)
                    <div class="list-group-item">
                        <div class="d-flex justify-content-between align-items-center">
                            <code class="text-success">{{ $pat['category_code'] }}</code>
                            <span class="mono fw-semibold">{{ $pat['count'] }} win(s) &bull; {{ number_format((float) $pat['avg_confidence'], 0) }}% conf</span>
                        </div>
                        <div class="text-muted mt-1">{{ $pat['sample_description'] }}</div>
                    </div>
                @empty
                    <div class="p-3 text-center text-muted">No reusable winning patterns recorded yet.</div>
                @endforelse
            </div>
        </div>
    </div>
</div>

{{-- Adaptive Learning Hypotheses --}}
<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
        <h5 class="mb-0 fw-bold">Learning Hypotheses &amp; Statistical Support ({{ $a['hypotheses']->count() }})</h5>
        <span class="badge bg-secondary-subtle text-secondary-emphasis">Minimum 2 Trades Required &bull; No Auto-Mutation</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
            <tr>
                <th>Strategy</th>
                <th>Type</th>
                <th>Pattern &amp; Hypothesis</th>
                <th>Support</th>
                <th>Status</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($a['hypotheses'] as $hyp)
                <tr>
                    <td class="fw-semibold">{{ $hyp->strategy?->code ?? '—' }}</td>
                    <td><code>{{ $hyp->hypothesis_type }}</code></td>
                    <td>
                        <div class="fw-semibold">{{ $hyp->title }}</div>
                        <div class="text-muted">{{ $hyp->statement }}</div>
                    </td>
                    <td class="mono">{{ $hyp->supporting_trade_count }}/{{ $hyp->total_relevant_trades }} ({{ number_format((float) $hyp->support_ratio * 100.0, 1) }}%)</td>
                    <td><span class="badge bg-light text-dark border">{{ $hyp->status }}</span></td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-center text-muted py-3">No statistical learning hypotheses generated yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

{{-- Strategy Performance Snapshots --}}
<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-white border-bottom py-3">
        <h5 class="mb-0 fw-bold">Strategy Performance Comparisons ({{ $a['performance_snapshots']->count() }})</h5>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
            <tr>
                <th>Strategy</th>
                <th>Scope</th>
                <th>Version</th>
                <th class="text-end">Trades</th>
                <th class="text-end">Win Rate</th>
                <th class="text-end">Expectancy</th>
                <th class="text-end">Profit Factor</th>
                <th class="text-end">Max DD</th>
                <th class="text-end">Avg R:R</th>
                <th class="text-end">Charges</th>
                <th class="text-end">Net P&amp;L</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($a['performance_snapshots'] as $snap)
                <tr>
                    <td class="fw-semibold">{{ $snap->strategy?->code ?? '—' }}</td>
                    <td><code>{{ $snap->snapshot_scope }}</code></td>
                    <td class="mono">{{ $snap->modelVersion?->version ?? '—' }}</td>
                    <td class="text-end mono">{{ $snap->total_trades }}</td>
                    <td class="text-end mono">{{ number_format((float) $snap->win_rate, 1) }}%</td>
                    <td class="text-end mono">₹{{ number_format((float) $snap->expectancy, 2) }}</td>
                    <td class="text-end mono">{{ number_format((float) $snap->profit_factor, 2) }}</td>
                    <td class="text-end mono">{{ number_format((float) $snap->max_drawdown_pct, 2) }}%</td>
                    <td class="text-end mono">{{ $snap->avg_reward_risk !== null ? number_format((float) $snap->avg_reward_risk, 2) : '—' }}</td>
                    <td class="text-end mono">₹{{ number_format((float) $snap->total_charges, 2) }}</td>
                    <td class="text-end mono fw-semibold {{ (float) $snap->net_pnl >= 0 ? 'text-success' : 'text-danger' }}">
                        ₹{{ number_format((float) $snap->net_pnl, 2) }}
                    </td>
                </tr>
            @empty
                <tr><td colspan="11" class="text-center text-muted py-3">No strategy performance snapshots captured yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

{{-- Recent Learning Insights --}}
<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-white border-bottom py-3">
        <h5 class="mb-0 fw-bold">Recent Learning Insights ({{ $a['recent_insights']->count() }})</h5>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
            <tr>
                <th>Symbol</th>
                <th>Type</th>
                <th>Factor / Pattern</th>
                <th>Classification</th>
                <th>Regime</th>
                <th>Evidence &amp; Explanation</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($a['recent_insights'] as $ins)
                <tr>
                    <td class="fw-semibold">{{ $ins->trade?->instrument?->symbol ?? '—' }}</td>
                    <td><span class="badge {{ $ins->insight_type === 'WIN_PATTERN' ? 'bg-success' : ($ins->insight_type === 'LOSS_FACTOR' ? 'bg-danger' : 'bg-secondary') }}">{{ $ins->insight_type }}</span></td>
                    <td><code>{{ $ins->category_code }}</code></td>
                    <td><span class="badge bg-light text-dark border">{{ $ins->classification }}</span> ({{ number_format((float) $ins->confidence_score * 100.0, 0) }}%)</td>
                    <td>{{ $ins->market_regime ?? '—' }}</td>
                    <td class="text-muted">{{ $ins->description }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-center text-muted py-3">No recent learning insights yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

{{-- Learning Alerts --}}
<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
        <h5 class="mb-0 fw-bold">Learning Alerts</h5>
        <span class="badge {{ $unreadCount > 0 ? 'bg-danger' : 'bg-secondary' }}">{{ $unreadCount }} Unread</span>
    </div>
    <div class="list-group list-group-flush">
        @forelse ($alerts as $alert)
            <div class="list-group-item d-flex justify-content-between align-items-start gap-3 {{ $alert->is_read ? 'bg-light text-muted' : '' }}">
                <div>
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge {{ $alert->severity === 'HIGH' ? 'bg-danger' : ($alert->severity === 'MEDIUM' ? 'bg-warning text-dark' : 'bg-info text-dark') }}">
                            {{ $alert->severity }}
                        </span>
                        <strong>{{ $alert->title }}</strong>
                        <span class="small text-muted">{{ $alert->created_at->format('d M H:i') }}</span>
                    </div>
                    <div class="small mt-1">{{ $alert->message }}</div>
                </div>
                @if (! $alert->is_read)
                    <form method="POST" action="{{ route('learning.alerts.read', $alert) }}">
                        @csrf
                        <button type="submit" class="btn btn-sm btn-outline-secondary">Mark Read</button>
                    </form>
                @endif
            </div>
        @empty
            <div class="p-4 text-center text-muted small">No learning alerts generated yet.</div>
        @endforelse
    </div>
</div>

{{-- Proposed Learning Experiments --}}
<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
        <h5 class="mb-0 fw-bold">Proposed Strategy Experiments ({{ $experiments->count() }})</h5>
        <span class="badge bg-info-subtle text-info-emphasis">Never Auto-Promoted Without Unseen Validation</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
            <tr>
                <th>#</th>
                <th>Strategy</th>
                <th>Experiment &amp; Hypothesis</th>
                <th>Status</th>
                <th>Validate on Unseen Data</th>
                <th class="text-end">Promotion</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($experiments as $exp)
                <tr>
                    <td class="mono">#{{ $exp->id }}</td>
                    <td class="fw-semibold">{{ $exp->strategy->code }}</td>
                    <td>
                        <div class="fw-semibold">{{ $exp->title }}</div>
                        <div class="text-muted">{{ $exp->hypothesis }}</div>
                        @php
                            $changes = $exp->proposed_changes_json ?? [];
                        @endphp
                        @if (!empty($changes['parameter_rationale']))
                            <ul class="mb-0 mt-1 ps-3 text-muted">
                                @foreach ($changes['parameter_rationale'] as $diff)
                                    <li>
                                        <code>{{ $diff['parameter'] ?? '' }}</code>:
                                        <span class="mono">{{ $diff['from'] ?? '—' }} &rarr; <strong>{{ $diff['to'] ?? '—' }}</strong></span>
                                        — {{ $diff['reason'] ?? '' }}
                                    </li>
                                @endforeach
                            </ul>
                        @elseif (!empty($changes['baseline_parameters']) && !empty($changes['candidate_parameters']))
                            <div class="mt-1 small mono text-muted">
                                @foreach ($changes['candidate_parameters'] as $k => $v)
                                    @if (($changes['baseline_parameters'][$k] ?? null) !== $v)
                                        <span class="badge bg-light text-dark border me-1">
                                            {{ $k }}: {{ $changes['baseline_parameters'][$k] ?? '—' }} &rarr; {{ $v }}
                                        </span>
                                    @endif
                                @endforeach
                            </div>
                        @endif
                    </td>
                    <td>
                        @php
                            $expBadge = match ($exp->status) {
                                'PROMOTED' => 'bg-success',
                                'VALIDATED' => 'bg-info text-dark',
                                'INSUFFICIENT_DATA' => 'bg-secondary',
                                'ROLLED_BACK' => 'bg-dark',
                                'REJECTED' => 'bg-danger',
                                default => 'bg-warning text-dark',
                            };
                        @endphp
                        <span class="badge {{ $expBadge }}">{{ $exp->status }}</span>
                        @php
                            $val = $exp->validation_results_json ?? null;
                        @endphp
                        @if (!empty($exp->proposed_changes_json['paper_entry_only']))
                            <div class="small mt-1">PAPER · Portfolio #{{ $exp->portfolio_id }} · {{ $exp->proposed_changes_json['paper_timeframe'] ?? '—' }}</div>
                            @if (!config('trading.learning.paper_adaptation'))
                                <div class="small text-muted">Automatic review off</div>
                            @elseif ($exp->status === 'PROPOSED')
                                <div class="small text-muted">{{ $val['waiting'] ?? 'Pending automatic review. Requires eligible automation and independent completed Upstox candles.' }}</div>
                            @elseif (!empty($val['paper_scope']) && $exp->status === 'VALIDATED')
                                <div class="small text-success">Paper entry candidate · paper-exp-{{ $exp->id }} · subject to scanner and risk checks</div>
                            @endif
                        @endif
                        @if (is_array($val) && !isset($val['waiting']))
                            <div class="mt-1 small mono text-muted">
                                {{ $val['instrument'] ?? '' }} ({{ $val['timeframe'] ?? '' }}):
                                Cand {{ $val['candidate']['total_trades'] ?? 0 }} tr / ₹{{ number_format((float) ($val['candidate']['final_capital'] ?? 0), 2) }}
                                (PF {{ number_format((float) ($val['candidate']['profit_factor'] ?? 0), 2) }},
                                Exp ₹{{ number_format((float) ($val['candidate']['expectancy'] ?? 0), 2) }})
                            </div>
                            @if ($exp->status === 'VALIDATED' && $exp->passed_unseen_validation)
                                <div class="text-success small mt-1">
                                    All out-of-sample and walk-forward validation conditions passed. Manual approval is required before promotion.
                                </div>
                            @elseif ($exp->status === 'INSUFFICIENT_DATA')
                                @php
                                    $insuffReasons = $val['insufficient_data_reasons'] ?? $val['rejection_reasons'] ?? [];
                                @endphp
                                <div class="text-muted small mt-1">
                                    <strong>Insufficient data (not a strategy failure):</strong>
                                    {{ !empty($insuffReasons) ? implode(' ', $insuffReasons) : 'Collect more historical data and retry.' }}
                                </div>
                            @elseif (!empty($val['rejection_reasons']))
                                <div class="text-danger small mt-1">
                                    {{ implode(' ', $val['rejection_reasons']) }}
                                </div>
                            @endif
                            @php
                                $statConf = $exp->statistical_confidence_json ?? ($val['statistical_confidence'] ?? null);
                            @endphp
                            @if (is_array($statConf) && isset($statConf['win_rate_wilson_95ci']))
                                <div class="small text-muted mono mt-1">
                                    Wilson 95% CI: {{ number_format((float) ($statConf['win_rate_wilson_95ci']['lower'] ?? 0) * 100.0, 1) }}%–{{ number_format((float) ($statConf['win_rate_wilson_95ci']['upper'] ?? 0) * 100.0, 1) }}%
                                    | Welch p={{ number_format((float) ($statConf['welch_t_test_vs_baseline']['two_tailed_p'] ?? 1.0), 3) }}
                                    (Bonferroni α={{ number_format((float) ($statConf['bonferroni_alpha'] ?? 0.05), 3) }})
                                </div>
                                @if (!empty($statConf['uncertainty_warning']))
                                    <div class="small text-warning-emphasis">{{ $statConf['uncertainty_warning'] }}</div>
                                @endif
                            @endif
                        @endif
                    </td>
                    <td>
                        <form method="POST" action="{{ route('learning.experiments.validate', $exp) }}" class="d-flex gap-1">
                            @csrf
                            <select name="instrument_id" class="form-select form-select-sm" style="width: auto;">
                                @foreach ($instruments as $inst)
                                    <option value="{{ $inst->id }}">{{ $inst->symbol }}</option>
                                @endforeach
                            </select>
                            <select name="timeframe" class="form-select form-select-sm" style="width: auto;">
                                <option value="15m" selected>15m</option>
                                <option value="1d">1d</option>
                            </select>
                            <button type="submit" class="btn btn-sm btn-outline-primary">Validate</button>
                        </form>
                    </td>
                    <td class="text-end">
                        @if ($exp->status === 'VALIDATED' && $exp->passed_unseen_validation)
                            <form method="POST" action="{{ route('learning.experiments.promote', $exp) }}">
                                @csrf
                                <button type="submit" class="btn btn-sm btn-success">Approve &amp; Promote</button>
                            </form>
                        @elseif ($exp->status === 'PROMOTED')
                            <span class="text-success fw-semibold">Promoted</span>
                        @elseif ($exp->status === 'INSUFFICIENT_DATA')
                            <span class="text-muted">Blocked (Insufficient Data)</span>
                        @else
                            <span class="text-muted">Blocked</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-center text-muted py-4">No proposed learning experiments yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

{{-- Model & Rule Version History --}}
<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
        <h5 class="mb-0 fw-bold">Strategy &amp; Model Version History ({{ $modelVersions->count() }})</h5>
        <span class="badge bg-secondary-subtle text-secondary-emphasis">Rule-Tuning Snapshots (No ML Training)</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
            <tr>
                <th>Version</th>
                <th>Strategy</th>
                <th>Type</th>
                <th>Status</th>
                <th>Validation Metrics</th>
                <th>Hyperparameters</th>
                <th>Validated / Promoted</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($modelVersions as $mv)
                <tr>
                    <td class="mono fw-semibold">{{ $mv->version }}</td>
                    <td>{{ $mv->strategy?->code ?? '—' }}</td>
                    <td><code>{{ $mv->model_type }}</code></td>
                    <td>
                        <span class="badge {{ $mv->is_promoted ? 'bg-success' : ($mv->is_validated ? 'bg-info text-dark' : 'bg-danger') }}">
                            {{ $mv->status }}
                        </span>
                    </td>
                    <td class="mono">
                        @if (is_array($mv->validation_metrics))
                            {{ $mv->validation_metrics['instrument'] ?? '' }} ({{ $mv->validation_metrics['timeframe'] ?? '' }}):
                            {{ $mv->validation_metrics['total_trades'] ?? 0 }} tr |
                            PF {{ number_format((float) ($mv->validation_metrics['profit_factor'] ?? 0), 2) }} |
                            MDD {{ number_format((float) ($mv->validation_metrics['max_drawdown_pct'] ?? 0), 2) }}%
                        @else
                            —
                        @endif
                    </td>
                    <td class="mono text-muted">
                        @foreach ($mv->hyperparameters ?? [] as $k => $v)
                            <span class="me-2">{{ $k }}={{ $v }}</span>
                        @endforeach
                    </td>
                    <td class="text-muted">
                        {{ $mv->promoted_at?->format('d M H:i') ?? $mv->validated_at?->format('d M H:i') ?? '—' }}
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-center text-muted py-4">No rule-tuning model versions recorded yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

{{-- Permanent Learning Memory & Confidence Bounds --}}
<div class="card border-0 shadow-sm rounded-3 mb-4" id="permanentLearningMemoryCard">
    <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
        <h5 class="mb-0 fw-bold">Permanent Mode-Isolated Learning Memory ({{ ($adv['memories'] ?? collect())->count() }})</h5>
        <span class="badge bg-light text-dark border">Isolated by Mode (DEMO / LIVE_MARKET_PAPER / HISTORICAL_REPLAY)</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
            <tr>
                <th>Mode</th>
                <th>Type</th>
                <th>Strategy / Symbol</th>
                <th>Regime</th>
                <th class="text-end">Samples</th>
                <th class="text-end">Bayesian Prob</th>
                <th class="text-end">Expectancy</th>
                <th>Evidence Summary</th>
            </tr>
            </thead>
            <tbody>
            @php
                $memoriesList = $adv['memories'] ?? collect();
            @endphp
            @forelse ($memoriesList as $mem)
                <tr>
                    <td><code>{{ $mem->data_mode }}</code></td>
                    <td><span class="badge bg-light text-dark border">{{ $mem->memory_type }}</span></td>
                    <td>{{ $mem->strategy?->code ?? '—' }} @if ($mem->instrument) · <strong>{{ $mem->instrument->symbol }}</strong> @endif</td>
                    <td>{{ $mem->market_regime ?? '—' }}</td>
                    <td class="text-end mono">{{ (int) $mem->sample_size }}</td>
                    <td class="text-end mono">{{ $mem->posterior_win_prob !== null ? number_format((float) $mem->posterior_win_prob * 100.0, 1) . '%' : '—' }}</td>
                    <td class="text-end mono {{ (float) $mem->expectancy >= 0 ? 'text-success' : 'text-danger' }}">₹{{ number_format((float) $mem->expectancy, 2) }}</td>
                    <td class="text-muted">{{ $mem->notes ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-center text-muted py-3">No permanent learning memory entries recorded yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

{{-- Before vs After Adaptation Performance & Rollback Lineage --}}
<div class="card border-0 shadow-sm rounded-3 mb-4" id="rollbackAndComparisonCard">
    <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
        <h5 class="mb-0 fw-bold">Before/After Performance &amp; Self-Correction Rollback History</h5>
        <span class="badge bg-dark-subtle text-dark-emphasis">Parent Lineage Preserved</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
            <tr>
                <th>Experiment / Version</th>
                <th>Strategy</th>
                <th>Status</th>
                <th>Baseline (Before)</th>
                <th>Candidate (After)</th>
                <th>Lineage / Rollback Reason</th>
            </tr>
            </thead>
            <tbody>
            @php
                $comparisonsList = $adv['before_after_comparisons'] ?? collect();
            @endphp
            @forelse ($comparisonsList as $comp)
                @php
                    $vres = $comp->validation_results_json ?? [];
                    $baseSnap = $vres['baseline'] ?? [];
                    $candSnap = $vres['candidate'] ?? [];
                @endphp
                <tr>
                    <td class="mono">#{{ $comp->id }} ({{ $comp->candidateModelVersion?->version ?? '—' }})</td>
                    <td>{{ $comp->strategy?->code ?? '—' }}</td>
                    <td><span class="badge {{ $comp->status === 'ROLLED_BACK' ? 'bg-dark' : ($comp->status === 'PROMOTED' ? 'bg-success' : 'bg-info text-dark') }}">{{ $comp->status }}</span></td>
                    <td class="mono">PF {{ number_format((float) ($baseSnap['profit_factor'] ?? 0), 2) }} · Exp ₹{{ number_format((float) ($baseSnap['expectancy'] ?? 0), 2) }}</td>
                    <td class="mono">PF {{ number_format((float) ($candSnap['profit_factor'] ?? 0), 2) }} · Exp ₹{{ number_format((float) ($candSnap['expectancy'] ?? 0), 2) }}</td>
                    <td class="text-muted">
                        Parent: {{ $comp->baselineModelVersion?->version ?? 'v1.0.0-base' }}
                        @if ($comp->candidateModelVersion?->rollback_reason)
                            <div class="text-danger">{{ $comp->candidateModelVersion->rollback_reason }}</div>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-center text-muted py-3">No validated before/after version comparisons or rollbacks recorded yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

{{-- Post-Trade Root-Cause Reports --}}
<div class="card border-0 shadow-sm rounded-3">
    <div class="card-header bg-white border-bottom py-3">
        <h5 class="mb-0 fw-bold">Post-Trade Root-Cause Reports ({{ $reports->count() }})</h5>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
            <tr>
                <th>Time</th>
                <th>Symbol</th>
                <th>Outcome</th>
                <th>Root Cause</th>
                <th class="text-end">Pred vs Actual</th>
                <th>Regime &amp; Findings</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($reports as $rep)
                <tr>
                    <td class="text-muted">{{ $rep->investigated_at->format('d M H:i') }}</td>
                    <td class="fw-semibold">{{ $rep->trade?->instrument?->symbol ?? '—' }}</td>
                    <td>
                        <span class="badge {{ $rep->outcome_type === 'WIN' ? 'bg-success' : ($rep->outcome_type === 'LOSS' ? 'bg-danger' : 'bg-secondary') }}">
                            {{ $rep->outcome_type }}
                        </span>
                    </td>
                    <td><code>{{ $rep->root_cause_category }}</code></td>
                    <td class="text-end mono">
                        {{ $rep->predicted_return_pct !== null ? number_format((float) $rep->predicted_return_pct, 2) . '%' : '—' }}
                        vs
                        {{ number_format((float) $rep->actual_return_pct, 2) }}%
                    </td>
                    <td>
                        <div><strong>{{ $rep->market_conditions_json['regime'] ?? '—' }}</strong></div>
                        <div class="text-muted">{{ implode(' ', $rep->findings_json['findings'] ?? []) }}</div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-center text-muted py-4">No completed trade investigations yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection

@push('scripts')
@if (!empty($predStats['calibration_bins']))
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
<script>
    (function () {
        const bins = @json($predStats['calibration_bins'] ?? []);
        const canvas = document.getElementById('predictionCalibrationChart');
        if (!canvas || !window.Chart || !bins.length) return;
        new Chart(canvas.getContext('2d'), {
            type: 'bar',
            data: {
                labels: bins.map(b => b.range),
                datasets: [
                    { label: 'Predicted Prob', data: bins.map(b => +(b.avg_predicted * 100).toFixed(1)), backgroundColor: 'rgba(37, 99, 235, 0.55)' },
                    { label: 'Observed Frequency', data: bins.map(b => +(b.empirical_rate * 100).toFixed(1)), backgroundColor: 'rgba(16, 185, 129, 0.65)' }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: { y: { beginAtZero: true, max: 100, ticks: { callback: v => v + '%' } } }
            }
        });
    })();
</script>
@endif
@endpush
