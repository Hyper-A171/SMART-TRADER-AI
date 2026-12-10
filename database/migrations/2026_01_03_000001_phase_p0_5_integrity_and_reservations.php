<?php

use App\Enums\OrderSide;
use App\Enums\OrderStatus;
use App\Enums\PositionStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paper_orders', function (Blueprint $table): void {
            $table->dropUnique('paper_orders_idempotency_unique');
            $table->unique(['portfolio_id', 'idempotency_key'], 'paper_orders_portfolio_idempotency_unique');
            $table->decimal('reserved_cash_amount', 16, 4)->default(0.0000)->after('net_value');
        });

        Schema::table('paper_positions', function (Blueprint $table): void {
            $table->unsignedInteger('reserved_quantity')->default(0)->after('quantity');
        });

        Schema::table('paper_trades', function (Blueprint $table): void {
            $table->json('buy_order_allocations')->nullable()->after('buy_order_id');
        });

        DB::table('paper_orders')
            ->where('side', OrderSide::Buy->value)
            ->where('status', OrderStatus::Open->value)
            ->update([
                'reserved_cash_amount' => DB::raw('net_value'),
            ]);

        // Backfill reserved_quantity for any pre-existing OPEN SELL orders without altering historical fills.
        $openSellTotals = DB::table('paper_orders')
            ->selectRaw('portfolio_id, instrument_id, trading_style, SUM(CASE WHEN quantity > filled_quantity THEN quantity - filled_quantity ELSE 0 END) as pending_qty')
            ->where('side', OrderSide::Sell->value)
            ->where('status', OrderStatus::Open->value)
            ->groupBy('portfolio_id', 'instrument_id', 'trading_style')
            ->get();

        foreach ($openSellTotals as $row) {
            $pendingQty = (int) $row->pending_qty;
            if ($pendingQty <= 0) {
                continue;
            }

            $position = DB::table('paper_positions')
                ->where('portfolio_id', $row->portfolio_id)
                ->where('instrument_id', $row->instrument_id)
                ->where('trading_style', $row->trading_style)
                ->where('status', PositionStatus::Open->value)
                ->first();

            if ($position !== null) {
                DB::table('paper_positions')
                    ->where('id', $position->id)
                    ->update([
                        'reserved_quantity' => min((int) $position->quantity, $pendingQty),
                    ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('paper_trades', function (Blueprint $table): void {
            $table->dropColumn('buy_order_allocations');
        });

        Schema::table('paper_positions', function (Blueprint $table): void {
            $table->dropColumn('reserved_quantity');
        });

        Schema::table('paper_orders', function (Blueprint $table): void {
            $table->dropUnique('paper_orders_portfolio_idempotency_unique');
            $table->unique('idempotency_key', 'paper_orders_idempotency_unique');
            $table->dropColumn('reserved_cash_amount');
        });
    }
};
