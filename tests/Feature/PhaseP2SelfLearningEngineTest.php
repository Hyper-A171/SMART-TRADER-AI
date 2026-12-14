<?php

namespace Tests\Feature;

use App\Enums\OrderSide;
use App\Enums\OrderType;
use App\Enums\TradingStyle;
use App\Jobs\InvestigateCompletedTradeJob;
use App\Models\Instrument;
use App\Models\LearningAlert;
use App\Models\LearningExperiment;
use App\Models\LearningHypothesis;
use App\Models\MarketCandle;
use App\Models\ModelVersion;
use App\Models\PaperTrade;
use App\Models\StrategyPerformanceSnapshot;
use App\Models\TradeErrorReport;
use App\Models\TradeInvestigation;
use App\Models\TradeLearningInsight;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Services\Learning\ExperimentValidationService;
use App\Services\Learning\PostTradeInvestigationService;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class PhaseP2SelfLearningEngineTest extends TestCase
{
    use RefreshDatabase;

    private User $userA;

    private User $userB;

    private Instrument $instrument;

    private TradingStrategy $strategy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TradingStrategySeeder::class);
        $this->userA = User::factory()->create();
        $this->userB = User::factory()->create();
        $this->strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();

        $this->instrument = Instrument::query()->create([
            'symbol' => 'TATAMOTORS',
            'exchange' => 'NSE',
            'name' => 'Tata Motors Ltd (DEMO)',
            'series' => 'EQ',
            'lot_size' => 1,
            'tick_size' => 0.05,
            'last_price' => 120.0000,
            'previous_close' => 118.0000,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);
    }

    public function test_automatic_investigation_point_in_time_no_lookahead_and_duplicate_prevention(): void
    {
        $entryTime = Carbon::parse('2026-10-10 15:30:00');
        $exitTime = Carbon::parse('2026-10-12 15:30:00');

        // Seed 65 daily candles strictly up to exitTime (choppy low-ADX regime around entryTime).
        $t = $entryTime->copy()->subDays(59);
        for ($i = 0; $i < 62; $i++) {
            $close = round(120.0 + (($i % 2 === 0) ? 0.4 : -0.4), 2);
            MarketCandle::query()->create([
                'instrument_id' => $this->instrument->id,
                'timeframe' => '1d',
                'candle_time' => $t->copy()->addDays($i),
                'open' => round($close - 0.2, 2),
                'high' => round($close + 0.7, 2),
                'low' => round($close - 0.7, 2),
                'close' => $close,
                'volume' => 100000,
                'source' => 'demo_simulated',
                'is_demo' => true,
            ]);
        }

        // Seed a massive future spike AFTER entered_at and exited_at to prove zero look-ahead leakage.
        for ($f = 1; $f <= 5; $f++) {
            MarketCandle::query()->create([
                'instrument_id' => $this->instrument->id,
                'timeframe' => '1d',
                'candle_time' => $exitTime->copy()->addDays($f),
                'open' => 450.00,
                'high' => 500.00,
                'low' => 440.00,
                'close' => 495.00,
                'volume' => 999999,
                'source' => 'demo_simulated',
                'is_demo' => true,
            ]);
        }

        Carbon::setTestNow($entryTime);
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $engine = app(ManualPaperTradingEngine::class);

        $engine->placeOrder($portfolio, [
            'instrument_id' => $this->instrument->id,
            'strategy_id' => $this->strategy->id,
            'side' => OrderSide::Buy->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Swing->value,
            'quantity' => 2,
            'stop_loss_price' => 116.00,
            'target_price' => 126.00,
        ]);

        Carbon::setTestNow($exitTime);
        $this->instrument->update(['last_price' => 116.00]);

        $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $this->instrument->id,
            'strategy_id' => $this->strategy->id,
            'side' => OrderSide::Sell->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Swing->value,
            'quantity' => 2,
            'exit_reason' => 'STOP_LOSS',
        ]);

        $trade = PaperTrade::query()->firstOrFail();
        $inv = TradeInvestigation::query()->where('trade_id', $trade->id)->firstOrFail();

        $this->assertSame('COMPLETED', $inv->status);
        $this->assertSame('LOSS', $inv->outcome_type);
        $this->assertSame('STOP_LOSS', $inv->exit_category);
        $this->assertFalse($inv->is_partial_close);
        $this->assertArrayHasKey('rsi_14', $inv->entry_indicators_json);
        $this->assertArrayHasKey('adx_14', $inv->entry_indicators_json);
        $this->assertArrayHasKey('ema_20', $inv->entry_indicators_json);

        // Entry indicator snapshot MUST NOT include candles after entryTime.
        $this->assertLessThanOrEqual(
            $entryTime->format('Y-m-d H:i:s'),
            (string) ($inv->entry_indicators_json['last_candle_time'] ?? '')
        );
        $this->assertLessThan(
            150.0,
            (float) ($inv->entry_indicators_json['ema_20'] ?? 999.0)
        );

        // Loss insights contain correlation-vs-causation safety classification.
        $lossInsights = TradeLearningInsight::query()
            ->where('investigation_id', $inv->id)
            ->where('insight_type', 'LOSS_FACTOR')
            ->get();
        $this->assertNotEmpty($lossInsights);
        $this->assertContains($inv->primary_classification, ['CONFIRMED', 'LIKELY', 'POSSIBLE']);

        // Calling investigate() again MUST NOT duplicate reports, investigations, or alerts.
        $alertCountBefore = LearningAlert::query()->where('user_id', $this->userA->id)->count();
        app(PostTradeInvestigationService::class)->investigate($trade);
        InvestigateCompletedTradeJob::dispatchSync($trade->id);

        $this->assertSame(1, TradeInvestigation::query()->where('trade_id', $trade->id)->count());
        $this->assertSame(1, TradeErrorReport::query()->where('trade_id', $trade->id)->count());
        $this->assertSame($alertCountBefore, LearningAlert::query()->where('user_id', $this->userA->id)->count());

        // Single losing trade MUST NOT generate a hypothesis/experiment or mutate active strategy parameters.
        $this->assertSame(0, LearningHypothesis::query()->where('user_id', $this->userA->id)->count());
        $this->assertSame(0, LearningExperiment::query()->where('user_id', $this->userA->id)->count());
    }

    public function test_partial_close_and_fifo_allocations_investigate_cleanly(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $engine = app(ManualPaperTradingEngine::class);

        $engine->placeOrder($portfolio, [
            'instrument_id' => $this->instrument->id,
            'strategy_id' => $this->strategy->id,
            'side' => OrderSide::Buy->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 1,
            'stop_loss_price' => 118.00,
            'target_price' => 130.00,
        ]);

        $this->instrument->update(['last_price' => 122.00]);
        $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $this->instrument->id,
            'strategy_id' => $this->strategy->id,
            'side' => OrderSide::Buy->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 2,
            'stop_loss_price' => 120.50,
            'target_price' => 130.00,
        ]);

        // Partial SELL of 2 shares spans FIFO Buy Lot #1 (1 share) + Buy Lot #2 (1 share), leaving 1 open.
        $this->instrument->update(['last_price' => 128.00]);
        $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $this->instrument->id,
            'strategy_id' => $this->strategy->id,
            'side' => OrderSide::Sell->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 2,
            'exit_reason' => 'MANUAL_SELL',
        ]);

        $trade1 = PaperTrade::query()->firstOrFail();
        $inv1 = TradeInvestigation::query()->where('trade_id', $trade1->id)->firstOrFail();
        $this->assertTrue($inv1->is_partial_close);
        $this->assertSame(2, $inv1->fifo_lots_count);
        $this->assertSame('MANUAL', $inv1->exit_category);

        // Close remaining 1 share -> second independent TradeInvestigation.
        $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $this->instrument->id,
            'strategy_id' => $this->strategy->id,
            'side' => OrderSide::Sell->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 1,
            'exit_reason' => 'TARGET',
        ]);

        $this->assertSame(2, TradeInvestigation::query()->count());
        $secondInv = TradeInvestigation::query()->latest('id')->firstOrFail();
        $this->assertSame('TARGET', $secondInv->exit_category);
    }

    public function test_winning_pattern_recognition_missing_data_and_failure_alerts(): void
    {
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);

        // 1. Missing candles -> INSUFFICIENT_DATA cleanly (no crash, no fabrication).
        $missingTrade = PaperTrade::query()->create([
            'portfolio_id' => $portfolio->id,
            'instrument_id' => $this->instrument->id,
            'strategy_id' => $this->strategy->id,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 2,
            'entry_price' => 120.00,
            'exit_price' => 117.00,
            'stop_loss_price' => 117.00,
            'target_price' => 126.00,
            'gross_pnl' => -6.00,
            'total_charges' => 0.30,
            'net_pnl' => -6.30,
            'return_pct' => -2.62,
            'holding_seconds' => 300,
            'exit_reason' => 'STOP_LOSS',
            'entered_at' => Carbon::parse('2026-10-01 10:00:00'),
            'exited_at' => Carbon::parse('2026-10-01 10:05:00'),
        ]);

        app(PostTradeInvestigationService::class)->investigate($missingTrade);
        $missingInv = TradeInvestigation::query()->where('trade_id', $missingTrade->id)->firstOrFail();
        $this->assertSame('INSUFFICIENT_DATA', $missingInv->status);
        $this->assertTrue(TradeLearningInsight::query()
            ->where('investigation_id', $missingInv->id)
            ->where('category_code', 'STALE_OR_INCOMPLETE_DATA')
            ->exists());

        // 2. Job failure path records status=FAILED & deduplicated LEARNING_INVESTIGATION_FAILED alert.
        $failedTrade = PaperTrade::query()->create([
            'portfolio_id' => $portfolio->id,
            'instrument_id' => $this->instrument->id,
            'strategy_id' => $this->strategy->id,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 1,
            'entry_price' => 120.00,
            'exit_price' => 125.00,
            'gross_pnl' => 5.00,
            'total_charges' => 0.20,
            'net_pnl' => 4.80,
            'return_pct' => 4.00,
            'holding_seconds' => 600,
            'exit_reason' => 'TARGET',
            'entered_at' => Carbon::parse('2026-10-02 10:00:00'),
            'exited_at' => Carbon::parse('2026-10-02 10:10:00'),
        ]);

        $job = new InvestigateCompletedTradeJob($failedTrade->id);
        $job->failed(new RuntimeException('Simulated investigation timeout'));
        $job->failed(new RuntimeException('Simulated investigation timeout'));

        $this->assertSame('FAILED', TradeInvestigation::query()->where('trade_id', $failedTrade->id)->value('status'));
        $this->assertSame(1, LearningAlert::query()
            ->where('user_id', $this->userA->id)
            ->where('alert_type', 'LEARNING_INVESTIGATION_FAILED')
            ->count());

        // 3. Two winning trades with strong trend candles detect reusable WIN_PATTERN + SUCCESSFUL_PATTERN_DETECTED alert.
        $winInstrument = Instrument::query()->create([
            'symbol' => 'RELIANCE',
            'exchange' => 'NSE',
            'name' => 'Reliance (DEMO)',
            'series' => 'EQ',
            'last_price' => 150.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        $start = Carbon::parse('2026-08-01 15:30:00');
        for ($i = 0; $i < 70; $i++) {
            $close = round(100.0 + ($i * 0.8), 2);
            MarketCandle::query()->create([
                'instrument_id' => $winInstrument->id,
                'timeframe' => '1d',
                'candle_time' => $start->copy()->addDays($i),
                'open' => round($close - 0.5, 2),
                'high' => round($close + 0.6, 2),
                'low' => round($close - 0.6, 2),
                'close' => $close,
                'volume' => 150000 + ($i * 1000),
                'source' => 'demo_simulated',
                'is_demo' => true,
            ]);
        }

        for ($w = 1; $w <= 2; $w++) {
            $winTrade = PaperTrade::query()->create([
                'portfolio_id' => $portfolio->id,
                'instrument_id' => $winInstrument->id,
                'strategy_id' => $this->strategy->id,
                'trading_style' => TradingStyle::Swing->value,
                'quantity' => 2,
                'entry_price' => 145.00,
                'exit_price' => 153.00,
                'stop_loss_price' => 142.00,
                'target_price' => 153.00,
                'gross_pnl' => 16.00,
                'total_charges' => 0.40,
                'net_pnl' => 15.60,
                'return_pct' => 5.38,
                'holding_seconds' => 86400,
                'exit_reason' => 'TARGET',
                'entered_at' => $start->copy()->addDays(60 + $w),
                'exited_at' => $start->copy()->addDays(61 + $w),
            ]);

            app(PostTradeInvestigationService::class)->investigate($winTrade);
        }

        $this->assertGreaterThanOrEqual(
            1,
            LearningHypothesis::query()->where('user_id', $this->userA->id)->where('hypothesis_type', 'WIN_AMPLIFICATION')->count()
        );
        $this->assertGreaterThanOrEqual(
            1,
            LearningAlert::query()->where('user_id', $this->userA->id)->where('alert_type', 'SUCCESSFUL_PATTERN_DETECTED')->count()
        );
        $this->assertTrue(StrategyPerformanceSnapshot::query()
            ->where('portfolio_id', $portfolio->id)
            ->where('strategy_id', $this->strategy->id)
            ->where('snapshot_scope', 'PAPER_LIVE')
            ->exists());
    }

    public function test_hypothesis_validation_version_lineage_isolation_and_no_auto_mutation(): void
    {
        $portfolioA = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $portfolioB = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userB);

        $originalParams = $this->strategy->parameters;
        $this->strategy->update([
            'parameters' => array_merge($originalParams, [
                'atr_sl_multiplier' => 0.6,
                'rsi_min' => 45,
                'rsi_max' => 75,
            ]),
        ]);
        $baselineParams = $this->strategy->fresh()->parameters;

        $t0 = Carbon::parse('2026-09-01 09:15:00');
        $price = 80.0;
        for ($i = 0; $i < 260; $i++) {
            $phase = $i % 9;
            $delta = match ($phase) {
                0 => 0.9, 1 => 0.8, 2 => 0.7, 3 => -0.9, 4 => 0.8, 5 => 0.9, 6 => -0.8, 7 => 0.6, default => -0.5,
            };
            $price = round($price + $delta, 2);
            $open = round($price - ($delta * 0.4), 2);
            MarketCandle::query()->create([
                'instrument_id' => $this->instrument->id,
                'timeframe' => '15m',
                'candle_time' => $t0->copy()->addMinutes($i * 15),
                'open' => $open,
                'high' => round(max($open, $price) + 0.6, 2),
                'low' => round(min($open, $price) - 0.9, 2),
                'close' => $price,
                'volume' => 25000,
                'source' => 'demo_simulated',
                'is_demo' => true,
            ]);
        }

        // User A experiences 2 losing trades -> generates LOSS_MITIGATION hypothesis & PROPOSED experiment, NO auto-mutation.
        for ($k = 1; $k <= 2; $k++) {
            $lossTrade = PaperTrade::query()->create([
                'portfolio_id' => $portfolioA->id,
                'instrument_id' => $this->instrument->id,
                'strategy_id' => $this->strategy->id,
                'trading_style' => TradingStyle::Intraday->value,
                'quantity' => 2,
                'entry_price' => 110.00,
                'exit_price' => 107.00,
                'stop_loss_price' => 107.00,
                'target_price' => 118.00,
                'gross_pnl' => -6.00,
                'total_charges' => 0.30,
                'net_pnl' => -6.30,
                'return_pct' => -2.86,
                'holding_seconds' => 900,
                'exit_reason' => 'STOP_LOSS',
                'entered_at' => $t0->copy()->addMinutes(200 + ($k * 20)),
                'exited_at' => $t0->copy()->addMinutes(215 + ($k * 20)),
            ]);
            app(PostTradeInvestigationService::class)->investigate($lossTrade);
        }

        $hypothesis = LearningHypothesis::query()->where('user_id', $this->userA->id)->firstOrFail();
        $experiment = LearningExperiment::query()->where('user_id', $this->userA->id)->firstOrFail();
        $this->assertSame($experiment->id, $hypothesis->experiment_id);
        $this->assertSame('PROPOSED', $experiment->status);
        $this->assertSame($baselineParams, $this->strategy->fresh()->parameters);

        // User B must NOT see User A's insights, hypotheses, investigations, or experiments on /learning.
        $this->actingAs($this->userB)
            ->get('/learning')
            ->assertOk()
            ->assertDontSee($hypothesis->title)
            ->assertDontSee($experiment->title);

        $this->actingAs($this->userA)
            ->get('/learning')
            ->assertOk()
            ->assertSee($hypothesis->title);

        // Out-of-sample validation creates BACKTEST_OOS + CANDIDATE_EVALUATION snapshots & ModelVersion history (still NOT promoted).
        $validator = app(ExperimentValidationService::class);
        $validated = $validator->validateOnUnseenData($experiment, $this->instrument, '15m');

        $this->assertSame('VALIDATED', $validated->status);
        $this->assertNotNull($validated->baseline_model_version_id);
        $this->assertNotNull($validated->candidate_model_version_id);
        $this->assertTrue(ModelVersion::query()->whereKey($validated->baseline_model_version_id)->firstOrFail()->is_promoted);
        $this->assertFalse(ModelVersion::query()->whereKey($validated->candidate_model_version_id)->firstOrFail()->is_promoted);
        $this->assertSame('TESTING', $hypothesis->fresh()->status);

        // Repeating identical validation call deduplicates the alert cleanly.
        $valAlertsBefore = LearningAlert::query()->where('user_id', $this->userA->id)->where('alert_type', 'EXPERIMENT_VALIDATED')->count();
        $validator->validateOnUnseenData($validated->fresh(), $this->instrument, '15m');
        $this->assertSame(
            $valAlertsBefore,
            LearningAlert::query()->where('user_id', $this->userA->id)->where('alert_type', 'EXPERIMENT_VALIDATED')->count()
        );

        // Verify paper-only safety invariants remain intact.
        $this->assertTrue((bool) config('trading.paper_only'));
        $this->assertFalse((bool) config('trading.real_trading_enabled'));
        $this->assertSame(0, StrategyPerformanceSnapshot::query()->where('portfolio_id', $portfolioB->id)->count());
    }

    public function test_phase2_migration_rollback_and_forward_compatibility(): void
    {
        $this->assertTrue(Schema::hasTable('trade_investigations'));
        $this->assertTrue(Schema::hasTable('trade_learning_insights'));
        $this->assertTrue(Schema::hasTable('learning_hypotheses'));
        $this->assertTrue(Schema::hasTable('strategy_performance_snapshots'));

        Artisan::call('migrate:rollback', ['--path' => 'database/migrations/2026_01_09_000001_phase_p2_1_learning_integrity_and_dedup.php']);
        $this->assertFalse(Schema::hasColumn('learning_hypotheses', 'owner_scope_id'));
        $this->assertFalse(Schema::hasColumn('learning_alerts', 'owner_scope_id'));

        Artisan::call('migrate:rollback', ['--path' => 'database/migrations/2026_01_08_000001_phase_p2_self_learning_architecture.php']);
        $this->assertFalse(Schema::hasTable('trade_investigations'));
        $this->assertFalse(Schema::hasTable('trade_learning_insights'));
        $this->assertFalse(Schema::hasTable('learning_hypotheses'));
        $this->assertFalse(Schema::hasTable('strategy_performance_snapshots'));

        Artisan::call('migrate');
        $this->assertTrue(Schema::hasTable('trade_investigations'));
        $this->assertTrue(Schema::hasTable('trade_learning_insights'));
        $this->assertTrue(Schema::hasTable('learning_hypotheses'));
        $this->assertTrue(Schema::hasTable('strategy_performance_snapshots'));
        $this->assertTrue(Schema::hasColumn('learning_hypotheses', 'owner_scope_id'));
        $this->assertTrue(Schema::hasColumn('learning_alerts', 'owner_scope_id'));
    }
}
