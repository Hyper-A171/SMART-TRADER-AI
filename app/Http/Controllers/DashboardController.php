<?php

namespace App\Http\Controllers;

use App\Enums\PositionStatus;
use App\Models\AutomationLog;
use App\Models\Instrument;
use App\Models\MarketQuote;
use App\Services\Intelligence\MarketIntelligenceService;
use App\Services\MarketData\MarketDataAccessService;
use App\Services\MarketData\MarketDataHealthService;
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
        MarketDataHealthService $healthService,
        MarketDataAccessService $accessService,
        MarketIntelligenceService $intelligenceService,
    ): View {
        $user = Auth::user();
        $isAuthorizedOwner = $accessService->isAuthorizedOwner($user);
        $requestedPortfolioId = $request->query('portfolio_id') !== null ? (int) $request->query('portfolio_id') : null;
        $portfolio = $portfolioService->resolveForUser($user, $requestedPortfolioId);
        $portfolio = $portfolioService->refreshPortfolioValuation($portfolio);
        $portfolios = $portfolioService->getUserPortfolios($user);
        $summary = $portfolioService->getSummary($portfolio);

        $portfolioMode = strtoupper((string) ($portfolio->data_mode ?: 'DEMO'));
        $instruments = Instrument::query()
            ->active()
            ->watchlist()
            ->orderBy('symbol')
            ->get()
            ->map(function (Instrument $instrument) use ($portfolioService, $user, $portfolio, $portfolioMode): Instrument {
                $resolvedPrice = $portfolioService->resolveMarketPrice($instrument, $user->id, $portfolio);
                $instrument->setAttribute('last_price', $resolvedPrice);
                $instrument->setAttribute('quote_unavailable', $portfolioMode === 'LIVE_MARKET_PAPER' && $resolvedPrice <= 0.0);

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

        $mode = strtoupper((string) ($portfolio->data_mode ?: 'DEMO'));
        $onlyDemo = match (true) {
            ! $isAuthorizedOwner || $mode === 'DEMO' => true,
            $mode === 'LIVE_MARKET_PAPER' => false,
            default => null,
        };
        $chartPayload = $chartInstrument !== null
            ? $marketDataService->buildChartAndIndicatorPayload($chartInstrument, $chartTimeframe, 90, $onlyDemo, $portfolio)
            : null;

        $agentSnapshot = $controlService->getAgentStatusSnapshot($portfolio);
        $marketDataHealth = $healthService->getHealthSnapshot();
        $recentAutomationLogs = AutomationLog::query()
            ->with(['instrument', 'strategy'])
            ->where('portfolio_id', $portfolio->id)
            ->latest('id')
            ->limit(15)
            ->get();

        $latestChartQuote = ($chartInstrument !== null && $isAuthorizedOwner)
            ? MarketQuote::query()->where('instrument_id', $chartInstrument->id)->where('is_demo', false)->latest('received_at')->first()
            : null;

        $intelligence = $chartInstrument !== null
            ? $intelligenceService->analyzeInstrument($chartInstrument, $chartTimeframe, $user, $portfolio, 90)
            : null;

        return view('dashboard', [
            'portfolio' => $portfolio,
            'portfolios' => $portfolios,
            'summary' => $summary,
            'agentSnapshot' => $agentSnapshot,
            'marketDataHealth' => $marketDataHealth,
            'isAuthorizedOwner' => $isAuthorizedOwner,
            'latestChartQuote' => $latestChartQuote,
            'intelligence' => $intelligence,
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
