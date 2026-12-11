<?php

namespace App\Console\Commands;

use App\Models\MarketCandle;
use App\Models\MarketDataProviderConnection;
use App\Services\MarketData\ExchangeCalendarService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class RepairMarketCandlesCommand extends Command
{
    protected $signature = 'trading:repair-candles
        {--dry-run : Preview planned repairs without modifying the database}
        {--symbol= : Optional symbol filter (e.g. BANKBARODA)}
        {--timeframe= : Optional timeframe filter (1m, 5m, 15m, 1h, 1d)}';

    protected $description = 'Safely normalize genuine non-demo candle metadata, calendar-verified completion flags, and connection timestamps with backup & dry-run support.';

    public function handle(ExchangeCalendarService $calendarService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $symbolFilter = strtoupper(trim((string) $this->option('symbol')));
        $tfFilter = trim((string) $this->option('timeframe'));
        $nowIst = $calendarService->nowIst();

        $query = MarketCandle::query()
            ->with('instrument')
            ->where('is_demo', false)
            ->orderBy('instrument_id')
            ->orderBy('timeframe')
            ->orderBy('candle_time');

        if ($tfFilter !== '') {
            $query->where('timeframe', $tfFilter);
        }

        if ($symbolFilter !== '') {
            $query->whereHas('instrument', fn ($q) => $q->where('symbol', $symbolFilter));
        }

        $candles = $query->get();

        $plannedUpdates = [];
        $backupRows = [];

        foreach ($candles as $candle) {
            $updates = [];
            $tf = (string) $candle->timeframe;
            $source = strtolower((string) ($candle->source ?? ''));
            $provider = strtolower((string) ($candle->provider ?? ''));

            if ($provider === '' && in_array($source, ['upstox', 'csv_upload', 'historical_replay'], true)) {
                $updates['provider'] = $source === 'csv_upload' ? 'csv_upload' : $source;
            }

            if (empty($candle->quality_status)) {
                $updates['quality_status'] = 'VALID';
            }

            $expectedEnd = $this->computeExpectedEndTime($candle, $calendarService);
            if ($candle->candle_end_time === null && $expectedEnd !== null) {
                $updates['candle_end_time'] = $expectedEnd->format('Y-m-d H:i:s');
            }

            $effectiveEnd = $candle->candle_end_time ?? $expectedEnd;
            $shouldBeCompleted = $calendarService->isCandleCompleted(
                candleTime: $candle->candle_time,
                timeframe: $tf,
                asOf: $nowIst,
                candleEndTime: $effectiveEnd,
                isDemo: false,
            );

            // Safety rule: NEVER force an unfinished/future candle as completed.
            if (! $candle->is_completed && $shouldBeCompleted && strtoupper((string) ($candle->quality_status ?? 'VALID')) === 'VALID') {
                $updates['is_completed'] = true;
            } elseif ($candle->is_completed && ! $shouldBeCompleted) {
                $updates['is_completed'] = false;
                $updates['quality_status'] = 'INCOMPLETE';
            }

            if ($updates !== []) {
                $plannedUpdates[$candle->id] = $updates;
                $backupRows[] = $candle->only([
                    'id',
                    'instrument_id',
                    'timeframe',
                    'candle_time',
                    'candle_end_time',
                    'provider',
                    'source',
                    'is_demo',
                    'is_completed',
                    'quality_status',
                ]);
            }
        }

        $maxGenuineCompleted = MarketCandle::query()
            ->where('is_demo', false)
            ->where('is_completed', true)
            ->max('candle_time');

        $conn = MarketDataProviderConnection::query()
            ->where('provider_code', (string) config('trading.market_data.primary_provider', 'upstox'))
            ->first();

        $connNeedsTimestampUpdate = false;
        if ($conn !== null && $maxGenuineCompleted !== null) {
            $parsedMax = Carbon::parse((string) $maxGenuineCompleted, 'Asia/Kolkata');
            if ($conn->last_completed_candle_at === null || $conn->last_completed_candle_at->lt($parsedMax)) {
                $connNeedsTimestampUpdate = true;
            }
        }

        $this->info(sprintf(
            'Candle Repair Scan (%s) | Genuine candles inspected: %d | Planned candle updates: %d | Connection last_completed_candle_at sync needed: %s',
            $dryRun ? 'DRY-RUN' : 'LIVE',
            $candles->count(),
            count($plannedUpdates),
            $connNeedsTimestampUpdate ? 'YES' : 'NO'
        ));

        if ($plannedUpdates === [] && ! $connNeedsTimestampUpdate) {
            $this->info('No metadata or completion anomalies found in genuine candles. Database unchanged.');

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->warn('Dry-run active: showing sample up to 15 planned repair entries without writing to DB.');
            foreach (array_slice($plannedUpdates, 0, 15, true) as $id => $patch) {
                $this->line(sprintf(' - Candle #%d => %s', $id, json_encode($patch)));
            }

            return self::SUCCESS;
        }

        $backupDir = storage_path('app/backups');
        File::ensureDirectoryExists($backupDir);
        $backupPath = $backupDir.DIRECTORY_SEPARATOR.'candles_repair_backup_'.$nowIst->format('Ymd_His').'.json';
        File::put($backupPath, json_encode([
            'created_at_ist' => $nowIst->format('Y-m-d H:i:s \I\S\T'),
            'connection' => DB::getDefaultConnection(),
            'backup_rows' => $backupRows,
            'connection_last_completed_candle_at' => $conn?->last_completed_candle_at?->toIso8601String(),
        ], JSON_PRETTY_PRINT));

        DB::transaction(function () use ($plannedUpdates, $conn, $connNeedsTimestampUpdate, $maxGenuineCompleted): void {
            foreach ($plannedUpdates as $id => $patch) {
                MarketCandle::query()->where('id', $id)->update($patch);
            }

            if ($conn !== null && $connNeedsTimestampUpdate && $maxGenuineCompleted !== null) {
                $conn->update([
                    'last_completed_candle_at' => Carbon::parse((string) $maxGenuineCompleted, 'Asia/Kolkata'),
                ]);
            }
        });

        $this->info(sprintf(
            'Repaired %d genuine candle row(s) safely. Backup saved to: %s',
            count($plannedUpdates),
            $backupPath
        ));

        return self::SUCCESS;
    }

    private function computeExpectedEndTime(MarketCandle $candle, ExchangeCalendarService $calendarService): ?Carbon
    {
        $tz = $calendarService->timezone();
        $open = Carbon::createFromFormat('Y-m-d H:i:s', $candle->candle_time->format('Y-m-d H:i:s'), $tz);
        $tf = (string) $candle->timeframe;

        if ($tf === '1d') {
            $closeTime = (string) config('trading.nse_calendar.close_time', '15:30');
            [$h, $m] = array_map('intval', explode(':', $closeTime));

            return $open->copy()->setTime($h, $m, 0);
        }

        $minutes = match ($tf) {
            '1m' => 1,
            '5m' => 5,
            '15m' => 15,
            '1h' => 60,
            default => null,
        };

        return $minutes !== null ? $open->copy()->addMinutes($minutes) : null;
    }
}
