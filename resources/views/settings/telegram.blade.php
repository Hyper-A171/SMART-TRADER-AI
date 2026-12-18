@extends('layouts.app')

@section('title', 'Telegram Bot Settings')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <div>
        <h3 class="mb-0 fw-bold">Telegram Alerts &amp; Paper Operations</h3>
        <div class="text-muted small">
            Phase 3 Paper-Only Notifications &bull; Read-Only Status Commands &bull; Real trading permanently disabled
        </div>
    </div>
    <span class="badge {{ $enabled ? 'bg-success' : 'bg-secondary' }} px-3 py-2">
        Bot Integration: {{ $enabled ? 'ENABLED' : 'STANDBY (OFF)' }}
    </span>
</div>

@if (! ($tablesReady ?? true))
    <div class="alert alert-danger shadow-sm mb-4">
        <strong>Telegram Schema Pending:</strong> Phase 3 migration <code>2026_01_07_900001_phase_p3_telegram_integration</code> has not been applied to the active database yet.
    </div>
@endif

@if (session('telegram_plain_token'))
    <div class="alert alert-warning border-warning shadow-sm mb-4">
        <div class="fw-bold mb-1">Single-Use Verification Token (Shown Once)</div>
        <div class="small mb-2">
            Open your Telegram bot{{ $botUsername !== '' ? ' (@'.ltrim($botUsername, '@').')' : '' }} and send:
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <code class="d-block p-2 bg-dark text-white rounded small flex-grow-1 text-break" id="telegramLinkCommand">/start {{ session('telegram_plain_token') }}</code>
            <button type="button" class="btn btn-sm btn-outline-dark" data-copy-target="#telegramLinkCommand">Copy</button>
        </div>
        <div class="text-muted small mt-2">
            Valid for {{ $tokenTtlMinutes }} minutes. Single-use only. Your Telegram username alone is never trusted for authentication.
        </div>
    </div>
@endif

<div class="row g-3">
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-header bg-white border-bottom py-3">
                <h5 class="mb-0 fw-bold">1. Secure Account Linking</h5>
            </div>
            <div class="card-body">
                <div class="mb-3 small">
                    <div>Status:
                        <strong class="{{ $link?->isVerified() ? 'text-success' : 'text-secondary' }}">
                            {{ $link?->isVerified() ? 'VERIFIED & LINKED' : 'NOT LINKED' }}
                        </strong>
                    </div>
                    <div>Linked Chat ID: <code class="mono">{{ $link?->maskedChatId() ?? 'Not linked' }}</code></div>
                    <div>Verified At: <span>{{ $link?->verified_at?->timezone('Asia/Kolkata')->format('d M Y, H:i:s \I\S\T') ?? '—' }}</span></div>
                    <div>Last Bot Interaction: <span>{{ $link?->last_interaction_at?->timezone('Asia/Kolkata')->format('d M Y, H:i:s \I\S\T') ?? '—' }}</span></div>
                </div>

                <div class="d-flex flex-wrap gap-2">
                    <form method="POST" action="{{ route('settings.telegram.token') }}">
                        @csrf
                        <button type="submit" class="btn btn-primary btn-sm fw-semibold">
                            Generate Single-Use Link Token
                        </button>
                    </form>

                    @if ($link?->isVerified())
                        @if ($enabled)
                            <form method="POST" action="{{ route('settings.telegram.test') }}">
                                @csrf
                                <button class="btn btn-outline-primary btn-sm" type="submit">Send Test Notification</button>
                            </form>
                        @endif
                        <form method="POST" action="{{ route('settings.telegram.unlink') }}">
                            @csrf
                            <button type="submit" class="btn btn-outline-danger btn-sm">
                                Unlink Telegram
                            </button>
                        </form>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-header bg-white border-bottom py-3">
                <h5 class="mb-0 fw-bold">2. Notification Preferences</h5>
            </div>
            <div class="card-body">
                <form method="POST" action="{{ route('settings.telegram.preferences') }}">
                    @csrf
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" name="notify_executions" value="1" id="prefExec"
                               @checked($link?->notify_executions ?? true)>
                        <label class="form-check-label" for="prefExec">Paper Order Fills &amp; Trade Closures (P&amp;L / Charges)</label>
                    </div>
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" name="notify_learning_alerts" value="1" id="prefLearn"
                               @checked($link?->notify_learning_alerts ?? true)>
                        <label class="form-check-label" for="prefLearn">Self-Learning Insights, Hypotheses &amp; Validation Alerts</label>
                    </div>
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" name="notify_system_alerts" value="1" id="prefSys"
                               @checked($link?->notify_system_alerts ?? true)>
                        <label class="form-check-label" for="prefSys">Critical Risk, Emergency Stop &amp; Provider Outage Alerts</label>
                    </div>
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" name="notify_daily_summary" value="1" id="prefDaily"
                               @checked($link?->notify_daily_summary ?? false)>
                        <label class="form-check-label" for="prefDaily">Post-Close Daily Summary (Opt-in)</label>
                    </div>
                    <button type="submit" class="btn btn-dark btn-sm fw-semibold">Save Preferences</button>
                </form>
            </div>
        </div>
    </div>
</div>

@if (isset($webhookReadiness))
    <div class="card border-0 shadow-sm rounded-3 mt-3">
        <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
            <div>
                <h5 class="mb-0 fw-bold">Webhook Auto-Registration Readiness</h5>
                <div class="text-muted small">
                    Hourly Auto-Sync: <strong>{{ ($autoRegisterEnabled ?? false) ? 'ENABLED' : 'OFF (Manual)' }}</strong>
                </div>
            </div>
            <span class="badge bg-{{ $webhookReadiness['ready'] ? 'success' : 'warning text-dark' }}">
                {{ $webhookReadiness['ready'] ? 'READY' : 'BLOCKED' }}
            </span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th>Gate</th>
                        <th>Status</th>
                        <th>Detail</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($webhookReadiness['checks'] as $gateKey => $gate)
                        <tr>
                            <td><code>{{ $gateKey }}</code></td>
                            <td><span class="badge bg-{{ $gate['ok'] ? 'success' : 'danger' }}">{{ $gate['status'] }}</span></td>
                            <td>{{ $gate['detail'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if (Auth::user()?->isAdmin())
            <div class="card-footer bg-white border-top py-2">
                <form method="POST" action="{{ route('settings.telegram.webhook-sync') }}" class="row g-2 align-items-center">
                    @csrf
                    <div class="col-md-8">
                        <input type="url" name="webhook_url" class="form-control form-control-sm"
                               placeholder="Optional HTTPS URL override (auto-uses APP_URL in opted-in production)">
                    </div>
                    <div class="col-md-4 text-md-end">
                        <button type="submit" class="btn btn-outline-primary btn-sm fw-semibold">
                            Verify &amp; Sync Webhook Now
                        </button>
                    </div>
                </form>
            </div>
        @endif
    </div>
@endif

@php
    $failedLogsCount = $logs->where('status', 'FAILED')->count();
@endphp

@if ($failedLogsCount > 0)
    <div class="alert alert-danger shadow-sm mt-3 mb-0">
        <strong>Telegram Delivery Failure Detected:</strong>
        {{ $failedLogsCount }} recent notification(s) failed to deliver. Inspect the error detail column below to check chat permissions, bot block state, or network status.
    </div>
@endif

<div class="card border-0 shadow-sm rounded-3 mt-3">
    <div class="card-header bg-white border-bottom py-3">
        <h5 class="mb-0 fw-bold">Recent Telegram Notification Delivery Audit</h5>
        @if ($lastCommand)
            <div class="small mt-2">
                Last command · {{ $lastCommand->received_at?->timezone('Asia/Kolkata')->format('d M H:i:s') }} IST
                · {{ $lastCommand->processing_status }}
                @if (in_array($lastCommand->processing_status, ['FAILED', 'RETRYING'], true))
                    · Reply unconfirmed. Check the bot connection and worker.
                @endif
            </div>
        @endif
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 small">
            <thead class="table-light">
                <tr>
                    <th>Time (IST)</th>
                    <th>Event</th>
                    <th>Status</th>
                    <th>Attempts</th>
                    <th>HTTP</th>
                    <th>Preview / Error</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($logs as $log)
                    <tr>
                        <td class="mono">{{ $log->created_at?->timezone('Asia/Kolkata')->format('d M, H:i:s') }}</td>
                        <td><code>{{ $log->event_type }}</code></td>
                        <td><span class="badge bg-{{ $log->status === 'SENT' ? 'success' : ($log->status === 'FAILED' ? 'danger' : 'secondary') }}">{{ $log->status }}</span></td>
                        <td>{{ $log->attempts }}</td>
                        <td>{{ $log->http_status ?? '—' }}</td>
                        <td>
                            {{ \Illuminate\Support\Str::limit($log->message_preview, 90) }}
                            @if ($log->error_message)
                                <div class="text-danger small mt-1">{{ \Illuminate\Support\Str::limit($log->error_message, 120) }}</div>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="text-muted text-center py-3">No Telegram notifications recorded yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
