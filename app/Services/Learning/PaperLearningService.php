<?php

namespace App\Services\Learning;

use App\Models\Instrument;
use App\Models\LearningExperiment;
use App\Models\MarketCandle;
use App\Models\PaperPortfolio;
use App\Models\TradingStrategy;
use App\Models\UserStrategySetting;
use App\Services\MarketData\MarketDataAccessService;
use App\Services\Strategy\StrategySignalEvaluator;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

class PaperLearningService
{
    private const ENTRY = ['rsi_min', 'rsi_entry_max', 'adx_max', 'adx_min', 'rvol_min'];

    public function __construct(private readonly StrategySignalEvaluator $signals) {}

    public static function entryProposal(array $changes): array
    {
        $base = $changes['baseline_parameters'];
        $entry = array_intersect_key($changes['candidate_parameters'], array_flip(self::ENTRY));
        $candidate = array_replace($base, $entry);
        if ($candidate == $base) {
            return $changes; // Keep risk-only proposals in the existing manual workflow.
        }
        $changes['candidate_parameters'] = $candidate;
        $changes['parameter_rationale'] = array_values(array_filter($changes['parameter_rationale'] ?? [],
            fn ($item) => isset($entry[$item['parameter']])));
        $changes['paper_entry_only'] = true;

        return $changes;
    }

    private function eligible(PaperPortfolio $p, TradingStrategy $s, Instrument $i): bool
    {
        if (! config('trading.learning.paper_adaptation') || config('trading.real_trading_enabled')
            || ! config('trading.paper_only') || config('trading.market_data.primary_provider') !== 'upstox'
            || ! $p->is_active || ! $p->is_paper_only || $p->data_mode !== 'LIVE_MARKET_PAPER'
            || ! $p->automation_enabled || $p->automation_paused || $p->emergency_stop_active
            || $s->status !== 'ACTIVE' || $s->is_experimental || ! $i->provider_instrument_id
            || ! $i->is_active || ! $i->is_watchlist
            || ! app(MarketDataAccessService::class)->isAuthorizedOwner($p->user)) {
            return false;
        }
        $setting = UserStrategySetting::where('user_id', $p->user_id)->where('strategy_id', $s->id)->first();

        return $setting ? $setting->is_auto_enabled && ! $setting->custom_parameters : (bool) $s->is_auto_enabled;
    }

    public function reviewPending(): void
    {
        if (! config('trading.learning.paper_adaptation') || config('trading.real_trading_enabled')) {
            return;
        }
        LearningExperiment::whereIn('status', ['PROPOSED', 'INSUFFICIENT_DATA'])->whereNotNull('hypothesis_id')
            ->where('proposed_changes_json->paper_entry_only', true)
            ->eachById(function (LearningExperiment $exp) {
                try {
                    DB::transaction(fn () => $this->review($exp->id));
                } catch (Throwable $error) {
                    report($error);
                }
            });
    }

    private function review(int $id): void
    {
        $exp = LearningExperiment::whereKey($id)->whereIn('status', ['PROPOSED', 'INSUFFICIENT_DATA'])->lockForUpdate()->first();
        if (! $exp) {
            return;
        }
        $changes = $exp->proposed_changes_json;
        $window = $changes['hypothesis_window'] ?? [];
        $stock = Instrument::find($window['instrument_id'] ?? null);
        $portfolio = $exp->portfolio;
        $strategy = $exp->strategy;
        $tf = $changes['paper_timeframe'] ?? null;
        if (! $stock || ! $portfolio || ! $strategy || $exp->user_id !== $portfolio->user_id
            || ! in_array($tf, ['15m', '1d'], true) || empty($window['end_utc'])
            || ! $this->eligible($portfolio, $strategy, $stock)
            || $this->signals->validateAndResolveParameters($strategy) != $changes['baseline_parameters']) {
            return;
        }

        // The validator uses the last 30% for its unseen comparison. Wait for an independent sample.
        $bars = MarketCandle::where('instrument_id', $stock->id)->where('timeframe', $tf)
            ->where('is_demo', false)->where('is_completed', true)->orderBy('candle_time')
            ->get(['source', 'candle_time']);
        $end = Carbon::parse($window['end_utc'])->setTimezone('Asia/Kolkata')->format('Y-m-d H:i:s');
        $waiting = match (true) {
            $bars->count() < 120 => 'Insufficient completed candles ('.$bars->count().'/120).',
            $bars->contains(fn ($bar) => $bar->source !== 'upstox') => 'Mixed sources in validation history.',
            $bars->pluck('candle_time')->unique()->count() !== $bars->count() => 'Duplicate candles.',
            $bars[(int) floor($bars->count() * 0.7)]->candle_time->format('Y-m-d H:i:s') <= $end => 'Holdout overlaps learning history.',
            $bars->last()->candle_time->format('Y-m-d H:i:s') > now('Asia/Kolkata')->format('Y-m-d H:i:s') => 'Future candle blocked.',
            default => null,
        };
        if ($waiting !== null) {
            $exp->update(['validation_results_json' => ['waiting' => $waiting, 'checked_utc' => now()->utc()->toIso8601String()]]);

            return;
        }

        $result = app(ExperimentValidationService::class)->validateExperimentWithWalkForward($exp, $stock, $tf);
        if ($result->status === 'VALIDATED' && $result->passed_unseen_validation) {
            $result->update(['validation_results_json' => array_merge($result->validation_results_json, [
                'paper_scope' => [$portfolio->user_id, $portfolio->id, $strategy->id, $stock->id, $tf],
            ])]);
        }
    }

    public function selection(PaperPortfolio $p, TradingStrategy $s, Instrument $i, string $tf): ?array
    {
        if (! config('trading.learning.paper_adaptation') || $p->data_mode !== 'LIVE_MARKET_PAPER') {
            return null;
        }
        $exp = LearningExperiment::where('user_id', $p->user_id)->where('portfolio_id', $p->id)
            ->where('strategy_id', $s->id)->where('status', 'VALIDATED')->where('passed_unseen_validation', true)
            ->where('proposed_changes_json->paper_entry_only', true)
            ->where(function ($query): void {
                $query->whereNull('rollback_locked_until')
                    ->orWhere('rollback_locked_until', '<=', now());
            })
            ->where('validation_results_json->instrument_id', $i->id)
            ->where('validation_results_json->timeframe', $tf)->latest('id')->first();
        if (! $exp || ! $this->eligible($p, $s, $i)) {
            return null;
        }
        $v = $exp->validation_results_json;
        $model = $exp->candidateModelVersion;
        $min = max(1, (int) config('trading.learning.min_validation_trades', 5));
        if (($v['paper_scope'] ?? null) !== [$p->user_id, $p->id, $s->id, $i->id, $tf]
            || empty($v['passed']) || empty($v['walk_forward']['passed_walk_forward'])
            || min($v['baseline']['total_trades'] ?? 0, $v['candidate']['total_trades'] ?? 0) < $min
            || ! $model?->is_validated || $model->status !== 'VALIDATED' || $model->rolled_back_at !== null || $model->strategy_id !== $s->id) {
            return null;
        }
        $base = $this->signals->validateAndResolveParameters($s);
        $candidate = array_replace($base, array_intersect_key($model->hyperparameters ?? [], array_flip(self::ENTRY)));
        if ($candidate == $base || $candidate != $model->hyperparameters
            || $candidate != ($exp->proposed_changes_json['candidate_parameters'] ?? null)) {
            return null;
        }
        foreach (['baseline' => $base, 'candidate' => $candidate] as $key => $params) {
            ksort($params);
            if (($v[$key.'_parameters_hash'] ?? null) !== hash('sha256', json_encode($params, JSON_THROW_ON_ERROR))) {
                return null;
            }
        }

        return ['version' => 'paper-exp-'.$exp->id, 'parameters' => $candidate];
    }
}
