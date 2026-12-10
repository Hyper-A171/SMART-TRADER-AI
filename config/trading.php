<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Paper Trading Safeguards
    |--------------------------------------------------------------------------
    | Real-money broker execution is permanently disabled in this platform.
    */
    'paper_only' => (bool) env('TRADING_PAPER_ONLY', true),
    'real_trading_enabled' => false,

    'default_exchange' => env('TRADING_DEFAULT_EXCHANGE', 'NSE'),
    'currency' => env('TRADING_CURRENCY', 'INR'),
    'timezone' => env('TRADING_TIMEZONE', 'Asia/Kolkata'),

    /*
    |--------------------------------------------------------------------------
    | Initial Virtual Capital & Risk Configuration
    |--------------------------------------------------------------------------
    */
    'initial_capital' => (float) env('TRADING_INITIAL_CAPITAL', 1000.00),
    'risk_per_trade_pct' => (float) env('TRADING_RISK_PER_TRADE_PCT', 1.00),
    'max_daily_loss_pct' => (float) env('TRADING_MAX_DAILY_LOSS_PCT', 3.00),
    'max_aggregate_open_risk_pct' => (float) env('TRADING_MAX_AGGREGATE_RISK_PCT', 3.00),
    'mandatory_stop_loss' => true,
    'allow_demo_price_override' => (bool) env('TRADING_ALLOW_DEMO_PRICE_OVERRIDE', env('APP_ENV') !== 'production'),
    'daily_vwap_rolling_period' => (int) env('TRADING_DAILY_VWAP_PERIOD', 20),

    /*
    |--------------------------------------------------------------------------
    | Self-Learning Validation Thresholds
    |--------------------------------------------------------------------------
    | Note: min_validation_trades is a preliminary engineering minimum, not
    | statistical proof of strategy edge on live markets.
    */
    'learning' => [
        'min_validation_trades' => (int) env('TRADING_MIN_VALIDATION_TRADES', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Route Rate Limits (requests per minute)
    |--------------------------------------------------------------------------
    */
    'rate_limits' => [
        'auth_per_minute' => (int) env('TRADING_RATE_LIMIT_AUTH', 5),
        'orders_per_minute' => (int) env('TRADING_RATE_LIMIT_ORDERS', 30),
        'csv_import_per_minute' => (int) env('TRADING_RATE_LIMIT_CSV', 10),
        'backtest_per_minute' => (int) env('TRADING_RATE_LIMIT_BACKTEST', 15),
        'automation_per_minute' => (int) env('TRADING_RATE_LIMIT_AUTOMATION', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | Future Webhook Security Preparation (Disabled until P2)
    |--------------------------------------------------------------------------
    */
    'webhook' => [
        'enabled' => false,
        'secret' => env('TRADINGVIEW_WEBHOOK_SECRET'),
        'signature_header' => 'X-Webhook-Signature',
        'timestamp_header' => 'X-Webhook-Timestamp',
        'nonce_header' => 'X-Webhook-Nonce',
        'max_age_seconds' => (int) env('TRADINGVIEW_WEBHOOK_MAX_AGE', 60),
        'replay_cache_ttl_seconds' => (int) env('TRADINGVIEW_WEBHOOK_REPLAY_TTL', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Simulated NSE Slippage & Transaction Charges
    |--------------------------------------------------------------------------
    | Realistic paper-trading fee model for NSE equities (INR).
    */
    'charges' => [
        'market_slippage_bps' => (float) env('TRADING_SLIPPAGE_BPS', 5.0), // 0.05%
        'intraday_brokerage_pct' => 0.0003, // 0.03% capped at Rs 20 per order
        'swing_brokerage_pct' => 0.0000, // 0% delivery brokerage
        'max_brokerage_per_order' => 20.00,
        'intraday_stt_sell_pct' => 0.00025, // 0.025% on sell side
        'swing_stt_pct' => 0.0010, // 0.10% on buy & sell
        'exchange_txn_pct' => 0.0000297, // 0.00297% NSE CM
        'sebi_turnover_pct' => 0.000001, // 0.0001%
        'intraday_stamp_buy_pct' => 0.00003, // 0.003% on buy side
        'swing_stamp_buy_pct' => 0.00015, // 0.015% on buy side
        'gst_pct' => 0.18, // 18% GST on brokerage + exchange + SEBI charges
    ],
];
