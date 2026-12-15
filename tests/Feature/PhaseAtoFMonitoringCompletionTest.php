<?php

namespace Tests\Feature;

use App\Enums\OrderSide;
use App\Enums\OrderType;
use App\Enums\TradingStyle;
use App\Models\Instrument;
use App\Models\MarketDataProviderConnection;
use App\Models\MarketDataQualityLog;
use App\Models\MarketQuote;
use App\Models\PaperPortfolio;
use App\Models\User;
use App\Services\MarketData\MarketDataHealthService;
use App\Services\MarketData\MarketDataValidationService;
use App\Services\Trading\AutomatedTradingService;
use App\Services\Trading\AutomationControlService;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\PositionMonitoringStateService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PhaseAtoFMonitoringCompletionTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private PaperPortfolio $livePortfolio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-15 11:00:00', 'Asia/Kolkata'));
        Http::preventStrayRequests();
        config(['telegram.enabled' => false]);

        $this->owner = User::factory()->admin()->create();
        $this->livePortfolio = app(VirtualPortfolioService::class)->getOrCreateLiveMarketPaperPortfolio($this->owner);
    }

    public function test_phase_a_logs_explicit_mapping_missing_for_unmapped_open_live_position(): void
    {
        $unmapped = Instrument::query()->create([
            'symbol' => 'UNMAPPED',
            'exchange' => 'NSE',
            'name' => 'Unmapped Position Stock',
            'is_demo_data' => false,
            'is_active' => true,
            'is_watchlist' => false,
            'provider_instrument_id' => null,
            'last_price' => 50.0,
        ]);

        // Seed temporary valid quote via upstox id to open paper position, then simulate missing provider mapping.
        MarketQuote::query()->create([
            'instrument_id' => $unmapped->id,
            'provider_code' => 'upstox',
            'data_source' => 'upstox',
            'last_price' => 90.0,
            'exchange_timestamp' => now(),
            'received_at' => now(),
            'freshness_status' => 'REALTIME',
            'is_demo' => false,
        ]);

        $unmapped->update(['provider_instrument_id' => 'NSE_EQ|TEMP']);
        app(ManualPaperTradingEngine::class)->placeOrder($this->livePortfolio->fresh(), [
            'instrument_id' => $unmapped->id,
            'quantity' => 1,
            'order_type' => 'MARKET',
            'side' => 'BUY',
            'trading_style' => 'SWING',
            'stop_loss_price' => 87.0,
            'target_price' => 98.0,
        ]);
        $unmapped->update(['provider_instrument_id' => null]);

        MarketDataProviderConnection::query()->create([
            'provider_code' => 'upstox',
            'display_name' => 'Upstox',
            'auth_mode' => 'analytics_token',
            'owner_user_id' => $this->owner->id,
            'is_enabled' => true,
            'connection_status' => 'CONNECTED',
            'encrypted_credentials_json' => ['analytics_token' => 'fake-token'],
        ]);

        $this->artisan('trading:sync-market-data --mode=quotes --force')->assertSuccessful();

        $log = MarketDataQualityLog::query()
            ->where('instrument_id', $unmapped->id)
            ->where('rejection_code', 'SYMBOL_MAPPING_MISSING')
            ->first();

        $this->assertNotNull($log);
        $this->assertStringContainsString('UNMAPPED', $log->reason);
    }

    public function test_phase_b_validation_and_runtime_agree_on_receipt_timestamps_and_detect_anomalies_readonly(): void
    {
        $stock = Instrument::query()->create([
            'symbol' => 'COALINDIA',
            'exchange' => 'NSE',
            'name' => 'Coal India Ltd',
            'is_demo_data' => false,
            'is_active' => true,
            'is_watchlist' => true,
            'provider_instrument_id' => 'NSE_EQ|INE522F01014',
            'last_price' => 386.50,
        ]);

        $validator = app(MarketDataValidationService::class);

        // Future response_received_at rejected at validation just as runtime rejects it.
        $futureRecv = $validator->validateQuote('upstox', $stock, [
            'last_price' => 386.50,
            'exchange_timestamp' => now()->toIso8601String(),
            'response_received_at' => now()->addSecond()->toIso8601String(),
        ]);
        $this->assertFalse($futureRecv['ok']);
        $this->assertSame('UNAVAILABLE', $futureRecv['freshness_status']);

        // Delayed response_received_at (35s) with 1s exchange timestamp classified DELAYED identically to runtime.
        $delayedRecv = $validator->validateQuote('upstox', $stock, [
            'last_price' => 386.50,
            'exchange_timestamp' => now()->subSecond()->toIso8601String(),
            'response_received_at' => now()->subSeconds(35)->toIso8601String(),
        ]);
        $this->assertTrue($delayedRecv['ok']);
        $this->assertSame('DELAYED', $delayedRecv['freshness_status']);

        // Read-only anomaly detection flags exchange_timestamp > received_at without mutating historical rows.
        $legacyExch = now()->addHours(5)->addMinutes(30);
        $legacyRecv = now();
        $quote = MarketQuote::query()->create([
            'instrument_id' => $stock->id,
            'provider_code' => 'upstox',
            'data_source' => 'upstox',
            'last_price' => 386.50,
            'exchange_timestamp' => $legacyExch,
            'received_at' => $legacyRecv,
            'freshness_status' => 'REALTIME',
            'is_demo' => false,
        ]);

        $anomalies = app(MarketDataHealthService::class)->detectHistoricalTimestampAnomalies('upstox');
        $this->assertSame(1, $anomalies['count']);
        $this->assertSame(['COALINDIA'], $anomalies['symbols']);
        $this->assertTrue($quote->fresh()->exchange_timestamp->equalTo($legacyExch));
    }

    public function test_phase_c_d_e_cache_clear_and_sync_scan_preserve_healthy_status_and_expose_diagnostics(): void
    {
        config(['trading.automation.enabled_in_environment' => true]);

        $stock = Instrument::query()->create([
            'symbol' => 'SBIN',
            'exchange' => 'NSE',
            'name' => 'State Bank of India',
            'is_demo_data' => false,
            'is_active' => true,
            'is_watchlist' => true,
            'provider_instrument_id' => 'NSE_EQ|SBIN',
            'last_price' => 780.0,
        ]);

        MarketQuote::query()->create([
            'instrument_id' => $stock->id,
            'provider_code' => 'upstox',
            'data_source' => 'upstox',
            'last_price' => 90.0,
            'exchange_timestamp' => now(),
            'received_at' => now(),
            'freshness_status' => 'REALTIME',
            'is_demo' => false,
        ]);

        app(ManualPaperTradingEngine::class)->placeOrder($this->livePortfolio->fresh(), [
            'instrument_id' => $stock->id,
            'quantity' => 1,
            'order_type' => OrderType::Market->value,
            'side' => OrderSide::Buy->value,
            'trading_style' => TradingStyle::Swing->value,
            'stop_loss_price' => 86.0,
            'target_price' => 99.0,
        ]);

        // Direct synchronous monitor run sets COMPLETED cache metadata cleanly and leaves status HEALTHY.
        app(AutomatedTradingService::class)->monitorOpenPositionsAndLimitOrders($this->livePortfolio->fresh(), null, 'sync-scan-uuid');
        $monitorState = app(PositionMonitoringStateService::class);
        $this->assertSame('HEALTHY', $monitorState->snapshot($this->livePortfolio)[0]['status']);

        // Even after cache flush, valid DB state within 2 minutes must remain HEALTHY instead of false MONITORING_INTERRUPTED.
        Cache::forget('paper-monitor:last:'.$this->livePortfolio->id);
        $this->assertSame('HEALTHY', $monitorState->snapshot($this->livePortfolio)[0]['status']);

        // Explicitly failed job cache still surfaces MONITORING_INTERRUPTED.
        Cache::put('paper-monitor:last:'.$this->livePortfolio->id, ['status' => 'FAILED', 'run' => 'fail-1']);
        $this->assertSame('MONITORING_INTERRUPTED', $monitorState->snapshot($this->livePortfolio)[0]['status']);

        $telemetry = app(AutomationControlService::class)->getAgentStatusSnapshot($this->livePortfolio);
        $this->assertSame('FAILED', $telemetry['last_monitor_job']['status'] ?? null);

        // Stale historical MONITOR error must clear once a newer monitor run completes cleanly.
        $errLog = \App\Models\AutomationLog::query()->create([
            'run_uuid' => 'old-err',
            'portfolio_id' => $this->livePortfolio->id,
            'user_id' => $this->owner->id,
            'execution_mode' => 'MONITOR',
            'decision' => 'ERROR',
            'error_message' => 'Position monitoring job failed: SQLSTATE[42S02]: Base table or view not found',
        ]);
        \App\Models\AutomationLog::query()->whereKey($errLog->id)->update(['created_at' => now()->subMinutes(5)]);
        app(AutomatedTradingService::class)->monitorOpenPositionsAndLimitOrders($this->livePortfolio->fresh(), null, 'recovered-uuid');
        $recoveredTelemetry = app(AutomationControlService::class)->getAgentStatusSnapshot($this->livePortfolio);
        $this->assertNull($recoveredTelemetry['latest_error']);

        $html = $this->actingAs($this->owner)
            ->get('/dashboard?portfolio_id='.$this->livePortfolio->id)
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('.select-instrument-btn', $html);
        $this->assertStringContainsString('!sessionOpen', $html);
    }
}
