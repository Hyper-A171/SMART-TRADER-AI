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
        // Only affects scoped, validated LIVE_MARKET_PAPER entry rules.
        'paper_adaptation' => (bool) env('PAPER_LEARNING_ENABLED', true),
        'min_validation_trades' => (int) env('TRADING_MIN_VALIDATION_TRADES', 5),
        'statistical_min_trades' => (int) env('TRADING_STATISTICAL_MIN_TRADES', 10),
        'promotion_min_trades' => (int) env('TRADING_PROMOTION_MIN_TRADES', 10),
        'require_walk_forward_for_promotion' => (bool) env('TRADING_REQUIRE_WF_PROMOTION', true),
        'require_bonferroni_promotion' => (bool) env('TRADING_REQUIRE_BONFERRONI_PROMOTION', true),
        'full_statistical_sample_target' => (int) env('TRADING_FULL_STAT_SAMPLE_TARGET', 30),
        'min_decision_sample' => (int) env('TRADING_LEARNING_DECISION_MIN_SAMPLE', 5),
        'min_adaptive_confidence' => (float) env('TRADING_LEARNING_MIN_CONFIDENCE', 0.32),
        'rollback_min_trades' => (int) env('TRADING_ROLLBACK_MIN_TRADES', 5),
        'rollback_max_drawdown_pct' => (float) env('TRADING_ROLLBACK_MAX_DD_PCT', 4.0),
        'rollback_cooldown_days' => (int) env('TRADING_ROLLBACK_COOLDOWN_DAYS', 7),
        'optimization_enabled' => (bool) env('TRADING_OPTIMIZATION_ENABLED', true),
        'predictive' => [
            'enabled' => (bool) env('TRADING_PREDICTIVE_ENABLED', true),
            'shadow_mode' => (bool) env('TRADING_PREDICTIVE_SHADOW_MODE', true),
            'strategy_selection_enabled' => (bool) env('TRADING_STRATEGY_SELECTION_ENABLED', true),
            'min_candles' => (int) env('TRADING_PREDICTIVE_MIN_CANDLES', 35),
            'min_ev_after_costs' => (float) env('TRADING_PREDICTIVE_MIN_EV', 0.25),
            'min_confidence' => (float) env('TRADING_PREDICTIVE_MIN_CONFIDENCE', 0.45),
            'max_uncertainty' => (float) env('TRADING_PREDICTIVE_MAX_UNCERTAINTY', 0.55),
            'drift_brier_threshold' => (float) env('TRADING_PREDICTIVE_MAX_BRIER', 0.28),
            'drift_min_resolved' => (int) env('TRADING_PREDICTIVE_DRIFT_MIN_RESOLVED', 15),
        ],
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
        'automation_status_per_minute' => (int) env('TRADING_RATE_LIMIT_STATUS', 60),
        'tradingview_webhook_per_minute' => (int) env('TRADINGVIEW_WEBHOOK_RATE_LIMIT', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Phase P1 Autonomous Trading, NSE Exchange Calendar & Intraday Controls
    |--------------------------------------------------------------------------
    */
    'nse_calendar' => [
        'enforce_market_hours' => (bool) env('TRADING_ENFORCE_MARKET_HOURS', true),
        'calendar_unavailable' => (bool) env('TRADING_CALENDAR_UNAVAILABLE', false),
        'pre_open_time' => env('TRADING_NSE_PRE_OPEN_TIME', '09:00'),
        'open_time' => env('TRADING_NSE_OPEN_TIME', '09:15'),
        'close_time' => env('TRADING_NSE_CLOSE_TIME', '15:30'),
        'post_close_delay_minutes' => (int) env('TRADING_POST_CLOSE_DELAY_MINUTES', 10),
        'intraday_no_new_entry_after' => env('TRADING_INTRADAY_NO_NEW_ENTRY_AFTER', '15:00'),
        'intraday_square_off_at' => env('TRADING_INTRADAY_SQUARE_OFF_AT', '15:15'),
        'holidays' => [
            // Format: 'YYYY-MM-DD' => 'Holiday Name' (verify official NSE circular annually)
            '2026-01-26' => 'Republic Day',
            '2026-03-03' => 'Holi',
            '2026-03-26' => 'Shri Ram Navami',
            '2026-03-31' => 'Shri Mahavir Jayanti',
            '2026-04-03' => 'Good Friday',
            '2026-04-14' => 'Dr. Baba Saheb Ambedkar Jayanti',
            '2026-05-01' => 'Maharashtra Day',
            '2026-05-28' => 'Bakri Id',
            '2026-06-26' => 'Muharram',
            '2026-09-14' => 'Ganesh Chaturthi',
            '2026-10-02' => 'Mahatma Gandhi Jayanti',
            '2026-10-20' => 'Dussehra',
            '2026-11-10' => 'Diwali Balipratipada',
            '2026-11-24' => 'Guru Nanak Jayanti',
            '2026-12-25' => 'Christmas',
        ],
        'exceptional_sessions' => [
            // Example: '2026-11-08' => ['label' => 'Diwali Muhurat Trading', 'open' => '18:00', 'close' => '19:00', 'square_off' => '18:50', 'no_new_entry' => '18:45'],
        ],
    ],

    'automation' => [
        'enabled_in_environment' => (bool) env('TRADING_AUTOMATION_RUNNER_ENABLED', false),
        'scan_interval_minutes' => (int) env('TRADING_SCAN_INTERVAL_MINUTES', 15),
        'monitor_interval_minutes' => (int) env('TRADING_MONITOR_INTERVAL_MINUTES', 1),
        'daily_scan_time_ist' => env('TRADING_DAILY_SCAN_TIME_IST', '15:40'),
        'log_retention_days' => (int) env('TRADING_AUTOMATION_LOG_RETENTION_DAYS', 30),
        'polling_interval_seconds' => (int) env('TRADING_DASHBOARD_POLL_SECONDS', 15),
        'conservative_sl_before_target' => true,
        'max_candle_staleness_minutes' => [
            '1m' => (int) env('TRADING_STALE_1M_MINUTES', 15),
            '5m' => (int) env('TRADING_STALE_5M_MINUTES', 45),
            '15m' => (int) env('TRADING_STALE_15M_MINUTES', 90),
            '1h' => (int) env('TRADING_STALE_1H_MINUTES', 240),
            '1d' => (int) env('TRADING_STALE_1D_MINUTES', 5760),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Phase P2 Authorized NSE Market Data Infrastructure (Read-Only Data Only)
    |--------------------------------------------------------------------------
    */
    'market_data' => [
        'primary_provider' => env('MARKET_DATA_PRIMARY_PROVIDER', 'upstox'),
        'default_auth_mode' => env('MARKET_DATA_DEFAULT_AUTH_MODE', 'analytics_token'),
        'access_mode' => env('MARKET_DATA_ACCESS_MODE', 'OWNER_ONLY'),
        'auto_sync_enabled' => (bool) env('MARKET_DATA_AUTO_SYNC_ENABLED', false),
        'quote_poll_interval_seconds' => (int) env('MARKET_DATA_QUOTE_POLL_SECONDS', 60),
        'sync_batch_size' => (int) env('MARKET_DATA_SYNC_BATCH_SIZE', 250),
        'queue_worker_stale_minutes' => (int) env('QUEUE_WORKER_STALE_MINUTES', 15),
        'retry_attempts' => (int) env('MARKET_DATA_RETRY_ATTEMPTS', 2),
        'retry_backoff_ms' => (int) env('MARKET_DATA_RETRY_BACKOFF_MS', 400),
        'token_expiry_warning_days' => (int) env('MARKET_DATA_TOKEN_WARNING_DAYS', 14),
        // Opt in only after validating rate limits and the sub-minute scheduler.
        'fast_protection' => (bool) env('MARKET_DATA_FAST_PROTECTION', false),
        'max_quote_age_seconds' => (int) env('MARKET_DATA_MAX_QUOTE_AGE_SECONDS', 120),
        'delayed_quote_threshold_seconds' => (int) env('MARKET_DATA_DELAYED_QUOTE_SECONDS', 30),
        'history_lookback_days' => [
            '1m' => 5,
            '5m' => 15,
            '15m' => 30,
            '1h' => 90,
            '1d' => 365,
        ],
        'upstox' => [
            'base_url' => env('UPSTOX_API_BASE_URL', 'https://api.upstox.com'),
            'instruments_url' => env('UPSTOX_INSTRUMENTS_URL', 'https://assets.upstox.com/market-quote/instruments/exchange/NSE.json.gz'),
            'use_v3_endpoints' => (bool) env('UPSTOX_USE_V3_ENDPOINTS', true),
            'analytics_token_validity_days' => 365,
            'client_id' => env('UPSTOX_CLIENT_ID'),
            'client_secret' => env('UPSTOX_CLIENT_SECRET'),
            'redirect_uri' => env('UPSTOX_REDIRECT_URI'),
            'timeout_seconds' => (int) env('UPSTOX_HTTP_TIMEOUT_SECONDS', 15),
            'rate_limit_per_minute' => (int) env('UPSTOX_RATE_LIMIT_PER_MINUTE', 450),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | TradingView Webhook & Cross-Validation Controls
    |--------------------------------------------------------------------------
    */
    'webhook' => [
        'enabled' => (bool) env('TRADINGVIEW_WEBHOOK_ENABLED', false),
        'auth_mode' => env('TRADINGVIEW_WEBHOOK_AUTH_MODE', 'NATIVE_SECRET'),
        'shadow_mode' => (bool) env('TRADINGVIEW_SHADOW_MODE', true),
        'secret' => env('TRADINGVIEW_WEBHOOK_SECRET'),
        'signature_header' => 'X-Webhook-Signature',
        'timestamp_header' => 'X-Webhook-Timestamp',
        'nonce_header' => 'X-Webhook-Nonce',
        'max_age_seconds' => (int) env('TRADINGVIEW_WEBHOOK_MAX_AGE', 120),
        'replay_cache_ttl_seconds' => (int) env('TRADINGVIEW_WEBHOOK_REPLAY_TTL', 300),
        'max_payload_bytes' => 16384,
        'enforce_ip_allowlist' => (bool) env('TRADINGVIEW_ENFORCE_IP_ALLOWLIST', false),
        'allowed_ips' => [
            '52.89.214.238',
            '34.212.75.30',
            '54.218.53.128',
            '52.32.178.7',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Simulated NSE Slippage & Transaction Charges
    |--------------------------------------------------------------------------
    | Configurable paper-trading fee schedule assumptions (INR). Verify against
    | current SEBI/NSE/broker circulars before relying on them for live estimates.
    */
    'default_tick_size' => 0.05,
    'charges' => [
        'schedule_version' => '2024-10_PAPER_ASSUMPTION',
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
