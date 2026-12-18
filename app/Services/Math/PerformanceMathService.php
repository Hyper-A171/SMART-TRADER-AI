<?php

namespace App\Services\Math;

use InvalidArgumentException;

/**
 * Portfolio risk, position sizing, and trading performance mathematics.
 */
class PerformanceMathService
{
    public function __construct(
        private readonly StatisticsMathService $stats,
    ) {}

    /**
     * Risk-to-Reward ratio (Reward / Risk).
     *
     * Formula:
     * - BUY (LONG): (targetPrice - entryPrice) / (entryPrice - stopLossPrice)
     * - SELL (SHORT): (entryPrice - targetPrice) / (stopLossPrice - entryPrice)
     */
    public function riskRewardRatio(
        float $entryPrice,
        float $stopLossPrice,
        float $targetPrice,
        string $side = 'BUY',
    ): float {
        if ($entryPrice <= 0.0 || $stopLossPrice <= 0.0 || $targetPrice <= 0.0) {
            throw new InvalidArgumentException('Entry, stop-loss, and target prices must all be greater than zero.');
        }

        $normalizedSide = strtoupper($side);
        if (! in_array($normalizedSide, ['BUY', 'SELL'], true)) {
            throw new InvalidArgumentException('Side must be BUY or SELL.');
        }

        if ($normalizedSide === 'BUY') {
            $risk = $entryPrice - $stopLossPrice;
            $reward = $targetPrice - $entryPrice;
        } else {
            $risk = $stopLossPrice - $entryPrice;
            $reward = $entryPrice - $targetPrice;
        }

        if ($risk <= 0.0) {
            throw new InvalidArgumentException('Stop-loss must represent positive downside risk from entry price.');
        }

        if ($reward <= 0.0) {
            throw new InvalidArgumentException('Target price must represent positive reward from entry price.');
        }

        return round($reward / $risk, 4);
    }

    /**
     * Fixed-fractional position sizing constrained by per-trade risk % and optionally available capital.
     *
     * Formula:
     * - maxRiskAmount = capital * (riskPct / 100)
     * - riskPerUnit = |entryPrice - stopLossPrice|
     * - rawQuantity = floor(maxRiskAmount / riskPerUnit)
     * - quantity = floor(rawQuantity / lotSize) * lotSize (capped by floor(capital / entryPrice) if capByCapital)
     *
     * @return array{
     *     max_risk_amount: float,
     *     risk_per_unit: float,
     *     raw_quantity: int,
     *     quantity: int,
     *     position_value: float,
     *     actual_risk_amount: float
     * }
     */
    public function positionSizing(
        float $capital,
        float $riskPct,
        float $entryPrice,
        float $stopLossPrice,
        int $lotSize = 1,
        bool $capByCapital = true,
    ): array {
        if ($capital <= 0.0) {
            throw new InvalidArgumentException('Capital must be greater than zero.');
        }

        if ($riskPct <= 0.0 || $riskPct > 100.0) {
            throw new InvalidArgumentException('Risk percentage must be between 0 (exclusive) and 100.');
        }

        if ($entryPrice <= 0.0 || $stopLossPrice <= 0.0) {
            throw new InvalidArgumentException('Entry and stop-loss prices must be greater than zero.');
        }

        if ($lotSize < 1) {
            throw new InvalidArgumentException('Lot size must be at least 1.');
        }

        $riskPerUnit = abs($entryPrice - $stopLossPrice);
        if ($riskPerUnit <= 0.0) {
            throw new InvalidArgumentException('Entry price and stop-loss price cannot be equal.');
        }

        $maxRiskAmount = round($capital * ($riskPct / 100.0), 4);
        $rawQuantity = (int) floor(($maxRiskAmount + 1e-9) / $riskPerUnit);

        $quantity = (int) (floor($rawQuantity / $lotSize) * $lotSize);

        if ($capByCapital) {
            $maxAffordableLots = (int) floor(((int) floor(($capital + 1e-9) / $entryPrice)) / $lotSize) * $lotSize;
            $quantity = min($quantity, $maxAffordableLots);
        }

        $quantity = max(0, $quantity);

        return [
            'max_risk_amount' => $maxRiskAmount,
            'risk_per_unit' => round($riskPerUnit, 4),
            'raw_quantity' => $rawQuantity,
            'quantity' => $quantity,
            'position_value' => round($quantity * $entryPrice, 4),
            'actual_risk_amount' => round($quantity * $riskPerUnit, 4),
        ];
    }

    /**
     * Maximum Drawdown across an equity curve.
     *
     * Formula: MDD% = max_t ((Peak_t - Equity_t) / Peak_t * 100)
     *
     * @param  array<int, float|int>  $equityCurve
     * @return array{
     *     max_drawdown_amount: float,
     *     max_drawdown_pct: float,
     *     peak_value: float,
     *     trough_value: float,
     *     peak_index: int,
     *     trough_index: int
     * }
     */
    public function maximumDrawdown(array $equityCurve): array
    {
        $curve = $this->stats->normalizeNumericSeries($equityCurve, 1, 'maximum drawdown');

        if ($curve[0] <= 0.0) {
            throw new InvalidArgumentException('Initial equity value must be greater than zero.');
        }

        $peak = $curve[0];
        $peakIdx = 0;
        $bestPeak = $peak;
        $bestPeakIdx = 0;
        $bestTrough = $peak;
        $bestTroughIdx = 0;
        $maxDdAmount = 0.0;
        $maxDdPct = 0.0;

        foreach ($curve as $idx => $equity) {
            if ($equity > $peak) {
                $peak = $equity;
                $peakIdx = $idx;
            }

            $ddAmount = max(0.0, $peak - $equity);
            $ddPct = $peak > 0.0 ? (($ddAmount / $peak) * 100.0) : 0.0;

            if ($ddPct > $maxDdPct) {
                $maxDdPct = $ddPct;
                $maxDdAmount = $ddAmount;
                $bestPeak = $peak;
                $bestPeakIdx = $peakIdx;
                $bestTrough = $equity;
                $bestTroughIdx = $idx;
            }
        }

        return [
            'max_drawdown_amount' => round($maxDdAmount, 4),
            'max_drawdown_pct' => round($maxDdPct, 4),
            'peak_value' => round($bestPeak, 4),
            'trough_value' => round($bestTrough, 4),
            'peak_index' => $bestPeakIdx,
            'trough_index' => $bestTroughIdx,
        ];
    }

    /**
     * Win Rate percentage over completed trade net P&Ls.
     *
     * Formula: WinRate% = (WinningTrades / TotalTrades) * 100
     *
     * @param  array<int, float|int>  $tradePnls
     * @return array{
     *     total_trades: int,
     *     winning_trades: int,
     *     losing_trades: int,
     *     breakeven_trades: int,
     *     win_rate_pct: float
     * }
     */
    public function winRate(array $tradePnls): array
    {
        if ($tradePnls === []) {
            return [
                'total_trades' => 0,
                'winning_trades' => 0,
                'losing_trades' => 0,
                'breakeven_trades' => 0,
                'win_rate_pct' => 0.0,
            ];
        }

        $pnls = $this->stats->normalizeNumericSeries($tradePnls, 1, 'win rate');

        $wins = 0;
        $losses = 0;
        $breakeven = 0;

        foreach ($pnls as $pnl) {
            if ($pnl > 0.0) {
                $wins++;
            } elseif ($pnl < 0.0) {
                $losses++;
            } else {
                $breakeven++;
            }
        }

        $total = count($pnls);

        return [
            'total_trades' => $total,
            'winning_trades' => $wins,
            'losing_trades' => $losses,
            'breakeven_trades' => $breakeven,
            'win_rate_pct' => round(($wins / $total) * 100.0, 4),
        ];
    }

    /**
     * Profit Factor = Gross Profit / |Gross Loss|.
     *
     * Formula: PF = sum(positive PnL) / abs(sum(negative PnL))
     *
     * @param  array<int, float|int>  $tradePnls
     * @return array{gross_profit: float, gross_loss: float, profit_factor: ?float}
     */
    public function profitFactor(array $tradePnls): array
    {
        if ($tradePnls === []) {
            return [
                'gross_profit' => 0.0,
                'gross_loss' => 0.0,
                'profit_factor' => 0.0,
            ];
        }

        $pnls = $this->stats->normalizeNumericSeries($tradePnls, 1, 'profit factor');

        $grossProfit = 0.0;
        $grossLoss = 0.0;

        foreach ($pnls as $pnl) {
            if ($pnl > 0.0) {
                $grossProfit += $pnl;
            } elseif ($pnl < 0.0) {
                $grossLoss += abs($pnl);
            }
        }

        $pf = $grossLoss > 0.0
            ? round($grossProfit / $grossLoss, 4)
            : ($grossProfit > 0.0 ? null : 0.0);

        return [
            'gross_profit' => round($grossProfit, 4),
            'gross_loss' => round($grossLoss, 4),
            'profit_factor' => $pf,
            'profit_factor_zero_loss' => $pf === null && $grossProfit > 0.0,
        ];
    }

    /**
     * Mathematical Expectancy per trade.
     *
     * Formula: Expectancy = (WinRate * AvgWin) - (LossRate * AvgLoss)
     *
     * @param  array<int, float|int>  $tradePnls
     * @return array{
     *     expectancy_amount: float,
     *     win_rate: float,
     *     loss_rate: float,
     *     avg_win: float,
     *     avg_loss: float
     * }
     */
    public function expectancy(array $tradePnls): array
    {
        $pnls = $this->stats->normalizeNumericSeries($tradePnls, 1, 'expectancy');

        $wins = [];
        $losses = [];

        foreach ($pnls as $pnl) {
            if ($pnl > 0.0) {
                $wins[] = $pnl;
            } elseif ($pnl < 0.0) {
                $losses[] = abs($pnl);
            }
        }

        $total = count($pnls);
        $winRate = count($wins) / $total;
        $lossRate = count($losses) / $total;
        $avgWin = $wins !== [] ? (array_sum($wins) / count($wins)) : 0.0;
        $avgLoss = $losses !== [] ? (array_sum($losses) / count($losses)) : 0.0;

        $expectancyAmount = ($winRate * $avgWin) - ($lossRate * $avgLoss);

        return [
            'expectancy_amount' => round($expectancyAmount, 4),
            'win_rate' => round($winRate, 4),
            'loss_rate' => round($lossRate, 4),
            'avg_win' => round($avgWin, 4),
            'avg_loss' => round($avgLoss, 4),
        ];
    }

    /**
     * Resolve annualization periods per year for standard NSE session bars (09:15–15:30 IST = 375 min, 252 trading days).
     */
    public function periodsPerYearForTimeframe(string $timeframe): int
    {
        return match (strtolower(trim($timeframe))) {
            '1m' => 252 * 375,
            '5m' => 252 * 75,
            '15m' => 252 * 25,
            '1h' => 252 * 7,
            default => 252,
        };
    }

    /**
     * Sharpe Ratio (period and annualized).
     *
     * Formula:
     * - periodSharpe = (mean(returns) - riskFreeRatePerPeriod) / sampleStdDev(returns)
     * - annualizedSharpe = periodSharpe * sqrt(periodsPerYear)
     *
     * @param  array<int, float|int>  $periodReturns  Fractional returns (e.g. 0.01 for +1%)
     * @return array{
     *     mean_return: float,
     *     excess_return: float,
     *     std_dev: float,
     *     period_sharpe: float,
     *     annualized_sharpe: float
     * }
     */
    public function sharpeRatio(
        array $periodReturns,
        float $riskFreeRatePerPeriod = 0.0,
        int $periodsPerYear = 252,
    ): array {
        if ($periodsPerYear < 1) {
            throw new InvalidArgumentException('Periods per year must be at least 1.');
        }

        $returns = $this->stats->normalizeNumericSeries($periodReturns, 2, 'Sharpe ratio');
        $meanReturn = $this->stats->mean($returns);
        $stdDev = $this->stats->standardDeviation($returns, sample: true);

        if ($stdDev <= 0.0) {
            throw new InvalidArgumentException('Sharpe ratio is undefined when return standard deviation is zero.');
        }

        $excessReturn = $meanReturn - $riskFreeRatePerPeriod;
        $periodSharpe = $excessReturn / $stdDev;
        $annualizedSharpe = $periodSharpe * sqrt($periodsPerYear);

        return [
            'mean_return' => round($meanReturn, 8),
            'excess_return' => round($excessReturn, 8),
            'std_dev' => round($stdDev, 8),
            'period_sharpe' => round($periodSharpe, 4),
            'annualized_sharpe' => round($annualizedSharpe, 4),
        ];
    }

    /**
     * Sortino Ratio (downside-deviation risk-adjusted return).
     *
     * Formula:
     * - Downside deviation: sqrt(mean(min(0, r_i - target)^2))
     * - Sortino = (mean_return - target) / downside_deviation (returns null when downside deviation is zero)
     *
     * @param  array<int, float|int>  $periodReturns
     * @return array{
     *     mean_return: float,
     *     target_return: float,
     *     downside_deviation: float,
     *     period_sortino: ?float,
     *     annualized_sortino: ?float
     * }
     */
    public function sortinoRatio(
        array $periodReturns,
        float $targetReturn = 0.0,
        int $periodsPerYear = 252,
    ): array {
        if ($periodsPerYear < 1) {
            throw new InvalidArgumentException('Periods per year must be at least 1.');
        }

        $returns = $this->stats->normalizeNumericSeries($periodReturns, 2, 'Sortino ratio');
        $count = count($returns);
        $meanReturn = $this->stats->mean($returns);

        $sumSquaredDownside = 0.0;
        foreach ($returns as $ret) {
            $downside = min(0.0, $ret - $targetReturn);
            $sumSquaredDownside += $downside * $downside;
        }

        $downsideDeviation = sqrt($sumSquaredDownside / $count);
        $excess = $meanReturn - $targetReturn;

        if ($downsideDeviation <= 0.0) {
            return [
                'mean_return' => round($meanReturn, 8),
                'target_return' => round($targetReturn, 8),
                'downside_deviation' => 0.0,
                'period_sortino' => null,
                'annualized_sortino' => null,
            ];
        }

        $periodSortino = $excess / $downsideDeviation;

        return [
            'mean_return' => round($meanReturn, 8),
            'target_return' => round($targetReturn, 8),
            'downside_deviation' => round($downsideDeviation, 8),
            'period_sortino' => round($periodSortino, 4),
            'annualized_sortino' => round($periodSortino * sqrt($periodsPerYear), 4),
        ];
    }
}
