<?php

namespace App\Services\Trading;

use App\Enums\OrderSide;
use App\Enums\OrderType;
use App\Enums\TradingStyle;

class TransactionChargesService
{
    /**
     * Simulate realistic NSE execution price including market slippage.
     *
     * @return array{executed_price: float, slippage_per_unit: float, slippage_amount: float}
     */
    public function simulateExecutionPrice(
        OrderSide $side,
        OrderType $orderType,
        float $marketPrice,
        int $quantity,
        ?float $limitPrice = null,
    ): array {
        if ($orderType === OrderType::Limit && $limitPrice !== null) {
            // Limit orders fill at the limit price or better without adverse market slippage.
            $executedPrice = $side === OrderSide::Buy
                ? min($marketPrice, $limitPrice)
                : max($marketPrice, $limitPrice);

            return [
                'executed_price' => round($executedPrice, 4),
                'slippage_per_unit' => 0.0000,
                'slippage_amount' => 0.0000,
            ];
        }

        $slippageBps = (float) config('trading.charges.market_slippage_bps', 5.0);
        $slippageRate = $slippageBps / 10000.0;
        $slippagePerUnit = round($marketPrice * $slippageRate, 4);

        $executedPrice = $side === OrderSide::Buy
            ? round($marketPrice + $slippagePerUnit, 4)
            : round(max(0.05, $marketPrice - $slippagePerUnit), 4);

        return [
            'executed_price' => $executedPrice,
            'slippage_per_unit' => $slippagePerUnit,
            'slippage_amount' => round($slippagePerUnit * $quantity, 4),
        ];
    }

    /**
     * Calculate itemized NSE brokerage, statutory taxes, and net cash impact.
     *
     * @return array{
     *     gross_value: float,
     *     brokerage: float,
     *     stt: float,
     *     exchange_txn: float,
     *     sebi_charge: float,
     *     stamp_duty: float,
     *     gst: float,
     *     taxes_and_charges: float,
     *     total_charges: float,
     *     net_value: float
     * }
     */
    public function calculateCharges(
        OrderSide $side,
        TradingStyle $style,
        float $executedPrice,
        int $quantity,
    ): array {
        $cfg = config('trading.charges');
        $grossValue = round($executedPrice * $quantity, 4);

        if ($style === TradingStyle::Intraday) {
            $rawBrokerage = $grossValue * (float) ($cfg['intraday_brokerage_pct'] ?? 0.0003);
            $brokerage = round(min((float) ($cfg['max_brokerage_per_order'] ?? 20.0), $rawBrokerage), 4);
            $stt = $side === OrderSide::Sell
                ? round($grossValue * (float) ($cfg['intraday_stt_sell_pct'] ?? 0.00025), 4)
                : 0.0000;
            $stampDuty = $side === OrderSide::Buy
                ? round($grossValue * (float) ($cfg['intraday_stamp_buy_pct'] ?? 0.00003), 4)
                : 0.0000;
        } else {
            $rawBrokerage = $grossValue * (float) ($cfg['swing_brokerage_pct'] ?? 0.0);
            $brokerage = round(min((float) ($cfg['max_brokerage_per_order'] ?? 20.0), $rawBrokerage), 4);
            $stt = round($grossValue * (float) ($cfg['swing_stt_pct'] ?? 0.0010), 4);
            $stampDuty = $side === OrderSide::Buy
                ? round($grossValue * (float) ($cfg['swing_stamp_buy_pct'] ?? 0.00015), 4)
                : 0.0000;
        }

        $exchangeTxn = round($grossValue * (float) ($cfg['exchange_txn_pct'] ?? 0.0000297), 4);
        $sebiCharge = round($grossValue * (float) ($cfg['sebi_turnover_pct'] ?? 0.000001), 4);
        $gst = round(($brokerage + $exchangeTxn + $sebiCharge) * (float) ($cfg['gst_pct'] ?? 0.18), 4);

        $taxesAndCharges = round($stt + $exchangeTxn + $sebiCharge + $stampDuty + $gst, 4);
        $totalCharges = round($brokerage + $taxesAndCharges, 4);

        $netValue = $side === OrderSide::Buy
            ? round($grossValue + $totalCharges, 4)
            : round($grossValue - $totalCharges, 4);

        return [
            'gross_value' => $grossValue,
            'brokerage' => $brokerage,
            'stt' => $stt,
            'exchange_txn' => $exchangeTxn,
            'sebi_charge' => $sebiCharge,
            'stamp_duty' => $stampDuty,
            'gst' => $gst,
            'taxes_and_charges' => $taxesAndCharges,
            'total_charges' => $totalCharges,
            'net_value' => $netValue,
        ];
    }
}
