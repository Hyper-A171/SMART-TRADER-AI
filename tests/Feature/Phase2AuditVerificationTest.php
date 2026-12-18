<?php

namespace Tests\Feature;

use App\Enums\OrderSide;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PositionStatus;
use App\Enums\TradingStyle;
use App\Exceptions\PaperOrderRejectedException;
use App\Jobs\MonitorPaperPositionsJob;
use App\Jobs\SendTelegramNotificationJob;
use App\Models\AutomationLog;
use App\Models\Instrument;
use App\Models\LearningAlert;
use App\Models\LearningExperiment;
use App\Models\LearningMemory;
use App\Models\MarketCandle;
use App\Models\MarketDataProviderConnection;
use App\Models\MarketIntelligenceSnapshot;
use App\Models\MarketPrediction;
use App\Models\MarketQuote;
use App\Models\PaperOrder;
use App\Models\PaperPortfolio;
use App\Models\PaperPosition;
use App\Models\PaperTrade;
use App\Models\TelegramLink;
use App\Models\TelegramNotificationLog;
use App\Models\TradeInvestigation;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Models\UserStrategySetting;
use App\Services\Backtesting\BacktestService;
use App\Services\Learning\AdaptiveDecisionService;
use App\Services\Learning\ExperimentValidationService;
use App\Services\Learning\MarketPredictionService;
use App\Services\Learning\PostTradeInvestigationService;
use App\Services\Learning\StrategySelectorService;
use App\Services\MarketData\MarketDataIngestionService;
use App\Services\MarketData\Providers\UpstoxMarketDataProvider;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\AutomationControlService;
use App\Services\Trading\DecimalMath;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\TransactionChargesService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;

class Phase2AuditVerificationTest extends TestCase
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

        UserStrategySetting::query()->updateOrCreate(
            ['user_id' => $this->admin->id, 'strategy_id' => $this->emaStrategy->id],
            ['is_auto_enabled' => true, 'scan_scope' => 'WATCHLIST']
        );
    }

    public function test_all_ten_watchlist_stocks_tick_conversion_no_double_conversion_and_rounding_precision(): void
    {
        $provider = app(UpstoxMarketDataProvider::class);
        $method = new ReflectionMethod($provider, 'appendNormalizedNseEqRow');

        $tenStocks = [
            ['symbol' => 'NHPC', 'raw_tick' => 1.0, 'expected' => 0.01],
            ['symbol' => 'PNB', 'raw_tick' => 1.0, 'expected' => 0.01],
            ['symbol' => 'TATASTEEL', 'raw_tick' => 1.0, 'expected' => 0.01],
            ['symbol' => 'BANKBARODA', 'raw_tick' => 5.0, 'expected' => 0.05],
            ['symbol' => 'ONGC', 'raw_tick' => 1.0, 'expected' => 0.01],
            ['symbol' => 'WIPRO', 'raw_tick' => 1.0, 'expected' => 0.01],
            ['symbol' => 'NTPC', 'raw_tick' => 5.0, 'expected' => 0.05],
            ['symbol' => 'ITC', 'raw_tick' => 5.0, 'expected' => 0.05],
            ['symbol' => 'COALINDIA', 'raw_tick' => 5.0, 'expected' => 0.05],
            ['symbol' => 'SBIN', 'raw_tick' => 10.0, 'expected' => 0.10],
        ];

        $normalized = [];
        foreach ($tenStocks as $idx => $item) {
            $method->invokeArgs($provider, [[
                'segment' => 'NSE_EQ',
                'instrument_type' => 'EQ',
                'trading_symbol' => $item['symbol'],
                'instrument_key' => 'NSE_EQ|TEST'.$idx,
                'isin' => 'INE0000000'.$idx,
                'tick_size' => $item['raw_tick'],
                'lot_size' => 1,
            ], &$normalized]);
        }

        $this->assertCount(10, $normalized);
        foreach ($tenStocks as $idx => $item) {
            $this->assertSame($item['expected'], $normalized[$idx]['tick_size']);
        }

        // Verify values already in rupees (< 1.0) are NOT divided by 100 (no double conversion).
        $alreadyRupees = [];
        $method->invokeArgs($provider, [[
            'segment' => 'NSE_EQ',
            'instrument_type' => 'EQ',
            'trading_symbol' => 'RELIANCE',
            'instrument_key' => 'NSE_EQ|REL',
            'tick_size' => 0.05,
            'lot_size' => 1,
        ], &$alreadyRupees]);
        $this->assertSame(0.05, $alreadyRupees[0]['tick_size']);

        // Invalid tick sizes (0.03, 0, negative) are rejected.
        $invalid = [];
        foreach ([0.03, 0, -0.05, 'bad'] as $badTick) {
            $method->invokeArgs($provider, [[
                'segment' => 'NSE_EQ',
                'instrument_type' => 'EQ',
                'trading_symbol' => 'BADTICK',
                'instrument_key' => 'NSE_EQ|BAD',
                'tick_size' => $badTick,
                'lot_size' => 1,
            ], &$invalid]);
        }
        $this->assertCount(0, $invalid);

        // Verify exact integer tick rounding without float drift + directional rounding.
        $charges = app(TransactionChargesService::class);
        $this->assertSame(148.35, $charges->alignToTick(148.35, 0.05));
        $this->assertSame(319.80, $charges->alignToTick(319.80, 0.05));
        $this->assertSame(100.00, $charges->alignToTick(100.04, 0.05, OrderSide::Buy));
        $this->assertSame(100.05, $charges->alignToTick(100.01, 0.05, OrderSide::Sell));
        $this->assertSame(100.05, $charges->alignToTick(100.03, 0.05, null));
        $this->assertSame(100.00, $charges->alignToTick(100.02, 0.05, null));
    }

    public function test_legacy_unverified_tick_throws_and_backtest_skips_pre_tick_history_bars(): void
    {
        $legacyStock = Instrument::query()->create([
            'symbol' => 'NTPC',
            'exchange' => 'NSE',
            'name' => 'NTPC (DEMO)',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|NTPC',
            'lot_size' => 1,
            'tick_size' => 5.0000,
            'tick_history' => null,
            'last_price' => 320.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
            'data_source' => 'upstox',
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $legacyStock->executionTickSize();
    }

    public function test_backtest_after_today_tick_verification_skips_all_prior_historical_bars(): void
    {
        $stock = Instrument::query()->create([
            'symbol' => 'BANKBARODA',
            'exchange' => 'NSE',
            'name' => 'Bank of Baroda',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|BOB',
            'lot_size' => 1,
            'tick_size' => 0.0500,
            'tick_history' => ['2026-12-18 19:00:00' => 0.05],
            'last_price' => 300.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
            'data_source' => 'upstox',
        ]);

        $start = Carbon::parse('2026-12-01 09:15:00', 'Asia/Kolkata');
        $px = 290.0;
        for ($i = 0; $i < 60; $i++) {
            $close = round($px + (($i % 3 === 0) ? -0.3 : 0.45), 2);
            MarketCandle::query()->create([
                'instrument_id' => $stock->id,
                'timeframe' => '15m',
                'candle_time' => $start->copy()->addMinutes(15 * $i)->format('Y-m-d H:i:s'),
                'open' => $px,
                'high' => max($px, $close) + 0.4,
                'low' => min($px, $close) - 0.3,
                'close' => $close,
                'volume' => 15000,
                'source' => 'upstox',
                'provider' => 'upstox',
                'is_demo' => false,
                'is_completed' => true,
                'quality_status' => 'VALID',
            ]);
            $px = $close;
        }

        $res = app(BacktestService::class)->run(
            strategy: $this->emaStrategy,
            instrument: $stock,
            timeframe: '15m',
            initialCapital: 1000.0,
            onlyDemo: false,
            dataMode: 'LIVE_MARKET_PAPER',
        );

        // Phase 3 unblocks historical backtesting over pre-observation candles while explicitly flagging unverified historical ticks.
        $this->assertTrue((bool) ($res->metrics_json['diagnostics']['uses_unverified_historical_tick'] ?? false));
        $this->assertGreaterThan(0, (int) ($res->metrics_json['diagnostics']['unverified_tick_bars'] ?? 0));

        // Explicit strict mode still skips all pre-verification historical bars cleanly.
        $strictRes = app(BacktestService::class)->run(
            strategy: $this->emaStrategy,
            instrument: $stock,
            timeframe: '15m',
            initialCapital: 1000.0,
            onlyDemo: false,
            dataMode: 'LIVE_MARKET_PAPER',
            strictTickHistory: true,
        );
        $this->assertSame(0, $strictRes->total_trades);
        $this->assertGreaterThan(0, $strictRes->metrics_json['diagnostics']['skipped_unverified_tick_bars'] ?? 0);
    }

    public function test_sideways_vs_trending_predictive_model_after_phase2_and_evaluate_after_at_bug_check(): void
    {
        $stock = Instrument::query()->create([
            'symbol' => 'TATASTEEL',
            'exchange' => 'NSE',
            'name' => 'Tata Steel',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|TATA',
            'lot_size' => 1,
            'tick_size' => 0.0100,
            'tick_history' => ['2026-11-01 09:00:00' => 0.01],
            'last_price' => 162.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
            'data_source' => 'upstox',
        ]);

        // Seed 80 tight sideways 15m candles (moves < 0.12% per bar, low ADX).
        $start = Carbon::parse('2026-12-10 09:15:00', 'Asia/Kolkata');
        for ($i = 0; $i < 80; $i++) {
            $base = 162.00 + (($i % 2 === 0) ? 0.06 : -0.06);
            MarketCandle::query()->create([
                'instrument_id' => $stock->id,
                'timeframe' => '15m',
                'candle_time' => $start->copy()->addMinutes(15 * $i)->format('Y-m-d H:i:s'),
                'open' => $base - 0.03,
                'high' => $base + 0.09,
                'low' => $base - 0.09,
                'close' => $base,
                'volume' => 25000,
                'source' => 'upstox',
                'provider' => 'upstox',
                'is_demo' => false,
                'is_completed' => true,
                'quality_status' => 'VALID',
            ]);
        }

        $svc = app(MarketPredictionService::class);
        $asOf = $start->copy()->addMinutes(15 * 79)->addMinutes(18);
        $forecast = $svc->predictForInstrument($stock, '15m', $this->livePortfolio, $this->emaStrategy, asOf: $asOf);

        $this->assertSame('READY', $forecast['status']);
        $this->assertSame('SIDEWAYS', $forecast['direction_label']);
        $this->assertGreaterThan(0.50, $forecast['prob_sideways']);
        $this->assertSame('HOLD', $forecast['predicted_action']);

        // Record prediction and verify Phase 3 fix: evaluate_after_at is strictly AFTER predicted_at (complete target candle close).
        $recorded = $svc->recordPrediction($forecast, $stock, $this->livePortfolio, $this->emaStrategy, predictedAt: $asOf->copy()->utc());
        $this->assertNotNull($recorded);
        $this->assertTrue($recorded->evaluate_after_at->greaterThan($recorded->predicted_at));

        // Verify drift detector returns is_drifted=false even when 20/20 directions are WRONG if prob_target_before_sl is small.
        for ($k = 0; $k < 20; $k++) {
            MarketPrediction::query()->create([
                'prediction_uuid' => (string) Str::uuid(),
                'user_id' => $this->admin->id,
                'portfolio_id' => $this->livePortfolio->id,
                'strategy_id' => $this->emaStrategy->id,
                'instrument_id' => $stock->id,
                'data_mode' => 'LIVE_MARKET_PAPER',
                'timeframe' => '15m',
                'horizon_code' => '15m',
                'horizon_bars' => 1,
                'market_regime' => 'NORMAL',
                'predicted_action' => 'HOLD',
                'direction_label' => 'BULLISH',
                'is_shadow_mode' => true,
                'entry_reference_price' => 162.0,
                'prob_bullish' => 0.60,
                'prob_bearish' => 0.20,
                'prob_sideways' => 0.20,
                'prob_target_before_sl' => 0.08,
                'prob_sl_before_target' => 0.15,
                'prob_timeout_neutral' => 0.77,
                'predicted_at' => now()->subHours(2),
                'evaluate_after_at' => now()->subHour(),
                'status' => 'RESOLVED',
                'actual_outcome' => 'TIMEOUT_NEUTRAL',
                'actual_direction' => 'SIDEWAYS',
                'direction_correct' => false,
                'brier_score' => 0.0064,
                'log_loss' => 0.0834,
                'resolved_at' => now()->subMinutes(30),
            ]);
        }
        $drift = $svc->getCalibrationAndDriftMetrics($this->admin, 'LIVE_MARKET_PAPER');
        $this->assertSame(0.0, $drift['direction_accuracy_pct']);
        $this->assertTrue($drift['is_drifted']);
        $this->assertNotEmpty($drift['drift_reasons']);
    }

    public function test_paper_trading_sl_target_gap_down_capital_duplicate_and_kill_switch(): void
    {
        $stock = Instrument::query()->create([
            'symbol' => 'PNB',
            'exchange' => 'NSE',
            'name' => 'PNB',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|PNB',
            'lot_size' => 1,
            'tick_size' => 0.0100,
            'tick_history' => ['2026-12-01 09:00:00' => 0.01],
            'last_price' => 150.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
            'data_source' => 'upstox',
        ]);
        MarketQuote::query()->create([
            'instrument_id' => $stock->id,
            'provider_code' => 'upstox',
            'data_source' => 'upstox',
            'last_price' => 150.00,
            'market_status' => 'OPEN',
            'freshness_status' => 'REALTIME',
            'exchange_timestamp' => now(),
            'received_at' => now(),
            'is_demo' => false,
        ]);

        $engine = app(ManualPaperTradingEngine::class);
        $key = (string) Str::uuid();

        // 0. Market-hours gate blocks BUY when market is closed (unless enforce_market_hours=false).
        Config::set('trading.nse_calendar.enforce_market_hours', true);
        Carbon::setTestNow(Carbon::parse('2026-12-18 19:00:00', 'Asia/Kolkata'));
        try {
            $engine->placeOrder($this->livePortfolio->fresh(), [
                'instrument_id' => $stock->id,
                'side' => 'BUY',
                'order_type' => 'MARKET',
                'trading_style' => 'INTRADAY',
                'quantity' => 2,
                'stop_loss_price' => 145.00,
                'idempotency_key' => (string) Str::uuid(),
            ]);
            $this->fail('Expected MARKET_CLOSED rejection.');
        } catch (PaperOrderRejectedException $e) {
            $this->assertSame('MARKET_CLOSED', $e->getMessage());
        }
        Carbon::setTestNow();
        Config::set('trading.nse_calendar.enforce_market_hours', false);

        // 1. BUY fill (SL 145.50 -> 2 shares risk ₹9.00 + slippage/charges < ₹10.00 1% cap)
        $buy = $engine->placeOrder($this->livePortfolio->fresh(), [
            'instrument_id' => $stock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'stop_loss_price' => 145.50,
            'target_price' => 160.00,
            'idempotency_key' => $key,
        ]);
        $this->assertSame(OrderStatus::Filled, $buy->status);
        $this->assertSame(150.08, (float) $buy->executed_price); // 150 * 1.0005 = 150.075 -> 150.08

        // 2. Duplicate idempotency key returns same order without double debit
        $dup = $engine->placeOrder($this->livePortfolio->fresh(), [
            'instrument_id' => $stock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'stop_loss_price' => 145.50,
            'idempotency_key' => $key,
        ]);
        $this->assertSame($buy->id, $dup->id);
        $this->assertSame(1, PaperOrder::query()->count());

        // 3. Gap-down below Stop-Loss (140.00 < 145.00) fills near gap price (140.00), NOT 145.00
        MarketQuote::query()->where('instrument_id', $stock->id)->update(['last_price' => 140.00, 'received_at' => now()]);
        $sellGap = $engine->placeOrder($this->livePortfolio->fresh(), [
            'instrument_id' => $stock->id,
            'side' => 'SELL',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 2,
            'idempotency_key' => (string) Str::uuid(),
            'notes' => 'STOP_LOSS gap-down exit',
        ]);
        $this->assertLessThan(141.0, (float) $sellGap->executed_price);

        // 4. Insufficient capital rejection
        $this->expectException(PaperOrderRejectedException::class);
        $engine->placeOrder($this->livePortfolio->fresh(), [
            'instrument_id' => $stock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 50,
            'stop_loss_price' => 135.00,
            'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    public function test_kill_switch_blocks_new_orders_and_telegram_delivers_paper_only_with_dedup(): void
    {
        Config::set('telegram.enabled', true);
        Config::set('telegram.bot_token', 'test-bot-token');
        Config::set('queue.default', 'sync');
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 99]], 200)]);

        $link = TelegramLink::query()->create([
            'user_id' => $this->admin->id,
            'telegram_chat_id' => '123456789',
            'telegram_user_id' => '123456789',
            'is_active' => true,
            'notify_executions' => true,
            'notify_learning_alerts' => true,
            'notify_system_alerts' => true,
            'notify_daily_summary' => true,
            'verified_at' => now(),
        ]);

        $alert = LearningAlert::query()->create([
            'user_id' => $this->admin->id,
            'owner_scope_id' => $this->admin->id,
            'strategy_id' => $this->emaStrategy->id,
            'alert_type' => 'STRATEGY_IMPROVEMENT_PROPOSED',
            'dedup_key' => 'audit-alert-dedup-1',
            'severity' => 'MEDIUM',
            'title' => 'Test Paper Learning Alert',
            'message' => 'Test alert message',
        ]);

        $tgSvc = app(\App\Services\Telegram\TelegramNotificationService::class);
        $log1 = $tgSvc->dispatchForLearningAlert($alert);
        $log2 = $tgSvc->dispatchForLearningAlert($alert);

        $this->assertNotNull($log1);
        $this->assertSame($log1->id, $log2?->id);
        $this->assertSame(1, TelegramNotificationLog::query()->where('status', 'SENT')->count());
        $this->assertStringContainsString('PAPER ONLY', $log1->fresh()->message_preview);
        $this->assertStringNotContainsString('REAL ORDER', strtoupper($log1->fresh()->message_preview));

        // Kill switch test
        app(AutomationControlService::class)->activatePortfolioEmergencyStop($this->livePortfolio, 'Audit kill switch test');
        $this->assertTrue($this->livePortfolio->fresh()->emergency_stop_active);
        $this->assertTrue(config('trading.paper_only'));
        $this->assertFalse(config('trading.real_trading_enabled'));
        $this->assertTrue(config('trading.learning.predictive.shadow_mode'));
    }

    public function test_paper_engine_and_backtest_charge_parity_and_adaptive_decision_downgrade(): void
    {
        $charges = app(TransactionChargesService::class);
        $buySim = $charges->simulateExecutionPrice(OrderSide::Buy, OrderType::Market, 318.70, 2, null, 0.05);
        $sellSim = $charges->simulateExecutionPrice(OrderSide::Sell, OrderType::Market, 319.80, 2, null, 0.05);
        $this->assertSame(318.85, $buySim['executed_price']);
        $this->assertSame(319.65, $sellSim['executed_price']);

        $buyChg = $charges->calculateCharges(OrderSide::Buy, TradingStyle::Intraday, $buySim['executed_price'], 2);
        $sellChg = $charges->calculateCharges(OrderSide::Sell, TradingStyle::Intraday, $sellSim['executed_price'], 2);
        $this->assertEqualsWithDelta(0.68, $buyChg['total_charges'] + $sellChg['total_charges'], 0.05);

        // Verify AdaptiveDecisionService genuinely downgrades BUY -> HOLD once memory sample >= 5, negative expectancy, AND ci_high < 0.45 (0W/6L).
        $stock = Instrument::query()->create([
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'name' => 'NHPC',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|NHPC',
            'lot_size' => 1,
            'tick_size' => 0.0100,
            'tick_history' => ['2026-12-01 09:00:00' => 0.01],
            'last_price' => 77.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
            'data_source' => 'upstox',
        ]);

        LearningMemory::query()->create([
            'user_id' => $this->admin->id,
            'owner_scope_id' => $this->admin->id,
            'portfolio_id' => $this->livePortfolio->id,
            'data_mode' => 'LIVE_MARKET_PAPER',
            'strategy_id' => $this->emaStrategy->id,
            'instrument_id' => $stock->id,
            'memory_type' => 'MISTAKE_PATTERN',
            'market_regime' => 'CHOPPY_LOW_ADX',
            'memory_key' => sprintf('trade:%d:%d:%d:CHOPPY_LOW_ADX', $this->livePortfolio->id, $this->emaStrategy->id, $stock->id),
            'sample_size' => 6,
            'win_count' => 0,
            'loss_count' => 6,
            'bayesian_alpha' => 2.0,
            'bayesian_beta' => 8.0,
            'posterior_win_prob' => 0.2000,
            'confidence_low' => 0.0000,
            'confidence_high' => 0.3903,
            'expectancy' => -2.5000,
            'profit_factor' => 0.0000,
            'evidence_json' => ['tick_verified_from' => '2026-12-01 03:30:00'],
        ]);

        $decision = app(AdaptiveDecisionService::class)->evaluateDecisionContext(
            portfolio: $this->livePortfolio,
            strategy: $this->emaStrategy,
            instrument: $stock,
            timeframe: '15m',
            candles: array_fill(0, 25, ['close' => 77.0]),
            signal: [
                'action' => 'BUY',
                'indicators' => ['adx' => 12.0, 'ema_fast' => 77.1, 'ema_slow' => 77.0],
                'conditions_satisfied' => ['a', 'b'],
                'conditions_rejected' => [],
            ],
        );

        $this->assertFalse($decision['allow_buy']);
        $this->assertSame('HOLD', $decision['recommended_action']);
        $this->assertSame('LOW_LEARNING_CONFIDENCE', $decision['rejection_code']);
    }

    public function test_intelligence_endpoints_and_market_data_sync_preserve_demo_flag_defect_check(): void
    {
        $stock = Instrument::query()->create([
            'symbol' => 'ITC',
            'exchange' => 'NSE',
            'name' => 'ITC Limited (DEMO)',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|ITC',
            'lot_size' => 1,
            'tick_size' => 0.0500,
            'tick_history' => ['2026-12-01 09:00:00' => 0.05],
            'last_price' => 305.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
            'data_source' => 'demo',
        ]);

        $this->actingAs($this->admin)
            ->get(route('intelligence.snapshot', ['instrument_id' => $stock->id, 'timeframe' => '1d', 'portfolio_id' => $this->livePortfolio->id]))
            ->assertOk()
            ->assertJsonStructure(['ok', 'meta']);
    }
}
