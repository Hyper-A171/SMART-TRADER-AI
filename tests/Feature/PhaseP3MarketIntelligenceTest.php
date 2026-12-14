<?php

namespace Tests\Feature;

use App\Enums\TradingStyle;
use App\Models\Instrument;
use App\Models\LearningExperiment;
use App\Models\MarketCandle;
use App\Models\MarketIntelligenceSnapshot;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Services\Learning\ExperimentValidationService;
use App\Services\Math\PerformanceMathService;
use App\Services\Math\StatisticsMathService;
use App\Services\Math\TechnicalIndicatorService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class PhaseP3MarketIntelligenceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Instrument $nhpc;

    private Instrument $sbin;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'trading.paper_only' => true,
            'trading.real_trading_enabled' => false,
            'trading.automation.enabled_in_environment' => false,
        ]);

        $this->user = User::factory()->create();

        $this->nhpc = Instrument::query()->create([
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'name' => 'NHPC Ltd (DEMO)',
            'lot_size' => 1,
            'tick_size' => 0.05,
            'last_price' => 88.50,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
            'data_source' => 'demo',
        ]);

        $this->sbin = Instrument::query()->create([
            'symbol' => 'SBIN',
            'exchange' => 'NSE',
            'name' => 'SBI Ltd (DEMO)',
            'lot_size' => 1,
            'tick_size' => 0.05,
            'last_price' => 790.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
            'data_source' => 'demo',
        ]);
    }

    public function test_p3_statistical_formulas_match_independent_calculations(): void
    {
        $stats = app(StatisticsMathService::class);

        $this->assertSame(12.0, $stats->median([20, 4, 12]));
        $this->assertSame(15.0, $stats->median([10, 20, 30, 5]));

        // Covariance check: X=[1,2,3], Y=[2,4,6] => meanX=2, meanY=4, sum((dx)(dy))=(-1)(-2)+(0)+(1)(2)=4; pop cov=4/3, sample cov=4/2=2
        $this->assertEqualsWithDelta(1.33333333, $stats->covariance([1, 2, 3], [2, 4, 6], sample: false), 1e-6);
        $this->assertEqualsWithDelta(2.0, $stats->covariance([1, 2, 3], [2, 4, 6], sample: true), 1e-6);

        // Z-score check: [10, 20, 30] => mean=20, pop stdDev=sqrt(200/3)=8.1649658 => z(30)=1.22474487
        $this->assertEqualsWithDelta(1.22474487, $stats->zScore([10, 20, 30]), 1e-6);

        $pct = $stats->percentageReturns([100.0, 110.0, 99.0]);
        $this->assertEqualsWithDelta(10.0, $pct[0], 1e-6);
        $this->assertEqualsWithDelta(-10.0, $pct[1], 1e-6);

        $logs = $stats->logReturns([100.0, 110.0]);
        $this->assertEqualsWithDelta(log(1.1), $logs[0], 1e-6);

        $this->expectException(InvalidArgumentException::class);
        $stats->zScore([5.0, 5.0, 5.0]);
    }

    public function test_p3_obv_supertrend_and_sortino_calculations(): void
    {
        $ind = app(TechnicalIndicatorService::class);
        $perf = app(PerformanceMathService::class);

        $candles = [];
        $price = 100.0;
        for ($i = 0; $i < 25; $i++) {
            $step = $i < 15 ? 1.2 : -1.5;
            $open = $price;
            $close = round($price + $step, 2);
            $candles[] = [
                'candle_time' => Carbon::parse('2026-10-01 15:30:00')->addDays($i)->format('Y-m-d H:i:s'),
                'open' => $open,
                'high' => round(max($open, $close) + 0.5, 2),
                'low' => round(min($open, $close) - 0.5, 2),
                'close' => $close,
                'volume' => 10000 + ($i * 200),
            ];
            $price = $close;
        }

        $obv = $ind->obv($candles);
        $this->assertCount(25, $obv);
        $this->assertEquals(10000.0 + 10200.0, $obv[1]); // Up close adds bar 1 volume

        $st = $ind->supertrend($candles, 10, 3.0);
        $this->assertCount(25, $st['trend']);
        $this->assertSame(1, $st['trend'][14]); // Uptrend bullish
        $this->assertSame(-1, $st['trend'][24]); // Sharp reversal bearish
        $this->assertNotNull($st['line'][24]);

        // Sortino check: returns=[0.02, -0.01, 0.03, -0.02], target=0 => downside sq=(0.0001 + 0.0004)/4 => sqrt(0.000125)=0.01118034
        $sortino = $perf->sortinoRatio([0.02, -0.01, 0.03, -0.02], 0.0, 252);
        $this->assertEqualsWithDelta(0.01118034, $sortino['downside_deviation'], 1e-6);
        $this->assertEqualsWithDelta(0.005 / 0.01118034, $sortino['period_sortino'], 1e-3);
    }

    public function test_p3_intelligence_and_lightweight_charts_work_without_upstox_token(): void
    {
        // Seed 45 candles on both NHPC and SBIN (with no Upstox connection saved)
        $baseDay = Carbon::parse('2026-09-01 15:30:00', 'Asia/Kolkata');
        $p1 = 80.0;
        $p2 = 750.0;
        for ($i = 0; $i < 45; $i++) {
            $day = $baseDay->copy()->addDays($i);
            $d1 = ($i === 44) ? 2.5 : (($i % 3 === 0) ? -0.3 : 0.4);
            $p1 = round($p1 + $d1, 2);
            $open = round($p1 - ($d1 * 0.6), 2);
            MarketCandle::query()->create([
                'instrument_id' => $this->nhpc->id,
                'timeframe' => '1d',
                'candle_time' => $day->format('Y-m-d H:i:s'),
                'candle_end_time' => $day->format('Y-m-d H:i:s'),
                'open' => $open,
                'high' => round(max($p1, $open) + 0.4, 2),
                'low' => round(min($p1, $open) - 0.5, 2),
                'close' => $p1,
                'volume' => $i === 44 ? 450000 : 120000, // RVOL spike for FOMO proxy check
                'source' => 'demo_simulated',
                'is_demo' => true,
                'is_completed' => true,
            ]);

            $p2 = round($p2 + 1.2, 2);
            MarketCandle::query()->create([
                'instrument_id' => $this->sbin->id,
                'timeframe' => '1d',
                'candle_time' => $day->format('Y-m-d H:i:s'),
                'candle_end_time' => $day->format('Y-m-d H:i:s'),
                'open' => $p2 - 1.0,
                'high' => $p2 + 1.5,
                'low' => $p2 - 1.5,
                'close' => $p2,
                'volume' => 200000,
                'source' => 'demo_simulated',
                'is_demo' => true,
                'is_completed' => true,
            ]);
        }

        // Unauthenticated API blocked
        $this->getJson('/intelligence/snapshot?instrument_id='.$this->nhpc->id.'&timeframe=1d')->assertStatus(401);

        // Authenticated GET /intelligence/snapshot succeeds without Upstox token and reports P2.5 incomplete notice
        $snap = $this->actingAs($this->user)
            ->getJson('/intelligence/snapshot?instrument_id='.$this->nhpc->id.'&timeframe=1d')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('meta.p25_upstox_token_ready', false)
            ->assertJsonPath('meta.is_demo', true)
            ->assertJsonPath('behaviour.fomo_buying_detected', true)
            ->assertJsonPath('statistics.peer_symbol', 'SBIN');

        $this->assertNotNull($snap->json('indicators.supertrend_direction'));
        $this->assertNotNull($snap->json('behaviour.fear_greed_index'));

        // Authenticated POST /intelligence/compute persists auditable row in market_intelligence_snapshots
        $this->actingAs($this->user)
            ->postJson('/intelligence/compute', [
                'instrument_id' => $this->nhpc->id,
                'timeframe' => '1d',
            ])
            ->assertStatus(201)
            ->assertJsonPath('status', 'PERSISTED');

        $this->assertSame(1, MarketIntelligenceSnapshot::query()->count());

        // Chart API returns Supertrend & OBV for Lightweight Charts UI
        $chartJson = $this->actingAs($this->user)
            ->getJson('/market-data/candles?instrument_id='.$this->nhpc->id.'&timeframe=1d')
            ->assertOk();
        $this->assertArrayHasKey('supertrend', $chartJson->json('indicators'));
        $this->assertArrayHasKey('obv', $chartJson->json('indicators'));

        // Dashboard renders Lightweight Charts + P3 Intelligence strip + explicit P2.5 notice cleanly without paid keys
        $this->actingAs($this->user)
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('TradingView Lightweight Charts')
            ->assertSee('P3 Quantitative &amp; Market Behaviour Proxies', false)
            ->assertSee('P2.5 incomplete until owner adds Upstox Analytics Token', false);

        // Non-owner remains blocked from LIVE_MARKET_PAPER even in P3 endpoints
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->user);
        $portfolio->update(['data_mode' => 'LIVE_MARKET_PAPER']);
        $this->actingAs($this->user)
            ->getJson('/intelligence/snapshot?instrument_id='.$this->nhpc->id.'&timeframe=1d')
            ->assertStatus(403);
    }

    public function test_p3_walk_forward_validation_evaluates_multiple_unseen_windows_without_auto_promotion(): void
    {
        $baseDay = Carbon::parse('2026-07-01 15:30:00', 'Asia/Kolkata');
        $deltas = [0.45, 0.35, -0.50, 0.40, -0.30];
        $close = 80.0;
        for ($i = 0; $i < 90; $i++) {
            $day = $baseDay->copy()->addDays($i);
            $step = $deltas[$i % 5];
            $close = round($close + $step, 2);
            MarketCandle::query()->create([
                'instrument_id' => $this->nhpc->id,
                'timeframe' => '1d',
                'candle_time' => $day->format('Y-m-d H:i:s'),
                'candle_end_time' => $day->format('Y-m-d H:i:s'),
                'open' => round($close - ($step * 0.5), 2),
                'high' => round($close + 0.5, 2),
                'low' => round($close - 0.5, 2),
                'close' => $close,
                'volume' => 120000,
                'source' => 'demo_simulated',
                'is_demo' => true,
                'is_completed' => true,
            ]);
        }

        $strategy = TradingStrategy::query()->create([
            'name' => 'EMA 9/21 + RSI Momentum',
            'code' => 'EMA_RSI_MOMENTUM',
            'trading_style' => TradingStyle::Intraday->value,
            'status' => 'ACTIVE',
            'is_auto_enabled' => true,
            'is_experimental' => false,
            'version' => 'v2',
            'parameters' => [
                'ema_fast' => 9,
                'ema_slow' => 21,
                'rsi_period' => 14,
                'rsi_min' => 50.0,
                'rsi_max' => 70.0,
                'atr_sl_multiplier' => 1.5,
                'reward_ratio' => 2.0,
            ],
        ]);

        $experiment = LearningExperiment::query()->create([
            'user_id' => $this->user->id,
            'strategy_id' => $strategy->id,
            'title' => 'Walk-forward parameter check',
            'status' => 'PROPOSED',
            'hypothesis' => 'Slightly wider RSI ceiling improves momentum capture.',
            'proposed_changes_json' => [
                'candidate_parameters' => [
                    'ema_fast' => 9,
                    'ema_slow' => 21,
                    'rsi_period' => 14,
                    'rsi_min' => 50.0,
                    'rsi_max' => 76.0,
                    'atr_sl_multiplier' => 1.5,
                    'reward_ratio' => 2.0,
                ],
            ],
            'passed_unseen_validation' => false,
            'requires_manual_approval' => true,
        ]);

        $wf = app(ExperimentValidationService::class)->validateWalkForward($experiment, [$this->nhpc], '1d', 3);
        $this->assertSame(3, $wf['folds_evaluated']);
        $this->assertCount(3, $wf['folds']);

        // Strategy parameters must NEVER mutate automatically during walk-forward testing
        $this->assertSame(70.0, (float) $strategy->fresh()->parameters['rsi_max']);
        $this->assertIsArray($experiment->fresh()->walk_forward_json);
    }
}
