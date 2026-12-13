<?php

namespace App\Services\Telegram;

use App\Models\TelegramLink;
use App\Models\TelegramLinkToken;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TelegramAccountLinkService
{
    /**
     * Issue a cryptographically random, single-use, expiring verification token for an authenticated user.
     * Only the SHA-256 hash is persisted; plaintext is returned once for display to the owner.
     *
     * @return array{plain_token: string, expires_at: Carbon}
     */
    public function issueVerificationToken(User $user): array
    {
        $ttlMinutes = max(1, min(60, (int) config('telegram.link_token_ttl_minutes', 15)));
        $now = Carbon::now();
        $expiresAt = $now->copy()->addMinutes($ttlMinutes);
        $plainToken = Str::random(32);
        $tokenHash = hash('sha256', $plainToken);

        DB::transaction(function () use ($user, $tokenHash, $now, $expiresAt): void {
            TelegramLinkToken::query()
                ->where('user_id', $user->id)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => $now]);

            TelegramLinkToken::query()->create([
                'user_id' => $user->id,
                'token_hash' => $tokenHash,
                'expires_at' => $expiresAt,
            ]);
        });

        return [
            'plain_token' => $plainToken,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Bind a Telegram chat and Telegram user ID strictly using a valid, unconsumed, unexpired token.
     * Telegram @username is stored only as a hint and NEVER trusted as identity proof.
     *
     * @return array{ok: bool, user: ?User, link: ?TelegramLink, message: string}
     */
    public function verifyAndBindFromStartCommand(
        string $plainToken,
        string|int $chatId,
        string|int $telegramUserId,
        ?string $telegramUsername = null,
    ): array {
        $trimmed = trim($plainToken);
        $chatKey = trim((string) $chatId);
        $tgUserKey = trim((string) $telegramUserId);

        if ($trimmed === '' || strlen($trimmed) < 16 || $chatKey === '' || $tgUserKey === '') {
            return [
                'ok' => false,
                'user' => null,
                'link' => null,
                'message' => 'Invalid or missing linking token. Generate a fresh token from Settings -> Telegram in Smart Trader AI.',
            ];
        }

        $tokenHash = hash('sha256', $trimmed);
        $now = Carbon::now();

        return DB::transaction(function () use ($tokenHash, $chatKey, $tgUserKey, $telegramUsername, $now): array {
            $token = TelegramLinkToken::query()
                ->where('token_hash', $tokenHash)
                ->lockForUpdate()
                ->first();

            if ($token === null) {
                return [
                    'ok' => false,
                    'user' => null,
                    'link' => null,
                    'message' => 'Verification token was not recognized. Generate a fresh token from Smart Trader AI.',
                ];
            }

            if ($token->consumed_at !== null) {
                return [
                    'ok' => false,
                    'user' => null,
                    'link' => null,
                    'message' => 'This linking token has already been used. Generate a new token in Smart Trader AI.',
                ];
            }

            if ($token->expires_at === null || $token->expires_at->lte($now)) {
                return [
                    'ok' => false,
                    'user' => null,
                    'link' => null,
                    'message' => 'This linking token has expired. Generate a new token in Smart Trader AI.',
                ];
            }

            $user = User::query()->find($token->user_id);
            if ($user === null) {
                return [
                    'ok' => false,
                    'user' => null,
                    'link' => null,
                    'message' => 'Target application user no longer exists.',
                ];
            }

            $existingChatOwner = TelegramLink::query()
                ->where(function ($q) use ($chatKey, $tgUserKey): void {
                    $q->where('telegram_chat_id', $chatKey)
                        ->orWhere('telegram_user_id', $tgUserKey);
                })
                ->where('user_id', '!=', $user->id)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if ($existingChatOwner !== null) {
                return [
                    'ok' => false,
                    'user' => null,
                    'link' => null,
                    'message' => 'This Telegram account is already linked to another Smart Trader AI user. Unlink it first.',
                ];
            }

            // Release any stale inactive claim from another user before binding cleanly.
            TelegramLink::query()
                ->where(function ($q) use ($chatKey, $tgUserKey): void {
                    $q->where('telegram_chat_id', $chatKey)
                        ->orWhere('telegram_user_id', $tgUserKey);
                })
                ->where('user_id', '!=', $user->id)
                ->where('is_active', false)
                ->update([
                    'telegram_chat_id' => null,
                    'telegram_user_id' => null,
                ]);

            $token->update([
                'consumed_at' => $now,
                'consumed_chat_id' => $chatKey,
            ]);

            $existingLink = TelegramLink::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            $safeUsername = $telegramUsername !== null && $telegramUsername !== ''
                ? ltrim(mb_substr(trim($telegramUsername), 0, 64), '@')
                : null;

            $attributes = [
                'telegram_chat_id' => $chatKey,
                'telegram_user_id' => $tgUserKey,
                'telegram_username' => $safeUsername,
                'is_active' => true,
                'verified_at' => $now,
                'unlinked_at' => null,
                'last_interaction_at' => $now,
            ];

            if ($existingLink !== null) {
                $existingLink->update($attributes);
                $link = $existingLink->fresh();
            } else {
                $link = TelegramLink::query()->create(array_merge($attributes, [
                    'user_id' => $user->id,
                    'notify_executions' => true,
                    'notify_learning_alerts' => true,
                    'notify_system_alerts' => true,
                    'notify_daily_summary' => false,
                ]));
            }

            return [
                'ok' => true,
                'user' => $user,
                'link' => $link,
                'message' => sprintf(
                    "Telegram linked cleanly to Smart Trader AI user %s.\nMode: PAPER ONLY (Real trading permanently disabled).\nSend /help to view supported commands.",
                    $user->name
                ),
            ];
        });
    }

    /**
     * Update authenticated owner notification opt-in/opt-out preferences.
     *
     * @param  array{
     *     notify_executions?: bool,
     *     notify_learning_alerts?: bool,
     *     notify_system_alerts?: bool,
     *     notify_daily_summary?: bool
     * }  $preferences
     */
    public function updatePreferences(User $user, array $preferences): TelegramLink
    {
        $link = TelegramLink::query()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'is_active' => false,
                'notify_executions' => true,
                'notify_learning_alerts' => true,
                'notify_system_alerts' => true,
                'notify_daily_summary' => false,
            ]
        );

        $link->update([
            'notify_executions' => (bool) ($preferences['notify_executions'] ?? $link->notify_executions),
            'notify_learning_alerts' => (bool) ($preferences['notify_learning_alerts'] ?? $link->notify_learning_alerts),
            'notify_system_alerts' => (bool) ($preferences['notify_system_alerts'] ?? $link->notify_system_alerts),
            'notify_daily_summary' => (bool) ($preferences['notify_daily_summary'] ?? $link->notify_daily_summary),
        ]);

        return $link->fresh();
    }

    public function unlink(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $now = Carbon::now();

            TelegramLink::query()
                ->where('user_id', $user->id)
                ->update([
                    'is_active' => false,
                    'telegram_chat_id' => null,
                    'telegram_user_id' => null,
                    'telegram_username' => null,
                    'unlinked_at' => $now,
                ]);

            TelegramLinkToken::query()
                ->where('user_id', $user->id)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => $now]);
        });
    }
}
