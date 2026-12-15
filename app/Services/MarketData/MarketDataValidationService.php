<?php

namespace App\Services\MarketData;

use App\Models\Instrument;
use App\Models\MarketQuote;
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
        $maxBarMovePct = (float) config('trading.market_data.max_bar_move_pct', 35.0);
        $valid = [];
        $seenTimes = [];
        $rejected = 0;
        $formingSkipped = 0;
        $prevClose = null;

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

            $rawOpen = $bar['open'] ?? null;
            $rawHigh = $bar['high'] ?? null;
            $rawLow = $bar['low'] ?? null;
            $rawClose = $bar['close'] ?? null;
            $rawVol = $bar['volume'] ?? null;

            if (
                ! is_numeric($rawOpen) || ! is_numeric($rawHigh) || ! is_numeric($rawLow) || ! is_numeric($rawClose) || ! is_numeric($rawVol)
            ) {
                $this->recordQualityIssue($providerCode, $instrument, $timeframe, 'INVALID_MARKET_DATA', sprintf('Non-numeric OHLCV at %s.', $key), $bar);
                $rejected++;

                continue;
            }

            $open = (float) $rawOpen;
            $high = (float) $rawHigh;
            $low = (float) $rawLow;
            $close = (float) $rawClose;
            $volume = (int) $rawVol;
            $isCompleted = (bool) ($bar['is_completed'] ?? true);

            if (
                ! is_finite($open) || ! is_finite($high) || ! is_finite($low) || ! is_finite($close)
                || $open <= 0.0 || $high <= 0.0 || $low <= 0.0 || $close <= 0.0
                || $high < $low || $high < max($open, $close) || $low > min($open, $close)
                || ! is_finite((float) $rawVol) || (float) $rawVol < 0 || (float) $rawVol !== (float) $volume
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

            if ($prevClose !== null && $prevClose > 0.0 && $maxBarMovePct > 0.0 && ! (bool) ($bar['is_adjusted'] ?? false)) {
                $movePct = abs(($close - $prevClose) / $prevClose) * 100.0;
                if ($movePct > $maxBarMovePct) {
                    $this->recordQualityIssue(
                        $providerCode,
                        $instrument,
                        $timeframe,
                        'INVALID_MARKET_DATA',
                        sprintf('Anomalous %.2f%% bar-to-bar close jump (> %.1f%% limit) at %s.', $movePct, $maxBarMovePct, $key),
                        $bar
                    );
                    $rejected++;

                    continue;
                }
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
                if ($openTime->lte($nowIst) && $endTime !== null && $endTime->gt($nowIst)) {
                    // Normal in-progress session bar: exclude cleanly without polluting fatal quality logs.
                    $formingSkipped++;

                    continue;
                }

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

            $prevClose = $close;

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
            'forming_skipped' => $formingSkipped,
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
        $rawLast = $quote['last_price'] ?? null;
        if (! is_numeric($rawLast) || ! is_finite((float) $rawLast) || (float) $rawLast <= 0.0) {
            $this->recordQualityIssue($providerCode, $instrument, null, 'INVALID_MARKET_DATA', 'Quote last_price must be positive and finite.', $quote);

            return [
                'ok' => false,
                'rejection_code' => 'INVALID_MARKET_DATA',
                'freshness_status' => 'UNAVAILABLE',
                'reason' => 'Quote price missing, non-finite, or non-positive.',
            ];
        }

        $lastPrice = (float) $rawLast;

        $bid = isset($quote['bid_price']) && $quote['bid_price'] !== null ? (float) $quote['bid_price'] : null;
        $ask = isset($quote['ask_price']) && $quote['ask_price'] !== null ? (float) $quote['ask_price'] : null;
        if (($bid !== null && (! is_finite($bid) || $bid < 0.0)) || ($ask !== null && (! is_finite($ask) || $ask < 0.0))) {
            $this->recordQualityIssue($providerCode, $instrument, null, 'INVALID_MARKET_DATA', 'Non-finite or negative bid/ask quote price.', $quote);

            return [
                'ok' => false,
                'rejection_code' => 'INVALID_MARKET_DATA',
                'freshness_status' => 'UNAVAILABLE',
                'reason' => 'Invalid bid/ask price.',
            ];
        }
        if ($bid !== null && $ask !== null && $bid > 0.0 && $ask > 0.0 && $bid > $ask) {
            $this->recordQualityIssue($providerCode, $instrument, null, 'INVALID_MARKET_DATA', sprintf('Crossed bid/ask quote (%.4f > %.4f).', $bid, $ask), $quote);

            return [
                'ok' => false,
                'rejection_code' => 'INVALID_MARKET_DATA',
                'freshness_status' => 'UNAVAILABLE',
                'reason' => 'Bid price exceeds ask price.',
            ];
        }

        $qOpen = isset($quote['open_price']) && $quote['open_price'] !== null ? (float) $quote['open_price'] : null;
        $qHigh = isset($quote['high_price']) && $quote['high_price'] !== null ? (float) $quote['high_price'] : null;
        $qLow = isset($quote['low_price']) && $quote['low_price'] !== null ? (float) $quote['low_price'] : null;
        $qClose = isset($quote['close_price']) && $quote['close_price'] !== null ? (float) $quote['close_price'] : null;
        foreach ([$qOpen, $qHigh, $qLow, $qClose] as $qVal) {
            if ($qVal !== null && (! is_finite($qVal) || $qVal <= 0.0)) {
                $this->recordQualityIssue($providerCode, $instrument, null, 'INVALID_MARKET_DATA', 'Invalid OHLC price inside market quote.', $quote);

                return [
                    'ok' => false,
                    'rejection_code' => 'INVALID_MARKET_DATA',
                    'freshness_status' => 'UNAVAILABLE',
                    'reason' => 'Invalid quote OHLC value.',
                ];
            }
        }
        if ($qHigh !== null && $qLow !== null && $qHigh < $qLow) {
            $this->recordQualityIssue($providerCode, $instrument, null, 'INVALID_MARKET_DATA', 'Quote high_price is below low_price.', $quote);

            return [
                'ok' => false,
                'rejection_code' => 'INVALID_MARKET_DATA',
                'freshness_status' => 'UNAVAILABLE',
                'reason' => 'Quote high/low bounds inconsistent.',
            ];
        }

        if (isset($quote['volume']) && (! is_numeric($quote['volume']) || ! is_finite((float) $quote['volume']) || (float) $quote['volume'] < 0 || (float) $quote['volume'] !== (float) (int) $quote['volume'])) {
            $this->recordQualityIssue($providerCode, $instrument, null, 'INVALID_MARKET_DATA', 'Invalid quote volume rejected.', $quote);

            return [
                'ok' => false,
                'rejection_code' => 'INVALID_MARKET_DATA',
                'freshness_status' => 'UNAVAILABLE',
                'reason' => 'Invalid quote volume.',
            ];
        }

        $maxQuoteSpikePct = config('trading.market_data.max_quote_spike_pct');
        if ($maxQuoteSpikePct !== null && (float) $maxQuoteSpikePct > 0.0 && $qClose !== null && $qClose > 0.0) {
            $spikePct = abs(($lastPrice - $qClose) / $qClose) * 100.0;
            if ($spikePct > (float) $maxQuoteSpikePct) {
                $this->recordQualityIssue($providerCode, $instrument, null, 'INVALID_MARKET_DATA', sprintf('Quote spike %.2f%% vs close exceeds configured threshold.', $spikePct), $quote);

                return [
                    'ok' => false,
                    'rejection_code' => 'INVALID_MARKET_DATA',
                    'freshness_status' => 'UNAVAILABLE',
                    'reason' => 'Quote price spike exceeds configured limit.',
                ];
            }
        }

        $tz = (string) config('trading.timezone', 'Asia/Kolkata');
        $now = Carbon::now($tz);

        if (empty($quote['exchange_timestamp'])) {
            $this->recordQualityIssue($providerCode, $instrument, null, 'INVALID_MARKET_DATA', 'Quote exchange_timestamp missing; refusing to mark as valid live quote.', $quote);

            return [
                'ok' => false,
                'rejection_code' => 'INVALID_MARKET_DATA',
                'freshness_status' => 'UNAVAILABLE',
                'reason' => 'Exchange timestamp is required.',
            ];
        }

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

        if ($exchTs->gt($now)) {
            $this->recordQualityIssue($providerCode, $instrument, null, 'INVALID_MARKET_DATA', 'Quote exchange_timestamp is in the future.', $quote);

            return [
                'ok' => false,
                'rejection_code' => 'INVALID_MARKET_DATA',
                'freshness_status' => 'UNAVAILABLE',
                'reason' => 'Future exchange timestamp rejected.',
            ];
        }

        $recvAgeSeconds = 0;
        if (! empty($quote['response_received_at'])) {
            try {
                $recvTs = Carbon::parse((string) $quote['response_received_at'], $tz);
            } catch (\Throwable) {
                $this->recordQualityIssue($providerCode, $instrument, null, 'INVALID_MARKET_DATA', 'Malformed quote response_received_at timestamp.', $quote);

                return [
                    'ok' => false,
                    'rejection_code' => 'INVALID_MARKET_DATA',
                    'freshness_status' => 'UNAVAILABLE',
                    'reason' => 'Malformed response timestamp.',
                ];
            }

            if ($recvTs->gt($now)) {
                $this->recordQualityIssue($providerCode, $instrument, null, 'INVALID_MARKET_DATA', 'Quote response_received_at is in the future.', $quote);

                return [
                    'ok' => false,
                    'rejection_code' => 'INVALID_MARKET_DATA',
                    'freshness_status' => 'UNAVAILABLE',
                    'reason' => 'Future response timestamp rejected.',
                ];
            }

            $recvAgeSeconds = $recvTs->diffInSeconds($now, false);
        }

        $maxAgeSeconds = (int) config('trading.market_data.max_quote_age_seconds', 120);
        $delayedSeconds = (int) config('trading.market_data.delayed_quote_threshold_seconds', 30);
        $ageSeconds = max($exchTs->diffInSeconds($now, false), $recvAgeSeconds);
        $freshness = MarketQuote::classifyAge($ageSeconds);
        if ($freshness === 'STALE') {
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

        return [
            'ok' => true,
            'rejection_code' => $freshness === 'DELAYED' ? 'STALE_MARKET_DATA' : null,
            'freshness_status' => $freshness,
            'reason' => $freshness === 'DELAYED' ? sprintf('Quote delayed by %d seconds (> %ds realtime threshold).', $ageSeconds, $delayedSeconds) : null,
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
            } elseif (is_float($v) && ! is_finite($v)) {
                $out[$k] = is_nan($v) ? 'NAN' : ($v > 0 ? 'INF' : '-INF');
            } else {
                $out[$k] = $v;
            }
        }

        return $out;
    }
}
