<?php

namespace App\Services\MarketData\Providers;

use App\Contracts\MarketDataProviderInterface;
use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\MarketDataProviderConnection;
use Carbon\Carbon;

class DemoMarketDataProvider implements MarketDataProviderInterface
{
    public function providerCode(): string
    {
        return 'demo';
    }

    public function capabilities(): array
    {
        return [
            'supports_historical' => true,
            'supports_quotes' => true,
            'supports_websocket' => false,
            'supports_instrument_master' => true,
            'supported_timeframes' => ['1m', '5m', '15m', '1h', '1d'],
            'rate_limit_per_minute' => 1000,
            'requires_daily_reauth' => false,
            'is_read_only_market_data' => true,
        ];
    }

    public function authorizationUrl(MarketDataProviderConnection $connection, string $state, string $redirectUri): ?string
    {
        return null;
    }

    public function exchangeAuthorizationCode(MarketDataProviderConnection $connection, string $code, string $redirectUri): array
    {
        return [
            'ok' => true,
            'access_token' => 'demo-simulated',
            'refresh_token' => null,
            'expires_at' => null,
            'entitlement_status' => 'DEMO_SIMULATED',
            'error' => null,
        ];
    }

    public function validateAuthentication(MarketDataProviderConnection $connection): array
    {
        return [
            'ok' => true,
            'status' => 'CONNECTED',
            'rejection_code' => null,
            'message' => 'Simulated Demo Provider active (NOT real NSE data).',
            'latency_ms' => 1,
            'entitlement_status' => 'DEMO_SIMULATED',
        ];
    }

    public function getInstrumentMaster(MarketDataProviderConnection $connection, string $exchange = 'NSE'): array
    {
        $rows = Instrument::query()
            ->where('exchange', $exchange)
            ->where('is_demo_data', true)
            ->get()
            ->map(fn (Instrument $inst): array => [
                'exchange' => $inst->exchange,
                'symbol' => $inst->symbol,
                'name' => $inst->name,
                'provider_instrument_id' => 'DEMO|'.$inst->symbol,
                'isin' => $inst->isin,
                'instrument_type' => $inst->instrument_type ?: 'EQ',
                'tick_size' => (float) $inst->tick_size,
                'lot_size' => (int) $inst->lot_size,
                'is_active' => (bool) $inst->is_active,
            ])->all();

        return ['ok' => true, 'rejection_code' => null, 'error' => null, 'instruments' => $rows];
    }

    public function getInstrumentDetails(MarketDataProviderConnection $connection, string $providerInstrumentId): array
    {
        $symbol = str_replace('DEMO|', '', $providerInstrumentId);
        $inst = Instrument::query()->where('symbol', $symbol)->where('is_demo_data', true)->first();

        return $inst === null
            ? ['ok' => false, 'instrument' => null, 'rejection_code' => 'SYMBOL_MAPPING_MISSING', 'error' => 'Demo instrument not found.']
            : ['ok' => true, 'instrument' => $inst->toArray(), 'rejection_code' => null, 'error' => null];
    }

    public function getMarketQuotes(MarketDataProviderConnection $connection, array $providerInstrumentIds): array
    {
        $quotes = [];
        foreach ($providerInstrumentIds as $pid) {
            $symbol = str_replace('DEMO|', '', $pid);
            $inst = Instrument::query()->where('symbol', $symbol)->where('is_demo_data', true)->first();
            if ($inst === null || (float) $inst->last_price <= 0.0) {
                continue;
            }

            $ts = Carbon::now('Asia/Kolkata')->toIso8601String();
            $quotes[$pid] = [
                'provider_instrument_id' => $pid,
                'last_price' => (float) $inst->last_price,
                'open_price' => (float) ($inst->previous_close ?? $inst->last_price),
                'high_price' => (float) $inst->last_price,
                'low_price' => (float) $inst->last_price,
                'close_price' => (float) ($inst->previous_close ?? $inst->last_price),
                'volume' => 0,
                'bid_price' => null,
                'ask_price' => null,
                'bid_qty' => null,
                'ask_qty' => null,
                'market_status' => 'SIMULATED',
                'exchange_timestamp' => $ts,
                'provider_timestamp' => $ts,
            ];
        }

        return ['ok' => true, 'rejection_code' => null, 'error' => null, 'quotes' => $quotes];
    }

    public function getLatestTradedPrice(MarketDataProviderConnection $connection, string $providerInstrumentId): array
    {
        $res = $this->getMarketQuotes($connection, [$providerInstrumentId]);
        $q = $res['quotes'][$providerInstrumentId] ?? null;

        return $q !== null
            ? ['ok' => true, 'last_price' => $q['last_price'], 'exchange_timestamp' => $q['exchange_timestamp'], 'rejection_code' => null, 'error' => null]
            : ['ok' => false, 'last_price' => null, 'exchange_timestamp' => null, 'rejection_code' => 'SYMBOL_MAPPING_MISSING', 'error' => 'Demo quote unavailable.'];
    }

    public function getHistoricalCandles(
        MarketDataProviderConnection $connection,
        string $providerInstrumentId,
        string $timeframe,
        Carbon $from,
        Carbon $to,
    ): array {
        $symbol = str_replace('DEMO|', '', $providerInstrumentId);
        $inst = Instrument::query()->where('symbol', $symbol)->where('is_demo_data', true)->first();
        if ($inst === null) {
            return ['ok' => false, 'rejection_code' => 'SYMBOL_MAPPING_MISSING', 'error' => 'Demo instrument missing.', 'candles' => []];
        }

        $candles = MarketCandle::query()
            ->where('instrument_id', $inst->id)
            ->where('timeframe', $timeframe)
            ->where('is_demo', true)
            ->whereBetween('candle_time', [$from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')])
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
                'is_adjusted' => false,
                'adjustment_factor' => null,
            ])->all();

        return ['ok' => true, 'rejection_code' => null, 'error' => null, 'candles' => $candles];
    }

    public function getProviderHealth(?MarketDataProviderConnection $connection): array
    {
        return [
            'status' => 'SIMULATED',
            'websocket_status' => 'NOT_APPLICABLE',
            'token_expired' => false,
            'last_error' => null,
        ];
    }

    public function subscribeMarketUpdates(MarketDataProviderConnection $connection, array $providerInstrumentIds): array
    {
        return ['supported' => false, 'mode' => 'DEMO_STATIC', 'message' => 'Demo mode reads static local candles.'];
    }
}
