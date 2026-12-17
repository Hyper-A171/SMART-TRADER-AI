<?php

namespace Tests\Feature;

use App\Models\AutomationHeartbeat;
use App\Models\AutomationLog;
use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\MarketDataQualityLog;
use App\Models\MarketIntelligenceSnapshot;
use App\Models\PaperOrder;
use App\Models\TelegramLink;
use App\Models\TelegramNotificationLog;
use App\Models\TelegramWebhookUpdate;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Models\UserStrategySetting;
use App\Services\Intelligence\MarketIntelligenceService;
use App\Services\Trading\ProductionReadinessService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Database\Seeders\TradingStrategySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class MasterRemediationPerformanceAndReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_watchlist_breadth_and_readiness_use_batched_candle_queries_without_n_plus_one(): void
    {
        $this->seed(TradingStrategySeeder::class);
        $user = User::factory()->admin()->create();
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($user);

        // Seed 15 watchlist stocks with 25 valid candles each.
        $instruments = [];
        for ($idx = 0; $idx < 15; $idx++) {
            $inst = Instrument::query()->create([
                'symbol' => 'STK'.str_pad((string) ($idx + 1), 2, '0', STR_PAD_LEFT),
                'exchange' => 'NSE',
                'provider_instrument_id' => 'NSE_EQ|TEST'.$idx,
                'name' => 'Stock '.$idx,
                'last_price' => 100.0 + $idx,
                'previous_close' => 99.0 + $idx,
                'is_watchlist' => true,
                'is_active' => true,
                'is_demo_data' => false,
                'data_source' => 'upstox',
                'price_updated_at' => now(),
            ]);
            $instruments[] = $inst;

            for ($b = 0; $b < 25; $b++) {
                $close = 100.0 + $b;
                MarketCandle::query()->create([
                    'instrument_id' => $inst->id,
                    'timeframe' => '1d',
                    'candle_time' => Carbon::parse('2026-10-01 15:30:00', 'Asia/Kolkata')->addDays($b)->format('Y-m-d H:i:s'),
                    'open' => $close - 0.5,
                    'high' => $close + 0.8,
                    'low' => $close - 0.8,
                    'close' => $close,
                    'volume' => 10000,
                    'source' => 'upstox',
                    'is_demo' => false,
                    'is_completed' => true,
                    'quality_status' => 'VALID',
                ]);
            }
        }

        // Custom longer strategy setting must elevate readiness warmup bars cleanly.
        $momentum = TradingStrategy::query()->where('code', 'EMA_RSI_MOMENTUM')->firstOrFail();
        UserStrategySetting::query()->create([
            'user_id' => $user->id,
            'strategy_id' => $momentum->id,
            'is_auto_enabled' => true,
            'custom_parameters' => ['ema_fast' => 20, 'ema_slow' => 60],
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $intel = app(MarketIntelligenceService::class)->analyzeInstrument($instruments[0], '1d', $user, $portfolio, 90);
        $candleQueriesIntel = collect(DB::getQueryLog())
            ->filter(fn (array $q): bool => str_contains((string) $q['query'], 'market_candles'))
            ->count();

        $this->assertTrue((bool) ($intel['ok'] ?? false));
        $this->assertSame(15, $intel['breadth']['watchlist_evaluated']);
        $this->assertLessThanOrEqual(4, $candleQueriesIntel);

        DB::flushQueryLog();
        $readiness = app(ProductionReadinessService::class)->evaluate($portfolio);
        $candleQueriesReadiness = collect(DB::getQueryLog())
            ->filter(fn (array $q): bool => str_contains((string) $q['query'], 'market_candles'))
            ->count();
        DB::disableQueryLog();

        // Batched aggregation must execute <= 2 market_candles queries even across 15 instruments.
        $this->assertLessThanOrEqual(2, $candleQueriesReadiness);
        $this->assertGreaterThanOrEqual(60, $readiness['history_summary']['required_bars']);

        // Every gate exposes consistent audit fields.
        foreach ($readiness['checks'] as $check) {
            $this->assertArrayHasKey('timestamp', $check);
            $this->assertArrayHasKey('evidence', $check);
            $this->assertArrayHasKey('failure_reason', $check);
            $this->assertArrayHasKey('remediation', $check);
        }
    }

    public function test_operational_log_pruning_supports_dry_run_and_preserves_financial_orders(): void
    {
        $user = User::factory()->create();
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($user);
        $inst = Instrument::query()->create([
            'symbol' => 'ONGC',
            'exchange' => 'NSE',
            'name' => 'ONGC Ltd (DEMO)',
            'last_price' => 250.0,
            'previous_close' => 248.0,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        $agedTs = Carbon::now()->subDays(45);

        $agedAuto = AutomationLog::query()->create([
            'run_uuid' => (string) Str::uuid(),
            'portfolio_id' => $portfolio->id,
            'user_id' => $user->id,
            'execution_mode' => 'DEMO',
            'decision' => 'HOLD',
            'reason' => 'Old scan row',
        ]);
        DB::table('automation_logs')->where('id', $agedAuto->id)->update(['created_at' => $agedTs]);

        $agedQuality = MarketDataQualityLog::query()->create([
            'instrument_id' => $inst->id,
            'provider_code' => 'upstox',
            'symbol' => 'ONGC',
            'timeframe' => '15m',
            'rejection_code' => 'OLD_GAP',
            'reason' => 'Old log',
            'detected_at' => $agedTs,
        ]);
        DB::table('market_data_quality_logs')->where('id', $agedQuality->id)->update(['created_at' => $agedTs]);

        DB::table('telegram_webhook_updates')->insert([
            'update_id' => 999001,
            'processing_status' => 'PROCESSED',
            'received_at' => $agedTs,
            'created_at' => $agedTs,
            'updated_at' => $agedTs,
        ]);

        $link = TelegramLink::query()->create([
            'user_id' => $user->id,
            'telegram_chat_id' => '99887766',
            'telegram_user_id' => '99887766',
            'is_active' => true,
            'verified_at' => now(),
        ]);

        $agedNotif = TelegramNotificationLog::query()->create([
            'user_id' => $user->id,
            'telegram_link_id' => $link->id,
            'event_type' => 'PAPER_ORDER_FILLED',
            'dedup_key' => 'old-notif-1',
            'status' => 'SENT',
            'message_preview' => 'Old msg',
        ]);
        DB::table('telegram_notification_logs')->where('id', $agedNotif->id)->update(['created_at' => $agedTs]);

        $agedSnap = MarketIntelligenceSnapshot::query()->create([
            'user_id' => $user->id,
            'instrument_id' => $inst->id,
            'timeframe' => '1d',
            'candle_time' => $agedTs->format('Y-m-d H:i:s'),
            'is_demo' => true,
            'regime' => 'NEUTRAL',
            'fear_greed_score' => 50.00,
            'computed_at' => $agedTs,
        ]);
        DB::table('market_intelligence_snapshots')->where('id', $agedSnap->id)->update(['created_at' => $agedTs]);

        // Aged financial paper order MUST NEVER be pruned.
        $agedOrder = PaperOrder::query()->create([
            'portfolio_id' => $portfolio->id,
            'instrument_id' => $inst->id,
            'idempotency_key' => 'aged-order-preserve-1',
            'execution_mode' => 'PAPER',
            'data_mode' => 'DEMO',
            'data_source' => 'demo_simulated',
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 1,
            'filled_quantity' => 1,
            'status' => 'FILLED',
            'placed_at' => $agedTs,
        ]);
        DB::table('paper_orders')->where('id', $agedOrder->id)->update(['created_at' => $agedTs]);

        // Dry run keeps everything.
        $this->artisan('trading:prune-automation-logs --days=30 --dry-run')->assertSuccessful();
        $this->assertSame(1, AutomationLog::query()->count());
        $this->assertSame(1, MarketDataQualityLog::query()->count());
        $this->assertSame(1, TelegramWebhookUpdate::query()->count());
        $this->assertSame(1, TelegramNotificationLog::query()->count());
        $this->assertSame(1, MarketIntelligenceSnapshot::query()->count());

        // Real execution prunes operational logs but preserves financial orders.
        $this->artisan('trading:prune-automation-logs --days=30')->assertSuccessful();
        $this->assertSame(0, AutomationLog::query()->count());
        $this->assertSame(0, MarketDataQualityLog::query()->count());
        $this->assertSame(0, TelegramWebhookUpdate::query()->count());
        $this->assertSame(0, TelegramNotificationLog::query()->count());
        $this->assertSame(0, MarketIntelligenceSnapshot::query()->count());
        $this->assertSame(1, PaperOrder::query()->count());
    }

    public function test_mysql_verification_evidence_survives_cache_clear_via_heartbeat(): void
    {
        $readiness = app(ProductionReadinessService::class);
        $readiness->recordMysqlConcurrencyVerification(Carbon::now(), ['tests_passed' => 5]);

        $beat = AutomationHeartbeat::query()->where('runner_key', 'mysql_concurrency_verification')->first();
        $this->assertNotNull($beat);
        $this->assertSame('PASS', $beat->status);
        $this->assertNotEmpty($beat->last_summary_json['schema_hash'] ?? null);

        Cache::forget('readiness:mysql_verified_at');
        $report = $readiness->evaluate();
        $checks = collect($report['checks'])->keyBy('key');
        if (DB::connection()->getDriverName() === 'mysql') {
            // On MySQL, persisted heartbeat evidence survives cache clears.
            $this->assertSame('HEALTHY', $checks['mysql_concurrency']['health_status']);
        } else {
            // On SQLite test driver, mysql_concurrency must still refuse PASS regardless of cache or heartbeat.
            $this->assertSame('NOT_VERIFIED', $checks['mysql_concurrency']['health_status']);
            $this->assertFalse($report['is_ready']);
        }
    }
}
