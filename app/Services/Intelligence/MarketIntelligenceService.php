<?php

namespace App\Services\Intelligence;

use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\MarketIntelligenceSnapshot;
use App\Models\PaperPortfolio;
use App\Models\PaperTrade;
use App\Models\User;
use App\Services\MarketData\MarketDataAccessService;
use App\Services\MarketData\MarketDataHealthService;
use App\Services\MarketData\MarketDataService;
use App\Services\Math\PerformanceMathService;
use App\Services\Math\StatisticsMathService;
use App\Services\Math\TechnicalIndicatorService;
use Carbon\Carbon;

/**
 * Phase P3 Quantitative & Market Behaviour Intelligence Engine.
 * Computes measurable statistical, price-structure, regime, liquidity, breadth,
 * and behavioural proxy telemetry from authorized or mock/historical candles.
 */
class MarketIntelligenceService
{
    public function __construct(
        private readonly MarketDataService $marketDataService,
        private readonly MarketDataAccessService $accessService,
        private readonly MarketDataHealthService $healthService,
        private readonly StatisticsMathService $statsService,
        private readonly TechnicalIndicatorService $indicatorService,
        private readonly PerformanceMathService $performanceMath,
    ) {}

    /**
     * Build the full structured P3 quantitative & behavioural intelligence payload.
     *
     * @return array<string, mixed>
     */
    public function analyzeInstrument(
        Instrument $instrument,
        string $timeframe = '1d',
        ?User $user = null,
        ?PaperPortfolio $portfolio = null,
        int $limit = 90,
    ): array {
        $isOwner = $this->accessService->isAuthorizedOwner($user);
        $dataMode = strtoupper((string) ($portfolio?->data_mode ?: 'DEMO'));
        $onlyDemo = ! $isOwner ? true : ($dataMode === 'LIVE_MARKET_PAPER' ? false : null);
        if ($isOwner && $onlyDemo === null) {
            $hasGenuine = MarketCandle::query()
                ->where('instrument_id', $instrument->id)
                ->where('timeframe', $timeframe)
                ->where('is_demo', false)
                ->where('is_completed', true)
                ->exists();
            if ($hasGenuine) {
                $onlyDemo = false;
            }
        }

        $candles = $this->marketDataService->getCandles($instrument, $timeframe, $limit, null, $onlyDemo);
        if ($candles->isEmpty() && $onlyDemo !== false) {
            $this->marketDataService->seedDemoCandles($instrument, $timeframe, 90);
            $candles = $this->marketDataService->getCandles($instrument, $timeframe, $limit, null, $onlyDemo);
        }

        $health = $this->healthService->getHealthSnapshot();
        $upstoxConfigured = ($health['is_usable'] ?? false) === true;

        $meta = [
            'instrument_id' => $instrument->id,
            'symbol' => $instrument->symbol,
            'timeframe' => $timeframe,
            'data_mode' => $dataMode,
            'is_demo' => $candles->isEmpty() ? ($onlyDemo ?? (bool) $instrument->is_demo_data) : $candles->contains(fn (MarketCandle $c): bool => (bool) $c->is_demo),
            'data_source' => $candles->isNotEmpty() ? (string) $candles->last()->source : ($instrument->data_source ?: 'demo'),
            'candle_count' => $candles->count(),
            'p25_upstox_token_ready' => $upstoxConfigured,
            'p25_notice' => $upstoxConfigured
                ? 'Authorized Upstox token available; paper trading only.'
                : 'P2.5 incomplete until owner adds Upstox Analytics Token in /settings/integrations; running safely on mock/historical paper data.',
            'computed_at' => Carbon::now('Asia/Kolkata')->toIso8601String(),
        ];

        if ($candles->count() < 21) {
            return [
                'ok' => false,
                'reason' => sprintf('Need at least 21 completed %s candles for %s intelligence telemetry (found %d).', $timeframe, $instrument->symbol, $candles->count()),
                'meta' => $meta,
                'price_math' => null,
                'indicators' => null,
                'statistics' => null,
                'behaviour' => null,
                'breadth' => $this->computeWatchlistBreadth($timeframe, $onlyDemo),
                'portfolio_performance' => $this->computePortfolioRiskAdjustedMetrics($portfolio),
            ];
        }

        $bars = $candles->map(fn (MarketCandle $c): array => [
            'candle_time' => $c->candle_time->format('Y-m-d H:i:s'),
            'open' => (float) $c->open,
            'high' => (float) $c->high,
            'low' => (float) $c->low,
            'close' => (float) $c->close,
            'volume' => (int) $c->volume,
        ])->values()->all();

        $count = count($bars);
        $last = $bars[$count - 1];
        $prev = $bars[$count - 2];
        $closes = array_column($bars, 'close');
        $volumes = array_map('floatval', array_column($bars, 'volume'));

        // 1. Price Mathematics
        $pctReturns = $this->statsService->percentageReturns($closes);
        $logReturns = $this->statsService->logReturns($closes);
        $range = max(0.0001, $last['high'] - $last['low']);
        $body = abs($last['close'] - $last['open']);
        $upperWick = max(0.0, $last['high'] - max($last['open'], $last['close']));
        $lowerWick = max(0.0, min($last['open'], $last['close']) - $last['low']);
        $gapPct = $prev['close'] > 0.0 ? (($last['open'] - $prev['close']) / $prev['close']) * 100.0 : 0.0;

        $priceMath = [
            'latest_close' => round($last['close'], 4),
            'latest_return_pct' => round($pctReturns[count($pctReturns) - 1], 4),
            'latest_log_return' => round($logReturns[count($logReturns) - 1], 6),
            'candle_body_pct' => round(($body / $range) * 100.0, 2),
            'upper_wick_pct' => round(($upperWick / $range) * 100.0, 2),
            'lower_wick_pct' => round(($lowerWick / $range) * 100.0, 2),
            'gap_pct' => round($gapPct, 4),
            'price_range_pct' => round($last['close'] > 0.0 ? ($range / $last['close']) * 100.0 : 0.0, 4),
        ];

        // 2. Statistics (window = 20)
        $windowCloses = array_slice($closes, -20);
        $windowVolumes = array_slice($volumes, -20);
        $mean20 = $this->statsService->mean($windowCloses);
        $median20 = $this->statsService->median($windowCloses);
        $var20 = $this->statsService->variance($windowCloses, sample: false);
        $std20 = $this->statsService->standardDeviation($windowCloses, sample: false);
        $zClose = $std20 > 0.0 ? $this->statsService->zScore($windowCloses) : 0.0;
        $volStd = $this->statsService->standardDeviation($windowVolumes, sample: false);
        $zVolume = $volStd > 0.0 ? $this->statsService->zScore($windowVolumes) : 0.0;
        $regression = $this->statsService->linearRegressionTrend($windowCloses);

        // Pairwise correlation/covariance against first peer NSE stock if present
        $peerStats = $this->computePeerRelation($instrument, $timeframe, $closes, $onlyDemo);

        $statistics = [
            'mean_20' => round($mean20, 4),
            'median_20' => round($median20, 4),
            'variance_20' => round($var20, 6),
            'std_dev_20' => round($std20, 6),
            'z_score_close_20' => round($zClose, 4),
            'z_score_volume_20' => round($zVolume, 4),
            'regression_slope' => $regression['slope'],
            'regression_r2' => $regression['r_squared'],
            'peer_symbol' => $peerStats['peer_symbol'],
            'peer_correlation' => $peerStats['correlation'],
            'peer_covariance' => $peerStats['covariance'],
        ];

        // 3. Technical Indicators (P3 additions: Supertrend & OBV + existing)
        $rsiSeries = $this->indicatorService->rsi($closes, 14);
        $atrSeries = $this->indicatorService->atr($bars, 14);
        $adxSeries = $count >= 28 ? $this->indicatorService->adx($bars, 14) : null;
        $bbSeries = $this->indicatorService->bollingerBands($closes, 20, 2.0);
        $rvolSeries = $this->indicatorService->relativeVolume($volumes, 20);
        $obvSeries = $this->indicatorService->obv($bars);
        $supertrend = $this->indicatorService->supertrend($bars, 10, 3.0);
        $vwapSeries = $this->indicatorService->vwapForTimeframe($bars, $timeframe, (int) config('trading.daily_vwap_rolling_period', 20));

        $lastIdx = $count - 1;
        $rsiLatest = $rsiSeries[$lastIdx] ?? 50.0;
        $adxLatest = $adxSeries['adx'][$lastIdx] ?? 15.0;
        $plusDi = $adxSeries['plus_di'][$lastIdx] ?? 20.0;
        $minusDi = $adxSeries['minus_di'][$lastIdx] ?? 20.0;
        $atrLatest = $atrSeries[$lastIdx] ?? 0.0;
        $rvolLatest = $rvolSeries[$lastIdx] ?? 1.0;
        $bbUpper = $bbSeries['upper'][$lastIdx] ?? $last['close'];
        $bbLower = $bbSeries['lower'][$lastIdx] ?? $last['close'];
        $bbBand = max(0.0001, $bbUpper - $bbLower);
        $percentB = ($last['close'] - $bbLower) / $bbBand;
        $obvLatest = $obvSeries[$lastIdx];
        $obvPrev5 = $obvSeries[max(0, $lastIdx - 5)];
        $stDir = $supertrend['trend'][$lastIdx];
        $stLine = $supertrend['line'][$lastIdx];

        $indicators = [
            'rsi_14' => round((float) $rsiLatest, 4),
            'adx_14' => round((float) $adxLatest, 4),
            'atr_14' => round((float) $atrLatest, 4),
            'rvol_20' => round((float) $rvolLatest, 4),
            'vwap' => round((float) ($vwapSeries[$lastIdx] ?? $last['close']), 4),
            'bb_percent_b' => round($percentB, 4),
            'supertrend_direction' => $stDir,
            'supertrend_label' => $stDir === 1 ? 'BULLISH' : ($stDir === -1 ? 'BEARISH' : 'NEUTRAL'),
            'supertrend_line' => $stLine !== null ? round((float) $stLine, 4) : null,
            'obv' => round((float) $obvLatest, 2),
            'obv_5bar_delta' => round((float) ($obvLatest - $obvPrev5), 2),
        ];

        // 4. Market & Human Behaviour Quantitative Proxies (Strictly Measurable OHLCV Proxies)
        $zNormScore = max(0.0, min(100.0, 50.0 + ($zClose * 20.0)));
        $bbScore = max(0.0, min(100.0, $percentB * 100.0));
        $fearGreedScore = round((0.45 * (float) $rsiLatest) + (0.35 * $bbScore) + (0.20 * $zNormScore), 2);
        $fearGreedLabel = match (true) {
            $fearGreedScore < 25.0 => 'EXTREME_FEAR',
            $fearGreedScore < 45.0 => 'FEAR',
            $fearGreedScore <= 55.0 => 'NEUTRAL',
            $fearGreedScore <= 75.0 => 'GREED',
            default => 'EXTREME_GREED',
        };

        $panicSelling = ($priceMath['latest_return_pct'] <= -1.5 && $rvolLatest >= 1.6)
            || ($percentB < 0.05 && $zVolume >= 1.5);
        $fomoBuying = ($priceMath['latest_return_pct'] >= 1.5 && $rvolLatest >= 1.6 && $rsiLatest >= 68.0)
            || ($percentB > 0.98 && $zVolume >= 1.5);
        $herdMomentum = round(max(0.0, min(100.0, ((float) $rvolLatest * 25.0) + ((float) $adxLatest * 1.25))), 2);

        $turnovers = array_map(fn (array $b): float => $b['close'] * $b['volume'], array_slice($bars, -20));
        $avgTurnover = $this->statsService->mean($turnovers);
        $zeroVolBars = count(array_filter(array_slice($volumes, -20), fn (float $v): bool => $v <= 0.0));

        $atrPct = $last['close'] > 0.0 ? ($atrLatest / $last['close']) * 100.0 : 0.0;
        $regime = match (true) {
            $adxLatest >= 20.0 && ($stDir === 1 || $plusDi > $minusDi) => 'TRENDING_BULLISH',
            $adxLatest >= 20.0 && ($stDir === -1 || $minusDi > $plusDi) => 'TRENDING_BEARISH',
            $atrPct >= 2.2 || $rvolLatest >= 1.8 => 'HIGH_VOLATILITY_BREAKOUT',
            default => 'CHOPPY_RANGE',
        };

        $behaviour = [
            'disclaimer' => 'Proxies derived strictly from price, volume, volatility, and breadth statistics — never assumed as direct psychological states.',
            'regime' => $regime,
            'fear_greed_index' => $fearGreedScore,
            'fear_greed_label' => $fearGreedLabel,
            'panic_selling_detected' => $panicSelling,
            'fomo_buying_detected' => $fomoBuying,
            'herd_momentum_score' => $herdMomentum,
            'liquidity_avg_turnover_inr' => round($avgTurnover, 2),
            'liquidity_zero_volume_bars_20' => $zeroVolBars,
            'volatility_atr_pct' => round($atrPct, 4),
        ];

        $breadth = $this->computeWatchlistBreadth($timeframe, $onlyDemo);
        $portfolioPerf = $this->computePortfolioRiskAdjustedMetrics($portfolio);

        return [
            'ok' => true,
            'reason' => 'Quantitative & behavioural proxy telemetry computed cleanly.',
            'meta' => $meta,
            'price_math' => $priceMath,
            'indicators' => $indicators,
            'statistics' => $statistics,
            'behaviour' => $behaviour,
            'breadth' => $breadth,
            'portfolio_performance' => $portfolioPerf,
        ];
    }

    /**
     * Persist an auditable P3 intelligence snapshot into market_intelligence_snapshots.
     */
    public function persistSnapshot(
        Instrument $instrument,
        string $timeframe = '1d',
        ?User $user = null,
        ?PaperPortfolio $portfolio = null,
    ): ?MarketIntelligenceSnapshot {
        $analysis = $this->analyzeInstrument($instrument, $timeframe, $user, $portfolio);
        if (! ($analysis['ok'] ?? false)) {
            return null;
        }

        $meta = $analysis['meta'];
        $ind = $analysis['indicators'];
        $stats = $analysis['statistics'];
        $beh = $analysis['behaviour'];
        $breadth = $analysis['breadth'];
        $perf = $analysis['portfolio_performance'];

        $latestCandle = MarketCandle::query()
            ->where('instrument_id', $instrument->id)
            ->where('timeframe', $timeframe)
            ->where('is_demo', (bool) $meta['is_demo'])
            ->latest('candle_time')
            ->first();

        return MarketIntelligenceSnapshot::query()->create([
            'user_id' => $user?->id,
            'instrument_id' => $instrument->id,
            'timeframe' => $timeframe,
            'data_mode' => $meta['data_mode'],
            'data_source' => $meta['data_source'],
            'is_demo' => (bool) $meta['is_demo'],
            'candle_time' => $latestCandle?->candle_time ?? Carbon::now('Asia/Kolkata'),
            'regime' => $beh['regime'],
            'supertrend_direction' => $ind['supertrend_direction'],
            'fear_greed_score' => $beh['fear_greed_index'],
            'z_score' => $stats['z_score_close_20'],
            'obv' => $ind['obv'],
            'sortino_ratio' => $perf['period_sortino'] ?? null,
            'breadth_ratio' => $breadth['breadth_ratio'],
            'panic_selling_flag' => (bool) $beh['panic_selling_detected'],
            'fomo_buying_flag' => (bool) $beh['fomo_buying_detected'],
            'metrics_json' => $analysis,
            'computed_at' => Carbon::now(),
        ]);
    }

    /**
     * @param  array<int, float>  $baseCloses
     * @return array{peer_symbol: ?string, correlation: ?float, covariance: ?float}
     */
    private function computePeerRelation(
        Instrument $instrument,
        string $timeframe,
        array $baseCloses,
        ?bool $onlyDemo,
    ): array {
        $peer = Instrument::query()
            ->active()
            ->watchlist()
            ->where('id', '!=', $instrument->id)
            ->orderBy('symbol')
            ->first();

        if ($peer === null) {
            return ['peer_symbol' => null, 'correlation' => null, 'covariance' => null];
        }

        $peerCandles = $this->marketDataService->getCandles($peer, $timeframe, count($baseCloses), null, $onlyDemo);
        $peerCloses = $peerCandles->pluck('close')->map(fn ($v): float => (float) $v)->all();

        $n = min(count($baseCloses), count($peerCloses), 20);
        if ($n < 5) {
            return ['peer_symbol' => $peer->symbol, 'correlation' => null, 'covariance' => null];
        }

        $x = array_slice($baseCloses, -$n);
        $y = array_slice($peerCloses, -$n);

        try {
            $corr = $this->statsService->correlation($x, $y);
            $cov = $this->statsService->covariance($x, $y, sample: false);

            return [
                'peer_symbol' => $peer->symbol,
                'correlation' => round($corr, 4),
                'covariance' => round($cov, 6),
            ];
        } catch (\InvalidArgumentException) {
            return ['peer_symbol' => $peer->symbol, 'correlation' => null, 'covariance' => null];
        }
    }

    /**
     * @return array{watchlist_evaluated: int, advancing: int, declining: int, above_sma20: int, breadth_ratio: float}
     */
    private function computeWatchlistBreadth(string $timeframe, ?bool $onlyDemo): array
    {
        $watchlist = Instrument::query()->active()->watchlist()->limit(20)->get(['id']);
        $evaluated = 0;
        $advancing = 0;
        $declining = 0;
        $aboveSma20 = 0;

        if ($watchlist->isEmpty()) {
            return [
                'watchlist_evaluated' => 0,
                'advancing' => 0,
                'declining' => 0,
                'above_sma20' => 0,
                'breadth_ratio' => 0.0,
            ];
        }

        $ids = $watchlist->pluck('id')->all();
        $rows = MarketCandle::query()
            ->whereIn('instrument_id', $ids)
            ->where('timeframe', $timeframe)
            ->when($onlyDemo === true, fn ($q) => $q->where('is_demo', true))
            ->when($onlyDemo === false, fn ($q) => $q->where('is_demo', false))
            ->orderBy('candle_time', 'asc')
            ->get(['instrument_id', 'candle_time', 'close', 'source', 'is_demo']);

        $sourcePriority = static function (string $source, bool $isDemo): int {
            if ($source === 'upstox' || (! $isDemo && $source !== 'demo_simulated')) {
                return 3;
            }
            if ($source === 'csv_upload') {
                return 2;
            }

            return 1;
        };

        $byInstrument = [];
        foreach ($rows as $row) {
            $instId = (int) $row->instrument_id;
            $timeKey = (string) $row->candle_time;
            $prio = $sourcePriority((string) $row->source, (bool) $row->is_demo);

            if (! isset($byInstrument[$instId][$timeKey]) || $prio > $byInstrument[$instId][$timeKey]['prio']) {
                $byInstrument[$instId][$timeKey] = [
                    'close' => (float) $row->close,
                    'prio' => $prio,
                ];
            }
        }

        foreach ($ids as $instId) {
            $series = array_values($byInstrument[(int) $instId] ?? []);
            if (count($series) > 25) {
                $series = array_slice($series, -25);
            }

            $cnt = count($series);
            if ($cnt < 2) {
                continue;
            }

            $closes = array_column($series, 'close');
            $evaluated++;

            if ($closes[$cnt - 1] > $closes[$cnt - 2]) {
                $advancing++;
            } elseif ($closes[$cnt - 1] < $closes[$cnt - 2]) {
                $declining++;
            }

            if ($cnt >= 20) {
                $sma = $this->indicatorService->sma($closes, 20);
                if (($sma[$cnt - 1] ?? null) !== null && $closes[$cnt - 1] >= $sma[$cnt - 1]) {
                    $aboveSma20++;
                }
            }
        }

        $breadthRatio = $evaluated > 0 ? round($advancing / $evaluated, 4) : 0.0;

        return [
            'watchlist_evaluated' => $evaluated,
            'advancing' => $advancing,
            'declining' => $declining,
            'above_sma20' => $aboveSma20,
            'breadth_ratio' => $breadthRatio,
        ];
    }

    /**
     * @return array{completed_trades: int, period_sortino: ?float, annualized_sortino: ?float, period_sharpe: ?float}
     */
    private function computePortfolioRiskAdjustedMetrics(?PaperPortfolio $portfolio): array
    {
        if ($portfolio === null) {
            return [
                'completed_trades' => 0,
                'period_sortino' => null,
                'annualized_sortino' => null,
                'period_sharpe' => null,
            ];
        }

        $returns = PaperTrade::query()
            ->where('portfolio_id', $portfolio->id)
            ->orderBy('exited_at')
            ->pluck('return_pct')
            ->map(fn ($v): float => (float) $v)
            ->all();

        $count = count($returns);
        if ($count < 2) {
            return [
                'completed_trades' => $count,
                'period_sortino' => null,
                'annualized_sortino' => null,
                'period_sharpe' => null,
            ];
        }

        $sortino = $this->performanceMath->sortinoRatio($returns);
        $sharpePeriod = null;

        try {
            $sharpe = $this->performanceMath->sharpeRatio($returns);
            $sharpePeriod = $sharpe['period_sharpe'];
        } catch (\InvalidArgumentException) {
            $sharpePeriod = null;
        }

        return [
            'completed_trades' => $count,
            'period_sortino' => $sortino['period_sortino'],
            'annualized_sortino' => $sortino['annualized_sortino'],
            'period_sharpe' => $sharpePeriod,
        ];
    }
}
