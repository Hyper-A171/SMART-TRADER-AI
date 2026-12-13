<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessTelegramWebhookUpdateJob;
use App\Models\TelegramWebhookUpdate;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TelegramWebhookController extends Controller
{
    public function ingest(Request $request): JsonResponse
    {
        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload) || ! isset($payload['update_id']) || ! is_numeric($payload['update_id'])) {
            return response()->json(['error' => 'Invalid Telegram update payload.'], 400);
        }

        $updateId = (int) $payload['update_id'];
        if ($updateId <= 0) {
            return response()->json(['error' => 'Invalid Telegram update_id.'], 422);
        }

        $message = $payload['message'] ?? $payload['edited_message'] ?? null;
        if (! is_array($message) || ! isset($message['chat']['id'], $message['from']['id'])) {
            return response()->json([
                'ok' => true,
                'status' => 'IGNORED_NO_MESSAGE',
                'update_id' => $updateId,
            ], 200);
        }

        if (TelegramWebhookUpdate::query()->where('update_id', $updateId)->exists()) {
            return response()->json([
                'ok' => true,
                'status' => 'DUPLICATE',
                'update_id' => $updateId,
            ], 200);
        }

        $chatId = (string) $message['chat']['id'];
        $tgUserId = (string) $message['from']['id'];
        $rawText = (string) ($message['text'] ?? '');
        $username = isset($message['from']['username']) ? (string) $message['from']['username'] : null;

        $sanitized = [
            'update_id' => $updateId,
            'message_id' => $message['message_id'] ?? null,
            'chat_id' => $chatId,
            'chat_type' => $message['chat']['type'] ?? null,
            'from_id' => $tgUserId,
            'username' => $username,
            'text' => mb_substr($rawText, 0, 500),
            'date' => $message['date'] ?? null,
        ];

        try {
            $record = TelegramWebhookUpdate::query()->create([
                'update_id' => $updateId,
                'telegram_chat_id' => $chatId,
                'telegram_user_id' => $tgUserId,
                'processing_status' => 'QUEUED',
                'sanitized_payload_json' => $sanitized,
                'received_at' => Carbon::now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return response()->json([
                'ok' => true,
                'status' => 'DUPLICATE',
                'update_id' => $updateId,
            ], 200);
        }

        ProcessTelegramWebhookUpdateJob::dispatch($record->id)->afterCommit();

        return response()->json([
            'ok' => true,
            'status' => 'QUEUED',
            'update_id' => $updateId,
        ], 200);
    }
}
