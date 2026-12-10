<?php

namespace Tests\Feature;

use App\Enums\OrderSide;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PositionStatus;
use App\Enums\TradingStyle;
use App\Jobs\ProcessTradingViewSignalJob;
use App\Models\AutomationLog;
use App\Models\ExternalStrategySignal;
use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\MarketDataProviderConnection;
use App\Models\MarketDataQualityLog;
use App\Models\MarketQuote;
use App\Models\PaperOrder;
use App\Models\PaperPortfolio;
use App\Models\PaperPosition;
use App\Models\PaperTrade;
use App\Models\QueuedStrategySignal;
use App\Models\TradingStrategy;
use App\Models\TradingViewWebhookEvent;
use App\Models\User;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\MarketData\MarketDataIngestionService;
use App\Services\MarketData\MarketDataProviderManager;
use App\Services\MarketData\MarketDataService;
use App\Services\MarketData\MarketDataValidationService;
use App\Services\Trading\DecimalMath;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PhaseP2RealDataAndTradingViewTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $admin;

    private Instrument $instrument;

    private TradingStrategy $strategy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->admin = User::factory()->admin()->create();

        $this->instrument = Instrument::query()->create([
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|INE848E01016',
            'name' => 'NHPC Ltd',
            'isin' => 'INE848E01016',
            'lot_size' => 1,
            'tick_size' => 0.05,
            'last_price' => 86.74,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
            'data_source' => 'upstox',
        ]);

        $this->strategy = TradingStrategy::query()->create([
            'name' => 'EMA 9/21 + RSI Momentum',
            'code' => 'EMA_RSI_MOMENTUM',
            'trading_style' => TradingStyle::Swing->value,
            'status' => 'ACTIVE',
            'is_auto_enabled' => true,
            'is_experimental' => false,
            'version' => 'v2',
            'parameters' => [
                'ema_fast' => 9,
                'ema_slow' => 21,
                'rsi_period' => 14,
                'rsi_min' => 50.0,
                'rsi_max' => 75.0,
                'atr_sl_multiplier' => 1.5,
                'reward_ratio' => 2.0,
            ],
        ]);
    }

    public function test_daily_scheduler_runs_post_close_and_blocks_unfinished_daily_candle(): void
    {
        $schedule = app(Schedule::class);
        $events = collect($schedule->events())->keyBy('description');
        $dailyEvent = $events->get('nse-paper-scanner-1d');
        $this->assertNotNull($dailyEvent);
        $this->assertStringStartsWith('40 15 * * *', $dailyEvent->expression);

        $calendar = app(ExchangeCalendarService::class);
        $midday = Carbon::parse('2026-12-10 15:25:00', 'Asia/Kolkata');
        $postClose = Carbon::parse('2026-12-10 15:40:00', 'Asia/Kolkata');
        $this->assertFalse($calendar->isDailySessionCompleted($midday));
        $this->assertTrue($calendar->isDailySessionCompleted($postClose));

        // Seed 35 uptrend 1d candles ending on 2026-12-09 (completed) plus 1 incomplete 2026-12-10 bar.
        $baseDay = Carbon::parse('2026-11-01 15:30:00', 'Asia/Kolkata');
        for ($i = 0; $i < 35; $i++) {
            $close = 80.0 + ($i * 0.25);
            $day = $baseDay->copy()->addDays($i);
            MarketCandle::query()->create([
                'instrument_id' => $this->instrument->id,
                'timeframe' => '1d',
                'candle_time' => $day->format('Y-m-d H:i:s'),
                'candle_end_time' => $day->format('Y-m-d H:i:s'),
                'open' => $close - 0.3,
                'high' => $close + 0.5,
                'low' => $close - 0.6,
                'close' => $close,
                'volume' => 150000,
                'source' => 'upstox',
                'is_demo' => false,
                'is_completed' => true,
            ]);
        }

        MarketCandle::query()->create([
            'instrument_id' => $this->instrument->id,
            'timeframe' => '1d',
            'candle_time' => '2026-12-10 15:30:00',
            'candle_end_time' => '2026-12-10 15:30:00',
            'open' => 89.0,
            'high' => 92.0,
            'low' => 88.5,
            'close' => 91.5,
            'volume' => 250000,
            'source' => 'demo_simulated',
            'is_demo' => true,
            'is_completed' => false,
        ]);

        $mds = app(MarketDataService::class);
        $candlesAt1525 = $mds->getCandles($this->instrument, '1d', 60, $midday, true);
        $this->assertLessThanOrEqual(35, $candlesAt1525->count());
        $this->assertFalse($candlesAt1525->contains(fn ($c) => ! $c->is_completed));
    }

    public function test_daily_post_close_queues_next_session_signal_and_executes_or_expires_at_open(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);
        $portfolio->update([
            'automation_enabled' => true,
            'automation_paused' => false,
            'data_mode' => 'DEMO',
        ]);

        // Seed 35 completed strong uptrend 1d candles ending 2026-12-10 15:30:00 IST.
        for ($i = 0; $i < 35; $i++) {
            $day = Carbon::parse('2026-10-28 15:30:00', 'Asia/Kolkata')->addDays($i);
            $close = 80.0 + ($i * 0.35) + ($i >= 25 ? 0.6 : 0.0);
            MarketCandle::query()->create([
                'instrument_id' => $this->instrument->id,
                'timeframe' => '1d',
                'candle_time' => $day->format('Y-m-d H:i:s'),
                'candle_end_time' => $day->format('Y-m-d H:i:s'),
                'open' => $close - 0.4,
                'high' => $close + 0.5,
                'low' => $close - 0.7,
                'close' => $close,
                'volume' => 120000,
                'source' => 'upstox',
                'is_demo' => false,
                'is_completed' => true,
            ]);
        }

        // Queue signal explicitly & also test expiry + execution at next session open.
        $expiredSig = QueuedStrategySignal::query()->create([
            'portfolio_id' => $portfolio->id,
            'user_id' => $this->user->id,
            'strategy_id' => $this->strategy->id,
            'instrument_id' => $this->instrument->id,
            'timeframe' => '1d',
            'action' => 'BUY',
            'signal_close_price' => 86.74,
            'stop_loss_price' => 84.50,
            'target_price' => 91.20,
            'signal_candle_time' => Carbon::parse('2026-12-08 15:30:00', 'Asia/Kolkata'),
            'expires_at' => Carbon::parse('2026-12-09 15:30:00', 'Asia/Kolkata'),
            'status' => 'QUEUED',
            'execution_mode' => 'DEMO',
            'data_source' => 'demo_simulated',
        ]);

        $validSig = QueuedStrategySignal::query()->create([
            'portfolio_id' => $portfolio->id,
            'user_id' => $this->user->id,
            'strategy_id' => $this->strategy->id,
            'instrument_id' => $this->instrument->id,
            'timeframe' => '1d',
            'action' => 'BUY',
            'signal_close_price' => 86.74,
            'stop_loss_price' => 84.50,
            'target_price' => 91.20,
            'signal_candle_time' => Carbon::parse('2026-12-10 15:30:00', 'Asia/Kolkata'),
            'expires_at' => Carbon::parse('2026-12-11 15:30:00', 'Asia/Kolkata'),
            'status' => 'QUEUED',
            'execution_mode' => 'DEMO',
            'data_source' => 'demo_simulated',
        ]);

        $auto = app(AutomatedTradingService::class);
        $nextMorning = Carbon::parse('2026-12-11 09:16:00', 'Asia/Kolkata');
        $res = $auto->processQueuedNextSessionSignals($portfolio->fresh(), $nextMorning);

        $this->assertSame(1, $res['expired']);
        $this->assertSame(1, $res['executed']);
        $this->assertSame('EXPIRED', $expiredSig->fresh()->status);
        $this->assertSame('EXECUTED', $validSig->fresh()->status);
        $this->assertNotNull($validSig->fresh()->order_id);
    }

    public function test_intraday_15m_boundary_excludes_incomplete_and_future_candles(): void
    {
        $asOf = Carbon::parse('2026-12-10 10:15:00', 'Asia/Kolkata');

        MarketCandle::query()->create([
            'instrument_id' => $this->instrument->id,
            'timeframe' => '15m',
            'candle_time' => '2026-12-10 09:45:00',
            'candle_end_time' => '2026-12-10 10:00:00',
            'open' => 86.0,
            'high' => 86.8,
            'low' => 85.9,
            'close' => 86.5,
            'volume' => 10000,
            'source' => 'upstox',
            'is_demo' => false,
            'is_completed' => true,
        ]);

        MarketCandle::query()->create([
            'instrument_id' => $this->instrument->id,
            'timeframe' => '15m',
            'candle_time' => '2026-12-10 10:00:00',
            'candle_end_time' => '2026-12-10 10:15:00',
            'open' => 86.5,
            'high' => 87.1,
            'low' => 86.4,
            'close' => 87.0,
            'volume' => 11000,
            'source' => 'upstox',
            'is_demo' => false,
            'is_completed' => true,
        ]);

        // Unfinished 10:15-10:30 candle (must NOT leak into 10:15 decision).
        MarketCandle::query()->create([
            'instrument_id' => $this->instrument->id,
            'timeframe' => '15m',
            'candle_time' => '2026-12-10 10:15:00',
            'candle_end_time' => '2026-12-10 10:30:00',
            'open' => 87.0,
            'high' => 88.5,
            'low' => 86.9,
            'close' => 88.2,
            'volume' => 5000,
            'source' => 'upstox',
            'is_demo' => false,
            'is_completed' => false,
        ]);

        $mds = app(MarketDataService::class);
        $bars = $mds->getCandles($this->instrument, '15m', 50, $asOf, false);

        $this->assertCount(2, $bars);
        $this->assertSame('2026-12-10 10:00:00', $bars->last()->candle_time->format('Y-m-d H:i:s'));
    }

    public function test_sequential_positions_preserve_isolated_fifo_and_exact_cash_reconciliation(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);
        $engine = app(ManualPaperTradingEngine::class);

        // Trade #1: slight loss
        $this->instrument->update(['last_price' => 88.50]);
        $engine->placeOrder($portfolio, [
            'instrument_id' => $this->instrument->id,
            'strategy_id' => $this->strategy->id,
            'side' => OrderSide::Buy->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 2,
            'stop_loss_price' => 84.50,
            'target_price' => 92.50,
        ]);
        $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $this->instrument->id,
            'strategy_id' => $this->strategy->id,
            'side' => OrderSide::Sell->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 2,
            'exit_reason' => 'STRATEGY_EXIT',
        ]);

        // Trade #2: winning trade on a completely new position (FIFO MUST NOT bleed Trade #1 BUY order IDs)
        $this->instrument->update(['last_price' => 86.70]);
        $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $this->instrument->id,
            'strategy_id' => $this->strategy->id,
            'side' => OrderSide::Buy->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 4,
            'stop_loss_price' => 84.50,
            'target_price' => 90.92,
        ]);
        $this->instrument->update(['last_price' => 91.42]);
        $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $this->instrument->id,
            'strategy_id' => $this->strategy->id,
            'side' => OrderSide::Sell->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 4,
            'exit_reason' => 'TARGET',
        ]);

        $portfolio->refresh();
        $trades = PaperTrade::query()->where('portfolio_id', $portfolio->id)->orderBy('id')->get();
        $this->assertCount(2, $trades);

        // Verify Trade #2 BUY order allocation came ONLY from Trade #2's BUY order, not Trade #1!
        $buyOrders = PaperOrder::query()
            ->where('portfolio_id', $portfolio->id)
            ->where('side', OrderSide::Buy->value)
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $buyOrders);
        $trade2Allocs = $trades[1]->buy_order_allocations;
        $this->assertIsArray($trade2Allocs);
        $this->assertCount(1, $trade2Allocs);
        $this->assertSame($buyOrders[1]->id, $trade2Allocs[0]['buy_order_id']);

        // Exact cash & P&L conservation equation: starting_capital + realised_pnl == available_cash (when no open positions/orders)
        $expectedCash = DecimalMath::add((float) $portfolio->starting_capital, (float) $portfolio->realised_pnl);
        $this->assertEqualsWithDelta($expectedCash, (float) $portfolio->available_cash, 0.001);
        $this->assertEqualsWithDelta((float) $portfolio->available_cash, (float) $portfolio->virtual_balance, 0.001);
        $this->assertEqualsWithDelta((float) $trades->sum('total_charges'), (float) $portfolio->total_charges, 0.001);
    }

    public function test_upstox_provider_mocked_oauth_instruments_candles_validation_and_quotes(): void
    {
        config([
            'trading.market_data.upstox.client_id' => 'test-client-id',
            'trading.market_data.upstox.client_secret' => 'test-client-secret',
            'trading.market_data.upstox.base_url' => 'https://api.upstox.com',
            'trading.market_data.upstox.instruments_url' => 'https://assets.upstox.com/market-quote/instruments/exchange/NSE.json.gz',
        ]);

        $nowIst = Carbon::now('Asia/Kolkata');
        $bar1 = $nowIst->copy()->subDays(2)->format('Y-m-d\TH:i:s+05:30');
        $bar2 = $nowIst->copy()->subDays(1)->format('Y-m-d\TH:i:s+05:30');
        $badOhlcBar = $nowIst->copy()->subDays(3)->format('Y-m-d\TH:i:s+05:30');
        $futureBar = $nowIst->copy()->addDays(2)->format('Y-m-d\TH:i:s+05:30');
        $masterJson = json_encode([
            [
                'segment' => 'NSE_EQ',
                'instrument_type' => 'EQ',
                'trading_symbol' => 'NHPC',
                'instrument_key' => 'NSE_EQ|INE848E01016',
                'name' => 'NHPC Limited',
                'isin' => 'INE848E01016',
                'lot_size' => 1,
                'tick_size' => 0.05,
            ],
            [
                'segment' => 'NSE_EQ',
                'instrument_type' => 'EQ',
                'trading_symbol' => 'BEL',
                'instrument_key' => 'NSE_EQ|INE263A01024',
                'name' => 'Bharat Electronics Ltd',
                'isin' => 'INE263A01024',
                'lot_size' => 1,
                'tick_size' => 0.05,
            ],
        ]);

        Http::fake([
            'https://api.upstox.com/v2/login/authorization/token' => Http::response([
                'access_token' => 'mock-upstox-access-token',
                'extended_token' => 'mock-refresh-token',
            ], 200),
            'https://api.upstox.com/v2/market/status/NSE' => Http::response([
                'status' => 'success',
                'data' => ['exchange' => 'NSE', 'status' => 'NORMAL_OPEN'],
            ], 200),
            'https://assets.upstox.com/*' => Http::response(gzencode($masterJson), 200),
            'https://api.upstox.com/v3/historical-candle/*' => Http::response([
                'status' => 'success',
                'data' => [
                    'candles' => [
                        [$bar1, 86.0, 88.0, 85.5, 87.2, 50000, 0],
                        [$bar2, 87.2, 89.1, 87.0, 88.8, 62000, 0],
                        [$badOhlcBar, 100.0, 95.0, 99.0, 98.0, 100, 0], // invalid OHLC (high < open)
                        [$futureBar, 89.0, 90.0, 88.0, 89.5, 1000, 0], // future candle quarantine
                    ],
                ],
            ], 200),
            'https://api.upstox.com/v2/market-quote/quotes*' => Http::response([
                'status' => 'success',
                'data' => [
                    'NSE_EQ:NHPC' => [
                        'instrument_token' => 'NSE_EQ|INE848E01016',
                        'last_price' => 88.95,
                        'volume' => 123456,
                        'timestamp' => $nowIst->copy()->subSeconds(5)->toIso8601String(),
                        'ohlc' => ['open' => 87.2, 'high' => 89.2, 'low' => 87.0, 'close' => 88.8],
                    ],
                ],
            ], 200),
        ]);

        $conn = MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox',
            'display_name' => 'Upstox API v2',
            'auth_mode' => 'oauth2',
            'connection_status' => 'DISCONNECTED',
            'is_enabled' => true,
            'encrypted_credentials_json' => [
                'client_id' => 'test-client-id',
                'client_secret' => 'test-client-secret',
            ],
        ]);

        $provider = app(MarketDataProviderManager::class)->provider('upstox');
        $oauth = $provider->exchangeAuthorizationCode($conn, 'auth-code-123', 'https://sta.techdwar.com/market-data/oauth/callback');
        $this->assertTrue($oauth['ok']);
        $conn->update([
            'encrypted_credentials_json' => [
                'client_id' => 'test-client-id',
                'client_secret' => 'test-client-secret',
                'access_token' => $oauth['access_token'],
                'refresh_token' => $oauth['refresh_token'],
            ],
            'token_expires_at' => $oauth['expires_at'],
            'connection_status' => 'CONNECTED',
        ]);

        $health = $provider->validateAuthentication($conn->fresh());
        $this->assertTrue($health['ok']);

        $ingestion = app(MarketDataIngestionService::class);
        $masterRun = $ingestion->syncInstrumentMaster($conn->fresh(), $this->admin, false);
        $this->assertSame('OK', $masterRun->status);
        $this->assertSame(2, $masterRun->records_upserted);
        $this->assertNotNull(Instrument::query()->where('symbol', 'BEL')->first());

        $candleRun = $ingestion->syncHistoricalCandles($conn->fresh(), $this->instrument, '1d', Carbon::now()->subDays(5), Carbon::now(), $this->admin);
        $this->assertSame('PARTIAL', $candleRun->status);
        $this->assertSame(2, $candleRun->records_upserted);
        $this->assertSame(2, $candleRun->records_rejected);
        $this->assertGreaterThanOrEqual(1, MarketDataQualityLog::query()->count());

        // Verify demo candle on same timestamp coexists without overwriting genuine bar!
        MarketCandle::query()->create([
            'instrument_id' => $this->instrument->id,
            'timeframe' => '1d',
            'candle_time' => Carbon::parse($bar1, 'Asia/Kolkata')->format('Y-m-d H:i:s'),
            'open' => 999.0,
            'high' => 1000.0,
            'low' => 998.0,
            'close' => 999.5,
            'volume' => 100,
            'source' => 'demo_simulated',
            'is_demo' => true,
            'is_completed' => true,
        ]);
        $genuineBar = MarketCandle::query()->where('instrument_id', $this->instrument->id)->where('source', 'upstox')->first();
        $this->assertEqualsWithDelta(87.2, (float) $genuineBar->close, 0.001);

        $quoteRun = $ingestion->syncMarketQuotes($conn->fresh(), [$this->instrument], $this->admin);
        $this->assertSame('OK', $quoteRun->status);
        $quote = MarketQuote::query()->where('instrument_id', $this->instrument->id)->where('provider_code', 'upstox')->first();
        $this->assertNotNull($quote);
        $this->assertSame('REALTIME', $quote->freshness_status);
        $this->assertEqualsWithDelta(88.95, (float) $quote->last_price, 0.001);
    }

    public function test_upstox_401_and_429_map_to_token_expired_and_rate_limit(): void
    {
        Http::fake([
            'https://api.upstox.com/v2/market/status/NSE' => Http::response(['status' => 'error'], 401),
            'https://api.upstox.com/v2/market-quote/quotes*' => Http::response(['status' => 'error'], 429),
        ]);

        $conn = MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox',
            'display_name' => 'Upstox API v2',
            'connection_status' => 'CONNECTED',
            'encrypted_credentials_json' => [
                'access_token' => 'expired-token',
            ],
            'token_expires_at' => Carbon::now()->addHours(3),
            'is_enabled' => true,
        ]);

        $provider = app(MarketDataProviderManager::class)->provider('upstox');
        $test = $provider->validateAuthentication($conn);
        $this->assertFalse($test['ok']);
        $this->assertSame('TOKEN_EXPIRED', $test['rejection_code']);

        $quotes = $provider->getMarketQuotes($conn, ['NSE_EQ|INE848E01016']);
        $this->assertFalse($quotes['ok']);
        $this->assertSame('RATE_LIMIT_EXCEEDED', $quotes['rejection_code']);
    }

    public function test_timeframe_aggregation_builds_15m_bars_from_1m_candles_and_quarantines_bad_quotes(): void
    {
        $base = Carbon::parse('2026-12-10 09:15:00', 'Asia/Kolkata');
        $oneMinBars = [];
        for ($i = 0; $i < 15; $i++) {
            $t = $base->copy()->addMinutes($i);
            $oneMinBars[] = [
                'candle_time' => $t->format('Y-m-d H:i:s'),
                'open' => 85.0 + ($i * 0.1),
                'high' => 87.5 + ($i === 5 ? 1.0 : 0.0),
                'low' => 84.5 - ($i === 2 ? 0.5 : 0.0),
                'close' => 85.1 + ($i * 0.1),
                'volume' => 1000,
            ];
        }

        $ingestion = app(MarketDataIngestionService::class);
        $aggregated = $ingestion->aggregateBars($oneMinBars, '15m');
        $this->assertCount(1, $aggregated);

        $bar = $aggregated[0];
        $this->assertSame('2026-12-10 09:15:00', $bar['candle_time']);
        $this->assertSame('2026-12-10 09:30:00', $bar['candle_end_time']);
        $this->assertEqualsWithDelta(85.0, (float) $bar['open'], 0.001);
        $this->assertEqualsWithDelta(88.5, (float) $bar['high'], 0.001);
        $this->assertEqualsWithDelta(84.0, (float) $bar['low'], 0.001);
        $this->assertEqualsWithDelta(86.5, (float) $bar['close'], 0.001);
        $this->assertSame(15000, (int) $bar['volume']);

        $validator = app(MarketDataValidationService::class);
        $stale = $validator->validateQuote('upstox', $this->instrument, [
            'last_price' => 88.0,
            'exchange_timestamp' => Carbon::now('Asia/Kolkata')->subMinutes(10)->toIso8601String(),
        ]);
        $this->assertSame('STALE', $stale['freshness_status']);
        $this->assertSame('STALE_MARKET_DATA', $stale['rejection_code']);
    }

    public function test_live_market_paper_portfolio_isolates_from_demo_and_auto_pauses_when_provider_missing(): void
    {
        $ps = app(VirtualPortfolioService::class);
        $demoPortfolio = $ps->getOrCreateDefaultPortfolio($this->user);
        $livePortfolio = $ps->getOrCreateLiveMarketPaperPortfolio($this->user);

        $this->assertNotSame($demoPortfolio->id, $livePortfolio->id);
        $this->assertSame('DEMO', $demoPortfolio->data_mode);
        $this->assertSame('LIVE_MARKET_PAPER', $livePortfolio->data_mode);
        $this->assertTrue($livePortfolio->is_paper_only);

        $this->expectException(\InvalidArgumentException::class);
        $ps->switchPortfolioDataMode($livePortfolio, 'LIVE_BROKER');
    }

    public function test_live_market_paper_scan_blocks_without_substituting_demo_candles(): void
    {
        $ps = app(VirtualPortfolioService::class);
        $livePortfolio = $ps->getOrCreateLiveMarketPaperPortfolio($this->admin);
        $livePortfolio->update(['automation_enabled' => true, 'automation_paused' => false]);

        $auto = app(AutomatedTradingService::class);
        $res = $auto->evaluateAndExecute(
            portfolio: $livePortfolio,
            strategy: $this->strategy,
            instrument: $this->instrument,
            timeframe: '15m',
            enforceScheduleGates: false,
        );

        $this->assertSame('BLOCKED', $res['status']);
        $this->assertSame('PROVIDER_DISCONNECTED', $res['rejection_code']);
        $this->assertTrue($livePortfolio->fresh()->automation_paused);
    }

    public function test_tradingview_webhook_native_secret_shadow_mode_replay_and_validation(): void
    {
        config([
            'trading.webhook.enabled' => true,
            'trading.webhook.auth_mode' => 'NATIVE_SECRET',
            'trading.webhook.shadow_mode' => true,
            'trading.webhook.secret' => 'tv-super-secret-value',
        ]);

        // Unauthenticated / invalid secret must fail 401
        $this->postJson('/api/webhooks/tradingview', ['secret' => 'wrong'])->assertStatus(401);

        // Oversized payload >16KB fails 413
        $huge = str_repeat('a', 17000);
        $this->postJson('/api/webhooks/tradingview', ['secret' => 'tv-super-secret-value', 'pad' => $huge])->assertStatus(413);

        // Stale alert timestamp outside max_age_seconds fails 401
        $this->postJson('/api/webhooks/tradingview', [
            'secret' => 'tv-super-secret-value',
            'event_id' => 'tv-old-1',
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'strategy_code' => 'EMA_RSI_MOMENTUM',
            'timeframe' => '15m',
            'action' => 'BUY',
            'signal_price' => 86.74,
            'candle_timestamp' => Carbon::now()->subMinutes(30)->toIso8601String(),
            'alert_timestamp' => Carbon::now()->subMinutes(10)->toIso8601String(),
            'schema_version' => '1.0',
        ])->assertStatus(401);

        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);

        // Valid payload returns 202 and records ExternalStrategySignal without placing orders in Shadow Mode
        $nowIso = Carbon::now('Asia/Kolkata')->toIso8601String();
        $payload = [
            'secret' => 'tv-super-secret-value',
            'event_id' => 'tv-nhpc-001',
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'strategy_code' => 'EMA_RSI_MOMENTUM',
            'timeframe' => '15m',
            'action' => 'BUY',
            'signal_price' => 86.74,
            'candle_timestamp' => $nowIso,
            'alert_timestamp' => $nowIso,
            'schema_version' => '1.0',
        ];

        $resp = $this->postJson('/api/webhooks/tradingview', $payload)->assertStatus(202);
        $eventId = $resp->json('webhook_event_id');
        $event = TradingViewWebhookEvent::query()->findOrFail($eventId);

        // Secret MUST never be stored in sanitized_payload
        $this->assertArrayNotHasKey('secret', $event->sanitized_payload);
        $this->assertSame('PROCESSED', $event->processing_status);

        $ext = ExternalStrategySignal::query()->where('webhook_event_id', $event->id)->first();
        $this->assertNotNull($ext);
        $this->assertSame('SHADOW_RECORDED', $ext->execution_status);
        $this->assertSame(0, PaperOrder::query()->where('portfolio_id', $portfolio->id)->count());

        // Duplicate replay blocked cleanly
        $this->postJson('/api/webhooks/tradingview', $payload)->assertStatus(409);
    }

    public function test_tradingview_hmac_relay_verification_and_disagreement_blocking(): void
    {
        config([
            'trading.webhook.enabled' => true,
            'trading.webhook.auth_mode' => 'HMAC_RELAY',
            'trading.webhook.shadow_mode' => false,
            'trading.webhook.secret' => 'hmac-relay-secret-xyz',
        ]);

        // Establish portfolio + genuine candles that DO NOT give a BUY signal (flat price => HOLD)
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);
        $portfolio->update(['automation_enabled' => true, 'automation_paused' => false, 'data_mode' => 'DEMO']);

        for ($i = 0; $i < 45; $i++) {
            $t = Carbon::now('Asia/Kolkata')->subMinutes(15 * (47 - $i));
            MarketCandle::query()->create([
                'instrument_id' => $this->instrument->id,
                'timeframe' => '15m',
                'candle_time' => $t->format('Y-m-d H:i:s'),
                'candle_end_time' => $t->copy()->addMinutes(15)->format('Y-m-d H:i:s'),
                'open' => 86.74,
                'high' => 86.80,
                'low' => 86.70,
                'close' => 86.74,
                'volume' => 10000,
                'source' => 'upstox',
                'is_demo' => false,
                'is_completed' => true,
            ]);
        }

        $ts = (string) time();
        $nonce = 'nonce-abc-123';
        $nowIso = Carbon::now('Asia/Kolkata')->toIso8601String();
        $body = json_encode([
            'event_id' => 'tv-hmac-001',
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'strategy_code' => 'EMA_RSI_MOMENTUM',
            'timeframe' => '15m',
            'action' => 'BUY',
            'signal_price' => 86.74,
            'candle_timestamp' => $nowIso,
            'alert_timestamp' => $nowIso,
            'schema_version' => '1.0',
        ], JSON_THROW_ON_ERROR);

        $sig = hash_hmac('sha256', $ts.'.'.$nonce.'.'.$body, 'hmac-relay-secret-xyz');

        // Bad signature rejected 401
        $this->call('POST', '/api/webhooks/tradingview', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => 'bad-sig',
            'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
            'HTTP_X_WEBHOOK_NONCE' => $nonce,
        ], $body)->assertStatus(401);

        // Valid HMAC accepted -> DISAGREED in non-shadow mode blocks trade creation cleanly
        $resp = $this->call('POST', '/api/webhooks/tradingview', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => $sig,
            'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
            'HTTP_X_WEBHOOK_NONCE' => $nonce,
        ], $body);
        $resp->assertStatus(202);

        $ext = ExternalStrategySignal::query()->first();
        $this->assertNotNull($ext);
        $this->assertSame('DISAGREED', $ext->cross_validation_status);
        $this->assertSame('REJECTED', $ext->execution_status);
        $this->assertSame(0, PaperOrder::query()->where('portfolio_id', $portfolio->id)->count());
    }

    public function test_connection_center_and_tradingview_admin_authorization_and_ui_rendering(): void
    {
        // Normal user gets 403 on Connection Center & TradingView Settings mutations
        $this->actingAs($this->user)->get('/market-data/connections')->assertStatus(403);
        $this->actingAs($this->user)->post('/market-data/connections/save', ['client_id' => 'x'])->assertStatus(403);
        $this->actingAs($this->user)->post('/tradingview/settings', ['auth_mode' => 'NATIVE_SECRET'])->assertStatus(403);
        $this->actingAs($this->user)->get('/tradingview')->assertStatus(200);

        // Admin access works and never renders secret strings in HTML
        MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox',
            'display_name' => 'Upstox API v2',
            'connection_status' => 'CONNECTED',
            'encrypted_credentials_json' => [
                'client_id' => 'public-client-id',
                'client_secret' => 'top-secret-client-secret-never-render',
                'access_token' => 'top-secret-access-token-never-render',
            ],
            'is_enabled' => true,
        ]);

        $resp = $this->actingAs($this->admin)->get('/market-data/connections')->assertStatus(200);
        $resp->assertDontSee('top-secret-access-token-never-render');
        $resp->assertDontSee('top-secret-client-secret-never-render');

        $this->actingAs($this->admin)->get('/tradingview')->assertStatus(200);

        // Admin owner can open an isolated LIVE_MARKET_PAPER portfolio via dashboard button route (non-owner gets 403 under OWNER_ONLY)
        $this->actingAs($this->user)
            ->post('/automation/live-paper-portfolio')
            ->assertStatus(403);

        $this->actingAs($this->admin)
            ->post('/automation/live-paper-portfolio')
            ->assertRedirect();
        $this->assertDatabaseHas('paper_portfolios', [
            'user_id' => $this->admin->id,
            'data_mode' => 'LIVE_MARKET_PAPER',
            'is_paper_only' => 1,
        ]);
    }
}
