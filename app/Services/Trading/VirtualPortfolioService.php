<?php

namespace App\Services\Trading;

use App\Enums\PositionStatus;
use App\Models\Instrument;
use App\Models\PaperPortfolio;
use App\Models\PaperPosition;
use App\Models\User;
use App\Models\UserDemoQuote;
use App\Services\Math\PerformanceMathService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class VirtualPortfolioService
{
    public function __construct(
        private readonly PerformanceMathService $performanceMath,
    ) {}

    /**
     * Get the user's active paper portfolio or create the default ₹1,000 NSE virtual portfolio.
     */
    public function getOrCreateDefaultPortfolio(User $user): PaperPortfolio
    {
        return DB::transaction(function () use ($user): PaperPortfolio {
            $portfolio = PaperPortfolio::query()
                ->where('user_id', $user->id)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if ($portfolio !== null) {
                $this->resetDailyLossTrackingIfNewDay($portfolio);

                return $portfolio;
            }

            $initialCapital = (float) config('trading.initial_capital', 1000.00);
            $todayIst = Carbon::now(config('trading.timezone', 'Asia/Kolkata'))->toDateString();

            return PaperPortfolio::query()->create([
                'user_id' => $user->id,
                'name' => 'Primary NSE Paper Portfolio',
                'currency' => (string) config('trading.currency', 'INR'),
                'starting_capital' => $initialCapital,
                'virtual_balance' => $initialCapital,
                'available_cash' => $initialCapital,
                'reserved_cash' => 0.0000,
                'invested_capital' => 0.0000,
                'realised_pnl' => 0.0000,
                'unrealised_pnl' => 0.0000,
                'total_charges' => 0.0000,
                'daily_start_equity' => $initialCapital,
                'daily_realised_pnl' => 0.0000,
                'daily_loss_date' => $todayIst,
                'risk_per_trade_pct' => (float) config('trading.risk_per_trade_pct', 1.00),
                'max_daily_loss_pct' => (float) config('trading.max_daily_loss_pct', 3.00),
                'is_paper_only' => true,
                'is_active' => true,
            ]);
        });
    }

    /**
     * Reset daily P&L tracking when the IST trading date rolls over.
     */
    public function resetDailyLossTrackingIfNewDay(PaperPortfolio $portfolio): void
    {
        $todayIst = Carbon::now(config('trading.timezone', 'Asia/Kolkata'))->toDateString();
        $currentDate = $portfolio->daily_loss_date?->toDateString();

        if ($currentDate === $todayIst) {
            return;
        }

        $portfolio->daily_start_equity = $portfolio->totalPortfolioValue();
        $portfolio->daily_realised_pnl = 0.0000;
        $portfolio->daily_loss_date = $todayIst;
        $portfolio->save();
    }

    /**
     * Refresh open position prices from instruments and synchronize portfolio valuation totals.
     */
    public function refreshPortfolioValuation(PaperPortfolio $portfolio): PaperPortfolio
    {
        return DB::transaction(function () use ($portfolio): PaperPortfolio {
            $locked = PaperPortfolio::query()
                ->whereKey($portfolio->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->resetDailyLossTrackingIfNewDay($locked);

            $openPositions = PaperPosition::query()
                ->with('instrument')
                ->where('portfolio_id', $locked->id)
                ->where('status', PositionStatus::Open->value)
                ->lockForUpdate()
                ->get();

            $investedCapital = 0.0;
            $unrealisedPnl = 0.0;

            foreach ($openPositions as $position) {
                $marketPrice = $position->instrument !== null
                    ? $this->resolveMarketPrice($position->instrument, $locked->user_id)
                    : (float) $position->current_price;
                $positionUnrealised = $position->calculateUnrealisedPnl($marketPrice);

                $position->current_price = $marketPrice;
                $position->unrealised_pnl = $positionUnrealised;
                $position->save();

                $investedCapital += (float) $position->invested_value;
                $unrealisedPnl += $positionUnrealised;
            }

            $locked->invested_capital = round($investedCapital, 4);
            $locked->unrealised_pnl = round($unrealisedPnl, 4);
            $locked->virtual_balance = round(
                (float) $locked->available_cash
                + (float) $locked->reserved_cash
                + $investedCapital,
                4
            );
            $locked->save();

            return $locked->fresh();
        });
    }

    /**
     * Build dashboard summary metrics for the virtual portfolio.
     *
     * @return array<string, float|int|string|bool>
     */
    public function getSummary(PaperPortfolio $portfolio): array
    {
        $trades = $portfolio->trades()->orderBy('exited_at')->get();
        $totalTrades = $trades->count();
        $winningTrades = $trades->filter(fn ($trade): bool => (float) $trade->net_pnl > 0);
        $losingTrades = $trades->filter(fn ($trade): bool => (float) $trade->net_pnl < 0);

        $winRate = $totalTrades > 0
            ? round(($winningTrades->count() / $totalTrades) * 100.0, 2)
            : 0.0;

        $grossWins = (float) $winningTrades->sum('net_pnl');
        $grossLosses = abs((float) $losingTrades->sum('net_pnl'));
        $profitFactor = $grossLosses > 0.0
            ? round($grossWins / $grossLosses, 2)
            : ($grossWins > 0.0 ? 99.99 : 0.0);

        $maxDrawdownPct = $this->calculateMaxDrawdownPct(
            (float) $portfolio->starting_capital,
            $trades->pluck('net_pnl')->map(fn ($v): float => (float) $v)->all()
        );

        $dailyPnl = $portfolio->dailyPnl();
        $maxDailyLossAmount = $portfolio->maxDailyLossAmount();
        $dailyLossUsedPct = $maxDailyLossAmount > 0 && $dailyPnl < 0
            ? min(100.0, round((abs($dailyPnl) / $maxDailyLossAmount) * 100.0, 2))
            : 0.0;

        return [
            'currency' => $portfolio->currency,
            'starting_capital' => round((float) $portfolio->starting_capital, 2),
            'virtual_balance' => round((float) $portfolio->virtual_balance, 2),
            'available_cash' => round((float) $portfolio->available_cash, 2),
            'reserved_cash' => round((float) $portfolio->reserved_cash, 2),
            'invested_capital' => round((float) $portfolio->invested_capital, 2),
            'total_portfolio_value' => round($portfolio->totalPortfolioValue(), 2),
            'realised_pnl' => round((float) $portfolio->realised_pnl, 2),
            'unrealised_pnl' => round((float) $portfolio->unrealised_pnl, 2),
            'daily_pnl' => round($dailyPnl, 2),
            'total_charges' => round((float) $portfolio->total_charges, 2),
            'max_risk_per_trade' => round($portfolio->maxRiskPerTradeAmount(), 2),
            'max_daily_loss' => round($maxDailyLossAmount, 2),
            'daily_loss_used_pct' => $dailyLossUsedPct,
            'daily_loss_halted' => $dailyPnl <= -$maxDailyLossAmount,
            'open_positions_count' => $portfolio->openPositions()->count(),
            'total_trades' => $totalTrades,
            'win_rate' => $winRate,
            'profit_factor' => $profitFactor,
            'max_drawdown_pct' => $maxDrawdownPct,
            'is_paper_only' => (bool) $portfolio->is_paper_only,
        ];
    }

    /**
     * Compute maximum percentage drawdown across closed trade equity curve.
     *
     * @param  array<int, float>  $netPnls
     */
    private function calculateMaxDrawdownPct(float $startingCapital, array $netPnls): float
    {
        if ($startingCapital <= 0 || $netPnls === []) {
            return 0.0;
        }

        $equity = $startingCapital;
        $curve = [$equity];
        foreach ($netPnls as $pnl) {
            $equity += $pnl;
            $curve[] = $equity;
        }

        $mdd = $this->performanceMath->maximumDrawdown($curve);

        return round($mdd['max_drawdown_pct'], 2);
    }

    /**
     * Resolve effective market price, respecting per-user simulated demo overrides only for demo instruments.
     */
    public function resolveMarketPrice(Instrument $instrument, ?int $userId = null): float
    {
        if (
            $userId !== null
            && $instrument->is_demo_data
            && (bool) config('trading.allow_demo_price_override', false)
        ) {
            $demoPrice = UserDemoQuote::query()
                ->where('user_id', $userId)
                ->where('instrument_id', $instrument->id)
                ->value('demo_price');

            if ($demoPrice !== null) {
                return round((float) $demoPrice, 4);
            }
        }

        return round((float) ($instrument->last_price ?? 0.0), 4);
    }
}
