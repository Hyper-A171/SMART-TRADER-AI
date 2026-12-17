<?php

namespace Tests\Feature;

use App\Jobs\MonitorPaperPositionsJob;
use App\Models\Instrument;
use App\Models\LearningAlert;
use App\Models\MarketDataProviderConnection;
use App\Models\MarketDataSyncRun;
use App\Models\MarketQuote;
use App\Models\PaperPortfolio;
use App\Models\TelegramLink;
use App\Models\TelegramNotificationLog;
use App\Models\User;
use App\Services\MarketData\MarketDataValidationService;
use App\Services\Telegram\TelegramCommandService;
use App\Exceptions\PaperOrderRejectedException;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\PositionMonitoringStateService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PositionMonitoringReliabilityTest extends TestCase
{
    use RefreshDatabase;

    private PaperPortfolio $portfolio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-15 11:00:00', 'Asia/Kolkata'));
        Http::preventStrayRequests();
        config(['telegram.enabled' => false, 'trading.market_data.auto_sync_enabled' => false]);
        $this->assertFalse(config('trading.real_trading_enabled'));
        $this->portfolio = app(VirtualPortfolioService::class)->getOrCreateLiveMarketPaperPortfolio(User::factory()->admin()->create());
    }

    private function buy(string $symbol): MarketQuote
    {
        $stock = Instrument::query()->create([
            'symbol' => $symbol, 'exchange' => 'NSE', 'name' => $symbol,
            'is_demo_data' => false, 'is_active' => true, 'is_watchlist' => false,
            'provider_code' => 'upstox', 'provider_instrument_id' => 'NSE_EQ|'.$symbol, 'last_price' => 50,
        ]);
        $quote = MarketQuote::query()->create([
            'instrument_id' => $stock->id, 'provider_code' => 'upstox', 'data_source' => 'upstox',
            'last_price' => 90, 'exchange_timestamp' => now(), 'received_at' => now(),
            'freshness_status' => 'REALTIME', 'is_demo' => false,
        ]);
        app(ManualPaperTradingEngine::class)->placeOrder($this->portfolio->fresh(), [
            'instrument_id' => $stock->id, 'quantity' => 1, 'order_type' => 'MARKET',
            'side' => 'BUY', 'trading_style' => 'SWING', 'stop_loss_price' => 87, 'target_price' => 98,
        ]);

        return $quote;
    }

    private function tick(): void
    {
        app()->call([new MonitorPaperPositionsJob($this->portfolio->id), 'handle']);
    }

    public function test_calendar_year_protection_and_incident_lifecycle(): void
    {
        $q = $this->buy('YEARTEST');
        $service = app(PositionMonitoringStateService::class);
        $calendar = app(\App\Services\MarketData\ExchangeCalendarService::class);
        $day = Carbon::parse('2026-01-01 09:15:00', 'Asia/Kolkata');
        $sessions = 0;
        for (; $day->year === 2026; $day->addDay()) {
            $expected = $day->isWeekday() && ! isset(config('trading.nse_calendar.holidays')[$day->toDateString()]);
            $this->assertFalse($calendar->isMarketOpen($day->copy()->subSecond()));
            $this->assertSame($expected, $calendar->isMarketOpen($day), $day->toDateString());
            $this->assertFalse($calendar->isMarketOpen($day->copy()->setTime(15, 31)));
            $this->travelTo($day->copy()->utc());
            if (! $expected) {
                $this->assertSame('MARKET CLOSED', $service->snapshot($this->portfolio)[0]['status']);
                continue;
            }
            $sessions++;
            foreach ([0, 15, 30, 45] as $sec) {
                $this->travelTo($day->copy()->utc()->addSeconds($sec));
                $q->update(['exchange_timestamp' => now(), 'received_at' => now(), 'last_price' => 90]);
                if ($sec) {
                    $this->assertSame('AWAITING CHECK', $service->snapshot($this->portfolio)[0]['status']);
                }
                app()->call([new MonitorPaperPositionsJob($this->portfolio->id, false, null, 'year', true), 'handle']);
                $this->assertSame('HEALTHY', $service->snapshot($this->portfolio)[0]['status']);
            }
            $this->travel(31)->seconds();
            $q->update(['last_price' => 82]);
            $this->tick();
            $down = $service->snapshot($this->portfolio)[0];
            $this->assertSame('DELAYED', $down['status']);
            $this->assertFalse($down['sl_eligible']);
            $this->assertNotNull($down['incident']);
            $this->travel(90)->seconds();
            $this->tick();
            $stale = $service->snapshot($this->portfolio)[0];
            $this->assertSame('UNAVAILABLE', $stale['status']);
            $this->assertSame($down['incident'], $stale['incident']);
            $q->update(['exchange_timestamp' => now(), 'received_at' => now(), 'last_price' => 90]);
            $this->tick();
            $this->assertTrue($service->snapshot($this->portfolio)[0]['sl_eligible']);
        }
        $this->assertGreaterThan(230, $sessions);
        foreach (['PROVIDER_DATA_UNAVAILABLE', 'PROVIDER_DATA_RECOVERED'] as $event) {
            $this->assertSame($sessions, LearningAlert::where('alert_type', $event)->count());
        }
        $this->assertDatabaseCount('paper_trades', 0);
        $this->assertDatabaseCount('paper_orders', 1);
        Http::assertNothingSent();
    }

    public function test_worker_history_and_failed_monitor_do_not_claim_false_health(): void
    {
        $q = $this->buy('NHPC');
        $this->tick();
        $control = app(\App\Services\Trading\AutomationControlService::class);
        \App\Models\AutomationHeartbeat::create(['runner_key' => 'queue_worker', 'status' => 'OK', 'last_finished_at' => now()]);
        $failures = \Illuminate\Support\Facades\DB::table('failed_jobs');
        $failures->insert(['uuid' => 'old', 'connection' => 'database', 'queue' => 'default',
            'payload' => '{}', 'exception' => 'old', 'failed_at' => now()->subDay()]);
        $snapshot = $control->getAgentStatusSnapshot($this->portfolio);
        $this->assertSame('READY', $snapshot['worker_status']);
        $this->assertSame(1, $snapshot['queue_failed_jobs']);
        $this->assertSame(90.0, $snapshot['quotes'][$q->instrument_id]['price']);
        $failures->update(['failed_at' => now()]);
        \Illuminate\Support\Facades\Cache::put('paper-monitor:last:'.$this->portfolio->id, ['status' => 'FAILED']);
        $snapshot = $control->getAgentStatusSnapshot($this->portfolio);
        $this->assertSame('DEGRADED', $snapshot['worker_status']);
        $this->assertSame('MONITORING_INTERRUPTED', $snapshot['position_monitoring'][0]['status']);
        $this->assertFalse($snapshot['position_monitoring'][0]['target_eligible']);
        $this->tick();
        $q->update(['received_at' => now()->addSecond()]);
        $this->assertSame('UNAVAILABLE', $q->fresh()->currentFreshness());
    }

    public function test_failed_provider_request_and_late_worker_keep_one_incident(): void
    {
        $q = $this->buy('NHPC');
        $this->tick();
        config(['trading.market_data.auto_sync_enabled' => true]);
        MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox', 'display_name' => 'Upstox', 'auth_mode' => 'analytics_token',
            'owner_user_id' => $this->portfolio->user_id, 'is_enabled' => true, 'connection_status' => 'CONNECTED',
            'encrypted_credentials_json' => ['analytics_token' => 'fake-token'],
        ]);
        Http::fake(['https://api.upstox.com/*' => Http::response([], 401)]);
        $created = now()->timestamp;
        $this->travel(59)->seconds();
        $job = new MonitorPaperPositionsJob($this->portfolio->id);
        $queue = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $queue->shouldReceive('payload')->andReturn(['createdAt' => $created]);
        $queue->shouldReceive('attempts')->andReturn(2);
        $job->setJob($queue);
        app()->call([$job, 'handle']);
        $row = app(PositionMonitoringStateService::class)->snapshot($this->portfolio)[0];
        $this->assertSame(59, $row['job']['queue_delay_seconds']);
        $this->assertSame(2, $row['job']['attempt']);
        $this->assertFalse($row['target_eligible']);
        $this->assertSame('FAILED', MarketDataSyncRun::where('sync_type', 'QUOTES')->sole()->status);
        $this->tick();
        $this->assertSame(1, LearningAlert::where('alert_type', 'PROVIDER_DATA_UNAVAILABLE')->count());
        $this->assertDatabaseCount('paper_trades', 0);
        $this->assertSame('DELAYED', $q->fresh()->currentFreshness());
    }

    public function test_normal_and_fast_jobs_share_the_same_execution_lock(): void
    {
        $normal = new MonitorPaperPositionsJob($this->portfolio->id);
        $fast = new MonitorPaperPositionsJob($this->portfolio->id, false, null, null, true);
        $middleware = $normal->middleware()[0];
        $this->assertSame($middleware->getLockKey($normal), $fast->middleware()[0]->getLockKey($fast));
        $lock = \Illuminate\Support\Facades\Cache::lock($middleware->getLockKey($normal), 90);
        $this->assertTrue($lock->get());
        try {
            $fast->withFakeQueueInteractions();
            $fast->middleware()[0]->handle($fast, fn () => $this->fail('Overlapping job ran'));
            $fast->assertReleased();
        } finally {
            $lock->release();
        }
    }

    public static function ages(): array
    {
        return [[0, 'REALTIME'], [30, 'REALTIME'], [31, 'DELAYED'], [59, 'DELAYED'], [120, 'DELAYED'], [121, 'STALE'], [-1, 'UNAVAILABLE']];
    }

    #[DataProvider('ages')]
    public function test_ingestion_and_execution_agree(int $age, string $status): void
    {
        $q = $this->buy('NHPC');
        $stamp = now()->subSeconds($age);
        $check = app(MarketDataValidationService::class)->validateQuote('upstox', $q->instrument, [
            'last_price' => 90, 'exchange_timestamp' => $stamp->toIso8601String(),
        ]);
        $q->update(['exchange_timestamp' => $stamp]);
        $this->assertSame($status, $q->fresh()->currentFreshness());
        $this->assertSame($status !== 'UNAVAILABLE', $check['ok']);
        if ($check['ok']) {
            $this->assertSame($status, $check['freshness_status']);
        }
        $this->assertSame($status === 'REALTIME' ? 90.0 : 0.0,
            app(VirtualPortfolioService::class)->resolveMarketPrice($q->instrument, null, $this->portfolio));
    }

    public function test_outages_survive_read_receipts_and_repeated_jobs_and_do_not_leak_to_other_stocks(): void
    {
        $a = $this->buy('NHPC');
        $b = $this->buy('COALINDIA');
        config(['telegram.enabled' => true, 'telegram.bot_token' => 'fake-token', 'queue.default' => 'sync']);
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]])]);
        TelegramLink::query()->create([
            'user_id' => $this->portfolio->user_id, 'telegram_chat_id' => '101', 'telegram_user_id' => '101',
            'is_active' => true, 'verified_at' => now(), 'notify_system_alerts' => true,
        ]);
        $a->update(['exchange_timestamp' => now()->subMinutes(5), 'last_price' => 82]);
        $this->tick();
        $warning = LearningAlert::query()->where('alert_type', 'PROVIDER_DATA_UNAVAILABLE')->sole();
        $warning->update(['is_read' => true]);
        $this->tick();
        $this->assertDatabaseCount('paper_trades', 0);
        $this->assertDatabaseCount('paper_orders', 2);
        $this->assertDatabaseHas('position_monitoring_states', ['instrument_id' => $a->instrument_id, 'consecutive_failures' => 2]);
        $this->assertDatabaseHas('position_monitoring_states', ['instrument_id' => $b->instrument_id, 'status' => 'HEALTHY']);
        $a->update(['exchange_timestamp' => now(), 'last_price' => 91]);
        $this->tick();
        $this->tick();
        $recovery = LearningAlert::query()->where('alert_type', 'PROVIDER_DATA_RECOVERED')->sole();
        $this->assertSame('PAPER', $recovery->context_json['execution_mode']);
        $this->assertSame('upstox', $recovery->context_json['provider_code']);
        $this->assertSame($warning->context_json['incident_id'], $recovery->context_json['incident_id']);
        $rows = collect(app(PositionMonitoringStateService::class)->snapshot($this->portfolio))->keyBy('symbol');
        $this->actingAs($this->portfolio->user)->get('/dashboard?portfolio_id='.$this->portfolio->id)
            ->assertOk()->assertSee('Position monitoring')->assertSee('Last recovery')->assertSee('feedHealthRows');
        $this->assertSame('HEALTHY', $rows['NHPC']['status']);
        $this->assertNotNull($rows['NHPC']['recovered']);
        $this->assertNull($rows['COALINDIA']['recovered']);
        $this->assertSame(1, TelegramNotificationLog::query()->where('event_type', 'PROVIDER_DATA_UNAVAILABLE')->count());
        Http::assertSentCount(1);
        $this->assertDatabaseMissing('telegram_notification_logs', ['event_type' => 'PROVIDER_DATA_RECOVERED']);
        $b->update(['received_at' => now()->subMinutes(5)]);
        $this->tick();
        $reply = app(TelegramCommandService::class)->handle('101', '101', '/alerts')['reply'];
        $this->assertStringContainsString('COALINDIA', $reply);
        $this->assertStringNotContainsString('NHPC', $reply);
        Http::assertSentCount(2);
        $a->update(['received_at' => now()->subMinutes(5)]);
        $this->tick();
        $this->tick();
        Http::assertSentCount(3);
    }

    public function test_fast_protection_runs_without_a_queue_consumer_and_skips_watchlist_only_symbols(): void
    {
        $quote = $this->buy('NHPC');
        Instrument::create(['symbol' => 'OTHER', 'name' => 'Other', 'exchange' => 'NSE', 'is_watchlist' => true,
            'is_active' => true, 'last_price' => 100, 'provider_instrument_id' => 'NSE_EQ|OTHER']);
        $this->assertFalse(config('trading.market_data.fast_protection'));
        config(['trading.market_data.auto_sync_enabled' => true, 'trading.market_data.fast_protection' => true, 'queue.default' => 'database']);
        $this->assertTrue(config('trading.market_data.fast_protection'));
        MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox', 'display_name' => 'Upstox', 'auth_mode' => 'analytics_token',
            'owner_user_id' => $this->portfolio->user_id, 'is_enabled' => true, 'connection_status' => 'CONNECTED',
            'encrypted_credentials_json' => ['analytics_token' => 'fake-token'],
        ]);
        Http::fake(fn () => Http::response(['status' => 'success', 'data' => [
            'NSE_EQ:NHPC' => ['instrument_token' => 'NSE_EQ|NHPC', 'last_price' => 91, 'timestamp' => now()->toIso8601String(), 'volume' => 30],
        ]]));
        $cycle = app(\App\Services\Trading\PaperProtectionCycle::class);
        $cycle->run();
        Http::assertNothingSent();
        foreach ([15, 30, 45] as $second) {
            $this->travel(15)->seconds();
            $cycle->run();
            $row = app(PositionMonitoringStateService::class)->snapshot($this->portfolio)[0];
            $this->assertSame('HEALTHY', $row['status']);
            $this->assertTrue($row['sl_eligible']);
            $this->assertSame($second, $quote->fresh()->received_at->second);
        }
        $this->assertSame([1, 1, 1], MarketDataSyncRun::where('sync_type', 'QUOTES')->get()
            ->map(fn ($run) => $run->summary_json['requested'])->all());
        config(['trading.market_data.fast_protection' => false]);
        $cycle->run();
        config(['trading.market_data.fast_protection' => true]);
        $this->travel(6)->hours();
        $cycle->run();
        Http::assertSentCount(3);
        $this->assertDatabaseCount('paper_orders', 1);
        $this->assertDatabaseCount('paper_trades', 0);
    }

    public function test_quote_sync_covers_off_watchlist_positions_and_reports_missing_symbols(): void
    {
        $a = $this->buy('NHPC');
        $b = $this->buy('COALINDIA');
        config(['trading.market_data.auto_sync_enabled' => true]);
        MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox', 'display_name' => 'Upstox', 'auth_mode' => 'analytics_token',
            'owner_user_id' => $this->portfolio->user_id, 'is_enabled' => true, 'connection_status' => 'CONNECTED',
            'encrypted_credentials_json' => ['analytics_token' => 'fake-token'],
        ]);
        $this->travel(61)->seconds();
        Http::fake(['https://api.upstox.com/*' => Http::response(['status' => 'success', 'data' => [
            'NSE_EQ:NHPC' => ['instrument_token' => 'NSE_EQ|NHPC', 'last_price' => 91, 'timestamp' => now()->toIso8601String(), 'volume' => 30],
        ]])]);
        $this->tick();
        $this->tick();
        Http::assertSentCount(1);
        $run = MarketDataSyncRun::query()->where('sync_type', 'QUOTES')->sole();
        $this->assertSame('PARTIAL', $run->status);
        $this->assertSame(2, $run->summary_json['requested']);
        $this->assertContains('COALINDIA', $run->summary_json['missing']);
        $this->assertContains('open_price', $run->summary_json['missing_optional_fields']['NHPC']);
        $this->assertSame('REALTIME', $a->fresh()->currentFreshness());
        $this->assertSame('DELAYED', $b->fresh()->currentFreshness());
        $this->assertSame(1, LearningAlert::query()->where('alert_type', 'PROVIDER_DATA_UNAVAILABLE')->count());
    }

    public function test_duplicate_job_after_recovery_cannot_send_queued_outage(): void
    {
        $q = $this->buy('NHPC');
        config(['telegram.enabled' => true, 'queue.default' => 'database']);
        TelegramLink::query()->create([
            'user_id' => $this->portfolio->user_id, 'telegram_chat_id' => '101', 'telegram_user_id' => '101',
            'is_active' => true, 'verified_at' => now(), 'notify_system_alerts' => true,
        ]);
        $q->update(['received_at' => now()->subSeconds(45)]);
        $this->tick();
        $this->tick();
        $log = TelegramNotificationLog::query()->where('event_type', 'PROVIDER_DATA_UNAVAILABLE')->sole();
        $this->assertSame('QUEUED', $log->status);
        $q->update(['received_at' => now()]);
        $this->tick();
        $job = new \App\Jobs\SendTelegramNotificationJob($log->id, $log->message_preview);
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        $this->assertSame('SKIPPED', $log->fresh()->status);
        $this->assertSame(0, $log->fresh()->attempts);
        $this->assertDatabaseCount('telegram_notification_logs', 1);
    }

    public function test_pending_monitoring_migration_does_not_break_dashboard_or_protective_checks(): void
    {
        $quote = $this->buy('NHPC');
        $this->actingAs($this->portfolio->user);
        $query = '?portfolio_id='.$this->portfolio->id;
        Schema::rename('position_monitoring_states', 'pending_monitoring_states');
        try {
            $this->get('/dashboard'.$query)->assertOk()->assertSee('Monitoring history unavailable');
            $this->getJson('/automation/status'.$query)->assertOk()
                ->assertJsonPath('position_monitoring.0.status', 'HISTORY UNAVAILABLE');
            $quote->update(['exchange_timestamp' => now()->subMinutes(5), 'last_price' => 82]);
            $this->tick();
            $this->tick();
            $this->assertDatabaseCount('paper_trades', 0);
            $this->assertSame(1, LearningAlert::where('alert_type', 'PROVIDER_DATA_UNAVAILABLE')->count());
        } finally {
            Schema::rename('pending_monitoring_states', 'position_monitoring_states');
        }
        $this->tick();
        $this->assertSame(1, LearningAlert::where('alert_type', 'PROVIDER_DATA_UNAVAILABLE')->count());
        $quote->update(['exchange_timestamp' => now()]);
        $this->tick();
        $this->assertDatabaseCount('paper_trades', 1);
        $this->assertSame(1, LearningAlert::where('alert_type', 'PROVIDER_DATA_RECOVERED')->count());
    }

    public function test_withdrawn_target_signal_cannot_close_a_position(): void
    {
        $quote = $this->buy('NHPC');
        try {
            app(ManualPaperTradingEngine::class)->placeOrder($this->portfolio->fresh(), [
                'instrument_id' => $quote->instrument_id, 'side' => 'SELL', 'quantity' => 1,
                'order_type' => 'MARKET', 'trading_style' => 'SWING', 'exit_reason' => 'TARGET',
            ]);
            $this->fail('The price no longer meets the target.');
        } catch (PaperOrderRejectedException $ex) {
            $this->assertStringContainsString('Protective exit', $ex->getMessage());
        }
        $this->assertDatabaseCount('paper_trades', 0);
        $this->assertDatabaseCount('paper_orders', 1);
    }

    public function test_incomplete_or_invalid_candle_cannot_enter_strategy_feed(): void
    {
        $quote = $this->buy('NHPC');
        $bar = ['candle_time' => '2026-12-15 09:15:00', 'open' => 90, 'high' => 91, 'low' => 89, 'close' => 90];
        $validator = app(MarketDataValidationService::class);
        foreach ([$bar, $bar + ['volume' => -0.5], array_replace($bar, ['volume' => 1, 'low' => 92])] as $invalid) {
            $result = $validator->validateCandles('upstox', $quote->instrument, '15m', [$invalid]);
            $this->assertSame([], $result['valid']);
            $this->assertSame(1, $result['rejected']);
        }
    }

    public function test_market_closed_and_weekend_do_not_create_outages_or_fill_exits(): void
    {
        $a = $this->buy('NHPC');
        $a->update(['last_price' => 70]);
        foreach (['2026-12-15 15:30', '2026-12-19 11:00', '2026-12-25 11:00'] as $date) {
            $this->travelTo(Carbon::parse($date, 'Asia/Kolkata'));
            $this->tick();
            $this->assertSame('MARKET CLOSED', app(PositionMonitoringStateService::class)->snapshot($this->portfolio)[0]['status']);
        }
        $this->assertDatabaseCount('paper_trades', 0);
        $this->assertDatabaseMissing('learning_alerts', ['alert_type' => 'PROVIDER_DATA_UNAVAILABLE']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([82, 'STOP_LOSS'])]
    #[\PHPUnit\Framework\Attributes\TestWith([99, 'TARGET'])]
    public function test_exit_requires_a_fresh_quote(int $price, string $reason): void
    {
        $a = $this->buy('NHPC');
        $a->update(['exchange_timestamp' => now()->subSeconds(31), 'last_price' => $price]);
        $this->tick();
        $this->assertDatabaseCount('paper_trades', 0);
        $a->update(['exchange_timestamp' => now()]);
        $this->tick();
        $this->tick();
        $this->assertDatabaseCount('paper_trades', 1);
        $this->assertDatabaseHas('paper_trades', ['exit_reason' => $reason, 'data_mode' => 'LIVE_MARKET_PAPER']);
    }
}
