<?php

namespace Tests\Feature;

use App\Enums\TradingStyle;
use App\Models\Instrument;
use App\Models\LearningAlert;
use App\Models\LearningExperiment;
use App\Models\LearningHypothesis;
use App\Models\MarketCandle;
use App\Models\MarketDataProviderConnection;
use App\Models\PaperPortfolio;
use App\Models\PaperTrade;
use App\Models\TradeInvestigation;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Services\Backtesting\BacktestService;
use App\Services\Learning\LearningPatternService;
use App\Services\Learning\PostTradeInvestigationService;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\MarketData\MarketDataIngestionService;
use App\Services\MarketData\MarketDataProviderManager;
use App\Services\MarketData\Providers\UpstoxMarketDataProvider;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

class PhaseP21IntegrityAndValidationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $admin;

    private TradingStrategy $strategy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TradingStrategySeeder::class);
        $this->user = User::factory()->create(['is_admin' => false]);
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
    }

    public function test_utc_to_ist_conversion_and_midnight_boundary_point_in_time_alignment(): void
    {
        $calendar = app(ExchangeCalendarService::class);

        // 04:00:00 UTC == 09:30:00 Asia/Kolkata; 18:45:00 UTC (day 11) == 00:15:00 IST (day 12).
        $utcMorning = Carbon::parse('2026-12-11 04:00:00', 'UTC');
        $this->assertSame('2026-12-11 09:30:00', $calendar->utcToCandleQueryString($utcMorning));
        $this->assertSame('2026-12-11 04:00:00', $calendar->candleTimeToUtc('2026-12-11 09:30:00')->format('Y-m-d H:i:s'));

        $utcMidnightCross = Carbon::parse('2026-12-11 18:45:00', 'UTC');
        $this->assertSame('2026-12-12 00:15:00', $calendar->utcToCandleQueryString($utcMidnightCross));
        $this->assertSame('2026-12-11 18:45:00', $calendar->candleTimeToUtc('2026-12-12 00:15:00')->format('Y-m-d H:i:s'));

        $liveStock = Instrument::query()->create([
            'symbol' => 'SBIN',
            'exchange' => 'NSE',
            'name' => 'SBI Live',
            'series' => 'EQ',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|INE062A01020',
            'last_price' => 800.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);

        // Future bar at 10:15 IST (04:45 UTC) must NOT leak into 09:30 IST / 10:00 IST snapshots.
        $futureBarIst = Carbon::parse('2026-12-11 10:15:00', 'Asia/Kolkata');
        MarketCandle::query()->create([
            'instrument_id' => $liveStock->id,
            'timeframe' => '15m',
            'candle_time' => $futureBarIst->format('Y-m-d H:i:s'),
            'candle_end_time' => $futureBarIst->copy()->addMinutes(15)->format('Y-m-d H:i:s'),
            'open' => 1500.00,
            'high' => 1550.00,
            'low' => 1490.00,
            'close' => 1540.00,
            'volume' => 999999,
            'source' => 'upstox',
            'provider' => 'upstox',
            'is_demo' => false,
            'is_completed' => true,
        ]);

        // Seed candles sequentially on Dec 11 morning 09:15..10:00 IST plus prior Dec 10 session cleanly.
        $session1 = Carbon::parse('2026-12-10 10:30:00', 'Asia/Kolkata');
        for ($j = 0; $j < 20; $j++) {
            $tIst = $session1->copy()->addMinutes($j * 15);
            MarketCandle::query()->create([
                'instrument_id' => $liveStock->id,
                'timeframe' => '15m',
                'candle_time' => $tIst->format('Y-m-d H:i:s'),
                'open' => 795.0,
                'high' => 798.5 + ($j * 0.1),
                'low' => 794.0,
                'close' => 796.0 + ($j * 0.1),
                'volume' => 80000,
                'source' => 'upstox',
                'is_demo' => false,
                'is_completed' => true,
            ]);
        }
        foreach (['2026-12-11 09:15:00', '2026-12-11 09:30:00', '2026-12-11 09:45:00', '2026-12-11 10:00:00'] as $k => $ts) {
            MarketCandle::query()->create([
                'instrument_id' => $liveStock->id,
                'timeframe' => '15m',
                'candle_time' => $ts,
                'open' => 798.0,
                'high' => 801.0 + ($k * 0.5),
                'low' => 797.0,
                'close' => 799.0 + ($k * 0.5),
                'volume' => 90000,
                'source' => 'upstox',
                'is_demo' => false,
                'is_completed' => true,
            ]);
        }

        $livePortfolio = app(VirtualPortfolioService::class)->getOrCreateLiveMarketPaperPortfolio($this->admin);
        // PaperTrade stored in UTC: entered 04:00 UTC (= 09:30 IST), exited 04:30 UTC (= 10:00 IST)
        $trade = PaperTrade::query()->create([
            'portfolio_id' => $livePortfolio->id,
            'instrument_id' => $liveStock->id,
            'strategy_id' => $this->strategy->id,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 1,
            'entry_price' => 799.50,
            'exit_price' => 800.50,
            'stop_loss_price' => 795.00,
            'target_price' => 805.00,
            'gross_pnl' => 1.00,
            'total_charges' => 0.20,
            'net_pnl' => 0.80,
            'return_pct' => 0.10,
            'holding_seconds' => 1800,
            'exit_reason' => 'MANUAL_SELL',
            'data_mode' => 'LIVE_MARKET_PAPER',
            'data_source' => 'upstox',
            'entered_at' => Carbon::parse('2026-12-11 04:00:00', 'UTC'),
            'exited_at' => Carbon::parse('2026-12-11 04:30:00', 'UTC'),
        ]);

        app(PostTradeInvestigationService::class)->investigate($trade);
        $inv = TradeInvestigation::query()->where('trade_id', $trade->id)->firstOrFail();

        $this->assertSame('COMPLETED', $inv->status);
        $this->assertSame('2026-12-11 09:30:00', $inv->entry_indicators_json['last_candle_time']);
        $this->assertSame('2026-12-11T04:00:00+00:00', $inv->entry_indicators_json['last_candle_time_utc']);
        $this->assertSame('2026-12-11 10:00:00', $inv->exit_indicators_json['last_candle_time']);
        $this->assertSame('2026-12-11T04:30:00+00:00', $inv->exit_indicators_json['last_candle_time_utc']);
        $this->assertLessThan(900.0, (float) $inv->exit_indicators_json['ema_20']);

        // Ingestion converts candle_time into UTC for connection/instrument timestamps cleanly.
        $conn = MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox',
            'display_name' => 'Upstox',
            'auth_mode' => 'analytics_token',
            'is_enabled' => true,
            'connection_status' => 'CONNECTED',
            'encrypted_credentials_json' => ['analytics_token' => 'tok'],
            'owner_user_id' => $this->admin->id,
        ]);

        $fakeUpstox = $this->createStub(UpstoxMarketDataProvider::class);
        $fakeUpstox->method('getHistoricalCandles')->willReturn([
            'ok' => true,
            'candles' => [
                [
                    'candle_time' => '2026-12-11 15:30:00',
                    'candle_end_time' => '2026-12-11 15:30:00',
                    'open' => 800.0,
                    'high' => 805.0,
                    'low' => 798.0,
                    'close' => 804.0,
                    'volume' => 100000,
                    'is_completed' => true,
                    'is_adjusted' => true,
                    'adjustment_factor' => null,
                ],
            ],
            'rejection_code' => null,
            'error' => null,
        ]);
        $mgr = $this->createStub(MarketDataProviderManager::class);
        $mgr->method('provider')->willReturn($fakeUpstox);
        $this->app->instance(MarketDataProviderManager::class, $mgr);

        app(MarketDataIngestionService::class)->syncHistoricalCandles(
            $conn,
            $liveStock,
            '1d',
            Carbon::parse('2026-12-06 09:15:00', 'Asia/Kolkata'),
            Carbon::parse('2026-12-11 15:30:00', 'Asia/Kolkata'),
            $this->admin
        );
        $this->assertSame('2026-12-11 10:00:00', $conn->fresh()->last_completed_candle_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-11 10:00:00', $liveStock->fresh()->price_updated_at?->format('Y-m-d H:i:s'));
    }

    public function test_demo_live_and_historical_replay_cross_mode_isolation_in_investigation_and_backtest(): void
    {
        $mixedInstrument = Instrument::query()->create([
            'symbol' => 'HDFCBANK',
            'exchange' => 'NSE',
            'name' => 'HDFC Bank',
            'series' => 'EQ',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|INE040A01034',
            'last_price' => 1600.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        // Seed ONLY is_demo = true candles (25 daily bars) — NO genuine is_demo = false candles exist.
        $baseDay = Carbon::parse('2026-11-01 15:30:00', 'Asia/Kolkata');
        for ($i = 0; $i < 40; $i++) {
            MarketCandle::query()->create([
                'instrument_id' => $mixedInstrument->id,
                'timeframe' => '1d',
                'candle_time' => $baseDay->copy()->addDays($i)->format('Y-m-d H:i:s'),
                'open' => 1590.0 + $i,
                'high' => 1600.0 + $i,
                'low' => 1588.0 + $i,
                'close' => 1595.0 + $i,
                'volume' => 120000,
                'source' => 'demo_simulated',
                'is_demo' => true,
                'is_completed' => true,
            ]);
        }

        $livePortfolio = app(VirtualPortfolioService::class)->getOrCreateLiveMarketPaperPortfolio($this->admin);
        $demoPortfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);

        // 1. LIVE_MARKET_PAPER trade on an instrument lacking is_demo = false candles MUST be INSUFFICIENT_DATA.
        $liveTrade = PaperTrade::query()->create([
            'portfolio_id' => $livePortfolio->id,
            'instrument_id' => $mixedInstrument->id,
            'strategy_id' => $this->strategy->id,
            'trading_style' => TradingStyle::Swing->value,
            'quantity' => 1,
            'entry_price' => 1610.00,
            'exit_price' => 1600.00,
            'stop_loss_price' => 1600.00,
            'target_price' => 1630.00,
            'gross_pnl' => -10.00,
            'total_charges' => 0.30,
            'net_pnl' => -10.30,
            'return_pct' => -0.64,
            'holding_seconds' => 3600,
            'exit_reason' => 'STOP_LOSS',
            'data_mode' => 'LIVE_MARKET_PAPER',
            'data_source' => 'upstox',
            'entered_at' => Carbon::parse('2026-12-10 10:00:00', 'UTC'),
            'exited_at' => Carbon::parse('2026-12-11 10:00:00', 'UTC'),
        ]);

        app(PostTradeInvestigationService::class)->investigate($liveTrade);
        $liveInv = TradeInvestigation::query()->where('trade_id', $liveTrade->id)->firstOrFail();
        $this->assertSame('INSUFFICIENT_DATA', $liveInv->status);
        $this->assertSame(0, $liveInv->entry_indicators_json['candles_analyzed']);
        $this->assertFalse($liveInv->entry_indicators_json['is_demo_filter']);

        // 2. DEMO trade on the same instrument uses ONLY is_demo = true candles.
        $demoTrade = PaperTrade::query()->create([
            'portfolio_id' => $demoPortfolio->id,
            'instrument_id' => $mixedInstrument->id,
            'strategy_id' => $this->strategy->id,
            'trading_style' => TradingStyle::Swing->value,
            'quantity' => 1,
            'entry_price' => 1610.00,
            'exit_price' => 1625.00,
            'stop_loss_price' => 1600.00,
            'target_price' => 1625.00,
            'gross_pnl' => 15.00,
            'total_charges' => 0.30,
            'net_pnl' => 14.70,
            'return_pct' => 0.91,
            'holding_seconds' => 3600,
            'exit_reason' => 'TARGET',
            'data_mode' => 'DEMO',
            'data_source' => 'demo_simulated',
            'entered_at' => Carbon::parse('2026-12-10 10:00:00', 'UTC'),
            'exited_at' => Carbon::parse('2026-12-11 10:00:00', 'UTC'),
        ]);

        app(PostTradeInvestigationService::class)->investigate($demoTrade);
        $demoInv = TradeInvestigation::query()->where('trade_id', $demoTrade->id)->firstOrFail();
        $this->assertSame('COMPLETED', $demoInv->status);
        $this->assertGreaterThanOrEqual(20, $demoInv->entry_indicators_json['candles_analyzed']);
        $this->assertTrue($demoInv->entry_indicators_json['is_demo_filter']);

        // 3. HISTORICAL_REPLAY on a genuine instrument (!is_demo_data) must NOT consume is_demo = true bars.
        $replayPortfolio = PaperPortfolio::query()->create([
            'user_id' => $this->admin->id,
            'name' => 'Replay Genuine Portfolio',
            'currency' => 'INR',
            'starting_capital' => 1000.0,
            'virtual_balance' => 1000.0,
            'available_cash' => 1000.0,
            'data_mode' => 'HISTORICAL_REPLAY',
            'is_paper_only' => true,
            'is_active' => true,
        ]);
        $genuineReplayStock = Instrument::query()->create([
            'symbol' => 'INFY',
            'exchange' => 'NSE',
            'name' => 'Infosys Genuine',
            'series' => 'EQ',
            'last_price' => 1500.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);
        MarketCandle::query()->create([
            'instrument_id' => $genuineReplayStock->id,
            'timeframe' => '1d',
            'candle_time' => '2026-12-10 15:30:00',
            'open' => 1495, 'high' => 1505, 'low' => 1490, 'close' => 1500, 'volume' => 1000,
            'source' => 'demo_simulated', 'is_demo' => true, 'is_completed' => true,
        ]);
        $replayTrade = PaperTrade::query()->create([
            'portfolio_id' => $replayPortfolio->id,
            'instrument_id' => $genuineReplayStock->id,
            'strategy_id' => $this->strategy->id,
            'trading_style' => TradingStyle::Swing->value,
            'quantity' => 1,
            'entry_price' => 1500, 'exit_price' => 1490,
            'gross_pnl' => -10, 'total_charges' => 0.2, 'net_pnl' => -10.2, 'return_pct' => -0.68,
            'holding_seconds' => 3600, 'exit_reason' => 'STOP_LOSS',
            'data_mode' => 'HISTORICAL_REPLAY', 'data_source' => 'historical_csv',
            'entered_at' => Carbon::parse('2026-12-10 10:00:00', 'UTC'),
            'exited_at' => Carbon::parse('2026-12-11 10:00:00', 'UTC'),
        ]);
        app(PostTradeInvestigationService::class)->investigate($replayTrade);
        $replayInv = TradeInvestigation::query()->where('trade_id', $replayTrade->id)->firstOrFail();
        $this->assertSame('INSUFFICIENT_DATA', $replayInv->status);
        $this->assertFalse($replayInv->entry_indicators_json['is_demo_filter']);

        // 4. BacktestService throws "No 1d candles found" rather than silently using is_demo = true in LIVE_MARKET_PAPER.
        $this->expectException(InvalidArgumentException::class);
        app(BacktestService::class)->run(
            strategy: $this->strategy,
            instrument: $mixedInstrument,
            timeframe: '1d',
            userId: $this->admin->id,
            onlyDemo: false,
            dataMode: 'LIVE_MARKET_PAPER'
        );
    }

    public function test_nullable_user_id_db_uniqueness_and_create_alert_once_concurrency_safety(): void
    {
        $patternService = app(LearningPatternService::class);

        $first = $patternService->createAlertOnce([
            'user_id' => null,
            'strategy_id' => $this->strategy->id,
            'alert_type' => 'LEARNING_INVESTIGATION_FAILED',
            'severity' => 'HIGH',
            'title' => 'Null-User Alert',
            'message' => 'System failure diagnostic alert.',
        ], 'null-user:trade:999');

        $second = $patternService->createAlertOnce([
            'user_id' => null,
            'strategy_id' => $this->strategy->id,
            'alert_type' => 'LEARNING_INVESTIGATION_FAILED',
            'severity' => 'HIGH',
            'title' => 'Null-User Alert Duplicate',
            'message' => 'Duplicate attempt.',
        ], 'null-user:trade:999');

        $this->assertNotNull($first);
        $this->assertNull($second);
        $this->assertSame(0, $first->owner_scope_id);
        $this->assertSame(1, LearningAlert::query()->where('dedup_key', 'null-user:trade:999')->count());

        // Direct concurrent DB insert MUST hit unique constraint learning_alerts_owner_scope_type_dedup_unique.
        $threwAlertUnique = false;
        try {
            LearningAlert::query()->create([
                'user_id' => null,
                'owner_scope_id' => 0,
                'alert_type' => 'LEARNING_INVESTIGATION_FAILED',
                'dedup_key' => 'null-user:trade:999',
                'severity' => 'HIGH',
                'title' => 'Direct race insert',
                'message' => 'Should be rejected by DB unique constraint.',
            ]);
        } catch (UniqueConstraintViolationException) {
            $threwAlertUnique = true;
        }
        $this->assertTrue($threwAlertUnique);

        // Null-user LearningHypothesis MUST also enforce DB uniqueness via owner_scope_id = 0.
        LearningHypothesis::query()->create([
            'user_id' => null,
            'strategy_id' => $this->strategy->id,
            'pattern_code' => 'WEAK_MOMENTUM',
            'hypothesis_type' => 'LOSS_MITIGATION',
            'status' => 'OPEN',
            'supporting_trade_count' => 2,
            'total_relevant_trades' => 3,
            'support_ratio' => 0.6667,
            'title' => 'Hyp 1',
            'statement' => 'Statement',
            'dedup_key' => 'loss:null-race-test',
        ]);

        $threwHypUnique = false;
        try {
            LearningHypothesis::query()->create([
                'user_id' => null,
                'strategy_id' => $this->strategy->id,
                'pattern_code' => 'WEAK_MOMENTUM',
                'hypothesis_type' => 'LOSS_MITIGATION',
                'status' => 'OPEN',
                'supporting_trade_count' => 3,
                'total_relevant_trades' => 4,
                'support_ratio' => 0.7500,
                'title' => 'Hyp Duplicate',
                'statement' => 'Should fail unique index.',
                'dedup_key' => 'loss:null-race-test',
            ]);
        } catch (UniqueConstraintViolationException) {
            $threwHypUnique = true;
        }
        $this->assertTrue($threwHypUnique);
    }

    public function test_portfolio_level_experiment_isolation_between_demo_and_live_paper(): void
    {
        $vs = app(VirtualPortfolioService::class);
        $demoPortfolio = $vs->getOrCreateDefaultPortfolio($this->admin);
        $livePortfolio = $vs->getOrCreateLiveMarketPaperPortfolio($this->admin);

        $stock = Instrument::query()->create([
            'symbol' => 'TCS',
            'exchange' => 'NSE',
            'name' => 'TCS Ltd',
            'series' => 'EQ',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|INE467B01029',
            'last_price' => 350.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);

        $investigator = app(PostTradeInvestigationService::class);

        // 2 losing DEMO trades -> proposes experiment scoped to $demoPortfolio->id.
        for ($i = 1; $i <= 2; $i++) {
            $t = PaperTrade::query()->create([
                'portfolio_id' => $demoPortfolio->id,
                'instrument_id' => $stock->id,
                'strategy_id' => $this->strategy->id,
                'trading_style' => TradingStyle::Swing->value,
                'quantity' => 1,
                'entry_price' => 350.00,
                'exit_price' => 345.00,
                'stop_loss_price' => 345.00,
                'target_price' => 360.00,
                'gross_pnl' => -5.00,
                'total_charges' => 0.20,
                'net_pnl' => -5.20,
                'return_pct' => -1.49,
                'holding_seconds' => 600,
                'exit_reason' => 'STOP_LOSS',
                'data_mode' => 'DEMO',
                'entered_at' => Carbon::now('UTC')->subDays(2),
                'exited_at' => Carbon::now('UTC')->subMinutes(20 - $i),
            ]);
            $investigator->investigate($t);
        }

        // 2 losing LIVE_MARKET_PAPER trades on same user & strategy MUST independently propose a LIVE_MARKET_PAPER experiment.
        for ($j = 1; $j <= 2; $j++) {
            $tLive = PaperTrade::query()->create([
                'portfolio_id' => $livePortfolio->id,
                'instrument_id' => $stock->id,
                'strategy_id' => $this->strategy->id,
                'trading_style' => TradingStyle::Swing->value,
                'quantity' => 1,
                'entry_price' => 350.00,
                'exit_price' => 344.00,
                'stop_loss_price' => 344.00,
                'target_price' => 362.00,
                'gross_pnl' => -6.00,
                'total_charges' => 0.25,
                'net_pnl' => -6.25,
                'return_pct' => -1.79,
                'holding_seconds' => 600,
                'exit_reason' => 'STOP_LOSS',
                'data_mode' => 'LIVE_MARKET_PAPER',
                'entered_at' => Carbon::now('UTC')->subDays(2),
                'exited_at' => Carbon::now('UTC')->subMinutes(10 - $j),
            ]);
            $investigator->investigate($tLive);
        }

        $this->assertSame(1, LearningExperiment::query()->where('portfolio_id', $demoPortfolio->id)->where('strategy_id', $this->strategy->id)->where('status', 'PROPOSED')->count());
        $this->assertSame(1, LearningExperiment::query()->where('portfolio_id', $livePortfolio->id)->where('strategy_id', $this->strategy->id)->where('status', 'PROPOSED')->count());
    }

    public function test_http_validation_enforces_chronological_walk_forward_rejects_overlap_and_failed_candidates(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);

        $this->strategy->update([
            'parameters' => array_merge($this->strategy->parameters, [
                'atr_sl_multiplier' => 0.6,
                'rsi_min' => 45,
                'rsi_max' => 75,
            ]),
        ]);
        $baselineParams = $this->strategy->fresh()->parameters;

        $wfStock = Instrument::query()->create([
            'symbol' => 'AXISBANK',
            'exchange' => 'NSE',
            'name' => 'Axis Bank (DEMO)',
            'series' => 'EQ',
            'last_price' => 100.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        // Seed 260 15m candles starting 2026-09-01 09:15 IST.
        $t0Ist = Carbon::parse('2026-09-01 09:15:00', 'Asia/Kolkata');
        $price = 80.0;
        for ($i = 0; $i < 260; $i++) {
            $phase = $i % 9;
            $delta = match ($phase) {
                0 => 0.9, 1 => 0.8, 2 => 0.7, 3 => -0.9, 4 => 0.8, 5 => 0.9, 6 => -0.8, 7 => 0.6, default => -0.5,
            };
            $price = round($price + $delta, 2);
            $open = round($price - ($delta * 0.4), 2);
            MarketCandle::query()->create([
                'instrument_id' => $wfStock->id,
                'timeframe' => '15m',
                'candle_time' => $t0Ist->copy()->addMinutes($i * 15)->format('Y-m-d H:i:s'),
                'open' => $open,
                'high' => round(max($open, $price) + 0.6, 2),
                'low' => round(min($open, $price) - 0.9, 2),
                'close' => $price,
                'volume' => 25000,
                'source' => 'demo_simulated',
                'is_demo' => true,
                'is_completed' => true,
            ]);
        }

        // Case 1: Hypothesis generated purely inside bars 0..10 (strictly prior to walk-forward folds 28..259) -> PASSES walk-forward via HTTP endpoint.
        $earlyExp = LearningExperiment::query()->create([
            'user_id' => $this->user->id,
            'portfolio_id' => $portfolio->id,
            'strategy_id' => $this->strategy->id,
            'title' => 'Walk-forward non-overlapping candidate',
            'status' => 'PROPOSED',
            'hypothesis' => 'Non-overlapping chronological walk-forward validation test.',
            'proposed_changes_json' => [
                'candidate_parameters' => array_merge($baselineParams, [
                    'atr_sl_multiplier' => 1.5,
                    'reward_ratio' => 1.5,
                ]),
                'hypothesis_window' => [
                    'start_utc' => $t0Ist->copy()->utc()->toIso8601String(),
                    'end_utc' => $t0Ist->copy()->addMinutes(120)->utc()->toIso8601String(),
                    'instrument_id' => $wfStock->id,
                ],
            ],
            'passed_unseen_validation' => false,
            'requires_manual_approval' => true,
        ]);

        $this->actingAs($this->user)
            ->post('/learning/experiments/'.$earlyExp->id.'/validate', [
                'instrument_id' => $wfStock->id,
                'timeframe' => '15m',
            ])
            ->assertRedirect('/learning');

        $earlyFresh = $earlyExp->fresh();
        $this->assertSame('VALIDATED', $earlyFresh->status);
        $this->assertTrue($earlyFresh->passed_unseen_validation);
        $this->assertNotNull($earlyFresh->walk_forward_json);
        $this->assertGreaterThanOrEqual(2, (int) ($earlyFresh->walk_forward_json['folds_evaluated'] ?? 0));

        // Every evaluated fold must have train_end strictly before period_start (no leakage).
        foreach ($earlyFresh->walk_forward_json['folds'] as $fold) {
            if (! ($fold['excluded_overlap'] ?? false)) {
                $this->assertLessThan($fold['period_start'], $fold['train_end']);
            }
        }

        // Strategy parameters remain UNMUTATED until explicit admin promotion.
        $this->assertEqualsWithDelta(0.6, (float) $this->strategy->fresh()->parameters['atr_sl_multiplier'], 0.001);

        // Case 2: Hypothesis window covers the validation span -> MUST BE REJECTED due to hypothesis overlap.
        $overlapExp = LearningExperiment::query()->create([
            'user_id' => $this->user->id,
            'portfolio_id' => $portfolio->id,
            'strategy_id' => $this->strategy->id,
            'title' => 'Overlapping window rejection test',
            'status' => 'PROPOSED',
            'hypothesis' => 'Should be rejected due to overlap with hypothesis generation period.',
            'proposed_changes_json' => [
                'candidate_parameters' => array_merge($baselineParams, [
                    'atr_sl_multiplier' => 1.5,
                    'reward_ratio' => 1.5,
                ]),
                'hypothesis_window' => [
                    'start_utc' => $t0Ist->copy()->addMinutes(28 * 15)->utc()->toIso8601String(),
                    'end_utc' => $t0Ist->copy()->addMinutes(259 * 15)->utc()->toIso8601String(),
                    'instrument_id' => $wfStock->id,
                ],
            ],
            'passed_unseen_validation' => false,
            'requires_manual_approval' => true,
        ]);

        $this->actingAs($this->user)
            ->post('/learning/experiments/'.$overlapExp->id.'/validate', [
                'instrument_id' => $wfStock->id,
                'timeframe' => '15m',
            ])
            ->assertRedirect('/learning');

        $overlapFresh = $overlapExp->fresh();
        $this->assertSame('INSUFFICIENT_DATA', $overlapFresh->status);
        $this->assertFalse($overlapFresh->passed_unseen_validation);
        $this->assertSame(0, (int) ($overlapFresh->walk_forward_json['folds_evaluated'] ?? -1));
        $this->assertGreaterThanOrEqual(2, (int) ($overlapFresh->walk_forward_json['excluded_overlap_folds'] ?? 0));

        // Case 3: Worse candidate parameters MUST be rejected and cannot be promoted even by admin.
        $badExp = LearningExperiment::query()->create([
            'user_id' => $this->user->id,
            'portfolio_id' => $portfolio->id,
            'strategy_id' => $this->strategy->id,
            'title' => 'Failing parameter candidate',
            'status' => 'PROPOSED',
            'hypothesis' => 'Too strict RSI prevents trades and fails minimum sample gate.',
            'proposed_changes_json' => [
                'candidate_parameters' => array_merge($baselineParams, [
                    'rsi_min' => 95.0,
                    'rsi_max' => 98.0,
                ]),
            ],
            'passed_unseen_validation' => false,
            'requires_manual_approval' => true,
        ]);

        $this->actingAs($this->user)
            ->post('/learning/experiments/'.$badExp->id.'/validate', [
                'instrument_id' => $wfStock->id,
                'timeframe' => '15m',
            ])
            ->assertRedirect('/learning');

        $this->assertSame('INSUFFICIENT_DATA', $badExp->fresh()->status);

        $this->actingAs($this->admin)
            ->post('/learning/experiments/'.$badExp->id.'/promote')
            ->assertSessionHasErrors('experiment');

        $this->assertTrue(Schema::hasColumn('learning_hypotheses', 'owner_scope_id'));
        Artisan::call('migrate:rollback', ['--path' => 'database/migrations/2026_01_09_000001_phase_p2_1_learning_integrity_and_dedup.php']);
        $this->assertFalse(Schema::hasColumn('learning_hypotheses', 'owner_scope_id'));
        Artisan::call('migrate');
        $this->assertTrue(Schema::hasColumn('learning_hypotheses', 'owner_scope_id'));
    }
}
