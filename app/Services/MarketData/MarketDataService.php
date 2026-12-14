<?php

namespace App\Services\MarketData;

use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\PaperOrder;
use App\Models\PaperPortfolio;
use App\Models\TechnicalIndicator;
use App\Services\Math\StatisticsMathService;
use App\Services\Math\TechnicalIndicatorService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class MarketDataService
{
    public const SUPPORTED_TIMEFRAMES = ['1m', '5m', '15m', '1h', '1d'];

    public const SUPPORTED_DATA_MODES = ['DEMO', 'HISTORICAL_REPLAY', 'LIVE_MARKET_PAPER', 'LIVE'];

    public function __construct(
        private readonly TechnicalIndicatorService $indicatorService,
        private readonly StatisticsMathService $statsService,
        private readonly ExchangeCalendarService $calendarService,
    ) {}

    /**
     * Import real or user-supplied OHLCV CSV candles into historical storage.
     *
     * Expected header columns (case-insensitive): time|candle_time|date, open, high, low, close, volume
     *
     * @return array{imported: int, skipped: int}
     */
    public function importCsvCandles(
        Instrument $instrument,
        string $timeframe,
        string $csvContent,
        string $source = 'csv_upload',
        bool $isDemo = false,
    ): array {
        $this->assertValidTimeframe($timeframe);

        $lines = preg_split('/\r\n|\r|\n/', trim($csvContent)) ?: [];
        if (count($lines) < 2) {
            throw new InvalidArgumentException('CSV must contain a header row and at least one OHLCV candle row.');
        }

        $header = array_map(
            fn (string $col): string => strtolower(trim($col)),
            str_getcsv(array_shift($lines))
        );

        $timeCol = $this->findColumnIndex($header, ['candle_time', 'timestamp', 'datetime', 'date', 'time']);
        $openCol = $this->findColumnIndex($header, ['open', 'o']);
        $highCol = $this->findColumnIndex($header, ['high', 'h']);
        $lowCol = $this->findColumnIndex($header, ['low', 'l']);
        $closeCol = $this->findColumnIndex($header, ['close', 'c']);
        $volCol = $this->findColumnIndex($header, ['volume', 'vol', 'v'], required: false);

        $rowsToUpsert = [];
        $skipped = 0;
        $now = Carbon::now();
        $latestClose = null;
        $latestTime = null;

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }

            $cols = str_getcsv($line);
            if (! isset($cols[$timeCol], $cols[$openCol], $cols[$highCol], $cols[$lowCol], $cols[$closeCol])) {
                $skipped++;

                continue;
            }

            try {
                $candleTime = Carbon::parse(trim((string) $cols[$timeCol]));
            } catch (\Throwable) {
                $skipped++;

                continue;
            }

            if (
                ! is_numeric($cols[$openCol]) || ! is_numeric($cols[$highCol])
                || ! is_numeric($cols[$lowCol]) || ! is_numeric($cols[$closeCol])
            ) {
                $skipped++;

                continue;
            }

            $open = (float) $cols[$openCol];
            $high = (float) $cols[$highCol];
            $low = (float) $cols[$lowCol];
            $close = (float) $cols[$closeCol];
            $volume = $volCol !== null && isset($cols[$volCol]) && is_numeric($cols[$volCol]) ? max(0, (int) $cols[$volCol]) : 0;

            if (
                ! is_finite($open) || ! is_finite($high) || ! is_finite($low) || ! is_finite($close)
                || $open <= 0.0 || $high <= 0.0 || $low <= 0.0 || $close <= 0.0
                || $high < $low || $high < max($open, $close) || $low > min($open, $close)
            ) {
                $skipped++;

                continue;
            }

            $candleTimeStr = $candleTime->format('Y-m-d H:i:s');
            $rowsToUpsert[] = [
                'instrument_id' => $instrument->id,
                'timeframe' => $timeframe,
                'candle_time' => $candleTimeStr,
                'open' => round($open, 4),
                'high' => round($high, 4),
                'low' => round($low, 4),
                'close' => round($close, 4),
                'volume' => $volume,
                'source' => $source,
                'is_demo' => $isDemo,
                'is_completed' => true,
                'quality_status' => 'VALID',
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if ($latestTime === null || $candleTime->greaterThan($latestTime)) {
                $latestTime = $candleTime;
                $latestClose = $close;
            }
        }

        if ($rowsToUpsert === []) {
            throw new InvalidArgumentException('No valid OHLCV rows were found in the uploaded CSV.');
        }

        DB::transaction(function () use ($rowsToUpsert, $instrument, $latestClose, $latestTime, $isDemo): void {
            foreach (array_chunk($rowsToUpsert, 250) as $chunk) {
                MarketCandle::query()->upsert(
                    $chunk,
                    ['instrument_id', 'timeframe', 'candle_time', 'is_demo', 'source'],
                    ['open', 'high', 'low', 'close', 'volume', 'is_completed', 'quality_status', 'updated_at']
                );
            }

            if ($latestClose !== null && $latestTime !== null && (! $isDemo || $instrument->is_demo_data)) {
                $instrument->update([
                    'last_price' => round($latestClose, 4),
                    'is_demo_data' => $isDemo,
                    'price_updated_at' => $latestTime,
                ]);
            }
        });

        return [
            'imported' => count($rowsToUpsert),
            'skipped' => $skipped,
        ];
    }

    /**
     * Generate clearly tagged simulated demo historical candles anchored to the instrument's demo LTP.
     * Note: Used strictly as clearly labeled DEMO DATA when no real historical CSV has been imported.
     */
    public function seedDemoCandles(Instrument $instrument, string $timeframe = '1d', int $bars = 90): int
    {
        $this->assertValidTimeframe($timeframe);

        $anchorClose = max(5.0, (float) ($instrument->last_price ?? 100.0));
        $stepMinutes = match ($timeframe) {
            '5m' => 5,
            '15m' => 15,
            '1h' => 60,
            default => 1440,
        };

        $seed = crc32($instrument->symbol.'|'.$timeframe);
        $now = Carbon::now(config('trading.timezone', 'Asia/Kolkata'))->startOfMinute();
        if ($timeframe === '1d') {
            $now = $now->setTime(15, 30, 0);
        }

        // Build deterministic normalized synthetic closes ending right at anchorClose.
        $rawPrices = [];
        $price = $anchorClose * 0.90;
        for ($i = 0; $i < $bars; $i++) {
            $wave = sin(($i + ($seed % 17)) * 0.28) * 0.012;
            $drift = 0.0012;
            $micro = ((($seed + ($i * 7919)) % 100) - 48) / 10000.0;
            $price = max(1.0, $price * (1.0 + $drift + $wave + $micro));
            $rawPrices[] = $price;
        }

        $scaleFactor = $anchorClose / $rawPrices[$bars - 1];
        $rows = [];
        $prevClose = round($rawPrices[0] * $scaleFactor * 0.995, 2);
        $timestampNow = Carbon::now();

        for ($i = 0; $i < $bars; $i++) {
            $barTime = $now->copy()->subMinutes(($bars - 1 - $i) * $stepMinutes);
            $close = round($rawPrices[$i] * $scaleFactor, 2);
            $open = $prevClose;
            $rangePad = max(0.10, round(abs($close - $open) * 0.65 + ($close * 0.006), 2));
            $high = round(max($open, $close) + $rangePad, 2);
            $low = round(max(0.05, min($open, $close) - ($rangePad * 0.85)), 2);
            $volume = 25000 + (($seed + ($i * 3571)) % 75000);

            $rows[] = [
                'instrument_id' => $instrument->id,
                'timeframe' => $timeframe,
                'candle_time' => $barTime->format('Y-m-d H:i:s'),
                'open' => $open,
                'high' => $high,
                'low' => $low,
                'close' => $close,
                'volume' => $volume,
                'source' => 'demo_simulated',
                'is_demo' => true,
                'created_at' => $timestampNow,
                'updated_at' => $timestampNow,
            ];

            $prevClose = $close;
        }

        MarketCandle::query()->upsert(
            $rows,
            ['instrument_id', 'timeframe', 'candle_time', 'is_demo', 'source'],
            ['open', 'high', 'low', 'close', 'volume', 'updated_at']
        );

        return count($rows);
    }

    /**
     * Fetch ordered historical candles for an instrument and timeframe, optionally bounded by an as-of simulation timestamp.
     *
     * @return Collection<int, MarketCandle>
     */
    public function getCandles(
        Instrument $instrument,
        string $timeframe = '1d',
        int $limit = 150,
        ?Carbon $asOf = null,
        ?bool $onlyDemo = null,
        ?string $source = null,
    ): Collection {
        $this->assertValidTimeframe($timeframe);

        $query = MarketCandle::query()
            ->where('instrument_id', $instrument->id)
            ->where('timeframe', $timeframe);

        if ($asOf !== null) {
            $query->where('candle_time', '<=', $asOf->format('Y-m-d H:i:s'));
        }

        if ($onlyDemo !== null) {
            $query->where('is_demo', $onlyDemo);
        }

        if ($source !== null) {
            $query->where('source', $source);
        }

        $query->where('is_completed', true);

        $rows = $query
            ->orderByDesc('candle_time')
            ->limit(max($limit, $limit * 2))
            ->get();

        if ($onlyDemo === null && $rows->contains(fn (MarketCandle $c): bool => ! (bool) $c->is_demo)) {
            $rows = $rows->filter(fn (MarketCandle $c): bool => ! (bool) $c->is_demo);
        }

        $sourcePriority = static function (MarketCandle $c): int {
            $src = strtolower((string) $c->source);

            return match ($src) {
                'upstox' => 0,
                'csv_upload' => 1,
                'demo_simulated' => 3,
                default => 2,
            };
        };

        return $rows
            ->sortBy($sourcePriority)
            ->unique(fn (MarketCandle $c): string => $c->candle_time->format('Y-m-d H:i:s'))
            ->sortBy(fn (MarketCandle $c): int => $c->candle_time->getTimestamp())
            ->slice(-$limit)
            ->values();
    }

    /**
     * Retrieve and validate eligible market candles for a portfolio's configured data mode
     * without leaking future candles or substituting demo bars onto genuine instruments.
     *
     * @return array{
     *     ok: bool,
     *     rejection_code: ?string,
     *     reason: string,
     *     data_mode: string,
     *     data_source: ?string,
     *     is_demo: bool,
     *     candles: array<int, array<string, mixed>>,
     *     latest_candle_time: ?Carbon,
     *     latest_price: ?float
     * }
     */
    public function fetchEligibleFeedForPortfolio(
        PaperPortfolio $portfolio,
        Instrument $instrument,
        string $timeframe,
        int $minBars,
        ?Carbon $asOf = null,
        bool $validateStaleness = true,
    ): array {
        $this->assertValidTimeframe($timeframe);

        $mode = strtoupper((string) ($portfolio->data_mode ?: 'DEMO'));
        $tz = (string) config('trading.timezone', 'Asia/Kolkata');

        if ($mode === 'LIVE') {
            return [
                'ok' => false,
                'rejection_code' => 'STRATEGY_NOT_ELIGIBLE',
                'reason' => 'Live broker mode is permanently disabled (PAPER_ONLY). Use DEMO, HISTORICAL_REPLAY, or LIVE_MARKET_PAPER.',
                'data_mode' => $mode,
                'data_source' => null,
                'is_demo' => false,
                'candles' => [],
                'latest_candle_time' => null,
                'latest_price' => null,
            ];
        }

        if ($mode === 'LIVE_MARKET_PAPER' && ! $instrument->provider_instrument_id) {
            return [
                'ok' => false,
                'rejection_code' => 'SYMBOL_MAPPING_MISSING',
                'reason' => sprintf('Instrument %s has no authorized provider mapping for LIVE_MARKET_PAPER mode.', $instrument->symbol),
                'data_mode' => $mode,
                'data_source' => null,
                'is_demo' => (bool) $instrument->is_demo_data,
                'candles' => [],
                'latest_candle_time' => null,
                'latest_price' => null,
            ];
        }

        if (! in_array($mode, self::SUPPORTED_DATA_MODES, true)) {
            $mode = 'DEMO';
        }

        $effectiveAsOf = match (true) {
            $asOf !== null => $asOf->copy()->timezone($tz),
            $mode === 'HISTORICAL_REPLAY' && $portfolio->replay_cursor_at !== null => Carbon::createFromFormat(
                'Y-m-d H:i:s',
                $portfolio->replay_cursor_at->format('Y-m-d H:i:s'),
                $tz
            ),
            default => Carbon::now($tz),
        };

        $onlyDemo = $mode === 'DEMO' && $instrument->is_demo_data ? true : null;
        if ($mode === 'LIVE_MARKET_PAPER' || ! $instrument->is_demo_data) {
            // Never silently mix or substitute demo candles onto non-demo / genuine instruments or LIVE_MARKET_PAPER portfolios.
            $onlyDemo = false;
        }

        $limit = max(120, $minBars + 25);
        $source = $mode === 'LIVE_MARKET_PAPER' ? (string) config('trading.market_data.primary_provider', 'upstox') : null;
        $rawCollection = $this->getCandles($instrument, $timeframe, $limit, $effectiveAsOf, $onlyDemo, $source);

        // Strictly exclude any candle whose bar period has not yet completed at $effectiveAsOf.
        $candleCollection = $rawCollection->filter(fn (MarketCandle $c): bool => $this->calendarService->isCandleCompleted(
            candleTime: $c->candle_time,
            timeframe: $timeframe,
            asOf: $effectiveAsOf,
            candleEndTime: $c->candle_end_time,
            isDemo: (bool) $c->is_demo,
        ))->values();

        if ($candleCollection->isEmpty()) {
            return [
                'ok' => false,
                'rejection_code' => 'INSUFFICIENT_CANDLES',
                'reason' => sprintf(
                    'No %s %s candles available for %s up to %s.',
                    $mode,
                    $timeframe,
                    $instrument->symbol,
                    $effectiveAsOf->format('Y-m-d H:i')
                ),
                'data_mode' => $mode,
                'data_source' => null,
                'is_demo' => (bool) $instrument->is_demo_data,
                'candles' => [],
                'latest_candle_time' => null,
                'latest_price' => null,
            ];
        }

        $formatted = [];
        foreach ($candleCollection as $c) {
            $open = (float) $c->open;
            $high = (float) $c->high;
            $low = (float) $c->low;
            $close = (float) $c->close;
            $volume = (int) $c->volume;

            if ($open <= 0.0 || $high <= 0.0 || $low <= 0.0 || $close <= 0.0 || $high < $low || $high < max($open, $close) || $low > min($open, $close) || $volume < 0) {
                return [
                    'ok' => false,
                    'rejection_code' => 'STALE_MARKET_DATA',
                    'reason' => sprintf('Corrupted OHLC candle detected for %s (%s at %s).', $instrument->symbol, $timeframe, $c->candle_time->format('Y-m-d H:i')),
                    'data_mode' => $mode,
                    'data_source' => $c->source,
                    'is_demo' => (bool) $c->is_demo,
                    'candles' => [],
                    'latest_candle_time' => $c->candle_time->copy()->timezone($tz),
                    'latest_price' => null,
                ];
            }

            $formatted[] = [
                'candle_time' => $c->candle_time->format('Y-m-d H:i:s'),
                'open' => $open,
                'high' => $high,
                'low' => $low,
                'close' => $close,
                'volume' => $volume,
                'source' => (string) $c->source,
                'is_demo' => (bool) $c->is_demo,
            ];
        }

        $latest = $candleCollection->last();
        $latestTime = Carbon::parse($latest->candle_time->format('Y-m-d H:i:s'), $tz);
        $dataSource = (string) $latest->source;
        $isDemoFeed = (bool) $latest->is_demo;

        if ($mode === 'LIVE_MARKET_PAPER' || ($validateStaleness && $mode !== 'DEMO')) {
            $maxStaleMinutes = (int) config("trading.automation.max_candle_staleness_minutes.{$timeframe}", 90);
            $staleRefTime = $effectiveAsOf->copy();

            // On closed NSE sessions/holidays in LIVE_MARKET_PAPER, measure age against the most recent completed trading close.
            if ($mode === 'LIVE_MARKET_PAPER' && ! $this->calendarService->isMarketOpen($effectiveAsOf)) {
                $sessionProbe = $effectiveAsOf->copy();
                for ($d = 0; $d < 10; $d++) {
                    if ($this->calendarService->isTradingDay($sessionProbe) && ($d > 0 || $sessionProbe->format('H:i') >= '15:30')) {
                        $staleRefTime = $sessionProbe->copy()->setTime(15, 30, 0);
                        break;
                    }
                    $sessionProbe->subDay()->setTime(15, 30, 0);
                }
            }

            $ageMinutes = (int) $latestTime->diffInMinutes($staleRefTime, false);
            $missingLatest = false;
            if ($mode === 'LIVE_MARKET_PAPER' && $timeframe === '1d') {
                $missingLatest = $latestTime->toDateString() !== $this->calendarService->latestCompletedDailyDate($effectiveAsOf);
            } elseif ($mode === 'LIVE_MARKET_PAPER' && $timeframe === '15m' && $this->calendarService->isMarketOpen($effectiveAsOf)) {
                $session = $this->calendarService->sessionDetails($effectiveAsOf);
                $open = $effectiveAsOf->copy()->setTimeFromTimeString($session['open_time']);
                $slots = (int) floor($open->diffInMinutes($effectiveAsOf, false) / 15);
                $missingLatest = $slots < 1 || ! $latestTime->equalTo($open->addMinutes(($slots - 1) * 15));
            }

            if ($missingLatest || $ageMinutes > $maxStaleMinutes) {
                return [
                    'ok' => false,
                    'rejection_code' => 'STALE_MARKET_DATA',
                    'reason' => $missingLatest ? 'Latest completed exchange candle unavailable.' : sprintf(
                        'Latest %s candle for %s is stale (%s IST, %d min old > max %d min).',
                        $timeframe,
                        $instrument->symbol,
                        $latestTime->format('Y-m-d H:i'),
                        $ageMinutes,
                        $maxStaleMinutes
                    ),
                    'data_mode' => $mode,
                    'data_source' => $dataSource,
                    'is_demo' => $isDemoFeed,
                    'candles' => $formatted,
                    'latest_candle_time' => $latestTime,
                    'latest_price' => (float) $latest->close,
                ];
            }
        }

        if (count($formatted) < $minBars) {
            return [
                'ok' => false,
                'rejection_code' => 'INSUFFICIENT_CANDLES',
                'reason' => sprintf(
                    'Insufficient %s candles for %s (need %d warm-up bars, found %d).',
                    $timeframe,
                    $instrument->symbol,
                    $minBars,
                    count($formatted)
                ),
                'data_mode' => $mode,
                'data_source' => $dataSource,
                'is_demo' => $isDemoFeed,
                'candles' => $formatted,
                'latest_candle_time' => $latestTime,
                'latest_price' => (float) $latest->close,
            ];
        }

        return [
            'ok' => true,
            'rejection_code' => null,
            'reason' => sprintf('%d valid %s candle(s) loaded from %s.', count($formatted), $timeframe, $dataSource),
            'data_mode' => $mode,
            'data_source' => $dataSource,
            'is_demo' => $isDemoFeed,
            'candles' => $formatted,
            'latest_candle_time' => $latestTime,
            'latest_price' => (float) $latest->close,
        ];
    }

    /**
     * Deterministically advance a portfolio's replay clock to the next chronological bar without look-ahead.
     */
    public function advanceReplayClock(PaperPortfolio $portfolio, string $timeframe = '15m'): ?Carbon
    {
        $this->assertValidTimeframe($timeframe);
        $tz = (string) config('trading.timezone', 'Asia/Kolkata');

        $current = $portfolio->replay_cursor_at !== null
            ? Carbon::createFromFormat('Y-m-d H:i:s', $portfolio->replay_cursor_at->format('Y-m-d H:i:s'), $tz)
            : null;

        $nextTime = MarketCandle::query()
            ->where('timeframe', $timeframe)
            ->when($current !== null, fn ($q) => $q->where('candle_time', '>', $current->format('Y-m-d H:i:s')))
            ->orderBy('candle_time')
            ->value('candle_time');

        if ($nextTime === null) {
            return null;
        }

        $nextCarbon = Carbon::parse((string) $nextTime, $tz);
        $portfolio->replay_cursor_at = $nextCarbon;
        $portfolio->save();

        return $nextCarbon;
    }

    /**
     * Compute technical indicators across stored candles, persist latest snapshots, and return chart payload.
     *
     * @return array{
     *     instrument: array<string, mixed>,
     *     timeframe: string,
     *     is_demo_candles: bool,
     *     candles: array<int, array<string, mixed>>,
     *     indicators: array<string, mixed>,
     *     latest: array<string, mixed>
     * }
     */
    public function buildChartAndIndicatorPayload(
        Instrument $instrument,
        string $timeframe = '1d',
        int $limit = 120,
        ?bool $onlyDemo = null,
        ?PaperPortfolio $portfolio = null,
    ): array {
        $this->assertValidTimeframe($timeframe);

        $candles = $this->getCandles($instrument, $timeframe, $limit, null, $onlyDemo);
        if ($candles->isEmpty() && $onlyDemo !== false) {
            $this->seedDemoCandles($instrument, $timeframe, 90);
            $candles = $this->getCandles($instrument, $timeframe, $limit, null, $onlyDemo);
        }

        $candleList = $candles->map(fn (MarketCandle $c): array => [
            'candle_time' => $c->candle_time->format('Y-m-d H:i:s'),
            'x' => $c->candle_time->getTimestampMs(),
            'o' => (float) $c->open,
            'h' => (float) $c->high,
            'l' => (float) $c->low,
            'c' => (float) $c->close,
            'high' => (float) $c->high,
            'low' => (float) $c->low,
            'close' => (float) $c->close,
            'volume' => (int) $c->volume,
            'source' => $c->source,
            'is_demo' => (bool) $c->is_demo,
        ])->values()->all();

        $closes = array_column($candleList, 'close');
        $volumes = array_column($candleList, 'volume');
        $count = count($candleList);

        $sma20 = $count >= 20 ? $this->indicatorService->sma($closes, 20) : array_fill(0, $count, null);
        $ema9 = $count >= 9 ? $this->indicatorService->ema($closes, 9) : array_fill(0, $count, null);
        $ema21 = $count >= 21 ? $this->indicatorService->ema($closes, 21) : array_fill(0, $count, null);
        $rsi14 = $count >= 15 ? $this->indicatorService->rsi($closes, 14) : array_fill(0, $count, null);
        $macd = $count >= 34
            ? $this->indicatorService->macd($closes, 12, 26, 9)
            : ['macd' => array_fill(0, $count, null), 'signal' => array_fill(0, $count, null), 'histogram' => array_fill(0, $count, null)];
        $dailyVwapPeriod = (int) config('trading.daily_vwap_rolling_period', 20);
        $vwap = $count >= 1 ? $this->indicatorService->vwapForTimeframe($candleList, $timeframe, $dailyVwapPeriod) : [];
        $atr14 = $count >= 14 ? $this->indicatorService->atr($candleList, 14) : array_fill(0, $count, null);
        $adx14 = $count >= 28
            ? $this->indicatorService->adx($candleList, 14)
            : ['adx' => array_fill(0, $count, null), 'plus_di' => array_fill(0, $count, null), 'minus_di' => array_fill(0, $count, null)];
        $bollinger = $count >= 20
            ? $this->indicatorService->bollingerBands($closes, 20, 2.0)
            : ['upper' => array_fill(0, $count, null), 'middle' => array_fill(0, $count, null), 'lower' => array_fill(0, $count, null), 'bandwidth' => array_fill(0, $count, null)];
        $rvol20 = $count >= 21 ? $this->indicatorService->relativeVolume($volumes, 20) : array_fill(0, $count, null);
        $supertrend = $count >= 10
            ? $this->indicatorService->supertrend($candleList, 10, 3.0)
            : ['trend' => array_fill(0, $count, null), 'line' => array_fill(0, $count, null), 'upper_band' => array_fill(0, $count, null), 'lower_band' => array_fill(0, $count, null)];
        $obv = $count >= 1 ? $this->indicatorService->obv($candleList) : [];

        $regression = $count >= 10
            ? $this->statsService->linearRegressionTrend(array_slice($closes, -20))
            : null;
        $stdDev20 = $count >= 20
            ? $this->statsService->standardDeviation(array_slice($closes, -20), sample: false)
            : null;
        $variance20 = $count >= 20
            ? $this->statsService->variance(array_slice($closes, -20), sample: false)
            : null;

        $lastIdx = $count - 1;
        $latest = [
            'candle_time' => $candleList[$lastIdx]['candle_time'] ?? null,
            'close' => $closes[$lastIdx] ?? null,
            'sma_20' => $sma20[$lastIdx] ?? null,
            'ema_9' => $ema9[$lastIdx] ?? null,
            'ema_21' => $ema21[$lastIdx] ?? null,
            'rsi_14' => $rsi14[$lastIdx] ?? null,
            'macd' => $macd['macd'][$lastIdx] ?? null,
            'macd_signal' => $macd['signal'][$lastIdx] ?? null,
            'macd_histogram' => $macd['histogram'][$lastIdx] ?? null,
            'vwap' => $vwap[$lastIdx] ?? null,
            'vwap_mode' => $timeframe === '1d' ? 'rolling_'.$dailyVwapPeriod : 'session_intraday',
            'atr_14' => $atr14[$lastIdx] ?? null,
            'adx_14' => $adx14['adx'][$lastIdx] ?? null,
            'plus_di' => $adx14['plus_di'][$lastIdx] ?? null,
            'minus_di' => $adx14['minus_di'][$lastIdx] ?? null,
            'bb_upper' => $bollinger['upper'][$lastIdx] ?? null,
            'bb_middle' => $bollinger['middle'][$lastIdx] ?? null,
            'bb_lower' => $bollinger['lower'][$lastIdx] ?? null,
            'rvol_20' => $rvol20[$lastIdx] ?? null,
            'supertrend_direction' => $supertrend['trend'][$lastIdx] ?? null,
            'supertrend_line' => $supertrend['line'][$lastIdx] ?? null,
            'obv' => $obv[$lastIdx] ?? null,
            'std_dev_20' => $stdDev20,
            'variance_20' => $variance20,
            'regression_slope' => $regression['slope'] ?? null,
            'regression_r2' => $regression['r_squared'] ?? null,
        ];

        $isDemoCandles = $candles->contains(fn (MarketCandle $c): bool => (bool) $c->is_demo);

        $this->persistLatestIndicators($instrument, $timeframe, $latest, $isDemoCandles);

        $tradeMarkers = [];
        if ($portfolio !== null && $candleList !== []) {
            $minTime = Carbon::parse($candleList[0]['candle_time'], 'Asia/Kolkata');
            $orders = PaperOrder::query()
                ->where('portfolio_id', $portfolio->id)
                ->where('instrument_id', $instrument->id)
                ->where('status', 'FILLED')
                ->whereNotNull('executed_at')
                ->where('executed_at', '>=', $minTime)
                ->orderBy('executed_at')
                ->limit(30)
                ->get();

            foreach ($orders as $order) {
                $isBuy = $order->side->value === 'BUY';
                $tradeMarkers[] = [
                    'time' => $order->executed_at->getTimestamp(),
                    'position' => $isBuy ? 'belowBar' : 'aboveBar',
                    'color' => $isBuy ? '#198754' : '#dc3545',
                    'shape' => $isBuy ? 'arrowUp' : 'arrowDown',
                    'text' => sprintf('%s %d @ ₹%.2f', $order->side->value, $order->filled_quantity, (float) $order->executed_price),
                ];
            }
        }

        return [
            'instrument' => [
                'id' => $instrument->id,
                'symbol' => $instrument->symbol,
                'name' => $instrument->name,
                'last_price' => (float) $instrument->last_price,
                'is_demo_data' => (bool) $instrument->is_demo_data,
            ],
            'timeframe' => $timeframe,
            'is_demo_candles' => $isDemoCandles,
            'candles' => $candleList,
            'indicators' => [
                'sma_20' => $sma20,
                'ema_9' => $ema9,
                'ema_21' => $ema21,
                'rsi_14' => $rsi14,
                'macd' => $macd,
                'vwap' => $vwap,
                'atr_14' => $atr14,
                'adx_14' => $adx14,
                'bollinger' => $bollinger,
                'rvol_20' => $rvol20,
                'supertrend' => $supertrend,
                'obv' => $obv,
            ],
            'latest' => $latest,
            'trade_markers' => $tradeMarkers,
        ];
    }

    /**
     * Persist latest computed indicator values to `technical_indicators`.
     *
     * @param  array<string, mixed>  $latest
     */
    private function persistLatestIndicators(Instrument $instrument, string $timeframe, array $latest, bool $isDemo = true): void
    {
        if (empty($latest['candle_time'])) {
            return;
        }

        $now = Carbon::now();
        $candleTime = $latest['candle_time'];

        $records = [
            ['name' => 'SMA_20', 'params' => ['period' => 20], 'value' => $latest['sma_20'], 'json' => null],
            ['name' => 'EMA_9', 'params' => ['period' => 9], 'value' => $latest['ema_9'], 'json' => null],
            ['name' => 'EMA_21', 'params' => ['period' => 21], 'value' => $latest['ema_21'], 'json' => null],
            ['name' => 'RSI_14', 'params' => ['period' => 14], 'value' => $latest['rsi_14'], 'json' => null],
            [
                'name' => 'MACD',
                'params' => ['fast' => 12, 'slow' => 26, 'signal' => 9],
                'value' => $latest['macd'],
                'json' => [
                    'macd' => $latest['macd'],
                    'signal' => $latest['macd_signal'],
                    'histogram' => $latest['macd_histogram'],
                ],
            ],
            ['name' => 'VWAP', 'params' => ['timeframe' => $timeframe, 'mode' => $latest['vwap_mode']], 'value' => $latest['vwap'], 'json' => null],
            ['name' => 'ATR_14', 'params' => ['period' => 14], 'value' => $latest['atr_14'], 'json' => null],
            [
                'name' => 'ADX_14',
                'params' => ['period' => 14],
                'value' => $latest['adx_14'],
                'json' => [
                    'adx' => $latest['adx_14'],
                    'plus_di' => $latest['plus_di'],
                    'minus_di' => $latest['minus_di'],
                ],
            ],
            [
                'name' => 'BOLLINGER_20_2',
                'params' => ['period' => 20, 'stdDev' => 2.0],
                'value' => $latest['bb_middle'],
                'json' => [
                    'upper' => $latest['bb_upper'],
                    'middle' => $latest['bb_middle'],
                    'lower' => $latest['bb_lower'],
                ],
            ],
            ['name' => 'RVOL_20', 'params' => ['period' => 20], 'value' => $latest['rvol_20'], 'json' => null],
        ];

        $upsertRows = [];
        foreach ($records as $rec) {
            if ($rec['value'] === null) {
                continue;
            }

            $upsertRows[] = [
                'instrument_id' => $instrument->id,
                'timeframe' => $timeframe,
                'is_demo' => $isDemo,
                'candle_time' => $candleTime,
                'indicator_name' => $rec['name'],
                'params_hash' => hash('sha256', json_encode($rec['params'], JSON_THROW_ON_ERROR)),
                'value' => round((float) $rec['value'], 6),
                'values_json' => $rec['json'] !== null ? json_encode($rec['json'], JSON_THROW_ON_ERROR) : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($upsertRows !== []) {
            TechnicalIndicator::query()->upsert(
                $upsertRows,
                ['instrument_id', 'timeframe', 'is_demo', 'candle_time', 'indicator_name', 'params_hash'],
                ['value', 'values_json', 'updated_at']
            );
        }
    }

    private function assertValidTimeframe(string $timeframe): void
    {
        if (! in_array($timeframe, self::SUPPORTED_TIMEFRAMES, true)) {
            throw new InvalidArgumentException(
                sprintf('Unsupported timeframe "%s". Allowed: %s.', $timeframe, implode(', ', self::SUPPORTED_TIMEFRAMES))
            );
        }
    }

    /**
     * @param  array<int, string>  $header
     * @param  array<int, string>  $aliases
     */
    private function findColumnIndex(array $header, array $aliases, bool $required = true): ?int
    {
        foreach ($aliases as $alias) {
            $idx = array_search($alias, $header, true);
            if ($idx !== false) {
                return (int) $idx;
            }
        }

        if ($required) {
            throw new InvalidArgumentException(
                sprintf('Missing required CSV column (%s).', implode(' / ', $aliases))
            );
        }

        return null;
    }
}
