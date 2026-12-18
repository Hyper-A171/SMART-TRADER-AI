<?php

namespace App\Services\Math;

use InvalidArgumentException;

/**
 * Statistical calculations for quantitative market analysis and indicator engines.
 */
class StatisticsMathService
{
    /**
     * Arithmetic mean.
     *
     * Formula: mean = (1 / N) * sum(x_i)
     *
     * @param  array<int, float|int>  $values
     */
    public function mean(array $values): float
    {
        $series = $this->normalizeNumericSeries($values, 1, 'mean');

        return array_sum($series) / count($series);
    }

    /**
     * Population or sample variance.
     *
     * Formula:
     * - Population (sample=false): sigma^2 = (1 / N) * sum((x_i - mean)^2)
     * - Sample (sample=true): s^2 = (1 / (N - 1)) * sum((x_i - mean)^2)
     *
     * @param  array<int, float|int>  $values
     */
    public function variance(array $values, bool $sample = false): float
    {
        $minCount = $sample ? 2 : 1;
        $series = $this->normalizeNumericSeries($values, $minCount, 'variance');
        $count = count($series);
        $mean = array_sum($series) / $count;

        $sumSquaredDiffs = 0.0;
        foreach ($series as $value) {
            $diff = $value - $mean;
            $sumSquaredDiffs += $diff * $diff;
        }

        $divisor = $sample ? ($count - 1) : $count;

        return $sumSquaredDiffs / $divisor;
    }

    /**
     * Population or sample standard deviation.
     *
     * Formula: sigma = sqrt(variance(x))
     *
     * @param  array<int, float|int>  $values
     */
    public function standardDeviation(array $values, bool $sample = false): float
    {
        return sqrt($this->variance($values, $sample));
    }

    /**
     * Pearson correlation coefficient between two series.
     *
     * Formula: r = sum((x_i - mean_x) * (y_i - mean_y)) / sqrt(sum((x_i - mean_x)^2) * sum((y_i - mean_y)^2))
     *
     * @param  array<int, float|int>  $seriesX
     * @param  array<int, float|int>  $seriesY
     */
    public function correlation(array $seriesX, array $seriesY): float
    {
        $x = $this->normalizeNumericSeries($seriesX, 2, 'correlation X');
        $y = $this->normalizeNumericSeries($seriesY, 2, 'correlation Y');

        $count = count($x);
        if ($count !== count($y)) {
            throw new InvalidArgumentException('Correlation requires both series to have identical lengths.');
        }

        $meanX = array_sum($x) / $count;
        $meanY = array_sum($y) / $count;

        $cov = 0.0;
        $varX = 0.0;
        $varY = 0.0;

        for ($i = 0; $i < $count; $i++) {
            $dx = $x[$i] - $meanX;
            $dy = $y[$i] - $meanY;
            $cov += $dx * $dy;
            $varX += $dx * $dx;
            $varY += $dy * $dy;
        }

        if ($varX <= 0.0 || $varY <= 0.0) {
            throw new InvalidArgumentException('Correlation is undefined when either series has zero variance.');
        }

        $r = $cov / sqrt($varX * $varY);

        return max(-1.0, min(1.0, $r));
    }

    /**
     * Ordinary Least Squares (OLS) simple linear regression: y = slope * x + intercept.
     *
     * Formula:
     * - slope = sum((x_i - mean_x) * (y_i - mean_y)) / sum((x_i - mean_x)^2)
     * - intercept = mean_y - slope * mean_x
     * - r_squared = R^2 (explained variance ratio)
     * - predicted_next = slope * (last_x + step) + intercept
     *
     * @param  array<int, float|int>  $seriesX
     * @param  array<int, float|int>  $seriesY
     * @return array{slope: float, intercept: float, r_squared: float, predicted_next: float}
     */
    public function linearRegression(array $seriesX, array $seriesY): array
    {
        $x = $this->normalizeNumericSeries($seriesX, 2, 'regression X');
        $y = $this->normalizeNumericSeries($seriesY, 2, 'regression Y');

        $count = count($x);
        if ($count !== count($y)) {
            throw new InvalidArgumentException('Linear regression requires X and Y series to have identical lengths.');
        }

        $meanX = array_sum($x) / $count;
        $meanY = array_sum($y) / $count;

        $sxx = 0.0;
        $sxy = 0.0;
        $syy = 0.0;

        for ($i = 0; $i < $count; $i++) {
            $dx = $x[$i] - $meanX;
            $dy = $y[$i] - $meanY;
            $sxx += $dx * $dx;
            $sxy += $dx * $dy;
            $syy += $dy * $dy;
        }

        if ($sxx <= 0.0) {
            throw new InvalidArgumentException('Linear regression requires X values with non-zero variance.');
        }

        $slope = $sxy / $sxx;
        $intercept = $meanY - ($slope * $meanX);
        $rSquared = $syy > 0.0 ? (($sxy * $sxy) / ($sxx * $syy)) : 1.0;

        $step = $x[$count - 1] - $x[$count - 2];
        $nextX = $x[$count - 1] + ($step != 0.0 ? $step : 1.0);
        $predictedNext = ($slope * $nextX) + $intercept;

        return [
            'slope' => $slope,
            'intercept' => $intercept,
            'r_squared' => max(0.0, min(1.0, $rSquared)),
            'predicted_next' => $predictedNext,
        ];
    }

    /**
     * Convenience OLS trend regression over sequentially indexed values (x = 0, 1, ..., N-1).
     *
     * @param  array<int, float|int>  $values
     * @return array{slope: float, intercept: float, r_squared: float, predicted_next: float}
     */
    public function linearRegressionTrend(array $values): array
    {
        $series = $this->normalizeNumericSeries($values, 2, 'regression trend');
        $x = range(0, count($series) - 1);

        return $this->linearRegression($x, $series);
    }

    /**
     * Statistical median (50th percentile).
     *
     * @param  array<int, float|int>  $values
     */
    public function median(array $values): float
    {
        $series = $this->normalizeNumericSeries($values, 1, 'median');
        sort($series, SORT_NUMERIC);
        $count = count($series);
        $mid = intdiv($count, 2);

        if ($count % 2 === 1) {
            return $series[$mid];
        }

        return ($series[$mid - 1] + $series[$mid]) / 2.0;
    }

    /**
     * Population or sample covariance between two series.
     *
     * Formula: cov(X, Y) = sum((x_i - mean_x) * (y_i - mean_y)) / divisor
     *
     * @param  array<int, float|int>  $seriesX
     * @param  array<int, float|int>  $seriesY
     */
    public function covariance(array $seriesX, array $seriesY, bool $sample = false): float
    {
        $minCount = $sample ? 2 : 1;
        $x = $this->normalizeNumericSeries($seriesX, $minCount, 'covariance X');
        $y = $this->normalizeNumericSeries($seriesY, $minCount, 'covariance Y');

        $count = count($x);
        if ($count !== count($y)) {
            throw new InvalidArgumentException('Covariance requires both series to have identical lengths.');
        }

        $meanX = array_sum($x) / $count;
        $meanY = array_sum($y) / $count;
        $sumProduct = 0.0;

        for ($i = 0; $i < $count; $i++) {
            $sumProduct += ($x[$i] - $meanX) * ($y[$i] - $meanY);
        }

        $divisor = $sample ? ($count - 1) : $count;

        return $sumProduct / $divisor;
    }

    /**
     * Standard Z-score: z = (target - mean) / stdDev.
     * Defaults target to the final observation when omitted.
     *
     * @param  array<int, float|int>  $values
     */
    public function zScore(array $values, ?float $target = null, bool $sample = false): float
    {
        $minCount = $sample ? 2 : 2;
        $series = $this->normalizeNumericSeries($values, $minCount, 'Z-score');
        $mean = array_sum($series) / count($series);
        $stdDev = $this->standardDeviation($series, $sample);

        if ($stdDev <= 0.0) {
            throw new InvalidArgumentException('Z-score is undefined when series standard deviation is zero.');
        }

        $value = $target ?? $series[count($series) - 1];

        return ($value - $mean) / $stdDev;
    }

    /**
     * Simple percentage returns: r_t = ((close_t - close_{t-1}) / close_{t-1}) * 100.
     *
     * @param  array<int, float|int>  $closes
     * @return array<int, float>
     */
    public function percentageReturns(array $closes): array
    {
        $series = $this->normalizeNumericSeries($closes, 2, 'percentage returns');
        $returns = [];

        for ($i = 1, $count = count($series); $i < $count; $i++) {
            if ($series[$i - 1] <= 0.0) {
                throw new InvalidArgumentException('Prices must be strictly positive for percentage returns.');
            }
            $returns[] = (($series[$i] - $series[$i - 1]) / $series[$i - 1]) * 100.0;
        }

        return $returns;
    }

    /**
     * Logarithmic returns: r_t = ln(close_t / close_{t-1}).
     *
     * @param  array<int, float|int>  $closes
     * @return array<int, float>
     */
    public function logReturns(array $closes): array
    {
        $series = $this->normalizeNumericSeries($closes, 2, 'log returns');
        $returns = [];

        for ($i = 1, $count = count($series); $i < $count; $i++) {
            if ($series[$i - 1] <= 0.0 || $series[$i] <= 0.0) {
                throw new InvalidArgumentException('Prices must be strictly positive for log returns.');
            }
            $returns[] = log($series[$i] / $series[$i - 1]);
        }

        return $returns;
    }

    /**
     * Validate and re-index a numeric input array.
     *
     * @param  array<int|string, mixed>  $values
     * @return array<int, float>
     */
    public function normalizeNumericSeries(array $values, int $minCount, string $context): array
    {
        if (count($values) < $minCount) {
            throw new InvalidArgumentException(
                sprintf('At least %d numeric values are required for %s.', $minCount, $context)
            );
        }

        $normalized = [];
        foreach ($values as $value) {
            if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
                throw new InvalidArgumentException(
                    sprintf('All inputs for %s must be finite numeric values.', $context)
                );
            }

            $floatValue = (float) $value;
            if (! is_finite($floatValue)) {
                throw new InvalidArgumentException(
                    sprintf('Non-finite value encountered in %s.', $context)
                );
            }

            $normalized[] = $floatValue;
        }

        return $normalized;
    }

    /**
     * Wilson score binomial confidence interval for small-sample calibrated probability bounds.
     *
     * @return array{lower: float, upper: float, center: float, width: float, trials: int, successes: int}
     */
    public function wilsonConfidenceInterval(int $successes, int $trials, float $z = 1.96): array
    {
        if ($trials <= 0) {
            return ['lower' => 0.0, 'upper' => 1.0, 'center' => 0.5, 'width' => 1.0, 'trials' => 0, 'successes' => 0];
        }

        $k = max(0, min($trials, $successes));
        $p = $k / $trials;
        $z2 = $z * $z;
        $denom = 1.0 + ($z2 / $trials);
        $center = ($p + ($z2 / (2.0 * $trials))) / $denom;
        $margin = ($z * sqrt((($p * (1.0 - $p)) / $trials) + ($z2 / (4.0 * $trials * $trials)))) / $denom;

        $lower = max(0.0, round($center - $margin, 4));
        $upper = min(1.0, round($center + $margin, 4));

        return [
            'lower' => $lower,
            'upper' => $upper,
            'center' => round($center, 4),
            'width' => round($upper - $lower, 4),
            'trials' => $trials,
            'successes' => $k,
        ];
    }

    /**
     * Confidence interval around the arithmetic mean using sample standard error.
     *
     * @param  array<int, float|int>  $values
     * @return array{mean: float, std_dev: float, std_err: float, lower: float, upper: float, n: int}
     */
    public function meanConfidenceInterval(array $values, float $z = 1.96): array
    {
        $series = $this->normalizeNumericSeries($values, 1, 'mean confidence interval');
        $n = count($series);
        $mean = $this->mean($series);
        if ($n < 2) {
            return [
                'mean' => round($mean, 4),
                'std_dev' => 0.0,
                'std_err' => 0.0,
                'lower' => round($mean, 4),
                'upper' => round($mean, 4),
                'n' => $n,
            ];
        }

        $stdDev = $this->standardDeviation($series, true);
        $stdErr = $stdDev / sqrt((float) $n);
        $margin = $z * $stdErr;

        return [
            'mean' => round($mean, 4),
            'std_dev' => round($stdDev, 4),
            'std_err' => round($stdErr, 4),
            'lower' => round($mean - $margin, 4),
            'upper' => round($mean + $margin, 4),
            'n' => $n,
        ];
    }

    /**
     * Beta-Binomial conjugate Bayesian posterior estimate with normal-approximation credible interval.
     *
     * @return array{alpha: float, beta: float, posterior_mean: float, ci_low: float, ci_high: float, effective_n: float}
     */
    public function bayesianBetaPosterior(
        float $priorAlpha,
        float $priorBeta,
        int $wins,
        int $losses,
        float $z = 1.96,
    ): array {
        $alpha = max(0.01, $priorAlpha) + max(0, $wins);
        $beta = max(0.01, $priorBeta) + max(0, $losses);
        $total = $alpha + $beta;
        $mean = $alpha / $total;
        $std = sqrt(($alpha * $beta) / (($total * $total) * ($total + 1.0)));

        $low = max(0.0, round($mean - ($z * $std), 4));
        $high = min(1.0, round($mean + ($z * $std), 4));

        return [
            'alpha' => round($alpha, 4),
            'beta' => round($beta, 4),
            'posterior_mean' => round($mean, 4),
            'ci_low' => $low,
            'ci_high' => $high,
            'effective_n' => round($total, 4),
        ];
    }

    /**
     * Safe Z-score anomaly evaluation against a baseline series (returns null z_score when zero-variance).
     *
     * @param  array<int, float|int>  $baselineSeries
     * @return array{z_score: ?float, is_anomaly: bool, mean: float, std_dev: float}
     */
    public function zScoreAnomaly(array $baselineSeries, float $observed, float $threshold = 2.0): array
    {
        $series = $this->normalizeNumericSeries($baselineSeries, 2, 'z-score anomaly');
        $mean = $this->mean($series);
        $std = $this->standardDeviation($series, true);

        if ($std <= 1e-9) {
            return [
                'z_score' => null,
                'is_anomaly' => false,
                'mean' => round($mean, 4),
                'std_dev' => 0.0,
            ];
        }

        $z = ($observed - $mean) / $std;

        return [
            'z_score' => round($z, 4),
            'is_anomaly' => abs($z) >= $threshold,
            'mean' => round($mean, 4),
            'std_dev' => round($std, 4),
        ];
    }

    /**
     * Welch two-sample t-test comparing sampleB (candidate) against sampleA (baseline).
     *
     * @param  array<int, float|int>  $sampleA
     * @param  array<int, float|int>  $sampleB
     * @return array{t_stat: float, two_tailed_p: float, mean_diff: float, n_a: int, n_b: int}|null
     */
    public function twoSampleWelchTStat(array $sampleA, array $sampleB): ?array
    {
        if (count($sampleA) < 2 || count($sampleB) < 2) {
            return null;
        }

        $a = $this->normalizeNumericSeries($sampleA, 2, 'Welch A');
        $b = $this->normalizeNumericSeries($sampleB, 2, 'Welch B');
        $na = count($a);
        $nb = count($b);
        $va = $this->variance($a, true);
        $vb = $this->variance($b, true);
        $se = sqrt(($va / $na) + ($vb / $nb));
        $meanDiff = $this->mean($b) - $this->mean($a);

        if ($se <= 1e-12) {
            return null;
        }

        $t = $meanDiff / $se;
        $pTwo = max(0.0, min(1.0, 2.0 * (1.0 - $this->normalCdf(abs($t)))));

        return [
            't_stat' => round($t, 4),
            'two_tailed_p' => round($pTwo, 6),
            'mean_diff' => round($meanDiff, 4),
            'n_a' => $na,
            'n_b' => $nb,
        ];
    }

    /**
     * Standard normal cumulative distribution approximation (Abramowitz & Stegun 7.1.26).
     */
    public function normalCdf(float $z): float
    {
        $sign = $z < 0.0 ? -1.0 : 1.0;
        $x = abs($z) / sqrt(2.0);
        $t = 1.0 / (1.0 + 0.3275911 * $x);
        $erf = 1.0 - (((((1.061405429 * $t - 1.453152027) * $t) + 1.421413741) * $t - 0.284496736) * $t + 0.254829592) * $t * exp(-$x * $x);

        return max(0.0, min(1.0, 0.5 * (1.0 + $sign * $erf)));
    }

    /**
     * Bonferroni-adjusted alpha threshold for multiple-testing hypothesis control.
     */
    public function bonferroniThreshold(float $alpha = 0.05, int $numTests = 1): float
    {
        return round(max(1e-6, min(1.0, $alpha)) / max(1, $numTests), 6);
    }

    /**
     * Numerically stable logistic sigmoid function mapping log-odds to [0, 1].
     */
    public function sigmoid(float $z): float
    {
        $clamped = max(-35.0, min(35.0, $z));

        return 1.0 / (1.0 + exp(-$clamped));
    }

    /**
     * Evaluate a regularized logistic regression probability from weighted feature terms.
     *
     * @param  array<string, float|int>  $features
     * @param  array<string, float|int>  $weights
     */
    public function logisticProbability(array $features, array $weights, float $bias = 0.0): float
    {
        $logit = $bias;
        foreach ($weights as $name => $weight) {
            $val = isset($features[$name]) && is_numeric($features[$name]) ? (float) $features[$name] : 0.0;
            $logit += ((float) $weight) * $val;
        }

        return round($this->sigmoid($logit), 6);
    }

    /**
     * Brier score for probabilistic binary forecast accuracy (lower is better; 0.25 = uninformative coin flip).
     */
    public function brierScore(float $predictedProbability, float $actualBinaryOutcome): float
    {
        $p = max(0.0, min(1.0, $predictedProbability));
        $y = max(0.0, min(1.0, $actualBinaryOutcome));

        return round(($p - $y) * ($p - $y), 6);
    }

    /**
     * Clamped binary cross-entropy / log-loss for probabilistic forecast sharpness and calibration.
     */
    public function binaryLogLoss(float $predictedProbability, float $actualBinaryOutcome, float $eps = 1e-6): float
    {
        $p = max($eps, min(1.0 - $eps, $predictedProbability));
        $y = max(0.0, min(1.0, $actualBinaryOutcome));

        return round(-(($y * log($p)) + ((1.0 - $y) * log(1.0 - $p))), 6);
    }

    /**
     * Compute aggregate Brier score, mean log-loss, and Expected Calibration Error (ECE) across bins.
     *
     * @param  array<int, float>  $predictedProbabilities
     * @param  array<int, float|int>  $actualBinaryOutcomes
     * @return array{count: int, mean_brier: ?float, mean_log_loss: ?float, ece: ?float, bins: array<int, array<string, mixed>>}
     */
    public function calibrationSummary(array $predictedProbabilities, array $actualBinaryOutcomes, int $binCount = 5): array
    {
        $n = min(count($predictedProbabilities), count($actualBinaryOutcomes));
        if ($n === 0) {
            return [
                'count' => 0,
                'mean_brier' => null,
                'mean_log_loss' => null,
                'ece' => null,
                'bins' => [],
            ];
        }

        $brierSum = 0.0;
        $logLossSum = 0.0;
        $bins = [];
        $binCount = max(2, $binCount);

        for ($i = 0; $i < $n; $i++) {
            $p = max(0.0, min(1.0, (float) $predictedProbabilities[$i]));
            $y = max(0.0, min(1.0, (float) $actualBinaryOutcomes[$i]));
            $brierSum += $this->brierScore($p, $y);
            $logLossSum += $this->binaryLogLoss($p, $y);

            $idx = min($binCount - 1, (int) floor($p * $binCount));
            if (! isset($bins[$idx])) {
                $bins[$idx] = ['sum_p' => 0.0, 'sum_y' => 0.0, 'count' => 0];
            }
            $bins[$idx]['sum_p'] += $p;
            $bins[$idx]['sum_y'] += $y;
            $bins[$idx]['count']++;
        }

        $ece = 0.0;
        $formattedBins = [];
        ksort($bins);
        foreach ($bins as $idx => $bin) {
            $c = $bin['count'];
            $meanP = $bin['sum_p'] / $c;
            $meanY = $bin['sum_y'] / $c;
            $ece += ($c / $n) * abs($meanP - $meanY);
            $formattedBins[] = [
                'bin' => $idx,
                'range' => sprintf('%.1f–%.1f', $idx / $binCount, ($idx + 1) / $binCount),
                'count' => $c,
                'avg_predicted' => round($meanP, 4),
                'empirical_rate' => round($meanY, 4),
            ];
        }

        return [
            'count' => $n,
            'mean_brier' => round($brierSum / $n, 6),
            'mean_log_loss' => round($logLossSum / $n, 6),
            'ece' => round($ece, 6),
            'bins' => $formattedBins,
        ];
    }

    /**
     * Expected trade value explicitly accounting for win, stop-loss, timeout/neutral probabilities,
     * and round-trip trading costs + slippage:
     * EV = (WinProb * AvgWin) - (LossProb * AvgLoss) - TradingCosts.
     *
     * @return array{
     *     win_prob: float,
     *     loss_prob: float,
     *     timeout_neutral_prob: float,
     *     gross_expected_gain: float,
     *     expected_loss_drag: float,
     *     trading_costs: float,
     *     expected_value: float,
     *     is_positive_ev: bool
     * }
     */
    public function expectedTradeValue(
        float $winProb,
        float $avgWinAmount,
        float $lossProb,
        float $avgLossAmount,
        float $tradingCosts,
    ): array {
        $w = max(0.0, min(1.0, $winProb));
        $l = max(0.0, min(1.0 - $w, $lossProb));
        $timeout = max(0.0, round(1.0 - $w - $l, 6));

        $grossGain = $w * max(0.0, $avgWinAmount);
        $lossDrag = $l * max(0.0, $avgLossAmount);
        $costs = max(0.0, $tradingCosts);
        $ev = $grossGain - $lossDrag - $costs;

        return [
            'win_prob' => round($w, 4),
            'loss_prob' => round($l, 4),
            'timeout_neutral_prob' => round($timeout, 4),
            'gross_expected_gain' => round($grossGain, 4),
            'expected_loss_drag' => round($lossDrag, 4),
            'trading_costs' => round($costs, 4),
            'expected_value' => round($ev, 4),
            'is_positive_ev' => $ev > 0.0,
        ];
    }

    /**
     * Compute multiclass Brier, log-loss, directional ECE, balanced accuracy, macro F1,
     * per-class precision/recall/F1, confusion matrix, and naive majority baseline.
     *
     * @param  array<int, array<string, float>>  $predictedProbsRows
     * @param  array<int, string>  $actualLabels
     * @param  array<int, string>  $predictedLabels
     * @param  array<int, string>  $classes
     * @return array<string, mixed>
     */
    public function multiclassMetrics(
        array $predictedProbsRows,
        array $actualLabels,
        array $predictedLabels,
        array $classes = ['BULLISH', 'BEARISH', 'SIDEWAYS'],
    ): array {
        $n = min(count($predictedProbsRows), count($actualLabels), count($predictedLabels));
        if ($n === 0) {
            return [
                'count' => 0,
                'accuracy_pct' => null,
                'balanced_accuracy_pct' => null,
                'macro_f1' => null,
                'multiclass_brier' => null,
                'multiclass_log_loss' => null,
                'directional_ece' => null,
                'majority_baseline_class' => null,
                'majority_baseline_pct' => null,
                'excess_over_baseline_pct' => null,
                'per_class' => [],
                'confusion_matrix' => [],
                'predicted_distribution' => [],
                'actual_distribution' => [],
            ];
        }

        $brierSum = 0.0;
        $logLossSum = 0.0;
        $correct = 0;
        $actualCounts = array_fill_keys($classes, 0);
        $predCounts = array_fill_keys($classes, 0);
        $confusion = [];
        foreach ($classes as $a) {
            $confusion[$a] = array_fill_keys($classes, 0);
        }

        $maxConfs = [];
        $hitBins = [];

        for ($i = 0; $i < $n; $i++) {
            $actual = in_array($actualLabels[$i], $classes, true) ? $actualLabels[$i] : $classes[count($classes) - 1];
            $pred = in_array($predictedLabels[$i], $classes, true) ? $predictedLabels[$i] : $classes[count($classes) - 1];
            $probs = $predictedProbsRows[$i];

            $actualCounts[$actual] = ($actualCounts[$actual] ?? 0) + 1;
            $predCounts[$pred] = ($predCounts[$pred] ?? 0) + 1;
            $confusion[$actual][$pred] = ($confusion[$actual][$pred] ?? 0) + 1;

            $isHit = $actual === $pred;
            if ($isHit) {
                $correct++;
            }

            $sumP = 0.0;
            $normProbs = [];
            foreach ($classes as $c) {
                $p = max(0.0, (float) ($probs[$c] ?? 0.0));
                $normProbs[$c] = $p;
                $sumP += $p;
            }
            if ($sumP <= 1e-9) {
                $uniform = 1.0 / count($classes);
                foreach ($classes as $c) {
                    $normProbs[$c] = $uniform;
                }
            } else {
                foreach ($classes as $c) {
                    $normProbs[$c] /= $sumP;
                }
            }

            $rowBrier = 0.0;
            foreach ($classes as $c) {
                $y = $actual === $c ? 1.0 : 0.0;
                $diff = $normProbs[$c] - $y;
                $rowBrier += $diff * $diff;
            }
            $brierSum += $rowBrier;
            $logLossSum += -log(max(1e-6, min(1.0 - 1e-6, $normProbs[$actual])));

            $maxConfs[] = (float) ($normProbs[$pred] ?? (1.0 / count($classes)));
            $hitBins[] = $isHit ? 1.0 : 0.0;
        }

        $perClass = [];
        $recallSum = 0.0;
        $recallClasses = 0;
        $f1Sum = 0.0;
        foreach ($classes as $c) {
            $tp = $confusion[$c][$c];
            $act = $actualCounts[$c];
            $pred = $predCounts[$c];
            $precision = $pred > 0 ? $tp / $pred : 0.0;
            $recall = $act > 0 ? $tp / $act : 0.0;
            $f1 = ($precision + $recall) > 0.0 ? (2.0 * $precision * $recall) / ($precision + $recall) : 0.0;
            $perClass[$c] = [
                'precision' => round($precision, 4),
                'recall' => round($recall, 4),
                'f1' => round($f1, 4),
                'actual_count' => $act,
                'predicted_count' => $pred,
                'true_positive' => $tp,
            ];
            if ($act > 0) {
                $recallSum += $recall;
                $recallClasses++;
            }
            $f1Sum += $f1;
        }

        arsort($actualCounts);
        $majorityClass = (string) array_key_first($actualCounts);
        $majorityCount = (int) ($actualCounts[$majorityClass] ?? 0);
        $accuracyPct = round(($correct / $n) * 100.0, 2);
        $baselinePct = round(($majorityCount / $n) * 100.0, 2);
        $eceSummary = $this->calibrationSummary($maxConfs, $hitBins, 5);

        return [
            'count' => $n,
            'accuracy_pct' => $accuracyPct,
            'balanced_accuracy_pct' => $recallClasses > 0 ? round(($recallSum / $recallClasses) * 100.0, 2) : null,
            'macro_f1' => round($f1Sum / count($classes), 4),
            'multiclass_brier' => round($brierSum / $n, 6),
            'multiclass_log_loss' => round($logLossSum / $n, 6),
            'directional_ece' => $eceSummary['ece'],
            'majority_baseline_class' => $majorityClass,
            'majority_baseline_pct' => $baselinePct,
            'excess_over_baseline_pct' => round($accuracyPct - $baselinePct, 2),
            'per_class' => $perClass,
            'confusion_matrix' => $confusion,
            'predicted_distribution' => $predCounts,
            'actual_distribution' => $actualCounts,
        ];
    }
}
