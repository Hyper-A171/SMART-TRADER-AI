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
use App\Models\PaperTrade;
use App\Models\TelegramLink;
use App\Models\TelegramLinkToken;
use App\Models\TelegramNotificationLog;
use App\Models\TelegramWebhookUpdate;
use App\Models\User;
use App\Services\Telegram\TelegramAccountLinkService;
use App\Services\Telegram\TelegramApiClient;
use App\Services\Telegram\TelegramCommandService;
use App\Services\Telegram\TelegramWebhookRegistrationService;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;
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

    public function test_database_queue_worker_processes_telegram_webhook_commands_sell_trade_notifications_and_api_diagnostics(): void
    {
        Config::set('queue.default', 'database');

        Http::fake([
            'https://api.telegram.org/*/getMe' => Http::response([
                'ok' => true,
                'result' => ['id' => 9272331509, 'is_bot' => true, 'first_name' => 'Smart Trader AI', 'username' => 'SmartTraderTestBot'],
            ], 200),
            'https://api.telegram.org/*/getWebhookInfo' => Http::response([
                'ok' => true,
                'result' => ['url' => 'https://example.test/api/webhooks/telegram', 'has_custom_certificate' => false, 'pending_update_count' => 0],
            ], 200),
            'https://api.telegram.org/*/setWebhook' => Http::response([
                'ok' => true,
                'result' => true,
                'description' => 'Webhook was set',
            ], 200),
            'https://api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 900],
            ], 200),
        ]);

        // 1. Verify Bot API getMe, getWebhookInfo, HTTPS validation on setWebhook, and artisan check command.
        $client = app(TelegramApiClient::class);
        $me = $client->getMe();
        $this->assertTrue($me['is_bot']);
        $this->assertSame('SmartTraderTestBot', $me['username']);

        $wh = $client->getWebhookInfo();
        $this->assertTrue($wh['has_webhook_url']);
        $this->assertSame('https', $wh['webhook_scheme']);
        $this->assertSame('example.test', $wh['webhook_host']);

        $setOk = $client->setWebhook('https://example.test/api/webhooks/telegram', 'tg-webhook-secret-xyz987');
        $this->assertTrue($setOk['ok']);

        $this->artisan('trading:telegram-check')
            ->expectsOutputToContain('api.getMe=OK')
            ->expectsOutputToContain('api.getWebhookInfo=OK')
            ->assertExitCode(0);

        try {
            $client->setWebhook('http://localhost:8000/api/webhooks/telegram', 'tg-webhook-secret-xyz987');
            $this->fail('Expected non-HTTPS URL to be rejected.');
        } catch (TelegramApiException $e) {
            $this->assertStringContainsString('HTTPS', $e->getMessage());
        }

        // 2. End-to-end /start linking + queued BUY / SELL / completed PaperTrade + /status /portfolio /positions /alerts /pause via real database queue worker.
        $issued = app(TelegramAccountLinkService::class)->issueVerificationToken($this->userA);

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'tg-webhook-secret-xyz987')
            ->postJson('/api/webhooks/telegram', [
                'update_id' => 88001,
                'message' => [
                    'message_id' => 1,
                    'from' => ['id' => 444001, 'username' => 'alice_q'],
                    'chat' => ['id' => 444001, 'type' => 'private'],
                    'text' => '/start '.$issued['plain_token'],
                ],
            ])
            ->assertOk()
            ->assertJson(['status' => 'QUEUED']);

        $this->assertSame(1, DB::table('jobs')->count());
        Artisan::call('queue:work', ['--stop-when-empty' => true]);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertDatabaseHas('telegram_webhook_updates', ['update_id' => 88001, 'processing_status' => 'PROCESSED', 'user_id' => $this->userA->id]);

        $portA = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($this->userA);
        $stock = Instrument::query()->create([
            'symbol' => 'HDFCBANK',
            'exchange' => 'NSE',
            'name' => 'HDFC Bank',
            'series' => 'EQ',
            'last_price' => 100.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        // BUY fill + SELL fill / closed PaperTrade both dispatch SendTelegramNotificationJob onto database queue.
        $engine = app(ManualPaperTradingEngine::class);
        $engine->placeOrder($portA, [
            'instrument_id' => $stock->id,
            'side' => OrderSide::Buy->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 1,
            'stop_loss_price' => 94.00,
            'target_price' => 112.00,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $stock->update(['last_price' => 105.00]);
        $engine->placeOrder($portA->fresh(), [
            'instrument_id' => $stock->id,
            'side' => OrderSide::Sell->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 1,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $trade = PaperTrade::query()->where('portfolio_id', $portA->id)->firstOrFail();
        $buyPreview = TelegramNotificationLog::query()->where('event_type', 'PAPER_ORDER_FILLED')->firstOrFail()->message_preview;
        $sellPreview = TelegramNotificationLog::query()->where('dedup_key', 'tg:trade:'.$trade->id)->firstOrFail()->message_preview;
        $this->assertStringContainsString('Stop loss: INR 94.00', $buyPreview);
        $this->assertStringContainsString('Target: INR 112.00', $buyPreview);
        $this->assertStringContainsString(sprintf('Gross: INR %.2f', $trade->gross_pnl), $sellPreview);
        $this->assertStringContainsString(sprintf('%.2f', $trade->net_pnl), $sellPreview);
        $this->assertDatabaseHas('telegram_notification_logs', [
            'user_id' => $this->userA->id,
            'event_type' => 'PAPER_ORDER_FILLED',
            'status' => 'QUEUED',
        ]);
        $this->assertDatabaseHas('telegram_notification_logs', [
            'user_id' => $this->userA->id,
            'event_type' => 'PAPER_TRADE_CLOSED',
            'dedup_key' => 'tg:trade:'.$trade->id,
            'status' => 'QUEUED',
        ]);

        $this->assertGreaterThanOrEqual(2, DB::table('jobs')->count());
        Artisan::call('queue:work', ['--stop-when-empty' => true]);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertDatabaseHas('telegram_notification_logs', [
            'user_id' => $this->userA->id,
            'event_type' => 'PAPER_TRADE_CLOSED',
            'dedup_key' => 'tg:trade:'.$trade->id,
            'status' => 'SENT',
        ]);

        foreach ([88002 => '/status', 88003 => '/portfolio', 88004 => '/positions', 88005 => '/alerts', 88006 => '/pause'] as $updId => $cmdText) {
            $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'tg-webhook-secret-xyz987')
                ->postJson('/api/webhooks/telegram', [
                    'update_id' => $updId,
                    'message' => [
                        'message_id' => $updId,
                        'from' => ['id' => 444001, 'username' => 'alice_q'],
                        'chat' => ['id' => 444001, 'type' => 'private'],
                        'text' => $cmdText,
                    ],
                ])
                ->assertOk();
        }
        Artisan::call('queue:work', ['--stop-when-empty' => true]);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertTrue((bool) $portA->fresh()->automation_paused);
        foreach ([88002, 88003, 88004, 88005, 88006] as $updId) {
            $this->assertDatabaseHas('telegram_webhook_updates', ['update_id' => $updId, 'processing_status' => 'PROCESSED']);
        }
    }

    public function test_automatic_local_webhook_registration_blocks_until_migrations_queue_and_non_prod_gates_pass(): void
    {
        Config::set('queue.default', 'database');

        Http::fake([
            'https://api.telegram.org/*/setWebhook' => Http::response([
                'ok' => true,
                'result' => true,
                'description' => 'Webhook was set',
            ], 200),
            'https://api.telegram.org/*/getWebhookInfo' => Http::response([
                'ok' => true,
                'result' => [
                    'url' => 'https://local-tunnel.trycloudflare.com/api/webhooks/telegram',
                    'has_custom_certificate' => false,
                    'pending_update_count' => 0,
                ],
            ], 200),
        ]);

        // 1. Blocked while database queue worker has NOT executed a verified diagnostic job yet.
        $this->artisan('trading:telegram-register-local', ['--url' => 'https://local-tunnel.trycloudflare.com'])
            ->expectsOutputToContain('BLOCKED')
            ->assertExitCode(1);
        Http::assertNothingSent();

        // 2. Verify queue worker via real database queue.
        Artisan::call('trading:queue-diagnostic');
        Artisan::call('queue:work', ['--stop-when-empty' => true]);

        // 3. Blocked when production domain, localhost, or production environment is used.
        $service = app(TelegramWebhookRegistrationService::class);

        $prodDomain = $service->registerIfReady('https://sta.techdwar.com/api/webhooks/telegram');
        $this->assertFalse($prodDomain['registered']);
        $this->assertSame('BLOCKED', $prodDomain['status']);

        $localhostBlock = $service->registerIfReady('https://127.0.0.1/api/webhooks/telegram');
        $this->assertFalse($localhostBlock['registered']);
        $this->assertSame('BLOCKED', $localhostBlock['status']);

        Config::set('app.env', 'production');
        try {
            $prodEnvBlock = $service->registerIfReady('https://local-tunnel.trycloudflare.com');
            $this->assertFalse($prodEnvBlock['registered']);
            $this->assertSame('BLOCKED', $prodEnvBlock['status']);
        } finally {
            Config::set('app.env', 'testing');
        }

        // 4. Blocked if pending migration exists (rolling back Phase 3 migration temporarily).
        Artisan::call('migrate:rollback', [
            '--path' => 'database/migrations/2026_01_07_900001_phase_p3_telegram_integration.php',
        ]);
        $pendingMig = $service->registerIfReady('https://local-tunnel.trycloudflare.com');
        $this->assertFalse($pendingMig['registered']);
        $this->assertSame('BLOCKED', $pendingMig['status']);
        Artisan::call('migrate');

        Http::assertNothingSent();

        // 5. Dry-run succeeds once all readiness gates pass without invoking setWebhook.
        $this->artisan('trading:telegram-register-local', [
            '--url' => 'https://local-tunnel.trycloudflare.com',
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('DRY RUN PASSED')
            ->assertExitCode(0);
        Http::assertNothingSent();

        // 6. Real local registration runs ONLY after all readiness gates pass and never leaks secrets.
        $this->artisan('trading:telegram-register-local', [
            '--url' => 'https://local-tunnel.trycloudflare.com',
        ])
            ->expectsOutputToContain('Webhook REGISTERED on https://local-tunnel.trycloudflare.com/api/webhooks/telegram')
            ->doesntExpectOutputToContain('test-bot-token-123456:ABCdef')
            ->doesntExpectOutputToContain('tg-webhook-secret-xyz987')
            ->assertExitCode(0);

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/setWebhook')
                && $request['url'] === 'https://local-tunnel.trycloudflare.com/api/webhooks/telegram'
                && $request['secret_token'] === 'tg-webhook-secret-xyz987';
        });
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/getWebhookInfo'));
    }

    public function test_production_opt_in_auto_sync_is_idempotent_self_healing_and_admin_protected(): void
    {
        Config::set('queue.default', 'database');

        // 1. Default TELEGRAM_AUTO_REGISTER_WEBHOOK=false skips cleanly with zero HTTP calls.
        $mockWebhookUrl = 'https://sta.techdwar.com/api/webhooks/telegram';
        Http::fake(function ($request) use (&$mockWebhookUrl) {
            if (str_contains($request->url(), '/setWebhook')) {
                $mockWebhookUrl = (string) ($request['url'] ?? '');

                return Http::response(['ok' => true, 'result' => true, 'description' => 'Webhook was set'], 200);
            }

            if (str_contains($request->url(), '/getWebhookInfo')) {
                return Http::response([
                    'ok' => true,
                    'result' => [
                        'url' => $mockWebhookUrl,
                        'has_custom_certificate' => false,
                        'pending_update_count' => 0,
                    ],
                ], 200);
            }

            return Http::response(['ok' => true], 200);
        });

        Config::set('telegram.auto_register_enabled', false);
        $this->artisan('trading:telegram-sync')->assertExitCode(0);
        Http::assertNothingSent();

        // 2. Non-admin users cannot trigger manual webhook sync via HTTP.
        $this->actingAs($this->userA)
            ->post('/settings/telegram/webhook-sync')
            ->assertStatus(403);

        // 3. Scheduler includes the hourly auto-sync guard command cleanly.
        $events = collect(Schedule::events())->pluck('command')->implode(' | ');
        $this->assertStringContainsString('trading:telegram-sync', $events);

        // 4. Verify opted-in production auto-sync: blocks if APP_DEBUG=true, ALREADY_SYNCED avoids redundant setWebhook, self-heals when url=''
        Artisan::call('trading:queue-diagnostic');
        Artisan::call('queue:work', ['--stop-when-empty' => true]);

        Config::set('app.env', 'production');
        Config::set('app.url', 'https://sta.techdwar.com');
        Config::set('telegram.auto_register_enabled', true);
        Config::set('telegram.allow_production_webhook_registration', true);

        try {
            Config::set('app.debug', true);
            $debugBlocked = app(TelegramWebhookRegistrationService::class)->ensureWebhookSynced(allowProduction: true);
            $this->assertSame('BLOCKED', $debugBlocked['status']);

            Config::set('app.debug', false);

            // Already synced -> zero setWebhook calls.
            $alreadySynced = app(TelegramWebhookRegistrationService::class)->ensureWebhookSynced(allowProduction: true);
            $this->assertSame('ALREADY_SYNCED', $alreadySynced['status']);
            Http::assertNotSent(fn ($req): bool => str_contains($req->url(), '/setWebhook'));

            // Webhook missing on Telegram -> self-heals automatically via trading:telegram-sync.
            $mockWebhookUrl = '';
            $this->artisan('trading:telegram-sync')
                ->expectsOutputToContain('Telegram webhook sync status: REGISTERED')
                ->assertExitCode(0);

            Http::assertSent(fn ($req): bool => str_contains($req->url(), '/setWebhook')
                && $req['url'] === 'https://sta.techdwar.com/api/webhooks/telegram'
                && $req['secret_token'] === 'tg-webhook-secret-xyz987');
        } finally {
            Config::set('app.env', 'testing');
            Config::set('app.debug', false);
        }
    }

    public function test_database_queue_worker_retries_and_exhausts_failed_telegram_notification_with_redaction(): void
    {
        Config::set('queue.default', 'database');

        $token = 'test-bot-token-123456:ABCdef';
        Http::fake([
            'https://api.telegram.org/*' => Http::sequence()
                ->push(['ok' => false, 'description' => 'Bad Gateway'], 502)
                ->push(['ok' => false, 'description' => 'Gateway Timeout'], 504)
                ->push(['ok' => false, 'description' => 'Service Unavailable https://api.telegram.org/bot'.$token.'/sendMessage'], 503),
        ]);

        $linkService = app(TelegramAccountLinkService::class);
        $issued = $linkService->issueVerificationToken($this->userA);
        app(TelegramCommandService::class)->handle('777001', '777001', '/start '.$issued['plain_token'], 'alice_retry');

        $link = TelegramLink::query()->where('user_id', $this->userA->id)->firstOrFail();
        $log = TelegramNotificationLog::query()->create([
            'user_id' => $this->userA->id,
            'telegram_link_id' => $link->id,
            'event_type' => 'PROVIDER_DATA_UNAVAILABLE',
            'dedup_key' => 'tg:worker-retry:exhaust',
            'status' => 'QUEUED',
            'attempts' => 0,
            'message_preview' => 'Worker retry test alert',
        ]);

        $baseNow = Carbon::now();
        Carbon::setTestNow($baseNow);
        try {
            SendTelegramNotificationJob::dispatch($log->id, 'Worker retry test alert');
            $this->assertSame(1, DB::table('jobs')->count());

            // Advance Carbon test clock past backoff [5, 15, 45] across 3 real database worker attempts until exhausted.
            for ($step = 0; $step < 3; $step++) {
                Carbon::setTestNow($baseNow->copy()->addMinutes($step));
                Artisan::call('queue:work', [
                    '--once' => true,
                    '--tries' => 3,
                ]);
            }
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());

        $fresh = $log->fresh();
        $this->assertSame('FAILED', $fresh->status);
        $this->assertSame(3, $fresh->attempts);
        $this->assertSame(503, $fresh->http_status);
        $this->assertStringNotContainsString($token, (string) $fresh->error_message);
        $this->assertStringContainsString('[REDACTED_BOT_TOKEN]', (string) $fresh->error_message);
    }
}
