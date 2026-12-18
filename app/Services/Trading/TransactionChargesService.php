<?php

namespace App\Services\Trading;

use App\Enums\OrderSide;
use App\Enums\OrderType;
use App\Enums\TradingStyle;

class TransactionChargesService
{
    public function alignToTick(float $price, ?float $tickSize = null, ?OrderSide $limitSide = null): float
    {
        if (! in_array($tickSize, \App\Models\Instrument::EQUITY_TICKS, true) || ! is_finite($price) || $price <= 0) {
            throw new \InvalidArgumentException('Invalid NSE equity price or tick size. Refresh instrument metadata.');
        }

        $units = (int) round($price * 100000000);
        $tick = (int) round($tickSize * 100000000);
        $offset = match ($limitSide) {
            OrderSide::Buy => 0,
            OrderSide::Sell => $tick - 1,
            null => intdiv($tick, 2),
        };
        $ticks = intdiv($units + $offset, $tick);
        if ($ticks < 1 && $limitSide === OrderSide::Buy) {
            throw new \InvalidArgumentException('BUY limit below one tick.');
        }

        return max(1, $ticks) * $tick / 100000000;
    }

    /**
     * Simulate realistic NSE execution price including configured slippage and instrument tick alignment.
     *
     * @return array{executed_price: float, slippage_per_unit: float, slippage_amount: float}
     */
    public function simulateExecutionPrice(
        OrderSide $side,
        OrderType $orderType,
        float $marketPrice,
        int $quantity,
        ?float $limitPrice = null,
        ?float $tickSize = null,
        bool $applyMarketableLimitSlippage = false,
    ): array {
        $slippageBps = (float) config('trading.charges.market_slippage_bps', 5.0);
        $slippageRate = $slippageBps / 10000.0;

        if ($orderType === OrderType::Limit && $limitPrice !== null) {
            if ($tickSize !== null) {
                $limitPrice = $this->alignToTick($limitPrice, $tickSize, $side);
            }
            $isMarketable = ($side === OrderSide::Buy && $limitPrice >= $marketPrice)
                || ($side === OrderSide::Sell && $limitPrice <= $marketPrice);

            if ($applyMarketableLimitSlippage && $isMarketable) {
                $rawSlip = $marketPrice * $slippageRate;
                $rawExec = $side === OrderSide::Buy
                    ? min($limitPrice, $marketPrice + $rawSlip)
                    : max($limitPrice, max(0.01, $marketPrice - $rawSlip));
                $executedPrice = $tickSize !== null ? $this->alignToTick($rawExec, $tickSize) : round($rawExec, 4);
                if ($side === OrderSide::Buy) {
                    $executedPrice = min($limitPrice, $executedPrice);
                } else {
                    $executedPrice = max($limitPrice, $executedPrice);
                }
                $effectiveSlip = round(abs($executedPrice - $marketPrice), 4);

                return [
                    'executed_price' => round($executedPrice, 4),
                    'slippage_per_unit' => $effectiveSlip,
                    'slippage_amount' => round($effectiveSlip * $quantity, 4),
                ];
            }

            // Passive or default limit orders fill at limit price or better without adverse slippage.
            $executedPrice = $side === OrderSide::Buy
                ? min($marketPrice, $limitPrice)
                : max($marketPrice, $limitPrice);

            return [
                'executed_price' => $tickSize !== null ? $this->alignToTick($executedPrice, $tickSize) : round($executedPrice, 4),
                'slippage_per_unit' => 0.0000,
                'slippage_amount' => 0.0000,
            ];
        }

        $rawExec = $side === OrderSide::Buy
            ? $marketPrice + ($marketPrice * $slippageRate)
            : max($tickSize ?? 0.01, $marketPrice - ($marketPrice * $slippageRate));
        $executedPrice = $tickSize !== null ? $this->alignToTick($rawExec, $tickSize) : round($rawExec, 4);
        $slippagePerUnit = round(abs($executedPrice - $marketPrice), 4);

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
        $grossValue = DecimalMath::mul($executedPrice, $quantity);

        if ($style === TradingStyle::Intraday) {
            $rawBrokerage = DecimalMath::mul($grossValue, (float) ($cfg['intraday_brokerage_pct'] ?? 0.0003));
            $brokerage = round(min((float) ($cfg['max_brokerage_per_order'] ?? 20.0), $rawBrokerage), 4);
            $stt = $side === OrderSide::Sell
                ? DecimalMath::mul($grossValue, (float) ($cfg['intraday_stt_sell_pct'] ?? 0.00025), 4)
                : 0.0000;
            $stampDuty = $side === OrderSide::Buy
                ? DecimalMath::mul($grossValue, (float) ($cfg['intraday_stamp_buy_pct'] ?? 0.00003), 4)
                : 0.0000;
        } else {
            $rawBrokerage = DecimalMath::mul($grossValue, (float) ($cfg['swing_brokerage_pct'] ?? 0.0));
            $brokerage = round(min((float) ($cfg['max_brokerage_per_order'] ?? 20.0), $rawBrokerage), 4);
            $stt = DecimalMath::mul($grossValue, (float) ($cfg['swing_stt_pct'] ?? 0.0010), 4);
            $stampDuty = $side === OrderSide::Buy
                ? DecimalMath::mul($grossValue, (float) ($cfg['swing_stamp_buy_pct'] ?? 0.00015), 4)
                : 0.0000;
        }

        $exchangeTxn = DecimalMath::mul($grossValue, (float) ($cfg['exchange_txn_pct'] ?? 0.0000297), 4);
        $sebiCharge = DecimalMath::mul($grossValue, (float) ($cfg['sebi_turnover_pct'] ?? 0.000001), 4);
        $gst = DecimalMath::mul($brokerage + $exchangeTxn + $sebiCharge, (float) ($cfg['gst_pct'] ?? 0.18), 4);

        $taxesAndCharges = round($stt + $exchangeTxn + $sebiCharge + $stampDuty + $gst, 4);
        $totalCharges = round($brokerage + $taxesAndCharges, 4);

        $netValue = $side === OrderSide::Buy
            ? DecimalMath::add($grossValue, $totalCharges)
            : DecimalMath::sub($grossValue, $totalCharges);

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
