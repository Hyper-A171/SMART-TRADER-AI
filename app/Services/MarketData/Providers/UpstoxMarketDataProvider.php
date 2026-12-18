<?php

namespace App\Services\MarketData\Providers;

use App\Contracts\MarketDataProviderInterface;
use App\Models\MarketDataProviderConnection;
use App\Services\MarketData\ExchangeCalendarService;
use Carbon\Carbon;
use Illuminate\Http\Client\RequestException;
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
            'supports_analytics_token' => true,
            'supported_auth_modes' => ['analytics_token', 'oauth2', 'token'],
            'supported_timeframes' => ['1m', '5m', '15m', '1h', '1d'],
            'rate_limit_per_minute' => (int) config('trading.market_data.upstox.rate_limit_per_minute', 450),
            'requires_daily_reauth' => false,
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
            // Use public read-only market status endpoint: works with Analytics Token without Static IP
            // and avoids unnecessary access to private profile/portfolio/order endpoints.
            $resp = $this->getWithRetry($baseUrl.'/v2/market/status/NSE', $token);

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

            $authLabel = $connection->auth_mode === 'analytics_token' ? 'Upstox Analytics Token' : 'Upstox Bearer session';
            $exchStatus = (string) ($resp->json('data.status') ?? 'VERIFIED');

            return [
                'ok' => true,
                'status' => 'CONNECTED',
                'rejection_code' => null,
                'message' => sprintf('%s verified (NSE read-only status: %s; no static IP required).', $authLabel, $exchStatus),
                'latency_ms' => $latency,
                'entitlement_status' => 'READ_ONLY_MARKET_DATA',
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

        $tmpPath = tempnam(sys_get_temp_dir(), 'upstox_nse_master_');
        if ($tmpPath === false) {
            return [
                'ok' => false,
                'rejection_code' => 'PROVIDER_DISCONNECTED',
                'error' => 'Unable to allocate temporary file for bounded-memory NSE instrument master streaming.',
                'instruments' => [],
            ];
        }

        $gzHandle = null;
        $rawHandle = null;

        try {
            $retryAttempts = max(1, (int) config('trading.market_data.retry_attempts', 2));
            $retryDelayMs = max(100, (int) config('trading.market_data.retry_backoff_ms', 400));

            $resp = Http::timeout(max(30, $this->timeoutSeconds()))
                ->retry($retryAttempts, $retryDelayMs, throw: false)
                ->withOptions(['sink' => $tmpPath])
                ->get($url);

            if (! $resp->successful()) {
                return [
                    'ok' => false,
                    'rejection_code' => 'PROVIDER_DISCONNECTED',
                    'error' => sprintf('Failed to fetch NSE instrument master (HTTP %d).', $resp->status()),
                    'instruments' => [],
                ];
            }

            if (@filesize($tmpPath) === 0 || ! is_file($tmpPath)) {
                $body = $resp->body();
                if ($body !== '') {
                    file_put_contents($tmpPath, $body);
                    unset($body);
                }
            }

            if (@filesize($tmpPath) === 0) {
                return [
                    'ok' => false,
                    'rejection_code' => 'INVALID_MARKET_DATA',
                    'error' => 'Empty payload received from NSE instrument master.',
                    'instruments' => [],
                ];
            }

            $magic = (string) @file_get_contents($tmpPath, false, null, 0, 2);
            $isGzip = $magic === "\x1f\x8b" || (str_ends_with(strtolower($url), '.gz') && $magic === "\x1f\x8b");

            $normalized = [];
            $buffer = '';
            $depth = 0;
            $inString = false;
            $escaped = false;
            $sawObject = false;

            if ($isGzip) {
                $gzHandle = @gzopen($tmpPath, 'rb');
                if ($gzHandle === false) {
                    return [
                        'ok' => false,
                        'rejection_code' => 'INVALID_MARKET_DATA',
                        'error' => 'Unable to open gzipped NSE instrument master temp stream.',
                        'instruments' => [],
                    ];
                }

                while (! gzeof($gzHandle)) {
                    $chunk = @gzread($gzHandle, 65536);
                    if (! is_string($chunk) || $chunk === '') {
                        if ($chunk === false) {
                            break;
                        }

                        continue;
                    }

                    $this->consumeInstrumentJsonChunk($chunk, $buffer, $depth, $inString, $escaped, $sawObject, $normalized);
                }
            } else {
                $rawHandle = @fopen($tmpPath, 'rb');
                if ($rawHandle === false) {
                    return [
                        'ok' => false,
                        'rejection_code' => 'INVALID_MARKET_DATA',
                        'error' => 'Unable to open NSE instrument master temp stream.',
                        'instruments' => [],
                    ];
                }

                while (! feof($rawHandle)) {
                    $chunk = @fread($rawHandle, 65536);
                    if (! is_string($chunk) || $chunk === '') {
                        if ($chunk === false) {
                            break;
                        }

                        continue;
                    }

                    $this->consumeInstrumentJsonChunk($chunk, $buffer, $depth, $inString, $escaped, $sawObject, $normalized);
                }
            }

            if (! $sawObject) {
                return [
                    'ok' => false,
                    'rejection_code' => 'INVALID_MARKET_DATA',
                    'error' => 'Malformed JSON payload received from NSE instrument master.',
                    'instruments' => [],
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
        } finally {
            if (is_resource($gzHandle)) {
                @gzclose($gzHandle);
            }
            if (is_resource($rawHandle)) {
                @fclose($rawHandle);
            }
            if (is_string($tmpPath) && file_exists($tmpPath)) {
                @unlink($tmpPath);
            }
        }
    }

    /**
     * Incrementally extract and filter top-level JSON objects from a streamed JSON array
     * without materializing ~100k non-equity Upstox records in PHP memory.
     *
     * @param  array<int, array<string, mixed>>  $normalized
     */
    private function consumeInstrumentJsonChunk(
        string $chunk,
        string &$buffer,
        int &$depth,
        bool &$inString,
        bool &$escaped,
        bool &$sawObject,
        array &$normalized,
    ): void {
        $len = strlen($chunk);
        $pos = 0;

        while ($pos < $len) {
            if ($depth === 0) {
                $openPos = strpos($chunk, '{', $pos);
                if ($openPos === false) {
                    return;
                }
                $buffer = '{';
                $depth = 1;
                $inString = false;
                $escaped = false;
                $pos = $openPos + 1;

                continue;
            }

            if ($inString) {
                if ($escaped) {
                    $buffer .= $chunk[$pos];
                    $escaped = false;
                    $pos++;

                    continue;
                }

                $span = strcspn($chunk, '"\\', $pos);
                if ($span > 0) {
                    $buffer .= substr($chunk, $pos, $span);
                    $pos += $span;
                }

                if ($pos < $len) {
                    $ch = $chunk[$pos];
                    $buffer .= $ch;
                    if ($ch === '\\') {
                        $escaped = true;
                    } elseif ($ch === '"') {
                        $inString = false;
                    }
                    $pos++;
                }

                continue;
            }

            $span = strcspn($chunk, '{}"', $pos);
            if ($span > 0) {
                $buffer .= substr($chunk, $pos, $span);
                $pos += $span;
            }

            if ($pos < $len) {
                $ch = $chunk[$pos];
                $buffer .= $ch;
                if ($ch === '"') {
                    $inString = true;
                } elseif ($ch === '{') {
                    $depth++;
                } elseif ($ch === '}') {
                    $depth--;
                    if ($depth === 0) {
                        $row = json_decode($buffer, true);
                        $buffer = '';
                        if (is_array($row)) {
                            $sawObject = true;
                            $this->appendNormalizedNseEqRow($row, $normalized);
                        }
                    }
                }
                $pos++;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, array<string, mixed>>  $normalized
     */
    private function appendNormalizedNseEqRow(array $row, array &$normalized): void
    {
        if (strtoupper((string) ($row['segment'] ?? '')) !== 'NSE_EQ') {
            return;
        }
        if (strtoupper((string) ($row['instrument_type'] ?? 'EQ')) !== 'EQ') {
            return;
        }

        $symbol = strtoupper(trim((string) ($row['trading_symbol'] ?? '')));
        $key = trim((string) ($row['instrument_key'] ?? ''));
        if ($symbol === '' || $key === '') {
            return;
        }

        $rawTick = $row['tick_size'] ?? null;
        if (! is_numeric($rawTick)) {
            return;
        }
        $tick = (float) $rawTick;
        if ($tick >= 1.0) {
            $tick /= 100;
        }
        if (! in_array($tick, \App\Models\Instrument::EQUITY_TICKS, true)) {
            return;
        }

        $normalized[] = [
            'exchange' => 'NSE',
            'symbol' => $symbol,
            'name' => trim((string) ($row['name'] ?? $row['short_name'] ?? $symbol)),
            'provider_instrument_id' => $key,
            'isin' => isset($row['isin']) ? trim((string) $row['isin']) : null,
            'instrument_type' => 'EQ',
            'tick_size' => $tick,
            'lot_size' => max(1, (int) ($row['lot_size'] ?? 1)),
            'is_active' => true,
        ];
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
                $resp = $this->getWithRetry($baseUrl.'/v2/market-quote/quotes', $token, [
                    'instrument_key' => implode(',', $chunk),
                ]);

                $failure = $this->mapHttpFailure($resp);
                if ($failure !== null) {
                    return [
                        'ok' => false,
                        'rejection_code' => $failure['rejection_code'],
                        'error' => $failure['error'],
                        'rate_limit' => $failure['rate_limit'] ?? null,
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
                        'volume' => $item['volume'] ?? null,
                        'bid_price' => is_array($buyDepth) && isset($buyDepth['price']) ? (float) $buyDepth['price'] : null,
                        'ask_price' => is_array($sellDepth) && isset($sellDepth['price']) ? (float) $sellDepth['price'] : null,
                        'bid_qty' => is_array($buyDepth) && isset($buyDepth['quantity']) ? (int) $buyDepth['quantity'] : null,
                        'ask_qty' => is_array($sellDepth) && isset($sellDepth['quantity']) ? (int) $sellDepth['quantity'] : null,
                        'market_status' => $this->calendarService->isMarketOpen() ? 'OPEN' : 'CLOSED',
                        'exchange_timestamp' => $exchTs?->toIso8601String(),
                        'provider_timestamp' => null,
                        'response_received_at' => $nowIso,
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
            $useV3 = (bool) config('trading.market_data.upstox.use_v3_endpoints', true);
            $endpoint = $useV3 ? '/v3/market-quote/ltp' : '/v2/market-quote/ltp';
            $resp = $this->getWithRetry($baseUrl.$endpoint, $token, ['instrument_key' => $providerInstrumentId]);

            if ($useV3 && in_array($resp->status(), [404, 410], true)) {
                $resp = $this->getWithRetry($baseUrl.'/v2/market-quote/ltp', $token, ['instrument_key' => $providerInstrumentId]);
            }

            $failure = $this->mapHttpFailure($resp);
            if ($failure !== null) {
                return ['ok' => false, 'last_price' => null, 'exchange_timestamp' => null, 'rejection_code' => $failure['rejection_code'], 'error' => $failure['error']];
            }

            $data = $resp->json('data');
            if (! is_array($data) || $data === []) {
                return ['ok' => false, 'last_price' => null, 'exchange_timestamp' => null, 'rejection_code' => 'SYMBOL_MAPPING_MISSING', 'error' => 'LTP missing from Upstox response.'];
            }

            $first = reset($data);
            $exchTs = $this->parseProviderTimestamp(is_array($first) ? ($first['ltt'] ?? $first['timestamp'] ?? null) : null);

            return [
                'ok' => true,
                'last_price' => is_array($first) && isset($first['last_price']) ? (float) $first['last_price'] : null,
                'exchange_timestamp' => $exchTs?->toIso8601String(),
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

        $v3Map = match ($timeframe) {
            '1m' => ['unit' => 'minutes', 'interval' => '1', 'minutes' => 1],
            '5m' => ['unit' => 'minutes', 'interval' => '5', 'minutes' => 5],
            '15m' => ['unit' => 'minutes', 'interval' => '15', 'minutes' => 15],
            '1h' => ['unit' => 'hours', 'interval' => '1', 'minutes' => 60],
            '1d' => ['unit' => 'days', 'interval' => '1', 'minutes' => 0],
            default => null,
        };

        $v2Interval = match ($timeframe) {
            '1m' => '1minute',
            '5m' => '5minute',
            '15m' => '15minute',
            '1h' => '60minute',
            '1d' => 'day',
            default => null,
        };

        if ($v3Map === null || $v2Interval === null) {
            return ['ok' => false, 'rejection_code' => 'INVALID_MARKET_DATA', 'error' => 'Unsupported Upstox timeframe: '.$timeframe, 'candles' => []];
        }

        $baseUrl = rtrim((string) config('trading.market_data.upstox.base_url', 'https://api.upstox.com'), '/');
        $this->assertTrustedHost($baseUrl);

        $tz = 'Asia/Kolkata';
        $fromIst = $from->copy()->timezone($tz)->startOfDay();
        $toIst = $to->copy()->timezone($tz);
        if ($toIst->lt($fromIst)) {
            $toIst = $fromIst->copy();
        }

        $maxChunkDays = match ($timeframe) {
            '1m' => 5,
            '5m' => 15,
            '15m' => 30,
            '1h' => 90,
            default => 365,
        };

        $useV3 = (bool) config('trading.market_data.upstox.use_v3_endpoints', true);
        $normalizedByTime = [];
        $nowIst = Carbon::now($tz);
        $lastRateLimit = null;

        try {
            $cursorFrom = $fromIst->copy();
            $toDate = $toIst->format('Y-m-d');

            while ($cursorFrom->lte($toIst)) {
                $cursorTo = $cursorFrom->copy()->addDays($maxChunkDays - 1)->endOfDay();
                if ($cursorTo->gt($toIst)) {
                    $cursorTo = $toIst->copy();
                }

                $chunkFromDate = $cursorFrom->format('Y-m-d');
                $chunkToDate = $cursorTo->format('Y-m-d');

                $v3Url = sprintf(
                    '%s/v3/historical-candle/%s/%s/%s/%s/%s',
                    $baseUrl,
                    rawurlencode($providerInstrumentId),
                    $v3Map['unit'],
                    $v3Map['interval'],
                    $chunkToDate,
                    $chunkFromDate
                );
                $v2Url = sprintf(
                    '%s/v2/historical-candle/%s/%s/%s/%s',
                    $baseUrl,
                    rawurlencode($providerInstrumentId),
                    $v2Interval,
                    $chunkToDate,
                    $chunkFromDate
                );

                $resp = $this->getWithRetry($useV3 ? $v3Url : $v2Url, $token);
                if ($useV3 && in_array($resp->status(), [404, 410], true)) {
                    $resp = $this->getWithRetry($v2Url, $token);
                }

                $lastRateLimit = $this->extractRateLimitMeta($resp) ?? $lastRateLimit;
                $failure = $this->mapHttpFailure($resp);
                if ($failure !== null) {
                    return [
                        'ok' => false,
                        'rejection_code' => $failure['rejection_code'],
                        'error' => $failure['error'],
                        'rate_limit' => $failure['rate_limit'] ?? $lastRateLimit,
                        'candles' => [],
                    ];
                }

                $rawCandles = $resp->json('data.candles');
                if (! is_array($rawCandles)) {
                    return ['ok' => false, 'rejection_code' => 'INVALID_MARKET_DATA', 'error' => 'Malformed historical candle structure.', 'rate_limit' => $lastRateLimit, 'candles' => []];
                }

                $this->normalizeCandleRows($rawCandles, $timeframe, $v3Map['minutes'], $tz, $nowIst, $normalizedByTime);
                $cursorFrom = $cursorTo->copy()->addDay()->startOfDay();
            }

            // Supplement current-session intraday completed bars when requested date reaches today.
            $todayIst = $nowIst->format('Y-m-d');
            if ($timeframe !== '1d' && $toDate >= $todayIst && $useV3) {
                $intradayUrl = sprintf(
                    '%s/v3/historical-candle/intraday/%s/%s/%s',
                    $baseUrl,
                    rawurlencode($providerInstrumentId),
                    $v3Map['unit'],
                    $v3Map['interval']
                );
                $intradayResp = $this->getWithRetry($intradayUrl, $token);
                if ($intradayResp->successful() && is_array($intradayResp->json('data.candles'))) {
                    $this->normalizeCandleRows($intradayResp->json('data.candles'), $timeframe, $v3Map['minutes'], $tz, $nowIst, $normalizedByTime);
                }
            }

            ksort($normalizedByTime);

            return [
                'ok' => true,
                'rejection_code' => null,
                'error' => null,
                'rate_limit' => $lastRateLimit,
                'candles' => array_values($normalizedByTime),
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'rejection_code' => 'PROVIDER_DISCONNECTED',
                'error' => 'Upstox historical candle error: '.$e->getMessage(),
                'rate_limit' => $lastRateLimit,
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

    /**
     * Fetch exchange market status (public read-only endpoint, no static IP needed).
     *
     * @return array{ok: bool, data: array<string, mixed>|null, rejection_code: ?string, error: ?string}
     */
    public function getMarketStatus(MarketDataProviderConnection $connection, string $exchange = 'NSE'): array
    {
        return $this->fetchSimpleMarketInfo($connection, '/v2/market/status/'.rawurlencode(strtoupper($exchange)));
    }

    /**
     * Fetch official NSE/BSE market holidays calendar.
     *
     * @return array{ok: bool, data: array<string, mixed>|null, rejection_code: ?string, error: ?string}
     */
    public function getMarketHolidays(MarketDataProviderConnection $connection): array
    {
        return $this->fetchSimpleMarketInfo($connection, '/v2/market/holidays');
    }

    /**
     * Fetch exchange session timings for a given date (YYYY-MM-DD).
     *
     * @return array{ok: bool, data: array<string, mixed>|null, rejection_code: ?string, error: ?string}
     */
    public function getMarketTimings(MarketDataProviderConnection $connection, string $date): array
    {
        return $this->fetchSimpleMarketInfo($connection, '/v2/market/timings/'.rawurlencode($date));
    }

    /**
     * @return array{ok: bool, data: array<string, mixed>|null, rejection_code: ?string, error: ?string}
     */
    private function fetchSimpleMarketInfo(MarketDataProviderConnection $connection, string $path): array
    {
        $token = $this->extractToken($connection);
        if ($token === null) {
            return ['ok' => false, 'data' => null, 'rejection_code' => 'PROVIDER_DISCONNECTED', 'error' => 'Provider is not connected.'];
        }
        if ($connection->isTokenExpired()) {
            return ['ok' => false, 'data' => null, 'rejection_code' => 'TOKEN_EXPIRED', 'error' => 'Upstox token expired.'];
        }

        $baseUrl = rtrim((string) config('trading.market_data.upstox.base_url', 'https://api.upstox.com'), '/');
        $this->assertTrustedHost($baseUrl);

        try {
            $resp = $this->getWithRetry($baseUrl.$path, $token);
            $failure = $this->mapHttpFailure($resp);
            if ($failure !== null) {
                return ['ok' => false, 'data' => null, 'rejection_code' => $failure['rejection_code'], 'error' => $failure['error']];
            }

            $data = $resp->json('data');

            return ['ok' => true, 'data' => is_array($data) ? $data : [], 'rejection_code' => null, 'error' => null];
        } catch (Throwable $e) {
            return ['ok' => false, 'data' => null, 'rejection_code' => 'PROVIDER_DISCONNECTED', 'error' => $e->getMessage()];
        }
    }

    /**
     * Execute read-only Upstox GET with conservative exponential backoff on transient failures.
     *
     * @param  array<string, mixed>  $query
     */
    private function getWithRetry(string $url, string $token, array $query = []): Response
    {
        $attempts = max(1, (int) config('trading.market_data.retry_attempts', 2));
        $backoffMs = max(100, (int) config('trading.market_data.retry_backoff_ms', 400));

        return Http::timeout($this->timeoutSeconds())
            ->retry($attempts, fn (int $attempt): int => $backoffMs * $attempt, function (Throwable $e): bool {
                // Only retry connection timeouts/exceptions cleanly; handle HTTP status explicitly via mapHttpFailure.
                return ! ($e instanceof RequestException);
            }, throw: false)
            ->withToken($token)
            ->withHeaders(['Accept' => 'application/json', 'Api-Version' => '2.0'])
            ->get($url, $query);
    }

    /**
     * @param  array<int, mixed>  $rawCandles
     * @param  array<string, array<string, mixed>>  $target
     */
    private function normalizeCandleRows(
        array $rawCandles,
        string $timeframe,
        int $durationMinutes,
        string $tz,
        Carbon $nowIst,
        array &$target,
    ): void {
        foreach (array_reverse($rawCandles) as $bar) {
            if (! is_array($bar) || count($bar) < 6) {
                continue;
            }

            $openDt = Carbon::parse((string) $bar[0], $tz)->timezone($tz);
            $endDt = $timeframe === '1d'
                ? $openDt->copy()->setTime(15, 30, 0)
                : $openDt->copy()->addMinutes($durationMinutes);

            $key = $openDt->format('Y-m-d H:i:s');
            $target[$key] = [
                'candle_time' => $key,
                'candle_end_time' => $endDt->format('Y-m-d H:i:s'),
                'open' => (float) $bar[1],
                'high' => (float) $bar[2],
                'low' => (float) $bar[3],
                'close' => (float) $bar[4],
                'volume' => $bar[5],
                'is_completed' => $endDt->lessThanOrEqualTo($nowIst),
                'is_adjusted' => false,
                'adjustment_factor' => null,
            ];
        }
    }

    private function extractToken(MarketDataProviderConnection $connection): ?string
    {
        $creds = $connection->encrypted_credentials_json ?? [];
        if ($connection->auth_mode === 'analytics_token') {
            $token = trim((string) ($creds['analytics_token'] ?? $creds['access_token'] ?? ''));
        } else {
            $token = trim((string) ($creds['access_token'] ?? $creds['analytics_token'] ?? ''));
        }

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
     * @return array{rejection_code: string, error: string, rate_limit?: ?array<string, mixed>}|null
     */
    private function mapHttpFailure(Response $resp): ?array
    {
        if ($resp->successful()) {
            return null;
        }

        return match ($resp->status()) {
            401 => ['rejection_code' => 'TOKEN_EXPIRED', 'error' => 'Upstox token invalid or expired (HTTP 401).'],
            403 => ['rejection_code' => 'DATA_ENTITLEMENT_REQUIRED', 'error' => 'Upstox account lacks required data entitlement (HTTP 403).'],
            429 => [
                'rejection_code' => 'RATE_LIMIT_EXCEEDED',
                'error' => 'Upstox API rate limit exceeded (HTTP 429).',
                'rate_limit' => $this->extractRateLimitMeta($resp),
            ],
            default => ['rejection_code' => 'PROVIDER_DISCONNECTED', 'error' => sprintf('Upstox API returned HTTP %d.', $resp->status())],
        };
    }

    /**
     * @return array{remaining: ?int, reset_after_seconds: ?int}|null
     */
    private function extractRateLimitMeta(Response $resp): ?array
    {
        $remainingRaw = $resp->header('X-RateLimit-Remaining');
        $retryAfterRaw = $resp->header('Retry-After');
        $resetRaw = $resp->header('X-RateLimit-Reset');

        if ($remainingRaw === '' && $retryAfterRaw === '' && $resetRaw === '') {
            return null;
        }

        $remaining = is_numeric($remainingRaw) ? (int) $remainingRaw : null;
        $retryAfter = null;
        if (is_numeric($retryAfterRaw)) {
            $retryAfter = max(5, min(300, (int) $retryAfterRaw));
        } elseif (is_numeric($resetRaw)) {
            $resetVal = (int) $resetRaw;
            $retryAfter = $resetVal > 1000000000
                ? max(5, min(300, $resetVal - time()))
                : max(5, min(300, $resetVal));
        }

        return [
            'remaining' => $remaining,
            'reset_after_seconds' => $retryAfter,
        ];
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
