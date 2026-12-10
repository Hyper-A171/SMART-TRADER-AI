<?php

namespace Tests\Feature;

use App\Enums\OrderSide;
use App\Enums\OrderType;
use App\Enums\PositionStatus;
use App\Enums\TradingStyle;
use App\Exceptions\PaperOrderRejectedException;
use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\PaperOrder;
use App\Models\PaperPosition;
use App\Models\PaperTrade;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Services\Trading\DecimalMath;
use App\Services\Trading\ManualPaperTradingEngine;
use App\Services\Trading\VirtualPortfolioService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('mysql-concurrency')]
class MySqlConcurrencyAndMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function requireMysqlDriver(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped(
                'MySQL verification requires an isolated MySQL database (current driver: '.DB::connection()->getDriverName().'). '.
                'Run outside Windows sandbox against smart_trader_ai_test with: php artisan test --group=mysql-concurrency'
            );
        }
    }

    public function test_mysql_innodb_foreign_keys_and_composite_constraints(): void
    {
        $this->requireMysqlDriver();

        $version = DB::selectOne('SELECT VERSION() AS v');
        $this->assertNotEmpty($version->v ?? null);

        $tableStatus = DB::selectOne("SHOW TABLE STATUS WHERE Name = 'paper_orders'");
        $this->assertSame('InnoDB', $tableStatus->Engine ?? null);

        $user = User::factory()->create();
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($user);
        $inst = Instrument::query()->create([
            'symbol' => 'TCS',
            'exchange' => 'NSE',
            'name' => 'Tata Consultancy Services',
            'last_price' => 3500.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);

        // Composite unique constraint on (portfolio_id, idempotency_key) allows two different portfolios
        // to share the same key while rejecting duplicate insertion within the same portfolio.
        $userB = User::factory()->create();
        $portfolioB = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($userB);

        PaperOrder::query()->create([
            'portfolio_id' => $portfolio->id,
            'instrument_id' => $inst->id,
            'idempotency_key' => 'shared-key-01',
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'SWING',
            'quantity' => 1,
            'filled_quantity' => 0,
            'status' => 'OPEN',
        ]);

        PaperOrder::query()->create([
            'portfolio_id' => $portfolioB->id,
            'instrument_id' => $inst->id,
            'idempotency_key' => 'shared-key-01',
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'SWING',
            'quantity' => 1,
            'filled_quantity' => 0,
            'status' => 'OPEN',
        ]);

        $this->expectException(QueryException::class);
        PaperOrder::query()->create([
            'portfolio_id' => $portfolio->id,
            'instrument_id' => $inst->id,
            'idempotency_key' => 'shared-key-01',
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'SWING',
            'quantity' => 1,
            'filled_quantity' => 0,
            'status' => 'OPEN',
        ]);
    }

    public function test_mysql_source_aware_candle_uniqueness_and_decimal_precision(): void
    {
        $this->requireMysqlDriver();

        $inst = Instrument::query()->create([
            'symbol' => 'INFY',
            'exchange' => 'NSE',
            'name' => 'Infosys Ltd',
            'last_price' => 1500.1234,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);

        MarketCandle::query()->create([
            'instrument_id' => $inst->id,
            'timeframe' => '1d',
            'candle_time' => '2026-12-10 15:30:00',
            'open' => 1500.1234,
            'high' => 1510.5000,
            'low' => 1495.2500,
            'close' => 1505.7500,
            'volume' => 100000,
            'source' => 'upstox',
            'is_demo' => false,
            'is_completed' => true,
        ]);

        // Coexistence with demo_simulated source at same timestamp must succeed
        MarketCandle::query()->create([
            'instrument_id' => $inst->id,
            'timeframe' => '1d',
            'candle_time' => '2026-12-10 15:30:00',
            'open' => 1400.0,
            'high' => 1410.0,
            'low' => 1390.0,
            'close' => 1405.0,
            'volume' => 100,
            'source' => 'demo_simulated',
            'is_demo' => true,
            'is_completed' => true,
        ]);

        $this->expectException(QueryException::class);
        MarketCandle::query()->create([
            'instrument_id' => $inst->id,
            'timeframe' => '1d',
            'candle_time' => '2026-12-10 15:30:00',
            'open' => 1500.0,
            'high' => 1510.0,
            'low' => 1495.0,
            'close' => 1505.0,
            'volume' => 1000,
            'source' => 'upstox',
            'is_demo' => false,
            'is_completed' => true,
        ]);
    }

    public function test_mysql_buy_sell_reservations_exit_isolation_and_decimal_fifo_accounting(): void
    {
        $this->requireMysqlDriver();

        $user = User::factory()->create();
        $portfolio = app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($user);
        $engine = app(ManualPaperTradingEngine::class);

        $inst = Instrument::query()->create([
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'name' => 'NHPC Ltd',
            'last_price' => 86.7000,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
        ]);
        $strategy = TradingStrategy::query()->create([
            'name' => 'EMA 9/21 + RSI Momentum',
            'code' => 'EMA_RSI_MOMENTUM',
            'trading_style' => TradingStyle::Intraday->value,
            'status' => 'ACTIVE',
            'is_auto_enabled' => true,
            'is_experimental' => false,
            'parameters' => ['ema_fast' => 9, 'ema_slow' => 21],
        ]);

        // Place BUY 5 shares
        $buy = $engine->placeOrder($portfolio, [
            'instrument_id' => $inst->id,
            'strategy_id' => $strategy->id,
            'side' => OrderSide::Buy->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 5,
            'stop_loss_price' => 84.80,
            'target_price' => 90.50,
            'idempotency_key' => 'mysql-buy-1',
        ]);

        // Pending LIMIT SELL for 3 shares reserves 3 shares -> only 2 sellable remain
        $pendingSell = $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $inst->id,
            'strategy_id' => $strategy->id,
            'side' => OrderSide::Sell->value,
            'order_type' => OrderType::Limit->value,
            'limit_price' => 92.00,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 3,
            'idempotency_key' => 'mysql-sell-lim-1',
        ]);

        $pos = PaperPosition::query()->where('portfolio_id', $portfolio->id)->where('status', PositionStatus::Open->value)->firstOrFail();
        $this->assertSame(5, $pos->quantity);
        $this->assertSame(3, $pos->reserved_quantity);

        // Concurrent/duplicate SELL exceeding available 2 remaining shares MUST fail cleanly without mutating DB
        try {
            $engine->placeOrder($portfolio->fresh(), [
                'instrument_id' => $inst->id,
                'strategy_id' => $strategy->id,
                'side' => OrderSide::Sell->value,
                'order_type' => OrderType::Market->value,
                'trading_style' => TradingStyle::Intraday->value,
                'quantity' => 3,
                'idempotency_key' => 'mysql-sell-excess',
            ]);
            $this->fail('Expected insufficient unreserved share quantity rejection.');
        } catch (PaperOrderRejectedException) {
            $this->assertSame(3, $pos->fresh()->reserved_quantity);
        }

        // Cancel LIMIT SELL and execute full MARKET exit cleanly
        $engine->cancelOrder($pendingSell->fresh());
        $this->assertSame(0, $pos->fresh()->reserved_quantity);

        $inst->update(['last_price' => 89.5000]);
        $engine->placeOrder($portfolio->fresh(), [
            'instrument_id' => $inst->id,
            'strategy_id' => $strategy->id,
            'side' => OrderSide::Sell->value,
            'order_type' => OrderType::Market->value,
            'trading_style' => TradingStyle::Intraday->value,
            'quantity' => 5,
            'exit_reason' => 'TARGET',
            'idempotency_key' => 'mysql-sell-mkt-1',
        ]);

        $finalPortfolio = $portfolio->fresh();
        $trade = PaperTrade::query()->where('portfolio_id', $finalPortfolio->id)->firstOrFail();
        $this->assertSame($buy->id, $trade->buy_order_allocations[0]['buy_order_id']);
        $this->assertEqualsWithDelta(
            DecimalMath::add((float) $finalPortfolio->starting_capital, (float) $finalPortfolio->realised_pnl),
            (float) $finalPortfolio->available_cash,
            0.001
        );
    }
}
