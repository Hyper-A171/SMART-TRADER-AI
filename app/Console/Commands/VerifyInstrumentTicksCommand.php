<?php

namespace App\Console\Commands;

use App\Models\Instrument;
use App\Models\MarketDataProviderConnection;
use App\Services\MarketData\Providers\UpstoxMarketDataProvider;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class VerifyInstrumentTicksCommand extends Command
{
    protected $signature = 'trading:verify-ticks {--apply : Update matched Upstox tick metadata only}';

    protected $description = 'Compare mapped NSE equities with the Upstox master. Read-only by default.';

    public function handle(UpstoxMarketDataProvider $provider): int
    {
        if (! config('trading.paper_only') || config('trading.real_trading_enabled') !== false
            || ! Schema::hasColumn('instruments', 'tick_history')) {
            $this->error('Check paper-only configuration and tick history migration.');

            return self::FAILURE;
        }
        $connection = MarketDataProviderConnection::query()->where('provider_code', 'upstox')->where('is_enabled', true)->first();
        if (! $connection) {
            $this->error('No enabled Upstox connection.');

            return self::FAILURE;
        }
        $master = $provider->getInstrumentMaster($connection, 'NSE');
        if (! $master['ok'] || empty($master['instruments'])) {
            $this->error('Upstox master unavailable. No changes made.');

            return self::FAILURE;
        }
        $byKey = [];
        foreach ($master['instruments'] as $row) {
            $key = $row['provider_instrument_id'];
            $byKey[$key] = array_key_exists($key, $byKey) ? null : $row;
        }
        $apply = (bool) $this->option('apply');

        return DB::transaction(function () use ($byKey, $apply): int {
            $query = Instrument::query()->where('exchange', 'NSE')->where('provider_code', 'upstox')
                ->where('instrument_type', 'EQ')->orderBy('id');
            $stocks = ($apply ? $query->lockForUpdate() : $query)->get();
            if ($stocks->isEmpty()) {
                $this->error('No mapped Upstox equities.');

                return self::FAILURE;
            }
            $changes = [];
            $observed = now('Asia/Kolkata')->format('Y-m-d H:i:s');
            foreach ($stocks as $stock) {
                $row = $byKey[$stock->provider_instrument_id] ?? null;
                if (! $row || $row['symbol'] !== $stock->symbol || ($stock->isin && $stock->isin !== $row['isin'])
                    || ! in_array($row['tick_size'], Instrument::EQUITY_TICKS, true)) {
                    $this->error("Unverified identity or tick for {$stock->symbol}. No changes made.");

                    return self::FAILURE;
                }
                $tick = $row['tick_size'];
                $history = $stock->tick_history ?? [];
                ksort($history);
                if ($history && (float) end($history) === $tick && (float) $stock->tick_size === $tick) {
                    continue;
                }
                if ($history && array_key_last($history) >= $observed) {
                    $this->error("Conflicting observation for {$stock->symbol}. No changes made.");

                    return self::FAILURE;
                }
                $this->line("{$stock->symbol} {$stock->tick_size} -> {$tick}");
                $history[$observed] = $tick;
                $stock->fill(['tick_size' => $tick, 'tick_history' => $history]);
                $changes[] = $stock;
            }
            $this->info(sprintf('Checked %d, changes %d', $stocks->count(), count($changes)));
            if ($apply) {
                foreach ($changes as $stock) {
                    $stock->saveOrFail();
                }
            }

            return $apply || $changes === [] ? self::SUCCESS : self::FAILURE;
        });
    }
}
