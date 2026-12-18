<?php

namespace Tests\Feature;

use App\Enums\TradingStyle;
use App\Models\AutomationLog;
use App\Models\Instrument;
use App\Models\LearningExperiment;
use App\Models\LearningMemory;
use App\Models\MarketCandle;
use App\Models\MarketDataProviderConnection;
use App\Models\MarketIntelligenceSnapshot;
use App\Models\MarketPrediction;
use App\Models\MarketQuote;
use App\Models\PaperOrder;
use App\Models\PaperPortfolio;
use App\Models\PaperTrade;
use App\Models\TelegramLink;
use App\Models\TradeErrorReport;
use App\Models\TradeInvestigation;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Models\UserStrategySetting;
use App\Services\Backtesting\BacktestService;
use App\Services\Learning\ExperimentValidationService;
use App\Services\Learning\LearningMemoryService;
use App\Services\Learning\MarketPredictionService;
use App\Services\Learning\PostTradeInvestigationService;
use App\Services\MarketData\MarketDataIngestionService;
use App\Services\MarketData\MarketDataProviderManager;
use App\Services\MarketData\Providers\UpstoxMarketDataProvider;
use App\Services\Telegram\TelegramNotificationService;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\HistoricalTradeAuditService;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

class Phase3RemediationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private PaperPortfolio $livePortfolio;

    private TradingStrategy $emaStrategy;

    private TradingStrategy $bbStrategy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(TradingStrategySeeder::class);
        $this->admin = User::factory()->admin()->create();
        $vpf = app(VirtualPortfolioService::class);
        $this->livePortfolio = $vpf->getOrCreateLiveMarketPaperPortfolio($this->admin);
        $this->emaStrategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        $this->bbStrategy = TradingStrategy::query()->where('code', 'BOLLINGER_MEAN_REVERSION')->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_historical_trade_audit_recalculates_pnl_without_overwriting_originals(): void
    {
        $nhpc = Instrument::query()->create([
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'name' => 'NHPC',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|NHPC',
            'tick_size' => 0.01,
            'tick_history' => ['2026-12-18 19:00:00' => 0.01],
            'last_price' => 77.25,
            'is_active' => true,
            'is_watchlist' => true,
            'is_demo_data' => false,
            'data_source' => 'upstox',
        ]);

        // Simulate legacy integer-tick-bug affected trade prior to tick_history verification
        $entryIst = Carbon::parse('2026-12-15 10:00:00', 'Asia/Kolkata');
        MarketCandle::query()->create([
            'instrument_id' => $nhpc->id,
            'timeframe' => '15m',
            'candle_time' => $entryIst->format('Y-m-d H:i:s'),
            'open' => 77.10,
            'high' => 77.35,
            'low' => 77.05,
            'close' => 77.22,
            'volume' => 10000,
            'source' => 'upstox',
            'is_demo' => false,
            'is_completed' => true,
        ]);
        $exitIst = Carbon::parse('2026-12-15 13:00:00', 'Asia/Kolkata');
        MarketCandle::query()->create([
            'instrument_id' => $nhpc->id,
            'timeframe' => '15m',
            'candle_time' => $exitIst->format('Y-m-d H:i:s'),
            'open' => 77.50,
            'high' => 77.65,
            'low' => 77.45,
            'close' => 77.58,
            'volume' => 10000,
            'source' => 'upstox',
            'is_demo' => false,
            'is_completed' => true,
        ]);

        $trade = PaperTrade::query()->create([
            'portfolio_id' => $this->livePortfolio->id,
            'instrument_id' => $nhpc->id,
            'strategy_id' => $this->emaStrategy->id,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 10,
            'entry_price' => 77.00,
            'exit_price' => 77.00,
            'stop_loss_price' => 75.99,
            'target_price' => 78.75,
            'gross_pnl' => 0.00,
            'total_charges' => 0.8166,
            'net_pnl' => -0.8166,
            'return_pct' => -0.1060,
            'holding_seconds' => 10800,
            'exit_reason' => 'STRATEGY_EXIT',
            'data_mode' => 'LIVE_MARKET_PAPER',
            'data_source' => 'demo_simulated',
            'entered_at' => $entryIst->copy()->utc(),
            'exited_at' => $exitIst->copy()->utc(),
        ]);

        $audit = app(HistoricalTradeAuditService::class)->auditPortfolioTrades($this->livePortfolio, true);

        $this->assertSame(1, $audit['trades_count']);
        $this->assertSame(1, $audit['tick_bug_affected_count']);
        $this->assertSame(1, $audit['unverified_tick_count']);

        $trade->refresh();
        // Original recorded fields remain 100% intact
        $this->assertEqualsWithDelta(77.00, (float) $trade->entry_price, 0.0001);
        $this->assertEqualsWithDelta(77.00, (float) $trade->exit_price, 0.0001);
        $this->assertEqualsWithDelta(-0.8166, (float) $trade->net_pnl, 0.0001);
        // Hypothetical corrected values stored separately
        $this->assertSame('UNVERIFIED_HISTORICAL_TICK', $trade->historical_tick_status);
        $this->assertNotNull($trade->hypothetical_corrected_net_pnl);
        $this->assertGreaterThan((float) $trade->net_pnl, (float) $trade->hypothetical_corrected_net_pnl);
    }

    public function test_prediction_timing_holiday_incomplete_candle_and_deduplication(): void
    {
        MarketDataProviderConnection::query()->updateOrCreate(
            ['provider_code' => 'upstox'],
            [
                'display_name' => 'Upstox',
                'auth_mode' => 'analytics_token',
                'is_enabled' => true,
                'connection_status' => 'CONNECTED',
                'encrypted_credentials_json' => ['analytics_token' => 'test-token'],
                'owner_user_id' => $this->admin->id,
            ]
        );
        $stock = Instrument::query()->create([
            'symbol' => 'SBIN',
            'exchange' => 'NSE',
            'name' => 'SBI',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|SBIN',
            'tick_size' => 0.10,
            'tick_history' => ['2026-12-01 09:00:00' => 0.10],
            'last_price' => 810.0,
            'is_active' => true,
            'is_watchlist' => true,
            'is_demo_data' => false,
            'data_source' => 'upstox',
        ]);

        // Seed 45 candles ending at Christmas Eve 2026-12-24 15:15 IST (next day 2026-12-25 is NSE Holiday, Sat/Sun closed!)
        $start = Carbon::parse('2026-12-24 09:15:00', 'Asia/Kolkata')->subMinutes(35 * 15);
        $bars = [];
        for ($i = 0; $i < 46; $i++) {
            $t = $i <= 35
                ? $start->copy()->addMinutes($i * 15)
                : Carbon::parse('2026-12-24 12:45:00', 'Asia/Kolkata')->addMinutes(($i - 35) * 15);
            if ($i === 45) {
                $t = Carbon::parse('2026-12-24 15:15:00', 'Asia/Kolkata');
            }
            $bars[] = [
                'candle_time' => $t->format('Y-m-d H:i:s'),
                'open' => 810.0,
                'high' => 812.0 + ($i * 0.1),
                'low' => 809.0,
                'close' => 811.0 + ($i * 0.1),
                'volume' => 15000,
                'is_completed' => true,
            ];
        }
        // Add an incomplete forming candle that must be excluded
        $bars[] = [
            'candle_time' => '2026-12-24 15:30:00',
            'open' => 999.0,
            'high' => 999.0,
            'low' => 999.0,
            'close' => 999.0,
            'volume' => 100,
            'is_completed' => false,
        ];

        $predSvc = app(MarketPredictionService::class);
        $forecast = $predSvc->predictForInstrument(
            instrument: $stock,
            timeframe: '15m',
            portfolio: $this->livePortfolio,
            strategy: null,
            candlesOverride: $bars,
            asOf: Carbon::parse('2026-12-24 15:31:00', 'Asia/Kolkata'),
        );

        $this->assertSame('READY', $forecast['status']);
        $this->assertSame(46, $forecast['candles_analyzed']); // incomplete candle excluded
        $this->assertNotEquals(999.0, $forecast['entry_reference_price']);

        // Strategy-agnostic forecasts saved via different strategies deduplicate to 1 shared record
        $pA = $predSvc->recordPrediction($forecast, $stock, $this->livePortfolio, $this->emaStrategy, predictedAt: Carbon::parse('2026-12-24 15:31:00', 'Asia/Kolkata')->utc());
        $pB = $predSvc->recordPrediction($forecast, $stock, $this->livePortfolio, $this->bbStrategy, predictedAt: Carbon::parse('2026-12-24 15:31:00', 'Asia/Kolkata')->utc());
        $this->assertNotNull($pA);
        $this->assertSame($pA->id, $pB->id);
        $this->assertFalse($pA->is_strategy_specific);
        $this->assertNull($pA->strategy_id);

        // Dec 25 (Holiday), Dec 26 (Sat), Dec 27 (Sun) skipped -> evaluates on Mon 2026-12-28 09:30 IST (04:00 UTC)!
        $expectedEvalIst = Carbon::parse('2026-12-28 09:30:00', 'Asia/Kolkata')->utc();
        $this->assertSame($expectedEvalIst->format('Y-m-d H:i:s'), $pA->evaluate_after_at->format('Y-m-d H:i:s'));

        // Strategy-specific custom barrier forecast is preserved separately and gets its own strategy/horizon memory key
        $customForecast = $predSvc->predictForInstrument(
            instrument: $stock,
            timeframe: '15m',
            portfolio: $this->livePortfolio,
            strategy: $this->emaStrategy,
            candlesOverride: $bars,
            stopLossPrice: 805.0,
            targetPrice: 822.0,
            asOf: Carbon::parse('2026-12-24 15:31:00', 'Asia/Kolkata'),
        );
        $pStrat = $predSvc->recordPrediction($customForecast, $stock, $this->livePortfolio, $this->emaStrategy, predictedAt: Carbon::parse('2026-12-24 15:31:00', 'Asia/Kolkata')->utc());
        $this->assertNotSame($pA->id, $pStrat->id);
        $this->assertTrue($pStrat->is_strategy_specific);
        $this->assertSame($this->emaStrategy->id, $pStrat->strategy_id);
    }

    public function test_predictive_model_supports_bearish_uptrend_sideways_and_multiclass_drift(): void
    {
        MarketDataProviderConnection::query()->updateOrCreate(
            ['provider_code' => 'upstox'],
            [
                'display_name' => 'Upstox',
                'auth_mode' => 'analytics_token',
                'is_enabled' => true,
                'connection_status' => 'CONNECTED',
                'encrypted_credentials_json' => ['analytics_token' => 'test-token'],
                'owner_user_id' => $this->admin->id,
            ]
        );
        $stock = Instrument::query()->create([
            'symbol' => 'TATASTEEL',
            'exchange' => 'NSE',
            'name' => 'Tata Steel',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|TATA',
            'tick_size' => 0.01,
            'tick_history' => ['2026-11-01 09:00:00' => 0.01],
            'last_price' => 160.0,
            'is_active' => true,
            'is_watchlist' => true,
            'is_demo_data' => false,
            'data_source' => 'upstox',
        ]);

        // 1. Clear downtrend produces BEARISH prediction (fixes 0% Bearish recall)
        $downBars = [];
        $px = 200.0;
        $t0 = Carbon::parse('2026-12-01 09:15:00', 'Asia/Kolkata');
        for ($i = 0; $i < 60; $i++) {
            $open = $px;
            $close = round($px - 0.85, 2);
            $downBars[] = [
                'candle_time' => $t0->copy()->addMinutes($i * 15)->format('Y-m-d H:i:s'),
                'open' => $open,
                'high' => $open + 0.25,
                'low' => $close - 0.25,
                'close' => $close,
                'volume' => 25000 + ($i * 500),
            ];
            $px = $close;
        }
        $predSvc = app(MarketPredictionService::class);
        $bear = $predSvc->predictForInstrument($stock, '15m', $this->livePortfolio, null, $downBars);
        $this->assertSame('BEARISH', $bear['direction_label']);
        $this->assertGreaterThan($bear['prob_bullish'], $bear['prob_bearish']);
        $this->assertSame('HOLD', $bear['predicted_action']);

        // 2. Clear uptrend produces BULLISH prediction
        $upBars = [];
        $px = 140.0;
        for ($i = 0; $i < 60; $i++) {
            $open = $px;
            $close = round($px + 0.85, 2);
            $upBars[] = [
                'candle_time' => $t0->copy()->addMinutes($i * 15)->format('Y-m-d H:i:s'),
                'open' => $open,
                'high' => $close + 0.25,
                'low' => $open - 0.25,
                'close' => $close,
                'volume' => 25000 + ($i * 500),
            ];
            $px = $close;
        }
        $bull = $predSvc->predictForInstrument($stock, '15m', $this->livePortfolio, null, $upBars);
        $this->assertSame('BULLISH', $bull['direction_label']);
        $this->assertGreaterThan($bull['prob_bearish'], $bull['prob_bullish']);

        // 3. Multiclass drift detector catches class collapse + balanced accuracy collapse even when target-hit Brier is small
        for ($i = 0; $i < 16; $i++) {
            MarketPrediction::query()->create([
                'prediction_uuid' => (string) Str::uuid(),
                'user_id' => $this->admin->id,
                'portfolio_id' => $this->livePortfolio->id,
                'instrument_id' => $stock->id,
                'data_mode' => 'LIVE_MARKET_PAPER',
                'timeframe' => '15m',
                'horizon_code' => '15m',
                'horizon_bars' => 1,
                'market_regime' => 'NORMAL',
                'predicted_action' => 'HOLD',
                'direction_label' => 'SIDEWAYS',
                'entry_reference_price' => 160.0,
                'prob_bullish' => 0.15,
                'prob_bearish' => 0.05,
                'prob_sideways' => 0.80,
                'prob_target_before_sl' => 0.05,
                'prob_sl_before_target' => 0.05,
                'prob_timeout_neutral' => 0.90,
                'predicted_at' => now()->subHours(2),
                'evaluate_after_at' => now()->subHour(),
                'status' => 'RESOLVED',
                'actual_outcome' => 'TIMEOUT_NEUTRAL',
                'actual_direction' => $i < 6 ? 'BEARISH' : ($i < 12 ? 'BULLISH' : 'SIDEWAYS'),
                'direction_correct' => $i >= 12,
                'brier_score' => 0.0025,
                'log_loss' => 0.0513,
                'resolved_at' => now()->subMinutes(10),
            ]);
        }
        $drift = $predSvc->getCalibrationAndDriftMetrics($this->admin, 'LIVE_MARKET_PAPER');
        $this->assertTrue($drift['is_drifted']);
        $this->assertNotEmpty($drift['drift_reasons']);
        $this->assertArrayHasKey('15m', $drift['by_horizon']);
        $this->assertNotEmpty($drift['by_stock']);
    }

    public function test_strategy_selector_end_to_end_pipeline_and_tick_bug_isolation(): void
    {
        Config::set('trading.automation.enabled_in_environment', true);
        Config::set('trading.learning.predictive.shadow_mode', true);
        Config::set('trading.learning.predictive.strategy_selection_enabled', true);

        MarketDataProviderConnection::query()->updateOrCreate(
            ['provider_code' => 'upstox'],
            [
                'display_name' => 'Upstox',
                'auth_mode' => 'analytics_token',
                'is_enabled' => true,
                'connection_status' => 'CONNECTED',
                'encrypted_credentials_json' => ['analytics_token' => 'test-token'],
                'owner_user_id' => $this->admin->id,
            ]
        );
        $stock = Instrument::query()->create([
            'symbol' => 'PNB',
            'exchange' => 'NSE',
            'name' => 'PNB',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|PNB',
            'tick_size' => 0.01,
            'tick_history' => ['2026-12-01 09:00:00' => 0.01],
            'last_price' => 90.0,
            'is_active' => true,
            'is_watchlist' => true,
            'is_demo_data' => false,
            'data_source' => 'upstox',
        ]);
        MarketQuote::query()->create([
            'instrument_id' => $stock->id,
            'provider_code' => 'upstox',
            'data_source' => 'upstox',
            'last_price' => 90.0,
            'freshness_status' => 'REALTIME',
            'exchange_timestamp' => now(),
            'received_at' => now(),
            'is_demo' => false,
        ]);

        // Seed 45 uptrend bars triggering EMA_RSI_MOMENTUM BUY
        $nowIst = Carbon::parse('2026-12-18 11:00:00', 'Asia/Kolkata');
        Carbon::setTestNow($nowIst);
        $px = 86.0;
        for ($i = 0; $i < 45; $i++) {
            $px += ($i < 16) ? -(($i % 3 === 0) ? -0.2 : 0.6) : (($i % 2 === 0) ? 1.0 : -0.5);
            $cl = round($px, 2);
            MarketCandle::query()->create([
                'instrument_id' => $stock->id,
                'timeframe' => '15m',
                'candle_time' => $nowIst->copy()->subMinutes((44 - $i) * 15)->format('Y-m-d H:i:s'),
                'open' => round($cl - 0.3, 2),
                'high' => round($cl + 0.5, 2),
                'low' => round($cl - 0.5, 2),
                'close' => $cl,
                'volume' => 20000 + ($i * 200),
                'source' => 'upstox',
                'is_demo' => false,
                'is_completed' => true,
            ]);
        }
        $lastClose = $px;
        MarketQuote::query()->where('instrument_id', $stock->id)->update(['last_price' => $lastClose, 'exchange_timestamp' => now(), 'received_at' => now()]);
        $stock->update(['last_price' => $lastClose]);

        foreach ([$this->emaStrategy, $this->bbStrategy] as $strat) {
            UserStrategySetting::query()->create([
                'user_id' => $this->admin->id,
                'strategy_id' => $strat->id,
                'is_auto_enabled' => true,
            ]);
        }

        $res = app(AutomatedTradingService::class)->evaluateInstrumentWithSelector($this->livePortfolio, $stock, '15m', false, $nowIst);
        $this->assertSame('EXECUTED', $res['status']);
        $this->assertSame('EMA_RSI_MOMENTUM', $res['selection']['selected_strategy_code'] ?? null);
        // MarketIntelligenceSnapshot created & Shadow prediction not duplicated across the 2 active strategies
        $this->assertSame(1, MarketIntelligenceSnapshot::query()->where('instrument_id', $stock->id)->count());
        $this->assertSame(1, MarketPrediction::query()->where('instrument_id', $stock->id)->where('is_strategy_specific', false)->count());

        $order = PaperOrder::query()->where('portfolio_id', $this->livePortfolio->id)->firstOrFail();
        $this->assertSame('upstox', $order->data_source); // never demo_simulated on LIVE_MARKET_PAPER!

        // Test tick-bug contamination isolation & fixed decision_quality_category mappings
        $bugTrade = PaperTrade::query()->create([
            'portfolio_id' => $this->livePortfolio->id,
            'instrument_id' => $stock->id,
            'strategy_id' => $this->emaStrategy->id,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 5,
            'entry_price' => 90.00,
            'exit_price' => 90.00,
            'gross_pnl' => 0.0,
            'total_charges' => 0.50,
            'net_pnl' => -0.50,
            'return_pct' => -0.11,
            'exit_reason' => 'INTRADAY_SQUARE_OFF',
            'data_mode' => 'LIVE_MARKET_PAPER',
            'data_source' => 'demo_simulated',
            'entered_at' => $nowIst->copy()->subMinutes(30)->utc(),
            'exited_at' => $nowIst->copy()->utc(),
        ]);
        app(PostTradeInvestigationService::class)->investigate($bugTrade);
        $inv = TradeInvestigation::query()->where('trade_id', $bugTrade->id)->firstOrFail();
        $this->assertSame('DATA_OR_EXECUTION_ERROR', $inv->decision_quality_category);
        // Tick-bug trade does not poison trade:... memory win/loss counts
        $this->assertFalse(LearningMemory::query()->where('memory_key', 'like', 'trade:%')->where('loss_count', '>', 0)->exists());
    }

    public function test_experiment_promotion_rejects_experiment_5_style_insufficient_stats_and_audits_legacy_promotions(): void
    {
        MarketDataProviderConnection::query()->updateOrCreate(
            ['provider_code' => 'upstox'],
            [
                'display_name' => 'Upstox',
                'auth_mode' => 'analytics_token',
                'is_enabled' => true,
                'connection_status' => 'CONNECTED',
                'encrypted_credentials_json' => ['analytics_token' => 'test-token'],
                'owner_user_id' => $this->admin->id,
            ]
        );
        $stock = Instrument::query()->create([
            'symbol' => 'ONGC',
            'exchange' => 'NSE',
            'name' => 'ONGC',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|ONGC',
            'tick_size' => 0.01,
            'tick_history' => ['2026-10-01 09:00:00' => 0.01],
            'last_price' => 220.0,
            'is_active' => true,
            'is_watchlist' => true,
            'is_demo_data' => false,
            'data_source' => 'upstox',
        ]);

        // Seed candles where baseline & candidate produce trades, then verify strict promotion gate rejects n=9 / p=0.9225
        $t0 = Carbon::parse('2026-10-01 09:15:00', 'Asia/Kolkata');
        $price = 210.0;
        for ($i = 0; $i < 260; $i++) {
            $phase = $i % 9;
            $delta = match ($phase) {
                0 => 0.9, 1 => 0.8, 2 => 0.7, 3 => -0.9, 4 => 0.8, 5 => 0.9, 6 => -0.8, 7 => 0.6, default => -0.5,
            };
            $price = round($price + $delta, 2);
            MarketCandle::query()->create([
                'instrument_id' => $stock->id,
                'timeframe' => '15m',
                'candle_time' => $t0->copy()->addMinutes($i * 15)->format('Y-m-d H:i:s'),
                'open' => round($price - 0.3, 2),
                'high' => round($price + 0.6, 2),
                'low' => round($price - 0.9, 2),
                'close' => $price,
                'volume' => 20000,
                'source' => 'upstox',
                'is_demo' => false,
                'is_completed' => true,
            ]);
        }

        // Legacy Experiment #5 replica
        $legacyExp5 = LearningExperiment::query()->create([
            'user_id' => $this->admin->id,
            'portfolio_id' => $this->livePortfolio->id,
            'strategy_id' => $this->emaStrategy->id,
            'title' => 'Experiment #5 Unsupported Legacy Promotion',
            'status' => 'PROMOTED',
            'hypothesis' => 'Legacy promotion on 9 trades & p=0.9225',
            'proposed_changes_json' => [
                'candidate_parameters' => array_merge($this->emaStrategy->parameters, ['atr_sl_multiplier' => 2.0]),
            ],
            'validation_results_json' => [
                'instrument_id' => $stock->id,
                'timeframe' => '15m',
                'passed' => true,
                'candidate' => ['total_trades' => 9, 'net_pnl' => 13.34, 'expectancy' => 1.48, 'max_drawdown_pct' => 0.5],
                'baseline' => ['total_trades' => 9, 'net_pnl' => 10.98, 'expectancy' => 1.22],
                'statistical_confidence' => [
                    'candidate_sample_size' => 9,
                    'bonferroni_alpha' => 0.01,
                    'passes_bonferroni_alpha' => false,
                    'welch_t_test_vs_baseline' => ['t_stat' => 0.10, 'two_tailed_p' => 0.9225],
                ],
            ],
            'walk_forward_json' => ['folds_evaluated' => 3, 'passing_folds' => 3, 'passed_walk_forward' => true],
            'passed_unseen_validation' => true,
        ]);

        $validator = app(ExperimentValidationService::class);
        $auditReport = $validator->auditPromotedModels(true);
        $this->assertCount(1, $auditReport);
        $this->assertFalse($auditReport[0]['eligible']);
        $this->assertSame('UNSUPPORTED_HISTORICAL_PROMOTION', $legacyExp5->fresh()->statistical_audit_status);

        // Attempting to promote an experiment with < 10 OOS trades & failed Bonferroni rejects loudly
        $legacyExp5->update(['status' => 'VALIDATED']);
        $this->expectException(InvalidArgumentException::class);
        $validator->promoteExperiment($legacyExp5->fresh());
    }

    public function test_closing_15m_candle_sync_auto_predictions_and_telegram_safety(): void
    {
        Config::set('trading.market_data.auto_sync_enabled', true);
        Config::set('trading.learning.predictive.enabled', true);
        Config::set('trading.learning.predictive.shadow_mode', true);

        MarketDataProviderConnection::query()->updateOrCreate(
            ['provider_code' => 'upstox'],
            [
                'display_name' => 'Upstox',
                'auth_mode' => 'analytics_token',
                'is_enabled' => true,
                'connection_status' => 'CONNECTED',
                'encrypted_credentials_json' => ['analytics_token' => 'test-token'],
                'owner_user_id' => $this->admin->id,
            ]
        );
        $stock = Instrument::query()->create([
            'symbol' => 'ITC',
            'exchange' => 'NSE',
            'name' => 'ITC Ltd',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|ITC',
            'tick_size' => 0.05,
            'tick_history' => ['2026-12-01 09:00:00' => 0.05],
            'last_price' => 450.0,
            'is_active' => true,
            'is_watchlist' => true,
            'is_demo_data' => true, // starts incorrectly marked demo, ingestion must fix to false!
            'data_source' => 'demo',
        ]);

        MarketDataProviderConnection::query()->updateOrCreate(
            ['provider_code' => 'upstox'],
            [
                'display_name' => 'Upstox',
                'auth_mode' => 'analytics_token',
                'is_enabled' => true,
                'connection_status' => 'CONNECTED',
                'encrypted_credentials_json' => ['analytics_token' => 'test-token'],
                'owner_user_id' => $this->admin->id,
            ]
        );

        // Seed 39 candles ending at 2026-12-18 15:00:00 (missing 15:15:00 closing candle!)
        $tStart = Carbon::parse('2026-12-17 09:15:00', 'Asia/Kolkata');
        for ($i = 0; $i < 39; $i++) {
            $barTime = $i < 25
                ? $tStart->copy()->addMinutes($i * 15)
                : Carbon::parse('2026-12-18 11:30:00', 'Asia/Kolkata')->addMinutes(($i - 25) * 15);
            if ($i === 38) {
                $barTime = Carbon::parse('2026-12-18 15:00:00', 'Asia/Kolkata');
            }
            MarketCandle::query()->create([
                'instrument_id' => $stock->id,
                'timeframe' => '15m',
                'candle_time' => $barTime->format('Y-m-d H:i:s'),
                'open' => 449.0,
                'high' => 451.0,
                'low' => 448.5,
                'close' => 450.0,
                'volume' => 12000,
                'source' => 'upstox',
                'is_demo' => false,
                'is_completed' => true,
            ]);
        }

        Carbon::setTestNow(Carbon::parse('2026-12-18 15:35:00', 'Asia/Kolkata'));
        $fakeProvider = $this->createStub(UpstoxMarketDataProvider::class);
        $fakeProvider->method('getHistoricalCandles')->willReturn([
            'ok' => true,
            'candles' => [[
                'candle_time' => '2026-12-18 15:15:00',
                'candle_end_time' => '2026-12-18 15:30:00',
                'open' => 450.0,
                'high' => 452.0,
                'low' => 449.5,
                'close' => 451.5,
                'volume' => 19000,
                'is_completed' => true,
                'is_adjusted' => true,
                'adjustment_factor' => null,
            ]],
            'rejection_code' => null,
            'error' => null,
        ]);
        $mgr = $this->createStub(MarketDataProviderManager::class);
        $mgr->method('provider')->willReturn($fakeProvider);
        $this->app->instance(MarketDataProviderManager::class, $mgr);

        Artisan::call('trading:sync-market-data', ['--mode' => 'candles', '--timeframe' => '15m']);
        $syncOutput = Artisan::output();

        // Final 15:15:00 closing candle synced after close (not skipped!), is_demo_data flipped false, AND 15m + 1h predictions created!
        $this->assertTrue(
            MarketCandle::query()->where('instrument_id', $stock->id)->where('candle_time', '2026-12-18 15:15:00')->exists(),
            'Sync output: '.$syncOutput.' | Runs: '.\App\Models\MarketDataSyncRun::query()->get()->toJson().' | Quality: '.\App\Models\MarketDataQualityLog::query()->get()->toJson()
        );
        $this->assertFalse((bool) $stock->fresh()->is_demo_data);
        $this->assertSame('upstox', $stock->fresh()->data_source);
        $this->assertTrue(MarketPrediction::query()->where('instrument_id', $stock->id)->where('horizon_code', '15m')->exists());
        $this->assertTrue(MarketPrediction::query()->where('instrument_id', $stock->id)->where('horizon_code', '1h')->exists());

        // Mocked Telegram notification clearly states PAPER (never REAL) and executes synchronously in isolated queue
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 99]])]);
        Config::set('queue.default', 'sync');
        Config::set('telegram.enabled', true);
        Config::set('telegram.bot_token', 'test-token-only');
        $link = TelegramLink::query()->create([
            'user_id' => $this->admin->id,
            'telegram_chat_id' => '99887766',
            'telegram_user_id' => '99887766',
            'verified_at' => now(),
            'is_active' => true,
            'notify_learning_alerts' => true,
        ]);
        $driftAlert = \App\Models\LearningAlert::query()->create([
            'user_id' => $this->admin->id,
            'alert_type' => 'PREDICTION_MODEL_DRIFT',
            'severity' => 'HIGH',
            'title' => 'Predictive Model Drift Detected',
            'message' => 'PAPER trading shadow drift alert.',
            'is_read' => false,
        ]);
        app(TelegramNotificationService::class)->dispatchForLearningAlert($driftAlert);
        Http::assertSent(fn ($req): bool => str_contains((string) ($req['text'] ?? ''), 'PAPER') && ! str_contains((string) ($req['text'] ?? ''), 'REAL MONEY'));

        // Zero-loss Profit Factor returns null + zero-loss flag (never hardcoded 99.99 or misleading 0.0)
        $pfZeroLoss = app(\App\Services\Math\PerformanceMathService::class)->profitFactor([10.5, 5.25]);
        $this->assertNull($pfZeroLoss['profit_factor']);
        $this->assertTrue($pfZeroLoss['profit_factor_zero_loss']);

        // Learning & Dashboard pages render cleanly with Phase 3 telemetry
        $this->actingAs($this->admin)->get(route('learning.index'))->assertOk();
        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk();

        // Mandatory safety invariants hold
        $this->assertTrue((bool) config('trading.paper_only'));
        $this->assertFalse((bool) config('trading.real_trading_enabled'));
        $this->assertTrue((bool) config('trading.learning.predictive.shadow_mode'));
    }
}
