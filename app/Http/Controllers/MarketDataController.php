<?php

namespace App\Http\Controllers;

use App\Models\Instrument;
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
    ): JsonResponse {
        $validated = $request->validate([
            'instrument_id' => ['required', 'integer', 'exists:instruments,id'],
            'timeframe' => ['nullable', 'string', Rule::in(MarketDataService::SUPPORTED_TIMEFRAMES)],
            'limit' => ['nullable', 'integer', 'min:20', 'max:300'],
        ]);

        $instrument = Instrument::query()->findOrFail((int) $validated['instrument_id']);
        $timeframe = $validated['timeframe'] ?? '1d';
        $limit = (int) ($validated['limit'] ?? 90);
        $user = Auth::user();
        $onlyDemo = null;
        if ($user !== null) {
            $portfolio = $portfolioService->getOrCreateDefaultPortfolio($user);
            if ($portfolio->data_mode === 'LIVE_MARKET_PAPER') {
                $onlyDemo = false;
            }
        }

        return response()->json(
            $marketDataService->buildChartAndIndicatorPayload($instrument, $timeframe, $limit, $onlyDemo)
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
