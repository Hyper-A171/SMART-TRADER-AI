<?php

namespace Tests\Feature;

use App\Models\MarketDataProviderConnection;
use App\Models\PaperPortfolio;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Services\MarketData\MarketDataProviderManager;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProjectContractsTest extends TestCase
{
    use RefreshDatabase;

    public function test_market_management_denies_non_admin_and_rejects_real_mode(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $this->actingAs($user);
        $i = \App\Models\Instrument::create(['exchange' => 'NSE', 'symbol' => 'TEST', 'name' => 'TEST', 'last_price' => 20]);
        foreach (['redirect', 'callback'] as $action) {
            $this->get('/market-data/oauth/'.$action)->assertForbidden();
        }
        foreach (['disconnect', 'test', 'sync-instruments', 'backfill', 'retry-failed-backfill', 'refresh-quotes'] as $action) {
            $this->post('/market-data/connections/'.$action)->assertForbidden();
        }
        $this->post('/market-data/watchlist/'.$i->id.'/toggle')->assertForbidden();
        $this->post('/tradingview/test-webhook')->assertForbidden();
        $this->post('/automation/simulation-mode', ['data_mode' => 'REAL'])->assertSessionHasErrors('data_mode');
        $link = \App\Models\TelegramLink::create(['user_id' => $user->id, 'telegram_chat_id' => '101',
            'telegram_user_id' => '101', 'is_active' => true, 'verified_at' => now()]);
        $reply = app(\App\Services\Telegram\TelegramCommandService::class)->handle('101', '101', '/help');
        $this->assertStringContainsString('PAPER ONLY', $reply['reply']);
        $this->post('/settings/telegram/unlink')->assertRedirect();
        $this->assertFalse((bool) $link->fresh()?->is_active);
        Http::assertNothingSent();
    }

    public function test_diagnostics_and_failure_paths_are_isolated(): void
    {
        $this->artisan('trading:concurrency-worker')->assertFailed();
        $this->artisan('trading:verify-mysql-migration', ['--offline' => true])
            ->expectsOutput('MySQL connectivity not verified (offline).')->assertSuccessful();
        $p = app(\App\Services\Trading\VirtualPortfolioService::class)->getOrCreateDefaultPortfolio(User::factory()->create());
        $this->assertNull(app(\App\Services\MarketData\MarketDataService::class)->advanceReplayClock($p));
        (new \App\Jobs\MonitorPaperPositionsJob($p->id))->failed(new \RuntimeException('fixture'));
        $this->assertDatabaseHas('automation_logs', ['portfolio_id' => $p->id, 'decision' => 'ERROR']);
        (new \App\Jobs\ProcessTradingViewSignalJob(999))->failed(new \RuntimeException('fixture'));
        $this->assertDatabaseCount(\App\Models\TradingViewWebhookEvent::class, 0);
        $this->assertDatabaseCount('paper_orders', 0);
    }

    public function test_candle_clock_and_experimental_strategy_do_not_create_orders(): void
    {
        $bar = new \App\Models\MarketCandle(['candle_end_time' => '2026-12-15 10:30:00']);
        $this->assertSame('05:00', $bar->candleEndTimeUtc()->format('H:i'));
        $close = app(\App\Services\MarketData\ExchangeCalendarService::class)
            ->nextTradingSessionClose(now('Asia/Kolkata')->setDate(2026, 12, 18)->setTime(16, 0));
        $this->assertSame('2026-12-21 15:30', $close->format('Y-m-d H:i'));
        $this->seed(\Database\Seeders\TradingStrategySeeder::class);
        $s = \App\Models\TradingStrategy::where('code', 'SMA_ADX_BREAKOUT')->firstOrFail();
        $bars = array_fill(0, 80, ['open' => 90, 'close' => 90, 'high' => 91, 'low' => 89, 'volume' => 1000]);
        $signal = app(\App\Services\Strategy\StrategySignalEvaluator::class)->evaluate($s, $bars);
        $this->assertNotSame('BUY', $signal['action']);
        $this->assertDatabaseCount('paper_orders', 0);
    }

    public function test_model_relations_resolve_against_migrated_tables(): void
    {
        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');
            $reflection = new \ReflectionClass($class);
            if (! $reflection->isInstantiable()) {
                continue;
            }
            $model = new $class;
            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                $type = $method->getReturnType();
                if ($method->class !== $class || ! $type instanceof \ReflectionNamedType
                    || ! is_a($type->getName(), Relation::class, true)) {
                    continue;
                }
                $relation = $method->invoke($model);
                $this->assertTrue(Schema::hasTable($relation->getRelated()->getTable()), $class.'::'.$method->name);
                $this->assertSame(0, $relation->getQuery()->limit(1)->get()->count(), $class.'::'.$method->name);
            }
        }
    }

    public function test_provider_contracts_do_not_supply_tradable_prices_for_unknown_instruments(): void
    {
        Http::preventStrayRequests();
        $manager = app(MarketDataProviderManager::class);
        $conn = new MarketDataProviderConnection;
        foreach ($manager->availableProviders() as $code => $name) {
            $provider = $manager->provider($code);
            $this->assertSame($code, $provider->providerCode());
            $this->assertTrue($provider->capabilities()['is_read_only_market_data']);
            $this->assertIsArray($provider->getProviderHealth($conn));
            $this->assertIsArray($provider->subscribeMarketUpdates($conn, []));
            if ($code === 'upstox') {
                config(['trading.market_data.upstox.client_id' => '']);
                $this->assertNull($provider->authorizationUrl($conn, 'test', ''));
                $this->assertFalse($provider->getInstrumentDetails($conn, 'UNKNOWN')['ok']);
                $this->assertFalse($provider->getMarketStatus($conn)['ok']);
                $this->assertFalse($provider->getLatestTradedPrice($conn, 'NSE_EQ|UNKNOWN')['ok']);
                continue;
            }
            $this->assertNull($provider->authorizationUrl($conn, 'test', ''));
            $this->assertTrue($provider->exchangeAuthorizationCode($conn, '', '')['ok']);
            $this->assertTrue($provider->validateAuthentication($conn)['ok']);
            $this->assertTrue($provider->getInstrumentMaster($conn)['ok']);
            $this->assertFalse($provider->getInstrumentDetails($conn, 'UNKNOWN')['ok']);
            $this->assertEmpty($provider->getMarketQuotes($conn, ['UNKNOWN'])['quotes']);
            $this->assertFalse($provider->getLatestTradedPrice($conn, 'UNKNOWN')['ok']);
            $this->assertFalse($provider->getHistoricalCandles($conn, 'UNKNOWN', '15m', now()->subDay(), now())['ok']);
        }
        Http::assertNothingSent();
    }

    public function test_portfolio_kill_switch_and_token_expiration(): void
    {
        $p = new PaperPortfolio(['is_active' => true, 'is_paper_only' => true, 'automation_enabled' => true]);
        $this->assertTrue($p->isAutomationRunnable());
        foreach (['automation_paused', 'emergency_stop_active'] as $key) {
            $p->$key = true;
            $this->assertFalse($p->isAutomationRunnable());
            $p->$key = false;
        }
        $p->is_paper_only = false;
        $this->assertFalse($p->isAutomationRunnable());
        $token = new TelegramLinkToken(['expires_at' => now()->addMinute()]);
        $this->assertTrue($token->isUsable());
        $token->consumed_at = now();
        $this->assertFalse($token->isUsable());
        $token->consumed_at = null;
        $this->travel(61)->seconds();
        $this->assertFalse($token->isUsable());
    }

    public function test_learning_records_are_not_visible_to_a_different_trader(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        foreach (['TradeErrorReport', 'LearningAlert', 'LearningExperiment'] as $type) {
            $policy = app('App\\Policies\\'.$type.'Policy');
            $record = app('App\\Models\\'.$type);
            $record->user_id = $a->id;
            $this->assertTrue($policy->view($a, $record));
            $this->assertFalse($policy->view($b, $record));
        }
        $this->assertFalse(app(\App\Policies\TradingStrategyPolicy::class)->manageGlobal($b, new \App\Models\TradingStrategy));
        $this->get('/login')->assertOk();
        $this->get('/register')->assertOk();
        $this->actingAs($b)->post('/logout')->assertRedirect();
        $this->assertGuest();

        $portfolioB = app(\App\Services\Trading\VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($b);
        for ($idx = 0; $idx < 35; $idx++) {
            \App\Models\AutomationLog::query()->create([
                'run_uuid' => (string) \Illuminate\Support\Str::uuid(),
                'user_id' => $b->id,
                'portfolio_id' => $portfolioB->id,
                'execution_mode' => 'DEMO',
                'timeframe' => '15m',
                'decision' => 'HOLD',
                'reason' => 'Pagination layout check '.$idx,
            ]);
        }
        $this->actingAs($b)->get('/automation/logs')
            ->assertOk()
            ->assertSee('<ul class="pagination', false)
            ->assertDontSee('w-5 h-5', false);
    }
}
