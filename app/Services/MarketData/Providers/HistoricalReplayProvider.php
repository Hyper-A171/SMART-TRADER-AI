<?php

namespace App\Services\MarketData\Providers;

use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\MarketDataProviderConnection;
use Carbon\Carbon;

class HistoricalReplayProvider extends DemoMarketDataProvider
{
    public function providerCode(): string
    {
        return 'historical_replay';
    }

    public function getHistoricalCandles(
        MarketDataProviderConnection $connection,
        string $providerInstrumentId,
        string $timeframe,
        Carbon $from,
        Carbon $to,
    ): array {
        $symbol = preg_replace('/^(DEMO|NSE_EQ)\|/', '', $providerInstrumentId);
        $inst = Instrument::query()->where('symbol', $symbol)->first();
        if ($inst === null) {
            return ['ok' => false, 'rejection_code' => 'SYMBOL_MAPPING_MISSING', 'error' => 'Instrument missing.', 'candles' => []];
        }

        $candles = MarketCandle::query()
            ->where('instrument_id', $inst->id)
            ->where('timeframe', $timeframe)
            ->when(! $inst->is_demo_data, fn ($q) => $q->where('is_demo', false))
            ->where('candle_time', '>=', $from->format('Y-m-d H:i:s'))
            ->where('candle_time', '<=', $to->format('Y-m-d H:i:s'))
            ->orderBy('candle_time')
            ->get()
            ->map(fn (MarketCandle $c): array => [
                'candle_time' => $c->candle_time->format('Y-m-d H:i:s'),
                'candle_end_time' => $c->candle_end_time?->format('Y-m-d H:i:s'),
                'open' => (float) $c->open,
                'high' => (float) $c->high,
                'low' => (float) $c->low,
                'close' => (float) $c->close,
                'volume' => (int) $c->volume,
                'is_completed' => (bool) $c->is_completed,
                'is_adjusted' => (bool) $c->is_adjusted,
                'adjustment_factor' => $c->adjustment_factor !== null ? (float) $c->adjustment_factor : null,
            ])->all();

        return ['ok' => true, 'rejection_code' => null, 'error' => null, 'candles' => $candles];
    }
}
