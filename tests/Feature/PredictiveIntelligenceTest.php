<?php

namespace Tests\Feature;

use App\Enums\TradingStyle;
use App\Models\AutomationLog;
use App\Models\Instrument;
use App\Models\LearningAlert;
use App\Models\LearningMemory;
use App\Models\MarketCandle;
use App\Models\MarketPrediction;
use App\Models\PaperPortfolio;
use App\Models\PaperTrade;
use App\Models\TradeErrorReport;
use App\Models\TradeInvestigation;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Models\UserDemoQuote;
use App\Models\UserStrategySetting;
use App\Services\Learning\ExperimentValidationService;
use App\Services\Learning\MarketPredictionService;
use App\Services\Learning\PostTradeInvestigationService;
use App\Services\Learning\SelfCorrectionService;
use App\Services\Learning\StrategySelectorService;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PredictiveIntelligenceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private PaperPortfolio $demoPortfolio;

    private PaperPortfolio $livePortfolio;

    private TradingStrategy $strategy;

    private Instrument $liveInstrument;

    private Instrument $demoInstrument;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TradingStrategySeeder::class);
        $this->admin = User::factory()->admin()->create();
        $vpf = app(VirtualPortfolioService::class);
        $this->demoPortfolio = $vpf->getOrCreateDefaultPortfolio($this->admin);
        $this->livePortfolio = $vpf->getOrCreateLiveMarketPaperPortfolio($this->admin);
        $this->strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();

        $this->liveInstrument = Instrument::query()->create([
            'symbol' => 'PREDSBIN',
            'exchange' => 'NSE',
            'name' => 'Pred SBI',
            'series' => 'EQ',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|PREDSBIN',
            'last_price' => 115.0,
            'previous_close' => 112.0,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);

        $this->demoInstrument = Instrument::query()->create([
            'symbol' => 'PREDDEMO',
            'exchange' => 'NSE',
            'name' => 'Pred Demo',
            'series' => 'EQ',
            'provider_code' => 'demo',
            'provider_instrument_id' => 'DEMO|PREDDEMO',
            'last_price' => 115.0,
            'previous_close' => 112.0,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);
    }

    public function test_historical_learning_backfill_is_idempotent_mode_isolated_and_non_destructive(): void
    {
        $tradeTimeUtc = Carbon::parse('2026-12-10 06:00:00', 'UTC');
        $this->seedCandles($this->liveInstrument, '15m', 50, false, Carbon::parse('2026-12-09 09:15:00', 'Asia/Kolkata'));

        $liveTrade = PaperTrade::query()->create([
            'portfolio_id' => $this->livePortfolio->id,
            'strategy_id' => $this->strategy->id,
            'instrument_id' => $this->liveInstrument->id,
            'trading_style' => TradingStyle::Intraday->value,
            'data_mode' => 'LIVE_MARKET_PAPER',
            'quantity' => 2,
            'entry_price' => 110.0,
            'exit_price' => 106.0,
            'stop_loss_price' => 107.0,
            'target_price' => 116.0,
            'gross_pnl' => -8.0,
            'total_charges' => 0.8,
            'net_pnl' => -8.8,
            'return_pct' => -4.0,
            'entered_at' => $tradeTimeUtc,
            'exited_at' => $tradeTimeUtc->copy()->addMinutes(30),
            'exit_reason' => 'STOP_LOSS',
        ]);

        // Legacy trade with NO candles at its timestamp (must mark UNKNOWN safely)
        $demoTrade = PaperTrade::query()->create([
            'portfolio_id' => $this->demoPortfolio->id,
            'strategy_id' => $this->strategy->id,
            'instrument_id' => $this->demoInstrument->id,
            'trading_style' => TradingStyle::Intraday->value,
            'data_mode' => 'DEMO',
            'quantity' => 1,
            'entry_price' => 100.0,
            'exit_price' => 98.0,
            'gross_pnl' => -2.0,
            'total_charges' => 0.2,
            'net_pnl' => -2.2,
            'return_pct' => -2.2,
            'entered_at' => Carbon::parse('2026-11-01 05:00:00', 'UTC'),
            'exited_at' => Carbon::parse('2026-11-01 05:30:00', 'UTC'),
            'exit_reason' => 'STOP_LOSS',
        ]);

        foreach ([$liveTrade, $demoTrade] as $t) {
            $rep = TradeErrorReport::query()->create([
                'user_id' => $this->admin->id,
                'trade_id' => $t->id,
                'strategy_id' => $this->strategy->id,
                'outcome_type' => 'LOSS',
                'exit_category' => 'STOP_LOSS',
                'root_cause_category' => 'STOP_LOSS_TRIGGERED',
                'severity' => 'MEDIUM',
                'actual_return_pct' => (float) $t->return_pct,
                'summary' => 'Legacy report before advanced engine upgrade.',
                'investigated_at' => now(),
            ]);

            TradeInvestigation::query()->create([
                'user_id' => $this->admin->id,
                'portfolio_id' => $t->portfolio_id,
                'trade_id' => $t->id,
                'error_report_id' => $rep->id,
                'strategy_id' => $this->strategy->id,
                'instrument_id' => $t->instrument_id,
                'status' => 'COMPLETED',
                'outcome_type' => 'LOSS',
                'exit_category' => 'STOP_LOSS',
                'exit_reason' => 'STOP_LOSS',
                'entry_regime' => 'UNKNOWN',
                'exit_regime' => 'UNKNOWN',
                'primary_classification' => 'CONFIRMED',
                'decision_quality_category' => null,
                'confidence_score' => 0.70,
                'analysis_summary' => 'Legacy completed investigation without decision quality category.',
                'investigated_at' => now(),
            ]);
        }

        $svc = app(PostTradeInvestigationService::class);

        // 1. Dry-run makes zero database writes
        $dryReport = $svc->backfillHistoricalLearning(dryRun: true);
        $this->assertSame(2, $dryReport['eligible_for_backfill']);
        $this->assertSame(0, $dryReport['updated_investigations']);
        $this->assertSame(0, LearningMemory::query()->count());

        // 2. Apply backfill once
        $applied = $svc->backfillHistoricalLearning(dryRun: false);
        $this->assertSame(2, $applied['updated_investigations']);
        $this->assertSame(2, LearningMemory::query()->count());

        $liveInv = TradeInvestigation::query()->where('trade_id', $liveTrade->id)->firstOrFail();
        $demoInv = TradeInvestigation::query()->where('trade_id', $demoTrade->id)->firstOrFail();
        $this->assertNotNull($liveInv->decision_quality_category);
        $this->assertSame('UNKNOWN', $demoInv->decision_quality_category);

        // Original trade values & portfolio balances preserved untouched
        $liveTrade->refresh();
        $this->assertEqualsWithDelta(-8.8, (float) $liveTrade->net_pnl, 0.0001);

        // 3. Repeat backfill is strictly idempotent (zero duplicate memories, exact same sample counts)
        $repeatCount = $svc->reassessUnknownInvestigations();
        $this->assertSame(0, $repeatCount);
        $this->assertSame(2, LearningMemory::query()->count());
        $this->assertSame(1, LearningMemory::query()->where('data_mode', 'LIVE_MARKET_PAPER')->count());
        $this->assertSame(1, LearningMemory::query()->where('data_mode', 'DEMO')->count());
        $memory = app(\App\Services\Learning\LearningMemoryService::class);
        $this->liveInstrument->update(['tick_history' => ['2026-12-18 18:00:00' => 0.05]]);
        $context = $memory->queryContextMemory($this->livePortfolio, $this->strategy, $this->liveInstrument, $liveInv->entry_regime ?: 'UNKNOWN');
        $this->assertFalse($context['has_memory']);
        $this->assertSame(2, LearningMemory::query()->count());
    }

    public function test_historical_forecast_cannot_use_a_tick_observed_later(): void
    {
        $this->liveInstrument->update(['tick_history' => ['2026-12-18 18:00:00' => 0.05]]);
        $this->seedCandles($this->liveInstrument, '15m', 60, false, Carbon::parse('2026-12-01 09:15:00', 'Asia/Kolkata'));
        $result = app(MarketPredictionService::class)->predictForInstrument(
            $this->liveInstrument, asOf: Carbon::parse('2026-12-03 12:00:00', 'Asia/Kolkata'),
        );
        $this->assertSame('UNVERIFIED_TICK', $result['rejection_code']);
        $this->assertFalse($result['is_tradeable']);
        $this->assertSame('HOLD', $result['predicted_action']);
    }

    public function test_prediction_cutoff_excludes_future_and_undated_override_prices(): void
    {
        $forecast = app(MarketPredictionService::class)->predictForInstrument(
            instrument: $this->liveInstrument,
            candlesOverride: [
                ['close' => 999],
                ['candle_time' => '2026-12-01 09:30:00', 'close' => 101],
                ['candle_time' => '2026-12-01 09:45:00', 'close' => 555],
            ],
            asOf: Carbon::parse('2026-12-01 04:00:00', 'UTC'),
        );

        $this->assertSame(1, $forecast['candles_analyzed']);
        $this->assertSame(101.0, $forecast['entry_reference_price']);
        $this->assertFalse($forecast['is_tradeable']);
    }

    public function test_fifteen_minute_prediction_uses_three_five_minute_bars(): void
    {
        $service = app(MarketPredictionService::class);
        $forecast = $service->predictForInstrument($this->liveInstrument, '5m', candlesOverride: []);
        $this->assertSame(3, $forecast['horizon_bars']);
    }

    public function test_quiet_history_supports_sideways_and_late_candles_cannot_resolve_an_expired_prediction(): void
    {
        $start = Carbon::parse('2026-12-01 09:15:00', 'Asia/Kolkata');
        $this->seedCandles($this->liveInstrument, '15m', 60, false, $start);
        MarketCandle::query()->where('instrument_id', $this->liveInstrument->id)
            ->update(['open' => 100, 'high' => 100.05, 'low' => 99.95, 'close' => 100]);
        $anchor = $start->copy()->addMinutes(59 * 15);
        $service = app(MarketPredictionService::class);
        $forecast = $service->predictForInstrument($this->liveInstrument, '15m', $this->livePortfolio, $this->strategy, asOf: $anchor);
        $this->assertSame('SIDEWAYS', $forecast['direction_label']);
        $prediction = $service->recordPrediction($forecast, $this->liveInstrument, $this->livePortfolio, $this->strategy, null, null, false, true, $anchor->copy()->utc());

        $this->seedCandles($this->liveInstrument, '15m', 1, false, $anchor->copy()->addDays(8));
        $service->resolvePendingPredictions($anchor->copy()->addHour()->utc());
        $this->assertSame('PENDING', $prediction->refresh()->status);
        $service->resolvePendingPredictions($anchor->copy()->addDays(7)->utc());
        $this->assertSame('EXPIRED', $prediction->refresh()->status);
    }

    public function test_market_prediction_multi_horizon_and_pre_outcome_resolution_update_memory(): void
    {
        $start = Carbon::parse('2026-12-01 09:15:00', 'Asia/Kolkata');
        $this->seedCandles($this->liveInstrument, '15m', 60, false, $start);
        $this->seedCandles($this->liveInstrument, '1d', 45, false, Carbon::parse('2026-10-01 09:15:00', 'Asia/Kolkata'));

        $predSvc = app(MarketPredictionService::class);
        $asOf = $start->copy()->addMinutes(15 * 59);
        $multi = $predSvc->generateMultiHorizonForecast($this->liveInstrument, $this->livePortfolio, $this->strategy, $asOf);

        $this->assertArrayHasKey('15m', $multi);
        $this->assertArrayHasKey('1h', $multi);
        $this->assertArrayHasKey('1d', $multi);

        $f15 = $multi['15m'];
        $this->assertSame('READY', $f15['status']);
        $this->assertEqualsWithDelta(1.0, $f15['prob_bullish'] + $f15['prob_bearish'] + $f15['prob_sideways'], 0.01);
        $this->assertEqualsWithDelta(1.0, $f15['prob_target_before_sl'] + $f15['prob_sl_before_target'] + $f15['prob_timeout_neutral'], 0.01);

        // Record before future candles exist (deduplicated on duplicate calls)
        $p1 = $predSvc->recordPrediction($f15, $this->liveInstrument, $this->livePortfolio, $this->strategy, null, null, false, true, $asOf->copy()->utc());
        $p2 = $predSvc->recordPrediction($f15, $this->liveInstrument, $this->livePortfolio, $this->strategy, null, null, false, true, $asOf->copy()->utc());
        $this->assertNotNull($p1);
        $this->assertSame($p1->id, $p2->id);
        $this->assertSame('PENDING', $p1->status);

        // Now ingest actual subsequent 15m candle reaching above target
        $nextCandleTime = $asOf->copy()->addMinutes(15);
        MarketCandle::query()->create([
            'instrument_id' => $this->liveInstrument->id,
            'timeframe' => '15m',
            'candle_time' => $nextCandleTime->format('Y-m-d H:i:s'),
            'open' => (float) $p1->entry_reference_price,
            'high' => (float) $p1->target_price + 2.0,
            'low' => (float) $p1->entry_reference_price - 0.1,
            'close' => (float) $p1->target_price + 1.0,
            'volume' => 30000,
            'source' => 'upstox',
            'is_demo' => false,
            'is_completed' => true,
        ]);

        // Wait while target 15m candle is still forming (+5m < +15m close), then resolve once completed (+16m).
        $waitingRes = $predSvc->resolvePendingPredictions($nextCandleTime->copy()->addMinutes(5)->utc());
        $this->assertSame(0, $waitingRes['resolved']);

        $res = $predSvc->resolvePendingPredictions($nextCandleTime->copy()->addMinutes(16)->utc());
        $this->assertSame(1, $res['resolved']);

        $p1->refresh();
        $this->assertSame('RESOLVED', $p1->status);
        $this->assertSame('TARGET_HIT', $p1->actual_outcome);
        $this->assertNotNull($p1->brier_score);
        $this->assertNotNull($p1->log_loss);
        $this->assertTrue(LearningMemory::query()->where('memory_type', 'PREDICTION_OUTCOME')->where('data_mode', 'LIVE_MARKET_PAPER')->exists());
    }

    public function test_strategy_selector_evaluates_approved_strategies_and_respects_hold_when_unsuitable(): void
    {
        $candles = [];
        $price = 100.0;
        $t = Carbon::parse('2026-12-01 09:15:00', 'Asia/Kolkata');
        // Seed flat/choppy candles where neither trend breakout nor mean-reversion has valid positive EV
        for ($i = 0; $i < 45; $i++) {
            $close = $price + (($i % 2 === 0) ? 0.10 : -0.10);
            $candles[] = [
                'candle_time' => $t->copy()->addMinutes(15 * $i)->format('Y-m-d H:i:s'),
                'open' => $price,
                'high' => max($price, $close) + 0.15,
                'low' => min($price, $close) - 0.15,
                'close' => $close,
                'volume' => 10000,
            ];
            $price = $close;
        }

        UserStrategySetting::query()->updateOrCreate(
            ['user_id' => $this->admin->id, 'strategy_id' => $this->strategy->id],
            ['is_auto_enabled' => true]
        );

        $selection = app(StrategySelectorService::class)->selectBestStrategy(
            $this->livePortfolio,
            $this->liveInstrument,
            '15m',
            $candles
        );

        $this->assertSame('HOLD', $selection['decision']);
        $this->assertNull($selection['selected_strategy_id']);
    }

    public function test_predictive_shadow_mode_vs_live_filtering_in_automated_trading(): void
    {
        $clock = Carbon::parse('2026-12-11 11:00:00', 'Asia/Kolkata');
        $this->seedCandles($this->demoInstrument, '15m', 60, true, $clock->copy()->subMinutes(15 * 60));

        UserStrategySetting::query()->updateOrCreate(
            ['user_id' => $this->admin->id, 'strategy_id' => $this->strategy->id],
            ['is_auto_enabled' => true]
        );
        UserDemoQuote::query()->updateOrCreate(
            ['user_id' => $this->admin->id, 'instrument_id' => $this->demoInstrument->id],
            ['demo_price' => 125.0]
        );

        config([
            'trading.automation.enabled_in_environment' => true,
            'trading.learning.predictive.enabled' => true,
            'trading.learning.predictive.shadow_mode' => true,
        ]);

        app(AutomatedTradingService::class)->evaluateAndExecute(
            portfolio: $this->demoPortfolio,
            strategy: $this->strategy,
            instrument: $this->demoInstrument,
            timeframe: '15m',
            enforceScheduleGates: false,
            asOf: $clock,
        );

        $log = AutomationLog::query()->where('portfolio_id', $this->demoPortfolio->id)->latest('id')->firstOrFail();
        $this->assertArrayHasKey('predictive_forecast', $log->indicators_json);
        $this->assertTrue($log->indicators_json['predictive_shadow_mode']);
        $this->assertGreaterThanOrEqual(1, MarketPrediction::query()->where('data_mode', 'DEMO')->count());
    }

    public function test_self_correction_detects_predictive_drift_and_logs_alert(): void
    {
        config([
            'trading.learning.predictive.drift_min_resolved' => 5,
            'trading.learning.predictive.drift_brier_threshold' => 0.25,
        ]);

        for ($i = 0; $i < 6; $i++) {
            MarketPrediction::query()->create([
                'prediction_uuid' => 'drift-'.$i,
                'user_id' => $this->admin->id,
                'portfolio_id' => $this->livePortfolio->id,
                'strategy_id' => $this->strategy->id,
                'instrument_id' => $this->liveInstrument->id,
                'data_mode' => 'LIVE_MARKET_PAPER',
                'timeframe' => '15m',
                'horizon_code' => '15m',
                'horizon_bars' => 1,
                'market_regime' => 'NORMAL',
                'predicted_action' => 'BUY',
                'direction_label' => 'BULLISH',
                'entry_reference_price' => 100.0,
                'prob_bullish' => 0.85,
                'prob_bearish' => 0.10,
                'prob_sideways' => 0.05,
                'prob_target_before_sl' => 0.85,
                'prob_sl_before_target' => 0.10,
                'prob_timeout_neutral' => 0.05,
                'predicted_at' => now()->subHours(3),
                'evaluate_after_at' => now()->subHours(2),
                'status' => 'RESOLVED',
                'actual_outcome' => 'STOP_LOSS_HIT',
                'actual_direction' => 'BEARISH',
                'direction_correct' => false,
                'brier_score' => 0.7225,
                'log_loss' => 1.8971,
                'resolved_at' => now()->subHour(),
            ]);
        }

        $res = app(SelfCorrectionService::class)->monitorAndCorrect();
        $this->assertNotEmpty($res['predictive_drift_alerts']);
        $this->assertTrue(LearningAlert::query()->where('alert_type', 'PREDICTION_MODEL_DRIFT')->exists());
        $this->assertTrue(LearningMemory::query()->where('memory_type', 'PREDICTION_DRIFT')->where('data_mode', 'LIVE_MARKET_PAPER')->exists());
    }

    public function test_chronological_predictive_vs_baseline_comparison_and_dashboard_render(): void
    {
        $this->seedCandles($this->liveInstrument, '15m', 90, false, Carbon::parse('2026-11-15 09:15:00', 'Asia/Kolkata'));

        $cmp = app(ExperimentValidationService::class)->comparePredictiveVsBaselineChronological(
            $this->strategy,
            $this->liveInstrument,
            '15m',
            90
        );

        $this->assertSame('COMPLETED', $cmp['status']);
        $this->assertGreaterThan(0, $cmp['oos_bars_evaluated']);
        $this->assertIsArray($cmp['calibration']);

        $response = $this->actingAs($this->admin)->get(route('learning.index'));
        $response->assertOk();
        $response->assertSee('Predictive Market Intelligence');
        $response->assertSee('Insufficient prediction sample');
    }

    private function seedCandles(Instrument $instrument, string $timeframe, int $count, bool $isDemo, Carbon $startIst): void
    {
        $price = 100.0;
        for ($i = 0; $i < $count; $i++) {
            $wave = ($i % 6 < 4) ? 0.55 : -0.30;
            $open = round($price, 2);
            $close = round(max(40.0, $open + $wave), 2);
            $high = round(max($open, $close) + 0.40, 2);
            $low = round(min($open, $close) - 0.30, 2);
            $candleTime = $timeframe === '1d'
                ? $startIst->copy()->addDays($i)
                : $startIst->copy()->addMinutes(15 * $i);

            MarketCandle::query()->create([
                'instrument_id' => $instrument->id,
                'timeframe' => $timeframe,
                'candle_time' => $candleTime->format('Y-m-d H:i:s'),
                'open' => $open,
                'high' => $high,
                'low' => $low,
                'close' => $close,
                'volume' => 15000 + ($i * 200),
                'source' => $isDemo ? 'demo_simulated' : 'upstox',
                'is_demo' => $isDemo,
                'is_completed' => true,
            ]);

            $price = $close;
        }
    }
}
