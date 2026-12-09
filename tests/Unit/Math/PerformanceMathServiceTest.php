<?php

namespace Tests\Unit\Math;

use App\Services\Math\PerformanceMathService;
use App\Services\Math\StatisticsMathService;
use InvalidArgumentException;
use Tests\TestCase;

class PerformanceMathServiceTest extends TestCase
{
    private PerformanceMathService $perf;

    protected function setUp(): void
    {
        parent::setUp();
        $this->perf = new PerformanceMathService(new StatisticsMathService);
    }

    public function test_risk_reward_ratio_for_buy_and_sell(): void
    {
        // Entry 100, SL 95 (risk 5), Target 115 (reward 15) => 3.0
        $this->assertEqualsWithDelta(3.0, $this->perf->riskRewardRatio(100, 95, 115, 'BUY'), 0.0001);

        // Short Entry 100, SL 105 (risk 5), Target 90 (reward 10) => 2.0
        $this->assertEqualsWithDelta(2.0, $this->perf->riskRewardRatio(100, 105, 90, 'SELL'), 0.0001);
    }

    public function test_risk_reward_rejects_invalid_stop_loss(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->perf->riskRewardRatio(100, 102, 115, 'BUY');
    }

    public function test_position_sizing_respects_risk_and_capital(): void
    {
        // ₹1,000 capital, 1% risk = ₹10.00 max risk. Entry ₹100, SL ₹95 => risk/share ₹5 => 2 shares.
        $sizing = $this->perf->positionSizing(1000.0, 1.0, 100.0, 95.0);
        $this->assertEqualsWithDelta(10.0, $sizing['max_risk_amount'], 0.0001);
        $this->assertEqualsWithDelta(5.0, $sizing['risk_per_unit'], 0.0001);
        $this->assertSame(2, $sizing['quantity']);
        $this->assertEqualsWithDelta(200.0, $sizing['position_value'], 0.0001);
        $this->assertEqualsWithDelta(10.0, $sizing['actual_risk_amount'], 0.0001);

        // Capital cap check: Entry ₹600, SL ₹598 (risk ₹2 => raw qty 5, but ₹1,000 buys max 1 share).
        $capped = $this->perf->positionSizing(1000.0, 1.0, 600.0, 598.0, lotSize: 1, capByCapital: true);
        $this->assertSame(5, $capped['raw_quantity']);
        $this->assertSame(1, $capped['quantity']);
    }

    public function test_maximum_drawdown_win_rate_profit_factor_and_expectancy(): void
    {
        // Equity curve: 1000 -> 1100 (peak) -> 990 (trough, -110 = -10%) -> 1200
        $mdd = $this->perf->maximumDrawdown([1000, 1100, 1050, 990, 1200]);
        $this->assertEqualsWithDelta(110.0, $mdd['max_drawdown_amount'], 0.0001);
        $this->assertEqualsWithDelta(10.0, $mdd['max_drawdown_pct'], 0.0001);
        $this->assertEqualsWithDelta(1100.0, $mdd['peak_value'], 0.0001);
        $this->assertEqualsWithDelta(990.0, $mdd['trough_value'], 0.0001);

        $pnls = [20.0, -10.0, 30.0, -10.0, 10.0];
        // Wins: 3 (20, 30, 10 => sum 60, avg 20), Losses: 2 (-10, -10 => sum 20, avg 10)
        $wr = $this->perf->winRate($pnls);
        $this->assertSame(5, $wr['total_trades']);
        $this->assertSame(3, $wr['winning_trades']);
        $this->assertEqualsWithDelta(60.0, $wr['win_rate_pct'], 0.0001);

        $pf = $this->perf->profitFactor($pnls);
        $this->assertEqualsWithDelta(60.0, $pf['gross_profit'], 0.0001);
        $this->assertEqualsWithDelta(20.0, $pf['gross_loss'], 0.0001);
        $this->assertEqualsWithDelta(3.0, $pf['profit_factor'], 0.0001);

        // Expectancy = (0.6 * 20) - (0.4 * 10) = 12 - 4 = 8.0
        $exp = $this->perf->expectancy($pnls);
        $this->assertEqualsWithDelta(8.0, $exp['expectancy_amount'], 0.0001);
    }

    public function test_sharpe_ratio_calculation_and_zero_volatility_guard(): void
    {
        $returns = [0.01, 0.02, 0.00, 0.03, 0.02];
        // Mean = 0.016, sample variance = ((0.006^2 + 0.004^2 + 0.016^2 + 0.014^2 + 0.004^2) / 4)
        // = (0.000036 + 0.000016 + 0.000256 + 0.000196 + 0.000016) / 4 = 0.00052 / 4 = 0.00013
        // StdDev = sqrt(0.00013) = 0.011401754
        // Period Sharpe = 0.016 / 0.011401754 = 1.40329
        $sharpe = $this->perf->sharpeRatio($returns, riskFreeRatePerPeriod: 0.0, periodsPerYear: 252);
        $this->assertEqualsWithDelta(0.016, $sharpe['mean_return'], 0.00001);
        $this->assertEqualsWithDelta(1.4033, $sharpe['period_sharpe'], 0.001);
        $this->assertEqualsWithDelta(1.40329 * sqrt(252), $sharpe['annualized_sharpe'], 0.01);

        $this->expectException(InvalidArgumentException::class);
        $this->perf->sharpeRatio([0.01, 0.01, 0.01]);
    }
}
