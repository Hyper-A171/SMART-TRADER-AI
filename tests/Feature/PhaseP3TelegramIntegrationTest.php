<?php

namespace Tests\Feature;

use App\Enums\OrderSide;
use App\Enums\OrderType;
use App\Enums\TradingStyle;
use App\Exceptions\TelegramApiException;
use App\Jobs\ProcessTelegramWebhookUpdateJob;
use App\Jobs\SendTelegramNotificationJob;
use App\Models\Instrument;
use App\Models\LearningAlert;
use App\Models\TelegramLink;
use App\Models\TelegramLinkToken;
use App\Models\TelegramNotificationLog;
use App\Models\TelegramWebhookUpdate;
use App\Models\User;
use App\Services\Telegram\TelegramAccountLinkService;
use App\Services\Telegram\TelegramApiClient;
use App\Services\Telegram\TelegramCommandService;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class PhaseP3TelegramIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $userA;

    private User $userB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userA = User::factory()->create(['name' => 'Trader Alice', 'is_admin' => false]);
        $this->userB = User::factory()->create(['name' => 'Trader Bob', 'is_admin' => false]);

        Config::set('telegram.enabled', true);
        Config::set('telegram.bot_token', 'test-bot-token-123456:ABCdef');
        Config::set('telegram.bot_username', 'SmartTraderTestBot');
        Config::set('telegram.webhook_secret', 'tg-webhook-secret-xyz987');
        Config::set('telegram.link_token_ttl_minutes', 15);
    }

    public function test_webhook_secret_validation_and_disabled_guard(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 101]], 200),
        ]);

        // 1. Disabled integration blocks requests with 403.
        Config::set('telegram.enabled', false);
        $this->postJson('/api/webhooks/telegram', ['update_id' => 1001])
            ->assertStatus(403);

        // 2. Enabled integration rejects missing or invalid secret token with 401.
        Config::set('telegram.enabled', true);
        $this->postJson('/api/webhooks/telegram', ['update_id' => 1002])
            ->assertStatus(401);

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'wrong-secret')
            ->postJson('/api/webhooks/telegram', ['update_id' => 1003])
            ->assertStatus(401);

        // 3. Valid secret queues and processes cleanly.
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'tg-webhook-secret-xyz987')
            ->postJson('/api/webhooks/telegram', [
                'update_id' => 1004,
                'message' => [
                    'message_id' => 1,
                    'from' => ['id' => 9001, 'username' => 'alice_spoof'],
                    'chat' => ['id' => 9001, 'type' => 'private'],
                    'text' => '/help',
                ],
            ])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'status' => 'QUEUED',
                'update_id' => 1004,
            ]);

        $this->assertDatabaseHas('telegram_webhook_updates', [
            'update_id' => 1004,
            'processing_status' => 'UNAUTHORIZED',
        ]);
    }

    public function test_secure_account_linking_single_use_expiry_and_hijack_prevention(): void
    {
        $linkService = app(TelegramAccountLinkService::class);
        $cmdService = app(TelegramCommandService::class);

        // 1. Authenticated web endpoint generates single-use token and stores only SHA-256 hash.
        $response = $this->actingAs($this->userA)
            ->post('/settings/telegram/token')
            ->assertRedirect('/settings/telegram')
            ->assertSessionHas('telegram_plain_token');

        $plainToken = (string) session('telegram_plain_token');
        $this->assertNotEmpty($plainToken);
        $this->assertDatabaseHas('telegram_link_tokens', [
            'user_id' => $this->userA->id,
            'token_hash' => hash('sha256', $plainToken),
        ]);

        // Raw plaintext token must NEVER appear in DB column.
        $stored = TelegramLinkToken::query()->where('user_id', $this->userA->id)->firstOrFail();
        $this->assertNotSame($plainToken, $stored->token_hash);

        // 2. Expired token is rejected safely.
        $expired = $linkService->issueVerificationToken($this->userB);
        TelegramLinkToken::query()
            ->where('token_hash', hash('sha256', $expired['plain_token']))
            ->update(['expires_at' => Carbon::now()->subMinute()]);

        $expiredRes = $cmdService->handle('777002', '777002', '/start '.$expired['plain_token'], 'bob_tg');
        $this->assertSame('REJECTED', $expiredRes['status']);
        $this->assertNull($expiredRes['user_id']);
        $this->assertStringContainsString('expired', strtolower($expiredRes['reply']));

        // 3. Re-issue fresh token for User A and verify successful linking.
        $freshA = $linkService->issueVerificationToken($this->userA);
        $bindRes = $cmdService->handle('555001', '555001', '/start '.$freshA['plain_token'], 'alice_tg');
        $this->assertSame('PROCESSED', $bindRes['status']);
        $this->assertSame($this->userA->id, $bindRes['user_id']);

        // 4. Replaying the same single-use token is rejected.
        $replayRes = $cmdService->handle('555002', '555002', '/start '.$freshA['plain_token'], 'attacker_tg');
        $this->assertSame('REJECTED', $replayRes['status']);
        $this->assertNull($replayRes['user_id']);

        // 5. User B cannot hijack User A's active chat_id even with a valid User B token.
        $freshB = $linkService->issueVerificationToken($this->userB);
        $hijackRes = $cmdService->handle('555001', '555001', '/start '.$freshB['plain_token'], 'alice_tg');
        $this->assertSame('REJECTED', $hijackRes['status']);
        $this->assertNull($hijackRes['user_id']);

        // 6. Spoofing User A's @username from a different chat/from ID MUST be unauthorized.
        $spoofRes = $cmdService->handle('999999', '999999', '/portfolio', 'alice_tg');
        $this->assertSame('UNAUTHORIZED', $spoofRes['status']);
        $this->assertNull($spoofRes['user_id']);

        // 7. /unlink cleanly deactivates link and blocks subsequent commands.
        $unlinkRes = $cmdService->handle('555001', '555001', '/unlink', 'alice_tg');
        $this->assertSame('PROCESSED', $unlinkRes['status']);
        $afterUnlink = $cmdService->handle('555001', '555001', '/portfolio', 'alice_tg');
        $this->assertSame('UNAUTHORIZED', $afterUnlink['status']);
    }

    public function test_duplicate_update_dedup_user_isolation_supported_commands_and_safety_blocks(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 202]], 200),
        ]);

        $linkService = app(TelegramAccountLinkService::class);
        $tokenA = $linkService->issueVerificationToken($this->userA);
        $tokenB = $linkService->issueVerificationToken($this->userB);

        $cmdService = app(TelegramCommandService::class);
        $cmdService->handle('111001', '111001', '/start '.$tokenA['plain_token'], 'alice_tg');
        $cmdService->handle('222002', '222002', '/start '.$tokenB['plain_token'], 'bob_tg');

        $portfolioService = app(VirtualPortfolioService::class);
        $portA = $portfolioService->getOrCreateDefaultPortfolio($this->userA);
        $portB = $portfolioService->getOrCreateDefaultPortfolio($this->userB);

        $stockA = Instrument::query()->create([
            'symbol' => 'RELIANCE',
            'exchange' => 'NSE',
            'name' => 'Reliance Industries',
            'series' => 'EQ',
            'last_price' => 100.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);
        $stockB = Instrument::query()->create([
            'symbol' => 'TATAMOTORS',
            'exchange' => 'NSE',
            'name' => 'Tata Motors',
            'series' => 'EQ',
            'last_price' => 100.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        // Disable notifications temporarily while seeding fixtures for position/alert queries.
        Config::set('telegram.enabled', false);
        app(ManualPaperTradingEngine::class)->placeOrder($portA, [
            'instrument_id' => $stockA->id,
            'side' => OrderSide::Buy->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 1,
            'stop_loss_price' => 94.00,
            'target_price' => 112.00,
            'idempotency_key' => (string) Str::uuid(),
        ]);
        app(ManualPaperTradingEngine::class)->placeOrder($portB, [
            'instrument_id' => $stockB->id,
            'side' => OrderSide::Buy->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 1,
            'stop_loss_price' => 94.00,
            'target_price' => 112.00,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        LearningAlert::query()->create([
            'user_id' => $this->userA->id,
            'alert_type' => 'LEARNING_INSIGHT',
            'dedup_key' => 'alice-only-1',
            'severity' => 'MEDIUM',
            'title' => 'Alice Private Alert',
            'message' => 'Only Alice may see this learning insight.',
        ]);
        LearningAlert::query()->create([
            'user_id' => $this->userB->id,
            'alert_type' => 'LEARNING_INSIGHT',
            'dedup_key' => 'bob-only-1',
            'severity' => 'HIGH',
            'title' => 'Bob Secret Alert',
            'message' => 'Confidential Bob message.',
        ]);

        Config::set('telegram.enabled', true);

        // User A /status, /portfolio, /positions, /alerts strictly scoped to User A.
        $statusRes = $cmdService->handle('111001', '111001', '/status');
        $this->assertSame('PROCESSED', $statusRes['status']);
        $this->assertStringContainsString('Real Trading: DISABLED', $statusRes['reply']);

        $posRes = $cmdService->handle('111001', '111001', '/positions');
        $this->assertStringContainsString('RELIANCE', $posRes['reply']);
        $this->assertStringNotContainsString('TATAMOTORS', $posRes['reply']);

        $alertRes = $cmdService->handle('111001', '111001', '/alerts');
        $this->assertStringContainsString('Alice Private Alert', $alertRes['reply']);
        $this->assertStringNotContainsString('Bob Secret Alert', $alertRes['reply']);

        $portRes = $cmdService->handle('111001', '111001', '/portfolio');
        $this->assertStringContainsString('Equity:', $portRes['reply']);

        // Forbidden commands MUST be blocked without touching real trading, SL, or enabling automation.
        foreach (['/buy RELIANCE 10', '/sell RELIANCE 10', '/enable_real', '/run_auto', '/resume', '/unknown_cmd'] as $blockedCmd) {
            $blocked = $cmdService->handle('111001', '111001', $blockedCmd);
            $this->assertSame('REJECTED', $blocked['status']);
        }
        $this->assertFalse((bool) config('trading.real_trading_enabled'));
        $this->assertTrue((bool) config('trading.paper_only'));
        $this->assertFalse((bool) $portA->fresh()->automation_enabled);

        // /pause defensively pauses caller's portfolio ONLY (Bob's portfolio stays untouched).
        $pauseRes = $cmdService->handle('111001', '111001', '/pause');
        $this->assertSame('PROCESSED', $pauseRes['status']);
        $this->assertTrue((bool) $portA->fresh()->automation_paused);
        $this->assertFalse((bool) $portB->fresh()->automation_paused);

        // Duplicate webhook update_id is deduplicated cleanly and never re-executed.
        $payload = [
            'update_id' => 55001,
            'message' => [
                'message_id' => 10,
                'from' => ['id' => 111001, 'username' => 'alice_tg'],
                'chat' => ['id' => 111001, 'type' => 'private'],
                'text' => '/status',
            ],
        ];
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'tg-webhook-secret-xyz987')
            ->postJson('/api/webhooks/telegram', $payload)
            ->assertOk()
            ->assertJson(['status' => 'QUEUED', 'update_id' => 55001]);

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'tg-webhook-secret-xyz987')
            ->postJson('/api/webhooks/telegram', $payload)
            ->assertOk()
            ->assertJson(['status' => 'DUPLICATE', 'update_id' => 55001]);

        $this->assertSame(1, TelegramWebhookUpdate::query()->where('update_id', 55001)->count());
    }

    public function test_notification_preferences_auto_dispatch_and_retry_redaction(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::sequence()
                ->push(['ok' => true, 'result' => ['message_id' => 301]], 200)
                ->push(['ok' => true, 'result' => ['message_id' => 302]], 200)
                ->push(['ok' => false, 'description' => 'Too Many Requests', 'parameters' => ['retry_after' => 12]], 429)
                ->push(['ok' => false, 'description' => 'Bad Gateway'], 502),
        ]);

        $linkService = app(TelegramAccountLinkService::class);
        $tokenA = $linkService->issueVerificationToken($this->userA);
        app(TelegramCommandService::class)->handle('333001', '333001', '/start '.$tokenA['plain_token'], 'alice_tg');

        // Opt OUT of learning alerts while keeping executions ON.
        $this->actingAs($this->userA)
            ->post('/settings/telegram/preferences', [
                'notify_executions' => '1',
                'notify_system_alerts' => '1',
                // notify_learning_alerts omitted => false
            ])
            ->assertRedirect('/settings/telegram');

        $link = TelegramLink::query()->where('user_id', $this->userA->id)->firstOrFail();
        $this->assertTrue($link->notify_executions);
        $this->assertFalse($link->notify_learning_alerts);

        // Learning alert is skipped because user opted out of learning notifications.
        LearningAlert::query()->create([
            'user_id' => $this->userA->id,
            'alert_type' => 'LEARNING_INSIGHT',
            'dedup_key' => 'opted-out-insight',
            'severity' => 'LOW',
            'title' => 'Muted Insight',
            'message' => 'Should not send to Telegram.',
        ]);
        $this->assertSame(0, TelegramNotificationLog::query()->where('user_id', $this->userA->id)->count());

        // Execution notification sends cleanly (#1 Http::fake response 200).
        $portA = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $stock = Instrument::query()->create([
            'symbol' => 'SBIN',
            'exchange' => 'NSE',
            'name' => 'State Bank of India',
            'series' => 'EQ',
            'last_price' => 100.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        app(ManualPaperTradingEngine::class)->placeOrder($portA, [
            'instrument_id' => $stock->id,
            'side' => OrderSide::Buy->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 1,
            'stop_loss_price' => 94.00,
            'target_price' => 112.00,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $sentLog = TelegramNotificationLog::query()->where('user_id', $this->userA->id)->firstOrFail();
        $this->assertSame('SENT', $sentLog->status);
        $this->assertSame(200, $sentLog->http_status);

        // System alert (notify_system_alerts = true) dispatches & deduplicates cleanly (#2 Http::fake response 200).
        $sysAlert = LearningAlert::query()->create([
            'user_id' => $this->userA->id,
            'alert_type' => 'PROVIDER_DATA_UNAVAILABLE',
            'dedup_key' => 'sys-outage-1',
            'severity' => 'HIGH',
            'title' => 'Market Data Outage',
            'message' => 'Upstox quotes temporarily unavailable.',
        ]);
        $this->assertDatabaseHas('telegram_notification_logs', [
            'user_id' => $this->userA->id,
            'dedup_key' => 'tg:alert:'.$sysAlert->id,
            'status' => 'SENT',
        ]);

        // Rate limit 429 triggers retryable TelegramApiException & logs RETRYING safely (#3 Http::fake response).
        $retryLog = TelegramNotificationLog::query()->create([
            'user_id' => $this->userA->id,
            'telegram_link_id' => $link->id,
            'event_type' => 'PROVIDER_DATA_UNAVAILABLE',
            'dedup_key' => 'tg:test:429',
            'status' => 'QUEUED',
            'attempts' => 0,
            'message_preview' => 'Test rate limit handling',
        ]);

        $job = new SendTelegramNotificationJob($retryLog->id, 'Test rate limit handling');
        try {
            $job->handle(app(TelegramApiClient::class));
            $this->fail('Expected retryable TelegramApiException on HTTP 429.');
        } catch (TelegramApiException $e) {
            $this->assertTrue($e->isRateLimited);
            $this->assertTrue($e->isRetryable);
            $this->assertSame(12, $e->retryAfterSeconds);
        }

        $retryFresh = $retryLog->fresh();
        $this->assertSame('RETRYING', $retryFresh->status);
        $this->assertSame(429, $retryFresh->http_status);

        // Job failed() hook records FAILED cleanly and redacts bot token if an exception contains it.
        $job->failed(new TelegramApiException(
            'Transport error calling https://api.telegram.org/bottest-bot-token-123456:ABCdef/sendMessage',
            httpStatus: 502,
            isRetryable: true
        ));
        $failedFresh = $retryLog->fresh();
        $this->assertSame('FAILED', $failedFresh->status);
        $this->assertSame(502, $failedFresh->http_status);
        $this->assertStringNotContainsString('test-bot-token-123456:ABCdef', (string) $failedFresh->error_message);
        $this->assertStringContainsString('[REDACTED_BOT_TOKEN]', (string) $failedFresh->error_message);

        // ProcessTelegramWebhookUpdateJob also has retry config & redacts bot token on failed().
        $updateRow = TelegramWebhookUpdate::query()->create([
            'update_id' => 99001,
            'telegram_chat_id' => '333001',
            'telegram_user_id' => '333001',
            'processing_status' => 'RETRYING',
            'received_at' => Carbon::now(),
        ]);
        $webhookJob = new ProcessTelegramWebhookUpdateJob($updateRow->id);
        $this->assertSame(3, $webhookJob->tries);
        $webhookJob->failed(new TelegramApiException('Failure on test-bot-token-123456:ABCdef', 500, isRetryable: true));
        $this->assertSame('FAILED', $updateRow->fresh()->processing_status);
        $this->assertStringNotContainsString('test-bot-token-123456:ABCdef', (string) $updateRow->fresh()->error_message);
    }

    public function test_settings_ui_and_phase3_telegram_migration_rollback_safety(): void
    {
        $this->actingAs($this->userA)
            ->get('/settings/telegram')
            ->assertOk()
            ->assertSee('Telegram Alerts')
            ->assertSee('Generate Single-Use Link Token');

        $this->assertTrue(Schema::hasTable('telegram_links'));
        $this->assertTrue(Schema::hasTable('telegram_link_tokens'));
        $this->assertTrue(Schema::hasTable('telegram_webhook_updates'));
        $this->assertTrue(Schema::hasTable('telegram_notification_logs'));

        Artisan::call('migrate:rollback', [
            '--path' => 'database/migrations/2026_01_07_900001_phase_p3_telegram_integration.php',
        ]);
        $this->assertFalse(Schema::hasTable('telegram_links'));
        $this->assertFalse(Schema::hasTable('telegram_link_tokens'));
        $this->assertFalse(Schema::hasTable('telegram_webhook_updates'));
        $this->assertFalse(Schema::hasTable('telegram_notification_logs'));

        Artisan::call('migrate');
        $this->assertTrue(Schema::hasTable('telegram_links'));
        $this->assertTrue(Schema::hasTable('telegram_notification_logs'));
    }
}
