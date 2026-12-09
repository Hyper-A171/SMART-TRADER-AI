<?php

namespace App\Http\Controllers;

use App\Models\BacktestResult;
use App\Models\Instrument;
use App\Models\TradingStrategy;
use App\Models\UserStrategySetting;
use App\Services\Backtesting\BacktestService;
use App\Services\MarketData\MarketDataService;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\VirtualPortfolioService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;

class StrategyBacktestController extends Controller
{
    public function index(Request $request, VirtualPortfolioService $portfolioService): View
    {
        $user = Auth::user();
        $portfolio = $portfolioService->getOrCreateDefaultPortfolio($user);

        $userSettings = UserStrategySetting::query()
            ->where('user_id', $user->id)
            ->get()
            ->keyBy('strategy_id');

        $strategies = TradingStrategy::query()
            ->withCount(['trades as portfolio_trades_count' => fn ($q) => $q->where('portfolio_id', $portfolio->id)])
            ->withSum(['trades as portfolio_net_pnl' => fn ($q) => $q->where('portfolio_id', $portfolio->id)], 'net_pnl')
            ->orderBy('id')
            ->get()
            ->map(function (TradingStrategy $strategy) use ($userSettings): TradingStrategy {
                $setting = $userSettings->get($strategy->id);
                $strategy->setAttribute(
                    'user_auto_enabled',
                    $setting !== null ? (bool) $setting->is_auto_enabled : (bool) $strategy->is_auto_enabled
                );

                return $strategy;
            });

        $instruments = Instrument::query()->active()->watchlist()->orderBy('symbol')->get();

        $backtests = BacktestResult::query()
            ->where('user_id', $user->id)
            ->with(['strategy', 'instrument'])
            ->latest('id')
            ->limit(25)
            ->get();

        $selectedBacktestId = (int) $request->query('backtest_id', (string) ($backtests->first()?->id ?? 0));
        $selectedBacktest = $backtests->firstWhere('id', $selectedBacktestId);
        if ($selectedBacktest === null && $selectedBacktestId > 0) {
            abort(403);
        }
        $selectedBacktest ??= $backtests->first();

        return view('strategies.index', [
            'portfolio' => $portfolio,
            'strategies' => $strategies,
            'instruments' => $instruments,
            'backtests' => $backtests,
            'selectedBacktest' => $selectedBacktest,
        ]);
    }

    public function toggleAuto(TradingStrategy $strategy): RedirectResponse
    {
        if ($strategy->is_experimental || $strategy->status !== 'ACTIVE') {
            return back()->withErrors([
                'strategy' => sprintf(
                    'Strategy "%s" is %s/experimental and cannot be auto-enabled without out-of-sample validation.',
                    $strategy->name,
                    $strategy->status
                ),
            ]);
        }

        Gate::authorize('togglePersonalAuto', $strategy);

        $user = Auth::user();
        $setting = UserStrategySetting::query()->firstOrNew([
            'user_id' => $user->id,
            'strategy_id' => $strategy->id,
        ]);

        $currentState = $setting->exists ? (bool) $setting->is_auto_enabled : (bool) $strategy->is_auto_enabled;
        $setting->is_auto_enabled = ! $currentState;
        $setting->save();

        return redirect()->route('strategies.index')->with(
            'status',
            sprintf(
                'Personal automated paper trading for %s is now %s.',
                $strategy->code,
                $setting->is_auto_enabled ? 'ENABLED' : 'DISABLED'
            )
        );
    }

    public function runBacktest(Request $request, BacktestService $backtestService): RedirectResponse
    {
        $validated = $request->validate([
            'strategy_id' => ['required', 'integer', 'exists:trading_strategies,id'],
            'instrument_id' => ['required', 'integer', 'exists:instruments,id'],
            'timeframe' => ['required', 'string', Rule::in(MarketDataService::SUPPORTED_TIMEFRAMES)],
            'out_of_sample_only' => ['nullable', 'boolean'],
        ]);

        $strategy = TradingStrategy::query()->findOrFail((int) $validated['strategy_id']);
        $instrument = Instrument::query()->findOrFail((int) $validated['instrument_id']);

        try {
            $result = $backtestService->run(
                strategy: $strategy,
                instrument: $instrument,
                timeframe: $validated['timeframe'],
                outOfSampleOnly: (bool) ($validated['out_of_sample_only'] ?? false),
                userId: Auth::id(),
            );
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['backtest' => $e->getMessage()]);
        }

        return redirect()->route('strategies.index', ['backtest_id' => $result->id])
            ->with('status', sprintf(
                'Backtest #%d complete (%s on %s %s): Final ₹%.2f | Trades %d | Win Rate %.1f%%',
                $result->id,
                $strategy->code,
                $instrument->symbol,
                $validated['timeframe'],
                (float) $result->final_capital,
                $result->total_trades,
                (float) $result->win_rate
            ));
    }

    public function runAutomation(
        Request $request,
        VirtualPortfolioService $portfolioService,
        AutomatedTradingService $automatedTrading,
    ): RedirectResponse {
        $validated = $request->validate([
            'timeframe' => ['nullable', 'string', Rule::in(MarketDataService::SUPPORTED_TIMEFRAMES)],
        ]);

        $user = Auth::user();
        $timeframe = $validated['timeframe'] ?? '15m';
        $portfolio = $portfolioService->getOrCreateDefaultPortfolio($user);
        $monitorStats = $automatedTrading->monitorOpenPositionsAndLimitOrders($portfolio);

        $userSettings = UserStrategySetting::query()
            ->where('user_id', $user->id)
            ->get()
            ->keyBy('strategy_id');

        $strategies = TradingStrategy::query()
            ->where('status', 'ACTIVE')
            ->where('is_experimental', false)
            ->get()
            ->filter(function (TradingStrategy $strategy) use ($userSettings): bool {
                $setting = $userSettings->get($strategy->id);

                return $setting !== null ? (bool) $setting->is_auto_enabled : (bool) $strategy->is_auto_enabled;
            });

        $instruments = Instrument::query()->active()->watchlist()->get();
        $executed = 0;

        foreach ($strategies as $strategy) {
            foreach ($instruments as $instrument) {
                $res = $automatedTrading->evaluateAndExecute($portfolio->fresh(), $strategy, $instrument, $timeframe);
                if ($res['status'] === 'EXECUTED') {
                    $executed++;
                }
            }
        }

        return redirect()->route('strategies.index')->with('status', sprintf(
            'Automation scan (%s) complete: %d auto-order(s) executed, %d SL exit(s), %d Target exit(s), %d Limit fill(s).',
            $timeframe,
            $executed,
            $monitorStats['stop_loss_exits'],
            $monitorStats['target_exits'],
            $monitorStats['limit_fills']
        ));
    }
}
