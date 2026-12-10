<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessTradingViewSignalJob;
use App\Models\TradingViewWebhookEvent;
use App\Services\TradingView\TradingViewSignalCrossValidationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TradingViewWebhookController extends Controller
{
    public function ingest(
        Request $request,
        TradingViewSignalCrossValidationService $crossValidator,
    ): JsonResponse {
        $rawBody = $request->getContent();
        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            return response()->json(['error' => 'Invalid JSON payload.'], 400);
        }

        $check = $crossValidator->validatePayloadStructure($payload);
        if (! $check['ok']) {
            return response()->json([
                'error' => 'Payload validation failed.',
                'details' => $check['errors'],
            ], 422);
        }

        $data = $check['data'];
        $eventId = trim((string) $data['event_id']);

        if (TradingViewWebhookEvent::query()->where('event_id', $eventId)->exists()) {
            return response()->json([
                'status' => 'DUPLICATE',
                'event_id' => $eventId,
                'message' => 'Event already received and deduplicated.',
            ], 409);
        }

        $sanitized = $payload;
        unset($sanitized['secret'], $sanitized['token'], $sanitized['password']);

        $event = TradingViewWebhookEvent::query()->create([
            'event_id' => $eventId,
            'provider_mode' => (string) $request->attributes->get('tv_auth_mode', 'NATIVE_SECRET'),
            'auth_status' => 'ACCEPTED',
            'processing_status' => 'QUEUED',
            'symbol' => strtoupper((string) $data['symbol']),
            'exchange' => strtoupper((string) $data['exchange']),
            'timeframe' => (string) $data['timeframe'],
            'action' => strtoupper((string) $data['action']),
            'strategy_code' => strtoupper((string) $data['strategy_code']),
            'schema_version' => (string) $data['schema_version'],
            'signal_price' => (float) $data['signal_price'],
            'candle_timestamp' => Carbon::parse((string) $data['candle_timestamp']),
            'alert_timestamp' => Carbon::parse((string) $data['alert_timestamp']),
            'source_ip' => (string) $request->ip(),
            'payload_hash' => hash('sha256', $rawBody),
            'sanitized_payload' => $sanitized,
            'received_at' => Carbon::now(),
        ]);

        // Never execute orders inline inside HTTP request; dispatch asynchronously after commit.
        ProcessTradingViewSignalJob::dispatch($event->id)->afterCommit();

        return response()->json([
            'status' => 'QUEUED',
            'event_id' => $event->event_id,
            'webhook_event_id' => $event->id,
            'shadow_mode' => $crossValidator->isShadowModeEnabled(),
        ], 202);
    }
}
