<?php

namespace App\Services\Learning;

use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\ModelVersion;
use App\Services\Math\StatisticsMathService;
use App\Services\Math\TechnicalIndicatorService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Pure-PHP causal machine learning pipeline for SMART TRADER AI predictive intelligence.
 *
 * Trains and calibrates regularized Histogram Gradient-Boosted Decision Stumps (OvR GBDT)
 * and L2 Multinomial Logistic Regression on strictly chronological Train/Validation/Test
 * splits without look-ahead bias, persists reference feature distributions for PSI drift
 * monitoring, and governs statistical ModelVersion promotion & safe fallback retention.
 */
class PredictiveModelTrainerService
{
    public const FEATURE_NAMES = [
        'ret_1_z',
        'ret_3_z',
        'ret_5_z',
        'ret_10_z',
        'ema_spread_atr',
        'ema21_50_atr',
        'rsi_centered',
        'di_imbalance',
        'adx_norm',
        'macd_atr_ratio',
        'macd_hist_slope',
        'bb_position',
        'bb_width_atr',
        'rvol_excess',
        'clv',
        'body_ratio',
        'obv_slope',
        'mkt_ret_z',
        'rel_strength_z',
        'tod_norm',
        'is_open_session',
        'is_midday_lull',
        'horizon_vol_ratio',
    ];

    public function __construct(
        private readonly TechnicalIndicatorService $indicatorService,
        private readonly StatisticsMathService $statisticsMath,
    ) {}

    /**
     * Train, calibrate, and strictly out-of-sample validate a horizon-specific predictive model
     * from mode-isolated historical database candles.
     *
     * @return array<string, mixed>
     */
    public function trainAndPersistHorizonModel(
        string $horizonCode = '15m',
        string $dataMode = 'LIVE_MARKET_PAPER',
        ?int $portfolioId = null,
        ?Carbon $asOfUtc = null,
        float $moveThresholdPct = 0.20,
    ): array {
        $normalizedMode = strtoupper(trim($dataMode ?: 'LIVE_MARKET_PAPER'));
        $onlyDemo = $normalizedMode === 'DEMO';
        $timeframe = match ($horizonCode) {
            '1d' => '1d',
            '1h' => '1h',
            default => '15m',
        };
        $horizonBars = $horizonCode === '1h' && $timeframe === '15m' ? 4 : 1;

        $instruments = Instrument::query()
            ->where('is_active', true)
            ->where('is_demo_data', $onlyDemo)
            ->orderBy('id')
            ->get();

        $candlesBySymbol = [];
        foreach ($instruments as $inst) {
            $query = MarketCandle::query()
                ->where('instrument_id', $inst->id)
                ->where('timeframe', $timeframe)
                ->where('is_demo', $onlyDemo)
                ->when(! $onlyDemo, static function ($q) use ($asOfUtc): void {
                    $q->where('is_completed', true);
                    if ($asOfUtc !== null) {
                        $q->where(static function ($sub) use ($asOfUtc): void {
                            $sub->whereNull('candle_end_time')
                                ->orWhere('candle_end_time', '<=', $asOfUtc);
                        });
                    }
                })
                ->when($asOfUtc !== null, static function ($q) use ($asOfUtc): void {
                    $cutoffIst = $asOfUtc->copy()->setTimezone('Asia/Kolkata')->format('Y-m-d H:i:s');
                    $q->where('candle_time', '<=', $cutoffIst);
                })
                ->orderBy('candle_time');

            $rows = $query->get()->map(static fn (MarketCandle $c): array => [
                'candle_time' => $c->candle_time->format('Y-m-d H:i:s'),
                'open' => (float) $c->open,
                'high' => (float) $c->high,
                'low' => (float) $c->low,
                'close' => (float) $c->close,
                'volume' => (int) $c->volume,
            ])->all();

            if (count($rows) >= 65) {
                $candlesBySymbol[$inst->symbol] = $rows;
            }
        }

        if ($candlesBySymbol === []) {
            return [
                'ok' => false,
                'status' => 'INSUFFICIENT_DATA',
                'reason' => 'No eligible instruments with >= 65 historical candles.',
                'model_version_id' => null,
            ];
        }

        $samples = $this->buildDatasetFromCandles($candlesBySymbol, $timeframe, $horizonBars, $moveThresholdPct);
        $minTotalSamples = max(120, (int) config('trading.learning.predictive.min_ml_train_samples', 200));
        if (count($samples) < $minTotalSamples) {
            return [
                'ok' => false,
                'status' => 'INSUFFICIENT_DATA',
                'reason' => sprintf('Only %d causal samples built (%d required).', count($samples), $minTotalSamples),
                'sample_count' => count($samples),
                'model_version_id' => null,
            ];
        }

        $eval = $this->trainAndValidateCandidate($samples, $horizonCode);
        if (! ($eval['ok'] ?? false)) {
            return $eval;
        }

        $priorValidated = ModelVersion::query()
            ->whereNull('strategy_id')
            ->where('data_mode', $normalizedMode)
            ->where('model_type', 'like', 'PREDICTIVE_%')
            ->where('is_validated', true)
            ->whereNull('rolled_back_at')
            ->where('version', 'like', 'pred-'.$horizonCode.'-%')
            ->orderByDesc('id')
            ->first();

        $oos = $eval['oos_metrics'];
        $priorBal = (float) ($priorValidated?->validation_metrics['oos_balanced_accuracy_pct'] ?? 33.33);
        $priorAcc = (float) ($priorValidated?->validation_metrics['oos_accuracy_pct'] ?? 0.0);

        $beatsNaive = ((float) ($oos['excess_over_baseline_pct'] ?? -1.0) > 0.0)
            && ((float) ($oos['balanced_accuracy_pct'] ?? 0.0) >= 35.5)
            && ((float) ($oos['directional_ece'] ?? 1.0) <= 0.14);

        $beatsOrMaintainsPrior = $priorValidated === null
            || ((float) ($oos['balanced_accuracy_pct'] ?? 0.0) >= ($priorBal - 0.5)
                && (float) ($oos['accuracy_pct'] ?? 0.0) >= ($priorAcc - 0.5));

        $eligibleForValidation = $beatsNaive && $beatsOrMaintainsPrior;
        $nextSeq = ModelVersion::query()->whereNull('strategy_id')->count() + 1;
        $verStr = sprintf('pred-%s-v%d', $horizonCode, $nextSeq);

        $saved = DB::transaction(function () use (
            $normalizedMode,
            $portfolioId,
            $horizonCode,
            $verStr,
            $eval,
            $eligibleForValidation,
            $priorValidated,
            $beatsNaive,
            $beatsOrMaintainsPrior
        ): ModelVersion {
            $now = Carbon::now('UTC');
            if ($eligibleForValidation && $priorValidated !== null) {
                $priorValidated->update(['is_promoted' => false]);
            }

            return ModelVersion::query()->create([
                'strategy_id' => null,
                'parent_model_version_id' => $priorValidated?->id,
                'portfolio_id' => $portfolioId,
                'data_mode' => $normalizedMode,
                'version' => $verStr,
                'model_type' => 'PREDICTIVE_'.strtoupper((string) $eval['selected_family']),
                'status' => $eligibleForValidation ? 'VALIDATED' : 'REJECTED',
                'is_validated' => $eligibleForValidation,
                'is_promoted' => $eligibleForValidation,
                'hyperparameters' => [
                    'horizon_code' => $horizonCode,
                    'feature_names' => self::FEATURE_NAMES,
                    'artifact' => $eval['artifact'],
                    'feature_reference' => $eval['feature_reference'],
                ],
                'validation_metrics' => [
                    'horizon_code' => $horizonCode,
                    'selected_family' => $eval['selected_family'],
                    'splits' => $eval['splits'],
                    'trained_at_utc' => $now->toIso8601String(),
                    'data_end_ist' => $eval['data_end_ist'],
                    'oos_accuracy_pct' => $eval['oos_metrics']['accuracy_pct'],
                    'oos_majority_baseline_pct' => $eval['oos_metrics']['majority_baseline_pct'],
                    'oos_excess_over_baseline_pct' => $eval['oos_metrics']['excess_over_baseline_pct'],
                    'oos_balanced_accuracy_pct' => $eval['oos_metrics']['balanced_accuracy_pct'],
                    'oos_macro_f1' => $eval['oos_metrics']['macro_f1'],
                    'oos_multiclass_brier' => $eval['oos_metrics']['multiclass_brier'],
                    'oos_multiclass_log_loss' => $eval['oos_metrics']['multiclass_log_loss'],
                    'oos_directional_ece' => $eval['oos_metrics']['directional_ece'],
                    'oos_per_class' => $eval['oos_metrics']['per_class'],
                    'oos_gross_bull_edge_pct' => $eval['oos_gross_bull_edge_pct'],
                    'oos_bull_calls' => $eval['oos_bull_calls'],
                    'beats_naive_baseline' => $beatsNaive,
                    'beats_or_maintains_prior' => $beatsOrMaintainsPrior,
                    'previous_accuracy_pct' => $priorValidated?->validation_metrics['oos_accuracy_pct'] ?? null,
                ],
                'validated_at' => $eligibleForValidation ? $now : null,
                'promoted_at' => $eligibleForValidation ? $now : null,
                'rollback_reason' => $eligibleForValidation ? null : 'Failed out-of-sample naive baseline / calibration / prior-retention criteria.',
            ]);
        });

        return [
            'ok' => true,
            'status' => $saved->status,
            'validated' => $eligibleForValidation,
            'model_version_id' => $saved->id,
            'version' => $saved->version,
            'retained_prior_id' => (! $eligibleForValidation && $priorValidated !== null) ? $priorValidated->id : null,
            'oos_metrics' => $eval['oos_metrics'],
            'splits' => $eval['splits'],
        ];
    }

    /**
     * Load active validated predictive model artifact for a given horizon and mode.
     */
    public function getActiveValidatedModel(string $horizonCode, string $dataMode): ?ModelVersion
    {
        $normalizedMode = strtoupper(trim($dataMode ?: 'LIVE_MARKET_PAPER'));

        return ModelVersion::query()
            ->whereNull('strategy_id')
            ->where('data_mode', $normalizedMode)
            ->where('model_type', 'like', 'PREDICTIVE_%')
            ->where('is_validated', true)
            ->whereNull('rolled_back_at')
            ->where('version', 'like', 'pred-'.$horizonCode.'-%')
            ->orderByDesc('is_promoted')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Extract strictly causal normalized 23-element feature vector at index $idx.
     *
     * @param  array<int, array<string, mixed>>  $candles
     * @param  array<string, array<int, mixed>>|null  $precomputedIndicators
     * @param  array<string, float>  $marketRetByTs
     * @return array<int, float>
     */
    public function extractCausalFeatures(
        array $candles,
        int $idx,
        string $timeframe = '15m',
        int $horizonBars = 1,
        ?array $precomputedIndicators = null,
        array $marketRetByTs = [],
    ): array {
        $ind = $precomputedIndicators ?? $this->computeIndicatorBundle($candles);
        $closes = $ind['closes'];
        $c = max(0.05, (float) $closes[$idx]);
        $atr = max($c * 0.0025, (float) ($ind['atr14'][$idx] ?? ($c * 0.005)));
        $atrPct = ($atr / $c) * 100.0;
        $horizonVolPct = max(0.08, $atrPct * 0.55 * sqrt((float) max(1, $horizonBars)));

        $c1 = max(0.05, (float) ($closes[max(0, $idx - 1)] ?? $c));
        $c3 = max(0.05, (float) ($closes[max(0, $idx - 3)] ?? $c));
        $c5 = max(0.05, (float) ($closes[max(0, $idx - 5)] ?? $c));
        $c10 = max(0.05, (float) ($closes[max(0, $idx - 10)] ?? $c));

        $r1 = (($c - $c1) / $c1) * 100.0;
        $r3 = (($c - $c3) / $c3) * 100.0;
        $r5 = (($c - $c5) / $c5) * 100.0;
        $r10 = (($c - $c10) / $c10) * 100.0;

        $e9 = (float) ($ind['ema9'][$idx] ?? $c);
        $e21 = (float) ($ind['ema21'][$idx] ?? $c);
        $e50 = (float) ($ind['ema50'][$idx] ?? $e21);
        $rsi = (float) ($ind['rsi14'][$idx] ?? 50.0);
        $mHist = (float) ($ind['macd_hist'][$idx] ?? 0.0);
        $mHistPrev = (float) ($ind['macd_hist'][max(0, $idx - 1)] ?? $mHist);
        $adx = (float) ($ind['adx'][$idx] ?? 18.0);
        $pdi = (float) ($ind['plus_di'][$idx] ?? 15.0);
        $mdi = (float) ($ind['minus_di'][$idx] ?? 15.0);
        $rvol = (float) ($ind['rvol20'][$idx] ?? 1.0);

        $bbLo = (float) ($ind['bb_lower'][$idx] ?? ($c * 0.99));
        $bbUp = (float) ($ind['bb_upper'][$idx] ?? ($c * 1.01));
        $bbWidth = max(1e-5, $bbUp - $bbLo);
        $bbPos = max(-1.5, min(1.5, (($c - $bbLo) / $bbWidth * 2.0) - 1.0));
        $bbWidthPct = ($bbWidth / $c) * 100.0;

        $barH = max($c, (float) ($candles[$idx]['high'] ?? $c));
        $barL = min($c, (float) ($candles[$idx]['low'] ?? $c));
        $barO = (float) ($candles[$idx]['open'] ?? $c);
        $barRange = max($c * 0.0005, $barH - $barL);
        $clv = ((2.0 * $c) - $barH - $barL) / $barRange;
        $bodyRatio = ($c - $barO) / $barRange;

        $ts = (string) ($candles[$idx]['candle_time'] ?? '');
        $hh = strlen($ts) >= 13 ? (int) substr($ts, 11, 2) : 12;
        $mm = strlen($ts) >= 16 ? (int) substr($ts, 14, 2) : 0;
        $minsSinceOpen = max(0, ($hh * 60 + $mm) - (9 * 60 + 15));
        $todNorm = $timeframe === '1d' ? 0.0 : (($minsSinceOpen / 375.0) * 2.0 - 1.0);
        $isOpenSession = ($timeframe !== '1d' && $minsSinceOpen <= 45) ? 1.0 : 0.0;
        $isMiddayLull = ($timeframe !== '1d' && $minsSinceOpen >= 165 && $minsSinceOpen <= 270) ? 1.0 : 0.0;

        $mktRet = ($marketRetByTs[$ts] ?? ($r1 / 100.0)) * 100.0;
        $relStrength = $r1 - $mktRet;

        $obvSlope = 0.0;
        $obvPrev = (float) ($ind['obv'][max(0, $idx - 5)] ?? 0.0);
        $obvCur = (float) ($ind['obv'][$idx] ?? 0.0);
        if (abs($obvPrev) > 1.0) {
            $obvSlope = max(-1.0, min(1.0, ($obvCur - $obvPrev) / abs($obvPrev)));
        }

        return [
            max(-3.0, min(3.0, $r1 / max(0.08, $atrPct))),
            max(-3.0, min(3.0, $r3 / max(0.12, $atrPct))),
            max(-3.0, min(3.0, $r5 / max(0.15, $atrPct))),
            max(-3.0, min(3.0, $r10 / max(0.20, $atrPct))),
            max(-2.5, min(2.5, ($e9 - $e21) / $atr)),
            max(-2.5, min(2.5, ($e21 - $e50) / $atr)),
            max(-1.5, min(1.5, ($rsi - 50.0) / 20.0)),
            max(-1.0, min(1.0, ($pdi - $mdi) / max(15.0, $pdi + $mdi))),
            max(-1.5, min(1.5, ($adx - 20.0) / 15.0)),
            max(-2.0, min(2.0, $mHist / $atr)),
            max(-2.0, min(2.0, ($mHist - $mHistPrev) / $atr)),
            round($bbPos, 5),
            round(min(3.0, $bbWidthPct / max(0.1, $atrPct)), 5),
            max(-1.0, min(2.0, $rvol - 1.0)),
            round(max(-1.0, min(1.0, $clv)), 5),
            round(max(-1.0, min(1.0, $bodyRatio)), 5),
            round($obvSlope, 5),
            max(-3.0, min(3.0, $mktRet / max(0.08, $atrPct))),
            max(-3.0, min(3.0, $relStrength / max(0.08, $atrPct))),
            round(max(-1.0, min(1.0, $todNorm)), 5),
            $isOpenSession,
            $isMiddayLull,
            round(min(3.0, $horizonVolPct / 0.20), 5),
        ];
    }

    /**
     * Precompute causal technical indicator series across $candles.
     *
     * @param  array<int, array<string, mixed>>  $candles
     * @return array<string, array<int, mixed>>
     */
    public function computeIndicatorBundle(array $candles): array
    {
        $closes = array_map(static fn (array $c): float => (float) $c['close'], $candles);
        $volumes = array_map(static fn (array $c): float => (float) ($c['volume'] ?? 0), $candles);
        $macd = $this->indicatorService->macd($closes);
        $adx = $this->indicatorService->adx($candles, 14);
        $bb = $this->indicatorService->bollingerBands($closes, 20, 2.0);
        $ema21 = $this->indicatorService->ema($closes, 21);

        return [
            'closes' => $closes,
            'ema9' => $this->indicatorService->ema($closes, 9),
            'ema21' => $ema21,
            'ema50' => count($closes) >= 50 ? $this->indicatorService->ema($closes, 50) : $ema21,
            'rsi14' => $this->indicatorService->rsi($closes, 14),
            'macd_hist' => $macd['histogram'],
            'atr14' => $this->indicatorService->atr($candles, 14),
            'adx' => $adx['adx'],
            'plus_di' => $adx['plus_di'],
            'minus_di' => $adx['minus_di'],
            'bb_lower' => $bb['lower'],
            'bb_upper' => $bb['upper'],
            'rvol20' => $this->indicatorService->relativeVolume($volumes, 20),
            'obv' => $this->indicatorService->obv($candles),
        ];
    }

    /**
     * Build globally sorted chronological causal dataset across symbols.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $candlesBySymbol
     * @return array<int, array<string, mixed>>
     */
    public function buildDatasetFromCandles(
        array $candlesBySymbol,
        string $timeframe,
        int $horizonBars = 1,
        float $moveThresholdPct = 0.20,
    ): array {
        $breadthByTs = [];
        foreach ($candlesBySymbol as $bars) {
            $n = count($bars);
            for ($i = 1; $i < $n; $i++) {
                $ts = (string) $bars[$i]['candle_time'];
                $prev = max(0.05, (float) $bars[$i - 1]['close']);
                $breadthByTs[$ts][] = ((float) $bars[$i]['close'] - $prev) / $prev;
            }
        }
        $marketRetByTs = [];
        foreach ($breadthByTs as $ts => $rets) {
            $marketRetByTs[$ts] = array_sum($rets) / max(1, count($rets));
        }

        $samples = [];
        $startBar = 55;
        foreach ($candlesBySymbol as $sym => $bars) {
            $n = count($bars);
            if ($n <= ($startBar + $horizonBars + 1)) {
                continue;
            }
            $ind = $this->computeIndicatorBundle($bars);
            $closes = $ind['closes'];
            for ($i = $startBar; $i < $n - $horizonBars; $i++) {
                $c = max(0.05, (float) $closes[$i]);
                $futClose = (float) $closes[$i + $horizonBars];
                $futRet = (($futClose - $c) / $c) * 100.0;
                $y = $futRet >= $moveThresholdPct ? 0 : ($futRet <= -$moveThresholdPct ? 1 : 2);
                $samples[] = [
                    'ts' => (string) $bars[$i]['candle_time'],
                    'sym' => $sym,
                    'x' => $this->extractCausalFeatures($bars, $i, $timeframe, $horizonBars, $ind, $marketRetByTs),
                    'fut_ret' => $futRet,
                    'y' => $y,
                ];
            }
        }

        usort($samples, static fn (array $a, array $b): int => strcmp($a['ts'], $b['ts']));

        return $samples;
    }

    /**
     * Strictly chronological Train (60%) -> Val (20%) -> Untouched OOS Test (20%) fit and evaluation.
     *
     * @param  array<int, array<string, mixed>>  $samples
     * @return array<string, mixed>
     */
    public function trainAndValidateCandidate(
        array $samples,
        string $horizonCode = '15m',
        float $trainRatio = 0.60,
        float $valRatio = 0.20,
    ): array {
        $n = count($samples);
        if ($n < 90) {
            return ['ok' => false, 'status' => 'INSUFFICIENT_DATA', 'reason' => 'Fewer than 90 causal samples.'];
        }

        $nTrain = max(50, (int) floor($trainRatio * $n));
        $nVal = max(20, (int) floor($valRatio * $n));
        if (($nTrain + $nVal) >= $n - 15) {
            return ['ok' => false, 'status' => 'INSUFFICIENT_DATA', 'reason' => 'Insufficient untouched OOS test window.'];
        }

        $train = array_slice($samples, 0, $nTrain);
        $val = array_slice($samples, $nTrain, $nVal);
        $test = array_slice($samples, $nTrain + $nVal);

        $priors = $this->classPriors($train);
        $logReg = $this->trainMultinomialLogReg($train);
        $gbdt = $this->trainHistogramGbdt($train);

        $tLr = $this->calibrateTemperature($val, fn (array $x): array => $this->predictLogRegRaw($logReg, $x));
        $tGb = $this->calibrateTemperature($val, fn (array $x): array => $this->predictGbdtRaw($gbdt, $x));

        $valEvalFn = [
            'gbdt' => fn (array $x): array => $this->applyTemp($this->predictGbdtRaw($gbdt, $x), $tGb),
            'logreg' => fn (array $x): array => $this->applyTemp($this->predictLogRegRaw($logReg, $x), $tLr),
            'hybrid' => function (array $x) use ($logReg, $gbdt, $tLr, $tGb): array {
                $p1 = $this->applyTemp($this->predictLogRegRaw($logReg, $x), $tLr);
                $p2 = $this->applyTemp($this->predictGbdtRaw($gbdt, $x), $tGb);

                return [0.45 * $p1[0] + 0.55 * $p2[0], 0.45 * $p1[1] + 0.55 * $p2[1], 0.45 * $p1[2] + 0.55 * $p2[2]];
            },
        ];

        $bestFamily = 'gbdt';
        $bestValScore = -1e9;
        $bestGamma = 0.0;
        $tHybrid = 1.0;

        foreach ($valEvalFn as $fam => $fn) {
            $tCur = $fam === 'hybrid' ? $this->calibrateTemperature($val, $fn) : 1.0;
            if ($fam === 'hybrid') {
                $tHybrid = $tCur;
            }
            $fnCal = fn (array $x): array => $fam === 'hybrid' ? $this->applyTemp($fn($x), $tCur) : $fn($x);

            foreach ([0.0, 0.35, 0.55] as $gamma) {
                $m = $this->evaluateSplit($val, $fnCal, $priors, $gamma)['metrics'];
                // Composite validation utility favoring excess accuracy over majority baseline & balanced Macro F1, minus calibration penalty
                $score = ($m['excess_over_baseline_pct'] * 0.8) + (($m['balanced_accuracy_pct'] - 33.33) * 0.9) - ($m['multiclass_log_loss'] * 5.0);
                if ($score > $bestValScore) {
                    $bestValScore = $score;
                    $bestFamily = $fam;
                    $bestGamma = $gamma;
                }
            }
        }

        $artifact = [
            'family' => $bestFamily,
            'horizon_code' => $horizonCode,
            'priors' => $priors,
            'prior_gamma' => $bestGamma,
            'logreg' => array_merge($logReg, ['temp' => $tLr]),
            'gbdt' => array_merge($gbdt, ['temp' => $tGb]),
            'hybrid_temp' => $tHybrid,
        ];

        $oos = $this->evaluateSplit(
            $test,
            fn (array $x): array => $this->predictRawProbsFromArtifact($artifact, $x),
            $priors,
            $bestGamma
        );

        $trainVal = array_merge($train, $val);
        $featureRef = $this->computeFeatureReferenceDistribution(array_column($trainVal, 'x'));

        return [
            'ok' => true,
            'selected_family' => $bestFamily,
            'prior_gamma' => $bestGamma,
            'splits' => [
                'train' => count($train),
                'val' => count($val),
                'test' => count($test),
                'train_range' => [$train[0]['ts'], $train[count($train) - 1]['ts']],
                'test_range' => [$test[0]['ts'], $test[count($test) - 1]['ts']],
            ],
            'data_end_ist' => $samples[$n - 1]['ts'],
            'artifact' => $artifact,
            'feature_reference' => $featureRef,
            'oos_metrics' => $oos['metrics'],
            'oos_gross_bull_edge_pct' => $oos['gross_bull_edge_pct'],
            'oos_bull_calls' => $oos['bull_calls'],
        ];
    }

    /**
     * Fast point-in-time inference from a persisted ModelVersion artifact.
     *
     * @param  array<string, mixed>  $artifact
     * @param  array<int, float>  $featureVec
     * @return array{prob_bullish: float, prob_bearish: float, prob_sideways: float, direction_label: string, model_family: string}
     */
    public function predictFromArtifact(array $artifact, array $featureVec): array
    {
        $p = $this->predictRawProbsFromArtifact($artifact, $featureVec);
        $priors = $artifact['priors'] ?? [0.3333, 0.3333, 0.3334];
        $gamma = (float) ($artifact['prior_gamma'] ?? 0.0);

        $labels = ['BULLISH', 'BEARISH', 'SIDEWAYS'];
        if ($gamma > 0.0) {
            $adj = [
                $p[0] / pow(max(0.05, (float) $priors[0]), $gamma),
                $p[1] / pow(max(0.05, (float) $priors[1]), $gamma),
                $p[2] / pow(max(0.05, (float) $priors[2]), $gamma),
            ];
            $maxIdx = ($adj[0] >= $adj[1] && $adj[0] >= $adj[2]) ? 0 : (($adj[1] >= $adj[0] && $adj[1] >= $adj[2]) ? 1 : 2);
        } else {
            $maxIdx = ($p[0] >= $p[1] && $p[0] >= $p[2]) ? 0 : (($p[1] >= $p[0] && $p[1] >= $p[2]) ? 1 : 2);
        }

        return [
            'prob_bullish' => round($p[0], 4),
            'prob_bearish' => round($p[1], 4),
            'prob_sideways' => round(max(0.0, 1.0 - round($p[0], 4) - round($p[1], 4)), 4),
            'direction_label' => $labels[$maxIdx],
            'model_family' => (string) ($artifact['family'] ?? 'gbdt'),
        ];
    }

    /**
     * Compute Population Stability Index (PSI) and Mean Z-Shift across recent feature vectors
     * compared to training reference bins to detect non-stationary market regime/feature drift.
     *
     * @param  array<string, mixed>  $refDist
     * @param  array<int, array<int, float>>  $recentVectors
     * @return array<string, mixed>
     */
    public function computeFeatureDrift(array $refDist, array $recentVectors): array
    {
        $nRecent = count($recentVectors);
        if ($nRecent < 10 || empty($refDist['means']) || empty($refDist['bin_edges'])) {
            return [
                'sufficient_samples' => false,
                'sample_count' => $nRecent,
                'mean_psi' => 0.0,
                'max_psi' => 0.0,
                'max_z_shift' => 0.0,
                'drifted_features' => [],
                'feature_drift_detected' => false,
            ];
        }

        $means = $refDist['means'];
        $stds = $refDist['stds'];
        $edges = $refDist['bin_edges'];
        $refFreqs = $refDist['bin_freqs'];
        $d = count($means);

        $psiValues = [];
        $driftedFeatures = [];
        $maxZShift = 0.0;

        for ($j = 0; $j < $d; $j++) {
            $vals = [];
            foreach ($recentVectors as $vec) {
                if (isset($vec[$j]) && is_numeric($vec[$j])) {
                    $vals[] = (float) $vec[$j];
                }
            }
            if (count($vals) < 10) {
                continue;
            }
            $curMean = array_sum($vals) / count($vals);
            $zShift = abs($curMean - (float) $means[$j]) / max(0.05, (float) $stds[$j]);
            if ($zShift > $maxZShift) {
                $maxZShift = $zShift;
            }

            $featEdges = $edges[$j] ?? [];
            $numBins = count($featEdges) + 1;
            $curCounts = array_fill(0, $numBins, 0);
            foreach ($vals as $v) {
                $b = $numBins - 1;
                foreach ($featEdges as $k => $e) {
                    if ($v <= $e) {
                        $b = $k;
                        break;
                    }
                }
                $curCounts[$b]++;
            }

            $psi = 0.0;
            $cnt = count($vals);
            for ($b = 0; $b < $numBins; $b++) {
                $pExp = max(0.005, (float) ($refFreqs[$j][$b] ?? (1.0 / $numBins)));
                $pAct = max(0.005, $curCounts[$b] / $cnt);
                $psi += ($pAct - $pExp) * log($pAct / $pExp);
            }
            $psiValues[] = $psi;

            if ($psi >= 0.25 || $zShift >= 1.75) {
                $driftedFeatures[] = [
                    'feature' => self::FEATURE_NAMES[$j] ?? ('f'.$j),
                    'psi' => round($psi, 4),
                    'z_shift' => round($zShift, 4),
                ];
            }
        }

        $meanPsi = $psiValues !== [] ? round(array_sum($psiValues) / count($psiValues), 4) : 0.0;
        $maxPsi = $psiValues !== [] ? round(max($psiValues), 4) : 0.0;
        $maxZShift = round($maxZShift, 4);

        return [
            'sufficient_samples' => true,
            'sample_count' => $nRecent,
            'mean_psi' => $meanPsi,
            'max_psi' => $maxPsi,
            'max_z_shift' => $maxZShift,
            'drifted_features' => $driftedFeatures,
            'feature_drift_detected' => $maxPsi >= 0.25 || $meanPsi >= 0.15 || $maxZShift >= 1.75,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $split
     * @return array<int, float>
     */
    private function classPriors(array $split): array
    {
        $n = max(1, count($split));
        $counts = [0, 0, 0];
        foreach ($split as $r) {
            $counts[(int) $r['y']]++;
        }

        return [
            round($counts[0] / $n, 6),
            round($counts[1] / $n, 6),
            round($counts[2] / $n, 6),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $train
     * @return array<string, mixed>
     */
    private function trainMultinomialLogReg(array $train, float $l2 = 0.03, float $lr = 0.08, int $epochs = 30): array
    {
        $n = count($train);
        $d = count($train[0]['x']);
        $mean = array_fill(0, $d, 0.0);
        $std = array_fill(0, $d, 1.0);

        foreach ($train as $row) {
            for ($j = 0; $j < $d; $j++) {
                $mean[$j] += (float) $row['x'][$j];
            }
        }
        for ($j = 0; $j < $d; $j++) {
            $mean[$j] /= $n;
        }
        $var = array_fill(0, $d, 0.0);
        foreach ($train as $row) {
            for ($j = 0; $j < $d; $j++) {
                $diff = (float) $row['x'][$j] - $mean[$j];
                $var[$j] += $diff * $diff;
            }
        }
        for ($j = 0; $j < $d; $j++) {
            $std[$j] = max(1e-4, sqrt($var[$j] / max(1, $n - 1)));
        }

        $W = [array_fill(0, $d, 0.0), array_fill(0, $d, 0.0), array_fill(0, $d, 0.0)];
        $b = [0.0, 0.0, 0.0];

        for ($ep = 0; $ep < $epochs; $ep++) {
            $stepLr = $lr / (1.0 + 0.05 * $ep);
            $batchGradW = [array_fill(0, $d, 0.0), array_fill(0, $d, 0.0), array_fill(0, $d, 0.0)];
            $batchGradB = [0.0, 0.0, 0.0];
            $cnt = 0;

            foreach ($train as $idx => $row) {
                $xs = [];
                for ($j = 0; $j < $d; $j++) {
                    $xs[$j] = max(-4.0, min(4.0, ((float) $row['x'][$j] - $mean[$j]) / $std[$j]));
                }
                $logits = [0.0, 0.0, 0.0];
                for ($c = 0; $c < 3; $c++) {
                    $z = $b[$c];
                    for ($j = 0; $j < $d; $j++) {
                        $z += $W[$c][$j] * $xs[$j];
                    }
                    $logits[$c] = $z;
                }
                $m = max($logits);
                $exps = [exp($logits[0] - $m), exp($logits[1] - $m), exp($logits[2] - $m)];
                $s = array_sum($exps);
                $p = [$exps[0] / $s, $exps[1] / $s, $exps[2] / $s];

                $y = (int) $row['y'];
                for ($c = 0; $c < 3; $c++) {
                    $err = $p[$c] - ($c === $y ? 1.0 : 0.0);
                    $batchGradB[$c] += $err;
                    for ($j = 0; $j < $d; $j++) {
                        $batchGradW[$c][$j] += $err * $xs[$j];
                    }
                }
                $cnt++;

                if ($cnt >= 128 || $idx === $n - 1) {
                    $inv = 1.0 / max(1, $cnt);
                    for ($c = 0; $c < 3; $c++) {
                        $b[$c] -= $stepLr * ($batchGradB[$c] * $inv);
                        for ($j = 0; $j < $d; $j++) {
                            $W[$c][$j] -= $stepLr * (($batchGradW[$c][$j] * $inv) + ($l2 * $W[$c][$j]));
                            $batchGradW[$c][$j] = 0.0;
                        }
                        $batchGradB[$c] = 0.0;
                    }
                    $cnt = 0;
                }
            }
        }

        return [
            'W' => $W,
            'b' => $b,
            'mean' => array_map(static fn (float $v): float => round($v, 5), $mean),
            'std' => array_map(static fn (float $v): float => round($v, 5), $std),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $train
     * @return array<string, mixed>
     */
    private function trainHistogramGbdt(array $train, int $treesPerClass = 35, float $lr = 0.10, float $l2 = 6.0): array
    {
        $n = count($train);
        $d = count($train[0]['x']);
        $X = array_column($train, 'x');
        $Y = array_map('intval', array_column($train, 'y'));

        $thresholds = [];
        $binned = array_fill(0, $n, []);
        for ($j = 0; $j < $d; $j++) {
            $col = array_column($X, $j);
            sort($col);
            $ths = [];
            for ($q = 1; $q <= 8; $q++) {
                $ths[] = round((float) $col[(int) floor(($q / 9.0) * ($n - 1))], 5);
            }
            $ths = array_values(array_unique($ths));
            $thresholds[$j] = $ths;
            $numTh = count($ths);
            for ($i = 0; $i < $n; $i++) {
                $v = (float) $X[$i][$j];
                $b = $numTh;
                for ($k = 0; $k < $numTh; $k++) {
                    if ($v <= $ths[$k]) {
                        $b = $k;
                        break;
                    }
                }
                $binned[$i][$j] = $b;
            }
        }

        $minChildSamples = max(8, min(25, (int) floor($n * 0.04)));
        $models = [];

        for ($c = 0; $c < 3; $c++) {
            $pos = 0;
            foreach ($Y as $yv) {
                if ($yv === $c) {
                    $pos++;
                }
            }
            $p0 = max(0.02, min(0.98, $pos / max(1, $n)));
            $baseScore = round(log($p0 / (1.0 - $p0)), 5);
            $scores = array_fill(0, $n, $baseScore);
            $stumps = [];

            for ($t = 0; $t < $treesPerClass; $t++) {
                $g = [];
                $h = [];
                $sumG = 0.0;
                $sumH = 0.0;
                for ($i = 0; $i < $n; $i++) {
                    $prob = 1.0 / (1.0 + exp(-max(-15.0, min(15.0, $scores[$i]))));
                    $gi = $prob - ($Y[$i] === $c ? 1.0 : 0.0);
                    $hi = max(1e-4, $prob * (1.0 - $prob));
                    $g[$i] = $gi;
                    $h[$i] = $hi;
                    $sumG += $gi;
                    $sumH += $hi;
                }

                $parentGain = ($sumG * $sumG) / ($sumH + $l2);
                $bestGain = 0.0;
                $bestStump = null;

                $histG = [];
                $histH = [];
                $histCnt = [];
                for ($j = 0; $j < $d; $j++) {
                    $bins = count($thresholds[$j]) + 1;
                    $histG[$j] = array_fill(0, $bins, 0.0);
                    $histH[$j] = array_fill(0, $bins, 0.0);
                    $histCnt[$j] = array_fill(0, $bins, 0);
                }
                for ($i = 0; $i < $n; $i++) {
                    $gi = $g[$i];
                    $hi = $h[$i];
                    $bi = $binned[$i];
                    for ($j = 0; $j < $d; $j++) {
                        $b = $bi[$j];
                        $histG[$j][$b] += $gi;
                        $histH[$j][$b] += $hi;
                        $histCnt[$j][$b]++;
                    }
                }

                for ($j = 0; $j < $d; $j++) {
                    $numTh = count($thresholds[$j]);
                    $gL = 0.0;
                    $hL = 0.0;
                    $cntL = 0;
                    for ($k = 0; $k < $numTh; $k++) {
                        $gL += $histG[$j][$k];
                        $hL += $histH[$j][$k];
                        $cntL += $histCnt[$j][$k];
                        $cntR = $n - $cntL;
                        if ($cntL < $minChildSamples || $cntR < $minChildSamples) {
                            continue;
                        }
                        $gR = $sumG - $gL;
                        $hR = $sumH - $hL;
                        $gain = (($gL * $gL) / ($hL + $l2)) + (($gR * $gR) / ($hR + $l2)) - $parentGain;
                        if ($gain > $bestGain) {
                            $bestGain = $gain;
                            $bestStump = [
                                'f' => $j,
                                'thr' => $thresholds[$j][$k],
                                'wL' => round(max(-2.0, min(2.0, -$gL / ($hL + $l2))), 5),
                                'wR' => round(max(-2.0, min(2.0, -$gR / ($hR + $l2))), 5),
                            ];
                        }
                    }
                }

                if ($bestStump === null || $bestGain <= 0.05) {
                    break;
                }
                $f = $bestStump['f'];
                $thr = $bestStump['thr'];
                $wL = $bestStump['wL'];
                $wR = $bestStump['wR'];
                for ($i = 0; $i < $n; $i++) {
                    $scores[$i] += $lr * ((float) $X[$i][$f] <= $thr ? $wL : $wR);
                }
                $stumps[] = $bestStump;
            }
            $models[$c] = ['base' => $baseScore, 'lr' => $lr, 'stumps' => $stumps];
        }

        return ['classes' => $models];
    }

    /**
     * @param  array<string, mixed>  $model
     * @param  array<int, float>  $x
     * @return array<int, float>
     */
    private function predictLogRegRaw(array $model, array $x): array
    {
        $d = count($x);
        $logits = [0.0, 0.0, 0.0];
        for ($c = 0; $c < 3; $c++) {
            $z = (float) $model['b'][$c];
            for ($j = 0; $j < $d; $j++) {
                $xs = max(-4.0, min(4.0, ($x[$j] - (float) $model['mean'][$j]) / max(1e-4, (float) $model['std'][$j])));
                $z += (float) $model['W'][$c][$j] * $xs;
            }
            $logits[$c] = $z;
        }
        $m = max($logits);
        $e = [exp($logits[0] - $m), exp($logits[1] - $m), exp($logits[2] - $m)];
        $s = max(1e-8, array_sum($e));

        return [$e[0] / $s, $e[1] / $s, $e[2] / $s];
    }

    /**
     * @param  array<string, mixed>  $model
     * @param  array<int, float>  $x
     * @return array<int, float>
     */
    private function predictGbdtRaw(array $model, array $x): array
    {
        $logits = [0.0, 0.0, 0.0];
        for ($c = 0; $c < 3; $c++) {
            $m = $model['classes'][$c];
            $z = (float) $m['base'];
            $lr = (float) $m['lr'];
            foreach ($m['stumps'] as $st) {
                $z += $lr * ($x[(int) $st['f']] <= (float) $st['thr'] ? (float) $st['wL'] : (float) $st['wR']);
            }
            $logits[$c] = $z;
        }
        $mx = max($logits);
        $e = [exp($logits[0] - $mx), exp($logits[1] - $mx), exp($logits[2] - $mx)];
        $s = max(1e-8, array_sum($e));

        return [$e[0] / $s, $e[1] / $s, $e[2] / $s];
    }

    /**
     * @param  array<string, mixed>  $artifact
     * @param  array<int, float>  $x
     * @return array<int, float>
     */
    private function predictRawProbsFromArtifact(array $artifact, array $x): array
    {
        $family = (string) ($artifact['family'] ?? 'gbdt');
        $lrM = $artifact['logreg'] ?? null;
        $gbM = $artifact['gbdt'] ?? null;

        if ($family === 'logreg' && is_array($lrM)) {
            return $this->applyTemp($this->predictLogRegRaw($lrM, $x), (float) ($lrM['temp'] ?? 1.0));
        }
        if ($family === 'hybrid' && is_array($lrM) && is_array($gbM)) {
            $p1 = $this->applyTemp($this->predictLogRegRaw($lrM, $x), (float) ($lrM['temp'] ?? 1.0));
            $p2 = $this->applyTemp($this->predictGbdtRaw($gbM, $x), (float) ($gbM['temp'] ?? 1.0));
            $mix = [0.45 * $p1[0] + 0.55 * $p2[0], 0.45 * $p1[1] + 0.55 * $p2[1], 0.45 * $p1[2] + 0.55 * $p2[2]];

            return $this->applyTemp($mix, (float) ($artifact['hybrid_temp'] ?? 1.0));
        }
        if (is_array($gbM)) {
            return $this->applyTemp($this->predictGbdtRaw($gbM, $x), (float) ($gbM['temp'] ?? 1.0));
        }

        return [0.3333, 0.3333, 0.3334];
    }

    /**
     * @param  array<int, array<string, mixed>>  $val
     */
    private function calibrateTemperature(array $val, callable $probFn): float
    {
        $bestT = 1.0;
        $bestLoss = 1e9;
        foreach ([0.6, 0.8, 1.0, 1.25, 1.5, 2.0, 2.5] as $t) {
            $loss = 0.0;
            foreach ($val as $r) {
                $p = $this->applyTemp($probFn($r['x']), $t);
                $loss -= log(max(1e-6, $p[(int) $r['y']]));
            }
            if ($loss < $bestLoss) {
                $bestLoss = $loss;
                $bestT = $t;
            }
        }

        return $bestT;
    }

    /**
     * @param  array<int, float>  $p
     * @return array<int, float>
     */
    private function applyTemp(array $p, float $temp): array
    {
        $t = max(0.25, $temp);
        $q = [pow(max(1e-6, $p[0]), 1.0 / $t), pow(max(1e-6, $p[1]), 1.0 / $t), pow(max(1e-6, $p[2]), 1.0 / $t)];
        $qs = max(1e-8, array_sum($q));

        return [$q[0] / $qs, $q[1] / $qs, $q[2] / $qs];
    }

    /**
     * @param  array<int, array<string, mixed>>  $split
     * @param  array<int, float>  $priors
     * @return array<string, mixed>
     */
    private function evaluateSplit(array $split, callable $probFn, array $priors, float $gamma): array
    {
        $labels = ['BULLISH', 'BEARISH', 'SIDEWAYS'];
        $multiProbs = [];
        $actual = [];
        $pred = [];
        $bullCalls = [];

        foreach ($split as $r) {
            $p = $probFn($r['x']);
            $multiProbs[] = ['BULLISH' => round($p[0], 4), 'BEARISH' => round($p[1], 4), 'SIDEWAYS' => round($p[2], 4)];
            $actual[] = $labels[(int) $r['y']];

            if ($gamma > 0.0) {
                $adj = [
                    $p[0] / pow(max(0.05, $priors[0]), $gamma),
                    $p[1] / pow(max(0.05, $priors[1]), $gamma),
                    $p[2] / pow(max(0.05, $priors[2]), $gamma),
                ];
                $idx = ($adj[0] >= $adj[1] && $adj[0] >= $adj[2]) ? 0 : (($adj[1] >= $adj[0] && $adj[1] >= $adj[2]) ? 1 : 2);
            } else {
                $idx = ($p[0] >= $p[1] && $p[0] >= $p[2]) ? 0 : (($p[1] >= $p[0] && $p[1] >= $p[2]) ? 1 : 2);
            }
            $pred[] = $labels[$idx];
            if ($p[0] > $p[1] && $p[0] >= 0.35) {
                $bullCalls[] = (float) ($r['fut_ret'] ?? 0.0);
            }
        }

        return [
            'metrics' => $this->statisticsMath->multiclassMetrics($multiProbs, $actual, $pred),
            'gross_bull_edge_pct' => $bullCalls !== [] ? round(array_sum($bullCalls) / count($bullCalls), 4) : null,
            'bull_calls' => count($bullCalls),
        ];
    }

    /**
     * @param  array<int, array<int, float>>  $vectors
     * @return array<string, mixed>
     */
    private function computeFeatureReferenceDistribution(array $vectors): array
    {
        $n = max(1, count($vectors));
        $d = count($vectors[0] ?? []);
        $means = [];
        $stds = [];
        $binEdges = [];
        $binFreqs = [];

        for ($j = 0; $j < $d; $j++) {
            $col = array_map(static fn (array $v): float => (float) ($v[$j] ?? 0.0), $vectors);
            $m = array_sum($col) / $n;
            $var = 0.0;
            foreach ($col as $val) {
                $var += ($val - $m) * ($val - $m);
            }
            $means[$j] = round($m, 5);
            $stds[$j] = round(max(1e-4, sqrt($var / max(1, $n - 1))), 5);

            sort($col);
            $edges = [
                round($col[(int) floor(0.20 * ($n - 1))], 5),
                round($col[(int) floor(0.40 * ($n - 1))], 5),
                round($col[(int) floor(0.60 * ($n - 1))], 5),
                round($col[(int) floor(0.80 * ($n - 1))], 5),
            ];
            $edges = array_values(array_unique($edges));
            $binEdges[$j] = $edges;

            $numBins = count($edges) + 1;
            $counts = array_fill(0, $numBins, 0);
            foreach ($col as $val) {
                $b = $numBins - 1;
                foreach ($edges as $k => $edge) {
                    if ($val <= $edge) {
                        $b = $k;
                        break;
                    }
                }
                $counts[$b]++;
            }
            $binFreqs[$j] = array_map(static fn (int $c): float => round($c / $n, 5), $counts);
        }

        return [
            'sample_count' => count($vectors),
            'means' => $means,
            'stds' => $stds,
            'bin_edges' => $binEdges,
            'bin_freqs' => $binFreqs,
        ];
    }
}
