<?php

namespace App\Http\Controllers;

use App\Enums\PositionStatus;
use App\Models\AutomationLog;
use App\Models\Instrument;
use App\Models\LearningAlert;
use App\Models\MarketQuote;
use App\Models\TelegramUserLink;
use App\Services\Intelligence\MarketIntelligenceService;
use App\Services\Learning\LearningPatternService;
use App\Services\Learning\MarketPredictionService;
use App\Services\MarketData\MarketDataAccessService;
use App\Services\MarketData\MarketDataHealthService;
use App\Services\MarketData\MarketDataService;
use App\Services\Trading\AutomationControlService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Throwable;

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
        LearningPatternService $learningPatternService,
        MarketPredictionService $predictionService,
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

        // Real DB-backed Self-Learning & Predictive telemetry (zero fabricated values).
        $learningSummary = $learningPatternService->buildDashboardAnalytics($user);
        $predictiveForecasts = [];
        if ($chartInstrument !== null && ($isAuthorizedOwner || $mode === 'DEMO')) {
            try {
                $predictiveForecasts = $predictionService->generateMultiHorizonForecast($chartInstrument, $portfolio);
            } catch (Throwable) {
                $predictiveForecasts = [];
            }
        }

        // Real Portfolio Equity & Trade P&L series directly from stored completed trades.
        $equityTrades = $portfolio->trades()
            ->orderBy('exited_at')
            ->get(['id', 'exited_at', 'net_pnl', 'total_charges']);
        $runningEquity = (float) ($portfolio->starting_capital ?? config('trading.initial_capital', 1000.0));
        $portfolioEquitySeries = [];
        foreach ($equityTrades as $tr) {
            $runningEquity = round($runningEquity + (float) $tr->net_pnl, 2);
            $portfolioEquitySeries[] = [
                'date' => $tr->exited_at?->timezone('Asia/Kolkata')->format('d M H:i') ?? '#'.$tr->id,
                'equity' => $runningEquity,
                'pnl' => round((float) $tr->net_pnl, 2),
                'charges' => round((float) $tr->total_charges, 2),
            ];
        }

        // Chronological AI Decision & Predictive Event Timeline.
        $timelineItems = collect();
        foreach ($recentAutomationLogs->take(8) as $aLog) {
            $timelineItems->push([
                'timestamp' => $aLog->created_at?->copy()->utc()?->getTimestamp() ?? 0,
                'ist_time' => $aLog->created_at?->timezone('Asia/Kolkata')->format('d M H:i:s') ?? '—',
                'type' => (string) $aLog->decision,
                'symbol' => $aLog->instrument?->symbol ?? 'PORTFOLIO',
                'mode' => (string) ($aLog->execution_mode ?: $mode),
                'confidence' => isset($aLog->indicators_json['calibrated_confidence']) ? round((float) $aLog->indicators_json['calibrated_confidence'] * 100.0, 1).'%' : null,
                'reason' => (string) ($aLog->reason ?: ($aLog->rejection_code ?? 'Evaluated')),
            ]);
        }

        $recentPredictions = $learningSummary['advanced_engine']['recent_predictions'] ?? collect();
        foreach ($recentPredictions->take(5) as $pred) {
            $timelineItems->push([
                'timestamp' => $pred->predicted_at?->copy()->utc()?->getTimestamp() ?? 0,
                'ist_time' => $pred->predicted_at?->timezone('Asia/Kolkata')->format('d M H:i:s') ?? '—',
                'type' => 'PREDICTION',
                'symbol' => $pred->instrument?->symbol ?? 'NSE',
                'mode' => (string) $pred->data_mode,
                'confidence' => number_format((float) $pred->calibrated_confidence * 100.0, 1).'%',
                'reason' => sprintf(
                    '%s %s (%s) | P(Bull %.0f%% / Bear %.0f%%) | EV ₹%.2f | %s',
                    $pred->direction_label,
                    $pred->horizon_code,
                    $pred->is_shadow_mode ? 'SHADOW' : 'LIVE',
                    (float) $pred->prob_bullish * 100.0,
                    (float) $pred->prob_bearish * 100.0,
                    (float) $pred->expected_value_amount,
                    $pred->actual_outcome ?? $pred->status
                ),
            ]);
        }

        $recentAlerts = LearningAlert::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(4)
            ->get();
        foreach ($recentAlerts as $alert) {
            $timelineItems->push([
                'timestamp' => $alert->created_at?->copy()->utc()?->getTimestamp() ?? 0,
                'ist_time' => $alert->created_at?->timezone('Asia/Kolkata')->format('d M H:i:s') ?? '—',
                'type' => 'ALERT',
                'symbol' => (string) $alert->alert_type,
                'mode' => $mode,
                'confidence' => $alert->severity,
                'reason' => (string) $alert->title,
            ]);
        }

        $aiTimeline = $timelineItems->sortByDesc('timestamp')->take(12)->values();

        // System Health Matrix strictly derived from real runtime telemetry.
        $systemHealthMatrix = $this->buildSystemHealthMatrix($user, $agentSnapshot, $marketDataHealth, $learningSummary);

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
            'learningSummary' => $learningSummary,
            'predictiveForecasts' => $predictiveForecasts,
            'portfolioEquitySeries' => $portfolioEquitySeries,
            'aiTimeline' => $aiTimeline,
            'systemHealthMatrix' => $systemHealthMatrix,
        ]);
    }

    /**
     * Build evidence-backed status array across all core platform subsystems.
     *
     * @param  array<string, mixed>  $agentSnapshot
     * @param  array<string, mixed>  $marketDataHealth
     * @param  array<string, mixed>  $learningSummary
     * @return array<int, array{name: string, status: string, detail: string}>
     */
    private function buildSystemHealthMatrix(
        $user,
        array $agentSnapshot,
        array $marketDataHealth,
        array $learningSummary,
    ): array {
        $dbConnected = false;
        $dbDriver = (string) config('database.default', 'unknown');
        try {
            DB::connection()->getPdo();
            $dbConnected = true;
        } catch (Throwable) {
            $dbConnected = false;
        }

        $telegramVerified = false;
        $telegramEnabled = (bool) config('telegram.enabled', false);
        try {
            if (Schema::hasTable('telegram_user_links')) {
                $telegramVerified = TelegramUserLink::query()
                    ->where('user_id', $user->id)
                    ->whereNotNull('verified_at')
                    ->exists();
            }
        } catch (Throwable) {
            $telegramVerified = false;
        }

        $adv = $learningSummary['advanced_engine'] ?? [];
        $pred = $adv['prediction_metrics'] ?? [];
        $monItems = collect($agentSnapshot['position_monitoring'] ?? []);
        $staleOrUnavailMon = $monItems->filter(fn ($row): bool => in_array((string) ($row['status'] ?? ''), ['STALE', 'UNAVAILABLE'], true))->count();

        return [
            [
                'name' => 'Upstox API & Market Data',
                'status' => ($marketDataHealth['is_usable'] ?? false) ? (($marketDataHealth['feed_mode'] ?? '') === 'DELAYED' ? 'DELAYED' : 'HEALTHY') : (string) ($marketDataHealth['connection_status'] ?? 'NOT_CONNECTED'),
                'detail' => $marketDataHealth['last_synced_at']
                    ? 'Last sync '.Carbon::parse($marketDataHealth['last_synced_at'])->timezone('Asia/Kolkata')->format('d M H:i').' IST'
                    : 'No sync recorded yet',
            ],
            [
                'name' => 'Position Monitoring',
                'status' => $monItems->isEmpty() ? 'STANDBY' : ($staleOrUnavailMon > 0 ? 'WARNING' : 'HEALTHY'),
                'detail' => $monItems->isEmpty() ? 'No open monitored positions' : sprintf('%d monitored (%d stale/unavail)', $monItems->count(), $staleOrUnavailMon),
            ],
            [
                'name' => 'Trading Automation',
                'status' => (string) ($agentSnapshot['agent_status'] ?? 'OFF'),
                'detail' => sprintf('%d evals today | Runner: %s', (int) ($agentSnapshot['metrics']['evaluated_count'] ?? 0), ($agentSnapshot['automation_enabled'] ?? false) ? 'ON' : 'OFF'),
            ],
            [
                'name' => 'Scheduler & Queue Workers',
                'status' => (($agentSnapshot['scheduler_status'] ?? '') === 'OK' && ($agentSnapshot['worker_status'] ?? '') === 'READY') ? 'HEALTHY' : 'ACTION_REQUIRED',
                'detail' => sprintf('Sched: %s | Worker: %s | Failed: %d', (string) ($agentSnapshot['scheduler_status'] ?? '—'), (string) ($agentSnapshot['worker_status'] ?? '—'), (int) ($agentSnapshot['queue_failed_jobs'] ?? 0)),
            ],
            [
                'name' => 'Self-Learning Engine',
                'status' => ($adv['paper_adaptation_enabled'] ?? false) ? 'ACTIVE' : 'PAUSED',
                'detail' => sprintf('%d investigated | %d memories | Next: %s', (int) ($learningSummary['total_investigated'] ?? 0), (int) ($adv['total_memories'] ?? 0), (string) ($adv['next_review_ist'] ?? '16:15 IST')),
            ],
            [
                'name' => 'Predictive Intelligence',
                'status' => ($adv['predictive_enabled'] ?? true) ? (($adv['predictive_shadow_mode'] ?? true) ? 'SHADOW_MODE' : 'ACTIVE') : 'OFF',
                'detail' => sprintf('%d logged (%d resolved)', (int) ($pred['total_predictions'] ?? 0), (int) ($pred['resolved_count'] ?? 0)),
            ],
            [
                'name' => 'Telegram Notifications',
                'status' => $telegramEnabled ? ($telegramVerified ? 'LINKED' : 'UNLINKED') : 'STANDBY',
                'detail' => $telegramEnabled ? ($telegramVerified ? 'Verified user link active' : 'Bot enabled; user not linked') : 'Bot integration off',
            ],
            [
                'name' => 'Database Connectivity',
                'status' => $dbConnected ? 'HEALTHY' : 'ERROR',
                'detail' => sprintf('Driver: %s', strtoupper($dbDriver)),
            ],
        ];
    }
}
