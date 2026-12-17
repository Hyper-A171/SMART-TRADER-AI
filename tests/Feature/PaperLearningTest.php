<?php

namespace Tests\Feature;

use App\Models\Instrument;
use App\Models\LearningExperiment;
use App\Models\MarketQuote;
use App\Models\ModelVersion;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Services\Learning\PaperLearningService;
use App\Services\MarketData\MarketDataHealthService;
use App\Services\MarketData\MarketDataService;
use App\Services\Strategy\StrategySignalEvaluator;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\VirtualPortfolioService;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaperLearningTest extends TestCase
{
    use RefreshDatabase;

    public function test_repeated_live_data_losses_wait_for_independent_candles_then_reject_no_trade_rule(): void
    {
        Http::preventStrayRequests();
        config(['trading.learning.paper_adaptation' => true, 'telegram.enabled' => false]);
        $this->seed(TradingStrategySeeder::class);
        $owner = User::factory()->admin()->create();
        $p = app(VirtualPortfolioService::class)->getOrCreateLiveMarketPaperPortfolio($owner);
        $p->update(['automation_enabled' => true, 'automation_paused' => false]);
        $s = TradingStrategy::where('code', 'BOLLINGER_MEAN_REVERSION')->firstOrFail();
        $s->update(['is_auto_enabled' => true]);
        $stock = Instrument::create(['symbol' => 'ITC', 'name' => 'ITC', 'exchange' => 'NSE', 'last_price' => 90,
            'provider_instrument_id' => 'NSE_EQ|ITC', 'provider_code' => 'upstox', 'is_active' => true,
            'is_watchlist' => true, 'is_demo_data' => false]);
        $learner = app(PaperLearningService::class);
        $this->travelTo(now('Asia/Kolkata')->setDate(2026, 12, 15)->setTime(11, 0)->utc());
        foreach ([1, 2] as $n) {
            $trade = \App\Models\PaperTrade::create([
                'portfolio_id' => $p->id, 'instrument_id' => $stock->id, 'strategy_id' => $s->id,
                'data_mode' => 'LIVE_MARKET_PAPER', 'data_source' => 'upstox', 'trading_style' => 'INTRADAY',
                'quantity' => 2, 'entry_price' => 90, 'exit_price' => 87, 'stop_loss_price' => 87,
                'target_price' => 96, 'gross_pnl' => -6, 'total_charges' => 0.4, 'net_pnl' => -6.4,
                'return_pct' => -3.56, 'holding_seconds' => 600, 'exit_reason' => 'STOP_LOSS',
                'entered_at' => now()->subDays(14)->subMinutes(20 + $n),
                'exited_at' => now()->subDays(14)->subMinutes(10 + $n),
            ]);
            app(\App\Services\Learning\PostTradeInvestigationService::class)->investigate($trade);
            $this->assertDatabaseCount('learning_experiments', $n - 1);
        }
        $exp = LearningExperiment::sole();
        $this->assertTrue($exp->proposed_changes_json['paper_entry_only']);
        $learner->reviewPending();
        $this->assertSame('PROPOSED', $exp->fresh()->status);
        for ($n = 0; $n < 125; $n++) {
            \App\Models\MarketCandle::create([
                'instrument_id' => $stock->id, 'timeframe' => '15m',
                'candle_time' => \Carbon\Carbon::parse('2026-12-07 09:15')->addDays(intdiv($n, 25))->addMinutes(($n % 25) * 15),
                'open' => 90, 'high' => 91, 'low' => 89, 'close' => 90, 'volume' => 500,
                'is_demo' => false, 'is_completed' => true, 'source' => 'upstox', 'provider' => 'upstox',
            ]);
        }
        $learner->reviewPending();
        $this->assertSame('INSUFFICIENT_DATA', $exp->fresh()->status);
        $this->assertNull($learner->selection($p, $s, $stock, '15m'));
        $this->assertDatabaseCount('paper_orders', 0);
        Http::assertNothingSent();
    }

    public function test_scoped_entry_rule_reaches_paper_fill_without_global_promotion(): void
    {
        Http::preventStrayRequests();
        config(['trading.learning.paper_adaptation' => true, 'telegram.enabled' => false]);
        $this->travelTo(now('Asia/Kolkata')->setDate(2026, 12, 15)->setTime(11, 0)->utc());
        $this->assertFalse(config('trading.real_trading_enabled'));
        $this->seed(TradingStrategySeeder::class);
        $owner = User::factory()->admin()->create();
        $p = app(VirtualPortfolioService::class)->getOrCreateLiveMarketPaperPortfolio($owner);
        $p->update(['automation_enabled' => true, 'automation_paused' => false]);
        $s = TradingStrategy::where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        $s->update(['is_auto_enabled' => true]);
        $i = Instrument::create(['symbol' => 'ITC', 'name' => 'ITC', 'exchange' => 'NSE', 'last_price' => 90,
            'provider_instrument_id' => 'NSE_EQ|ITC', 'provider_code' => 'upstox', 'is_active' => true,
            'is_watchlist' => true, 'is_demo_data' => false]);
        $q = MarketQuote::create(['instrument_id' => $i->id, 'provider_code' => 'upstox', 'data_source' => 'upstox',
            'last_price' => 90, 'exchange_timestamp' => now(), 'received_at' => now(), 'freshness_status' => 'REALTIME', 'is_demo' => false]);
        $learner = app(PaperLearningService::class);
        $base = app(StrategySignalEvaluator::class)->validateAndResolveParameters($s);
        $proposal = PaperLearningService::entryProposal(['baseline_parameters' => $base,
            'candidate_parameters' => array_replace($base, ['rsi_min' => 56, 'reward_ratio' => 4])]);
        $params = $proposal['candidate_parameters'];
        $this->assertSame($base['reward_ratio'], $params['reward_ratio']);
        $model = ModelVersion::create(['strategy_id' => $s->id, 'version' => 'test-paper',
            'model_type' => 'RULE_PARAMETER_TUNING', 'status' => 'VALIDATED', 'is_validated' => true,
            'is_promoted' => false, 'hyperparameters' => $params]);
        $hash = function ($params) {
            ksort($params);

            return hash('sha256', json_encode($params));
        };
        $v = ['paper_scope' => [$owner->id, $p->id, $s->id, $i->id, '15m'], 'instrument_id' => $i->id,
            'timeframe' => '15m', 'passed' => true, 'walk_forward' => ['passed_walk_forward' => true],
            'baseline' => ['total_trades' => 10], 'candidate' => ['total_trades' => 8],
            'baseline_parameters_hash' => $hash($base), 'candidate_parameters_hash' => $hash($params)];
        $exp = LearningExperiment::create(['portfolio_id' => $p->id, 'user_id' => $owner->id,
            'strategy_id' => $s->id, 'title' => 'Test', 'hypothesis' => 'Test', 'status' => 'PROPOSED',
            'candidate_model_version_id' => $model->id, 'proposed_changes_json' => $proposal,
            'validation_results_json' => $v, 'passed_unseen_validation' => false]);
        $this->assertNull($learner->selection($p, $s, $i, '15m'));
        $exp->update(['status' => 'VALIDATED', 'passed_unseen_validation' => true]);
        $this->assertEquals($params, $learner->selection($p, $s, $i, '15m')['parameters']);
        $this->assertNull($learner->selection($p, $s, $i, '1d'));
        $this->assertFalse($model->fresh()->is_promoted);
        $this->mock(MarketDataHealthService::class)->shouldReceive('getHealthSnapshot')->andReturn(['is_usable' => true]);
        $this->mock(MarketDataService::class)->shouldReceive('fetchEligibleFeedForPortfolio')->andReturn([
            'ok' => true, 'data_source' => 'upstox', 'candles' => [], 'latest_candle_time' => now()]);
        $signals = $this->partialMock(StrategySignalEvaluator::class);
        $signals->shouldReceive('evaluate')->twice()->withArgs(fn ($effective) => $effective->parameters == $params)
            ->andReturn(['action' => 'BUY', 'reasons' => ['test'], 'stop_loss_price' => 87, 'target_price' => 98]);
        $engine = app(AutomatedTradingService::class);
        $q->update(['exchange_timestamp' => now()->subSeconds(31)]);
        $engine->evaluateAndExecute($p, $s, $i);
        $this->assertDatabaseCount('paper_orders', 0);
        $q->update(['exchange_timestamp' => now()]);
        $result = $engine->evaluateAndExecute($p, $s, $i);
        $this->assertSame('EXECUTED', $result['status'], json_encode($result));
        $this->assertDatabaseHas('automation_logs', ['portfolio_id' => $p->id, 'strategy_version' => 'paper-exp-'.$exp->id, 'decision' => 'BUY']);
        $this->assertDatabaseHas('paper_orders', ['portfolio_id' => $p->id, 'execution_mode' => 'PAPER', 'status' => 'FILLED']);
        $p->automation_paused = true;
        $this->assertNull($learner->selection($p, $s, $i, '15m'));
        $p->automation_paused = false;
        $model->update(['hyperparameters' => array_replace($params, ['reward_ratio' => 4])]);
        $this->assertNull($learner->selection($p, $s, $i, '15m'));
        $this->assertEquals($base, app(StrategySignalEvaluator::class)->validateAndResolveParameters($s->fresh()));
        Http::assertNothingSent();
    }
}
