<?php

namespace App\Console\Commands;

use App\Models\AutomationHeartbeat;
use App\Models\Instrument;
use App\Models\MarketDataQualityLog;
use App\Models\PaperOrder;
use App\Models\PaperPortfolio;
use App\Models\PaperPosition;
use App\Models\LearningAlert;
use App\Models\MarketCandle;
use App\Models\MarketDataProviderConnection;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\MarketData\MarketDataHealthService;
use App\Services\MarketData\MarketDataIngestionService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SyncMarketDataCommand extends Command
{
    protected $signature = 'trading:sync-market-data
        {--mode=quotes : Sync mode (quotes or candles)}
        {--positions-only : Limit supplemental quote requests to open live-data paper positions}
        {--timeframe=15m : Candle timeframe for incremental backfill (15m, 1d)}
        {--force : Execute sync even if MARKET_DATA_AUTO_SYNC_ENABLED is false (for manual/diagnostic runs)}';

    protected $description = 'Rate-limit-aware NSE market-data synchronization using encrypted read-only provider tokens.';

    public function handle(
        MarketDataHealthService $healthService,
        MarketDataIngestionService $ingestionService,
        ExchangeCalendarService $calendarService,
    ): int {
        if (config('trading.real_trading_enabled', false) !== false || ! config('trading.paper_only', true)) {
            $this->error('Real trading must remain permanently disabled.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! (bool) config('trading.market_data.auto_sync_enabled', false)) {
            $this->info('Automatic market-data sync is disabled (MARKET_DATA_AUTO_SYNC_ENABLED=false).');

            return self::SUCCESS;
        }

        $connection = $healthService->getPrimaryConnection();
        if ($connection === null || ! $connection->is_enabled) {
            $this->warn('No enabled primary market-data provider connection configured.');

            return self::SUCCESS;
        }

        if ($connection->isTokenExpired()) {
            $this->createTokenAlertIfNeeded(
                $connection,
                'Upstox token has expired. Renew your free Analytics Token in /settings/integrations to resume genuine quotes.'
            );
            $this->warn('Provider token expired; automatic sync paused.');

            return self::SUCCESS;
        }

        if ($connection->isTokenExpiringSoon((int) config('trading.market_data.token_expiry_warning_days', 14))) {
            $this->createTokenAlertIfNeeded(
                $connection,
                sprintf(
                    'Upstox Analytics Token expires on %s IST. Generate a replacement token in Upstox Developer Apps soon.',
                    $connection->token_expires_at?->timezone('Asia/Kolkata')->format('d M Y') ?? 'soon'
                )
            );
        }

        if ($connection->isInCooldown()) {
            $this->warn(sprintf('Rate-limit cooldown active until %s; skipping cycle cleanly.', $connection->cooldown_until?->toIso8601String()));

            return self::SUCCESS;
        }

        $mode = strtolower((string) $this->option('mode'));
        $timeframe = (string) $this->option('timeframe');

        $lock = Cache::lock('trading:lock:sync_market_data:'.$mode.':'.$timeframe, 55);
        if (! $lock->get()) {
            $this->warn('Previous market-data sync is still running; overlap skipped.');

            return self::SUCCESS;
        }

        $started = microtime(true);
        $startedCarbon = Carbon::now();

        try {
            $istNow = $calendarService->nowIst();
            $marketOpen = $calendarService->isMarketOpen($istNow);

            if ($mode === 'quotes' && ! $this->option('force') && ! $marketOpen) {
                $this->info('NSE session closed; quote polling skipped cleanly (no fabricated quotes or redundant writes).');
                $this->recordSyncHeartbeat($mode, $timeframe, $started, $startedCarbon, 'COMPLETED', [
                    'skipped_closed' => true,
                    'session_time_ist' => $istNow->format('d M Y, H:i:s \I\S\T'),
                ]);

                return self::SUCCESS;
            }

            if ($mode === 'quotes') {
                $livePortfolios = PaperPortfolio::query()->select('id')
                    ->where('is_active', true)
                    ->where('is_paper_only', true)
                    ->where('data_mode', 'LIVE_MARKET_PAPER');

                $unmappedLiveIds = PaperPosition::query()->select('instrument_id')
                    ->whereIn('portfolio_id', clone $livePortfolios)
                    ->where('status', 'OPEN')
                    ->get()
                    ->pluck('instrument_id')
                    ->merge(
                        PaperOrder::query()->select('instrument_id')
                            ->whereIn('portfolio_id', clone $livePortfolios)
                            ->where('status', 'OPEN')
                            ->pluck('instrument_id')
                    )
                    ->unique();

                if ($unmappedLiveIds->isNotEmpty()) {
                    $unmappedInstruments = Instrument::query()
                        ->whereIn('id', $unmappedLiveIds->all())
                        ->whereNull('provider_instrument_id')
                        ->get();

                    foreach ($unmappedInstruments as $missingInst) {
                        MarketDataQualityLog::query()->create([
                            'provider_code' => $connection->provider_code,
                            'instrument_id' => $missingInst->id,
                            'symbol' => $missingInst->symbol,
                            'timeframe' => null,
                            'rejection_code' => 'SYMBOL_MAPPING_MISSING',
                            'reason' => sprintf('Open LIVE_MARKET_PAPER position/order on %s has no provider_instrument_id mapping; excluded from quote sync.', $missingInst->symbol),
                            'detected_at' => Carbon::now(),
                        ]);
                    }
                }
            }

            $positionsOnly = $mode === 'quotes' && $this->option('positions-only');
            $watchlist = Instrument::query()
                ->where(function (Builder $query) use ($mode, $positionsOnly): void {
                    if (! $positionsOnly) {
                        $query->where(fn (Builder $stocks) => $stocks->active()->watchlist());
                    }
                    if ($mode === 'quotes') {
                        $portfolios = PaperPortfolio::query()->select('id')
                            ->where('is_active', true)->where('is_paper_only', true)
                            ->where('data_mode', 'LIVE_MARKET_PAPER');
                        foreach ($positionsOnly ? [PaperPosition::class] : [PaperPosition::class, PaperOrder::class] as $model) {
                            $query->orWhereIn('id', $model::query()->select('instrument_id')
                                ->whereIn('portfolio_id', clone $portfolios)->where('status', 'OPEN'));
                        }
                    }
                })
                ->whereNotNull('provider_instrument_id')
                ->get();

            if ($watchlist->isEmpty()) {
                $this->warn('No NSE watchlist instruments have provider_instrument_id mappings.');
                $this->recordSyncHeartbeat($mode, $timeframe, $started, $startedCarbon, 'SKIPPED', ['reason' => 'No mapped watchlist instruments']);

                return self::SUCCESS;
            }

            if ($mode === 'quotes') {
                $run = $ingestionService->syncMarketQuotes($connection, $watchlist);
                $this->handleRateLimitCooldown($connection, $run->status);
                $this->recordSyncHeartbeat($mode, $timeframe, $started, $startedCarbon, $run->status, [
                    'upserted' => $run->records_upserted,
                    'rejected' => $run->records_rejected,
                ]);
                $this->info(sprintf('Batched quote sync (%s): upserted %d, rejected %d.', $run->status, $run->records_upserted, $run->records_rejected));

                return self::SUCCESS;
            }

            if ($mode === 'candles') {
                $to = $istNow->copy();
                if ($timeframe === '1d' && ! $this->option('force') && $calendarService->isTradingDay($istNow) && ! $calendarService->isDailySessionCompleted($istNow)) {
                    // During open session prior to confirmed daily close + delay, sync only up to previous day cleanly.
                    $to = $istNow->copy()->subDay()->endOfDay();
                }

                $latestTradingSessionDate = null;
                if ($timeframe === '15m' && ! $this->option('force') && ! $marketOpen) {
                    $closeHmNow = (string) config('trading.nse_calendar.close_time', '15:30');
                    $latestTradingSessionDate = ($calendarService->isTradingDay($istNow) && $istNow->format('H:i') >= $closeHmNow)
                        ? $istNow->toDateString()
                        : $calendarService->latestCompletedDailyDate($istNow);
                }

                $upsertedTotal = 0;
                $rejectedTotal = 0;
                $backfilledSymbols = 0;
                $failedSymbols = 0;
                $skippedClosedSymbols = 0;
                $rateLimited = false;

                foreach ($watchlist as $inst) {
                    $completedCount = MarketCandle::query()
                        ->where('instrument_id', $inst->id)
                        ->where('timeframe', $timeframe)
                        ->where('is_demo', false)
                        ->where('is_completed', true)
                        ->count();

                    // Outside NSE hours, skip redundant 15m API calls only after the final closing 15m bar (15:15 IST) is stored.
                    if (
                        $timeframe === '15m'
                        && ! $this->option('force')
                        && ! $marketOpen
                        && $completedCount >= 35
                        && $latestTradingSessionDate !== null
                    ) {
                        $latestCandleDate = MarketCandle::query()
                            ->where('instrument_id', $inst->id)
                            ->where('timeframe', '15m')
                            ->where('is_demo', false)
                            ->where('is_completed', true)
                            ->max('candle_time');

                        $sessionInfo = $calendarService->sessionDetails(
                            Carbon::parse($latestTradingSessionDate.' 12:00:00', $calendarService->timezone())
                        );
                        $closeHm = (string) ($sessionInfo['close_time'] ?? config('trading.nse_calendar.close_time', '15:30'));
                        $expectedFinalBarIst = Carbon::parse($latestTradingSessionDate.' '.$closeHm.':00', $calendarService->timezone())
                            ->subMinutes(15)
                            ->format('Y-m-d H:i:s');

                        $closedSyncKey = sprintf('md:15m_closed_synced:%d:%s', $inst->id, $latestTradingSessionDate);
                        $hasFinalSessionBar = $latestCandleDate !== null && (string) $latestCandleDate >= $expectedFinalBarIst;
                        if ($hasFinalSessionBar || Cache::has($closedSyncKey)) {
                            $skippedClosedSymbols++;

                            continue;
                        }
                    }

                    // Automatic initial historical backfill for newly mapped/missing watchlist instruments.
                    $lookbackDays = $completedCount < 35
                        ? ($timeframe === '1d' ? 90 : (int) config("trading.market_data.history_lookback_days.{$timeframe}", 30))
                        : ($timeframe === '1d' ? 10 : 3);
                    if ($completedCount < 35) {
                        $backfilledSymbols++;
                    }

                    $from = $to->copy()->subDays(max(1, $lookbackDays));
                    $run = $ingestionService->syncHistoricalCandles($connection->fresh(), $inst, $timeframe, $from, $to);
                    $upsertedTotal += $run->records_upserted;
                    $rejectedTotal += $run->records_rejected;

                    if (
                        $timeframe === '15m'
                        && ! $marketOpen
                        && $latestTradingSessionDate !== null
                        && in_array($run->status, ['COMPLETED', 'OK'], true)
                    ) {
                        $sessionInfoAfter = $calendarService->sessionDetails(
                            Carbon::parse($latestTradingSessionDate.' 12:00:00', $calendarService->timezone())
                        );
                        $closeHmAfter = (string) ($sessionInfoAfter['close_time'] ?? config('trading.nse_calendar.close_time', '15:30'));
                        $expectedFinalBarAfter = Carbon::parse($latestTradingSessionDate.' '.$closeHmAfter.':00', $calendarService->timezone())
                            ->subMinutes(15)
                            ->format('Y-m-d H:i:s');
                        $maxStoredAfter = MarketCandle::query()
                            ->where('instrument_id', $inst->id)
                            ->where('timeframe', '15m')
                            ->where('is_demo', false)
                            ->where('is_completed', true)
                            ->max('candle_time');
                        if ($maxStoredAfter !== null && (string) $maxStoredAfter >= $expectedFinalBarAfter) {
                            Cache::put(sprintf('md:15m_closed_synced:%d:%s', $inst->id, $latestTradingSessionDate), true, now()->addDays(5));
                        }
                    }

                    if (in_array($run->status, ['FAILED', 'PARTIAL'], true)) {
                        $failedSymbols++;
                    }

                    if ($run->status === 'RATE_LIMITED') {
                        $rateLimited = true;
                        $this->handleRateLimitCooldown($connection, $run->status);
                        $this->recordSyncHeartbeat($mode, $timeframe, $started, $startedCarbon, 'RATE_LIMITED', [
                            'upserted' => $upsertedTotal,
                            'rejected' => $rejectedTotal,
                            'failed_symbols' => $failedSymbols,
                            'skipped_closed_symbols' => $skippedClosedSymbols,
                        ]);
                        $this->warn('Rate limit reached during incremental candle sync; backing off cleanly.');
                        break;
                    }
                }

                if (! $rateLimited) {
                    if ($upsertedTotal > 0 && config('trading.learning.predictive.enabled', true) && in_array($timeframe, ['15m', '1d'], true)) {
                        $this->generateShadowPredictionsForWatchlist($watchlist, $timeframe);
                    }

                    $totalCount = $watchlist->count();
                    $heartbeatStatus = match (true) {
                        $totalCount > 0 && $failedSymbols === $totalCount && $upsertedTotal === 0 => 'FAILED',
                        $failedSymbols > 0 || $rejectedTotal > 0 => 'PARTIAL',
                        default => 'COMPLETED',
                    };

                    $this->recordSyncHeartbeat($mode, $timeframe, $started, $startedCarbon, $heartbeatStatus, [
                        'upserted' => $upsertedTotal,
                        'rejected' => $rejectedTotal,
                        'failed_symbols' => $failedSymbols,
                        'initial_backfills' => $backfilledSymbols,
                        'skipped_closed_symbols' => $skippedClosedSymbols,
                        'instruments' => $totalCount,
                    ]);
                    $this->info(sprintf(
                        'Incremental %s candle sync %s: %d candle(s) upserted across %d stock(s) (%d skipped closed, %d symbol failures/partial).',
                        $timeframe,
                        strtolower($heartbeatStatus),
                        $upsertedTotal,
                        $totalCount,
                        $skippedClosedSymbols,
                        $failedSymbols
                    ));
                }

                return ($failedSymbols > 0 && $upsertedTotal === 0) ? self::FAILURE : self::SUCCESS;
            }

            $this->error('Unsupported --mode option. Allowed: quotes, candles.');

            return self::FAILURE;
        } catch (Throwable $e) {
            $connection->increment('api_error_count');
            $connection->update(['last_error' => $e->getMessage()]);
            $this->recordSyncHeartbeat($mode, $timeframe, $started, $startedCarbon, 'ERROR', [], $e->getMessage());
            $this->error('Market data sync failed: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function recordSyncHeartbeat(
        string $mode,
        string $timeframe,
        float $started,
        Carbon $startedCarbon,
        string $status,
        array $summary,
        ?string $error = null,
    ): void {
        $nextMinutes = $mode === 'quotes' ? 1 : ($timeframe === '1d' ? 1440 : 15);
        AutomationHeartbeat::query()->updateOrCreate(
            ['runner_key' => 'market_data_sync'],
            [
                'status' => $status,
                'last_started_at' => $startedCarbon,
                'last_finished_at' => Carbon::now(),
                'next_due_at' => Carbon::now()->addMinutes($nextMinutes),
                'last_duration_ms' => max(1, (int) round((microtime(true) - $started) * 1000.0)),
                'last_summary_json' => array_merge(['mode' => $mode, 'timeframe' => $timeframe], $summary),
                'last_error' => $error,
            ]
        );
    }

    private function handleRateLimitCooldown(MarketDataProviderConnection $connection, string $status): void
    {
        if ($status === 'RATE_LIMITED') {
            $connection->update([
                'cooldown_until' => Carbon::now()->addMinutes(5),
                'last_error' => 'Upstox HTTP 429 rate limit reached; automatic 5-minute cooldown applied.',
            ]);
        }
    }

    private function createTokenAlertIfNeeded(MarketDataProviderConnection $connection, string $message): void
    {
        if ($connection->token_warning_sent_at !== null && $connection->token_warning_sent_at->gt(Carbon::now()->subHours(20))) {
            return;
        }

        $ownerId = $connection->owner_user_id ?? $connection->updated_by;
        if ($ownerId === null) {
            return;
        }

        LearningAlert::query()->create([
            'user_id' => $ownerId,
            'alert_type' => 'TOKEN_EXPIRY_WARNING',
            'severity' => 'WARNING',
            'title' => 'Upstox Token Expiry Notice',
            'message' => $message,
        ]);

        $connection->update(['token_warning_sent_at' => Carbon::now()]);
    }

    /**
     * Automatically persist deduplicated Shadow Mode multi-horizon forecasts after real candle syncs
     * so 15m, 1h, and 1d horizons remain populated without duplicating strategy-agnostic rows.
     *
     * @param  iterable<int, Instrument>  $watchlist
     */
    private function generateShadowPredictionsForWatchlist(iterable $watchlist, string $timeframe): void
    {
        $livePortfolios = PaperPortfolio::query()
            ->where('is_active', true)
            ->where('is_paper_only', true)
            ->where('data_mode', 'LIVE_MARKET_PAPER')
            ->get();

        if ($livePortfolios->isEmpty()) {
            return;
        }

        $predSvc = app(\App\Services\Learning\MarketPredictionService::class);
        $horizons = $timeframe === '15m' ? ['15m', '1h'] : ['1d'];
        $shadowMode = (bool) config('trading.learning.predictive.shadow_mode', true);

        foreach ($livePortfolios as $portfolio) {
            foreach ($watchlist as $inst) {
                foreach ($horizons as $horizonCode) {
                    try {
                        $forecast = $predSvc->predictForInstrument(
                            instrument: $inst,
                            timeframe: $timeframe,
                            portfolio: $portfolio,
                            strategy: null,
                            horizonCode: $horizonCode,
                        );
                        $predSvc->recordPrediction(
                            forecast: $forecast,
                            instrument: $inst,
                            portfolio: $portfolio,
                            strategy: null,
                            wasExecuted: false,
                            shadowModeOverride: $shadowMode,
                        );
                    } catch (Throwable) {
                        // Prediction recording failure must never interrupt market-data sync exit status.
                    }
                }
            }
        }
    }
}
