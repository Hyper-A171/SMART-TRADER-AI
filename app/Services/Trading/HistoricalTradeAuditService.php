<?php

namespace App\Services\Trading;

use App\Enums\OrderSide;
use App\Enums\OrderType;
use App\Models\MarketCandle;
use App\Models\PaperPortfolio;
use App\Models\PaperTrade;
use App\Services\MarketData\ExchangeCalendarService;
use App\Services\Math\PerformanceMathService;

/**
 * Non-destructive historical trade tick-size and hypothetical P&L auditor.
 * Preserves all original trade prices/P&L intact while computing corrected hypothetical
 * outcomes separately using verified instrument-specific tick metadata and NSE charges.
 */
class HistoricalTradeAuditService
{
    public function __construct(
        private readonly TransactionChargesService $chargesService,
        private readonly PerformanceMathService $performanceMath,
        private readonly ExchangeCalendarService $calendarService,
    ) {}

    /**
     * Audit all trades in a portfolio without altering original recorded trade columns.
     *
     * @return array<string, mixed>
     */
    public function auditPortfolioTrades(PaperPortfolio $portfolio, bool $persistSeparateAuditColumns = false): array
    {
        $trades = PaperTrade::query()
            ->where('portfolio_id', $portfolio->id)
            ->with(['instrument', 'buyOrder', 'sellOrder', 'strategy:id,code'])
            ->orderBy('id')
            ->get();

        $startingCapital = (float) ($portfolio->starting_capital ?? config('trading.initial_capital', 1000.0));
        $origEquity = [$startingCapital];
        $hypEquity = [$startingCapital];
        $origPnls = [];
        $hypPnls = [];
        $rows = [];
        $tickAffectedCount = 0;
        $unverifiedTickCount = 0;

        foreach ($trades as $trade) {
            $instrument = $trade->instrument;
            $qty = max(1, (int) $trade->quantity);
            $origIn = (float) $trade->entry_price;
            $origOut = (float) $trade->exit_price;
            $origGross = (float) $trade->gross_pnl;
            $origCharges = (float) $trade->total_charges;
            $origNet = (float) $trade->net_pnl;

            $origPnls[] = $origNet;
            $origEquity[] = round($origEquity[count($origEquity) - 1] + $origNet, 4);

            // Determine verified tick size without inventing historical dates.
            $entryIst = $trade->entered_at !== null
                ? $this->calendarService->utcToCandleQueryString($this->calendarService->toCanonicalUtc($trade->entered_at))
                : null;

            $tickStatus = 'UNVERIFIED_HISTORICAL_TICK';
            $tickUsed = null;
            if ($instrument !== null) {
                try {
                    $resolved = $instrument->resolveHistoricalBacktestTick($entryIst);
                    $tickUsed = $resolved['tick_size'];
                    $tickStatus = $resolved['tick_status'];
                } catch (\InvalidArgumentException) {
                    $rawTick = (float) ($instrument->tick_size ?? 0.0);
                    if ($rawTick >= 1.0 && in_array(round($rawTick / 100.0, 4), \App\Models\Instrument::EQUITY_TICKS, true)) {
                        $tickUsed = round($rawTick / 100.0, 4);
                        $tickStatus = 'SYSTEM_TICK_BUG_AFFECTED';
                    }
                }
            }

            $entryWholeBug = abs($origIn - round($origIn)) < 1e-6;
            $exitWholeBug = abs($origOut - round($origOut)) < 1e-6;
            $requestedEntry = $trade->buyOrder?->requested_price !== null ? (float) $trade->buyOrder->requested_price : null;
            $requestedExit = $trade->sellOrder?->requested_price !== null ? (float) $trade->sellOrder->requested_price : null;

            if ($tickStatus !== 'VERIFIED_TICK_AT_DATE') {
                $unverifiedTickCount++;
            }

            $tickBugSuspected = ($tickStatus === 'SYSTEM_TICK_BUG_AFFECTED') || ($entryWholeBug && $exitWholeBug && ($tickUsed !== null && $tickUsed < 1.0));
            if ($tickBugSuspected) {
                $tickAffectedCount++;
                if ($tickStatus === 'VERIFIED_TICK_AT_DATE') {
                    $tickStatus = 'SYSTEM_TICK_BUG_AFFECTED';
                }
            }

            $corrIn = $origIn;
            $corrOut = $origOut;
            if ($tickUsed !== null && $tickBugSuspected) {
                $entryRef = $this->resolveUnroundedReference($trade, true, $requestedEntry, $origIn);
                $exitRef = $this->resolveUnroundedReference($trade, false, $requestedExit, $origOut);
                $corrIn = $this->chargesService->simulateExecutionPrice(OrderSide::Buy, OrderType::Market, $entryRef, $qty, null, $tickUsed)['executed_price'];
                $corrOut = $this->chargesService->simulateExecutionPrice(OrderSide::Sell, OrderType::Market, $exitRef, $qty, null, $tickUsed)['executed_price'];
            } elseif ($tickUsed !== null) {
                $corrIn = $this->chargesService->alignToTick($origIn, $tickUsed, OrderSide::Buy);
                $corrOut = $this->chargesService->alignToTick($origOut, $tickUsed, OrderSide::Sell);
            }

            $buyChg = $this->chargesService->calculateCharges(OrderSide::Buy, $trade->trading_style, $corrIn, $qty);
            $sellChg = $this->chargesService->calculateCharges(OrderSide::Sell, $trade->trading_style, $corrOut, $qty);
            $corrCharges = DecimalMath::add($buyChg['total_charges'], $sellChg['total_charges']);
            $corrGross = DecimalMath::mul(DecimalMath::sub($corrOut, $corrIn), $qty);
            $corrNet = DecimalMath::sub($corrGross, $corrCharges);

            $hypPnls[] = $corrNet;
            $hypEquity[] = round($hypEquity[count($hypEquity) - 1] + $corrNet, 4);

            $auditNotes = [
                'tick_used' => $tickUsed,
                'tick_bug_suspected' => $tickBugSuspected,
                'original_entry_price' => $origIn,
                'original_exit_price' => $origOut,
                'requested_entry_price' => $requestedEntry,
                'requested_exit_price' => $requestedExit,
                'pnl_delta' => round($corrNet - $origNet, 4),
                'charge_delta' => round($corrCharges - $origCharges, 4),
            ];

            if ($persistSeparateAuditColumns) {
                $trade->update([
                    'hypothetical_corrected_entry_price' => $corrIn,
                    'hypothetical_corrected_exit_price' => $corrOut,
                    'hypothetical_corrected_gross_pnl' => $corrGross,
                    'hypothetical_corrected_charges' => $corrCharges,
                    'hypothetical_corrected_net_pnl' => $corrNet,
                    'historical_tick_status' => $tickStatus,
                    'hypothetical_audit_notes' => $auditNotes,
                ]);
            }

            $rows[] = [
                'trade_id' => $trade->id,
                'symbol' => $instrument?->symbol ?? 'UNKNOWN',
                'strategy_code' => $trade->strategy?->code ?? 'MANUAL',
                'tick_status' => $tickStatus,
                'tick_used' => $tickUsed,
                'tick_bug_suspected' => $tickBugSuspected,
                'quantity' => $qty,
                'original' => ['entry' => $origIn, 'exit' => $origOut, 'gross_pnl' => $origGross, 'charges' => $origCharges, 'net_pnl' => $origNet],
                'hypothetical_corrected' => ['entry' => $corrIn, 'exit' => $corrOut, 'gross_pnl' => $corrGross, 'charges' => $corrCharges, 'net_pnl' => $corrNet],
                'pnl_delta' => $auditNotes['pnl_delta'],
            ];
        }

        return [
            'portfolio_id' => $portfolio->id,
            'data_mode' => $portfolio->data_mode,
            'trades_count' => count($rows),
            'tick_bug_affected_count' => $tickAffectedCount,
            'unverified_tick_count' => $unverifiedTickCount,
            'original_summary' => $this->summarizeSeries($startingCapital, $origPnls, $origEquity),
            'hypothetical_corrected_summary' => $this->summarizeSeries($startingCapital, $hypPnls, $hypEquity),
            'trades' => $rows,
        ];
    }

    private function resolveUnroundedReference(PaperTrade $trade, bool $isEntry, ?float $requestedPrice, float $fallbackPrice): float
    {
        if ($requestedPrice !== null && $requestedPrice > 0.0 && abs($requestedPrice - round($requestedPrice)) > 1e-5) {
            return $requestedPrice;
        }

        $targetAt = $isEntry ? $trade->entered_at : $trade->exited_at;
        if ($targetAt !== null && $trade->instrument_id !== null) {
            $istStr = $this->calendarService->utcToCandleQueryString($this->calendarService->toCanonicalUtc($targetAt));
            $candle = MarketCandle::query()
                ->where('instrument_id', $trade->instrument_id)
                ->where('timeframe', $trade->trading_style->value === 'INTRADAY' ? '15m' : '1d')
                ->where('is_demo', strtoupper((string) $trade->data_mode) === 'DEMO')
                ->where('candle_time', '<=', $istStr)
                ->orderByDesc('candle_time')
                ->first();

            if ($candle !== null && (float) $candle->close > 0.0) {
                return (float) $candle->close;
            }
        }

        return $fallbackPrice;
    }

    /**
     * @param  array<int, float>  $pnls
     * @param  array<int, float>  $equityCurve
     * @return array<string, mixed>
     */
    private function summarizeSeries(float $startCapital, array $pnls, array $equityCurve): array
    {
        $winRate = $this->performanceMath->winRate($pnls);
        $pf = $this->performanceMath->profitFactor($pnls);
        $mdd = $this->performanceMath->maximumDrawdown($equityCurve);
        $exp = $pnls !== [] ? $this->performanceMath->expectancy($pnls) : ['expectancy_amount' => 0.0];
        $endCapital = $equityCurve[count($equityCurve) - 1] ?? $startCapital;
        $netReturnPct = $startCapital > 0.0 ? round((($endCapital - $startCapital) / $startCapital) * 100.0, 4) : 0.0;

        return [
            'starting_capital' => $startCapital,
            'ending_capital' => $endCapital,
            'total_net_pnl' => round($endCapital - $startCapital, 4),
            'net_return_pct' => $netReturnPct,
            'win_rate_pct' => $winRate['win_rate_pct'],
            'wins' => $winRate['winning_trades'],
            'losses' => $winRate['losing_trades'],
            'gross_profit' => $pf['gross_profit'],
            'gross_loss' => $pf['gross_loss'],
            'profit_factor' => $pf['profit_factor'],
            'expectancy' => $exp['expectancy_amount'],
            'max_drawdown_pct' => $mdd['max_drawdown_pct'],
        ];
    }
}
