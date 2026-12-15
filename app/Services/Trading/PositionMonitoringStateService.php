<?php

namespace App\Services\Trading;

use App\Models\LearningAlert;
use App\Models\Instrument;
use App\Models\MarketDataSyncRun;
use Illuminate\Support\Facades\Cache;
use App\Models\PaperPortfolio;
use App\Models\PaperPosition;
use App\Services\MarketData\ExchangeCalendarService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PositionMonitoringStateService
{
    public function __construct(
        private readonly VirtualPortfolioService $prices,
        private readonly ExchangeCalendarService $calendar,
    ) {}

    /** @return array<string, int|string> */
    private function scope(PaperPortfolio $portfolio): array
    {
        return [
            'portfolio_id' => $portfolio->id,
            'provider_code' => (string) config('trading.market_data.primary_provider', 'upstox'),
            'execution_mode' => 'PAPER',
            'data_mode' => 'LIVE_MARKET_PAPER',
        ];
    }

    public function historyAvailable(): bool
    {
        return Schema::hasTable('position_monitoring_states');
    }

    /** Recover the last transition during a rolling migration, independently of read receipts. */
    private function pendingIncident(PaperPortfolio $owner, int $instrumentId, string $provider): ?string
    {
        $last = LearningAlert::query()->where('user_id', $owner->user_id)
            ->whereIn('alert_type', ['PROVIDER_DATA_UNAVAILABLE', 'PROVIDER_DATA_RECOVERED'])
            ->where('context_json->portfolio_id', $owner->id)
            ->where('context_json->instrument_id', $instrumentId)
            ->where('context_json->provider_code', $provider)
            ->where('context_json->execution_mode', 'PAPER')
            ->where('context_json->data_mode', 'LIVE_MARKET_PAPER')
            ->latest('id')->first();

        return $last?->alert_type === 'PROVIDER_DATA_UNAVAILABLE'
            ? ($last->context_json['incident_id'] ?? null) : null;
    }

    public function warningStillRelevant(int $userId, string $incident): bool
    {
        $alert = LearningAlert::query()->where('user_id', $userId)
            ->where('dedup_key', "feed:$incident:down")->first();
        $context = $alert?->context_json ?? [];
        $owner = PaperPortfolio::query()->where('user_id', $userId)->where('is_paper_only', true)
            ->where('data_mode', 'LIVE_MARKET_PAPER')->find($context['portfolio_id'] ?? null);
        $instrumentId = (int) ($context['instrument_id'] ?? 0);
        if (! $owner || ! $owner->positions()->where('instrument_id', $instrumentId)->where('status', 'OPEN')->exists()) {
            return false;
        }

        return $this->pendingIncident($owner, $instrumentId, $this->scope($owner)['provider_code']) === $incident;
    }

    public function observe(PaperPortfolio $portfolio, PaperPosition $position): float
    {
        return DB::transaction(function () use ($portfolio, $position): float {
            // Lock the parent first, including on the first observation when no state row exists.
            $owner = PaperPortfolio::query()->lockForUpdate()->find($portfolio->id);
            if (! $owner?->is_active || ! $owner->is_paper_only || $owner->data_mode !== 'LIVE_MARKET_PAPER'
                || ! $this->calendar->isMarketOpen()
                || ! $owner->positions()->whereKey($position->id)->where('status', 'OPEN')
                    ->where('instrument_id', $position->instrument_id)->where('quantity', '>', 0)->exists()) {
                return 0.0;
            }

            $key = $this->scope($owner) + ['instrument_id' => $position->instrument_id];
            $hasHistory = $this->historyAvailable();
            $previous = $hasHistory ? DB::table('position_monitoring_states')->where($key)->lockForUpdate()->first() : null;
            $sample = $this->prices->liveQuote($position->instrument, $owner);
            $now = now()->utc();
            $failed = $sample['reason'] !== null;
            $incident = $previous === null
                ? $this->pendingIncident($owner, $position->instrument_id, $key['provider_code'])
                : $previous->incident_id;
            $wasDown = $previous === null ? $incident !== null : $previous->status === 'UNAVAILABLE';
            if ($failed && ! $wasDown) {
                $incident = (string) Str::uuid();
            }
            $values = [
                'last_checked_at' => $now,
                'incident_id' => $incident,
                'status' => $failed ? 'UNAVAILABLE' : 'HEALTHY',
                'failure_reason' => $sample['reason'],
                'consecutive_failures' => $failed ? ($previous?->consecutive_failures ?? 0) + 1 : 0,
            ];
            if (! $failed) {
                $values['last_valid_quote_at'] = $sample['quote']->exchange_timestamp->copy()->utc();
            }

            if ($failed !== $wasDown) {
                $symbol = $position->instrument->symbol;
                $feed = strtoupper($key['provider_code']);
                $context = $key + [
                    'symbol' => $symbol, 'incident_id' => $incident, 'observed_at' => $now->toIso8601String(),
                    'exchange_at' => $sample['quote']?->exchange_timestamp?->toIso8601String(),
                    'received_at' => $sample['quote']?->received_at?->toIso8601String(),
                    'reason' => $sample['reason'],
                ];
                if ($failed) {
                    $values += ['incident_id' => $incident, 'outage_started_at' => $now, 'last_warning_at' => $now];
                } else {
                    $values['recovered_at'] = $now;
                    $context['recovered_price'] = $sample['price'];
                    LearningAlert::query()->where('user_id', $owner->user_id)
                        ->where('dedup_key', "feed:$incident:down")->where('is_read', false)
                        ->update(['is_read' => true, 'read_at' => $now]);
                }

                LearningAlert::query()->create([
                    'user_id' => $owner->user_id, 'strategy_id' => $position->strategy_id,
                    'alert_type' => $failed ? 'PROVIDER_DATA_UNAVAILABLE' : 'PROVIDER_DATA_RECOVERED',
                    'severity' => $failed ? 'HIGH' : 'INFO',
                    'dedup_key' => "feed:$incident:".($failed ? 'down' : 'up'),
                    'title' => "PAPER | $symbol | $feed quotes | ".($failed ? 'Monitoring interrupted' : 'Monitoring resumed'),
                    'message' => $failed
                        ? 'Fresh authorized price unavailable ('.$sample['reason'].'). Stop-loss and target checks suspended for this position.'
                        : 'Fresh authorized price received. Paper stop-loss and target checks resumed.',
                    'context_json' => $context, 'is_read' => false,
                ]);
            }

            if ($hasHistory) {
                DB::table('position_monitoring_states')->updateOrInsert($key, $values);
            }

            return $sample['price'];
        }, 3);
    }

    /** @return list<array<string, mixed>> */
    public function quoteSnapshot(PaperPortfolio $portfolio): array
    {
        if (! $portfolio->is_paper_only || $portfolio->data_mode !== 'LIVE_MARKET_PAPER') {
            return [];
        }
        $instruments = Instrument::query()->where(fn ($q) => $q->active()->watchlist())
            ->orWhereIn('id', $portfolio->positions()->where('status', 'OPEN')->select('instrument_id'))->get();
        $rows = [];
        $samples = $this->prices->liveQuotes($instruments, $portfolio);
        foreach ($instruments as $instrument) {
            $sample = $samples[$instrument->id];
            $quote = $sample['quote'];
            $exchange = $quote?->exchange_timestamp;
            $received = $quote?->received_at;
            $age = $exchange && $received ? max($exchange->diffInSeconds(now(), false), $received->diffInSeconds(now(), false)) : null;
            $rows[$instrument->id] = [
                'symbol' => $instrument->symbol, 'reason' => $sample['reason'],
                'price' => $sample['price'] > 0 ? $sample['price'] : null,
                'exchange' => $exchange?->toIso8601String(), 'received' => $received?->toIso8601String(),
                'age' => $age === null ? null : (int) ceil($age),
            ];
        }

        return $rows;
    }

    public function snapshot(PaperPortfolio $portfolio, ?array $quotes = null): array
    {
        if (! $portfolio->is_paper_only || $portfolio->data_mode !== 'LIVE_MARKET_PAPER') {
            return [];
        }

        $scope = $this->scope($portfolio);
        $hasHistory = $this->historyAvailable();
        $states = $hasHistory
            ? DB::table('position_monitoring_states')->where($scope)->get()->keyBy('instrument_id')
            : collect();
        $quotes ??= $this->quoteSnapshot($portfolio);
        $job = Cache::get('paper-monitor:last:'.$portfolio->id);
        $sync = MarketDataSyncRun::query()->where('provider_code', $scope['provider_code'])
            ->where('sync_type', 'QUOTES')->where('status', 'OK')->latest('id')->first();
        $open = $this->calendar->isMarketOpen();
        $rows = [];
        foreach ($portfolio->positions()->with('instrument')->where('status', 'OPEN')->get() as $position) {
            $state = $states->get($position->instrument_id);
            $sample = $quotes[$position->instrument_id] ?? ['reason' => 'MISSING_QUOTE'];
            $valid = $state?->last_valid_quote_at ? Carbon::parse($state->last_valid_quote_at, 'UTC') : null;
            $checked = $state ? Carbon::parse($state->last_checked_at, 'UTC') : null;
            $sampleExchange = ! empty($sample['exchange']) ? Carbon::parse((string) $sample['exchange'], 'UTC') : null;
            $sampleReceived = ! empty($sample['received']) ? Carbon::parse((string) $sample['received'], 'UTC') : null;
            $jobFailed = ($job['status'] ?? null) === 'FAILED';
            $jobFinished = ! empty($job['finished']) ? Carbon::parse((string) $job['finished'], 'UTC') : null;
            $jobStaleRunning = ($job['status'] ?? null) === 'RUNNING'
                && ! empty($job['started'])
                && Carbon::parse((string) $job['started'], 'UTC')->lt(now()->subSeconds(90));
            $jobOutOfOrder = is_array($job) && ! $jobFailed && (
                ($job['status'] ?? null) !== 'COMPLETED'
                || ($jobFinished !== null && $checked !== null && $checked->gt($jobFinished->copy()->addSecond()))
            );
            $status = match (true) {
                ! $open => 'MARKET CLOSED',
                $jobFailed || $jobStaleRunning => 'MONITORING_INTERRUPTED',
                $sample['reason'] === 'DELAYED' => 'DELAYED',
                $sample['reason'] !== null => 'UNAVAILABLE',
                ! $hasHistory => 'HISTORY UNAVAILABLE',
                ! $checked || $checked->lt(now()->subMinutes(2)) => 'MONITORING_INTERRUPTED',
                $state->status !== 'HEALTHY'
                    || ! $valid
                    || ! $sampleExchange
                    || ! $valid->equalTo($sampleExchange)
                    || ($sampleReceived !== null && $checked->lt($sampleReceived)) => 'AWAITING CHECK',
                $jobOutOfOrder => 'MONITORING_INTERRUPTED',
                default => 'HEALTHY',
            };
            $rows[] = [
                'symbol' => $position->instrument->symbol,
                'provider' => strtoupper($scope['provider_code']),
                'status' => $status,
                'last_valid' => $state?->last_valid_quote_at ? Carbon::parse($state->last_valid_quote_at, 'UTC')->toIso8601String() : null,
                'portfolio_id' => $portfolio->id, 'position_id' => $position->id,
                'quantity' => $position->quantity, 'entry' => $position->average_entry_price,
                'age' => $sample['age'] ?? null, 'exchange' => $sample['exchange'] ?? null,
                'received' => $sample['received'] ?? null, 'job' => $job,
                'last_sync' => $sync?->finished_at?->toIso8601String(),
                'failures' => $state?->consecutive_failures ?? null,
                'reason' => $sample['reason'] ?? ($status === 'HEALTHY' ? null : $status),
                'incident' => $state?->status === 'UNAVAILABLE' ? $state->incident_id : null,
                'sl_eligible' => $status === 'HEALTHY' && $position->stop_loss_price > 0,
                'target_eligible' => $status === 'HEALTHY' && $position->target_price > 0,
                'checked' => $checked?->toIso8601String(),
                'outage' => $state?->status === 'UNAVAILABLE' && $state->outage_started_at ? Carbon::parse($state->outage_started_at, 'UTC')->toIso8601String() : null,
                'recovered' => $state?->recovered_at ? Carbon::parse($state->recovered_at, 'UTC')->toIso8601String() : null,
            ];
        }

        return $rows;
    }
}
