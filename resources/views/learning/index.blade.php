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
                                'REJECTED' => 'bg-danger',
                                default => 'bg-warning text-dark',
                            };
                        @endphp
                        <span class="badge {{ $expBadge }}">{{ $exp->status }}</span>
                        @php($val = $exp->validation_results_json ?? null)
                        @if (is_array($val))
                            <div class="mt-1 small mono text-muted">
                                {{ $val['instrument'] ?? '' }} ({{ $val['timeframe'] ?? '' }}):
                                Cand {{ $val['candidate']['total_trades'] ?? 0 }} tr / ₹{{ number_format((float) ($val['candidate']['final_capital'] ?? 0), 2) }}
                                (PF {{ number_format((float) ($val['candidate']['profit_factor'] ?? 0), 2) }},
                                Exp ₹{{ number_format((float) ($val['candidate']['expectancy'] ?? 0), 2) }})
                            </div>
                            @if (!empty($val['rejection_reasons']))
                                <div class="text-danger small mt-1">
                                    {{ implode(' ', $val['rejection_reasons']) }}
                                </div>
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
                                <option value="1d">1d</option>
                                <option value="15m">15m</option>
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
