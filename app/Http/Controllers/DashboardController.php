<?php

namespace App\Http\Controllers;

use App\Enums\PositionStatus;
use App\Models\AutomationLog;
use App\Models\Instrument;
use App\Services\MarketData\MarketDataService;
use App\Services\Trading\AutomationControlService;
use App\Services\Trading\VirtualPortfolioService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(
        Request $request,
        VirtualPortfolioService $portfolioService,
        MarketDataService $marketDataService,
        AutomationControlService $controlService,
    ): View {
        $user = Auth::user();
        $portfolio = $portfolioService->getOrCreateDefaultPortfolio($user);
        $portfolio = $portfolioService->refreshPortfolioValuation($portfolio);
        $summary = $portfolioService->getSummary($portfolio);

        $instruments = Instrument::query()
            ->active()
            ->watchlist()
            ->orderBy('symbol')
            ->get()
            ->map(function (Instrument $instrument) use ($portfolioService, $user): Instrument {
                $instrument->setAttribute('last_price', $portfolioService->resolveMarketPrice($instrument, $user->id));

                return $instrument;
            });

        $openPositions = $portfolio->positions()
            ->with('instrument')
            ->where('status', PositionStatus::Open->value)
            ->orderByDesc('opened_at')
            ->get();

        $recentOrders = $portfolio->orders()
            ->with('instrument')
            ->latest('id')
            ->limit(25)
            ->get();

        $completedTrades = $portfolio->trades()
            ->with('instrument')
            ->latest('exited_at')
            ->limit(25)
            ->get();

        $decisionLogs = $portfolio->decisionLogs()
            ->with('instrument')
            ->latest('id')
            ->limit(25)
            ->get();

        $chartInstrumentId = (int) $request->query('chart_instrument', (string) ($instruments->first()?->id ?? 0));
        $chartInstrument = $instruments->firstWhere('id', $chartInstrumentId) ?? $instruments->first();
        $chartTimeframe = in_array((string) $request->query('timeframe', '1d'), MarketDataService::SUPPORTED_TIMEFRAMES, true)
            ? (string) $request->query('timeframe', '1d')
            : '1d';

        $chartPayload = $chartInstrument !== null
            ? $marketDataService->buildChartAndIndicatorPayload($chartInstrument, $chartTimeframe, 90)
            : null;

        $agentSnapshot = $controlService->getAgentStatusSnapshot($portfolio);
        $recentAutomationLogs = AutomationLog::query()
            ->with(['instrument', 'strategy'])
            ->where('portfolio_id', $portfolio->id)
            ->latest('id')
            ->limit(15)
            ->get();

        return view('dashboard', [
            'portfolio' => $portfolio,
            'summary' => $summary,
            'agentSnapshot' => $agentSnapshot,
            'recentAutomationLogs' => $recentAutomationLogs,
            'instruments' => $instruments,
            'openPositions' => $openPositions,
            'recentOrders' => $recentOrders,
            'completedTrades' => $completedTrades,
            'decisionLogs' => $decisionLogs,
            'chartInstrument' => $chartInstrument,
            'chartTimeframe' => $chartTimeframe,
            'chartPayload' => $chartPayload,
        ]);
    }
}
