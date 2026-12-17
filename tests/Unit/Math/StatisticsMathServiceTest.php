<?php

namespace Tests\Unit\Math;

use App\Services\Math\StatisticsMathService;
use InvalidArgumentException;
use Tests\TestCase;

class StatisticsMathServiceTest extends TestCase
{
    private StatisticsMathService $stats;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stats = new StatisticsMathService;
    }

    public function test_variance_and_standard_deviation_population_and_sample(): void
    {
        $values = [2, 4, 4, 4, 5, 5, 7, 9];

        // Mean = 5, sum((x - 5)^2) = 9+1+1+1+0+0+4+16 = 32
        // Population variance = 32 / 8 = 4.0, pop std dev = 2.0
        // Sample variance = 32 / 7 = 4.57142857, sample std dev = 2.13808994
        $this->assertEqualsWithDelta(5.0, $this->stats->mean($values), 0.0001);
        $this->assertEqualsWithDelta(4.0, $this->stats->variance($values, sample: false), 0.0001);
        $this->assertEqualsWithDelta(2.0, $this->stats->standardDeviation($values, sample: false), 0.0001);
        $this->assertEqualsWithDelta(32.0 / 7.0, $this->stats->variance($values, sample: true), 0.0001);
        $this->assertEqualsWithDelta(sqrt(32.0 / 7.0), $this->stats->standardDeviation($values, sample: true), 0.0001);
    }

    public function test_variance_rejects_insufficient_or_non_numeric_inputs(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->stats->variance([10.0], sample: true);
    }

    public function test_correlation_computes_exact_positive_and_negative_relationships(): void
    {
        $x = [1, 2, 3, 4, 5];
        $yPos = [2, 4, 6, 8, 10];
        $yNeg = [10, 8, 6, 4, 2];

        $this->assertEqualsWithDelta(1.0, $this->stats->correlation($x, $yPos), 0.0001);
        $this->assertEqualsWithDelta(-1.0, $this->stats->correlation($x, $yNeg), 0.0001);
    }

    public function test_correlation_rejects_mismatched_lengths(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->stats->correlation([1, 2, 3], [1, 2]);
    }

    public function test_linear_regression_and_trend_forecast(): void
    {
        // Exact line y = 2x + 3
        $x = [1, 2, 3, 4];
        $y = [5, 7, 9, 11];

        $reg = $this->stats->linearRegression($x, $y);
        $this->assertEqualsWithDelta(2.0, $reg['slope'], 0.0001);
        $this->assertEqualsWithDelta(3.0, $reg['intercept'], 0.0001);
        $this->assertEqualsWithDelta(1.0, $reg['r_squared'], 0.0001);
        $this->assertEqualsWithDelta(13.0, $reg['predicted_next'], 0.0001);

        $trend = $this->stats->linearRegressionTrend([10, 12, 14, 16]);
        $this->assertEqualsWithDelta(2.0, $trend['slope'], 0.0001);
        $this->assertEqualsWithDelta(10.0, $trend['intercept'], 0.0001);
        $this->assertEqualsWithDelta(18.0, $trend['predicted_next'], 0.0001);
    }

    public function test_wilson_confidence_interval_and_mean_ci(): void
    {
        $wilson = $this->stats->wilsonConfidenceInterval(12, 20);
        $this->assertGreaterThan(0.5, $wilson['center']);
        $this->assertGreaterThan(0.35, $wilson['lower']);
        $this->assertLessThan(0.85, $wilson['upper']);
        $this->assertGreaterThan($wilson['lower'], $wilson['upper']);

        $emptyWilson = $this->stats->wilsonConfidenceInterval(0, 0);
        $this->assertSame(0.0, $emptyWilson['lower']);
        $this->assertSame(1.0, $emptyWilson['upper']);

        $meanCi = $this->stats->meanConfidenceInterval([10.0, 12.0, 14.0, 16.0, 18.0]);
        $this->assertEqualsWithDelta(14.0, $meanCi['mean'], 0.0001);
        $this->assertGreaterThan(10.0, $meanCi['lower']);
        $this->assertLessThan(18.0, $meanCi['upper']);
    }

    public function test_bayesian_beta_posterior_and_z_score_anomaly(): void
    {
        // Prior Beta(2,2) + 8 wins, 2 losses => alpha=10, beta=4, posterior_mean=10/14=0.7143
        $bayes = $this->stats->bayesianBetaPosterior(2.0, 2.0, 8, 2);
        $this->assertEqualsWithDelta(10.0, $bayes['alpha'], 0.0001);
        $this->assertEqualsWithDelta(4.0, $bayes['beta'], 0.0001);
        $this->assertEqualsWithDelta(10.0 / 14.0, $bayes['posterior_mean'], 0.0001);
        $this->assertEqualsWithDelta(14.0, $bayes['effective_n'], 0.0001);

        $normal = $this->stats->zScoreAnomaly([4.8, 5.0, 5.1, 4.9, 5.3], 5.2);
        $this->assertFalse($normal['is_anomaly']);

        $spike = $this->stats->zScoreAnomaly([4.8, 5.0, 5.1, 4.9, 5.3], 15.0);
        $this->assertTrue($spike['is_anomaly']);
        $this->assertGreaterThan(2.5, $spike['z_score']);
    }

    public function test_welch_t_test_and_bonferroni_threshold(): void
    {
        $base = [-2.0, 1.0, 0.5, -1.5, 2.0, 0.0];
        $cand = [15.0, 18.0, 14.0, 20.0, 16.0, 17.0];

        $welch = $this->stats->twoSampleWelchTStat($base, $cand);
        $this->assertNotNull($welch);
        $this->assertGreaterThan(5.0, $welch['t_stat']);
        $this->assertLessThan(0.01, $welch['two_tailed_p']);

        $alpha5 = $this->stats->bonferroniThreshold(0.05, 5);
        $this->assertEqualsWithDelta(0.01, $alpha5, 0.0001);
    }
}
