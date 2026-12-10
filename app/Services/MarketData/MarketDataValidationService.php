<?php

namespace App\Services\MarketData;

use App\Models\Instrument;
use App\Models\MarketDataQualityLog;
use Carbon\Carbon;

class MarketDataValidationService
{
    public const VALID_REJECTION_CODES = [
        'PROVIDER_DISCONNECTED',
        'TOKEN_EXPIRED',
        'RATE_LIMIT_EXCEEDED',
        'INVALID_MARKET_DATA',
        'STALE_MARKET_DATA',
        'INCOMPLETE_CANDLE',
        'INSUFFICIENT_HISTORY',
        'MARKET_CLOSED',
        'SYMBOL_MAPPING_MISSING',
        'DATA_ENTITLEMENT_REQUIRED',
    ];

    /**
     * Validate a batch of normalized provider OHLCV candles, separating accepted vs rejected bars.
     *
     * @param  array<int, array<string, mixed>>  $rawCandles
     * @return array{valid: array<int, array<string, mixed>>, rejected: int}
     */
    public function validateCandles(
        string $providerCode,
        Instrument $instrument,
        string $timeframe,
        array $rawCandles,
    ): array {
        $tz = (string) config('trading.timezone', 'Asia/Kolkata');
        $nowIst = Carbon::now($tz);
        $valid = [];
        $seenTimes = [];
        $rejected = 0;

        foreach ($rawCandles as $bar) {
            if (! is_array($bar) || ! isset($bar['candle_time'], $bar['open'], $bar['high'], $bar['low'], $bar['close'])) {
                $this->recordQualityIssue($providerCode, $instrument, $timeframe, 'INVALID_MARKET_DATA', 'Missing required OHLC candle fields.', $bar);
                $rejected++;

                continue;
            }

            try {
                $openTime = Carbon::parse((string) $bar['candle_time'], $tz);
                $endTime = isset($bar['candle_end_time']) && $bar['candle_end_time'] !== null
                    ? Carbon::parse((string) $bar['candle_end_time'], $tz)
                    : null;
            } catch (\Throwable) {
                $this->recordQualityIssue($providerCode, $instrument, $timeframe, 'INVALID_MARKET_DATA', 'Corrupted candle timestamp.', $bar);
                $rejected++;

                continue;
            }

            $key = $openTime->format('Y-m-d H:i:s');
            if (isset($seenTimes[$key])) {
                $rejected++;

                continue;
            }
            $seenTimes[$key] = true;

            $open = (float) $bar['open'];
            $high = (float) $bar['high'];
            $low = (float) $bar['low'];
            $close = (float) $bar['close'];
            $volume = (int) ($bar['volume'] ?? 0);
            $isCompleted = (bool) ($bar['is_completed'] ?? true);

            if (
                $open <= 0.0 || $high <= 0.0 || $low <= 0.0 || $close <= 0.0
                || $high < $low || $high < max($open, $close) || $low > min($open, $close)
                || $volume < 0
            ) {
                $this->recordQualityIssue(
                    $providerCode,
                    $instrument,
                    $timeframe,
                    'INVALID_MARKET_DATA',
                    sprintf('Invalid OHLC/volume integrity at %s.', $key),
                    $bar
                );
                $rejected++;

                continue;
            }

            if ($isCompleted && ($openTime->gt($nowIst) || ($endTime !== null && $endTime->gt($nowIst)))) {
                $this->recordQualityIssue(
                    $providerCode,
                    $instrument,
                    $timeframe,
                    'INCOMPLETE_CANDLE',
                    sprintf('Completed candle end timestamp (%s) is in the future.', ($endTime ?? $openTime)->format('Y-m-d H:i:s')),
                    $bar
                );
                $rejected++;

                continue;
            }

            if (! $isCompleted) {
                $this->recordQualityIssue(
                    $providerCode,
                    $instrument,
                    $timeframe,
                    'INCOMPLETE_CANDLE',
                    sprintf('Unfinished candle at %s excluded.', $key),
                    $bar
                );
                $rejected++;

                continue;
            }

            $valid[] = [
                'candle_time' => $key,
                'candle_end_time' => $endTime?->format('Y-m-d H:i:s'),
                'open' => round($open, 4),
                'high' => round($high, 4),
                'low' => round($low, 4),
                'close' => round($close, 4),
                'volume' => $volume,
                'is_completed' => true,
                'is_adjusted' => (bool) ($bar['is_adjusted'] ?? false),
                'adjustment_factor' => isset($bar['adjustment_factor']) ? (float) $bar['adjustment_factor'] : null,
            ];
        }

        usort($valid, fn (array $a, array $b): int => strcmp($a['candle_time'], $b['candle_time']));

        return [
            'valid' => $valid,
            'rejected' => $rejected,
        ];
    }

    /**
     * Validate a normalized market quote and classify freshness cleanly.
     *
     * @param  array<string, mixed>  $quote
     * @return array{ok: bool, rejection_code: ?string, freshness_status: string, reason: ?string}
     */
    public function validateQuote(string $providerCode, Instrument $instrument, array $quote): array
    {
        $lastPrice = (float) ($quote['last_price'] ?? 0.0);
        if ($lastPrice <= 0.0) {
            $this->recordQualityIssue($providerCode, $instrument, null, 'INVALID_MARKET_DATA', 'Quote last_price must be positive.', $quote);

            return [
                'ok' => false,
                'rejection_code' => 'INVALID_MARKET_DATA',
                'freshness_status' => 'UNAVAILABLE',
                'reason' => 'Quote price missing or non-positive.',
            ];
        }

        $tz = (string) config('trading.timezone', 'Asia/Kolkata');
        $now = Carbon::now($tz);
        $exchTs = null;

        if (! empty($quote['exchange_timestamp'])) {
            try {
                $exchTs = Carbon::parse((string) $quote['exchange_timestamp'], $tz);
            } catch (\Throwable) {
                $this->recordQualityIssue($providerCode, $instrument, null, 'INVALID_MARKET_DATA', 'Malformed quote exchange timestamp.', $quote);

                return [
                    'ok' => false,
                    'rejection_code' => 'INVALID_MARKET_DATA',
                    'freshness_status' => 'UNAVAILABLE',
                    'reason' => 'Malformed exchange timestamp.',
                ];
            }
        }

        $maxAgeSeconds = max(10, (int) config('trading.market_data.max_quote_age_seconds', 120));
        $delayedSeconds = max(5, (int) config('trading.market_data.delayed_quote_threshold_seconds', 30));

        if ($exchTs !== null) {
            $ageSeconds = (int) $exchTs->diffInSeconds($now, false);
            if ($ageSeconds > $maxAgeSeconds) {
                $this->recordQualityIssue(
                    $providerCode,
                    $instrument,
                    null,
                    'STALE_MARKET_DATA',
                    sprintf('Quote timestamp is %d seconds old (> max %ds).', $ageSeconds, $maxAgeSeconds),
                    $quote
                );

                return [
                    'ok' => true, // Persisted cleanly with STALE marker so UI displays exact staleness without faking REALTIME
                    'rejection_code' => 'STALE_MARKET_DATA',
                    'freshness_status' => 'STALE',
                    'reason' => sprintf('Quote is %d seconds old.', $ageSeconds),
                ];
            }

            $freshness = $ageSeconds <= $delayedSeconds ? 'REALTIME' : 'DELAYED';

            return [
                'ok' => true,
                'rejection_code' => null,
                'freshness_status' => $freshness,
                'reason' => null,
            ];
        }

        return [
            'ok' => true,
            'rejection_code' => null,
            'freshness_status' => 'DELAYED',
            'reason' => 'Exchange timestamp absent; conservatively marked DELAYED.',
        ];
    }

    public function recordQualityIssue(
        string $providerCode,
        ?Instrument $instrument,
        ?string $timeframe,
        string $rejectionCode,
        string $reason,
        mixed $rawPayload = null,
    ): MarketDataQualityLog {
        $sanitized = $this->sanitizePayload($rawPayload);

        return MarketDataQualityLog::query()->create([
            'provider_code' => $providerCode,
            'instrument_id' => $instrument?->id,
            'symbol' => $instrument?->symbol,
            'timeframe' => $timeframe,
            'rejection_code' => $rejectionCode,
            'reason' => $reason,
            'sanitized_payload' => $sanitized,
            'detected_at' => Carbon::now(),
        ]);
    }

    /**
     * Strip sensitive credential keys before writing quality logs.
     *
     * @return array<string, mixed>|null
     */
    private function sanitizePayload(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $redactedKeys = ['secret', 'access_token', 'refresh_token', 'client_secret', 'password', 'authorization', 'token'];
        $out = [];
        foreach ($raw as $k => $v) {
            if (in_array(strtolower((string) $k), $redactedKeys, true)) {
                $out[$k] = '[REDACTED]';
            } elseif (is_array($v)) {
                $out[$k] = $this->sanitizePayload($v);
            } else {
                $out[$k] = $v;
            }
        }

        return $out;
    }
}
