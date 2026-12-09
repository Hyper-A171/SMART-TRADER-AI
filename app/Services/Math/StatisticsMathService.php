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

        return round(array_sum($series) / count($series), 8);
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

        return round($sumSquaredDiffs / $divisor, 8);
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
        return round(sqrt($this->variance($values, $sample)), 8);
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

        return round(max(-1.0, min(1.0, $r)), 8);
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
            'slope' => round($slope, 8),
            'intercept' => round($intercept, 8),
            'r_squared' => round(max(0.0, min(1.0, $rSquared)), 8),
            'predicted_next' => round($predictedNext, 8),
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
}
