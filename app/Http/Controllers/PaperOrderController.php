<?php

namespace App\Http\Controllers;

use App\Exceptions\PaperOrderRejectedException;
use App\Http\Requests\StorePaperOrderRequest;
use App\Models\Instrument;
use App\Models\PaperOrder;
use App\Models\UserDemoQuote;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

class PaperOrderController extends Controller
{
    public function store(
        StorePaperOrderRequest $request,
        VirtualPortfolioService $portfolioService,
        ManualPaperTradingEngine $engine,
    ): RedirectResponse {
        $portfolio = $portfolioService->getOrCreateDefaultPortfolio(Auth::user());

        try {
            $order = $engine->placeOrder($portfolio, $request->validated());
        } catch (PaperOrderRejectedException $e) {
            return back()
                ->withInput()
                ->withErrors(['order' => $e->getMessage()]);
        } catch (InvalidArgumentException $e) {
            return back()
                ->withInput()
                ->withErrors(['order' => $e->getMessage()]);
        }

        if ($order->status === \App\Enums\OrderStatus::Rejected) {
            return back()
                ->withInput()
                ->withErrors(['order' => $order->rejection_reason ?? 'Paper order was rejected by risk or execution validation.']);
        }

        $symbol = $order->instrument?->symbol ?? 'NSE';
        $message = match (true) {
            $order->status === \App\Enums\OrderStatus::Filled => sprintf(
                'Paper %s %d %s (%s) FILLED at ₹%.2f | Charges: ₹%.2f',
                $order->side->value,
                $order->quantity,
                $symbol,
                $order->trading_style->value,
                (float) $order->executed_price,
                (float) $order->total_charges
            ),
            (int) $order->filled_quantity > 0 => sprintf(
                'Paper %s LIMIT order PARTIALLY FILLED (%d/%d %s at ₹%.2f); remaining open.',
                $order->side->value,
                (int) $order->filled_quantity,
                (int) $order->quantity,
                $symbol,
                (float) ($order->executed_price ?? $order->limit_price)
            ),
            default => sprintf(
                'Paper %s LIMIT order for %d %s placed (OPEN at ₹%.2f).',
                $order->side->value,
                $order->quantity,
                $symbol,
                (float) $order->limit_price
            ),
        };

        return redirect()->route('dashboard')->with('status', $message);
    }

    public function cancel(
        PaperOrder $order,
        ManualPaperTradingEngine $engine,
    ): RedirectResponse {
        Gate::authorize('cancel', $order);

        try {
            $engine->cancelOrder($order);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['order' => $e->getMessage()]);
        }

        return redirect()->route('dashboard')->with('status', 'Open paper order cancelled and reserved cash released.');
    }

    public function fillDemo(
        PaperOrder $order,
        ManualPaperTradingEngine $engine,
    ): RedirectResponse {
        Gate::authorize('fillDemo', $order);

        try {
            $filled = $engine->fillOpenLimitOrder($order);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['order' => $e->getMessage()]);
        }

        return redirect()->route('dashboard')->with(
            'status',
            sprintf('Limit order #%d filled at ₹%.2f.', $filled->id, (float) $filled->executed_price)
        );
    }

    public function updateDemoPrice(
        Request $request,
        Instrument $instrument,
        VirtualPortfolioService $portfolioService,
    ): RedirectResponse {
        if (! (bool) config('trading.allow_demo_price_override', false)) {
            abort(403, 'Demo price modifications are disabled in this environment.');
        }

        if (! $instrument->is_demo_data) {
            abort(403, 'Demo price simulation cannot modify real or authoritative market-data instruments.');
        }

        $validated = $request->validate([
            'demo_price' => ['required', 'numeric', 'min:0.05', 'max:1000000'],
        ]);

        $user = Auth::user();

        UserDemoQuote::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'instrument_id' => $instrument->id,
            ],
            [
                'demo_price' => round((float) $validated['demo_price'], 4),
            ]
        );

        $portfolio = $portfolioService->getOrCreateDefaultPortfolio($user);
        $portfolioService->refreshPortfolioValuation($portfolio);

        return redirect()->route('dashboard')->with(
            'status',
            sprintf('Updated your personal DEMO simulated LTP for %s to ₹%.2f.', $instrument->symbol, (float) $validated['demo_price'])
        );
    }

    public function resetDemoPortfolio(VirtualPortfolioService $portfolioService): RedirectResponse
    {
        $user = Auth::user();
        $portfolio = $portfolioService->getOrCreateDefaultPortfolio($user);
        $dataMode = strtoupper((string) ($portfolio->data_mode ?: 'DEMO'));

        if ($dataMode !== 'DEMO') {
            abort(403, sprintf('Only DEMO portfolios can be reset. Active portfolio "%s" is in %s mode and protected from deletion.', $portfolio->name, $dataMode));
        }

        $initialCapital = (float) config('trading.initial_capital', 1000.00);
        $todayIst = Carbon::now(config('trading.timezone', 'Asia/Kolkata'))->toDateString();

        DB::transaction(function () use ($portfolio, $user, $initialCapital, $todayIst): void {
            $portfolio->decisionLogs()->delete();
            $portfolio->trades()->delete();
            $portfolio->positions()->delete();
            $portfolio->orders()->delete();
            UserDemoQuote::query()->where('user_id', $user->id)->delete();

            $portfolio->update([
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
            ]);
        });

        return redirect()->route('dashboard')->with('status', 'Virtual paper portfolio reset to ₹1,000.00.');
    }
}
