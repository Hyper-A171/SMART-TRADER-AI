<?php

namespace App\Services\Backtesting;

use App\Enums\OrderSide;
use App\Enums\OrderType;
use App\Enums\TradingStyle;
use App\Models\BacktestResult;
use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\PaperPortfolio;
use App\Models\TradingStrategy;
use App\Models\UserStrategySetting;
use App\Services\Math\PerformanceMathService;
use App\Services\Strategy\StrategySignalEvaluator;
use App\Services\Trading\DecimalMath;
use App\Services\Trading\RiskManagementService;
use App\Services\Trading\TransactionChargesService;
use InvalidArgumentException;

class BacktestService
{
    public function __construct(
        private readonly StrategySignalEvaluator $signalEvaluator,
        private readonly TransactionChargesService $chargesService,
        private readonly PerformanceMathService $performanceMath,
        private readonly RiskManagementService $riskService,
    ) {}

    /**
     * Run a historical backtest over stored candles using the shared risk-management,
     * slippage, transaction-charge, and whole-share sizing engine, persisting diagnostics.
     */
    public function run(
        TradingStrategy $strategy,
        Instrument $instrument,
        string $timeframe = '1d',
        ?float $initialCapital = null,
        bool $outOfSampleOnly = false,
        float $outOfSampleFraction = 0.30,
        ?int $userId = null,
        ?int $evalStartOverride = null,
        ?int $evalEndOverride = null,
        ?bool $onlyDemo = null,
        ?string $dataMode = null,
        ?array $parameterOverrides = null,
        ?TradingStyle $tradingStyleOverride = null,
        bool $strictTickHistory = false,
    ): BacktestResult {
        $capitalStart = $initialCapital ?? (float) config('trading.initial_capital', 1000.00);
        if ($capitalStart <= 0.0) {
            throw new InvalidArgumentException('Initial capital must be positive.');
        }

        // Apply per-user custom strategy settings and style overrides without mutating the base strategy row.
        $effectiveStrategy = clone $strategy;
        $userSetting = $userId !== null
            ? UserStrategySetting::query()
                ->where('user_id', $userId)
                ->where('strategy_id', $strategy->id)
                ->first()
            : null;

        if ($userSetting !== null) {
            if (is_array($userSetting->custom_parameters) && $userSetting->custom_parameters !== []) {
                $effectiveStrategy->parameters = $userSetting->custom_parameters;
            }
            if ($userSetting->preferred_trading_style !== null && $tradingStyleOverride === null) {
                $parsedStyle = TradingStyle::tryFrom((string) $userSetting->preferred_trading_style);
                if ($parsedStyle !== null) {
                    $effectiveStrategy->trading_style = $parsedStyle;
                }
            }
        }
        if ($parameterOverrides !== null && $parameterOverrides !== []) {
            $effectiveStrategy->parameters = array_merge((array) ($effectiveStrategy->parameters ?? []), $parameterOverrides);
        }
        if ($tradingStyleOverride !== null) {
            $effectiveStrategy->trading_style = $tradingStyleOverride;
        }

        // Reject unsupported or invalid strategy parameters immediately.
        $resolvedParams = $this->signalEvaluator->validateAndResolveParameters($effectiveStrategy);
        $warmupBars = $this->signalEvaluator->warmupBarsRequired($effectiveStrategy);

        $mode = $dataMode !== null ? strtoupper(trim($dataMode)) : null;
        if ($onlyDemo === null) {
            if ($mode === 'LIVE_MARKET_PAPER' || ! $instrument->is_demo_data) {
                $onlyDemo = false;
            } elseif ($mode === 'DEMO' || $instrument->is_demo_data) {
                $onlyDemo = true;
            }
        }

        $candleQuery = MarketCandle::query()
            ->where('instrument_id', $instrument->id)
            ->where('timeframe', $timeframe);

        if ($onlyDemo !== null) {
            $candleQuery->where('is_demo', $onlyDemo);
            if (! $onlyDemo) {
                $candleQuery->where('is_completed', true);
            }
        }

        $candleRows = $candleQuery
            ->orderBy('candle_time')
            ->get();

        if ($onlyDemo === null && $candleRows->contains(fn (MarketCandle $c): bool => ! (bool) $c->is_demo)) {
            $candleRows = $candleRows->filter(fn (MarketCandle $c): bool => ! (bool) $c->is_demo);
        }

        $candleRows = $candleRows
            ->sortBy(fn (MarketCandle $c): int => match (strtolower((string) $c->source)) {
                'upstox' => 0,
                'csv_upload' => 1,
                'demo_simulated' => 3,
                default => 2,
            })
            ->unique(fn (MarketCandle $c): string => $c->candle_time->format('Y-m-d H:i:s'))
            ->sortBy(fn (MarketCandle $c): int => $c->candle_time->getTimestamp())
            ->values();

        $totalBars = $candleRows->count();
        if ($totalBars === 0) {
            throw new InvalidArgumentException(
                sprintf('No %s candles found to backtest %s.', $timeframe, $instrument->symbol)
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

        $isDemoCandles = $candleRows->contains(fn (MarketCandle $c): bool => (bool) $c->is_demo);
        $dataSource = $isDemoCandles ? 'DEMO_SIMULATED' : 'IMPORTED_HISTORICAL';
        $minRequiredBars = max(35, $warmupBars + 5);

        if ($totalBars < $minRequiredBars) {
            $explanation = sprintf(
                'Insufficient data: %d %s candle(s) available for %s; at least %d required (%d warm-up + evaluation window).',
                $totalBars,
                $timeframe,
                $instrument->symbol,
                $minRequiredBars,
                $warmupBars
            );

            return BacktestResult::query()->create([
                'user_id' => $userId,
                'strategy_id' => $strategy->id,
                'instrument_id' => $instrument->id,
                'timeframe' => $timeframe,
                'period_start' => $candles[0]['candle_time'],
                'period_end' => $candles[$totalBars - 1]['candle_time'],
                'initial_capital' => $capitalStart,
                'final_capital' => $capitalStart,
                'total_trades' => 0,
                'win_rate' => 0.0,
                'profit_factor' => 0.0,
                'max_drawdown_pct' => 0.0,
                'sharpe_ratio' => 0.0,
                'expectancy' => 0.0,
                'equity_curve' => [],
                'metrics_json' => [
                    'gross_profit' => 0.0,
                    'gross_loss' => 0.0,
                    'max_drawdown_amount' => 0.0,
                    'is_demo_candles' => $isDemoCandles,
                    'trades_sample' => [],
                    'resolved_parameters' => $resolvedParams,
                    'diagnostics' => [
                        'total_candles' => $totalBars,
                        'warmup_candles' => $warmupBars,
                        'strategy_warmup_candles' => $warmupBars,
                        'candles_evaluated' => 0,
                        'buy_signals' => 0,
                        'sell_signals' => 0,
                        'rejected_strategy_conditions' => 0,
                        'rejected_zero_quantity' => 0,
                        'rejected_insufficient_capital' => 0,
                        'rejected_risk_limits' => 0,
                        'rejected_execution' => 0,
                        'completed_trades' => 0,
                        'data_source' => $dataSource,
                        'timeframe' => $timeframe,
                        'period_start' => $candles[0]['candle_time'],
                        'period_end' => $candles[$totalBars - 1]['candle_time'],
                        'is_out_of_sample' => $outOfSampleOnly,
                        'zero_trade_status' => 'INSUFFICIENT_DATA',
                        'explanation' => $explanation,
                    ],
                ],
                'is_out_of_sample' => $outOfSampleOnly,
            ]);
        }

        $indicators = $this->signalEvaluator->computeIndicatorSeries($candles, $effectiveStrategy, $timeframe);

        $evalStartIdx = max(28, $warmupBars);
        if ($outOfSampleOnly) {
            $splitIdx = (int) floor($totalBars * (1.0 - $outOfSampleFraction));
            $evalStartIdx = max($warmupBars, 28, min($totalBars - 5, $splitIdx));
        }
        if ($evalStartOverride !== null) {
            $evalStartIdx = max($warmupBars, min($totalBars - 2, $evalStartOverride));
        }
        $loopEnd = $evalEndOverride !== null
            ? max($evalStartIdx + 1, min($totalBars, $evalEndOverride))
            : $totalBars;

        $style = $effectiveStrategy->trading_style ?? TradingStyle::Intraday;
        $riskPct = (float) ($effectiveStrategy->risk_rules['risk_per_trade_pct'] ?? config('trading.risk_per_trade_pct', 1.0));
        $maxDailyLossPct = (float) ($effectiveStrategy->risk_rules['max_daily_loss_pct'] ?? config('trading.max_daily_loss_pct', 3.0));
        $maxAggregateRiskPct = (float) config('trading.max_aggregate_open_risk_pct', $maxDailyLossPct);

        $cash = $capitalStart;
        $openPos = null;
        $pendingEntry = null;
        $pendingExit = false;
        $trades = [];
        $equityCurve = [];
        $periodReturns = [];
        $prevEquity = $capitalStart;

        $currentDay = null;
        $dailyStartEquity = $capitalStart;
        $dailyRealisedPnl = 0.0;

        $diagnostics = [
            'total_candles' => $totalBars,
            'warmup_candles' => $evalStartIdx,
            'strategy_warmup_candles' => $warmupBars,
            'candles_evaluated' => 0,
            'buy_signals' => 0,
            'sell_signals' => 0,
            'rejected_strategy_conditions' => 0,
            'rejected_zero_quantity' => 0,
            'rejected_insufficient_capital' => 0,
            'rejected_risk_limits' => 0,
            'rejected_execution' => 0,
            'completed_trades' => 0,
            'data_source' => $dataSource,
            'timeframe' => $timeframe,
            'effective_trading_style' => $style->value,
            'execution_model' => 'NEXT_BAR_OPEN_CAUSAL',
            'tick_history_start_ist' => $instrument->tick_history ? min(array_keys($instrument->tick_history)) : null,
            'strict_tick_history' => $strictTickHistory,
            'uses_unverified_historical_tick' => ! $instrument->tick_history,
            'unverified_tick_bars' => 0,
            'skipped_unverified_tick_bars' => 0,
            'period_start' => $candles[$evalStartIdx]['candle_time'],
            'period_end' => $candles[$loopEnd - 1]['candle_time'],
            'is_out_of_sample' => $outOfSampleOnly,
        ];

        $isIntradayClockEnforced = $style === TradingStyle::Intraday && $timeframe !== '1d';
        $squareOffTime = (string) config('trading.nse_calendar.intraday_square_off_time', '15:15');
        $entryCutoffTime = (string) config('trading.nse_calendar.new_intraday_cutoff_time', '15:00');

        for ($i = $evalStartIdx; $i < $loopEnd; $i++) {
            $bar = $candles[$i];
            if ($strictTickHistory && $instrument->tick_history && $bar['candle_time'] < $diagnostics['tick_history_start_ist']) {
                $diagnostics['skipped_unverified_tick_bars']++;
                continue;
            }
            $tickResolution = $instrument->resolveHistoricalBacktestTick($bar['candle_time']);
            $barTick = $tickResolution['tick_size'];
            if (! $tickResolution['verified_at_date']) {
                $diagnostics['uses_unverified_historical_tick'] = true;
                $diagnostics['unverified_tick_bars']++;
            }
            $barDay = substr($bar['candle_time'], 0, 10);
            $barTimeHi = substr($bar['candle_time'], 11, 5);
            $diagnostics['candles_evaluated']++;

            if ($currentDay !== $barDay) {
                $currentDay = $barDay;
                $dailyStartEquity = $prevEquity;
                $dailyRealisedPnl = 0.0;
                if ($isIntradayClockEnforced) {
                    $pendingEntry = null;
                }
            }

            // 1. Causal next-bar execution of queued exit (after gap-down SL priority) or entry at bar open before inspecting current bar's close.
            if ($openPos !== null && $pendingExit) {
                $pendingExit = false;
                $isGapSl = $bar['open'] <= $openPos['stop_loss'];
                $exitRefPrice = $bar['open'];
                $exitPrice = $this->chargesService->simulateExecutionPrice(
                    OrderSide::Sell,
                    OrderType::Market,
                    $exitRefPrice,
                    $openPos['qty'],
                    tickSize: $barTick,
                )['executed_price'];

                $sellCharges = $this->chargesService->calculateCharges(OrderSide::Sell, $style, $exitPrice, $openPos['qty']);
                $grossPnl = DecimalMath::mul(DecimalMath::sub($exitPrice, $openPos['entry_price']), $openPos['qty']);
                $totalCharges = DecimalMath::add($openPos['entry_charges'], $sellCharges['total_charges']);
                $netPnl = DecimalMath::sub($grossPnl, $totalCharges);

                $cash = DecimalMath::add($cash, $sellCharges['net_value']);
                $dailyRealisedPnl = DecimalMath::add($dailyRealisedPnl, $netPnl);

                $trades[] = [
                    'entered_at' => $openPos['entered_at'],
                    'exited_at' => $bar['candle_time'],
                    'qty' => $openPos['qty'],
                    'entry_price' => $openPos['entry_price'],
                    'exit_price' => $exitPrice,
                    'gross_pnl' => $grossPnl,
                    'charges' => $totalCharges,
                    'net_pnl' => $netPnl,
                    'exit_reason' => $isGapSl ? 'STOP_LOSS' : 'STRATEGY_SELL',
                ];
                $openPos = null;
            } elseif ($openPos === null && $pendingEntry !== null) {
                $sig = $pendingEntry;
                foreach (['stop_loss_price', 'target_price'] as $level) {
                    if (isset($sig[$level]) && $sig[$level] > 0) {
                        $sig[$level] = $this->chargesService->alignToTick((float) $sig[$level], $barTick, OrderSide::Sell);
                    }
                }
                $pendingEntry = null;

                if ($isIntradayClockEnforced && $barTimeHi >= $entryCutoffTime && $barTimeHi <= '15:35') {
                    $diagnostics['rejected_execution']++;
                } elseif ($sig['stop_loss_price'] === null || $sig['stop_loss_price'] >= $bar['open']) {
                    // Opening price gapped below planned stop-loss: reject entry safely.
                    $diagnostics['rejected_execution']++;
                } else {
                    $sizing = $this->riskService->calculateSafeQuantityFromState(
                        lotSize: max(1, (int) $instrument->lot_size),
                        tickSize: $barTick,
                        style: $style,
                        orderType: OrderType::Market,
                        referencePrice: (float) $bar['open'],
                        stopLossPrice: (float) $sig['stop_loss_price'],
                        limitPrice: null,
                        targetPrice: $sig['target_price'] !== null ? (float) $sig['target_price'] : null,
                        availableCash: $cash,
                        equity: $cash,
                        dailyStartEquity: $dailyStartEquity,
                        dailyRealisedPnl: $dailyRealisedPnl,
                        unrealisedPnl: 0.0,
                        riskPerTradePct: $riskPct,
                        maxDailyLossPct: $maxDailyLossPct,
                        maxAggregateRiskPct: $maxAggregateRiskPct,
                    );

                    $qty = $sizing['quantity'];
                    if ($qty > 0 && $sizing['evaluation'] !== null) {
                        $execSim = $sizing['evaluation']['exec_sim'];
                        $buyCharges = $sizing['evaluation']['charges_preview'];

                        $cash = DecimalMath::sub($cash, $buyCharges['net_value']);
                        $openPos = [
                            'qty' => $qty,
                            'entry_price' => $execSim['executed_price'],
                            'entry_charges' => $buyCharges['total_charges'],
                            'stop_loss' => (float) $sig['stop_loss_price'],
                            'target' => $sig['target_price'] !== null ? (float) $sig['target_price'] : null,
                            'entered_at' => $bar['candle_time'],
                            'entry_day' => $barDay,
                        ];
                    } else {
                        match ($sizing['failure_category']) {
                            'QUANTITY_ZERO' => $diagnostics['rejected_zero_quantity']++,
                            'INSUFFICIENT_CAPITAL' => $diagnostics['rejected_insufficient_capital']++,
                            'RISK_LIMIT_EXCEEDED' => $diagnostics['rejected_risk_limits']++,
                            default => $diagnostics['rejected_execution']++,
                        };
                    }
                }
            }

            // 2. Manage open position against current bar OHLC (conservative SL-before-target, gap-down aware, intraday 15:15 square-off).
            if ($openPos !== null) {
                $exitPrice = null;
                $exitReason = null;

                if ($isIntradayClockEnforced && $openPos['entry_day'] !== $barDay) {
                    $exitPrice = $this->chargesService->simulateExecutionPrice(
                        OrderSide::Sell,
                        OrderType::Market,
                        $bar['open'],
                        $openPos['qty'],
                        tickSize: $barTick,
                    )['executed_price'];
                    $exitReason = 'INTRADAY_SQUAREOFF';
                } elseif ($bar['low'] <= $openPos['stop_loss']) {
                    // Gap-down awareness: if open breached stop-loss, fill at worse open rather than idealized stop level.
                    $slTriggerRef = $bar['open'] <= $openPos['stop_loss'] ? $bar['open'] : $openPos['stop_loss'];
                    $exitPrice = $this->chargesService->simulateExecutionPrice(
                        OrderSide::Sell,
                        OrderType::Market,
                        $slTriggerRef,
                        $openPos['qty'],
                        tickSize: $barTick,
                    )['executed_price'];
                    $exitReason = 'STOP_LOSS';
                } elseif ($openPos['target'] !== null && $bar['high'] >= $openPos['target']) {
                    $exitPrice = $this->chargesService->simulateExecutionPrice(
                        OrderSide::Sell, OrderType::Market, $openPos['target'], $openPos['qty'],
                        tickSize: $barTick,
                    )['executed_price'];
                    $exitReason = 'TARGET';
                } elseif ($isIntradayClockEnforced && $barTimeHi >= $squareOffTime && $barTimeHi <= '15:35') {
                    $exitPrice = $this->chargesService->simulateExecutionPrice(
                        OrderSide::Sell,
                        OrderType::Market,
                        $bar['close'],
                        $openPos['qty'],
                        tickSize: $barTick,
                    )['executed_price'];
                    $exitReason = 'INTRADAY_SQUAREOFF';
                } elseif ($i === $loopEnd - 1) {
                    $exitPrice = $this->chargesService->simulateExecutionPrice(
                        OrderSide::Sell,
                        OrderType::Market,
                        $bar['close'],
                        $openPos['qty'],
                        tickSize: $barTick,
                    )['executed_price'];
                    $exitReason = 'END_OF_BACKTEST';
                } else {
                    $signal = $this->signalEvaluator->evaluateAtIndex($effectiveStrategy, $candles, $indicators, $i);
                    if ($signal['action'] === 'SELL') {
                        $diagnostics['sell_signals']++;
                        $pendingExit = true;
                    }
                }

                if ($exitPrice !== null) {
                    $sellCharges = $this->chargesService->calculateCharges(
                        OrderSide::Sell,
                        $style,
                        $exitPrice,
                        $openPos['qty'],
                    );

                    $grossPnl = DecimalMath::mul(DecimalMath::sub($exitPrice, $openPos['entry_price']), $openPos['qty']);
                    $totalCharges = DecimalMath::add($openPos['entry_charges'], $sellCharges['total_charges']);
                    $netPnl = DecimalMath::sub($grossPnl, $totalCharges);

                    $cash = DecimalMath::add($cash, $sellCharges['net_value']);
                    $dailyRealisedPnl = DecimalMath::add($dailyRealisedPnl, $netPnl);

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
                    $pendingExit = false;
                }
            } elseif ($i < $loopEnd - 1) {
                // Evaluate strategy strictly on bar close to schedule entry at NEXT bar open (zero look-ahead bias).
                if ($isIntradayClockEnforced && $barTimeHi >= $entryCutoffTime && $barTimeHi <= '15:35') {
                    $diagnostics['rejected_strategy_conditions']++;
                } else {
                    $signal = $this->signalEvaluator->evaluateAtIndex($effectiveStrategy, $candles, $indicators, $i);

                    if ($signal['action'] === 'BUY') {
                        $diagnostics['buy_signals']++;
                        $pendingEntry = $signal;
                    } elseif ($signal['action'] === 'SELL') {
                        $diagnostics['sell_signals']++;
                        $diagnostics['rejected_strategy_conditions']++;
                    } else {
                        $diagnostics['rejected_strategy_conditions']++;
                    }
                }
            }

            $mtmValue = $openPos !== null ? DecimalMath::mul($bar['close'], $openPos['qty']) : 0.0;
            $equity = DecimalMath::add($cash, $mtmValue);
            $equityCurve[] = [
                'time' => $bar['candle_time'],
                'equity' => $equity,
            ];

            if ($prevEquity > 0.0) {
                $periodReturns[] = ($equity - $prevEquity) / $prevEquity;
            }
            $prevEquity = $equity;
        }

        $diagnostics['completed_trades'] = count($trades);
        [$zeroStatus, $explanation] = $this->summarizeDiagnostics($diagnostics, $strategy->code, $instrument->symbol);
        $diagnostics['zero_trade_status'] = $zeroStatus;
        $diagnostics['explanation'] = $explanation;

        $tradePnls = array_column($trades, 'net_pnl');
        $equityValues = array_merge([$capitalStart], array_column($equityCurve, 'equity'));

        $winRateData = $this->performanceMath->winRate($tradePnls);
        $pfData = $this->performanceMath->profitFactor($tradePnls);
        $mddData = $this->performanceMath->maximumDrawdown($equityValues);
        $expectancyData = $tradePnls !== []
            ? $this->performanceMath->expectancy($tradePnls)
            : ['expectancy_amount' => 0.0];

        $periodsPerYear = $this->performanceMath->periodsPerYearForTimeframe($timeframe);
        $sharpeValue = 0.0;
        $sortinoValue = null;
        if (count($periodReturns) >= 2) {
            try {
                $sharpeValue = $this->performanceMath->sharpeRatio($periodReturns, 0.0, $periodsPerYear)['annualized_sharpe'];
            } catch (InvalidArgumentException) {
                $sharpeValue = 0.0;
            }
            try {
                $sortinoValue = $this->performanceMath->sortinoRatio($periodReturns, 0.0, $periodsPerYear)['annualized_sortino'];
            } catch (InvalidArgumentException) {
                $sortinoValue = null;
            }
        }

        $finalCapital = $equityCurve !== [] ? $equityCurve[count($equityCurve) - 1]['equity'] : $capitalStart;

        return BacktestResult::query()->create([
            'user_id' => $userId,
            'strategy_id' => $strategy->id,
            'instrument_id' => $instrument->id,
            'timeframe' => $timeframe,
            'period_start' => $candles[$evalStartIdx]['candle_time'],
            'period_end' => $candles[$loopEnd - 1]['candle_time'],
            'initial_capital' => $capitalStart,
            'final_capital' => $finalCapital,
            'total_trades' => count($trades),
            'win_rate' => $winRateData['win_rate_pct'],
            'profit_factor' => $pfData['profit_factor'],
            'max_drawdown_pct' => $mddData['max_drawdown_pct'],
            'sharpe_ratio' => $sharpeValue,
            'expectancy' => $expectancyData['expectancy_amount'],
            'equity_curve' => $equityCurve,
            'metrics_json' => [
                'gross_profit' => $pfData['gross_profit'],
                'gross_loss' => $pfData['gross_loss'],
                'profit_factor' => $pfData['profit_factor'],
                'profit_factor_zero_loss' => $pfData['profit_factor'] === null && $pfData['gross_profit'] > 0.0,
                'profit_factor_display' => ($pfData['profit_factor'] === null && $pfData['gross_profit'] > 0.0)
                    ? 'INF (0 losses)'
                    : number_format((float) ($pfData['profit_factor'] ?? 0.0), 4, '.', ''),
                'max_drawdown_amount' => $mddData['max_drawdown_amount'],
                'annualization_periods' => $periodsPerYear,
                'annualized_sortino' => $sortinoValue,
                'is_demo_candles' => $isDemoCandles,
                'effective_trading_style' => $style->value,
                'trades' => $trades,
                'trades_sample' => array_slice($trades, -20),
                'resolved_parameters' => $resolvedParams,
                'diagnostics' => $diagnostics,
            ],
            'is_out_of_sample' => $outOfSampleOnly,
        ]);
    }

    /**
     * Build zero-trade diagnostic classification and human-readable explanation.
     *
     * @param  array<string, mixed>  $diagnostics
     * @return array{0: string, 1: string}
     */
    private function summarizeDiagnostics(array $diagnostics, string $strategyCode, string $symbol): array
    {
        if ((int) $diagnostics['completed_trades'] > 0) {
            return [
                'EXECUTED',
                sprintf(
                    'Executed %d completed trade(s) from %d BUY signal(s) across %d evaluated %s candle(s).',
                    $diagnostics['completed_trades'],
                    $diagnostics['buy_signals'],
                    $diagnostics['candles_evaluated'],
                    $diagnostics['timeframe']
                ),
            ];
        }

        if ((int) $diagnostics['candles_evaluated'] <= 0) {
            return [
                'INSUFFICIENT_DATA',
                sprintf('Insufficient %s candles for %s after indicator warm-up.', $diagnostics['timeframe'], $symbol),
            ];
        }

        if ((int) $diagnostics['buy_signals'] === 0) {
            return [
                'NO_SIGNAL',
                sprintf(
                    'No trades executed because %s generated 0 BUY signals across %d evaluated %s candle(s) on %s.',
                    $strategyCode,
                    $diagnostics['candles_evaluated'],
                    $diagnostics['timeframe'],
                    $symbol
                ),
            ];
        }

        $buckets = [
            'QUANTITY_ZERO' => (int) $diagnostics['rejected_zero_quantity'],
            'INSUFFICIENT_CAPITAL' => (int) $diagnostics['rejected_insufficient_capital'],
            'RISK_LIMIT_EXCEEDED' => (int) $diagnostics['rejected_risk_limits'],
            'EXECUTION_REJECTED' => (int) $diagnostics['rejected_execution'],
        ];
        arsort($buckets);
        $topReason = (string) array_key_first($buckets);

        $reasonDetail = match ($topReason) {
            'QUANTITY_ZERO' => 'all were rejected by 1% risk-per-trade whole-share position sizing constraints (quantity = 0)',
            'INSUFFICIENT_CAPITAL' => 'available virtual capital was insufficient to purchase 1 share including brokerage & taxes',
            'RISK_LIMIT_EXCEEDED' => 'daily loss or aggregate portfolio exposure risk limits blocked entry',
            default => 'order validation constraints (stop-loss/target levels) rejected entry',
        };

        return [
            $topReason,
            sprintf(
                'No trades executed because the strategy generated %d BUY signal(s), but %s.',
                $diagnostics['buy_signals'],
                $reasonDetail
            ),
        ];
    }
}
