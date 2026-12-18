<?php

namespace App\Services\MarketData;

use Carbon\Carbon;
use Throwable;

class ExchangeCalendarService
{
    public function timezone(): string
    {
        return (string) config('trading.timezone', 'Asia/Kolkata');
    }

    public function toCanonicalUtc(?Carbon $at = null): Carbon
    {
        return $at !== null ? $at->copy()->utc() : Carbon::now('UTC');
    }

    /**
     * Interpret a stored market_candles datetime (recorded in NSE Asia/Kolkata exchange time)
     * and convert it explicitly into canonical UTC.
     */
    public function candleTimeToUtc(Carbon|string $candleTime, ?string $sourceTz = null): Carbon
    {
        $tz = $sourceTz ?? $this->timezone();
        $naive = $candleTime instanceof Carbon ? $candleTime->format('Y-m-d H:i:s') : (string) $candleTime;

        return Carbon::createFromFormat('Y-m-d H:i:s', $naive, $tz)->utc();
    }

    /**
     * Convert any canonical UTC (or zoned) timestamp into the Asia/Kolkata formatted query boundary
     * expected by market_candles.candle_time without modifying existing DB storage.
     */
    public function utcToCandleQueryString(Carbon $at): string
    {
        return $at->copy()->timezone($this->timezone())->format('Y-m-d H:i:s');
    }

    public function nowIst(?Carbon $at = null): Carbon
    {
        $tz = $this->timezone();
        if (! $this->isValidTimezone($tz)) {
            $tz = 'Asia/Kolkata';
        }

        return $at !== null ? $at->copy()->timezone($tz) : Carbon::now($tz);
    }

    /**
     * Inspect current NSE session status, handling pre-open, open trading, square-off windows,
     * post-close, overnight closed, weekends, holidays, exceptional sessions, and fail-safe unavailability.
     *
     * @return array{
     *     status: string,
     *     session_phase: string,
     *     is_open: bool,
     *     is_pre_open: bool,
     *     is_holiday: bool,
     *     is_weekend: bool,
     *     is_exceptional_session: bool,
     *     is_session_available: bool,
     *     allow_new_intraday: bool,
     *     is_square_off_window: bool,
     *     reason: string,
     *     ist_time: string,
     *     open_time: string,
     *     close_time: string,
     *     pre_open_time: string,
     *     next_open_at: string,
     *     next_open_iso: ?string,
     *     next_open_display: string,
     *     next_session_label: string
     * }
     */
    public function sessionDetails(?Carbon $at = null): array
    {
        $tz = $this->timezone();
        $defaultPreOpen = (string) config('trading.nse_calendar.pre_open_time', '09:00');
        $defaultOpen = (string) config('trading.nse_calendar.open_time', '09:15');
        $defaultClose = (string) config('trading.nse_calendar.close_time', '15:30');
        $defaultNoNewEntry = (string) config('trading.nse_calendar.intraday_no_new_entry_after', '15:00');
        $defaultSquareOff = (string) config('trading.nse_calendar.intraday_square_off_at', '15:15');

        if ((bool) config('trading.nse_calendar.calendar_unavailable', false) || ! $this->isValidTimezone($tz)) {
            return $this->unavailableSessionPayload($at, $defaultOpen, $defaultClose, $defaultPreOpen);
        }

        try {
            $ist = $this->nowIst($at);
            $dateKey = $ist->format('Y-m-d');
            $hhmm = $ist->format('H:i');

            $enforce = (bool) config('trading.nse_calendar.enforce_market_hours', true);
            $holidays = (array) config('trading.nse_calendar.holidays', []);
            $exceptional = (array) config('trading.nse_calendar.exceptional_sessions', []);

            $isExceptional = array_key_exists($dateKey, $exceptional) && is_array($exceptional[$dateKey]);
            $sessionCfg = $isExceptional ? $exceptional[$dateKey] : [];

            $openTime = (string) ($sessionCfg['open'] ?? $defaultOpen);
            $closeTime = (string) ($sessionCfg['close'] ?? $defaultClose);
            $noNewEntryTime = (string) ($sessionCfg['no_new_entry'] ?? $defaultNoNewEntry);
            $squareOffTime = (string) ($sessionCfg['square_off'] ?? $defaultSquareOff);
            $preOpenTime = $isExceptional
                ? (string) ($sessionCfg['pre_open'] ?? $this->derivePreOpenTime($openTime))
                : $defaultPreOpen;

            if (
                $this->parseTime($openTime) === null
                || $this->parseTime($closeTime) === null
                || $this->parseTime($preOpenTime) === null
                || $this->parseTime($noNewEntryTime) === null
                || $this->parseTime($squareOffTime) === null
                || $openTime >= $closeTime
            ) {
                return $this->unavailableSessionPayload($at, $openTime, $closeTime, $preOpenTime);
            }

            $isHoliday = ! $isExceptional && array_key_exists($dateKey, $holidays);
            $isWeekend = ! $isExceptional && $ist->isWeekend();

            $nextSession = $this->findNextOpenSession($ist);
            $nextOpen = $nextSession['open_at'];
            $nextOpenAt = $nextOpen->format('Y-m-d H:i:s T');
            $nextOpenIso = $nextOpen->toIso8601String();
            $nextOpenDisplay = $nextOpen->format('d M Y, H:i T');
            $nextSessionLabel = $nextSession['label'];

            if ($isHoliday) {
                $holidayName = (string) $holidays[$dateKey];

                return [
                    'status' => 'MARKET_CLOSED',
                    'session_phase' => 'HOLIDAY',
                    'is_open' => false,
                    'is_pre_open' => false,
                    'is_holiday' => true,
                    'is_weekend' => false,
                    'is_exceptional_session' => false,
                    'is_session_available' => true,
                    'allow_new_intraday' => false,
                    'is_square_off_window' => false,
                    'reason' => sprintf('NSE closed for exchange holiday: %s (%s). Next session: %s.', $holidayName, $dateKey, $nextOpenDisplay),
                    'ist_time' => $ist->format('Y-m-d H:i:s T'),
                    'open_time' => $openTime,
                    'close_time' => $closeTime,
                    'pre_open_time' => $preOpenTime,
                    'next_open_at' => $nextOpenAt,
                    'next_open_iso' => $nextOpenIso,
                    'next_open_display' => $nextOpenDisplay,
                    'next_session_label' => $nextSessionLabel,
                ];
            }

            if ($isWeekend) {
                return [
                    'status' => 'MARKET_CLOSED',
                    'session_phase' => 'WEEKEND',
                    'is_open' => false,
                    'is_pre_open' => false,
                    'is_holiday' => false,
                    'is_weekend' => true,
                    'is_exceptional_session' => false,
                    'is_session_available' => true,
                    'allow_new_intraday' => false,
                    'is_square_off_window' => false,
                    'reason' => sprintf('NSE closed on weekend (%s). Next session: %s.', $ist->format('l'), $nextOpenDisplay),
                    'ist_time' => $ist->format('Y-m-d H:i:s T'),
                    'open_time' => $openTime,
                    'close_time' => $closeTime,
                    'pre_open_time' => $preOpenTime,
                    'next_open_at' => $nextOpenAt,
                    'next_open_iso' => $nextOpenIso,
                    'next_open_display' => $nextOpenDisplay,
                    'next_session_label' => $nextSessionLabel,
                ];
            }

            $withinHours = $hhmm >= $openTime && $hhmm < $closeTime;
            $isOpen = ! $enforce || $withinHours;

            if (! $isOpen) {
                $isPreOpen = $hhmm >= $preOpenTime && $hhmm < $openTime;
                $phase = match (true) {
                    $isPreOpen => 'PRE_OPEN',
                    $hhmm < $preOpenTime => 'OVERNIGHT_CLOSED',
                    default => 'POST_CLOSE',
                };
                $status = $isPreOpen ? 'PRE_OPEN' : 'MARKET_CLOSED';
                $reason = $isPreOpen
                    ? sprintf('NSE pre-open session (%s-%s IST); regular trading opens at %s IST.', $preOpenTime, $openTime, $openTime)
                    : sprintf('NSE %s outside session hours (%s-%s IST). Next session: %s.', $phase, $openTime, $closeTime, $nextOpenDisplay);

                return [
                    'status' => $status,
                    'session_phase' => $phase,
                    'is_open' => false,
                    'is_pre_open' => $isPreOpen,
                    'is_holiday' => false,
                    'is_weekend' => false,
                    'is_exceptional_session' => $isExceptional,
                    'is_session_available' => true,
                    'allow_new_intraday' => false,
                    'is_square_off_window' => false,
                    'reason' => $reason,
                    'ist_time' => $ist->format('Y-m-d H:i:s T'),
                    'open_time' => $openTime,
                    'close_time' => $closeTime,
                    'pre_open_time' => $preOpenTime,
                    'next_open_at' => $nextOpenAt,
                    'next_open_iso' => $nextOpenIso,
                    'next_open_display' => $nextOpenDisplay,
                    'next_session_label' => $nextSessionLabel,
                ];
            }

            $allowNewIntraday = ! $enforce || ($hhmm < $noNewEntryTime);
            $isSquareOffWindow = $withinHours && $hhmm >= $squareOffTime && $hhmm < $closeTime;

            $label = $isExceptional
                ? sprintf('Exceptional NSE session open (%s: %s-%s IST).', (string) ($sessionCfg['label'] ?? 'Special Session'), $openTime, $closeTime)
                : sprintf('NSE market open (%s-%s IST).', $openTime, $closeTime);

            if ($isSquareOffWindow) {
                $label .= sprintf(' Intraday automatic square-off window active (>= %s IST).', $squareOffTime);
            } elseif (! $allowNewIntraday) {
                $label .= sprintf(' New intraday entries paused (>= %s IST).', $noNewEntryTime);
            }

            return [
                'status' => $isSquareOffWindow ? 'SQUARE_OFF_WINDOW' : 'OPEN',
                'session_phase' => $isSquareOffWindow
                    ? 'SQUARE_OFF_WINDOW'
                    : ($allowNewIntraday ? 'CONTINUOUS_TRADING' : 'NO_NEW_INTRADAY_ENTRY'),
                'is_open' => true,
                'is_pre_open' => false,
                'is_holiday' => false,
                'is_weekend' => false,
                'is_exceptional_session' => $isExceptional,
                'is_session_available' => true,
                'allow_new_intraday' => $allowNewIntraday,
                'is_square_off_window' => $isSquareOffWindow,
                'reason' => $label,
                'ist_time' => $ist->format('Y-m-d H:i:s T'),
                'open_time' => $openTime,
                'close_time' => $closeTime,
                'pre_open_time' => $preOpenTime,
                'next_open_at' => $nextOpenAt,
                'next_open_iso' => $nextOpenIso,
                'next_open_display' => $nextOpenDisplay,
                'next_session_label' => $nextSessionLabel,
            ];
        } catch (Throwable) {
            return $this->unavailableSessionPayload($at, $defaultOpen, $defaultClose, $defaultPreOpen);
        }
    }

    public function latestCompletedDailyDate(Carbon $asOf): ?string
    {
        $day = $this->nowIst($asOf);
        for ($i = 0; $i < 31; $i++) {
            if ($this->isDailySessionCompleted($day)) {
                return $day->toDateString();
            }
            $day->subDay()->endOfDay();
        }

        return null;
    }

    public function isMarketOpen(?Carbon $at = null): bool
    {
        return $this->sessionDetails($at)['is_open'];
    }

    public function isPreOpen(?Carbon $at = null): bool
    {
        return $this->sessionDetails($at)['is_pre_open'];
    }

    public function isNewIntradayEntryAllowed(?Carbon $at = null): bool
    {
        $details = $this->sessionDetails($at);

        return $details['is_open'] && $details['allow_new_intraday'];
    }

    public function isIntradaySquareOffWindow(?Carbon $at = null): bool
    {
        return $this->sessionDetails($at)['is_square_off_window'];
    }

    public function isTradingDay(?Carbon $at = null): bool
    {
        $ist = $this->nowIst($at);
        $dateKey = $ist->format('Y-m-d');
        $exceptional = (array) config('trading.nse_calendar.exceptional_sessions', []);
        if (array_key_exists($dateKey, $exceptional) && is_array($exceptional[$dateKey])) {
            return true;
        }

        $holidays = (array) config('trading.nse_calendar.holidays', []);
        if ($ist->isWeekend() || array_key_exists($dateKey, $holidays)) {
            return false;
        }

        return true;
    }

    /**
     * Confirm whether the exchange day's completed daily candle is post-close + delay ready.
     */
    public function isDailySessionCompleted(?Carbon $at = null): bool
    {
        $ist = $this->nowIst($at);
        if (! $this->isTradingDay($ist)) {
            return false;
        }

        $dateKey = $ist->format('Y-m-d');
        $exceptional = (array) config('trading.nse_calendar.exceptional_sessions', []);
        $defaultClose = (string) config('trading.nse_calendar.close_time', '15:30');
        $closeTime = (string) ($exceptional[$dateKey]['close'] ?? $defaultClose);
        $parsedClose = $this->parseTime($closeTime);
        if ($parsedClose === null) {
            return false;
        }
        [$closeHour, $closeMinute] = $parsedClose;

        $delayMinutes = max(0, (int) config('trading.nse_calendar.post_close_delay_minutes', 10));
        $readyAt = $ist->copy()->setTime($closeHour, $closeMinute, 0)->addMinutes($delayMinutes);

        return $ist->greaterThanOrEqualTo($readyAt);
    }

    /**
     * Determine whether an OHLC candle has completed cleanly relative to the evaluation timestamp.
     */
    public function isCandleCompleted(
        Carbon $candleTime,
        string $timeframe,
        ?Carbon $asOf = null,
        ?Carbon $candleEndTime = null,
        bool $isDemo = true,
    ): bool {
        $istAsOf = $this->nowIst($asOf);
        $tz = $this->timezone();
        $barOpen = Carbon::createFromFormat('Y-m-d H:i:s', $candleTime->format('Y-m-d H:i:s'), $tz);

        if (! $isDemo && $timeframe === '1d' && $barOpen->isSameDay($istAsOf) && ! $this->isDailySessionCompleted($istAsOf)) {
            return false;
        }

        if ($candleEndTime !== null) {
            $barEnd = Carbon::createFromFormat('Y-m-d H:i:s', $candleEndTime->format('Y-m-d H:i:s'), $tz);

            return $barEnd->lessThanOrEqualTo($istAsOf);
        }

        if ($isDemo) {
            return $barOpen->lessThanOrEqualTo($istAsOf);
        }

        if ($timeframe === '1d') {
            if ($barOpen->format('Y-m-d') === $istAsOf->format('Y-m-d')) {
                return $this->isDailySessionCompleted($istAsOf);
            }

            return $barOpen->startOfDay()->lt($istAsOf->copy()->startOfDay());
        }

        $durationMinutes = match ($timeframe) {
            '1m' => 1,
            '5m' => 5,
            '15m' => 15,
            '1h' => 60,
            default => 15,
        };

        return $barOpen->copy()->addMinutes($durationMinutes)->lessThanOrEqualTo($istAsOf);
    }

    /**
     * Find the closing timestamp of the next valid NSE trading session (for next-session signal expiry).
     */
    public function nextTradingSessionClose(?Carbon $from = null): Carbon
    {
        $ist = $this->nowIst($from);
        $next = $this->findNextOpenSession($ist);

        return $next['close_at'];
    }

    /**
     * Compute the next eligible scanner execution timestamp aligned with NSE trading sessions.
     */
    public function nextEligibleScannerRunAt(?Carbon $at = null, string $timeframe = '15m'): ?Carbon
    {
        $details = $this->sessionDetails($at);
        if (! ($details['is_session_available'] ?? false)) {
            return null;
        }

        $ist = $this->nowIst($at);
        if ($timeframe === '1d') {
            $dailyScanTime = (string) config('trading.automation.daily_scan_time_ist', '15:40');
            $parsedDaily = $this->parseTime($dailyScanTime) ?? [15, 42];
            $candidate = $ist->copy()->setTime($parsedDaily[0], $parsedDaily[1], 0);
            if ($this->isTradingDay($ist) && $ist->lt($candidate)) {
                return $candidate;
            }

            $nextOpen = $this->findNextOpenSession($ist)['open_at'];

            return $nextOpen->copy()->setTime($parsedDaily[0], $parsedDaily[1], 0);
        }

        if ($details['is_open']) {
            return $this->nextQuarterHourCronTick($ist->copy()->addMinute());
        }

        if ($details['next_open_iso'] === null) {
            return null;
        }

        $nextOpen = Carbon::parse($details['next_open_iso'])->timezone($ist->getTimezone());

        return $this->nextQuarterHourCronTick($nextOpen);
    }

    /**
     * @return array{open_at: Carbon, close_at: Carbon, label: string, is_exceptional: bool}
     */
    private function findNextOpenSession(Carbon $ist): array
    {
        $defaultOpen = (string) config('trading.nse_calendar.open_time', '09:15');
        $defaultClose = (string) config('trading.nse_calendar.close_time', '15:30');
        $exceptional = (array) config('trading.nse_calendar.exceptional_sessions', []);
        $holidays = (array) config('trading.nse_calendar.holidays', []);
        $candidate = $ist->copy();

        for ($offset = 0; $offset < 31; $offset++) {
            $day = $candidate->copy()->addDays($offset);
            $dateKey = $day->format('Y-m-d');

            $isEx = array_key_exists($dateKey, $exceptional) && is_array($exceptional[$dateKey]);
            if (! $isEx && ($day->isWeekend() || array_key_exists($dateKey, $holidays))) {
                continue;
            }

            $openTime = (string) ($exceptional[$dateKey]['open'] ?? $defaultOpen);
            $closeTime = (string) ($exceptional[$dateKey]['close'] ?? $defaultClose);
            $parsedOpen = $this->parseTime($openTime);
            $parsedClose = $this->parseTime($closeTime);
            if ($parsedOpen === null || $parsedClose === null) {
                continue;
            }

            $openDt = $day->copy()->setTime($parsedOpen[0], $parsedOpen[1], 0);
            $closeDt = $day->copy()->setTime($parsedClose[0], $parsedClose[1], 0);

            if ($openDt->gt($ist)) {
                return [
                    'open_at' => $openDt,
                    'close_at' => $closeDt,
                    'label' => $isEx
                        ? (string) ($exceptional[$dateKey]['label'] ?? 'Special NSE Session')
                        : 'Regular NSE Session',
                    'is_exceptional' => $isEx,
                ];
            }
        }

        $fallbackOpen = $ist->copy()->addDay()->setTime(9, 15, 0);

        return [
            'open_at' => $fallbackOpen,
            'close_at' => $fallbackOpen->copy()->setTime(15, 30, 0),
            'label' => 'Regular NSE Session',
            'is_exceptional' => false,
        ];
    }

    private function nextQuarterHourCronTick(Carbon $from): Carbon
    {
        $cursor = $from->copy()->second(0);
        for ($m = 0; $m < 60; $m++) {
            $minute = (int) $cursor->minute;
            if (in_array($minute, [2, 17, 32, 47], true) && $cursor->gte($from)) {
                return $cursor;
            }
            $cursor->addMinute();
        }

        return $from->copy()->addMinutes(15);
    }

    private function derivePreOpenTime(string $openTime): string
    {
        $parsed = $this->parseTime($openTime);
        if ($parsed === null) {
            return '09:00';
        }

        return Carbon::createFromTime($parsed[0], $parsed[1], 0, 'Asia/Kolkata')
            ->subMinutes(15)
            ->format('H:i');
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private function parseTime(string $hhmm): ?array
    {
        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $hhmm) !== 1) {
            return null;
        }

        [$hour, $minute] = array_map('intval', explode(':', $hhmm));

        return [$hour, $minute];
    }

    private function isValidTimezone(string $tz): bool
    {
        return $tz !== '' && in_array($tz, timezone_identifiers_list(), true);
    }

    /**
     * @return array{
     *     status: string,
     *     session_phase: string,
     *     is_open: bool,
     *     is_pre_open: bool,
     *     is_holiday: bool,
     *     is_weekend: bool,
     *     is_exceptional_session: bool,
     *     is_session_available: bool,
     *     allow_new_intraday: bool,
     *     is_square_off_window: bool,
     *     reason: string,
     *     ist_time: string,
     *     open_time: string,
     *     close_time: string,
     *     pre_open_time: string,
     *     next_open_at: string,
     *     next_open_iso: ?string,
     *     next_open_display: string,
     *     next_session_label: string
     * }
     */
    private function unavailableSessionPayload(?Carbon $at, string $openTime, string $closeTime, string $preOpenTime): array
    {
        $safeIst = ($at !== null ? $at->copy() : Carbon::now('Asia/Kolkata'))->timezone('Asia/Kolkata');

        return [
            'status' => 'SESSION_UNAVAILABLE',
            'session_phase' => 'UNAVAILABLE',
            'is_open' => false,
            'is_pre_open' => false,
            'is_holiday' => false,
            'is_weekend' => false,
            'is_exceptional_session' => false,
            'is_session_available' => false,
            'allow_new_intraday' => false,
            'is_square_off_window' => false,
            'reason' => 'Market session information unavailable; new entry scanning paused fail-safely.',
            'ist_time' => $safeIst->format('Y-m-d H:i:s T'),
            'open_time' => $openTime,
            'close_time' => $closeTime,
            'pre_open_time' => $preOpenTime,
            'next_open_at' => 'Unavailable',
            'next_open_iso' => null,
            'next_open_display' => 'Unavailable',
            'next_session_label' => 'Session Unavailable',
        ];
    }
}
