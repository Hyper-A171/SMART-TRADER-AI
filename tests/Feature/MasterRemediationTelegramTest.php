<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramNotificationJob;
use App\Models\LearningAlert;
use App\Models\PaperPortfolio;
use App\Models\TelegramLink;
use App\Models\TelegramNotificationLog;
use App\Models\User;
use App\Services\Telegram\TelegramApiClient;
use App\Services\Telegram\TelegramCommandService;
use App\Services\Telegram\TelegramNotificationService;
use App\Services\Trading\VirtualPortfolioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MasterRemediationTelegramTest extends TestCase
{
    use RefreshDatabase;

    public function test_recovery_stays_in_dashboard_even_for_pending_jobs_but_outage_alerts_still_send(): void
    {
        config(['telegram.enabled' => true, 'telegram.bot_token' => 'fake-test', 'queue.default' => 'sync']);
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        $user = User::factory()->create();
        $link = TelegramLink::query()->create([
            'user_id' => $user->id, 'telegram_chat_id' => '12345', 'telegram_user_id' => '12345',
            'verified_at' => now(), 'is_active' => true, 'notify_system_alerts' => true,
        ]);
        $recovery = LearningAlert::query()->create([
            'user_id' => $user->id, 'alert_type' => 'PROVIDER_DATA_RECOVERED', 'severity' => 'INFO',
            'dedup_key' => 'recovered-1', 'title' => 'Feed recovered', 'message' => 'Quote restored',
        ]);
        $service = app(TelegramNotificationService::class);
        $this->assertNull($service->dispatchForLearningAlert($recovery));
        $this->assertModelExists($recovery);
        $this->assertDatabaseCount('telegram_notification_logs', 0);

        $pending = TelegramNotificationLog::query()->create([
            'user_id' => $user->id, 'telegram_link_id' => $link->id, 'event_type' => $recovery->alert_type,
            'dedup_key' => 'old-recovery', 'status' => 'QUEUED', 'message_preview' => 'Quote restored',
        ]);
        (new SendTelegramNotificationJob($pending->id, 'Quote restored'))->handle(app(TelegramApiClient::class));
        $this->assertSame('SKIPPED', $pending->fresh()->status);
        Http::assertNothingSent();

        $warning = LearningAlert::query()->create([
            'user_id' => $user->id, 'alert_type' => 'PROVIDER_DATA_UNAVAILABLE', 'severity' => 'HIGH',
            'dedup_key' => 'outage-2', 'title' => 'Unmonitored position', 'message' => 'Quote unavailable',
        ]);
        $this->assertSame('SENT', $service->dispatchForLearningAlert($warning)?->fresh()->status);
        Http::assertSentCount(1);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([200, 'SENT'])]
    #[\PHPUnit\Framework\Attributes\TestWith([403, 'FAILED'])]
    public function test_delivery_check_uses_only_verified_chat_and_records_result(int $httpStatus, string $expected): void
    {
        config(['telegram.enabled' => true, 'telegram.bot_token' => 'fake-test', 'queue.default' => 'sync']);
        Http::fake(['*' => Http::response(['ok' => $httpStatus === 200, 'result' => ['message_id' => 1]], $httpStatus)]);
        $user = User::factory()->create();
        $this->actingAs($user)->post('/settings/telegram/test')->assertSessionHasErrors('telegram');
        Http::assertNothingSent();
        TelegramLink::query()->create([
            'user_id' => $user->id,
            'telegram_chat_id' => '777888999',
            'telegram_user_id' => '777888999',
            'is_active' => true,
            'verified_at' => now(),
        ]);
        $this->post('/settings/telegram/test', ['chat_id' => '123'])->assertSessionHasNoErrors();
        Http::assertSent(fn ($request): bool => $request['chat_id'] === '777888999');
        $this->assertDatabaseHas('telegram_notification_logs', [
            'user_id' => $user->id, 'event_type' => 'TEST_NOTIFICATION', 'status' => $expected, 'http_status' => $httpStatus,
        ]);
    }

    public function test_telegram_commands_support_portfolio_targeting_and_multi_portfolio_pause(): void
    {
        $portfolioService = app(VirtualPortfolioService::class);
        $user = User::factory()->create();
        $demo = $portfolioService->getOrCreateDefaultPortfolio($user);
        $live = PaperPortfolio::query()->create([
            'user_id' => $user->id,
            'name' => 'Live Market Paper Console',
            'starting_capital' => 1000.00,
            'available_cash' => 980.00,
            'reserved_cash' => 0.00,
            'invested_capital' => 0.00,
            'realised_pnl' => -20.00,
            'unrealised_pnl' => 0.00,
            'total_charges' => 1.50,
            'virtual_balance' => 980.00,
            'daily_realised_pnl' => -20.00,
            'daily_pnl_date' => now()->toDateString(),
            'max_daily_loss_pct' => 3.00,
            'risk_per_trade_pct' => 1.00,
            'is_active' => true,
            'is_paper_only' => true,
            'data_mode' => 'LIVE_MARKET_PAPER',
            'automation_enabled' => true,
            'automation_paused' => false,
        ]);

        TelegramLink::query()->create([
            'user_id' => $user->id,
            'telegram_chat_id' => '777888999',
            'telegram_user_id' => '777888999',
            'is_active' => true,
            'verified_at' => now(),
        ]);

        $cmdService = app(TelegramCommandService::class);

        $livePortfolioReply = $cmdService->handle('777888999', '777888999', '/portfolio live');
        $this->assertSame('PROCESSED', $livePortfolioReply['status']);
        $this->assertStringContainsString('LIVE_MARKET_PAPER', $livePortfolioReply['reply']);
        $this->assertStringContainsString('#'.$live->id, $livePortfolioReply['reply']);

        // Default status notices multiple portfolios exist.
        $statusReply = $cmdService->handle('777888999', '777888999', '/status');
        $this->assertStringContainsString('/status live', $statusReply['reply']);

        // /pause all pauses both user-owned portfolios cleanly.
        $pauseAllReply = $cmdService->handle('777888999', '777888999', '/pause all');
        $this->assertSame('PROCESSED', $pauseAllReply['status']);
        $this->assertTrue((bool) $demo->fresh()->automation_paused);
        $this->assertTrue((bool) $live->fresh()->automation_paused);
    }

    public function test_daily_telegram_summary_command_is_idempotent_and_respects_opt_in(): void
    {
        config([
            'telegram.enabled' => true,
            'telegram.bot_token' => '123456:fake-telegram-bot-token',
        ]);

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 99]], 200),
        ]);

        $optedInUser = User::factory()->create();
        $optedOutUser = User::factory()->create();
        $portfolioService = app(VirtualPortfolioService::class);
        $portfolioService->getOrCreateDefaultPortfolio($optedInUser);
        $portfolioService->getOrCreateDefaultPortfolio($optedOutUser);

        TelegramLink::query()->create([
            'user_id' => $optedInUser->id,
            'telegram_chat_id' => '100100100',
            'telegram_user_id' => '100100100',
            'is_active' => true,
            'notify_daily_summary' => true,
            'verified_at' => now(),
        ]);

        TelegramLink::query()->create([
            'user_id' => $optedOutUser->id,
            'telegram_chat_id' => '200200200',
            'telegram_user_id' => '200200200',
            'is_active' => true,
            'notify_daily_summary' => false,
            'verified_at' => now(),
        ]);

        $this->artisan('trading:telegram-daily-summary --date=2026-12-11')
            ->assertSuccessful();

        $this->assertSame(1, TelegramNotificationLog::query()->where('event_type', 'DAILY_PAPER_SUMMARY')->count());
        $log = TelegramNotificationLog::query()->where('event_type', 'DAILY_PAPER_SUMMARY')->firstOrFail();
        $this->assertSame('SENT', $log->status);
        $this->assertStringContainsString('Daily Paper Summary (2026-12-11 IST)', (string) $log->message_preview);

        // Re-running on same IST date must not double-send.
        $this->artisan('trading:telegram-daily-summary --date=2026-12-11')
            ->assertSuccessful();

        $this->assertSame(1, TelegramNotificationLog::query()->where('event_type', 'DAILY_PAPER_SUMMARY')->count());
    }

    public function test_settings_telegram_page_surfaces_delivery_failures(): void
    {
        $user = User::factory()->create();
        $link = TelegramLink::query()->create([
            'user_id' => $user->id,
            'telegram_chat_id' => '333444555',
            'telegram_user_id' => '333444555',
            'is_active' => true,
            'verified_at' => now(),
        ]);

        TelegramNotificationLog::query()->create([
            'user_id' => $user->id,
            'telegram_link_id' => $link->id,
            'event_type' => 'PAPER_ORDER_FILLED',
            'dedup_key' => 'tg:test:fail:1',
            'status' => 'FAILED',
            'attempts' => 1,
            'http_status' => 403,
            'message_preview' => 'Paper Order Filled',
            'error_message' => 'Forbidden: bot was blocked by the user',
        ]);

        $this->actingAs($user)
            ->get('/settings/telegram')
            ->assertOk()
            ->assertSee('Telegram Delivery Failure Detected')
            ->assertSee('Forbidden: bot was blocked by the user');
    }
}
