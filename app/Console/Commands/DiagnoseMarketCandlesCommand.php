<?php

namespace App\Console\Commands;

use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\MarketDataQualityLog;
use App\Models\TradingStrategy;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\Strategy\StrategySignalEvaluator;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DiagnoseMarketCandlesCommand extends Command
{
    protected $signature = 'trading:diagnose-candles
        {--symbol= : Optional NSE symbol filter (e.g. BANKBARODA)}
        {--timeframe= : Optional timeframe filter (1m, 5m, 15m, 1h, 1d)}
        {--json : Output full diagnostic payload as JSON}';

    protected $description = 'Read-only diagnostic of stored market_candles grouped by symbol, timeframe, provider, source, demo, completion, and quality status.';

    public function handle(
        StrategySignalEvaluator $signalEvaluator,
        ExchangeCalendarService $calendarService,
    ): int {
        $tz = (string) config('trading.timezone', 'Asia/Kolkata');
        $symbolFilter = strtoupper(trim((string) $this->option('symbol')));
        $tfFilter = trim((string) $this->option('timeframe'));

        $strategies = TradingStrategy::query()
            ->where('status', 'ACTIVE')
            ->where('is_experimental', false)
            ->get();

        $strategyWarmups = [];
        $maxStrategyWarmup = 35;
        foreach ($strategies as $strategy) {
            $req = $signalEvaluator->warmupBarsRequired($strategy);
            $strategyWarmups[$strategy->code] = $req;
            if ($req > $maxStrategyWarmup) {
                $maxStrategyWarmup = $req;
            }
        }

        $instrumentsQuery = Instrument::query()->active()->watchlist()->orderBy('symbol');
        if ($symbolFilter !== '') {
            $instrumentsQuery->where('symbol', $symbolFilter);
        }
        $instruments = $instrumentsQuery->get();

        if ($instruments->isEmpty()) {
            $this->warn('No matching active watchlist instruments found.');

            return self::SUCCESS;
        }

        $instrumentMap = $instruments->keyBy('id');

        $groupedRows = MarketCandle::query()
            ->select([
                'instrument_id',
                'timeframe',
                'provider',
                'source',
                'is_demo',
                'is_completed',
                'quality_status',
                DB::raw('COUNT(*) as candle_count'),
                DB::raw('MIN(candle_time) as earliest_candle_time'),
                DB::raw('MAX(candle_time) as latest_candle_time'),
                DB::raw('MAX(candle_end_time) as latest_candle_end_time'),
            ])
            ->whereIn('instrument_id', $instrumentMap->keys())
            ->when($tfFilter !== '', fn ($q) => $q->where('timeframe', $tfFilter))
            ->groupBy('instrument_id', 'timeframe', 'provider', 'source', 'is_demo', 'is_completed', 'quality_status')
            ->orderBy('instrument_id')
            ->orderBy('timeframe')
            ->get();

        $groupReport = [];
        foreach ($groupedRows as $row) {
            $inst = $instrumentMap->get($row->instrument_id);
            $groupReport[] = [
                'symbol' => $inst?->symbol ?? ('#'.$row->instrument_id),
                'timeframe' => (string) $row->timeframe,
                'provider' => (string) ($row->provider ?? 'null'),
                'source' => (string) ($row->source ?? 'null'),
                'is_demo' => (bool) $row->is_demo,
                'is_completed' => (bool) $row->is_completed,
                'quality_status' => (string) ($row->quality_status ?? 'null'),
                'count' => (int) $row->candle_count,
                'earliest_ist' => (string) $row->earliest_candle_time,
                'latest_ist' => (string) $row->latest_candle_time,
                'latest_end_ist' => $row->latest_candle_end_time ? (string) $row->latest_candle_end_time : 'null',
            ];
        }

        $targetTimeframes = $tfFilter !== '' ? [$tfFilter] : ['15m', '1d'];
        $eligibilityMatrix = [];
        $nowIst = $calendarService->nowIst();

        foreach ($instruments as $inst) {
            foreach ($targetTimeframes as $tf) {
                $candles = MarketCandle::query()
                    ->where('instrument_id', $inst->id)
                    ->where('timeframe', $tf)
                    ->orderBy('candle_time')
                    ->get();

                $genuineTotal = $candles->where('is_demo', false)->count();
                $genuineCompleted = $candles->where('is_demo', false)->where('is_completed', true)->count();
                $genuineValidCompleted = $candles->filter(
                    fn (MarketCandle $c): bool => ! $c->is_demo && $c->is_completed && strtoupper((string) ($c->quality_status ?: 'VALID')) === 'VALID'
                );
                $genuineIncomplete = $candles->where('is_demo', false)->where('is_completed', false)->count();
                $genuineBadQuality = $candles->filter(
                    fn (MarketCandle $c): bool => ! $c->is_demo && strtoupper((string) ($c->quality_status ?: 'VALID')) !== 'VALID'
                )->count();
                $demoTotal = $candles->where('is_demo', true)->count();

                $calendarEligible = $genuineValidCompleted->filter(
                    fn (MarketCandle $c): bool => $calendarService->isCandleCompleted(
                        candleTime: $c->candle_time,
                        timeframe: $tf,
                        asOf: $nowIst,
                        candleEndTime: $c->candle_end_time,
                        isDemo: false
                    )
                )->count();

                $latestValid = $genuineValidCompleted->last();
                $latestRejection = MarketDataQualityLog::query()
                    ->where('instrument_id', $inst->id)
                    ->where('timeframe', $tf)
                    ->latest('id')
                    ->first();

                $reasons = [];
                if (empty($inst->provider_instrument_id)) {
                    $reasons[] = 'Missing provider_instrument_id mapping';
                }
                if ($genuineTotal === 0) {
                    $reasons[] = $demoTotal > 0
                        ? sprintf('Only %d demo_simulated candle(s) exist; 0 genuine Upstox candles stored', $demoTotal)
                        : '0 candles stored (run Historical Candle Backfill)';
                } else {
                    if ($genuineIncomplete > 0) {
                        $reasons[] = sprintf('%d genuine candle(s) excluded because is_completed=0', $genuineIncomplete);
                    }
                    if ($genuineBadQuality > 0) {
                        $reasons[] = sprintf('%d genuine candle(s) excluded because quality_status!=VALID', $genuineBadQuality);
                    }
                    if ($calendarEligible < $genuineValidCompleted->count()) {
                        $reasons[] = sprintf(
                            '%d stored completed candle(s) fail calendar completion check at %s IST',
                            $genuineValidCompleted->count() - $calendarEligible,
                            $nowIst->format('Y-m-d H:i:s')
                        );
                    }
                    if ($calendarEligible < $maxStrategyWarmup) {
                        $reasons[] = sprintf(
                            'Below warmup threshold: have %d eligible bars, need >= %d',
                            $calendarEligible,
                            $maxStrategyWarmup
                        );
                    }
                }

                $eligible = empty($inst->provider_instrument_id) === false && $calendarEligible >= $maxStrategyWarmup;

                $eligibilityMatrix[] = [
                    'symbol' => $inst->symbol,
                    'provider_key' => $inst->provider_instrument_id ?: 'UNMAPPED',
                    'timeframe' => $tf,
                    'genuine_total' => $genuineTotal,
                    'genuine_completed_valid' => $genuineValidCompleted->count(),
                    'calendar_eligible' => $calendarEligible,
                    'demo_total' => $demoTotal,
                    'latest_eligible_ist' => $latestValid?->candle_time?->format('Y-m-d H:i:s') ?? 'NONE',
                    'status' => $eligible ? 'ELIGIBLE' : 'EXCLUDED',
                    'exclusion_reason' => $eligible
                        ? sprintf('ELIGIBLE (%d bars >= %d warmup; latest %s IST)', $calendarEligible, $maxStrategyWarmup, $latestValid?->candle_time?->format('Y-m-d H:i:s') ?? 'N/A')
                        : implode('; ', $reasons),
                    'latest_quality_log' => $latestRejection
                        ? sprintf('[%s] %s', $latestRejection->rejection_code, $latestRejection->reason)
                        : 'None',
                ];
            }
        }

        if ($this->option('json')) {
            $this->line(json_encode([
                'connection' => DB::getDefaultConnection(),
                'checked_at_ist' => Carbon::now($tz)->format('Y-m-d H:i:s \I\S\T'),
                'strategy_warmups' => $strategyWarmups,
                'min_required_bars' => $maxStrategyWarmup,
                'grouped_candles' => $groupReport,
                'eligibility_matrix' => $eligibilityMatrix,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Market Candle Read-Only Diagnostic | DB: %s | Checked At: %s | Required Warmup Bars: %d',
            DB::getDefaultConnection(),
            Carbon::now($tz)->format('d M Y, H:i:s \I\S\T'),
            $maxStrategyWarmup
        ));

        if ($groupReport !== []) {
            $this->newLine();
            $this->info('1. Stored Candle Breakdown (market_candles grouped counts):');
            $this->table(
                ['Symbol', 'TF', 'Provider', 'Source', 'Demo?', 'Completed?', 'Quality', 'Count', 'Earliest (IST)', 'Latest (IST)'],
                array_map(fn (array $r): array => [
                    $r['symbol'],
                    $r['timeframe'],
                    $r['provider'],
                    $r['source'],
                    $r['is_demo'] ? 'YES' : 'NO',
                    $r['is_completed'] ? 'YES' : 'NO',
                    $r['quality_status'],
                    $r['count'],
                    $r['earliest_ist'],
                    $r['latest_ist'],
                ], $groupReport)
            );
        } else {
            $this->warn('No rows found in market_candles for active watchlist instruments.');
        }

        $this->newLine();
        $this->info('2. Watchlist Strategy & Readiness Eligibility Matrix:');
        $this->table(
            ['Symbol', 'TF', 'Provider Key', 'Genuine Valid', 'Calendar Ready', 'Demo', 'Status', 'Exact Eligibility / Exclusion Reason'],
            array_map(fn (array $m): array => [
                $m['symbol'],
                $m['timeframe'],
                $m['provider_key'],
                $m['genuine_completed_valid'],
                $m['calendar_eligible'],
                $m['demo_total'],
                $m['status'],
                $m['exclusion_reason'],
            ], $eligibilityMatrix)
        );

        return self::SUCCESS;
    }
}
