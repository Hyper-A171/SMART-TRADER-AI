<?php

namespace Database\Seeders;

use App\Enums\TradingStyle;
use App\Models\TradingStrategy;
use Illuminate\Database\Seeder;

class TradingStrategySeeder extends Seeder
{
    public function run(): void
    {
        $strategies = [
            [
                'code' => 'EMA_RSI_MOMENTUM',
                'name' => 'EMA 9/21 + RSI Momentum (Intraday)',
                'trading_style' => TradingStyle::Intraday->value,
                'status' => 'ACTIVE',
                'is_experimental' => false,
                'is_auto_enabled' => false,
                'description' => 'Buys when EMA(9) > EMA(21), RSI(14) is in momentum zone (50-70), and Close > VWAP/SMA20. Uses 1.5x ATR stop-loss and 1:2 Risk/Reward target.',
                'parameters' => [
                    'ema_fast' => 9,
                    'ema_slow' => 21,
                    'rsi_period' => 14,
                    'rsi_min' => 50,
                    'rsi_max' => 70,
                    'atr_sl_multiplier' => 1.5,
                    'reward_ratio' => 2.0,
                ],
                'risk_rules' => [
                    'risk_per_trade_pct' => 1.0,
                    'max_daily_loss_pct' => 3.0,
                    'mandatory_stop_loss' => true,
                ],
            ],
            [
                'code' => 'BOLLINGER_MEAN_REVERSION',
                'name' => 'Bollinger Band + RSI Mean Reversion (Swing)',
                'trading_style' => TradingStyle::Swing->value,
                'status' => 'ACTIVE',
                'is_experimental' => false,
                'is_auto_enabled' => false,
                'description' => 'Buys oversold pullbacks near Lower Bollinger Band (20, 2) with RSI(14) < 38 and non-trending ADX(14) < 30. Targets Middle Band (SMA 20).',
                'parameters' => [
                    'bb_period' => 20,
                    'bb_stddev' => 2.0,
                    'rsi_period' => 14,
                    'rsi_entry_max' => 38,
                    'adx_max' => 30,
                    'atr_sl_multiplier' => 1.5,
                ],
                'risk_rules' => [
                    'risk_per_trade_pct' => 1.0,
                    'max_daily_loss_pct' => 3.0,
                    'mandatory_stop_loss' => true,
                ],
            ],
            [
                'code' => 'SMA_ADX_BREAKOUT',
                'name' => 'SMA 20 + ADX Trend & RVOL Breakout (Swing)',
                'trading_style' => TradingStyle::Swing->value,
                'status' => 'EXPERIMENTAL',
                'is_experimental' => true,
                'is_auto_enabled' => false,
                'description' => 'Experimental trend-following breakout: Close > SMA(20), ADX(14) >= 20 with +DI > -DI, and Relative Volume >= 1.2x. Requires validation before auto-enable.',
                'parameters' => [
                    'sma_period' => 20,
                    'adx_period' => 14,
                    'adx_min' => 20,
                    'rvol_min' => 1.2,
                    'atr_sl_multiplier' => 2.0,
                    'reward_ratio' => 2.5,
                ],
                'risk_rules' => [
                    'risk_per_trade_pct' => 1.0,
                    'max_daily_loss_pct' => 3.0,
                    'mandatory_stop_loss' => true,
                ],
            ],
        ];

        foreach ($strategies as $strategy) {
            TradingStrategy::query()->updateOrCreate(
                ['code' => $strategy['code']],
                $strategy
            );
        }
    }
}
