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
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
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
            'stop_loss_price' => 85.20,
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

    public function test_mysql_simultaneous_workers_duplicate_debit_reservation_risk_fifo_and_user_isolation(): void
    {
        $this->requireIsolatedMysqlTestDb();

        $tag = Str::lower(Str::random(8));
        $connName = '_conc_committed';
        $conn = $this->openCommittedConnection($connName);
        $created = ['users' => [], 'strategies' => [], 'instruments' => [], 'portfolios' => []];

        try {
            $now = now()->format('Y-m-d H:i:s');
            $userAId = $conn->table('users')->insertGetId([
                'name' => 'Conc User A '.$tag,
                'email' => 'conca_'.$tag.'@example.com',
                'password' => Hash::make('StrongTestPass#123'),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $userBId = $conn->table('users')->insertGetId([
                'name' => 'Conc User B '.$tag,
                'email' => 'concb_'.$tag.'@example.com',
                'password' => Hash::make('StrongTestPass#123'),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $created['users'] = [$userAId, $userBId];

            $portfolioAId = $conn->table('paper_portfolios')->insertGetId([
                'user_id' => $userAId,
                'name' => 'Conc Portfolio A',
                'currency' => 'INR',
                'starting_capital' => 1000.0000,
                'virtual_balance' => 1000.0000,
                'available_cash' => 1000.0000,
                'reserved_cash' => 0.0000,
                'invested_capital' => 0.0000,
                'realised_pnl' => 0.0000,
                'unrealised_pnl' => 0.0000,
                'total_charges' => 0.0000,
                'daily_start_equity' => 1000.0000,
                'daily_realised_pnl' => 0.0000,
                'risk_per_trade_pct' => 1.0000,
                'max_daily_loss_pct' => 3.0000,
                'is_paper_only' => 1,
                'is_active' => 1,
                'data_mode' => 'DEMO',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $portfolioBId = $conn->table('paper_portfolios')->insertGetId([
                'user_id' => $userBId,
                'name' => 'Conc Portfolio B',
                'currency' => 'INR',
                'starting_capital' => 1000.0000,
                'virtual_balance' => 1000.0000,
                'available_cash' => 1000.0000,
                'reserved_cash' => 0.0000,
                'invested_capital' => 0.0000,
                'realised_pnl' => 0.0000,
                'unrealised_pnl' => 0.0000,
                'total_charges' => 0.0000,
                'daily_start_equity' => 1000.0000,
                'daily_realised_pnl' => 0.0000,
                'risk_per_trade_pct' => 1.0000,
                'max_daily_loss_pct' => 3.0000,
                'is_paper_only' => 1,
                'is_active' => 1,
                'data_mode' => 'DEMO',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $created['portfolios'] = [$portfolioAId, $portfolioBId];

            $instId = $conn->table('instruments')->insertGetId([
                'symbol' => 'CN'.strtoupper($tag),
                'exchange' => 'NSE',
                'name' => 'Conc Test Stock '.$tag,
                'last_price' => 86.7000,
                'is_watchlist' => 1,
                'is_active' => 1,
                'is_demo_data' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $burstInstIds = [];
            for ($k = 1; $k <= 5; $k++) {
                $burstInstIds[] = $conn->table('instruments')->insertGetId([
                    'symbol' => 'CB'.$k.strtoupper($tag),
                    'exchange' => 'NSE',
                    'name' => 'Conc Burst '.$k.' '.$tag,
                    'last_price' => 86.7000,
                    'is_watchlist' => 1,
                    'is_active' => 1,
                    'is_demo_data' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $created['instruments'] = array_merge([$instId], $burstInstIds);

            $stratId = $conn->table('trading_strategies')->insertGetId([
                'name' => 'Conc Strategy '.$tag,
                'code' => 'CONC_'.$tag,
                'trading_style' => TradingStyle::Intraday->value,
                'status' => 'ACTIVE',
                'is_auto_enabled' => 1,
                'is_experimental' => 0,
                'parameters' => json_encode(['ema_fast' => 9, 'ema_slow' => 21], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $created['strategies'] = [$stratId];

            // 1) Duplicate Order Prevention + Cross-User Isolation under 5 simultaneous OS processes
            $sharedKey = 'dup-key-'.$tag;
            $specs = [];
            for ($i = 1; $i <= 4; $i++) {
                $specs[] = [
                    'worker_id' => 'DUP_A'.$i,
                    'action' => 'place_order',
                    'payload' => [
                        'portfolio_id' => $portfolioAId,
                        'order' => [
                            'instrument_id' => $instId,
                            'strategy_id' => $stratId,
                            'side' => OrderSide::Buy->value,
                            'order_type' => OrderType::Market->value,
                            'trading_style' => TradingStyle::Intraday->value,
                            'quantity' => 3,
                            'stop_loss_price' => 84.50,
                            'target_price' => 92.00,
                            'idempotency_key' => $sharedKey,
                        ],
                    ],
                ];
            }
            $specs[] = [
                'worker_id' => 'ISO_B1',
                'action' => 'place_order',
                'payload' => [
                    'portfolio_id' => $portfolioBId,
                    'order' => [
                        'instrument_id' => $instId,
                        'strategy_id' => $stratId,
                        'side' => OrderSide::Buy->value,
                        'order_type' => OrderType::Market->value,
                        'trading_style' => TradingStyle::Intraday->value,
                        'quantity' => 3,
                        'stop_loss_price' => 84.50,
                        'target_price' => 92.00,
                        'idempotency_key' => $sharedKey,
                    ],
                ],
            ];

            $dupResults = $this->runParallelWorkers($specs);
            $pids = array_unique(array_column($dupResults, 'pid'));
            $cids = array_unique(array_column($dupResults, 'db_connection_id'));
            $this->assertCount(5, $pids, 'Expected 5 distinct OS worker PIDs.');
            $this->assertCount(5, $cids, 'Expected 5 distinct MariaDB CONNECTION_IDs.');

            $ordersA = $conn->table('paper_orders')->where('portfolio_id', $portfolioAId)->get();
            $ordersB = $conn->table('paper_orders')->where('portfolio_id', $portfolioBId)->get();
            $this->assertCount(1, $ordersA, 'Duplicate idempotency_key on Portfolio A must create exactly 1 order.');
            $this->assertCount(1, $ordersB, 'User B must place an independent order with identical key.');

            // 2) Double Debit, Negative Balance & Aggregate Risk Enforcement (5 concurrent distinct BUYs across 5 stocks on Portfolio A)
            $burstSpecs = [];
            for ($i = 1; $i <= 5; $i++) {
                $burstSpecs[] = [
                    'worker_id' => 'BURST_A'.$i,
                    'action' => 'place_order',
                    'payload' => [
                        'portfolio_id' => $portfolioAId,
                        'order' => [
                            'instrument_id' => $burstInstIds[$i - 1],
                            'strategy_id' => $stratId,
                            'side' => OrderSide::Buy->value,
                            'order_type' => OrderType::Market->value,
                            'trading_style' => TradingStyle::Intraday->value,
                            'quantity' => 3,
                            'stop_loss_price' => 84.50,
                            'target_price' => 92.00,
                            'idempotency_key' => 'burst-'.$tag.'-'.$i,
                        ],
                    ],
                ];
            }
            $burstResults = $this->runParallelWorkers($burstSpecs);
            $burstFilled = count(array_filter($burstResults, fn (array $r): bool => ($r['ok'] ?? false) === true));
            $burstRejected = count(array_filter($burstResults, fn (array $r): bool => ($r['ok'] ?? false) === false));

            $portA = $conn->table('paper_portfolios')->where('id', $portfolioAId)->first();
            $this->assertGreaterThanOrEqual(0.0, (float) $portA->available_cash);
            $this->assertGreaterThanOrEqual(0.0, (float) $portA->reserved_cash);
            $this->assertGreaterThanOrEqual(1, $burstFilled, 'At least 1 concurrent burst BUY within ₹740 cash & ₹30 risk must succeed.');
            $this->assertLessThanOrEqual(2, $burstFilled, 'Portfolio A with ₹739 remaining cash cannot fill > 2 additional ₹260 orders.');
            $this->assertGreaterThanOrEqual(3, $burstRejected, 'Excess concurrent burst orders must reject cleanly without negative balance.');
            $totalSharesA = (int) $conn->table('paper_positions')->where('portfolio_id', $portfolioAId)->where('status', 'OPEN')->sum('quantity');
            $this->assertLessThanOrEqual(9, $totalSharesA, 'Cash & 3% aggregate risk must cap total shares cleanly.');

            // 3) Concurrent BUY/SELL, Share Reservation & FIFO Accounting on Portfolio B
            // Portfolio B already holds 3 shares from ISO_B1 @ ~86.74. Add 2nd lot (2 shares @ 87.00, tightened SL 85.50 within 1% risk).
            $conn->table('instruments')->where('id', $instId)->update(['last_price' => 87.0000]);
            $lot2Res = $this->runParallelWorkers([
                [
                    'worker_id' => 'LOT2_B',
                    'action' => 'place_order',
                    'payload' => [
                        'portfolio_id' => $portfolioBId,
                        'order' => [
                            'instrument_id' => $instId,
                            'strategy_id' => $stratId,
                            'side' => OrderSide::Buy->value,
                            'order_type' => OrderType::Market->value,
                            'trading_style' => TradingStyle::Intraday->value,
                            'quantity' => 2,
                            'stop_loss_price' => 85.50,
                            'target_price' => 92.00,
                            'idempotency_key' => 'lot2-'.$tag,
                        ],
                    ],
                ],
            ]);
            $this->assertTrue($lot2Res[0]['ok'] ?? false, 'Lot 2 BUY failed: '.json_encode($lot2Res[0]));
            $this->assertSame('FILLED', $lot2Res[0]['status'] ?? null);

            // Launch simultaneous LIMIT SELL (3), MARKET SELL (3), and LIMIT BUY (1 on second instrument) on Portfolio B
            $mixResults = $this->runParallelWorkers([
                [
                    'worker_id' => 'LIM_SELL_3',
                    'action' => 'place_order',
                    'payload' => [
                        'portfolio_id' => $portfolioBId,
                        'order' => [
                            'instrument_id' => $instId,
                            'strategy_id' => $stratId,
                            'side' => OrderSide::Sell->value,
                            'order_type' => OrderType::Limit->value,
                            'limit_price' => 92.00,
                            'trading_style' => TradingStyle::Intraday->value,
                            'quantity' => 3,
                            'idempotency_key' => 'limsell-'.$tag,
                        ],
                    ],
                ],
                [
                    'worker_id' => 'MKT_SELL_3',
                    'action' => 'place_order',
                    'payload' => [
                        'portfolio_id' => $portfolioBId,
                        'order' => [
                            'instrument_id' => $instId,
                            'strategy_id' => $stratId,
                            'side' => OrderSide::Sell->value,
                            'order_type' => OrderType::Market->value,
                            'trading_style' => TradingStyle::Intraday->value,
                            'quantity' => 3,
                            'exit_reason' => 'TARGET',
                            'idempotency_key' => 'mktsell-'.$tag,
                        ],
                    ],
                ],
                [
                    'worker_id' => 'LIM_BUY_1',
                    'action' => 'place_order',
                    'payload' => [
                        'portfolio_id' => $portfolioBId,
                        'order' => [
                            'instrument_id' => $burstInstIds[0],
                            'strategy_id' => $stratId,
                            'side' => OrderSide::Buy->value,
                            'order_type' => OrderType::Limit->value,
                            'limit_price' => 84.00,
                            'trading_style' => TradingStyle::Intraday->value,
                            'quantity' => 1,
                            'stop_loss_price' => 81.50,
                            'idempotency_key' => 'limbuy-'.$tag,
                        ],
                    ],
                ],
            ]);

            $posB = $conn->table('paper_positions')->where('portfolio_id', $portfolioBId)->where('instrument_id', $instId)->where('status', 'OPEN')->first();
            $this->assertNotNull($posB);
            $this->assertGreaterThanOrEqual(0, (int) $posB->quantity);
            $this->assertLessThanOrEqual((int) $posB->quantity, (int) $posB->reserved_quantity);

            // Only one of LIM_SELL_3 or MKT_SELL_3 may consume the 3-share pool against 5 total shares.
            $limSellOk = collect($mixResults)->firstWhere('worker_id', 'LIM_SELL_3')['ok'] ?? false;
            $mktSellOk = collect($mixResults)->firstWhere('worker_id', 'MKT_SELL_3')['ok'] ?? false;
            $this->assertFalse($limSellOk && $mktSellOk, 'Concurrent SELL 3 + SELL 3 on 5 shares must never both succeed.');

            // Clean remaining open limit orders on Portfolio B, close all remaining shares, and verify FIFO accuracy
            $openOrdersB = $conn->table('paper_orders')->where('portfolio_id', $portfolioBId)->where('status', 'OPEN')->get();
            foreach ($openOrdersB as $idx => $openOrd) {
                $cancelRes = $this->runParallelWorkers([
                    [
                        'worker_id' => 'CANCEL_B_'.$idx,
                        'action' => 'cancel_order',
                        'payload' => ['order_id' => $openOrd->id],
                    ],
                ]);
                $this->assertTrue($cancelRes[0]['ok'] ?? false);
            }

            $posBAfterCancel = $conn->table('paper_positions')->where('portfolio_id', $portfolioBId)->where('instrument_id', $instId)->where('status', 'OPEN')->first();
            if ($posBAfterCancel !== null && (int) $posBAfterCancel->quantity > 0) {
                $exitRes = $this->runParallelWorkers([
                    [
                        'worker_id' => 'FINAL_EXIT_B',
                        'action' => 'place_order',
                        'payload' => [
                            'portfolio_id' => $portfolioBId,
                            'order' => [
                                'instrument_id' => $instId,
                                'strategy_id' => $stratId,
                                'side' => OrderSide::Sell->value,
                                'order_type' => OrderType::Market->value,
                                'trading_style' => TradingStyle::Intraday->value,
                                'quantity' => (int) $posBAfterCancel->quantity,
                                'exit_reason' => 'MANUAL_SELL',
                                'idempotency_key' => 'final-exit-'.$tag,
                            ],
                        ],
                    ],
                ]);
                $this->assertTrue($exitRes[0]['ok'] ?? false);
            }

            $finalB = $conn->table('paper_portfolios')->where('id', $portfolioBId)->first();
            $tradesB = $conn->table('paper_trades')->where('portfolio_id', $portfolioBId)->get();
            $totalSoldQty = $tradesB->sum('quantity');
            $this->assertSame(5, (int) $totalSoldQty, 'FIFO trades must account for all 5 purchased shares.');
            $this->assertEqualsWithDelta(
                DecimalMath::add((float) $finalB->starting_capital, (float) $finalB->realised_pnl),
                (float) $finalB->available_cash,
                0.005
            );
        } finally {
            $this->cleanupCommittedFixture($conn, $created);
            DB::purge($connName);
        }
    }

    public function test_mysql_multiprocess_innodb_deadlock_recovery(): void
    {
        $this->requireIsolatedMysqlTestDb();

        $tag = Str::lower(Str::random(8));
        $connName = '_conc_deadlock';
        $conn = $this->openCommittedConnection($connName);
        $created = ['users' => [], 'strategies' => [], 'instruments' => [], 'portfolios' => []];

        try {
            $now = now()->format('Y-m-d H:i:s');
            $userId = $conn->table('users')->insertGetId([
                'name' => 'Deadlock User '.$tag,
                'email' => 'deadlock_'.$tag.'@example.com',
                'password' => Hash::make('StrongTestPass#123'),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $created['users'] = [$userId];

            $portfolioId = $conn->table('paper_portfolios')->insertGetId([
                'user_id' => $userId,
                'name' => 'Deadlock Portfolio',
                'currency' => 'INR',
                'starting_capital' => 1000.0000,
                'virtual_balance' => 1000.0000,
                'available_cash' => 1000.0000,
                'reserved_cash' => 0.0000,
                'invested_capital' => 0.0000,
                'realised_pnl' => 0.0000,
                'unrealised_pnl' => 0.0000,
                'total_charges' => 0.0000,
                'daily_start_equity' => 1000.0000,
                'daily_realised_pnl' => 0.0000,
                'risk_per_trade_pct' => 1.0000,
                'max_daily_loss_pct' => 3.0000,
                'is_paper_only' => 1,
                'is_active' => 1,
                'data_mode' => 'DEMO',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $created['portfolios'] = [$portfolioId];

            $instId = $conn->table('instruments')->insertGetId([
                'symbol' => 'DL'.strtoupper($tag),
                'exchange' => 'NSE',
                'name' => 'Deadlock Stock '.$tag,
                'last_price' => 86.0000,
                'is_watchlist' => 1,
                'is_active' => 1,
                'is_demo_data' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $created['instruments'] = [$instId];

            $seedOrderRes = $this->runParallelWorkers([
                [
                    'worker_id' => 'DL_SEED_LIMIT',
                    'action' => 'place_order',
                    'payload' => [
                        'portfolio_id' => $portfolioId,
                        'order' => [
                            'instrument_id' => $instId,
                            'side' => OrderSide::Buy->value,
                            'order_type' => OrderType::Limit->value,
                            'limit_price' => 80.00,
                            'trading_style' => TradingStyle::Intraday->value,
                            'quantity' => 2,
                            'stop_loss_price' => 77.00,
                            'idempotency_key' => 'dl-limit-'.$tag,
                        ],
                    ],
                ],
            ]);
            $this->assertTrue($seedOrderRes[0]['ok'] ?? false);
            $openOrderId = (int) $seedOrderRes[0]['order_id'];

            $results = $this->runParallelWorkers([
                [
                    'worker_id' => 'DL_HOLD_ORDER_FIRST',
                    'action' => 'deadlock_hold_order',
                    'payload' => [
                        'order_id' => $openOrderId,
                        'portfolio_id' => $portfolioId,
                        'hold_ms' => 1200,
                    ],
                ],
                [
                    'worker_id' => 'DL_ENGINE_CANCEL',
                    'action' => 'deadlock_cancel_retry',
                    'payload' => [
                        'order_id' => $openOrderId,
                        'portfolio_id' => $portfolioId,
                        'delay_ms' => 250,
                    ],
                ],
            ]);

            $this->assertCount(2, array_unique(array_column($results, 'db_connection_id')));
            foreach ($results as $res) {
                $this->assertTrue($res['ok'] ?? false, 'Both processes must recover cleanly after InnoDB deadlock: '.json_encode($res));
            }

            $refreshedOrder = $conn->table('paper_orders')->where('id', $openOrderId)->first();
            $refreshedPort = $conn->table('paper_portfolios')->where('id', $portfolioId)->first();
            $this->assertSame('CANCELLED', $refreshedOrder->status);
            $this->assertEqualsWithDelta(0.0, (float) $refreshedPort->reserved_cash, 0.0001);
            $this->assertEqualsWithDelta(1000.0, (float) $refreshedPort->available_cash, 0.0001);
        } finally {
            $this->cleanupCommittedFixture($conn, $created);
            DB::purge($connName);
        }
    }

    private function requireIsolatedMysqlTestDb(): void
    {
        $this->requireMysqlDriver();
        $dbName = (string) DB::connection()->getDatabaseName();
        if (! app()->environment('testing') || ($dbName !== 'u223765582_sta_test' && ! str_ends_with($dbName, '_test'))) {
            $this->fail(sprintf('Unsafe DB "%s" for multi-process concurrency tests; refusing to run.', $dbName));
        }
    }

    private function openCommittedConnection(string $connName): ConnectionInterface
    {
        $base = config('database.connections.mysql');
        Config::set('database.connections.'.$connName, $base);
        DB::purge($connName);

        return DB::connection($connName);
    }

    /**
     * @param  array<int, array{worker_id: string, action: string, payload: array<string, mixed>}>  $workerSpecs
     * @return array<int, array<string, mixed>>
     */
    private function runParallelWorkers(array $workerSpecs): array
    {
        $barrier = microtime(true) + 2.2;
        $procs = [];
        $basePath = base_path();
        $php = PHP_BINARY;

        foreach ($workerSpecs as $spec) {
            $payloadB64 = base64_encode(json_encode($spec['payload'], JSON_THROW_ON_ERROR));
            $cmd = [
                $php,
                $basePath.DIRECTORY_SEPARATOR.'artisan',
                'trading:concurrency-worker',
                '--env=testing',
                '--worker-id='.$spec['worker_id'],
                '--action='.$spec['action'],
                '--barrier='.sprintf('%.6F', $barrier),
                '--payload='.$payloadB64,
            ];

            $pipes = [];
            $proc = proc_open($cmd, [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes, $basePath);

            $this->assertIsResource($proc, 'Failed to spawn concurrency worker '.$spec['worker_id']);
            fclose($pipes[0]);
            $procs[] = ['proc' => $proc, 'pipes' => $pipes, 'spec' => $spec];
        }

        $results = [];
        foreach ($procs as $entry) {
            $stdout = stream_get_contents($entry['pipes'][1]) ?: '';
            $stderr = stream_get_contents($entry['pipes'][2]) ?: '';
            fclose($entry['pipes'][1]);
            fclose($entry['pipes'][2]);
            $exit = proc_close($entry['proc']);

            $lines = array_values(array_filter(array_map('trim', explode("\n", trim($stdout)))));
            $lastLine = $lines !== [] ? $lines[count($lines) - 1] : '';
            $decoded = json_decode($lastLine, true);
            $this->assertIsArray($decoded, sprintf('Worker %s failed (exit=%d): %s | %s', $entry['spec']['worker_id'], $exit, $stdout, $stderr));
            $results[] = $decoded;
        }

        // Keep the primary test transaction connection alive against Hostinger MariaDB wait_timeout.
        DB::connection()->select('SELECT 1');

        fwrite(STDOUT, "\n[CONCURRENCY_WORKERS] ".json_encode($results, JSON_UNESCAPED_UNICODE)."\n");

        return $results;
    }

    /**
     * @param  array{users: array<int, int>, strategies: array<int, int>, instruments: array<int, int>, portfolios: array<int, int>}  $created
     */
    private function cleanupCommittedFixture(ConnectionInterface $conn, array $created): void
    {
        if ($created['portfolios'] !== []) {
            $conn->table('trade_decision_logs')->whereIn('portfolio_id', $created['portfolios'])->delete();
            $conn->table('paper_trades')->whereIn('portfolio_id', $created['portfolios'])->delete();
            $conn->table('paper_orders')->whereIn('portfolio_id', $created['portfolios'])->whereNotNull('parent_order_id')->delete();
            $conn->table('paper_orders')->whereIn('portfolio_id', $created['portfolios'])->delete();
            $conn->table('paper_positions')->whereIn('portfolio_id', $created['portfolios'])->delete();
            $conn->table('paper_portfolios')->whereIn('id', $created['portfolios'])->delete();
        }
        if ($created['instruments'] !== []) {
            $conn->table('instruments')->whereIn('id', $created['instruments'])->delete();
        }
        if ($created['strategies'] !== []) {
            $conn->table('trading_strategies')->whereIn('id', $created['strategies'])->delete();
        }
        if ($created['users'] !== []) {
            $conn->table('users')->whereIn('id', $created['users'])->delete();
        }
    }
}
