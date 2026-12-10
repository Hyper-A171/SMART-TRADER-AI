<?php

namespace App\Contracts;

use App\Models\MarketDataProviderConnection;
use Carbon\Carbon;

interface MarketDataProviderInterface
{
    public function providerCode(): string;

    /**
     * @return array{
     *     supports_historical: bool,
     *     supports_quotes: bool,
     *     supports_websocket: bool,
     *     supports_instrument_master: bool,
     *     supported_timeframes: array<int, string>,
     *     rate_limit_per_minute: int,
     *     requires_daily_reauth: bool,
     *     is_read_only_market_data: bool
     * }
     */
    public function capabilities(): array;

    public function authorizationUrl(MarketDataProviderConnection $connection, string $state, string $redirectUri): ?string;

    /**
     * @return array{
     *     ok: bool,
     *     access_token: ?string,
     *     refresh_token: ?string,
     *     expires_at: ?Carbon,
     *     entitlement_status: string,
     *     error: ?string
     * }
     */
    public function exchangeAuthorizationCode(MarketDataProviderConnection $connection, string $code, string $redirectUri): array;

    /**
     * Validate current stored authentication/token health without touching order endpoints.
     *
     * @return array{ok: bool, status: string, rejection_code: ?string, message: string, latency_ms: int, entitlement_status: string}
     */
    public function validateAuthentication(MarketDataProviderConnection $connection): array;

    /**
     * Fetch normalized authorized instrument master entries (NSE EQ).
     *
     * @return array{
     *     ok: bool,
     *     rejection_code: ?string,
     *     error: ?string,
     *     instruments: array<int, array{
     *         exchange: string,
     *         symbol: string,
     *         name: string,
     *         provider_instrument_id: string,
     *         isin: ?string,
     *         instrument_type: string,
     *         tick_size: float,
     *         lot_size: int,
     *         is_active: bool
     *     }>
     * }
     */
    public function getInstrumentMaster(MarketDataProviderConnection $connection, string $exchange = 'NSE'): array;

    /**
     * @return array{ok: bool, instrument: ?array<string, mixed>, rejection_code: ?string, error: ?string}
     */
    public function getInstrumentDetails(MarketDataProviderConnection $connection, string $providerInstrumentId): array;

    /**
     * Fetch normalized market quotes keyed by provider_instrument_id.
     *
     * @param  array<int, string>  $providerInstrumentIds
     * @return array{
     *     ok: bool,
     *     rejection_code: ?string,
     *     error: ?string,
     *     quotes: array<string, array{
     *         provider_instrument_id: string,
     *         last_price: float,
     *         open_price: ?float,
     *         high_price: ?float,
     *         low_price: ?float,
     *         close_price: ?float,
     *         volume: int,
     *         bid_price: ?float,
     *         ask_price: ?float,
     *         bid_qty: ?int,
     *         ask_qty: ?int,
     *         market_status: string,
     *         exchange_timestamp: ?string,
     *         provider_timestamp: ?string
     *     }>
     * }
     */
    public function getMarketQuotes(MarketDataProviderConnection $connection, array $providerInstrumentIds): array;

    /**
     * @return array{ok: bool, last_price: ?float, exchange_timestamp: ?string, rejection_code: ?string, error: ?string}
     */
    public function getLatestTradedPrice(MarketDataProviderConnection $connection, string $providerInstrumentId): array;

    /**
     * Fetch normalized OHLCV candles sorted chronologically.
     *
     * @return array{
     *     ok: bool,
     *     rejection_code: ?string,
     *     error: ?string,
     *     candles: array<int, array{
     *         candle_time: string,
     *         candle_end_time: ?string,
     *         open: float,
     *         high: float,
     *         low: float,
     *         close: float,
     *         volume: int,
     *         is_completed: bool,
     *         is_adjusted: bool,
     *         adjustment_factor: ?float
     *     }>
     * }
     */
    public function getHistoricalCandles(
        MarketDataProviderConnection $connection,
        string $providerInstrumentId,
        string $timeframe,
        Carbon $from,
        Carbon $to,
    ): array;

    /**
     * @return array{status: string, websocket_status: string, token_expired: bool, last_error: ?string}
     */
    public function getProviderHealth(?MarketDataProviderConnection $connection): array;

    /**
     * @param  array<int, string>  $providerInstrumentIds
     * @return array{supported: bool, mode: string, message: string}
     */
    public function subscribeMarketUpdates(MarketDataProviderConnection $connection, array $providerInstrumentIds): array;
}
