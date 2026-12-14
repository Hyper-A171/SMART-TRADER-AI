<?php

namespace App\Http\Controllers;

use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Services\MarketData\MarketDataAccessService;
use App\Services\MarketData\MarketDataService;
use App\Services\Trading\VirtualPortfolioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class MarketDataController extends Controller
{
    public function candles(
        Request $request,
        MarketDataService $marketDataService,
        VirtualPortfolioService $portfolioService,
        MarketDataAccessService $accessService,
    ): JsonResponse {
        $validated = $request->validate([
            'instrument_id' => ['required', 'integer', 'exists:instruments,id'],
            'timeframe' => ['nullable', 'string', Rule::in(MarketDataService::SUPPORTED_TIMEFRAMES)],
            'limit' => ['nullable', 'integer', 'min:20', 'max:300'],
            'portfolio_id' => ['nullable', 'integer'],
        ]);

        $instrument = Instrument::query()->findOrFail((int) $validated['instrument_id']);
        $timeframe = $validated['timeframe'] ?? '1d';
        $limit = (int) ($validated['limit'] ?? 90);
        $user = Auth::user();
        $isOwner = $accessService->isAuthorizedOwner($user);
        $requestedPortfolioId = isset($validated['portfolio_id']) ? (int) $validated['portfolio_id'] : null;
        $portfolio = $user !== null ? $portfolioService->resolveForUser($user, $requestedPortfolioId) : null;

        if (! $isOwner) {
            if ($portfolio?->data_mode === 'LIVE_MARKET_PAPER' || $request->boolean('only_live')) {
                return response()->json(['error' => $accessService->denialReason()], 403);
            }

            if (! $instrument->is_demo_data && MarketCandle::query()->where('instrument_id', $instrument->id)->where('is_demo', false)->exists()) {
                return response()->json(['error' => $accessService->denialReason()], 403);
            }

            // Force strict DEMO-only view for non-owner accounts so personal Upstox data never leaks.
            $onlyDemo = true;
        } else {
            $mode = strtoupper((string) ($portfolio?->data_mode ?: 'DEMO'));
            if ($mode === 'LIVE_MARKET_PAPER' || $request->boolean('only_live')) {
                $onlyDemo = false;
            } elseif ($request->boolean('only_demo')) {
                $onlyDemo = true;
            } else {
                // Authorized owner views genuine bars when stored unless strict demo requested.
                $hasGenuine = MarketCandle::query()
                    ->where('instrument_id', $instrument->id)
                    ->where('timeframe', $timeframe)
                    ->where('is_demo', false)
                    ->where('is_completed', true)
                    ->exists();
                $onlyDemo = ($mode === 'DEMO' && ! $hasGenuine) ? true : ($hasGenuine ? false : null);
            }
        }

        return response()->json(
            $marketDataService->buildChartAndIndicatorPayload($instrument, $timeframe, $limit, $onlyDemo, $portfolio)
        );
    }

    public function importCsv(Request $request, MarketDataService $marketDataService): RedirectResponse
    {
        $validated = $request->validate([
            'instrument_id' => ['required', 'integer', 'exists:instruments,id'],
            'timeframe' => ['required', 'string', Rule::in(MarketDataService::SUPPORTED_TIMEFRAMES)],
            'csv_file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
        ]);

        $instrument = Instrument::query()->findOrFail((int) $validated['instrument_id']);
        Gate::authorize('manageMarketData', $instrument);

        $csvContent = file_get_contents($request->file('csv_file')->getRealPath());

        if ($csvContent === false) {
            return back()->withErrors(['csv' => 'Unable to read uploaded CSV file.']);
        }

        try {
            $result = $marketDataService->importCsvCandles(
                instrument: $instrument,
                timeframe: $validated['timeframe'],
                csvContent: $csvContent,
                source: 'csv_upload',
                isDemo: false,
            );
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['csv' => $e->getMessage()]);
        }

        return redirect()->route('dashboard', ['chart_instrument' => $instrument->id, 'timeframe' => $validated['timeframe']])
            ->with('status', sprintf(
                'Imported %d real historical %s candles for %s (skipped %d invalid rows).',
                $result['imported'],
                $validated['timeframe'],
                $instrument->symbol,
                $result['skipped']
            ));
    }

    public function seedDemo(Request $request, MarketDataService $marketDataService): RedirectResponse
    {
        $validated = $request->validate([
            'instrument_id' => ['required', 'integer', 'exists:instruments,id'],
            'timeframe' => ['required', 'string', Rule::in(MarketDataService::SUPPORTED_TIMEFRAMES)],
        ]);

        $instrument = Instrument::query()->findOrFail((int) $validated['instrument_id']);
        Gate::authorize('manageMarketData', $instrument);

        $count = $marketDataService->seedDemoCandles($instrument, $validated['timeframe'], 90);

        return redirect()->route('dashboard', ['chart_instrument' => $instrument->id, 'timeframe' => $validated['timeframe']])
            ->with('status', sprintf(
                'Generated %d DEMO simulated %s candles for %s.',
                $count,
                $validated['timeframe'],
                $instrument->symbol
            ));
    }
}
