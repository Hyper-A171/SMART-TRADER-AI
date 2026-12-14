<?php

namespace App\Http\Controllers;

use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Services\Intelligence\MarketIntelligenceService;
use App\Services\MarketData\MarketDataAccessService;
use App\Services\MarketData\MarketDataService;
use App\Services\Trading\VirtualPortfolioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class MarketIntelligenceController extends Controller
{
    public function snapshot(
        Request $request,
        MarketIntelligenceService $intelligenceService,
        VirtualPortfolioService $portfolioService,
        MarketDataAccessService $accessService,
    ): JsonResponse {
        $validated = $request->validate([
            'instrument_id' => ['required', 'integer', 'exists:instruments,id'],
            'timeframe' => ['nullable', 'string', Rule::in(MarketDataService::SUPPORTED_TIMEFRAMES)],
            'limit' => ['nullable', 'integer', 'min:30', 'max:300'],
            'portfolio_id' => ['nullable', 'integer'],
        ]);

        $instrument = Instrument::query()->findOrFail((int) $validated['instrument_id']);
        $timeframe = $validated['timeframe'] ?? '1d';
        $limit = (int) ($validated['limit'] ?? 90);
        $user = Auth::user();
        $portfolioId = isset($validated['portfolio_id']) ? (int) $validated['portfolio_id'] : null;
        $portfolio = $user !== null ? $portfolioService->resolveForUser($user, $portfolioId) : null;

        if (! $accessService->isAuthorizedOwner($user)) {
            if ($portfolio?->data_mode === 'LIVE_MARKET_PAPER' || $request->boolean('only_live')) {
                return response()->json(['error' => $accessService->denialReason()], 403);
            }

            if (! $instrument->is_demo_data && MarketCandle::query()->where('instrument_id', $instrument->id)->where('is_demo', false)->exists()) {
                return response()->json(['error' => $accessService->denialReason()], 403);
            }
        }

        $payload = $intelligenceService->analyzeInstrument($instrument, $timeframe, $user, $portfolio, $limit);

        return response()->json($payload);
    }

    public function compute(
        Request $request,
        MarketIntelligenceService $intelligenceService,
        VirtualPortfolioService $portfolioService,
        MarketDataAccessService $accessService,
    ): JsonResponse {
        $validated = $request->validate([
            'instrument_id' => ['required', 'integer', 'exists:instruments,id'],
            'timeframe' => ['nullable', 'string', Rule::in(MarketDataService::SUPPORTED_TIMEFRAMES)],
            'portfolio_id' => ['nullable', 'integer'],
        ]);

        $instrument = Instrument::query()->findOrFail((int) $validated['instrument_id']);
        $timeframe = $validated['timeframe'] ?? '1d';
        $user = Auth::user();
        $portfolioId = isset($validated['portfolio_id']) ? (int) $validated['portfolio_id'] : null;
        $portfolio = $user !== null ? $portfolioService->resolveForUser($user, $portfolioId) : null;

        if (! $accessService->isAuthorizedOwner($user)) {
            if ($portfolio?->data_mode === 'LIVE_MARKET_PAPER' || $request->boolean('only_live')) {
                return response()->json(['error' => $accessService->denialReason()], 403);
            }

            if (! $instrument->is_demo_data && MarketCandle::query()->where('instrument_id', $instrument->id)->where('is_demo', false)->exists()) {
                return response()->json(['error' => $accessService->denialReason()], 403);
            }
        }

        $saved = $intelligenceService->persistSnapshot($instrument, $timeframe, $user, $portfolio);
        if ($saved === null) {
            return response()->json(['error' => 'Insufficient candles to compute P3 snapshot.'], 422);
        }

        return response()->json([
            'status' => 'PERSISTED',
            'snapshot_id' => $saved->id,
            'regime' => $saved->regime,
            'fear_greed_score' => (float) $saved->fear_greed_score,
            'supertrend_direction' => $saved->supertrend_direction,
            'metrics' => $saved->metrics_json,
        ], 201);
    }
}
