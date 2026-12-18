<?php

namespace App\Http\Controllers;

use App\Enums\TradingStyle;
use App\Models\BacktestResult;
use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\TradingStrategy;
use App\Models\UserStrategySetting;
use App\Services\Backtesting\BacktestService;
use App\Services\MarketData\MarketDataAccessService;
use App\Services\MarketData\MarketDataService;
use App\Services\Strategy\StrategySignalEvaluator;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\AutomationControlService;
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
                $strategy->setAttribute('user_setting', $setting);
                $strategy->setAttribute(
                    'effective_parameters',
                    ($setting !== null && is_array($setting->custom_parameters) && $setting->custom_parameters !== [])
                        ? $setting->custom_parameters
                        : ($strategy->parameters ?? [])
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
        $selectedBacktest = $selectedBacktestId > 0
            ? BacktestResult::query()->with(['strategy', 'instrument'])->find($selectedBacktestId)
            : null;
        if ($selectedBacktest !== null) {
            Gate::authorize('view', $selectedBacktest);
        } elseif ($selectedBacktestId > 0) {
            abort(404);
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

    public function updateSettings(
        Request $request,
        TradingStrategy $strategy,
        StrategySignalEvaluator $signalEvaluator,
    ): RedirectResponse {
        Gate::authorize('togglePersonalAuto', $strategy);

        $validated = $request->validate([
            'is_auto_enabled' => ['nullable', 'boolean'],
            'allowed_timeframes' => ['nullable', 'array'],
            'allowed_timeframes.*' => ['string', Rule::in(MarketDataService::SUPPORTED_TIMEFRAMES)],
            'allowed_instrument_ids' => ['nullable', 'array'],
            'allowed_instrument_ids.*' => ['integer', 'exists:instruments,id'],
            'preferred_trading_style' => ['nullable', 'string', Rule::in([TradingStyle::Intraday->value, TradingStyle::Swing->value])],
            'scan_scope' => ['nullable', 'string', Rule::in(['WATCHLIST', 'SELECTED'])],
            'custom_parameters' => ['nullable', 'array'],
        ]);

        $user = Auth::user();
        $setting = UserStrategySetting::query()->firstOrNew([
            'user_id' => $user->id,
            'strategy_id' => $strategy->id,
        ]);

        if (array_key_exists('custom_parameters', $validated) && is_array($validated['custom_parameters'])) {
            $filtered = array_filter($validated['custom_parameters'], fn ($v): bool => $v !== null && $v !== '');
            if ($filtered !== []) {
                try {
                    $resolvedParams = $signalEvaluator->validateParametersForCode((string) $strategy->code, $filtered);
                    $setting->custom_parameters = $resolvedParams;
                } catch (InvalidArgumentException $e) {
                    return back()->withErrors(['strategy_settings' => $e->getMessage()]);
                }
            }
        }

        if (array_key_exists('is_auto_enabled', $validated)) {
            $setting->is_auto_enabled = (bool) $validated['is_auto_enabled'];
        }

        $setting->allowed_timeframes = $validated['allowed_timeframes'] ?? null;
        $scope = $validated['scan_scope'] ?? 'WATCHLIST';
        $setting->scan_scope = $scope;
        $setting->allowed_instrument_ids = $scope === 'SELECTED'
            ? array_values(array_map('intval', $validated['allowed_instrument_ids'] ?? []))
            : null;
        $setting->preferred_trading_style = $validated['preferred_trading_style'] ?? null;
        $setting->save();

        return redirect()->route('strategies.index')->with(
            'status',
            sprintf('Updated per-user automation settings for %s.', $strategy->code)
        );
    }

    public function runBacktest(
        Request $request,
        BacktestService $backtestService,
        VirtualPortfolioService $portfolioService,
        MarketDataAccessService $accessService,
    ): RedirectResponse {
        $validated = $request->validate([
            'strategy_id' => ['required', 'integer', 'exists:trading_strategies,id'],
            'instrument_id' => ['required', 'integer', 'exists:instruments,id'],
            'timeframe' => ['required', 'string', Rule::in(MarketDataService::SUPPORTED_TIMEFRAMES)],
            'out_of_sample_only' => ['nullable', 'boolean'],
        ]);

        $user = Auth::user();
        $portfolio = $portfolioService->getOrCreateDefaultPortfolio($user);
        $strategy = TradingStrategy::query()->findOrFail((int) $validated['strategy_id']);
        $instrument = Instrument::query()->findOrFail((int) $validated['instrument_id']);

        $isOwner = $accessService->isAuthorizedOwner($user);
        $mode = strtoupper((string) ($portfolio->data_mode ?: 'DEMO'));

        if (! $isOwner) {
            if ($mode === 'LIVE_MARKET_PAPER') {
                abort(403, $accessService->denialReason());
            }
            if (! $instrument->is_demo_data && MarketCandle::query()->where('instrument_id', $instrument->id)->where('is_demo', false)->exists()) {
                abort(403, $accessService->denialReason());
            }
        }

        $onlyDemo = ! $isOwner
            ? true
            : ($mode === 'LIVE_MARKET_PAPER' ? false : (bool) $instrument->is_demo_data);

        try {
            $result = $backtestService->run(
                strategy: $strategy,
                instrument: $instrument,
                timeframe: $validated['timeframe'],
                outOfSampleOnly: (bool) ($validated['out_of_sample_only'] ?? false),
                userId: $user->id,
                onlyDemo: $onlyDemo,
                dataMode: $portfolio->data_mode ?: 'DEMO',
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
        AutomationControlService $controlService,
    ): RedirectResponse {
        if (! $controlService->isEnvironmentRunnerEnabled()) {
            abort(403, $controlService->environmentRunnerBlockedReason());
        }

        $validated = $request->validate([
            'timeframe' => ['nullable', 'string', Rule::in(MarketDataService::SUPPORTED_TIMEFRAMES)],
        ]);

        $user = Auth::user();
        $timeframe = $validated['timeframe'] ?? '15m';
        $portfolio = $portfolioService->getOrCreateDefaultPortfolio($user);

        // Enforce emergency stop / pause / market session / data freshness consistently with autonomous scanner.
        $stats = $automatedTrading->scanPortfolio($portfolio, $timeframe, enforceScheduleGates: true);

        if (($stats['skipped_reason'] ?? null) === 'MARKET_CLOSED') {
            return redirect()->route('strategies.index')->with('status', sprintf(
                'Automation scan (%s) skipped entry loop (%s): %s Next scheduled session: %s.',
                $timeframe,
                $stats['session_status'] ?? 'MARKET_CLOSED',
                $stats['message'] ?? 'Market closed.',
                $stats['next_open_at'] ?? 'Unavailable'
            ));
        }

        return redirect()->route('strategies.index')->with('status', sprintf(
            'Automation scan (%s) complete: %d evaluated, %d auto-order(s) executed, %d rejected/skipped, %d SL exit(s), %d Target exit(s), %d Limit fill(s), %d Square-off(s).',
            $timeframe,
            $stats['evaluated'],
            $stats['executed'],
            $stats['rejected'],
            $stats['monitor']['stop_loss_exits'],
            $stats['monitor']['target_exits'],
            $stats['monitor']['limit_fills'],
            $stats['square_off']['closed']
        ));
    }
}
