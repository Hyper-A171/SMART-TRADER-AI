<?php

namespace App\Services\MarketData;

use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\MarketDataProviderConnection;
use App\Models\MarketDataSyncRun;
use App\Models\MarketQuote;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class MarketDataIngestionService
{
    public function __construct(
        private readonly MarketDataProviderManager $providerManager,
        private readonly MarketDataValidationService $validationService,
        private readonly ExchangeCalendarService $calendar,
    ) {}

    /**
     * Synchronize NSE EQ instrument master mappings without destroying existing demo histories.
     * Maps known symbols first and preserves watchlist approval controls.
     */
    public function syncInstrumentMaster(
        MarketDataProviderConnection $connection,
        ?User $actor = null,
        bool $seedWatchlistOnly = true,
    ): MarketDataSyncRun {
        $started = microtime(true);
        $startedAt = Carbon::now();
        $lock = Cache::lock('trading:lock:sync_instruments:'.$connection->provider_code, 120);

        if (! $lock->get()) {
            return MarketDataSyncRun::query()->create([
                'provider_code' => $connection->provider_code,
                'sync_type' => 'INSTRUMENTS',
                'status' => 'SKIPPED',
                'records_fetched' => 0,
                'records_upserted' => 0,
                'records_rejected' => 0,
                'duration_ms' => (int) round((microtime(true) - $started) * 1000.0),
                'error_message' => 'Instrument master sync lock already active; concurrent duplicate sync skipped.',
                'triggered_by' => $actor?->id,
                'started_at' => $startedAt,
                'finished_at' => Carbon::now(),
            ]);
        }

        try {
            $provider = $this->providerManager->provider($connection->provider_code);
            $res = $provider->getInstrumentMaster($connection, 'NSE');

            if (! $res['ok']) {
                $connection->increment('api_error_count');
                $connection->last_error = $res['error'];
                $connection->save();

                return MarketDataSyncRun::query()->create([
                    'provider_code' => $connection->provider_code,
                    'sync_type' => 'INSTRUMENTS',
                    'status' => 'FAILED',
                    'records_fetched' => 0,
                    'records_upserted' => 0,
                    'records_rejected' => 0,
                    'duration_ms' => (int) round((microtime(true) - $started) * 1000.0),
                    'error_message' => $res['error'],
                    'triggered_by' => $actor?->id,
                    'started_at' => $startedAt,
                    'finished_at' => Carbon::now(),
                ]);
            }

            $deduped = [];
            foreach ($res['instruments'] as $item) {
                $sym = strtoupper((string) ($item['symbol'] ?? ''));
                if ($sym === '') {
                    continue;
                }
                $deduped[$sym] = $item;
            }
            unset($res['instruments']);

            $fetched = count($deduped);
            $upserted = 0;
            $now = Carbon::now();
            $batchSize = max(50, (int) config('trading.market_data.sync_batch_size', 250));
            $existingBySymbol = Instrument::query()
                ->where('exchange', 'NSE')
                ->get()
                ->keyBy(fn (Instrument $i): string => strtoupper($i->symbol));

            foreach (array_chunk(array_values($deduped), $batchSize) as $chunk) {
                DB::transaction(function () use ($chunk, $connection, $seedWatchlistOnly, $existingBySymbol, $now, &$upserted): void {
                    foreach ($chunk as $item) {
                        $symbol = strtoupper((string) $item['symbol']);
                        $existing = $existingBySymbol->get($symbol);

                        if ($seedWatchlistOnly && $existing === null) {
                            continue;
                        }

                        $tick = (float) ($item['tick_size'] ?? 0);
                        if (! in_array($tick, Instrument::EQUITY_TICKS, true)) {
                            continue;
                        }
                        $history = $existing?->tick_history ?? [];
                        if ($connection->provider_code === 'upstox' && (! $history || (float) end($history) !== $tick)) {
                            $history[$now->copy()->setTimezone('Asia/Kolkata')->format('Y-m-d H:i:s')] = $tick;
                        }
                        if ($existing !== null) {
                            $existing->update([
                                'provider_code' => $connection->provider_code,
                                'provider_instrument_id' => $item['provider_instrument_id'],
                                'isin' => $item['isin'] ?: $existing->isin,
                                'instrument_type' => $item['instrument_type'] ?? 'EQ',
                                'tick_size' => $tick,
                                'tick_history' => $history,
                                'lot_size' => $item['lot_size'] ?? $existing->lot_size,
                                'is_demo_data' => $connection->provider_code === 'demo',
                                'data_source' => $connection->provider_code,
                                'last_synced_at' => $now,
                            ]);
                            $upserted++;
                        } else {
                            $created = Instrument::query()->create([
                                'symbol' => $symbol,
                                'exchange' => 'NSE',
                                'provider_code' => $connection->provider_code,
                                'provider_instrument_id' => $item['provider_instrument_id'],
                                'name' => $item['name'],
                                'isin' => $item['isin'],
                                'series' => 'EQ',
                                'instrument_type' => $item['instrument_type'] ?? 'EQ',
                                'lot_size' => max(1, (int) ($item['lot_size'] ?? 1)),
                                'tick_size' => $tick,
                                'tick_history' => $history,
                                'is_watchlist' => false,
                                'is_active' => true,
                                'is_demo_data' => false,
                                'data_source' => $connection->provider_code,
                                'last_synced_at' => $now,
                            ]);
                            $existingBySymbol->put($symbol, $created);
                            $upserted++;
                        }
                    }
                });
            }

            $connection->last_synced_at = $now;
            $connection->save();

            return MarketDataSyncRun::query()->create([
                'provider_code' => $connection->provider_code,
                'sync_type' => 'INSTRUMENTS',
                'status' => 'OK',
                'records_fetched' => $fetched,
                'records_upserted' => $upserted,
                'records_rejected' => 0,
                'duration_ms' => (int) round((microtime(true) - $started) * 1000.0),
                'summary_json' => [
                    'mapped_existing_only' => $seedWatchlistOnly,
                    'batch_size' => $batchSize,
                    'peak_memory_bytes' => memory_get_peak_usage(false),
                ],
                'triggered_by' => $actor?->id,
                'started_at' => $startedAt,
                'finished_at' => Carbon::now(),
            ]);
        } finally {
            $lock->release();
        }
    }

    /**
     * Ingest genuine OHLCV historical candles idempotently using source-aware unique constraints
     * so genuine bars never overwrite synthetic demo bars (and vice versa).
     */
    public function syncHistoricalCandles(
        MarketDataProviderConnection $connection,
        Instrument $instrument,
        string $timeframe,
        Carbon $from,
        Carbon $to,
        ?User $actor = null,
    ): MarketDataSyncRun {
        $started = microtime(true);
        $startedAt = Carbon::now();

        if (! $instrument->provider_instrument_id) {
            $msg = sprintf('Instrument %s has no provider instrument mapping.', $instrument->symbol);
            $this->validationService->recordQualityIssue($connection->provider_code, $instrument, $timeframe, 'SYMBOL_MAPPING_MISSING', $msg);

            return MarketDataSyncRun::query()->create([
                'provider_code' => $connection->provider_code,
                'sync_type' => 'HISTORICAL',
                'status' => 'FAILED',
                'timeframe' => $timeframe,
                'records_fetched' => 0,
                'records_upserted' => 0,
                'records_rejected' => 0,
                'duration_ms' => (int) round((microtime(true) - $started) * 1000.0),
                'error_message' => $msg,
                'triggered_by' => $actor?->id,
                'started_at' => $startedAt,
                'finished_at' => Carbon::now(),
            ]);
        }

        $lock = Cache::lock(sprintf('market-data:candles:%d:%s', $instrument->id, $timeframe), 120);
        if (! $lock->get()) {
            return MarketDataSyncRun::query()->create([
                'provider_code' => $connection->provider_code,
                'sync_type' => 'HISTORICAL',
                'status' => 'SKIPPED',
                'timeframe' => $timeframe,
                'records_fetched' => 0,
                'records_upserted' => 0,
                'records_rejected' => 0,
                'duration_ms' => (int) round((microtime(true) - $started) * 1000.0),
                'error_message' => 'Skipped because an active historical sync already holds the lock for this instrument and timeframe.',
                'triggered_by' => $actor?->id,
                'started_at' => $startedAt,
                'finished_at' => Carbon::now(),
            ]);
        }

        try {
            $provider = $this->providerManager->provider($connection->provider_code);
            $res = $provider->getHistoricalCandles($connection, $instrument->provider_instrument_id, $timeframe, $from, $to);

            if (! $res['ok']) {
                $connection->increment('api_error_count');
                if ($res['rejection_code'] === 'TOKEN_EXPIRED') {
                    $connection->connection_status = 'TOKEN_EXPIRED';
                } elseif ($res['rejection_code'] === 'RATE_LIMIT_EXCEEDED') {
                    $cooldownSec = (int) ($res['rate_limit']['reset_after_seconds'] ?? 60);
                    $connection->cooldown_until = Carbon::now()->addSeconds(max(10, $cooldownSec));
                    $connection->rate_limit_remaining = $res['rate_limit']['remaining'] ?? 0;
                    $connection->rate_limit_reset_at = $connection->cooldown_until;
                }
                $connection->last_error = $res['error'];
                $connection->save();

                $this->validationService->recordQualityIssue(
                    $connection->provider_code,
                    $instrument,
                    $timeframe,
                    $res['rejection_code'] ?: 'PROVIDER_DISCONNECTED',
                    (string) $res['error']
                );

                return MarketDataSyncRun::query()->create([
                    'provider_code' => $connection->provider_code,
                    'sync_type' => 'HISTORICAL',
                    'status' => $res['rejection_code'] === 'RATE_LIMIT_EXCEEDED' ? 'RATE_LIMITED' : 'FAILED',
                    'timeframe' => $timeframe,
                    'records_fetched' => 0,
                    'records_upserted' => 0,
                    'records_rejected' => 0,
                    'duration_ms' => (int) round((microtime(true) - $started) * 1000.0),
                    'error_message' => $res['error'],
                    'triggered_by' => $actor?->id,
                    'started_at' => $startedAt,
                    'finished_at' => Carbon::now(),
                ]);
            }

            if (isset($res['rate_limit']) && is_array($res['rate_limit'])) {
                if (isset($res['rate_limit']['remaining'])) {
                    $connection->rate_limit_remaining = (int) $res['rate_limit']['remaining'];
                }
                if (isset($res['rate_limit']['reset_after_seconds'])) {
                    $connection->rate_limit_reset_at = Carbon::now()->addSeconds((int) $res['rate_limit']['reset_after_seconds']);
                }
            }

            $fetched = count($res['candles']);
            $validated = $this->validationService->validateCandles($connection->provider_code, $instrument, $timeframe, $res['candles']);
            $now = Carbon::now();
            $isDemo = $connection->provider_code === 'demo';
            $gapsDetected = $this->detectTimestampGaps($validated['valid'], $timeframe, $from, $to);

            $rows = array_map(fn (array $bar): array => [
                'instrument_id' => $instrument->id,
                'timeframe' => $timeframe,
                'candle_time' => $bar['candle_time'],
                'candle_end_time' => $bar['candle_end_time'],
                'open' => $bar['open'],
                'high' => $bar['high'],
                'low' => $bar['low'],
                'close' => $bar['close'],
                'volume' => $bar['volume'],
                'source' => $connection->provider_code,
                'provider' => $connection->provider_code,
                'is_demo' => $isDemo,
                'is_completed' => $bar['is_completed'],
                'is_adjusted' => $bar['is_adjusted'],
                'adjustment_factor' => $bar['adjustment_factor'],
                'quality_status' => 'VALID',
                'ingested_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ], $validated['valid']);

            if ($rows !== []) {
                foreach (array_chunk($rows, 250) as $chunk) {
                    MarketCandle::query()->upsert(
                        $chunk,
                        ['instrument_id', 'timeframe', 'candle_time', 'is_demo', 'source'],
                        ['candle_end_time', 'open', 'high', 'low', 'close', 'volume', 'provider', 'is_completed', 'is_adjusted', 'adjustment_factor', 'quality_status', 'ingested_at', 'updated_at']
                    );
                }

                $latestBar = end($rows);
                $latestBarUtc = Carbon::parse($latestBar['candle_time'], 'Asia/Kolkata')->utc();
                $connection->last_synced_at = $now;
                $connection->last_completed_candle_at = $latestBarUtc;
                $connection->last_error = null;
                $connection->save();

                if (! $isDemo) {
                    $instrument->update([
                        'is_demo_data' => false,
                        'last_price' => $latestBar['close'],
                        'data_source' => $connection->provider_code,
                        'price_updated_at' => $latestBarUtc,
                    ]);
                }
            }

            return MarketDataSyncRun::query()->create([
                'provider_code' => $connection->provider_code,
                'sync_type' => 'HISTORICAL',
                'status' => $validated['rejected'] > 0 ? 'PARTIAL' : 'OK',
                'timeframe' => $timeframe,
                'records_fetched' => $fetched,
                'records_upserted' => count($rows),
                'records_rejected' => $validated['rejected'],
                'duration_ms' => (int) round((microtime(true) - $started) * 1000.0),
                'summary_json' => [
                    'instrument' => $instrument->symbol,
                    'gaps_detected' => $gapsDetected,
                    'forming_skipped' => $validated['forming_skipped'] ?? 0,
                ],
                'triggered_by' => $actor?->id,
                'started_at' => $startedAt,
                'finished_at' => Carbon::now(),
            ]);
        } finally {
            $lock->release();
        }
    }

    /**
     * Aggregate lower-timeframe (e.g. 1m) completed OHLCV candles into higher timeframes (5m, 15m, 1h)
     * aligned cleanly to the NSE 09:15 IST session open.
     *
     * @param  array<int, array<string, mixed>>  $bars
     * @return array<int, array<string, mixed>>
     */
    public function aggregateBars(array $bars, string $targetTimeframe): array
    {
        $bucketMinutes = match ($targetTimeframe) {
            '5m' => 5,
            '15m' => 15,
            '1h' => 60,
            default => throw new InvalidArgumentException('Aggregation supports 5m, 15m, or 1h target timeframes.'),
        };

        $tz = 'Asia/Kolkata';
        $buckets = [];

        foreach ($bars as $bar) {
            $dt = Carbon::parse((string) $bar['candle_time'], $tz);
            $sessionOpen = $dt->copy()->setTime(9, 15, 0);
            $minsSinceOpen = max(0, (int) $sessionOpen->diffInMinutes($dt, false));
            $bucketIndex = intdiv($minsSinceOpen, $bucketMinutes);
            $bucketOpen = $sessionOpen->copy()->addMinutes($bucketIndex * $bucketMinutes);
            $bucketEnd = $bucketOpen->copy()->addMinutes($bucketMinutes);
            $key = $bucketOpen->format('Y-m-d H:i:s');

            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'candle_time' => $key,
                    'candle_end_time' => $bucketEnd->format('Y-m-d H:i:s'),
                    'open' => (float) $bar['open'],
                    'high' => (float) $bar['high'],
                    'low' => (float) $bar['low'],
                    'close' => (float) $bar['close'],
                    'volume' => (int) ($bar['volume'] ?? 0),
                    'is_completed' => $bucketEnd->lessThanOrEqualTo(Carbon::now($tz)),
                    'is_adjusted' => (bool) ($bar['is_adjusted'] ?? false),
                    'adjustment_factor' => $bar['adjustment_factor'] ?? null,
                ];
            } else {
                $buckets[$key]['high'] = max($buckets[$key]['high'], (float) $bar['high']);
                $buckets[$key]['low'] = min($buckets[$key]['low'], (float) $bar['low']);
                $buckets[$key]['close'] = (float) $bar['close'];
                $buckets[$key]['volume'] += (int) ($bar['volume'] ?? 0);
            }
        }

        return array_values($buckets);
    }

    /**
     * Fetch and persist latest authorized market quotes for mapped instruments.
     *
     * @param  iterable<int, Instrument>  $instruments
     */
    public function syncMarketQuotes(
        MarketDataProviderConnection $connection,
        iterable $instruments,
        ?User $actor = null,
    ): MarketDataSyncRun {
        $started = microtime(true);
        $startedAt = Carbon::now();
        $mapped = [];

        foreach ($instruments as $inst) {
            if ($inst->provider_instrument_id) {
                $mapped[$inst->provider_instrument_id] = $inst;
            }
        }

        if ($mapped === []) {
            return MarketDataSyncRun::query()->create([
                'provider_code' => $connection->provider_code,
                'sync_type' => 'QUOTES',
                'status' => 'FAILED',
                'duration_ms' => (int) round((microtime(true) - $started) * 1000.0),
                'error_message' => 'No watchlist instruments have provider mappings.',
                'triggered_by' => $actor?->id,
                'started_at' => $startedAt,
                'finished_at' => Carbon::now(),
            ]);
        }

        $lock = Cache::lock('market-data:quotes:'.$connection->provider_code, 60);
        if (! $lock->get()) {
            return MarketDataSyncRun::query()->create([
                'provider_code' => $connection->provider_code,
                'sync_type' => 'QUOTES',
                'status' => 'SKIPPED',
                'duration_ms' => (int) round((microtime(true) - $started) * 1000.0),
                'error_message' => 'Skipped because an active quote sync already holds the lock.',
                'triggered_by' => $actor?->id,
                'started_at' => $startedAt,
                'finished_at' => Carbon::now(),
            ]);
        }

        try {
            $provider = $this->providerManager->provider($connection->provider_code);
            $res = $provider->getMarketQuotes($connection, array_keys($mapped));

            if (! $res['ok']) {
                $connection->increment('api_error_count');
                $connection->last_error = $res['error'];
                if ($res['rejection_code'] === 'TOKEN_EXPIRED') {
                    $connection->connection_status = 'TOKEN_EXPIRED';
                } elseif ($res['rejection_code'] === 'RATE_LIMIT_EXCEEDED') {
                    $cooldownSec = (int) ($res['rate_limit']['reset_after_seconds'] ?? 60);
                    $connection->cooldown_until = Carbon::now()->addSeconds(max(10, $cooldownSec));
                    $connection->rate_limit_remaining = $res['rate_limit']['remaining'] ?? 0;
                    $connection->rate_limit_reset_at = $connection->cooldown_until;
                }
                $connection->save();

                return MarketDataSyncRun::query()->create([
                    'provider_code' => $connection->provider_code,
                    'sync_type' => 'QUOTES',
                    'status' => $res['rejection_code'] === 'RATE_LIMIT_EXCEEDED' ? 'RATE_LIMITED' : 'FAILED',
                    'duration_ms' => (int) round((microtime(true) - $started) * 1000.0),
                    'error_message' => $res['error'],
                    'triggered_by' => $actor?->id,
                    'started_at' => $startedAt,
                    'finished_at' => Carbon::now(),
                ]);
            }

            $now = Carbon::now();
            $upserted = 0;
            $rejected = 0;
            $isDemo = $connection->provider_code === 'demo';

            $incomplete = [];
            $missing = array_diff_key($mapped, $res['quotes']);
            foreach ($missing as $instrument) {
                $this->validationService->recordQualityIssue(
                    $connection->provider_code, $instrument, null, 'MISSING_QUOTE',
                    'Mapped instrument absent from quote response.'
                );
            }
            $rejected += count($missing);

            foreach ($res['quotes'] as $pid => $quote) {
                $inst = $mapped[$pid] ?? null;
                if ($inst === null) {
                    continue;
                }

                $check = $this->validationService->validateQuote($connection->provider_code, $inst, $quote);
                if (! $check['ok']) {
                    $rejected++;

                    continue;
                }

                $absent = array_values(array_filter(['open_price', 'high_price', 'low_price', 'close_price', 'volume'],
                    static fn (string $field): bool => ! isset($quote[$field])));
                if ($absent !== []) {
                    $incomplete[$inst->symbol] = $absent;
                }

                $exchTs = Carbon::parse((string) $quote['exchange_timestamp'], 'Asia/Kolkata')->utc();
                $provTs = ! empty($quote['provider_timestamp']) ? Carbon::parse((string) $quote['provider_timestamp'], 'Asia/Kolkata')->utc() : null;
                $received = isset($quote['response_received_at'])
                    ? Carbon::parse($quote['response_received_at'])->utc() : $now;
                if ($received->gt($now)) {
                    $rejected++;
                    continue;
                }

                MarketQuote::query()->updateOrCreate(
                    [
                        'instrument_id' => $inst->id,
                        'provider_code' => $connection->provider_code,
                    ],
                    [
                        'data_source' => $connection->provider_code,
                        'last_price' => round((float) $quote['last_price'], 4),
                        'open_price' => $quote['open_price'],
                        'high_price' => $quote['high_price'],
                        'low_price' => $quote['low_price'],
                        'close_price' => $quote['close_price'],
                        'volume' => (int) ($quote['volume'] ?? 0),
                        'bid_price' => $quote['bid_price'],
                        'ask_price' => $quote['ask_price'],
                        'bid_qty' => $quote['bid_qty'],
                        'ask_qty' => $quote['ask_qty'],
                        'market_status' => (string) ($quote['market_status'] ?? 'OPEN'),
                        'freshness_status' => $check['freshness_status'],
                        'exchange_timestamp' => $exchTs,
                        'provider_timestamp' => $provTs,
                        'received_at' => $received,
                        'is_demo' => $isDemo,
                    ]
                );
                $upserted++;
            }

            $latency = (int) round((microtime(true) - $started) * 1000.0);
            if ($upserted > 0) {
                $connection->last_quote_at = $now;
            }
            $connection->last_latency_ms = $latency;
            $connection->last_error = $rejected > 0
                ? sprintf('Quotes requested: %d, missing: %d, invalid: %d.', count($mapped), count($missing), $rejected - count($missing))
                : null;
            $connection->save();

            return MarketDataSyncRun::query()->create([
                'provider_code' => $connection->provider_code,
                'sync_type' => 'QUOTES',
                'error_message' => $connection->last_error,
                'summary_json' => [
                    'requested' => count($mapped),
                    'missing' => array_values(array_map(fn (Instrument $inst): string => $inst->symbol, $missing)),
                    'invalid' => $rejected - count($missing),
                    'missing_optional_fields' => $incomplete,
                ],
                'status' => $upserted === 0 ? 'FAILED' : ($rejected > 0 ? 'PARTIAL' : 'OK'),
                'records_fetched' => count($res['quotes']),
                'records_upserted' => $upserted,
                'records_rejected' => $rejected,
                'duration_ms' => $latency,
                'triggered_by' => $actor?->id,
                'started_at' => $startedAt,
                'finished_at' => Carbon::now(),
            ]);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $validBars
     */
    private function detectTimestampGaps(array $validBars, string $timeframe, Carbon $from, Carbon $to): int
    {
        if (in_array($timeframe, ['15m', '1d'], true)) {
            $start = $this->calendar->nowIst($from);
            $end = $this->calendar->nowIst($to)->min($this->calendar->nowIst());
            $seen = [];
            foreach ($validBars as $bar) {
                $seen[substr($bar['candle_time'], 0, $timeframe === '1d' ? 10 : 16)] = true;
            }

            $missing = 0;
            for ($day = $start->copy()->startOfDay(); $day->lte($end); $day->addDay()) {
                if (! $this->calendar->isTradingDay($day)) {
                    continue;
                }
                if ($timeframe === '1d') {
                    $asOf = $day->copy()->endOfDay()->min($end);
                    if ($this->calendar->isDailySessionCompleted($asOf) && ! isset($seen[$day->toDateString()])) {
                        $missing++;
                    }

                    continue;
                }

                $session = $this->calendar->sessionDetails($day);
                $slot = $day->copy()->setTimeFromTimeString($session['open_time']);
                $stop = $day->copy()->setTimeFromTimeString($session['close_time'])->min($end);
                for (; $slot->copy()->addMinutes(15)->lte($stop); $slot->addMinutes(15)) {
                    if ($slot->gte($start) && ! isset($seen[$slot->format('Y-m-d H:i')])) {
                        $missing++;
                    }
                }
            }

            return $missing;
        }

        if (count($validBars) < 2) {
            return 0;
        }

        $expectedMinutes = match ($timeframe) {
            '1m' => 1,
            '5m' => 5,
            '15m' => 15,
            '1h' => 60,
            default => null,
        };

        if ($expectedMinutes === null) {
            return 0;
        }

        $gaps = 0;
        for ($i = 1; $i < count($validBars); $i++) {
            $prev = Carbon::parse($validBars[$i - 1]['candle_time'], 'Asia/Kolkata');
            $curr = Carbon::parse($validBars[$i]['candle_time'], 'Asia/Kolkata');
            if ($prev->isSameDay($curr) && (int) $prev->diffInMinutes($curr, false) > $expectedMinutes) {
                $gaps++;
            }
        }

        return $gaps;
    }
}
