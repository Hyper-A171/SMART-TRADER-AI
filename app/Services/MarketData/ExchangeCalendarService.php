<?php

namespace App\Services\MarketData;

use Carbon\Carbon;

class ExchangeCalendarService
{
    public function timezone(): string
    {
        return (string) config('trading.timezone', 'Asia/Kolkata');
    }

    public function nowIst(?Carbon $at = null): Carbon
    {
        $tz = $this->timezone();

        return $at !== null ? $at->copy()->timezone($tz) : Carbon::now($tz);
    }

    /**
     * Inspect current NSE session status, handling weekends, holidays, exceptional sessions,
     * intraday entry cutoffs (15:00 IST), and square-off windows (15:15-15:30 IST).
     *
     * @return array{
     *     status: string,
     *     is_open: bool,
     *     is_holiday: bool,
     *     is_weekend: bool,
     *     is_exceptional_session: bool,
     *     allow_new_intraday: bool,
     *     is_square_off_window: bool,
     *     reason: string,
     *     ist_time: string,
     *     open_time: string,
     *     close_time: string,
     *     next_open_at: string
     * }
     */
    public function sessionDetails(?Carbon $at = null): array
    {
        $ist = $this->nowIst($at);
        $dateKey = $ist->format('Y-m-d');
        $hhmm = $ist->format('H:i');

        $enforce = (bool) config('trading.nse_calendar.enforce_market_hours', true);
        $holidays = (array) config('trading.nse_calendar.holidays', []);
        $exceptional = (array) config('trading.nse_calendar.exceptional_sessions', []);

        $defaultOpen = (string) config('trading.nse_calendar.open_time', '09:15');
        $defaultClose = (string) config('trading.nse_calendar.close_time', '15:30');
        $defaultNoNewEntry = (string) config('trading.nse_calendar.intraday_no_new_entry_after', '15:00');
        $defaultSquareOff = (string) config('trading.nse_calendar.intraday_square_off_at', '15:15');

        $isExceptional = array_key_exists($dateKey, $exceptional) && is_array($exceptional[$dateKey]);
        $sessionCfg = $isExceptional ? $exceptional[$dateKey] : [];

        $openTime = (string) ($sessionCfg['open'] ?? $defaultOpen);
        $closeTime = (string) ($sessionCfg['close'] ?? $defaultClose);
        $noNewEntryTime = (string) ($sessionCfg['no_new_entry'] ?? $defaultNoNewEntry);
        $squareOffTime = (string) ($sessionCfg['square_off'] ?? $defaultSquareOff);

        $isHoliday = ! $isExceptional && array_key_exists($dateKey, $holidays);
        $isWeekend = ! $isExceptional && $ist->isWeekend();

        $nextOpen = $this->findNextOpenAt($ist);

        if ($isHoliday) {
            $holidayName = (string) $holidays[$dateKey];

            return [
                'status' => 'MARKET_CLOSED',
                'is_open' => false,
                'is_holiday' => true,
                'is_weekend' => false,
                'is_exceptional_session' => false,
                'allow_new_intraday' => false,
                'is_square_off_window' => false,
                'reason' => sprintf('NSE closed for exchange holiday: %s (%s).', $holidayName, $dateKey),
                'ist_time' => $ist->format('Y-m-d H:i:s T'),
                'open_time' => $openTime,
                'close_time' => $closeTime,
                'next_open_at' => $nextOpen->format('Y-m-d H:i:s T'),
            ];
        }

        if ($isWeekend) {
            return [
                'status' => 'MARKET_CLOSED',
                'is_open' => false,
                'is_holiday' => false,
                'is_weekend' => true,
                'is_exceptional_session' => false,
                'allow_new_intraday' => false,
                'is_square_off_window' => false,
                'reason' => sprintf('NSE closed on weekend (%s).', $ist->format('l')),
                'ist_time' => $ist->format('Y-m-d H:i:s T'),
                'open_time' => $openTime,
                'close_time' => $closeTime,
                'next_open_at' => $nextOpen->format('Y-m-d H:i:s T'),
            ];
        }

        $withinHours = $hhmm >= $openTime && $hhmm <= $closeTime;
        $isOpen = ! $enforce || $withinHours;

        if (! $isOpen) {
            $phase = $hhmm < $openTime ? 'PRE_OPEN' : 'POST_CLOSE';

            return [
                'status' => 'MARKET_CLOSED',
                'is_open' => false,
                'is_holiday' => false,
                'is_weekend' => false,
                'is_exceptional_session' => $isExceptional,
                'allow_new_intraday' => false,
                'is_square_off_window' => false,
                'reason' => sprintf('NSE %s outside session hours (%s-%s IST).', $phase, $openTime, $closeTime),
                'ist_time' => $ist->format('Y-m-d H:i:s T'),
                'open_time' => $openTime,
                'close_time' => $closeTime,
                'next_open_at' => $nextOpen->format('Y-m-d H:i:s T'),
            ];
        }

        $allowNewIntraday = ! $enforce || ($hhmm < $noNewEntryTime);
        $isSquareOffWindow = $withinHours && $hhmm >= $squareOffTime && $hhmm <= $closeTime;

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
            'is_open' => true,
            'is_holiday' => false,
            'is_weekend' => false,
            'is_exceptional_session' => $isExceptional,
            'allow_new_intraday' => $allowNewIntraday,
            'is_square_off_window' => $isSquareOffWindow,
            'reason' => $label,
            'ist_time' => $ist->format('Y-m-d H:i:s T'),
            'open_time' => $openTime,
            'close_time' => $closeTime,
            'next_open_at' => $nextOpen->format('Y-m-d H:i:s T'),
        ];
    }

    public function isMarketOpen(?Carbon $at = null): bool
    {
        return $this->sessionDetails($at)['is_open'];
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
        if (array_key_exists($dateKey, $exceptional)) {
            return true;
        }

        $holidays = (array) config('trading.nse_calendar.holidays', []);
        if ($ist->isWeekend() || array_key_exists($dateKey, $holidays)) {
            return false;
        }

        return true;
    }

    private function findNextOpenAt(Carbon $ist): Carbon
    {
        $defaultOpen = (string) config('trading.nse_calendar.open_time', '09:15');
        $candidate = $ist->copy();

        for ($offset = 0; $offset < 14; $offset++) {
            $day = $candidate->copy()->addDays($offset);
            $dateKey = $day->format('Y-m-d');
            $exceptional = (array) config('trading.nse_calendar.exceptional_sessions', []);
            $holidays = (array) config('trading.nse_calendar.holidays', []);

            $isEx = array_key_exists($dateKey, $exceptional) && is_array($exceptional[$dateKey]);
            if (! $isEx && ($day->isWeekend() || array_key_exists($dateKey, $holidays))) {
                continue;
            }

            $openTime = (string) ($exceptional[$dateKey]['open'] ?? $defaultOpen);
            [$hour, $minute] = array_map('intval', explode(':', $openTime));
            $openDt = $day->copy()->setTime($hour, $minute, 0);

            if ($openDt->gt($ist)) {
                return $openDt;
            }
        }

        return $ist->copy()->addDay()->setTime(9, 15, 0);
    }
}
