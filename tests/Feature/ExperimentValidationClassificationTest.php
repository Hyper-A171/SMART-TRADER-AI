<?php

namespace Tests\Feature;

use App\Enums\TradingStyle;
use App\Models\BacktestResult;
use App\Models\Instrument;
use App\Models\LearningExperiment;
use App\Models\LearningHypothesis;
use App\Models\MarketCandle;
use App\Models\PaperPortfolio;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Services\Backtesting\BacktestService;
use App\Services\Learning\ExperimentValidationService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Tests\TestCase;

class ExperimentValidationClassificationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private PaperPortfolio $portfolio;

    private TradingStrategy $strategy;

    private Instrument $instrument;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TradingStrategySeeder::class);
        $this->admin = User::factory()->admin()->create();
        $this->portfolio = app(VirtualPortfolioService::class)->getOrCreateLiveMarketPaperPortfolio($this->admin);
        $this->strategy = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        $this->instrument = Instrument::query()->create([
            'symbol' => 'ITCTEST',
            'exchange' => 'NSE',
            'name' => 'ITC Test Ltd',
            'series' => 'EQ',
            'provider_code' => 'upstox',
            'provider_instrument_id' => 'NSE_EQ|ITCTEST',
            'last_price' => 100.00,
            'previous_close' => 99.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);
    }

    public function test_less_than_35_candles_returns_insufficient_data_and_preserves_experiment(): void
    {
        Log::spy();
        $this->seedFlatCandles('15m', 24);
        [$hypothesis, $experiment] = $this->createExperimentFixture([
            'atr_sl_multiplier' => 2.0,
            'rsi_min' => 52,
        ]);

        $originalParams = $this->strategy->parameters;
        $updated = app(ExperimentValidationService::class)->validateExperimentWithWalkForward($experiment, $this->instrument, '15m');

        $this->assertSame('INSUFFICIENT_DATA', $updated->status);
        $this->assertFalse($updated->passed_unseen_validation);
        $this->assertSame('OPEN', $hypothesis->fresh()->status);
        $this->assertSame($originalParams, $this->strategy->fresh()->parameters);
        $this->assertNotEmpty($updated->validation_results_json['insufficient_data_reasons']);

        Log::shouldHaveReceived('info')->withArgs(fn (string $msg): bool => str_contains($msg, 'started'))->once();
        Log::shouldHaveReceived('warning')->withArgs(function (string $msg, array $ctx): bool {
            return str_contains($msg, 'did not validate')
                && $ctx['final_status'] === 'INSUFFICIENT_DATA'
                && $ctx['total_available_candles'] === 24;
        })->once();
    }

    public function test_zero_completed_trades_does_not_reject_as_strategy_failure(): void
    {
        $this->seedFlatCandles('15m', 140);
        [$hypothesis, $experiment] = $this->createExperimentFixture([
            'rsi_min' => 52,
            'atr_sl_multiplier' => 2.0,
        ]);

        $updated = app(ExperimentValidationService::class)->validateExperimentWithWalkForward($experiment, $this->instrument, '15m');

        $this->assertSame('INSUFFICIENT_DATA', $updated->status);
        $this->assertFalse($updated->passed_unseen_validation);
        $this->assertSame('OPEN', $hypothesis->fresh()->status);

        $this->actingAs($this->admin)
            ->get('/learning')
            ->assertOk()
            ->assertSee('INSUFFICIENT_DATA')
            ->assertSee('Insufficient data (not a strategy failure)')
            ->assertSee('Blocked (Insufficient Data)');
    }

    public function test_fewer_than_five_trades_returns_insufficient_data(): void
    {
        $this->seedFlatCandles('15m', 160);
        [, $experiment] = $this->createExperimentFixture(['atr_sl_multiplier' => 2.0]);

        $this->mockBacktestSequence([
            'oos_base' => ['total_trades' => 3, 'final_capital' => 992.0, 'profit_factor' => 0.50, 'expectancy' => -2.67],
            'oos_cand' => ['total_trades' => 3, 'final_capital' => 996.0, 'profit_factor' => 0.70, 'expectancy' => -1.33],
            'wf_base' => ['total_trades' => 2, 'final_capital' => 995.0, 'profit_factor' => 0.50, 'expectancy' => -2.50],
            'wf_cand' => ['total_trades' => 2, 'final_capital' => 1005.0, 'profit_factor' => 1.20, 'expectancy' => 2.50],
        ]);

        $updated = app(ExperimentValidationService::class)->validateExperimentWithWalkForward($experiment, $this->instrument, '15m');

        $this->assertSame('INSUFFICIENT_DATA', $updated->status);
        $this->assertFalse($updated->passed_unseen_validation);
        $this->assertStringContainsString('At least 5 are required', implode(' ', $updated->validation_results_json['insufficient_data_reasons'] ?? []));
    }

    public function test_candidate_profit_factor_below_one_with_sufficient_data_returns_rejected(): void
    {
        Log::spy();
        $this->seedFlatCandles('15m', 160);
        [$hypothesis, $experiment] = $this->createExperimentFixture(['atr_sl_multiplier' => 2.0]);

        $this->mockBacktestSequence([
            'oos_base' => ['total_trades' => 6, 'final_capital' => 990.0, 'profit_factor' => 0.40, 'expectancy' => -1.67],
            'oos_cand' => ['total_trades' => 6, 'final_capital' => 996.0, 'profit_factor' => 0.65, 'expectancy' => -0.67],
            'wf_base' => ['total_trades' => 5, 'final_capital' => 990.0, 'profit_factor' => 0.50, 'expectancy' => -2.00],
            'wf_cand' => ['total_trades' => 5, 'final_capital' => 1005.0, 'profit_factor' => 1.20, 'expectancy' => 1.00],
        ]);

        $updated = app(ExperimentValidationService::class)->validateExperimentWithWalkForward($experiment, $this->instrument, '15m');

        $this->assertSame('REJECTED', $updated->status);
        $this->assertFalse($updated->passed_unseen_validation);
        $this->assertSame('REJECTED', $hypothesis->fresh()->status);
        $this->assertStringContainsString('Candidate profit factor (0.65) is below required 1.00', implode(' ', $updated->validation_results_json['rejection_reasons'] ?? []));

        Log::shouldHaveReceived('warning')->withArgs(fn (string $msg, array $ctx): bool => $ctx['final_status'] === 'REJECTED' && $ctx['candidate_profit_factor'] === 0.65)->once();
    }

    public function test_candidate_net_pnl_not_improving_returns_rejected(): void
    {
        $this->seedFlatCandles('15m', 160);
        [, $experiment] = $this->createExperimentFixture(['atr_sl_multiplier' => 2.0]);

        $this->mockBacktestSequence([
            'oos_base' => ['total_trades' => 6, 'final_capital' => 1020.0, 'profit_factor' => 1.40, 'expectancy' => 3.33],
            'oos_cand' => ['total_trades' => 6, 'final_capital' => 1015.0, 'profit_factor' => 1.50, 'expectancy' => 4.00],
            'wf_base' => ['total_trades' => 5, 'final_capital' => 1005.0, 'profit_factor' => 1.20, 'expectancy' => 1.00],
            'wf_cand' => ['total_trades' => 5, 'final_capital' => 1015.0, 'profit_factor' => 1.60, 'expectancy' => 3.00],
        ]);

        $updated = app(ExperimentValidationService::class)->validateExperimentWithWalkForward($experiment, $this->instrument, '15m');

        $this->assertSame('REJECTED', $updated->status);
        $this->assertStringContainsString('did not strictly improve over baseline', implode(' ', $updated->validation_results_json['rejection_reasons'] ?? []));
    }

    public function test_candidate_expectancy_not_improving_returns_rejected(): void
    {
        $this->seedFlatCandles('15m', 160);
        [, $experiment] = $this->createExperimentFixture(['atr_sl_multiplier' => 2.0]);

        $this->mockBacktestSequence([
            'oos_base' => ['total_trades' => 6, 'final_capital' => 1018.0, 'profit_factor' => 1.30, 'expectancy' => 3.00],
            'oos_cand' => ['total_trades' => 10, 'final_capital' => 1025.0, 'profit_factor' => 1.40, 'expectancy' => 2.50],
            'wf_base' => ['total_trades' => 5, 'final_capital' => 1005.0, 'profit_factor' => 1.15, 'expectancy' => 1.00],
            'wf_cand' => ['total_trades' => 5, 'final_capital' => 1015.0, 'profit_factor' => 1.50, 'expectancy' => 3.00],
        ]);

        $updated = app(ExperimentValidationService::class)->validateExperimentWithWalkForward($experiment, $this->instrument, '15m');

        $this->assertSame('REJECTED', $updated->status);
        $this->assertStringContainsString('Candidate expectancy', implode(' ', $updated->validation_results_json['rejection_reasons'] ?? []));
    }

    public function test_failed_walk_forward_with_sufficient_data_returns_rejected(): void
    {
        $this->seedFlatCandles('15m', 160);
        [, $experiment] = $this->createExperimentFixture(['atr_sl_multiplier' => 2.0]);

        $this->mockBacktestSequence([
            'oos_base' => ['total_trades' => 6, 'final_capital' => 1010.0, 'profit_factor' => 1.20, 'expectancy' => 1.67],
            'oos_cand' => ['total_trades' => 6, 'final_capital' => 1025.0, 'profit_factor' => 1.50, 'expectancy' => 4.17],
            'wf_base' => ['total_trades' => 4, 'final_capital' => 1012.0, 'profit_factor' => 1.40, 'expectancy' => 3.00],
            'wf_cand' => ['total_trades' => 4, 'final_capital' => 1004.0, 'profit_factor' => 1.10, 'expectancy' => 1.00],
        ]);

        $updated = app(ExperimentValidationService::class)->validateExperimentWithWalkForward($experiment, $this->instrument, '15m');

        $this->assertSame('REJECTED', $updated->status);
        $this->assertFalse($updated->passed_unseen_validation);
        $this->assertStringContainsString('walk-forward', implode(' ', $updated->validation_results_json['rejection_reasons'] ?? []));
    }

    public function test_hypothesis_window_overlap_returns_insufficient_data_and_can_retry_after_new_candles(): void
    {
        $this->seedFlatCandles('15m', 160);
        $lastTs = Carbon::parse('2026-11-01 09:15:00', 'Asia/Kolkata')->addMinutes(159 * 15);
        [$hypothesis, $experiment] = $this->createExperimentFixture(['atr_sl_multiplier' => 2.0], [
            'start_utc' => $lastTs->copy()->subHours(2)->utc()->toIso8601String(),
            'end_utc' => $lastTs->copy()->utc()->toIso8601String(),
            'instrument_id' => $this->instrument->id,
        ]);

        $this->mockBacktestSequence([
            'oos_base' => ['total_trades' => 6, 'final_capital' => 1010.0, 'profit_factor' => 1.20, 'expectancy' => 1.67, 'period_start' => $lastTs->copy()->subHours(5), 'period_end' => $lastTs->copy()],
            'oos_cand' => ['total_trades' => 6, 'final_capital' => 1025.0, 'profit_factor' => 1.50, 'expectancy' => 4.17, 'period_start' => $lastTs->copy()->subHours(5), 'period_end' => $lastTs->copy()],
            'wf_base' => ['total_trades' => 5, 'final_capital' => 1005.0, 'profit_factor' => 1.10, 'expectancy' => 1.00],
            'wf_cand' => ['total_trades' => 5, 'final_capital' => 1020.0, 'profit_factor' => 1.50, 'expectancy' => 4.00],
        ]);

        $first = app(ExperimentValidationService::class)->validateExperimentWithWalkForward($experiment, $this->instrument, '15m');

        $this->assertSame('INSUFFICIENT_DATA', $first->status);
        $this->assertSame('OPEN', $hypothesis->fresh()->status);

        // Retry after newer candles arrive beyond the hypothesis window -> now validates cleanly.
        $this->seedFlatCandlesFrom($lastTs->copy()->addDay(), '15m', 300);
        $experiment->update([
            'proposed_changes_json' => array_merge($first->fresh()->proposed_changes_json, [
                'hypothesis_window' => [
                    'start_utc' => $lastTs->copy()->subDays(20)->utc()->toIso8601String(),
                    'end_utc' => $lastTs->copy()->subDays(19)->utc()->toIso8601String(),
                    'instrument_id' => $this->instrument->id,
                ],
            ]),
        ]);
        $this->mockBacktestSequence([
            'oos_base' => ['total_trades' => 6, 'final_capital' => 1010.0, 'profit_factor' => 1.20, 'expectancy' => 1.67, 'period_start' => $lastTs->copy()->addDay(), 'period_end' => $lastTs->copy()->addDays(2)],
            'oos_cand' => ['total_trades' => 6, 'final_capital' => 1025.0, 'profit_factor' => 1.50, 'expectancy' => 4.17, 'period_start' => $lastTs->copy()->addDay(), 'period_end' => $lastTs->copy()->addDays(2)],
            'wf_base' => ['total_trades' => 5, 'final_capital' => 1005.0, 'profit_factor' => 1.10, 'expectancy' => 1.00],
            'wf_cand' => ['total_trades' => 5, 'final_capital' => 1020.0, 'profit_factor' => 1.50, 'expectancy' => 4.00],
        ]);

        $retried = app(ExperimentValidationService::class)->validateExperimentWithWalkForward($experiment->fresh(), $this->instrument, '15m');
        $this->assertSame('VALIDATED', $retried->status);
        $this->assertTrue($retried->passed_unseen_validation);
    }

    public function test_successful_candidate_returns_validated_and_requires_manual_promotion(): void
    {
        Log::spy();
        $this->seedFlatCandles('15m', 160);
        [$hypothesis, $experiment] = $this->createExperimentFixture([
            'atr_sl_multiplier' => 2.0,
            'rsi_min' => 52,
        ]);
        $originalParams = $this->strategy->parameters;

        $baseTrades = array_fill(0, 12, ['net_pnl' => 0.5]);
        $baseTrades[1]['net_pnl'] = 0.2;
        $baseTrades[5]['net_pnl'] = 0.8;
        $candTrades = array_fill(0, 12, ['net_pnl' => 4.2]);
        $candTrades[2]['net_pnl'] = 3.8;
        $candTrades[8]['net_pnl'] = 4.6;

        $this->mockBacktestSequence([
            'oos_base' => ['total_trades' => 12, 'final_capital' => 1006.0, 'profit_factor' => 1.20, 'expectancy' => 0.50, 'trades' => $baseTrades],
            'oos_cand' => ['total_trades' => 12, 'final_capital' => 1050.4, 'profit_factor' => 1.85, 'expectancy' => 4.20, 'trades' => $candTrades],
            'wf_base' => ['total_trades' => 6, 'final_capital' => 1004.0, 'profit_factor' => 1.10, 'expectancy' => 0.67, 'trades' => array_slice($baseTrades, 0, 6)],
            'wf_cand' => ['total_trades' => 6, 'final_capital' => 1025.2, 'profit_factor' => 1.75, 'expectancy' => 4.20, 'trades' => array_slice($candTrades, 0, 6)],
        ]);

        $validated = app(ExperimentValidationService::class)->validateExperimentWithWalkForward($experiment, $this->instrument, '15m');

        $this->assertSame('VALIDATED', $validated->status);
        $this->assertTrue($validated->passed_unseen_validation);
        $this->assertSame('TESTING', $hypothesis->fresh()->status);
        // Manual promotion remains mandatory: strategy parameters must not auto-mutate.
        $this->assertSame($originalParams, $this->strategy->fresh()->parameters);

        Log::shouldHaveReceived('info')->withArgs(fn (string $msg, array $ctx): bool => ($ctx['final_status'] ?? null) === 'VALIDATED')->once();

        $this->actingAs($this->admin)
            ->get('/learning')
            ->assertOk()
            ->assertSee('Approve &amp; Promote', false)
            ->assertSee('Manual approval is required before promotion');

        $this->actingAs($this->admin)
            ->post('/learning/experiments/'.$validated->id.'/promote')
            ->assertRedirect();

        $this->assertSame('PROMOTED', $validated->fresh()->status);
        $this->assertEquals(2.0, (float) $this->strategy->fresh()->parameters['atr_sl_multiplier']);
    }

    public function test_insufficient_data_cannot_be_promoted_and_existing_rejected_remains_rejected(): void
    {
        $this->seedFlatCandles('15m', 20);
        [, $insuff] = $this->createExperimentFixture(['atr_sl_multiplier' => 2.0]);
        $insuff = app(ExperimentValidationService::class)->validateExperimentWithWalkForward($insuff, $this->instrument, '15m');
        $this->assertSame('INSUFFICIENT_DATA', $insuff->status);

        [, $existingRejected] = $this->createExperimentFixture(['atr_sl_multiplier' => 2.25]);
        $existingRejected->update(['status' => 'REJECTED', 'passed_unseen_validation' => false]);

        $this->actingAs($this->admin)
            ->post('/learning/experiments/'.$insuff->id.'/promote')
            ->assertSessionHasErrors('experiment');

        $this->expectException(InvalidArgumentException::class);
        app(ExperimentValidationService::class)->promoteExperiment($existingRejected->fresh());
    }

    public function test_ui_defaults_to_15m_and_selecting_1d_submits_1d_correctly(): void
    {
        $this->seedFlatCandles('1d', 20);
        [, $experiment] = $this->createExperimentFixture(['atr_sl_multiplier' => 2.0]);

        $this->actingAs($this->admin)
            ->get('/learning')
            ->assertOk()
            ->assertSee('<option value="15m" selected>15m</option>', false)
            ->assertSee('<option value="1d">1d</option>', false);

        $this->actingAs($this->admin)
            ->post('/learning/experiments/'.$experiment->id.'/validate', [
                'instrument_id' => $this->instrument->id,
                'timeframe' => '1d',
            ])
            ->assertRedirect('/learning');

        $fresh = $experiment->fresh();
        $this->assertSame('1d', $fresh->validation_results_json['timeframe'] ?? null);
        $this->assertSame('INSUFFICIENT_DATA', $fresh->status);
    }

    private function seedFlatCandles(string $timeframe, int $count): void
    {
        $this->seedFlatCandlesFrom(Carbon::parse('2026-11-01 09:15:00', 'Asia/Kolkata'), $timeframe, $count);
    }

    private function seedFlatCandlesFrom(Carbon $start, string $timeframe, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            MarketCandle::query()->create([
                'instrument_id' => $this->instrument->id,
                'timeframe' => $timeframe,
                'candle_time' => $timeframe === '1d' ? $start->copy()->addDays($i) : $start->copy()->addMinutes($i * 15),
                'open' => 100.0,
                'high' => 101.0,
                'low' => 99.0,
                'close' => 100.0,
                'volume' => 10000,
                'source' => 'upstox',
                'provider' => 'upstox',
                'is_demo' => false,
                'is_completed' => true,
            ]);
        }
    }

    /**
     * @param  array<string, int|float>  $overrides
     * @param  array<string, mixed>|null  $hypothesisWindow
     * @return array{0: LearningHypothesis, 1: LearningExperiment}
     */
    private function createExperimentFixture(array $overrides, ?array $hypothesisWindow = null): array
    {
        $base = $this->strategy->parameters;
        $cand = array_merge($base, $overrides);

        $hypothesis = LearningHypothesis::query()->create([
            'user_id' => $this->admin->id,
            'portfolio_id' => $this->portfolio->id,
            'strategy_id' => $this->strategy->id,
            'pattern_code' => 'TEST_PATTERN',
            'hypothesis_type' => 'LOSS_MITIGATION',
            'status' => 'OPEN',
            'supporting_trade_count' => 3,
            'total_relevant_trades' => 5,
            'support_ratio' => 0.60,
            'title' => 'Test Hypothesis',
            'statement' => 'Test hypothesis statement.',
            'dedup_key' => 'test-hyp-'.uniqid('', true),
        ]);

        $changes = [
            'baseline_parameters' => $base,
            'candidate_parameters' => $cand,
        ];
        if ($hypothesisWindow !== null) {
            $changes['hypothesis_window'] = $hypothesisWindow;
        }

        $experiment = LearningExperiment::query()->create([
            'user_id' => $this->admin->id,
            'portfolio_id' => $this->portfolio->id,
            'strategy_id' => $this->strategy->id,
            'hypothesis_id' => $hypothesis->id,
            'title' => 'Test Experiment',
            'status' => 'PROPOSED',
            'hypothesis' => 'Deterministic validation classification test.',
            'proposed_changes_json' => $changes,
            'passed_unseen_validation' => false,
            'requires_manual_approval' => true,
        ]);

        return [$hypothesis, $experiment];
    }

    /**
     * @param  array<string, array<string, mixed>>  $specs
     */
    private function mockBacktestSequence(array $specs): void
    {
        $mock = $this->mock(BacktestService::class);
        $mock->shouldReceive('run')->andReturnUsing(function (
            TradingStrategy $strat,
            Instrument $inst,
            string $tf,
            ?float $initCap = null,
            bool $oosOnly = false,
        ) use ($specs): BacktestResult {
            $isCand = $strat->status === 'CANDIDATE'
                || abs((float) ($strat->parameters['atr_sl_multiplier'] ?? 0.0) - 2.0) < 0.01;
            $key = ($oosOnly ? 'oos_' : 'wf_').($isCand ? 'cand' : 'base');
            $s = $specs[$key];
            $pStart = $s['period_start'] ?? Carbon::parse('2026-11-15 09:15:00');
            $pEnd = $s['period_end'] ?? Carbon::parse('2026-11-25 15:15:00');

            return BacktestResult::query()->create([
                'user_id' => $this->admin->id,
                'strategy_id' => $strat->id,
                'instrument_id' => $inst->id,
                'timeframe' => $tf,
                'period_start' => $pStart,
                'period_end' => $pEnd,
                'initial_capital' => 1000.0,
                'final_capital' => $s['final_capital'],
                'total_trades' => $s['total_trades'],
                'win_rate' => 50.0,
                'profit_factor' => $s['profit_factor'],
                'max_drawdown_pct' => $s['max_drawdown_pct'] ?? 1.0,
                'sharpe_ratio' => 1.0,
                'expectancy' => $s['expectancy'],
                'equity_curve' => [1000.0, $s['final_capital']],
                'metrics_json' => [
                    'gross_profit' => max(0.0, (float) $s['final_capital'] - 1000.0 + 5.0),
                    'gross_loss' => 5.0,
                    'trades' => $s['trades'] ?? [],
                    'diagnostics' => [
                        'total_candles' => 160,
                        'warmup_candles' => 48,
                        'strategy_warmup_candles' => 21,
                        'candles_evaluated' => 48,
                    ],
                ],
                'is_out_of_sample' => $oosOnly,
            ]);
        });
    }
}
