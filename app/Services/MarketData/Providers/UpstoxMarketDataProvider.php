<?php

namespace App\Services\MarketData\Providers;

use App\Contracts\MarketDataProviderInterface;
use App\Models\MarketDataProviderConnection;
use App\Services\MarketData\ExchangeCalendarService;
use Carbon\Carbon;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

class UpstoxMarketDataProvider implements MarketDataProviderInterface
{
    public function __construct(
        private readonly ExchangeCalendarService $calendarService,
    ) {}

    public function providerCode(): string
    {
        return 'upstox';
    }

    public function capabilities(): array
    {
        return [
            'supports_historical' => true,
            'supports_quotes' => true,
            'supports_websocket' => false, // Shared-hosting REST mode; interface preserved for future daemon
            'supports_instrument_master' => true,
            'supported_timeframes' => ['1m', '5m', '15m', '1h', '1d'],
            'rate_limit_per_minute' => (int) config('trading.market_data.upstox.rate_limit_per_minute', 450),
            'requires_daily_reauth' => true,
            'is_read_only_market_data' => true,
        ];
    }

    public function authorizationUrl(MarketDataProviderConnection $connection, string $state, string $redirectUri): ?string
    {
        $creds = $connection->encrypted_credentials_json ?? [];
        $clientId = trim((string) ($creds['client_id'] ?? config('trading.market_data.upstox.client_id', '')));
        if ($clientId === '') {
            return null;
        }

        $baseUrl = rtrim((string) config('trading.market_data.upstox.base_url', 'https://api.upstox.com'), '/');
        $this->assertTrustedHost($baseUrl);

        return $baseUrl.'/v2/login/authorization/dialog?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'state' => $state,
        ]);
    }

    public function exchangeAuthorizationCode(MarketDataProviderConnection $connection, string $code, string $redirectUri): array
    {
        $creds = $connection->encrypted_credentials_json ?? [];
        $clientId = trim((string) ($creds['client_id'] ?? config('trading.market_data.upstox.client_id', '')));
        $clientSecret = trim((string) ($creds['client_secret'] ?? config('trading.market_data.upstox.client_secret', '')));

        if ($clientId === '' || $clientSecret === '') {
            return [
                'ok' => false,
                'access_token' => null,
                'refresh_token' => null,
                'expires_at' => null,
                'entitlement_status' => 'UNKNOWN',
                'error' => 'Upstox API client_id and client_secret must be configured before OAuth exchange.',
            ];
        }

        $baseUrl = rtrim((string) config('trading.market_data.upstox.base_url', 'https://api.upstox.com'), '/');
        $this->assertTrustedHost($baseUrl);

        try {
            $resp = Http::asForm()
                ->timeout($this->timeoutSeconds())
                ->withHeaders(['Accept' => 'application/json', 'Api-Version' => '2.0'])
                ->post($baseUrl.'/v2/login/authorization/token', [
                    'code' => $code,
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'redirect_uri' => $redirectUri,
                    'grant_type' => 'authorization_code',
                ]);

            if (! $resp->successful()) {
                return [
                    'ok' => false,
                    'access_token' => null,
                    'refresh_token' => null,
                    'expires_at' => null,
                    'entitlement_status' => 'UNKNOWN',
                    'error' => sprintf('Upstox OAuth token exchange failed (HTTP %d).', $resp->status()),
                ];
            }

            $json = $resp->json();
            $token = (string) ($json['access_token'] ?? '');
            if ($token === '') {
                return [
                    'ok' => false,
                    'access_token' => null,
                    'refresh_token' => null,
                    'expires_at' => null,
                    'entitlement_status' => 'UNKNOWN',
                    'error' => 'Upstox OAuth response did not include an access token.',
                ];
            }

            return [
                'ok' => true,
                'access_token' => $token,
                'refresh_token' => null, // Upstox tokens expire daily at ~03:30 IST
                'expires_at' => $this->nextDailyExpiryIst(),
                'entitlement_status' => 'HISTORICAL_AND_QUOTE',
                'error' => null,
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'access_token' => null,
                'refresh_token' => null,
                'expires_at' => null,
                'entitlement_status' => 'UNKNOWN',
                'error' => 'Upstox authentication request error: '.$e->getMessage(),
            ];
        }
    }

    public function validateAuthentication(MarketDataProviderConnection $connection): array
    {
        $token = $this->extractToken($connection);
        if ($token === null) {
            return [
                'ok' => false,
                'status' => 'NOT_CONNECTED',
                'rejection_code' => 'PROVIDER_DISCONNECTED',
                'message' => 'Upstox access token is missing or not connected.',
                'latency_ms' => 0,
                'entitlement_status' => 'UNKNOWN',
            ];
        }

        if ($connection->isTokenExpired()) {
            return [
                'ok' => false,
                'status' => 'TOKEN_EXPIRED',
                'rejection_code' => 'TOKEN_EXPIRED',
                'message' => 'Upstox daily access token has expired. Explicit OAuth reconnection is required.',
                'latency_ms' => 0,
                'entitlement_status' => $connection->entitlement_status ?: 'UNKNOWN',
            ];
        }

        $baseUrl = rtrim((string) config('trading.market_data.upstox.base_url', 'https://api.upstox.com'), '/');
        $this->assertTrustedHost($baseUrl);
        $started = microtime(true);

        try {
            $resp = Http::timeout($this->timeoutSeconds())
                ->withToken($token)
                ->withHeaders(['Accept' => 'application/json', 'Api-Version' => '2.0'])
                ->get($baseUrl.'/v2/user/profile');

            $latency = (int) round((microtime(true) - $started) * 1000.0);
            $mapped = $this->mapHttpFailure($resp);
            if ($mapped !== null) {
                return [
                    'ok' => false,
                    'status' => $mapped['rejection_code'] === 'TOKEN_EXPIRED' ? 'TOKEN_EXPIRED' : 'ERROR',
                    'rejection_code' => $mapped['rejection_code'],
                    'message' => $mapped['error'],
                    'latency_ms' => $latency,
                    'entitlement_status' => $connection->entitlement_status ?: 'UNKNOWN',
                ];
            }

            return [
                'ok' => true,
                'status' => 'CONNECTED',
                'rejection_code' => null,
                'message' => 'Upstox API session authenticated (read-only market data access verified).',
                'latency_ms' => $latency,
                'entitlement_status' => 'HISTORICAL_AND_QUOTE',
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'status' => 'ERROR',
                'rejection_code' => 'PROVIDER_DISCONNECTED',
                'message' => 'Connection verification failed: '.$e->getMessage(),
                'latency_ms' => (int) round((microtime(true) - $started) * 1000.0),
                'entitlement_status' => 'UNKNOWN',
            ];
        }
    }

    public function getInstrumentMaster(MarketDataProviderConnection $connection, string $exchange = 'NSE'): array
    {
        $url = (string) config('trading.market_data.upstox.instruments_url', 'https://assets.upstox.com/market-quote/instruments/exchange/NSE.json.gz');
        $this->assertTrustedHost($url);

        try {
            $resp = Http::timeout(max(20, $this->timeoutSeconds()))->get($url);
            if (! $resp->successful()) {
                return [
                    'ok' => false,
                    'rejection_code' => 'PROVIDER_DISCONNECTED',
                    'error' => sprintf('Failed to fetch NSE instrument master (HTTP %d).', $resp->status()),
                    'instruments' => [],
                ];
            }

            $body = $resp->body();
            if (str_ends_with(strtolower($url), '.gz')) {
                $decoded = @gzdecode($body);
                $body = $decoded !== false ? $decoded : $body;
            }

            $rows = json_decode($body, true);
            if (! is_array($rows)) {
                return [
                    'ok' => false,
                    'rejection_code' => 'INVALID_MARKET_DATA',
                    'error' => 'Malformed JSON payload received from NSE instrument master.',
                    'instruments' => [],
                ];
            }

            $normalized = [];
            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                if (strtoupper((string) ($row['segment'] ?? '')) !== 'NSE_EQ') {
                    continue;
                }
                if (strtoupper((string) ($row['instrument_type'] ?? 'EQ')) !== 'EQ') {
                    continue;
                }

                $symbol = strtoupper(trim((string) ($row['trading_symbol'] ?? '')));
                $key = trim((string) ($row['instrument_key'] ?? ''));
                if ($symbol === '' || $key === '') {
                    continue;
                }

                $normalized[] = [
                    'exchange' => 'NSE',
                    'symbol' => $symbol,
                    'name' => trim((string) ($row['name'] ?? $row['short_name'] ?? $symbol)),
                    'provider_instrument_id' => $key,
                    'isin' => isset($row['isin']) ? trim((string) $row['isin']) : null,
                    'instrument_type' => 'EQ',
                    'tick_size' => max(0.01, (float) ($row['tick_size'] ?? 0.05)),
                    'lot_size' => max(1, (int) ($row['lot_size'] ?? 1)),
                    'is_active' => true,
                ];
            }

            return ['ok' => true, 'rejection_code' => null, 'error' => null, 'instruments' => $normalized];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'rejection_code' => 'PROVIDER_DISCONNECTED',
                'error' => 'Instrument master fetch failed: '.$e->getMessage(),
                'instruments' => [],
            ];
        }
    }

    public function getInstrumentDetails(MarketDataProviderConnection $connection, string $providerInstrumentId): array
    {
        $quotes = $this->getMarketQuotes($connection, [$providerInstrumentId]);
        if (! $quotes['ok']) {
            return [
                'ok' => false,
                'instrument' => null,
                'rejection_code' => $quotes['rejection_code'],
                'error' => $quotes['error'],
            ];
        }

        $quote = $quotes['quotes'][$providerInstrumentId] ?? null;

        return $quote !== null
            ? ['ok' => true, 'instrument' => $quote, 'rejection_code' => null, 'error' => null]
            : ['ok' => false, 'instrument' => null, 'rejection_code' => 'SYMBOL_MAPPING_MISSING', 'error' => 'Instrument not present in provider quote response.'];
    }

    public function getMarketQuotes(MarketDataProviderConnection $connection, array $providerInstrumentIds): array
    {
        if ($providerInstrumentIds === []) {
            return ['ok' => true, 'rejection_code' => null, 'error' => null, 'quotes' => []];
        }

        $token = $this->extractToken($connection);
        if ($token === null) {
            return ['ok' => false, 'rejection_code' => 'PROVIDER_DISCONNECTED', 'error' => 'Provider is not connected.', 'quotes' => []];
        }
        if ($connection->isTokenExpired()) {
            return ['ok' => false, 'rejection_code' => 'TOKEN_EXPIRED', 'error' => 'Upstox access token expired.', 'quotes' => []];
        }

        $baseUrl = rtrim((string) config('trading.market_data.upstox.base_url', 'https://api.upstox.com'), '/');
        $this->assertTrustedHost($baseUrl);

        $quotes = [];

        foreach (array_chunk(array_values(array_unique($providerInstrumentIds)), 100) as $chunk) {
            try {
                $resp = Http::timeout($this->timeoutSeconds())
                    ->withToken($token)
                    ->withHeaders(['Accept' => 'application/json', 'Api-Version' => '2.0'])
                    ->get($baseUrl.'/v2/market-quote/quotes', [
                        'instrument_key' => implode(',', $chunk),
                    ]);

                $failure = $this->mapHttpFailure($resp);
                if ($failure !== null) {
                    return [
                        'ok' => false,
                        'rejection_code' => $failure['rejection_code'],
                        'error' => $failure['error'],
                        'quotes' => [],
                    ];
                }

                $data = $resp->json('data');
                if (! is_array($data)) {
                    return ['ok' => false, 'rejection_code' => 'INVALID_MARKET_DATA', 'error' => 'Malformed quote data response.', 'quotes' => []];
                }

                $nowIso = Carbon::now('Asia/Kolkata')->toIso8601String();
                foreach ($data as $key => $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $instrumentToken = (string) ($item['instrument_token'] ?? str_replace(':', '|', (string) $key));
                    $ohlc = is_array($item['ohlc'] ?? null) ? $item['ohlc'] : [];
                    $buyDepth = $item['depth']['buy'][0] ?? null;
                    $sellDepth = $item['depth']['sell'][0] ?? null;
                    $exchTs = $this->parseProviderTimestamp($item['timestamp'] ?? null);

                    $quotes[$instrumentToken] = [
                        'provider_instrument_id' => $instrumentToken,
                        'last_price' => (float) ($item['last_price'] ?? 0.0),
                        'open_price' => isset($ohlc['open']) ? (float) $ohlc['open'] : null,
                        'high_price' => isset($ohlc['high']) ? (float) $ohlc['high'] : null,
                        'low_price' => isset($ohlc['low']) ? (float) $ohlc['low'] : null,
                        'close_price' => isset($ohlc['close']) ? (float) $ohlc['close'] : null,
                        'volume' => max(0, (int) ($item['volume'] ?? 0)),
                        'bid_price' => is_array($buyDepth) && isset($buyDepth['price']) ? (float) $buyDepth['price'] : null,
                        'ask_price' => is_array($sellDepth) && isset($sellDepth['price']) ? (float) $sellDepth['price'] : null,
                        'bid_qty' => is_array($buyDepth) && isset($buyDepth['quantity']) ? (int) $buyDepth['quantity'] : null,
                        'ask_qty' => is_array($sellDepth) && isset($sellDepth['quantity']) ? (int) $sellDepth['quantity'] : null,
                        'market_status' => $this->calendarService->isMarketOpen() ? 'OPEN' : 'CLOSED',
                        'exchange_timestamp' => $exchTs?->toIso8601String(),
                        'provider_timestamp' => $nowIso,
                    ];
                }
            } catch (Throwable $e) {
                return [
                    'ok' => false,
                    'rejection_code' => 'PROVIDER_DISCONNECTED',
                    'error' => 'Upstox quote fetch exception: '.$e->getMessage(),
                    'quotes' => [],
                ];
            }
        }

        return ['ok' => true, 'rejection_code' => null, 'error' => null, 'quotes' => $quotes];
    }

    public function getLatestTradedPrice(MarketDataProviderConnection $connection, string $providerInstrumentId): array
    {
        $token = $this->extractToken($connection);
        if ($token === null) {
            return ['ok' => false, 'last_price' => null, 'exchange_timestamp' => null, 'rejection_code' => 'PROVIDER_DISCONNECTED', 'error' => 'Provider disconnected.'];
        }
        if ($connection->isTokenExpired()) {
            return ['ok' => false, 'last_price' => null, 'exchange_timestamp' => null, 'rejection_code' => 'TOKEN_EXPIRED', 'error' => 'Upstox token expired.'];
        }

        $baseUrl = rtrim((string) config('trading.market_data.upstox.base_url', 'https://api.upstox.com'), '/');
        $this->assertTrustedHost($baseUrl);

        try {
            $resp = Http::timeout($this->timeoutSeconds())
                ->withToken($token)
                ->withHeaders(['Accept' => 'application/json', 'Api-Version' => '2.0'])
                ->get($baseUrl.'/v2/market-quote/ltp', [
                    'instrument_key' => $providerInstrumentId,
                ]);

            $failure = $this->mapHttpFailure($resp);
            if ($failure !== null) {
                return ['ok' => false, 'last_price' => null, 'exchange_timestamp' => null, 'rejection_code' => $failure['rejection_code'], 'error' => $failure['error']];
            }

            $data = $resp->json('data');
            if (! is_array($data) || $data === []) {
                return ['ok' => false, 'last_price' => null, 'exchange_timestamp' => null, 'rejection_code' => 'SYMBOL_MAPPING_MISSING', 'error' => 'LTP missing from Upstox response.'];
            }

            $first = reset($data);

            return [
                'ok' => true,
                'last_price' => isset($first['last_price']) ? (float) $first['last_price'] : null,
                'exchange_timestamp' => Carbon::now('Asia/Kolkata')->toIso8601String(),
                'rejection_code' => null,
                'error' => null,
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'last_price' => null, 'exchange_timestamp' => null, 'rejection_code' => 'PROVIDER_DISCONNECTED', 'error' => $e->getMessage()];
        }
    }

    public function getHistoricalCandles(
        MarketDataProviderConnection $connection,
        string $providerInstrumentId,
        string $timeframe,
        Carbon $from,
        Carbon $to,
    ): array {
        $token = $this->extractToken($connection);
        if ($token === null) {
            return ['ok' => false, 'rejection_code' => 'PROVIDER_DISCONNECTED', 'error' => 'Provider disconnected.', 'candles' => []];
        }
        if ($connection->isTokenExpired()) {
            return ['ok' => false, 'rejection_code' => 'TOKEN_EXPIRED', 'error' => 'Upstox access token expired.', 'candles' => []];
        }

        $interval = match ($timeframe) {
            '1m' => '1minute',
            '5m' => '5minute',
            '15m' => '15minute',
            '1h' => '60minute',
            '1d' => 'day',
            default => null,
        };

        if ($interval === null) {
            return ['ok' => false, 'rejection_code' => 'INVALID_MARKET_DATA', 'error' => 'Unsupported Upstox timeframe: '.$timeframe, 'candles' => []];
        }

        $baseUrl = rtrim((string) config('trading.market_data.upstox.base_url', 'https://api.upstox.com'), '/');
        $this->assertTrustedHost($baseUrl);

        $tz = 'Asia/Kolkata';
        $fromDate = $from->copy()->timezone($tz)->format('Y-m-d');
        $toDate = $to->copy()->timezone($tz)->format('Y-m-d');
        $url = sprintf(
            '%s/v2/historical-candle/%s/%s/%s/%s',
            $baseUrl,
            rawurlencode($providerInstrumentId),
            $interval,
            $toDate,
            $fromDate
        );

        try {
            $resp = Http::timeout($this->timeoutSeconds())
                ->withToken($token)
                ->withHeaders(['Accept' => 'application/json', 'Api-Version' => '2.0'])
                ->get($url);

            $failure = $this->mapHttpFailure($resp);
            if ($failure !== null) {
                return [
                    'ok' => false,
                    'rejection_code' => $failure['rejection_code'],
                    'error' => $failure['error'],
                    'candles' => [],
                ];
            }

            $rawCandles = $resp->json('data.candles');
            if (! is_array($rawCandles)) {
                return ['ok' => false, 'rejection_code' => 'INVALID_MARKET_DATA', 'error' => 'Malformed historical candle structure.', 'candles' => []];
            }

            $durationMinutes = match ($timeframe) {
                '1m' => 1,
                '5m' => 5,
                '15m' => 15,
                '1h' => 60,
                default => 0,
            };
            $nowIst = Carbon::now($tz);
            $normalized = [];

            foreach (array_reverse($rawCandles) as $bar) {
                if (! is_array($bar) || count($bar) < 6) {
                    continue;
                }

                $openDt = Carbon::parse((string) $bar[0], $tz)->timezone($tz);
                $endDt = $timeframe === '1d'
                    ? $openDt->copy()->setTime(15, 30, 0)
                    : $openDt->copy()->addMinutes($durationMinutes);

                $normalized[] = [
                    'candle_time' => $openDt->format('Y-m-d H:i:s'),
                    'candle_end_time' => $endDt->format('Y-m-d H:i:s'),
                    'open' => (float) $bar[1],
                    'high' => (float) $bar[2],
                    'low' => (float) $bar[3],
                    'close' => (float) $bar[4],
                    'volume' => max(0, (int) $bar[5]),
                    'is_completed' => $endDt->lessThanOrEqualTo($nowIst),
                    'is_adjusted' => true,
                    'adjustment_factor' => null,
                ];
            }

            return ['ok' => true, 'rejection_code' => null, 'error' => null, 'candles' => $normalized];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'rejection_code' => 'PROVIDER_DISCONNECTED',
                'error' => 'Upstox historical candle error: '.$e->getMessage(),
                'candles' => [],
            ];
        }
    }

    public function getProviderHealth(?MarketDataProviderConnection $connection): array
    {
        if ($connection === null || ! $connection->is_enabled) {
            return [
                'status' => 'NOT_CONNECTED',
                'websocket_status' => 'UNAVAILABLE_ON_SHARED_HOSTING',
                'token_expired' => false,
                'last_error' => null,
            ];
        }

        $expired = $connection->isTokenExpired();

        return [
            'status' => $expired ? 'TOKEN_EXPIRED' : $connection->connection_status,
            'websocket_status' => $connection->websocket_status ?: 'REST_POLLING_ACTIVE',
            'token_expired' => $expired,
            'last_error' => $connection->last_error,
        ];
    }

    public function subscribeMarketUpdates(MarketDataProviderConnection $connection, array $providerInstrumentIds): array
    {
        return [
            'supported' => false,
            'mode' => 'REST_POLLING_FALLBACK',
            'message' => sprintf(
                'WebSocket streaming disabled on HTTP cron hosting; %d mapped instrument(s) use scheduled REST polling.',
                count($providerInstrumentIds)
            ),
        ];
    }

    private function extractToken(MarketDataProviderConnection $connection): ?string
    {
        $creds = $connection->encrypted_credentials_json ?? [];
        $token = trim((string) ($creds['access_token'] ?? ''));

        return $token !== '' ? $token : null;
    }

    private function nextDailyExpiryIst(): Carbon
    {
        $nowIst = Carbon::now('Asia/Kolkata');
        $expiry = $nowIst->copy()->setTime(3, 30, 0);
        if ($expiry->lte($nowIst)) {
            $expiry->addDay();
        }

        return $expiry;
    }

    private function parseProviderTimestamp(mixed $raw): ?Carbon
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_numeric($raw)) {
            $num = (int) $raw;

            return $num > 1000000000000
                ? Carbon::createFromTimestampMs($num, 'Asia/Kolkata')
                : Carbon::createFromTimestamp($num, 'Asia/Kolkata');
        }

        try {
            return Carbon::parse((string) $raw, 'Asia/Kolkata');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{rejection_code: string, error: string}|null
     */
    private function mapHttpFailure(Response $resp): ?array
    {
        if ($resp->successful()) {
            return null;
        }

        return match ($resp->status()) {
            401 => ['rejection_code' => 'TOKEN_EXPIRED', 'error' => 'Upstox token invalid or expired (HTTP 401).'],
            403 => ['rejection_code' => 'DATA_ENTITLEMENT_REQUIRED', 'error' => 'Upstox account lacks required data entitlement (HTTP 403).'],
            429 => ['rejection_code' => 'RATE_LIMIT_EXCEEDED', 'error' => 'Upstox API rate limit exceeded (HTTP 429).'],
            default => ['rejection_code' => 'PROVIDER_DISCONNECTED', 'error' => sprintf('Upstox API returned HTTP %d.', $resp->status())],
        };
    }

    private function assertTrustedHost(string $url): void
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! in_array($host, ['api.upstox.com', 'assets.upstox.com', 'localhost', '127.0.0.1'], true)) {
            throw new \InvalidArgumentException(sprintf('Untrusted market-data host "%s".', (string) $host));
        }
    }

    private function timeoutSeconds(): int
    {
        return max(3, (int) config('trading.market_data.upstox.timeout_seconds', 15));
    }
}
