<?php

namespace App\Services\Backtesting;

use App\Enums\OrderSide;
use App\Enums\OrderType;
use App\Enums\TradingStyle;
use App\Models\BacktestResult;
use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\TradingStrategy;
use App\Services\Math\PerformanceMathService;
use App\Services\Strategy\StrategySignalEvaluator;
use App\Services\Trading\TransactionChargesService;
use InvalidArgumentException;

class BacktestService
{
    public function __construct(
        private readonly StrategySignalEvaluator $signalEvaluator,
        private readonly TransactionChargesService $chargesService,
        private readonly PerformanceMathService $performanceMath,
    ) {}

    /**
     * Run a realistic historical backtest over stored candles with charges, slippage, and 1% risk sizing.
     */
    public function run(
        TradingStrategy $strategy,
        Instrument $instrument,
        string $timeframe = '1d',
        ?float $initialCapital = null,
        bool $outOfSampleOnly = false,
        float $outOfSampleFraction = 0.30,
        ?int $userId = null,
    ): BacktestResult {
        $capitalStart = $initialCapital ?? (float) config('trading.initial_capital', 1000.00);
        if ($capitalStart <= 0.0) {
            throw new InvalidArgumentException('Initial capital must be positive.');
        }

        $candleRows = MarketCandle::query()
            ->where('instrument_id', $instrument->id)
            ->where('timeframe', $timeframe)
            ->orderBy('candle_time')
            ->get();

        if ($candleRows->count() < 35) {
            throw new InvalidArgumentException(
                sprintf('At least 35 candles are required to backtest %s (%s). Found %d.', $instrument->symbol, $timeframe, $candleRows->count())
            );
        }

        $candles = $candleRows->map(fn (MarketCandle $c): array => [
            'candle_time' => $c->candle_time->format('Y-m-d H:i:s'),
            'open' => (float) $c->open,
            'high' => (float) $c->high,
            'low' => (float) $c->low,
            'close' => (float) $c->close,
            'volume' => (int) $c->volume,
        ])->values()->all();

        $totalBars = count($candles);
        $indicators = $this->signalEvaluator->computeIndicatorSeries($candles);

        $evalStartIdx = 28;
        if ($outOfSampleOnly) {
            $splitIdx = (int) floor($totalBars * (1.0 - $outOfSampleFraction));
            $evalStartIdx = max(28, min($totalBars - 5, $splitIdx));
        }

        $style = $strategy->trading_style ?? TradingStyle::Intraday;
        $riskPct = (float) ($strategy->risk_rules['risk_per_trade_pct'] ?? config('trading.risk_per_trade_pct', 1.0));
        $maxDailyLossPct = (float) ($strategy->risk_rules['max_daily_loss_pct'] ?? config('trading.max_daily_loss_pct', 3.0));

        $cash = $capitalStart;
        $openPos = null;
        $trades = [];
        $equityCurve = [];
        $periodReturns = [];
        $prevEquity = $capitalStart;

        $currentDay = null;
        $dailyStartEquity = $capitalStart;
        $dailyRealisedPnl = 0.0;

        for ($i = $evalStartIdx; $i < $totalBars; $i++) {
            $bar = $candles[$i];
            $barDay = substr($bar['candle_time'], 0, 10);

            if ($currentDay !== $barDay) {
                $currentDay = $barDay;
                $dailyStartEquity = $prevEquity;
                $dailyRealisedPnl = 0.0;
            }

            if ($openPos !== null) {
                $exitPrice = null;
                $exitReason = null;

                if ($bar['low'] <= $openPos['stop_loss']) {
                    $exitPrice = $this->chargesService->simulateExecutionPrice(
                        OrderSide::Sell,
                        OrderType::Market,
                        $openPos['stop_loss'],
                        $openPos['qty']
                    )['executed_price'];
                    $exitReason = 'STOP_LOSS';
                } elseif ($openPos['target'] !== null && $bar['high'] >= $openPos['target']) {
                    $exitPrice = $openPos['target'];
                    $exitReason = 'TARGET';
                } else {
                    $signal = $this->signalEvaluator->evaluateAtIndex($strategy, $candles, $indicators, $i);
                    if ($signal['action'] === 'SELL' || $i === $totalBars - 1) {
                        $exitPrice = $this->chargesService->simulateExecutionPrice(
                            OrderSide::Sell,
                            OrderType::Market,
                            $bar['close'],
                            $openPos['qty']
                        )['executed_price'];
                        $exitReason = $i === $totalBars - 1 ? 'END_OF_BACKTEST' : 'STRATEGY_SELL';
                    }
                }

                if ($exitPrice !== null) {
                    $sellCharges = $this->chargesService->calculateCharges(
                        OrderSide::Sell,
                        $style,
                        $exitPrice,
                        $openPos['qty']
                    );

                    $grossPnl = round(($exitPrice - $openPos['entry_price']) * $openPos['qty'], 4);
                    $totalCharges = round($openPos['entry_charges'] + $sellCharges['total_charges'], 4);
                    $netPnl = round($grossPnl - $totalCharges, 4);

                    $cash = round($cash + $sellCharges['net_value'], 4);
                    $dailyRealisedPnl += $netPnl;

                    $trades[] = [
                        'entered_at' => $openPos['entered_at'],
                        'exited_at' => $bar['candle_time'],
                        'qty' => $openPos['qty'],
                        'entry_price' => $openPos['entry_price'],
                        'exit_price' => $exitPrice,
                        'gross_pnl' => $grossPnl,
                        'charges' => $totalCharges,
                        'net_pnl' => $netPnl,
                        'exit_reason' => $exitReason,
                    ];

                    $openPos = null;
                }
            } elseif ($i < $totalBars - 1) {
                $maxDailyLoss = $dailyStartEquity * ($maxDailyLossPct / 100.0);
                if ($dailyRealisedPnl > -$maxDailyLoss) {
                    $signal = $this->signalEvaluator->evaluateAtIndex($strategy, $candles, $indicators, $i);

                    if ($signal['action'] === 'BUY' && $signal['stop_loss_price'] !== null && $signal['stop_loss_price'] < $bar['close']) {
                        $sizing = $this->performanceMath->positionSizing(
                            capital: $cash,
                            riskPct: $riskPct,
                            entryPrice: $bar['close'],
                            stopLossPrice: (float) $signal['stop_loss_price'],
                            lotSize: max(1, (int) $instrument->lot_size),
                            capByCapital: true,
                        );

                        $qty = $sizing['quantity'];
                        if ($qty > 0) {
                            $execSim = $this->chargesService->simulateExecutionPrice(
                                OrderSide::Buy,
                                OrderType::Market,
                                $bar['close'],
                                $qty
                            );
                            $buyCharges = $this->chargesService->calculateCharges(
                                OrderSide::Buy,
                                $style,
                                $execSim['executed_price'],
                                $qty
                            );

                            if ($buyCharges['net_value'] > $cash && $qty > 1) {
                                $qty--;
                                $execSim = $this->chargesService->simulateExecutionPrice(
                                    OrderSide::Buy,
                                    OrderType::Market,
                                    $bar['close'],
                                    $qty
                                );
                                $buyCharges = $this->chargesService->calculateCharges(
                                    OrderSide::Buy,
                                    $style,
                                    $execSim['executed_price'],
                                    $qty
                                );
                            }

                            if ($buyCharges['net_value'] <= $cash && $qty > 0) {
                                $cash = round($cash - $buyCharges['net_value'], 4);
                                $openPos = [
                                    'qty' => $qty,
                                    'entry_price' => $execSim['executed_price'],
                                    'entry_charges' => $buyCharges['total_charges'],
                                    'stop_loss' => (float) $signal['stop_loss_price'],
                                    'target' => $signal['target_price'] !== null ? (float) $signal['target_price'] : null,
                                    'entered_at' => $bar['candle_time'],
                                ];
                            }
                        }
                    }
                }
            }

            $mtmValue = $openPos !== null ? ($bar['close'] * $openPos['qty']) : 0.0;
            $equity = round($cash + $mtmValue, 4);
            $equityCurve[] = [
                'time' => $bar['candle_time'],
                'equity' => $equity,
            ];

            if ($prevEquity > 0.0) {
                $periodReturns[] = ($equity - $prevEquity) / $prevEquity;
            }
            $prevEquity = $equity;
        }

        $tradePnls = array_column($trades, 'net_pnl');
        $equityValues = array_merge([$capitalStart], array_column($equityCurve, 'equity'));

        $winRateData = $this->performanceMath->winRate($tradePnls);
        $pfData = $this->performanceMath->profitFactor($tradePnls);
        $mddData = $this->performanceMath->maximumDrawdown($equityValues);
        $expectancyData = $tradePnls !== []
            ? $this->performanceMath->expectancy($tradePnls)
            : ['expectancy_amount' => 0.0];

        $sharpeValue = 0.0;
        if (count($periodReturns) >= 2) {
            try {
                $sharpeValue = $this->performanceMath->sharpeRatio($periodReturns)['annualized_sharpe'];
            } catch (InvalidArgumentException) {
                $sharpeValue = 0.0;
            }
        }

        $finalCapital = $equityCurve !== [] ? $equityCurve[count($equityCurve) - 1]['equity'] : $capitalStart;

        return BacktestResult::query()->create([
            'user_id' => $userId,
            'strategy_id' => $strategy->id,
            'instrument_id' => $instrument->id,
            'timeframe' => $timeframe,
            'period_start' => $candles[$evalStartIdx]['candle_time'],
            'period_end' => $candles[$totalBars - 1]['candle_time'],
            'initial_capital' => $capitalStart,
            'final_capital' => $finalCapital,
            'total_trades' => count($trades),
            'win_rate' => $winRateData['win_rate_pct'],
            'profit_factor' => $pfData['profit_factor'] ?? ($pfData['gross_profit'] > 0 ? 99.99 : 0.0),
            'max_drawdown_pct' => $mddData['max_drawdown_pct'],
            'sharpe_ratio' => $sharpeValue,
            'expectancy' => $expectancyData['expectancy_amount'],
            'equity_curve' => $equityCurve,
            'metrics_json' => [
                'gross_profit' => $pfData['gross_profit'],
                'gross_loss' => $pfData['gross_loss'],
                'max_drawdown_amount' => $mddData['max_drawdown_amount'],
                'is_demo_candles' => $candleRows->contains(fn (MarketCandle $c): bool => (bool) $c->is_demo),
                'trades_sample' => array_slice($trades, -20),
            ],
            'is_out_of_sample' => $outOfSampleOnly,
        ]);
    }
}
