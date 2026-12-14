<?php

namespace Tests\Feature;

use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\MarketDataProviderConnection;
use App\Models\MarketQuote;
use App\Models\TechnicalIndicator;
use App\Models\User;
use App\Exceptions\PaperOrderRejectedException;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\MarketData\MarketDataHealthService;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\MarketData\MarketDataProviderManager;
use App\Services\MarketData\MarketDataService;
use App\Services\MarketData\MarketDataValidationService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MasterRemediationMarketDataTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Instrument $inst;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->admin()->create();
        $this->inst = Instrument::query()->create([
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'name' => 'NHPC Ltd',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|INE848E01016',
            'last_price' => 88.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);
    }

    public function test_quote_validator_rejects_missing_timestamps_non_finite_values_and_crossed_book(): void
    {
        $validator = app(MarketDataValidationService::class);

        $missingTs = $validator->validateQuote('upstox', $this->inst, [
            'last_price' => 88.50,
            'exchange_timestamp' => null,
        ]);
        $this->assertFalse($missingTs['ok']);
        $this->assertSame('INVALID_MARKET_DATA', $missingTs['rejection_code']);
        $this->assertSame('UNAVAILABLE', $missingTs['freshness_status']);

        $nanQuote = $validator->validateQuote('upstox', $this->inst, [
            'last_price' => NAN,
            'exchange_timestamp' => Carbon::now('Asia/Kolkata')->toIso8601String(),
        ]);
        $this->assertFalse($nanQuote['ok']);
        $this->assertSame('INVALID_MARKET_DATA', $nanQuote['rejection_code']);

        $crossed = $validator->validateQuote('upstox', $this->inst, [
            'last_price' => 88.50,
            'bid_price' => 89.00,
            'ask_price' => 88.80,
            'exchange_timestamp' => Carbon::now('Asia/Kolkata')->toIso8601String(),
        ]);
        $this->assertFalse($crossed['ok']);
        $this->assertSame('INVALID_MARKET_DATA', $crossed['rejection_code']);
    }

    public function test_live_session_close_and_daily_publish_delay_are_distinct(): void
    {
        $calendar = app(ExchangeCalendarService::class);
        $close = Carbon::parse('2026-12-15 15:30:00', 'Asia/Kolkata');
        $this->assertTrue($calendar->isMarketOpen($close->copy()->subSecond()));
        $this->assertFalse($calendar->isMarketOpen($close));
        $this->assertFalse($calendar->isMarketOpen($close->copy()->addSeconds(59)));
        $this->assertSame('2026-12-14', $calendar->latestCompletedDailyDate($close->copy()->addMinutes(9)));
        $this->assertSame('2026-12-15', $calendar->latestCompletedDailyDate($close->copy()->addMinutes(10)));
        $this->assertSame('2026-12-11', $calendar->latestCompletedDailyDate(Carbon::parse('2026-12-14 09:15', 'Asia/Kolkata')));
        $this->assertFalse($calendar->isCandleCompleted($close, '1d', $close->copy()->addMinutes(5), $close, false));

        $this->travelTo($close);
        $live = app(VirtualPortfolioService::class)->getOrCreateLiveMarketPaperPortfolio($this->owner);
        $this->expectException(PaperOrderRejectedException::class);
        $this->expectExceptionMessage('MARKET_CLOSED');
        app(ManualPaperTradingEngine::class)->placeOrder($live, [
            'instrument_id' => $this->inst->id, 'quantity' => 1, 'side' => 'BUY',
            'order_type' => 'MARKET', 'trading_style' => 'INTRADAY', 'stop_loss_price' => 86,
        ]);
    }

    public function test_receipt_cannot_refresh_delayed_stale_or_future_exchange_quotes(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 11:00', 'Asia/Kolkata'));
        $portfolioService = app(VirtualPortfolioService::class);
        $live = $portfolioService->getOrCreateLiveMarketPaperPortfolio($this->owner);
        $quote = MarketQuote::query()->create([
            'instrument_id' => $this->inst->id, 'provider_code' => 'upstox', 'data_source' => 'upstox',
            'is_demo' => false, 'last_price' => 91, 'freshness_status' => 'REALTIME',
            'exchange_timestamp' => now(), 'received_at' => now(),
        ]);

        foreach ([31 => 'DELAYED', 121 => 'STALE', -60 => 'UNAVAILABLE'] as $seconds => $expected) {
            $quote->update(['exchange_timestamp' => now()->subSeconds($seconds)]);
            $this->assertSame($expected, $quote->fresh()->currentFreshness());
            $this->assertSame(0.0, $portfolioService->resolveMarketPrice($this->inst, $this->owner->id, $live));
        }

        $quote->update(['provider_code' => 'other', 'exchange_timestamp' => now()]);
        $this->assertSame(0.0, $portfolioService->resolveMarketPrice($this->inst, $this->owner->id, $live));
    }

    public function test_latest_completed_upstox_bar_is_required_for_live_paper(): void
    {
        $feed = app(MarketDataService::class);
        $live = app(VirtualPortfolioService::class)->getOrCreateLiveMarketPaperPortfolio($this->owner);
        foreach (['15m' => ['09:47', '2026-12-15 09:15', '2026-12-15 09:30'], '1d' => ['15:42', '2026-12-14 00:00', '2026-12-15 00:00']] as $tf => [$time, $old, $latest]) {
            $at = Carbon::parse('2026-12-15 '.$time, 'Asia/Kolkata');
            $bar = [
                'instrument_id' => $this->inst->id, 'timeframe' => $tf, 'open' => 91, 'close' => 92,
                'high' => 94, 'low' => 90, 'volume' => 1000, 'is_demo' => false, 'is_completed' => true,
            ];
            MarketCandle::query()->create($bar + ['source' => 'upstox', 'candle_time' => $old]);
            MarketCandle::query()->create($bar + ['source' => 'csv_upload', 'candle_time' => $latest]);
            $result = $feed->fetchEligibleFeedForPortfolio($live, $this->inst, $tf, 1, $at, false);
            $this->assertSame('STALE_MARKET_DATA', $result['rejection_code']);
            MarketCandle::query()->create($bar + ['source' => 'upstox', 'candle_time' => $latest]);
            $this->assertTrue($feed->fetchEligibleFeedForPortfolio($live, $this->inst, $tf, 1, $at)['ok']);
        }
    }

    public function test_live_market_paper_rejects_delayed_or_undated_quotes_and_health_checks_received_age(): void
    {
        $ps = app(VirtualPortfolioService::class);
        $live = $ps->getOrCreateLiveMarketPaperPortfolio($this->owner);

        $quote = MarketQuote::query()->create([
            'instrument_id' => $this->inst->id,
            'provider_code' => 'upstox',
            'data_source' => 'upstox',
            'is_demo' => false,
            'last_price' => 91.00,
            'freshness_status' => 'DELAYED',
            'exchange_timestamp' => Carbon::now()->subSeconds(45),
            'received_at' => Carbon::now(),
        ]);

        $this->assertSame(0.0, $ps->resolveMarketPrice($this->inst, $this->owner->id, $live));

        $quote->update([
            'freshness_status' => 'REALTIME',
            'exchange_timestamp' => null,
        ]);
        $this->assertSame(0.0, $ps->resolveMarketPrice($this->inst, $this->owner->id, $live));

        $quote->update([
            'exchange_timestamp' => Carbon::now()->subSeconds(5),
            'received_at' => Carbon::now(),
        ]);
        $this->assertEqualsWithDelta(91.0, $ps->resolveMarketPrice($this->inst, $this->owner->id, $live), 0.001);

        // Health service flags quote STALE when received_at ages beyond limit even if freshness_status still says REALTIME
        MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox',
            'display_name' => 'Upstox',
            'is_enabled' => true,
            'connection_status' => 'CONNECTED',
            'owner_user_id' => $this->owner->id,
        ]);
        $quote->update(['received_at' => Carbon::now()->subMinutes(10)]);
        $snap = app(MarketDataHealthService::class)->getHealthSnapshot();
        $this->assertSame('STALE', $snap['feed_mode']);
    }

    public function test_candle_validator_rejects_nan_and_excludes_forming_bar_without_false_rejection_count(): void
    {
        $validator = app(MarketDataValidationService::class);
        $nowIst = Carbon::now('Asia/Kolkata');
        $completedBarTime = $nowIst->copy()->subMinutes(30)->format('Y-m-d H:i:s');
        $formingOpen = $nowIst->copy()->subMinutes(5);
        $formingEnd = $nowIst->copy()->addMinutes(10);

        $res = $validator->validateCandles('upstox', $this->inst, '15m', [
            [
                'candle_time' => $completedBarTime,
                'candle_end_time' => $nowIst->copy()->subMinutes(15)->format('Y-m-d H:i:s'),
                'open' => 87.0,
                'high' => 88.0,
                'low' => 86.5,
                'close' => 87.5,
                'volume' => 1000,
                'is_completed' => true,
            ],
            [
                'candle_time' => $formingOpen->format('Y-m-d H:i:s'),
                'candle_end_time' => $formingEnd->format('Y-m-d H:i:s'),
                'open' => 87.5,
                'high' => 88.2,
                'low' => 87.4,
                'close' => 88.0,
                'volume' => 500,
                'is_completed' => false,
            ],
            [
                'candle_time' => $nowIst->copy()->subMinutes(60)->format('Y-m-d H:i:s'),
                'open' => NAN,
                'high' => 88.0,
                'low' => 86.0,
                'close' => 87.0,
                'volume' => 100,
            ],
        ]);

        $this->assertCount(1, $res['valid']);
        $this->assertSame(1, $res['forming_skipped']);
        $this->assertSame(1, $res['rejected']);
    }

    public function test_get_candles_deduplicates_sources_and_isolates_technical_indicators_by_is_demo(): void
    {
        $ts = Carbon::parse('2026-12-01 15:30:00', 'Asia/Kolkata');
        for ($i = 0; $i < 25; $i++) {
            $t = $ts->copy()->addDays($i)->format('Y-m-d H:i:s');
            MarketCandle::query()->create([
                'instrument_id' => $this->inst->id,
                'timeframe' => '1d',
                'candle_time' => $t,
                'open' => 100 + $i,
                'high' => 102 + $i,
                'low' => 99 + $i,
                'close' => 101 + $i,
                'volume' => 50000,
                'source' => 'upstox',
                'is_demo' => false,
                'is_completed' => true,
            ]);
            MarketCandle::query()->create([
                'instrument_id' => $this->inst->id,
                'timeframe' => '1d',
                'candle_time' => $t,
                'open' => 50 + $i,
                'high' => 52 + $i,
                'low' => 49 + $i,
                'close' => 51 + $i,
                'volume' => 20000,
                'source' => 'csv_upload',
                'is_demo' => false,
                'is_completed' => true,
            ]);
            MarketCandle::query()->create([
                'instrument_id' => $this->inst->id,
                'timeframe' => '1d',
                'candle_time' => $t,
                'open' => 10 + $i,
                'high' => 12 + $i,
                'low' => 9 + $i,
                'close' => 11 + $i,
                'volume' => 1000,
                'source' => 'demo_simulated',
                'is_demo' => true,
                'is_completed' => true,
            ]);
        }

        $mds = app(MarketDataService::class);
        $series = $mds->getCandles($this->inst, '1d', 50, null, false);
        $this->assertCount(25, $series);
        $this->assertSame('upstox', $series->last()->source);

        $mds->buildChartAndIndicatorPayload($this->inst, '1d', 50, false);
        $mds->buildChartAndIndicatorPayload($this->inst, '1d', 50, true);

        $this->assertSame(1, TechnicalIndicator::query()->where('instrument_id', $this->inst->id)->where('indicator_name', 'SMA_20')->where('is_demo', false)->count());
        $this->assertSame(1, TechnicalIndicator::query()->where('instrument_id', $this->inst->id)->where('indicator_name', 'SMA_20')->where('is_demo', true)->count());
    }

    public function test_upstox_historical_candles_chunk_long_ranges_and_do_not_fabricate_ltp_timestamp(): void
    {
        Http::fake([
            'https://api.upstox.com/v3/historical-candle/*' => Http::response([
                'status' => 'success',
                'data' => [
                    'candles' => [
                        ['2026-10-10T09:15:00+05:30', 87.0, 88.0, 86.5, 87.5, 12000, 0],
                    ],
                ],
            ], 200),
            'https://api.upstox.com/v3/market-quote/ltp*' => Http::response([
                'status' => 'success',
                'data' => [
                    'NSE_EQ:NHPC' => ['last_price' => 88.45],
                ],
            ], 200),
        ]);

        $conn = MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox',
            'display_name' => 'Upstox',
            'auth_mode' => 'analytics_token',
            'connection_status' => 'CONNECTED',
            'is_enabled' => true,
            'encrypted_credentials_json' => ['analytics_token' => 'tok-123'],
        ]);

        $provider = app(MarketDataProviderManager::class)->provider('upstox');
        $from = Carbon::now('Asia/Kolkata')->subDays(45);
        $to = Carbon::now('Asia/Kolkata');

        $candles = $provider->getHistoricalCandles($conn, 'NSE_EQ|INE848E01016', '15m', $from, $to);
        $this->assertTrue($candles['ok']);
        // 45 days at 30-day chunking => multiple chunk requests instead of 1 giant span
        Http::assertSentCount(3); // 2 historical chunks + 1 intraday current-day supplement

        $ltp = $provider->getLatestTradedPrice($conn, 'NSE_EQ|INE848E01016');
        $this->assertTrue($ltp['ok']);
        $this->assertNull($ltp['exchange_timestamp']);
    }
}
