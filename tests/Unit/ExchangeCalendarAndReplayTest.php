<?php

namespace Tests\Unit;

use App\Services\MarketData\ExchangeCalendarService;
use Carbon\Carbon;
use Tests\TestCase;

class ExchangeCalendarAndReplayTest extends TestCase
{
    public function test_nse_calendar_enforces_open_hours_cutoff_square_off_weekends_holidays_and_exceptional_sessions(): void
    {
        $calendar = app(ExchangeCalendarService::class);
        config(['trading.nse_calendar.enforce_market_hours' => true]);

        // Pre-open (Monday 09:14 IST)
        $preOpen = Carbon::parse('2026-06-15 09:14:00', 'Asia/Kolkata');
        $this->assertFalse($calendar->isMarketOpen($preOpen));

        // Open trading session (Monday 10:30 IST)
        $open = Carbon::parse('2026-06-15 10:30:00', 'Asia/Kolkata');
        $this->assertTrue($calendar->isMarketOpen($open));
        $this->assertTrue($calendar->isNewIntradayEntryAllowed($open));
        $this->assertFalse($calendar->isIntradaySquareOffWindow($open));

        // Intraday new entry cutoff (Monday 15:02 IST)
        $cutoff = Carbon::parse('2026-06-15 15:02:00', 'Asia/Kolkata');
        $this->assertTrue($calendar->isMarketOpen($cutoff));
        $this->assertFalse($calendar->isNewIntradayEntryAllowed($cutoff));
        $this->assertFalse($calendar->isIntradaySquareOffWindow($cutoff));

        // Intraday square-off window (Monday 15:18 IST)
        $sqOff = Carbon::parse('2026-06-15 15:18:00', 'Asia/Kolkata');
        $this->assertTrue($calendar->isMarketOpen($sqOff));
        $this->assertFalse($calendar->isNewIntradayEntryAllowed($sqOff));
        $this->assertTrue($calendar->isIntradaySquareOffWindow($sqOff));

        // Post close (Monday 15:31 IST)
        $postClose = Carbon::parse('2026-06-15 15:31:00', 'Asia/Kolkata');
        $this->assertFalse($calendar->isMarketOpen($postClose));

        // Weekend (Saturday 11:00 IST)
        $weekend = Carbon::parse('2026-06-13 11:00:00', 'Asia/Kolkata');
        $this->assertFalse($calendar->isMarketOpen($weekend));
        $this->assertTrue($calendar->sessionDetails($weekend)['is_weekend']);

        // Configured NSE Holiday (2026-01-26 Republic Day)
        $holiday = Carbon::parse('2026-01-26 11:00:00', 'Asia/Kolkata');
        $this->assertFalse($calendar->isMarketOpen($holiday));
        $this->assertTrue($calendar->sessionDetails($holiday)['is_holiday']);

        // Exceptional weekend session (e.g. Muhurat trading)
        config([
            'trading.nse_calendar.exceptional_sessions' => [
                '2026-11-08' => [
                    'label' => 'Diwali Muhurat Session',
                    'open' => '18:00',
                    'close' => '19:00',
                    'no_new_entry' => '18:45',
                    'square_off' => '18:50',
                ],
            ],
        ]);
        $muhurat = Carbon::parse('2026-11-08 18:15:00', 'Asia/Kolkata');
        $this->assertTrue($calendar->isMarketOpen($muhurat));
        $this->assertTrue($calendar->sessionDetails($muhurat)['is_exceptional_session']);
    }
}
