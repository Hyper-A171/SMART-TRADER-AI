<?php

namespace Tests\Feature;

use App\Enums\OrderSide;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PositionStatus;
use App\Enums\TradingStyle;
use App\Exceptions\PaperOrderRejectedException;
use App\Jobs\InvestigateCompletedTradeJob;
use App\Jobs\RunAutomatedStrategyJob;
use App\Models\AutomationHeartbeat;
use App\Models\Instrument;
use App\Models\LearningExperiment;
use App\Models\LearningHypothesis;
use App\Models\MarketCandle;
use App\Models\MarketDataProviderConnection;
use App\Models\MarketQuote;
use App\Models\PaperOrder;
use App\Models\PaperPosition;
use App\Models\PaperTrade;
use App\Models\StrategyPerformanceSnapshot;
use App\Models\TradeInvestigation;
use App\Models\TradeLearningInsight;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Models\UserStrategySetting;
use App\Services\Learning\LearningPatternService;
use App\Services\Learning\PostTradeInvestigationService;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\MarketData\MarketDataIngestionService;
use App\Services\MarketData\MarketDataProviderManager;
use App\Services\MarketData\MarketDataValidationService;
use App\Services\MarketData\Providers\UpstoxMarketDataProvider;
use App\Services\Strategy\StrategySignalEvaluator;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\ProductionReadinessService;
use App\Services\Trading\RiskManagementService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

class PhaseP22EndToEndReadinessTest extends TestCase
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

    public function test_database_queue_worker_processes_scheduled_jobs_enforces_runner_guard_and_records_failures(): void
    {
        Config::set('queue.default', 'database');

        $portfolioService = app(VirtualPortfolioService::class);
        $portfolio = $portfolioService->getOrCreateLiveMarketPaperPortfolio($this->admin);
        $portfolio->update([
            'automation_enabled' => true,
            'emergency_stop_active' => false,
        ]);

        UserStrategySetting::query()->updateOrCreate(
            ['user_id' => $this->admin->id, 'strategy_id' => $this->strategy->id],
            [
                'is_auto_enabled' => true,
                'preferred_trading_style' => TradingStyle::Intraday->value,
                'risk_per_trade_pct' => 1.0,
            ]
        );

        $instrument = Instrument::query()->create([
            'symbol' => 'TCS',
            'exchange' => 'NSE',
            'name' => 'Tata Consultancy Services',
            'series' => 'EQ',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|INE467B01029',
            'last_price' => 92.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);

        MarketQuote::query()->create([
            'instrument_id' => $instrument->id,
            'provider_code' => 'upstox',
            'data_source' => 'upstox',
            'last_price' => 92.00,
            'open_price' => 90.00,
            'high_price' => 93.00,
            'low_price' => 89.50,
            'close_price' => 92.00,
            'volume' => 150000,
            'freshness_status' => 'FRESH',
            'exchange_timestamp' => Carbon::now()->subSeconds(10),
            'received_at' => Carbon::now()->subSeconds(10),
            'is_demo' => false,
        ]);

        // 1. With TRADING_AUTOMATION_RUNNER_ENABLED=false, queued commands must NOT dispatch trades or create orders.
        Config::set('trading.automation.enabled_in_environment', false);

        Artisan::call('trading:monitor-positions', ['--queued' => true]);
        Artisan::call('trading:run-automation', ['--timeframe' => '15m', '--queued' => true]);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame('IDLE', AutomationHeartbeat::query()->where('runner_key', 'monitor')->value('status'));

        RunAutomatedStrategyJob::dispatch($portfolio->id, $this->strategy->id, $instrument->id, '15m', false);
        $this->assertSame(1, DB::table('jobs')->count());

        Artisan::call('queue:work', ['--stop-when-empty' => true]);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, PaperOrder::query()->count());

        // 2. With runner enabled for isolated queue verification, queued diagnostic + monitor + strategy jobs drain through database queue cleanly.
        Config::set('trading.automation.enabled_in_environment', true);

        Carbon::setTestNow(Carbon::parse('2026-12-11 10:30:00', 'Asia/Kolkata'));
        try {
            $t0Ist = Carbon::parse('2026-12-11 09:15:00', 'Asia/Kolkata');
            for ($i = 0; $i < 40; $i++) {
                $barIst = $t0Ist->copy()->addMinutes(($i - 35) * 15);
                MarketCandle::query()->create([
                    'instrument_id' => $instrument->id,
                    'timeframe' => '15m',
                    'candle_time' => $barIst->format('Y-m-d H:i:s'),
                    'open' => 88.0 + ($i * 0.1),
                    'high' => 88.8 + ($i * 0.1),
                    'low' => 87.6 + ($i * 0.1),
                    'close' => 88.4 + ($i * 0.1),
                    'volume' => 40000 + ($i * 500),
                    'source' => 'upstox',
                    'provider' => 'upstox',
                    'is_demo' => false,
                    'is_completed' => true,
                    'quality_status' => 'VALID',
                ]);
            }

            Artisan::call('trading:queue-diagnostic');
            Artisan::call('trading:monitor-positions', ['--queued' => true]);
            Artisan::call('trading:run-automation', ['--timeframe' => '15m', '--queued' => true]);

            $queuedCount = DB::table('jobs')->count();
            $this->assertGreaterThanOrEqual(2, $queuedCount);

            Artisan::call('queue:work', ['--stop-when-empty' => true]);

            $this->assertSame(0, DB::table('jobs')->count());
            $workerBeat = AutomationHeartbeat::query()->where('runner_key', 'queue_worker')->first();
            $this->assertNotNull($workerBeat);
            $this->assertSame('COMPLETED', $workerBeat->status);

            // Duplicate dispatch for the exact same candle must not duplicate orders (idempotency guard).
            RunAutomatedStrategyJob::dispatch($portfolio->id, $this->strategy->id, $instrument->id, '15m', true);
            Artisan::call('queue:work', ['--stop-when-empty' => true]);
            $this->assertLessThanOrEqual(1, PaperOrder::query()->where('portfolio_id', $portfolio->id)->count());

            // Verify job failed() handling logs error records cleanly without losing retry metadata.
            $failedJob = new RunAutomatedStrategyJob($portfolio->id, $this->strategy->id, $instrument->id, '15m', true);
            $this->assertSame(3, $failedJob->tries);
            $this->assertSame([10, 30, 60], $failedJob->backoff);
            $failedJob->failed(new InvalidArgumentException('Simulated worker transient timeout'));

            $this->assertDatabaseHas('automation_logs', [
                'portfolio_id' => $portfolio->id,
                'decision' => 'ERROR',
                'execution_mode' => 'QUEUE_WORKER',
            ]);

            $investigateJob = new InvestigateCompletedTradeJob(999999);
            $this->assertSame(3, $investigateJob->tries);
            $this->assertSame([15, 60, 180], $investigateJob->backoff);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_end_to_end_22_step_paper_trading_and_self_learning_pipeline_with_manual_promotion_gate(): void
    {
        $this->assertTrue((bool) config('trading.paper_only'));
        $this->assertFalse((bool) config('trading.real_trading_enabled'));

        $calendar = app(ExchangeCalendarService::class);
        $portfolioService = app(VirtualPortfolioService::class);
        $validationService = app(MarketDataValidationService::class);
        $engine = app(ManualPaperTradingEngine::class);
        $riskService = app(RiskManagementService::class);
        $automatedService = app(AutomatedTradingService::class);
        $investigationService = app(PostTradeInvestigationService::class);

        $livePortfolio = $portfolioService->getOrCreateLiveMarketPaperPortfolio($this->admin);
        $demoPortfolio = $portfolioService->getOrCreateDefaultPortfolio($this->user);

        // Step 1-2: Instrument + Upstox IST->UTC genuine candle ingestion + validation rejection checks.
        $stock = Instrument::query()->create([
            'symbol' => 'INFY',
            'exchange' => 'NSE',
            'name' => 'Infosys Ltd',
            'series' => 'EQ',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|INE009A01021',
            'last_price' => 90.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);

        // Bad/incomplete/duplicate candles are rejected before storage.
        $validationReport = $validationService->validateCandles('upstox', $stock, '15m', [
            ['candle_time' => 'bad-date', 'open' => 90, 'high' => 91, 'low' => 89, 'close' => 90],
            ['candle_time' => '2026-12-10 09:15:00', 'open' => 90, 'high' => 88, 'low' => 91, 'close' => 90, 'volume' => 1000],
            ['candle_time' => Carbon::now('Asia/Kolkata')->addHours(2)->format('Y-m-d H:i:s'), 'open' => 90, 'high' => 91, 'low' => 89, 'close' => 90, 'volume' => 1000, 'is_completed' => false],
        ]);
        $this->assertSame(0, count($validationReport['valid']));
        $this->assertSame(3, $validationReport['rejected']);

        $conn = MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox',
            'display_name' => 'Upstox Analytics',
            'auth_mode' => 'analytics_token',
            'is_enabled' => true,
            'connection_status' => 'CONNECTED',
            'encrypted_credentials_json' => ['analytics_token' => 'stub-token'],
            'owner_user_id' => $this->admin->id,
        ]);

        // Seed oscillating 15m candles (bars 0..299) so bars 0..24 give >= 20 warmup bars while remaining strictly prior to walk-forward out-of-sample folds.
        $t0Ist = Carbon::parse('2026-10-01 09:15:00', 'Asia/Kolkata');
        $rawBars = [];
        $price = 88.0;
        for ($i = 0; $i < 300; $i++) {
            $phase = $i % 9;
            $delta = match ($phase) {
                0 => 0.9, 1 => 0.8, 2 => 0.7, 3 => -0.9, 4 => 0.8, 5 => 0.9, 6 => -0.8, 7 => 0.6, default => -0.5,
            };
            $price = round($price + $delta, 2);
            $open = round($price - ($delta * 0.4), 2);
            $barIst = $t0Ist->copy()->addMinutes($i * 15);
            $rawBars[] = [
                'candle_time' => $barIst->format('Y-m-d H:i:s'),
                'candle_end_time' => $barIst->copy()->addMinutes(15)->format('Y-m-d H:i:s'),
                'open' => $open,
                'high' => round(max($open, $price) + 0.6, 2),
                'low' => round(min($open, $price) - 0.9, 2),
                'close' => $price,
                'volume' => 30000 + ($i * 100),
                'is_completed' => true,
                'is_adjusted' => true,
                'adjustment_factor' => null,
            ];
        }

        $fakeUpstox = $this->createStub(UpstoxMarketDataProvider::class);
        $fakeUpstox->method('getHistoricalCandles')->willReturn([
            'ok' => true,
            'candles' => $rawBars,
            'rejection_code' => null,
            'error' => null,
        ]);
        $mgr = $this->createStub(MarketDataProviderManager::class);
        $mgr->method('provider')->willReturn($fakeUpstox);
        $this->app->instance(MarketDataProviderManager::class, $mgr);

        $syncRun = app(MarketDataIngestionService::class)->syncHistoricalCandles(
            $conn,
            $stock,
            '15m',
            $t0Ist->copy(),
            $t0Ist->copy()->addMinutes(299 * 15),
            $this->admin
        );
        $this->assertSame('OK', $syncRun->status);
        $this->assertSame(300, MarketCandle::query()->where('instrument_id', $stock->id)->where('is_demo', false)->count());
        $this->assertSame(
            $calendar->candleTimeToUtc($rawBars[299]['candle_time'])->format('Y-m-d H:i:s'),
            $stock->fresh()->price_updated_at?->format('Y-m-d H:i:s')
        );

        // Step 3-4: DEMO vs LIVE_MARKET_PAPER price resolution refuses fallback to instruments.last_price (returns 0.0) when fresh quote missing on LIVE_MARKET_PAPER.
        $stock->refresh();
        $this->assertSame(0.0, $portfolioService->resolveMarketPrice($stock, $this->admin->id, $livePortfolio));
        $this->assertEqualsWithDelta((float) $stock->last_price, $portfolioService->resolveMarketPrice($stock, $this->user->id, $demoPortfolio), 0.001);

        $entry1Utc = $calendar->candleTimeToUtc($rawBars[21]['candle_time']);
        $exit1Utc = $calendar->candleTimeToUtc($rawBars[23]['candle_time']);
        $entry2Utc = $calendar->candleTimeToUtc($rawBars[22]['candle_time']);
        $exit2Utc = $calendar->candleTimeToUtc($rawBars[24]['candle_time']);

        Carbon::setTestNow($entry1Utc);
        try {
            $quote = MarketQuote::query()->create([
                'instrument_id' => $stock->id,
                'provider_code' => 'upstox',
                'data_source' => 'upstox',
                'last_price' => 90.00,
                'open_price' => 89.00,
                'high_price' => 91.00,
                'low_price' => 88.50,
                'close_price' => 90.00,
                'volume' => 120000,
                'freshness_status' => 'FRESH',
                'exchange_timestamp' => Carbon::now(),
                'received_at' => Carbon::now(),
                'is_demo' => false,
            ]);
            $this->assertEqualsWithDelta(90.00, $portfolioService->resolveMarketPrice($stock, $this->admin->id, $livePortfolio), 0.001);
            $this->assertEqualsWithDelta((float) $stock->last_price, $portfolioService->resolveMarketPrice($stock, $this->user->id, $demoPortfolio), 0.001);

            // Step 5-9: Risk check + 1% sizing + idempotent BUY + Position opening (entry ₹90, SL ₹84, target ₹102 -> risk ₹6 + charges <= ₹10).
            $riskAssessment = $riskService->evaluateSimulatedBuyState(
                orderType: OrderType::Market,
                style: TradingStyle::Intraday,
                quantity: 1,
                referencePrice: 90.00,
                limitPrice: null,
                stopLossPrice: 84.00,
                targetPrice: 102.00,
                availableCash: (float) $livePortfolio->available_cash,
                equity: $livePortfolio->totalPortfolioValue(),
                dailyStartEquity: (float) $livePortfolio->daily_start_equity,
                dailyRealisedPnl: (float) $livePortfolio->daily_realised_pnl,
                unrealisedPnl: (float) $livePortfolio->unrealised_pnl,
                riskPerTradePct: (float) $livePortfolio->risk_per_trade_pct,
                maxDailyLossPct: (float) $livePortfolio->max_daily_loss_pct,
                maxAggregateRiskPct: (float) config('trading.max_aggregate_open_risk_pct', 3.0),
            );
            $this->assertTrue($riskAssessment['passed']);

            $buyKey = sprintf('e2e:%d:%d:%d:15m:loss1:BUY', $livePortfolio->id, $this->strategy->id, $stock->id);
            $buyOrder1 = $engine->placeOrder($livePortfolio, [
                'instrument_id' => $stock->id,
                'side' => OrderSide::Buy->value,
                'order_type' => OrderType::Market->value,
                'trading_style' => TradingStyle::Intraday->value,
                'quantity' => 1,
                'stop_loss_price' => 84.00,
                'target_price' => 102.00,
                'strategy_id' => $this->strategy->id,
                'idempotency_key' => $buyKey,
            ]);
            $dupBuy = $engine->placeOrder($livePortfolio, [
                'instrument_id' => $stock->id,
                'side' => OrderSide::Buy->value,
                'order_type' => OrderType::Market->value,
                'trading_style' => TradingStyle::Intraday->value,
                'quantity' => 1,
                'stop_loss_price' => 84.00,
                'target_price' => 102.00,
                'strategy_id' => $this->strategy->id,
                'idempotency_key' => $buyKey,
            ]);
            $this->assertSame($buyOrder1->id, $dupBuy->id);
            $this->assertSame(OrderStatus::Filled, $buyOrder1->status);

            $position = PaperPosition::query()->where('portfolio_id', $livePortfolio->id)->where('status', PositionStatus::Open->value)->firstOrFail();
            $this->assertSame(1, $position->quantity);

            // Step 10-13: Simulate quote dropping to ₹83.50 (below SL ₹84.00) -> monitorOpenPositionsAndLimitOrders executes SELL + FIFO trade + charges + realized P&L.
            Carbon::setTestNow($exit1Utc);
            $quote->update([
                'last_price' => 83.50,
                'close_price' => 83.50,
                'exchange_timestamp' => Carbon::now(),
                'received_at' => Carbon::now(),
            ]);
            $stock->update(['last_price' => 83.50, 'price_updated_at' => Carbon::now()]);

            Config::set('trading.automation.enabled_in_environment', true);
            try {
                $monitorSummary = $automatedService->monitorOpenPositionsAndLimitOrders($livePortfolio->fresh());
            } finally {
                Config::set('trading.automation.enabled_in_environment', false);
            }
            $this->assertGreaterThanOrEqual(1, (int) ($monitorSummary['stop_loss_exits'] ?? 0));

            $trade1 = PaperTrade::query()->where('portfolio_id', $livePortfolio->id)->orderBy('id')->firstOrFail();
            $this->assertSame('STOP_LOSS', $trade1->exit_reason);
            $this->assertGreaterThan(0.0, (float) $trade1->total_charges);
            $this->assertLessThan(0.0, (float) $trade1->net_pnl);

            // Step 14-18: Verify after-commit investigation ran COMPLETED with zero look-ahead beyond exit1Utc, insight & snapshot created, and 1st loss creates 0 hypotheses.
            $report1 = $investigationService->investigate($trade1->fresh());
            $inv1 = TradeInvestigation::query()->where('trade_id', $trade1->id)->firstOrFail();
            $this->assertSame('COMPLETED', $inv1->status);
            $this->assertSame($rawBars[21]['candle_time'], $inv1->entry_indicators_json['last_candle_time']);
            $this->assertSame($rawBars[23]['candle_time'], $inv1->exit_indicators_json['last_candle_time']);
            $this->assertNotNull($report1->id);
            $this->assertGreaterThanOrEqual(1, TradeLearningInsight::query()->where('trade_id', $trade1->id)->count());
            $this->assertGreaterThanOrEqual(1, StrategyPerformanceSnapshot::query()->where('portfolio_id', $livePortfolio->id)->count());
            $this->assertSame(0, LearningHypothesis::query()->where('portfolio_id', $livePortfolio->id)->count());

            // Second losing trade triggers repeated pattern -> LearningHypothesis + PROPOSED experiment (NOT auto-promoted).
            Carbon::setTestNow($entry2Utc);
            $quote->update(['last_price' => 90.00, 'close_price' => 90.00, 'exchange_timestamp' => Carbon::now(), 'received_at' => Carbon::now()]);
            $stock->update(['last_price' => 90.00]);
            $engine->placeOrder($livePortfolio->fresh(), [
                'instrument_id' => $stock->id,
                'side' => OrderSide::Buy->value,
                'order_type' => OrderType::Market->value,
                'trading_style' => TradingStyle::Intraday->value,
                'quantity' => 1,
                'stop_loss_price' => 84.00,
                'target_price' => 102.00,
                'strategy_id' => $this->strategy->id,
                'idempotency_key' => (string) Str::uuid(),
            ]);
            Carbon::setTestNow($exit2Utc);
            $quote->update(['last_price' => 83.50, 'close_price' => 83.50, 'exchange_timestamp' => Carbon::now(), 'received_at' => Carbon::now()]);
            $stock->update(['last_price' => 83.50]);
            Config::set('trading.automation.enabled_in_environment', true);
            try {
                $automatedService->monitorOpenPositionsAndLimitOrders($livePortfolio->fresh());
            } finally {
                Config::set('trading.automation.enabled_in_environment', false);
            }

            $trade2 = PaperTrade::query()->where('portfolio_id', $livePortfolio->id)->where('id', '>', $trade1->id)->firstOrFail();

            // Step 19: Failed investigation state recovers cleanly when re-investigated (since sync afterCommit already ran COMPLETED on close).
            TradeInvestigation::query()
                ->where('trade_id', $trade2->id)
                ->update([
                    'status' => 'FAILED',
                    'failure_reason' => 'Simulated transient failure prior to retry',
                ]);
            $this->assertSame('FAILED', TradeInvestigation::query()->where('trade_id', $trade2->id)->value('status'));
            $investigationService->investigate($trade2->fresh());
            $this->assertSame('COMPLETED', TradeInvestigation::query()->where('trade_id', $trade2->id)->value('status'));
        } finally {
            Carbon::setTestNow();
        }

        // At least 1 LearningHypothesis + PROPOSED LearningExperiment exists for this user/portfolio; strategy params stay UNCHANGED.
        $hypothesis = LearningHypothesis::query()->where('portfolio_id', $livePortfolio->id)->first();
        $this->assertNotNull($hypothesis);
        $experiment = LearningExperiment::query()->where('portfolio_id', $livePortfolio->id)->firstOrFail();
        $this->assertSame('PROPOSED', $experiment->status);
        $this->assertEqualsWithDelta(1.5, (float) $this->strategy->fresh()->parameters['atr_sl_multiplier'], 0.001);

        // Extend genuine series (bars 300..479) for >= 10 statistically significant OOS trades in walk-forward validation.
        for ($i = 300; $i < 480; $i++) {
            $phase = $i % 9;
            $delta = match ($phase) {
                0 => 0.9, 1 => 0.8, 2 => 0.7, 3 => -0.9, 4 => 0.8, 5 => 0.9, 6 => -0.8, 7 => 0.6, default => -0.5,
            };
            $price = round($price + $delta, 2);
            $open = round($price - ($delta * 0.4), 2);
            $barIst = $t0Ist->copy()->addMinutes($i * 15);
            MarketCandle::query()->create([
                'instrument_id' => $stock->id,
                'timeframe' => '15m',
                'candle_time' => $barIst->format('Y-m-d H:i:s'),
                'candle_end_time' => $barIst->copy()->addMinutes(15)->format('Y-m-d H:i:s'),
                'open' => $open,
                'high' => round(max($open, $price) + 0.6, 2),
                'low' => round(min($open, $price) - 0.9, 2),
                'close' => $price,
                'volume' => 30000 + ($i * 100),
                'source' => 'upstox',
                'provider' => 'upstox',
                'is_demo' => false,
                'is_completed' => true,
                'is_adjusted' => true,
            ]);
        }

        // Step 20-22: Walk-forward validation on non-overlapping genuine candles validates wider SL candidate (1.5) against tighter baseline (0.6), while strategy parameters require explicit admin approval.
        $baselineParams = app(StrategySignalEvaluator::class)->validateParametersForCode((string) $this->strategy->code, $this->strategy->parameters ?? []);
        $tightBaseline = array_merge($baselineParams, [
            'atr_sl_multiplier' => 0.6,
            'rsi_min' => 45,
            'rsi_max' => 75,
        ]);
        $this->strategy->update(['parameters' => $tightBaseline]);

        $experiment->update([
            'proposed_changes_json' => [
                'candidate_parameters' => array_merge($tightBaseline, [
                    'atr_sl_multiplier' => 1.5,
                    'reward_ratio' => 1.5,
                ]),
                'hypothesis_window' => [
                    'start_utc' => $t0Ist->copy()->utc()->toIso8601String(),
                    'end_utc' => $t0Ist->copy()->addMinutes(24 * 15)->utc()->toIso8601String(),
                    'instrument_id' => $stock->id,
                ],
            ],
        ]);

        // Non-owner user cannot validate or promote another user's experiment.
        $this->actingAs($this->user)
            ->post('/learning/experiments/'.$experiment->id.'/validate', [
                'instrument_id' => $stock->id,
                'timeframe' => '15m',
            ])
            ->assertStatus(403);

        $this->actingAs($this->admin)
            ->post('/learning/experiments/'.$experiment->id.'/validate', [
                'instrument_id' => $stock->id,
                'timeframe' => '15m',
            ])
            ->assertRedirect('/learning');

        $validated = $experiment->fresh();
        $this->assertSame('VALIDATED', $validated->status);
        $this->assertTrue($validated->passed_unseen_validation);
        $this->assertEqualsWithDelta(0.6, (float) $this->strategy->fresh()->parameters['atr_sl_multiplier'], 0.001);

        $otherUserSetting = UserStrategySetting::query()->updateOrCreate(
            ['user_id' => $this->user->id, 'strategy_id' => $this->strategy->id],
            [
                'is_auto_enabled' => true,
                'preferred_trading_style' => TradingStyle::Intraday->value,
                'custom_parameters' => null,
            ]
        );

        // Non-admin user cannot promote; admin explicit promotion activates the candidate safely while isolating other auto-enabled users.
        $this->actingAs($this->user)
            ->post('/learning/experiments/'.$validated->id.'/promote')
            ->assertStatus(403);

        $this->actingAs($this->admin)
            ->post('/learning/experiments/'.$validated->id.'/promote')
            ->assertRedirect('/learning');

        $this->assertSame('PROMOTED', $validated->fresh()->status);
        $this->assertSame('ACCEPTED', $hypothesis->fresh()->status);
        $this->assertEqualsWithDelta(1.5, (float) $this->strategy->fresh()->parameters['atr_sl_multiplier'], 0.001);
        $this->assertEqualsWithDelta(0.6, (float) ($otherUserSetting->fresh()->custom_parameters['atr_sl_multiplier'] ?? 0), 0.001);
    }

    public function test_production_readiness_service_reports_explicit_health_statuses_migration_state_and_learning_telemetry(): void
    {
        Config::set('queue.default', 'database');

        $portfolioService = app(VirtualPortfolioService::class);
        $portfolio = $portfolioService->getOrCreateLiveMarketPaperPortfolio($this->admin);
        $readinessService = app(ProductionReadinessService::class);

        // 1. Fresh database queue with no queue_worker heartbeat -> NOT_VERIFIED; migrations -> HEALTHY; risk -> HEALTHY.
        $initial = $readinessService->evaluate($portfolio);
        $statuses = $initial['component_statuses'];

        $this->assertSame('HEALTHY', $statuses['database_migrations']);
        $this->assertSame('NOT_VERIFIED', $statuses['queue_worker']);
        $this->assertSame('HEALTHY', $statuses['risk_paper_safety']);
        $this->assertSame('NOT_CONFIGURED', $statuses['owner_activation']);

        // 2. Dispatch & run QueueHealthDiagnosticJob via queue:work -> queue_worker becomes HEALTHY.
        Artisan::call('trading:queue-diagnostic');
        Artisan::call('queue:work', ['--stop-when-empty' => true]);
        $afterWorker = $readinessService->evaluate($portfolio);
        $this->assertSame('HEALTHY', $afterWorker['component_statuses']['queue_worker']);

        // 3. Failed job row makes queue_worker explicitly FAILED.
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'Simulated failure',
            'failed_at' => Carbon::now(),
        ]);
        $withFailedJob = $readinessService->evaluate($portfolio);
        $this->assertSame('FAILED', $withFailedJob['component_statuses']['queue_worker']);

        // 4. Investigation health transitions: uninvestigated PaperTrade -> WARNING; FAILED TradeInvestigation -> FAILED.
        $instrument = Instrument::query()->create([
            'symbol' => 'WIPRO',
            'exchange' => 'NSE',
            'name' => 'Wipro',
            'series' => 'EQ',
            'last_price' => 500.00,
            'is_watchlist' => true,
            'is_active' => true,
        ]);
        $buy = PaperOrder::query()->create([
            'portfolio_id' => $portfolio->id,
            'instrument_id' => $instrument->id,
            'side' => OrderSide::Buy,
            'order_type' => OrderType::Market,
            'trading_style' => TradingStyle::Intraday,
            'quantity' => 1,
            'filled_quantity' => 1,
            'executed_price' => 500.0,
            'status' => OrderStatus::Filled,
            'idempotency_key' => (string) Str::uuid(),
        ]);
        $sell = PaperOrder::query()->create([
            'portfolio_id' => $portfolio->id,
            'instrument_id' => $instrument->id,
            'side' => OrderSide::Sell,
            'order_type' => OrderType::Market,
            'trading_style' => TradingStyle::Intraday,
            'quantity' => 1,
            'filled_quantity' => 1,
            'executed_price' => 505.0,
            'status' => OrderStatus::Filled,
            'idempotency_key' => (string) Str::uuid(),
        ]);
        $trade = PaperTrade::query()->create([
            'portfolio_id' => $portfolio->id,
            'buy_order_id' => $buy->id,
            'sell_order_id' => $sell->id,
            'instrument_id' => $instrument->id,
            'strategy_id' => $this->strategy->id,
            'trading_style' => TradingStyle::Intraday,
            'quantity' => 1,
            'entry_price' => 500.0,
            'exit_price' => 505.0,
            'gross_pnl' => 5.0,
            'total_charges' => 0.5,
            'net_pnl' => 4.5,
            'return_pct' => 0.9,
            'exit_reason' => 'MANUAL_SELL',
            'data_mode' => 'LIVE_MARKET_PAPER',
            'entered_at' => Carbon::now()->subHour(),
            'exited_at' => Carbon::now(),
        ]);

        $pendingEval = $readinessService->evaluate($portfolio);
        $this->assertSame('WARNING', $pendingEval['component_statuses']['investigation_health']);

        app(LearningPatternService::class)->recordFailure(
            $trade,
            new InvalidArgumentException('Test failure status')
        );

        $failedEval = $readinessService->evaluate($portfolio);
        $this->assertSame('FAILED', $failedEval['component_statuses']['investigation_health']);

        foreach ($failedEval['checks'] as $check) {
            $this->assertContains(
                $check['health_status'],
                ['HEALTHY', 'WARNING', 'FAILED', 'NOT_CONFIGURED', 'NOT_VERIFIED'],
                sprintf('Unexpected health_status on check "%s"', $check['key'])
            );
        }
    }

    public function test_artisan_schedule_run_executes_due_jobs_during_nse_open_hours_and_drains_database_queue(): void
    {
        Config::set('queue.default', 'database');
        Config::set('trading.automation.enabled_in_environment', true);

        $portfolioService = app(VirtualPortfolioService::class);
        $portfolio = $portfolioService->getOrCreateDefaultPortfolio($this->user);
        $portfolio->update(['automation_enabled' => true, 'emergency_stop_active' => false]);

        Carbon::setTestNow(Carbon::parse('2026-12-11 10:15:00', 'Asia/Kolkata'));
        try {
            // Confirm scheduler marks monitor & diagnostic due at 10:15 IST and staggered 15m scanner due at 10:17 IST.
            $dueCommands = collect(Schedule::events())
                ->filter(fn ($event): bool => $event->isDue($this->app))
                ->map(fn ($event): string => (string) $event->command)
                ->implode(' | ');

            $this->assertStringContainsString('trading:monitor-positions --queued', $dueCommands);
            $this->assertStringContainsString('trading:queue-diagnostic', $dueCommands);

            Carbon::setTestNow(Carbon::parse('2026-12-11 10:17:00', 'Asia/Kolkata'));
            $dueCommandsStaggered = collect(Schedule::events())
                ->filter(fn ($event): bool => $event->isDue($this->app))
                ->map(fn ($event): string => (string) $event->command)
                ->implode(' | ');
            $this->assertStringContainsString('trading:run-automation --timeframe=15m --queued', $dueCommandsStaggered);

            Artisan::call('trading:monitor-positions', ['--queued' => true]);
            Artisan::call('trading:run-automation', ['--timeframe' => '15m', '--queued' => true]);

            $monitorBeat = AutomationHeartbeat::query()->where('runner_key', 'monitor')->first();
            $schedulerBeat = AutomationHeartbeat::query()->where('runner_key', 'scheduler')->first();
            $scannerBeat = AutomationHeartbeat::query()->where('runner_key', 'scanner_15m')->first();
            $this->assertNotNull($monitorBeat);
            $this->assertNotNull($schedulerBeat);
            $this->assertNotNull($scannerBeat);
            $this->assertContains($monitorBeat->status, ['OK', 'IDLE']);

            $this->assertGreaterThanOrEqual(1, DB::table('jobs')->count());
            Artisan::call('queue:work', [
                '--stop-when-empty' => true,
                '--tries' => 3,
                '--backoff' => 0,
            ]);
            $this->assertSame(0, DB::table('jobs')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_upstox_holiday_contract_malformed_json_and_live_paper_stale_quote_denial(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 11:00:00', 'Asia/Kolkata'));
        $conn = MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox',
            'display_name' => 'Upstox Analytics',
            'auth_mode' => 'analytics_token',
            'is_enabled' => true,
            'connection_status' => 'CONNECTED',
            'encrypted_credentials_json' => ['analytics_token' => 'test-analytics-jwt'],
            'owner_user_id' => $this->admin->id,
        ]);

        Http::fake([
            'https://api.upstox.com/v2/market/holidays' => Http::response([
                'status' => 'success',
                'data' => [
                    ['date' => '2026-12-25', 'description' => 'Christmas', 'holiday_type' => 'TRADING_HOLIDAY'],
                ],
            ], 200),
            'https://api.upstox.com/v2/market/timings/*' => Http::response([
                'status' => 'success',
                'data' => [
                    ['exchange' => 'NSE', 'start_time' => 1797047100000, 'end_time' => 1797069600000],
                ],
            ], 200),
            'https://api.upstox.com/v3/market-quote/ohlc*' => Http::response('not-valid-json', 200),
        ]);

        $provider = app(UpstoxMarketDataProvider::class);
        $holidays = $provider->getMarketHolidays($conn);
        $this->assertTrue($holidays['ok']);
        $this->assertSame('2026-12-25', $holidays['data'][0]['date'] ?? null);

        $timings = $provider->getMarketTimings($conn, '2026-12-11');
        $this->assertTrue($timings['ok']);
        $this->assertSame('NSE', $timings['data'][0]['exchange'] ?? null);

        $inst = Instrument::query()->create([
            'symbol' => 'RELIANCE',
            'exchange' => 'NSE',
            'name' => 'Reliance Industries',
            'series' => 'EQ',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|INE002A01018',
            'last_price' => 1250.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);

        // Malformed/empty JSON quote response must fail cleanly instead of throwing uncaught or saving fake prices.
        $quotesResp = $provider->getMarketQuotes($conn, [$inst]);
        $this->assertFalse($quotesResp['ok']);

        // Stale genuine quote (> max_quote_age_seconds) MUST refuse fallback to instruments.last_price (1250.00).
        MarketQuote::query()->create([
            'instrument_id' => $inst->id,
            'provider_code' => 'upstox',
            'data_source' => 'upstox',
            'last_price' => 95.00,
            'open_price' => 94.00,
            'high_price' => 96.00,
            'low_price' => 93.50,
            'close_price' => 95.00,
            'volume' => 100000,
            'freshness_status' => 'REALTIME',
            'exchange_timestamp' => Carbon::now()->subMinutes(10),
            'received_at' => Carbon::now()->subMinutes(10),
            'is_demo' => false,
        ]);

        $portfolioService = app(VirtualPortfolioService::class);
        $livePortfolio = $portfolioService->getOrCreateLiveMarketPaperPortfolio($this->admin);
        $this->assertSame(0.0, $portfolioService->resolveMarketPrice($inst, $this->admin->id, $livePortfolio));

        $this->expectException(PaperOrderRejectedException::class);
        app(ManualPaperTradingEngine::class)->placeOrder($livePortfolio, [
            'instrument_id' => $inst->id,
            'side' => OrderSide::Buy->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 1,
            'stop_loss_price' => 90.00,
            'target_price' => 105.00,
            'idempotency_key' => (string) Str::uuid(),
        ]);
    }
}
