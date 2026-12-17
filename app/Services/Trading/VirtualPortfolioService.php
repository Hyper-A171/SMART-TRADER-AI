<?php

namespace App\Services\Trading;

use App\Enums\PositionStatus;
use App\Models\Instrument;
use App\Models\MarketQuote;
use App\Models\PaperOrder;
use App\Models\PaperPortfolio;
use App\Models\PaperPosition;
use App\Models\PaperTrade;
use App\Models\User;
use App\Models\UserDemoQuote;
use App\Services\MarketData\MarketDataAccessService;
use App\Services\Math\PerformanceMathService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class VirtualPortfolioService
{
    public const SESSION_PORTFOLIO_PREFIX = 'active_portfolio_id_';

    public function __construct(
        private readonly PerformanceMathService $performanceMath,
    ) {}

    /**
     * Get the user's selected/primary active paper portfolio deterministically,
     * or create the default ₹1,000 NSE virtual portfolio.
     */
    public function getOrCreateDefaultPortfolio(User $user): PaperPortfolio
    {
        $selectedId = $this->resolveSessionPortfolioId($user);

        return DB::transaction(function () use ($user, $selectedId): PaperPortfolio {
            if ($selectedId !== null) {
                $selected = PaperPortfolio::query()
                    ->where('user_id', $user->id)
                    ->where('id', $selectedId)
                    ->where('is_active', true)
                    ->where('is_paper_only', true)
                    ->lockForUpdate()
                    ->first();

                if ($selected !== null) {
                    $this->resetDailyLossTrackingIfNewDay($selected);

                    return $selected;
                }
            }

            $portfolio = PaperPortfolio::query()
                ->where('user_id', $user->id)
                ->where('is_active', true)
                ->where('is_paper_only', true)
                ->orderByRaw("CASE WHEN data_mode = 'LIVE_MARKET_PAPER' THEN 0 ELSE 1 END")
                ->orderBy('id')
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
                'data_mode' => 'DEMO',
                'is_paper_only' => true,
                'is_active' => true,
            ]);
        });
    }

    /**
     * Resolve an authorized active paper portfolio for a user (rejecting cross-user access).
     */
    public function resolveForUser(User $user, ?int $portfolioId = null): PaperPortfolio
    {
        if ($portfolioId === null || $portfolioId <= 0) {
            return $this->getOrCreateDefaultPortfolio($user);
        }

        $portfolio = PaperPortfolio::query()
            ->where('user_id', $user->id)
            ->where('id', $portfolioId)
            ->where('is_active', true)
            ->where('is_paper_only', true)
            ->first();

        if ($portfolio === null) {
            abort(403, 'You are not authorized to access the requested paper portfolio.');
        }

        $this->resetDailyLossTrackingIfNewDay($portfolio);

        return $portfolio;
    }

    /**
     * List all active paper portfolios owned by the user with LIVE_MARKET_PAPER primary first.
     *
     * @return Collection<int, PaperPortfolio>
     */
    public function getUserPortfolios(User $user): Collection
    {
        $query = fn () => PaperPortfolio::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->where('is_paper_only', true)
            ->orderByRaw("CASE WHEN data_mode = 'LIVE_MARKET_PAPER' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->get();

        $portfolios = $query();

        if ($portfolios->isEmpty()) {
            $this->getOrCreateDefaultPortfolio($user);
            $portfolios = $query();
        }

        return $portfolios;
    }

    /**
     * Persist the user's selected active portfolio in session without deactivating other portfolios.
     */
    public function selectActivePortfolio(User $user, int $portfolioId): PaperPortfolio
    {
        $portfolio = PaperPortfolio::query()
            ->where('user_id', $user->id)
            ->where('id', $portfolioId)
            ->where('is_active', true)
            ->where('is_paper_only', true)
            ->first();

        if ($portfolio === null) {
            throw new InvalidArgumentException('Selected paper portfolio was not found or is not accessible.');
        }

        if (app()->bound('request') && request()->hasSession()) {
            request()->session()->put(self::SESSION_PORTFOLIO_PREFIX.$user->id, $portfolio->id);
        }

        $this->resetDailyLossTrackingIfNewDay($portfolio);

        return $portfolio->fresh();
    }

    private function resolveSessionPortfolioId(User $user): ?int
    {
        if (! app()->bound('request')) {
            return null;
        }

        $request = request();
        if (! $request->hasSession()) {
            return null;
        }

        $value = $request->session()->get(self::SESSION_PORTFOLIO_PREFIX.$user->id);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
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
                    ? $this->resolveMarketPrice($position->instrument, $locked->user_id, $locked)
                    : (float) $position->current_price;
                if ($marketPrice <= 0.0) {
                    $marketPrice = (float) $position->current_price;
                }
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
     * @return array<string, float|int|string|bool|null>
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
            : null;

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

    /** @return array{price: float, reason: ?string, quote: ?MarketQuote} */
    public function liveQuote(Instrument $instrument, PaperPortfolio $portfolio): array
    {
        return $this->liveQuotes([$instrument], $portfolio)[$instrument->id];
    }

    /** Load a single provider batch for the entire dashboard. */
    public function liveQuotes(iterable $instruments, PaperPortfolio $portfolio): array
    {
        $items = collect($instruments)->keyBy('id');
        $portfolio->loadMissing('user');
        $denial = match (true) {
            ! $portfolio->is_paper_only || $portfolio->data_mode !== 'LIVE_MARKET_PAPER' => 'MODE_MISMATCH',
            ! app(MarketDataAccessService::class)->isAuthorizedOwner($portfolio->user) => 'UNAUTHORIZED',
            default => null,
        };
        $quotes = $denial ? collect() : MarketQuote::query()->whereIn('instrument_id', $items->keys())
            ->where('is_demo', false)->where('provider_code', config('trading.market_data.primary_provider', 'upstox'))
            ->get()->keyBy('instrument_id');

        return $items->map(function (Instrument $instrument) use ($denial, $quotes) {
            if ($denial || ! $instrument->provider_instrument_id) {
                return ['price' => 0.0, 'reason' => $denial ?? 'MAPPING_MISSING', 'quote' => null];
            }

            return $this->classifyLiveQuote($quotes->get($instrument->id));
        })->all();
    }

    private function classifyLiveQuote(?MarketQuote $quote): array
    {
        $reason = match (true) {
            ! $quote => 'MISSING_QUOTE',
            ! is_finite((float) $quote->last_price) || (float) $quote->last_price <= 0 => 'INVALID_PRICE',
            default => $quote->currentFreshness(),
        };

        return [
            'price' => $reason === 'REALTIME' ? round((float) $quote->last_price, 4) : 0.0,
            'reason' => $reason === 'REALTIME' ? null : $reason,
            'quote' => $quote,
        ];
    }

    /**
     * Resolve effective market price strictly respecting portfolio execution mode:
     * - LIVE_MARKET_PAPER reads ONLY fresh genuine MarketQuote rows (never synthetic/demo overrides).
     * - DEMO / HISTORICAL_REPLAY uses demo overrides when permitted or instrument.last_price.
     */
    public function resolveMarketPrice(
        Instrument $instrument,
        ?int $userId = null,
        ?PaperPortfolio $portfolio = null,
    ): float {
        if ($portfolio !== null && strtoupper((string) $portfolio->data_mode) === 'LIVE_MARKET_PAPER') {
            return $this->liveQuote($instrument, $portfolio)['price'];
        }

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

    /**
     * Safely switch portfolio execution mode without contaminating existing DEMO vs LIVE_MARKET_PAPER ledgers.
     */
    public function switchPortfolioDataMode(PaperPortfolio $portfolio, string $targetMode): PaperPortfolio
    {
        $target = strtoupper(trim($targetMode));
        if (! in_array($target, ['DEMO', 'HISTORICAL_REPLAY', 'LIVE_MARKET_PAPER'], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported paper execution mode "%s".', $target));
        }

        $current = strtoupper((string) ($portfolio->data_mode ?: 'DEMO'));
        if ($current === $target) {
            return $portfolio;
        }

        $hasHistory = PaperOrder::query()->where('portfolio_id', $portfolio->id)->exists()
            || PaperTrade::query()->where('portfolio_id', $portfolio->id)->exists();

        if ($hasHistory && ($current === 'LIVE_MARKET_PAPER' || $target === 'LIVE_MARKET_PAPER')) {
            throw new InvalidArgumentException(
                'Cannot switch between DEMO/REPLAY and LIVE_MARKET_PAPER on a portfolio with existing orders or trades. Create or use a dedicated portfolio to preserve provenance.'
            );
        }

        if ($target === 'LIVE_MARKET_PAPER') {
            $portfolio->automation_paused = true;
            $portfolio->automation_pause_reason = 'Switched to LIVE_MARKET_PAPER; verify provider connection before enabling automation.';
        }

        $portfolio->data_mode = $target;
        $portfolio->save();

        return $portfolio->fresh();
    }

    /**
     * Get or create an isolated LIVE_MARKET_PAPER portfolio for genuine-data paper trading.
     */
    public function getOrCreateLiveMarketPaperPortfolio(User $user): PaperPortfolio
    {
        return DB::transaction(function () use ($user): PaperPortfolio {
            $existing = PaperPortfolio::query()
                ->where('user_id', $user->id)
                ->where('data_mode', 'LIVE_MARKET_PAPER')
                ->where('is_paper_only', true)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $initialCapital = (float) config('trading.initial_capital', 1000.00);
            $todayIst = Carbon::now(config('trading.timezone', 'Asia/Kolkata'))->toDateString();

            return PaperPortfolio::query()->create([
                'user_id' => $user->id,
                'name' => 'NSE Live-Data Paper Portfolio',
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
                'data_mode' => 'LIVE_MARKET_PAPER',
                'is_active' => true,
            ]);
        });
    }
}
