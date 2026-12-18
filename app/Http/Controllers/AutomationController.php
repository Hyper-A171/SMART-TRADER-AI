<?php

namespace App\Http\Controllers;

use App\Models\AutomationLog;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\MarketData\MarketDataAccessService;
use App\Services\MarketData\MarketDataService;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\AutomationControlService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;

class AutomationController extends Controller
{
    public function status(
        Request $request,
        VirtualPortfolioService $portfolioService,
        AutomationControlService $controlService,
    ): JsonResponse {
        $requestedId = $request->query('portfolio_id') !== null ? (int) $request->query('portfolio_id') : null;
        $portfolio = $portfolioService->resolveForUser(Auth::user(), $requestedId);
        $portfolio = $portfolioService->refreshPortfolioValuation($portfolio);

        return response()->json($controlService->getAgentStatusSnapshot($portfolio));
    }

    public function logs(
        Request $request,
        VirtualPortfolioService $portfolioService,
        ExchangeCalendarService $calendarService,
    ): View {
        $user = Auth::user();
        $requestedId = $request->query('portfolio_id') !== null ? (int) $request->query('portfolio_id') : null;
        $portfolio = $portfolioService->resolveForUser($user, $requestedId);
        $portfolios = $portfolioService->getUserPortfolios($user);

        $query = AutomationLog::query()->with(['instrument', 'strategy', 'order', 'user']);

        $showAll = $user->isAdmin() && $request->query('scope') === 'all';
        if (! $showAll) {
            $query->where('portfolio_id', $portfolio->id);
        }

        if ($request->filled('decision')) {
            $query->where('decision', strtoupper((string) $request->query('decision')));
        }

        if ($request->filled('rejection_code')) {
            $query->where('rejection_code', strtoupper((string) $request->query('rejection_code')));
        }

        if ($request->filled('timeframe')) {
            $query->where('timeframe', (string) $request->query('timeframe'));
        }

        if ($request->filled('execution_mode')) {
            $query->where('execution_mode', strtoupper((string) $request->query('execution_mode')));
        }

        $logs = $query->latest('id')->paginate(30)->withQueryString();
        $clock = ($portfolio->data_mode === 'HISTORICAL_REPLAY' && $portfolio->replay_cursor_at !== null)
            ? Carbon::createFromFormat('Y-m-d H:i:s', $portfolio->replay_cursor_at->format('Y-m-d H:i:s'), $calendarService->timezone())
            : null;
        $session = $calendarService->sessionDetails($clock);

        return view('automation.logs', [
            'portfolio' => $portfolio,
            'portfolios' => $portfolios,
            'logs' => $logs,
            'showAll' => $showAll,
            'session' => $session,
        ]);
    }

    public function start(
        Request $request,
        VirtualPortfolioService $portfolioService,
        AutomationControlService $controlService,
    ): RedirectResponse {
        $requestedId = $request->input('portfolio_id') !== null ? (int) $request->input('portfolio_id') : null;
        $portfolio = $portfolioService->resolveForUser(Auth::user(), $requestedId);

        try {
            $controlService->startAutomation($portfolio);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['automation' => $e->getMessage()]);
        }

        return back()->with('status', 'Autonomous paper-trading agent started for your portfolio.');
    }

    public function pause(
        Request $request,
        VirtualPortfolioService $portfolioService,
        AutomationControlService $controlService,
    ): RedirectResponse {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:200'],
            'portfolio_id' => ['nullable', 'integer'],
        ]);

        $requestedId = isset($validated['portfolio_id']) ? (int) $validated['portfolio_id'] : null;
        $portfolio = $portfolioService->resolveForUser(Auth::user(), $requestedId);
        $controlService->pauseNewEntries($portfolio, $validated['reason'] ?? 'New entries paused manually from Agent Control Center.');

        return back()->with('status', 'New automated BUY entries paused (open positions and SL/Target checks require fresh prices).');
    }

    public function resume(
        Request $request,
        VirtualPortfolioService $portfolioService,
        AutomationControlService $controlService,
    ): RedirectResponse {
        $requestedId = $request->input('portfolio_id') !== null ? (int) $request->input('portfolio_id') : null;
        $portfolio = $portfolioService->resolveForUser(Auth::user(), $requestedId);

        try {
            $controlService->resumeAutomation($portfolio);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['automation' => $e->getMessage()]);
        }

        return back()->with('status', 'Autonomous paper-trading entries resumed.');
    }

    public function emergencyStop(
        Request $request,
        VirtualPortfolioService $portfolioService,
        AutomationControlService $controlService,
    ): RedirectResponse {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        $portfolio = $portfolioService->getOrCreateDefaultPortfolio(Auth::user());
        $controlService->activatePortfolioEmergencyStop(
            $portfolio,
            $validated['reason'] ?? 'Emergency stop triggered from Agent Control Center.'
        );

        return back()->with('status', 'Portfolio EMERGENCY STOP activated. Automated BUY entries cancelled; protective SL/Target checks require fresh prices.');
    }

    public function clearEmergencyStop(
        VirtualPortfolioService $portfolioService,
        AutomationControlService $controlService,
    ): RedirectResponse {
        $portfolio = $portfolioService->getOrCreateDefaultPortfolio(Auth::user());

        try {
            $controlService->clearPortfolioEmergencyStop($portfolio);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['automation' => $e->getMessage()]);
        }

        return back()->with('status', 'Portfolio emergency stop cleared.');
    }

    public function closeAllPositions(
        VirtualPortfolioService $portfolioService,
        AutomationControlService $controlService,
    ): RedirectResponse {
        $portfolio = $portfolioService->getOrCreateDefaultPortfolio(Auth::user());
        $res = $controlService->closeAllOpenPositions($portfolio, 'MANUAL_EXIT');

        return back()->with('status', sprintf(
            'Close-all request processed: %d open paper position(s) closed, %d skipped.',
            $res['closed_positions'],
            $res['skipped_positions']
        ));
    }

    public function scanNow(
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

        $portfolio = $portfolioService->getOrCreateDefaultPortfolio(Auth::user());
        $timeframe = $validated['timeframe'] ?? '15m';

        $stats = $automatedTrading->scanPortfolio(
            portfolio: $portfolio,
            timeframe: $timeframe,
            enforceScheduleGates: true,
        );

        if (($stats['skipped_reason'] ?? null) === 'MARKET_CLOSED') {
            return back()->with('status', sprintf(
                'Scanner (%s) skipped entry loop (%s): %s Next scheduled session: %s.',
                $timeframe,
                $stats['session_status'] ?? 'MARKET_CLOSED',
                $stats['message'] ?? 'Market closed.',
                $stats['next_open_at'] ?? 'Unavailable'
            ));
        }

        return back()->with('status', sprintf(
            'Agent scan (%s): %d evaluated, %d executed, %d rejected/skipped, %d HOLD, %d SL exit(s), %d Target exit(s), %d Intraday square-off(s).',
            $timeframe,
            $stats['evaluated'],
            $stats['executed'],
            $stats['rejected'],
            $stats['hold'],
            $stats['monitor']['stop_loss_exits'],
            $stats['monitor']['target_exits'],
            $stats['square_off']['closed']
        ));
    }

    public function updateSimulationMode(
        Request $request,
        VirtualPortfolioService $portfolioService,
        MarketDataService $marketDataService,
        MarketDataAccessService $accessService,
    ): RedirectResponse {
        $validated = $request->validate([
            'data_mode' => ['required', 'string', Rule::in(['DEMO', 'HISTORICAL_REPLAY', 'LIVE_MARKET_PAPER'])],
            'replay_cursor_at' => ['nullable', 'date'],
            'advance_replay' => ['nullable', 'boolean'],
            'timeframe' => ['nullable', 'string', Rule::in(MarketDataService::SUPPORTED_TIMEFRAMES)],
        ]);

        if ($validated['data_mode'] === 'LIVE_MARKET_PAPER' && ! $accessService->isAuthorizedOwner(Auth::user())) {
            abort(403, $accessService->denialReason());
        }

        $portfolio = $portfolioService->getOrCreateDefaultPortfolio(Auth::user());

        try {
            $portfolio = $portfolioService->switchPortfolioDataMode($portfolio, $validated['data_mode']);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['automation' => $e->getMessage()]);
        }

        if (! empty($validated['replay_cursor_at'])) {
            $portfolio->replay_cursor_at = Carbon::parse((string) $validated['replay_cursor_at'], (string) config('trading.timezone', 'Asia/Kolkata'));
            $portfolio->save();
        }

        if (! empty($validated['advance_replay']) && $portfolio->data_mode === 'HISTORICAL_REPLAY') {
            $marketDataService->advanceReplayClock($portfolio, $validated['timeframe'] ?? '15m');
        }

        return back()->with('status', sprintf(
            'Portfolio data mode set to %s%s.',
            $portfolio->data_mode,
            $portfolio->replay_cursor_at ? ' (Clock: '.$portfolio->replay_cursor_at->format('Y-m-d H:i').' IST)' : ''
        ));
    }

    public function selectPortfolio(
        Request $request,
        VirtualPortfolioService $portfolioService,
        MarketDataAccessService $accessService,
    ): RedirectResponse {
        $validated = $request->validate([
            'portfolio_id' => ['required', 'integer'],
        ]);

        $user = Auth::user();
        $candidate = $user->paperPortfolios()
            ->where('id', (int) $validated['portfolio_id'])
            ->where('is_active', true)
            ->where('is_paper_only', true)
            ->first();

        if ($candidate === null) {
            abort(403, 'You are not authorized to select that portfolio.');
        }

        if (strtoupper((string) $candidate->data_mode) === 'LIVE_MARKET_PAPER' && ! $accessService->isAuthorizedOwner($user)) {
            abort(403, $accessService->denialReason());
        }

        $selected = $portfolioService->selectActivePortfolio($user, $candidate->id);

        return back()->with('status', sprintf(
            'Active paper portfolio switched to #%d (%s | %s).',
            $selected->id,
            $selected->name,
            $selected->data_mode ?: 'DEMO'
        ));
    }

    public function createLiveMarketPaperPortfolio(
        VirtualPortfolioService $portfolioService,
        MarketDataAccessService $accessService,
    ): RedirectResponse {
        $user = Auth::user();
        if (! $accessService->isAuthorizedOwner($user)) {
            abort(403, $accessService->denialReason());
        }

        $livePortfolio = $portfolioService->getOrCreateLiveMarketPaperPortfolio($user);
        if (! $livePortfolio->is_active) {
            $livePortfolio->update(['is_active' => true]);
        }

        $portfolioService->selectActivePortfolio($user, $livePortfolio->id);

        return back()->with('status', sprintf('Switched to isolated LIVE_MARKET_PAPER portfolio #%d (existing portfolios preserved; real-money execution remains disabled).', $livePortfolio->id));
    }

    public function globalEmergencyStop(
        Request $request,
        AutomationControlService $controlService,
    ): RedirectResponse {
        $user = Auth::user();
        if (! $user->isAdmin()) {
            abort(403, 'Only administrators can trigger global emergency stop.');
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        $controlService->activateGlobalEmergencyStop(
            $user,
            $validated['reason'] ?? 'Global emergency stop activated by administrator.'
        );

        return back()->with('status', 'GLOBAL Emergency Stop activated across all portfolios.');
    }

    public function clearGlobalEmergencyStop(AutomationControlService $controlService): RedirectResponse
    {
        $user = Auth::user();
        if (! $user->isAdmin()) {
            abort(403, 'Only administrators can clear global emergency stop.');
        }

        $controlService->clearGlobalEmergencyStop($user);

        return back()->with('status', 'Global Emergency Stop cleared by administrator.');
    }
}
