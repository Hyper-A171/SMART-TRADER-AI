<?php

namespace App\Http\Controllers;

use App\Models\Instrument;
use App\Models\LearningAlert;
use App\Models\LearningExperiment;
use App\Models\ModelVersion;
use App\Models\PaperTrade;
use App\Models\TradeErrorReport;
use App\Models\TradeInvestigation;
use App\Services\Learning\ExperimentValidationService;
use App\Services\Learning\LearningPatternService;
use App\Services\Learning\PostTradeInvestigationService;
use App\Services\MarketData\MarketDataService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;
use Throwable;

class LearningController extends Controller
{
    public function index(LearningPatternService $patternService): View
    {
        $user = Auth::user();

        $alerts = LearningAlert::query()
            ->where('user_id', $user->id)
            ->with(['strategy', 'errorReport', 'experiment'])
            ->latest('id')
            ->limit(30)
            ->get();

        $reports = TradeErrorReport::query()
            ->where(function ($query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orWhereHas('trade.portfolio', fn ($pq) => $pq->where('user_id', $user->id));
            })
            ->with(['trade.instrument', 'strategy'])
            ->latest('investigated_at')
            ->limit(30)
            ->get();

        $experiments = LearningExperiment::query()
            ->when(! $user->isAdmin(), fn ($q) => $q->where('user_id', $user->id))
            ->with(['strategy', 'candidateModelVersion'])
            ->latest('id')
            ->limit(25)
            ->get();

        $modelVersions = ModelVersion::query()
            ->where(function ($query) use ($user): void {
                $query->where('is_promoted', true)
                    ->orWhereIn('id', LearningExperiment::query()
                        ->when(! $user->isAdmin(), fn ($q) => $q->where('user_id', $user->id))
                        ->whereNotNull('candidate_model_version_id')
                        ->select('candidate_model_version_id'));
            })
            ->with('strategy')
            ->latest('id')
            ->limit(20)
            ->get();

        $instruments = Instrument::query()->active()->watchlist()->orderBy('symbol')->get();

        return view('learning.index', [
            'alerts' => $alerts,
            'unreadCount' => LearningAlert::query()->where('user_id', $user->id)->where('is_read', false)->count(),
            'reports' => $reports,
            'experiments' => $experiments,
            'modelVersions' => $modelVersions,
            'instruments' => $instruments,
            'analytics' => $patternService->buildDashboardAnalytics($user),
        ]);
    }

    public function investigatePending(PostTradeInvestigationService $investigationService): RedirectResponse
    {
        $user = Auth::user();

        $pendingTrades = PaperTrade::query()
            ->whereHas('portfolio', fn ($q) => $q->where('user_id', $user->id))
            ->where(function ($query): void {
                $query->whereNotIn('id', TradeErrorReport::query()->select('trade_id'))
                    ->orWhereNotIn('id', TradeInvestigation::query()->where('status', '!=', 'FAILED')->select('trade_id'));
            })
            ->get();

        $investigated = 0;
        $failed = 0;
        foreach ($pendingTrades as $trade) {
            try {
                $investigationService->investigate($trade);
                $investigated++;
            } catch (\Throwable) {
                $failed++;
            }
        }

        return redirect()->route('learning.index')->with(
            'status',
            sprintf('Investigated %d completed trade(s)%s.', $investigated, $failed > 0 ? sprintf(' (%d failed)', $failed) : '')
        );
    }

    public function validateExperiment(
        Request $request,
        LearningExperiment $experiment,
        ExperimentValidationService $validationService,
    ): RedirectResponse {
        Gate::authorize('validate', $experiment);

        $validated = $request->validate([
            'instrument_id' => ['required', 'integer', 'exists:instruments,id'],
            'timeframe' => ['required', 'string', Rule::in(MarketDataService::SUPPORTED_TIMEFRAMES)],
        ]);

        $instrument = Instrument::query()->findOrFail((int) $validated['instrument_id']);

        try {
            $updated = $validationService->validateExperimentWithWalkForward($experiment, $instrument, $validated['timeframe']);
        } catch (InvalidArgumentException $e) {
            Log::warning('Experiment validation HTTP request rejected', [
                'experiment_id' => $experiment->id,
                'instrument_id' => $instrument->id,
                'stock_symbol' => $instrument->symbol,
                'timeframe' => $validated['timeframe'],
                'error' => $e->getMessage(),
            ]);

            return back()->withErrors(['experiment' => $e->getMessage()]);
        } catch (Throwable $e) {
            Log::error('Experiment validation HTTP request failed unexpectedly', [
                'experiment_id' => $experiment->id,
                'instrument_id' => $instrument->id,
                'stock_symbol' => $instrument->symbol,
                'timeframe' => $validated['timeframe'],
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        $outcomeLabel = match ($updated->status) {
            'VALIDATED' => 'PASSED (awaiting manual approval)',
            'INSUFFICIENT_DATA' => 'INSUFFICIENT_DATA (not a strategy failure — collect more data and retry; promotion blocked)',
            default => 'REJECTED (blocked from promotion)',
        };

        return redirect()->route('learning.index')->with(
            'status',
            sprintf('Experiment #%d walk-forward validation %s.', $updated->id, $outcomeLabel)
        );
    }

    public function promoteExperiment(
        LearningExperiment $experiment,
        ExperimentValidationService $validationService,
    ): RedirectResponse {
        Gate::authorize('promote', $experiment);

        try {
            $validationService->promoteExperiment($experiment);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['experiment' => $e->getMessage()]);
        }

        return redirect()->route('learning.index')->with(
            'status',
            sprintf('Experiment #%d promoted after verified unseen validation.', $experiment->id)
        );
    }

    public function markAlertRead(LearningAlert $alert): RedirectResponse
    {
        Gate::authorize('update', $alert);

        $alert->update([
            'is_read' => true,
            'read_at' => Carbon::now(),
        ]);

        return redirect()->route('learning.index');
    }
}
