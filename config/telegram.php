<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Telegram Bot Configuration (Phase 3 - Paper Notification & Read-Only Ops)
    |--------------------------------------------------------------------------
    | Real-money trading, strategy parameter mutation, and unattended broker
    | execution remain permanently disabled and cannot be enabled via Telegram.
    */
    'enabled' => (bool) env('TELEGRAM_ENABLED', false),
    'bot_token' => env('TELEGRAM_BOT_TOKEN'),
    'bot_username' => env('TELEGRAM_BOT_USERNAME'),
    'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
    'webhook_url' => env('TELEGRAM_WEBHOOK_URL'),
    'auto_register_enabled' => (bool) env('TELEGRAM_AUTO_REGISTER_WEBHOOK', false),
    'allow_production_webhook_registration' => (bool) env('TELEGRAM_ALLOW_PRODUCTION_WEBHOOK', false),
    'blocked_production_hosts' => ['sta.techdwar.com'],
    'api_base_url' => rtrim((string) env('TELEGRAM_API_BASE_URL', 'https://api.telegram.org'), '/'),
    'timeout_seconds' => (int) env('TELEGRAM_TIMEOUT_SECONDS', 10),
    'link_token_ttl_minutes' => (int) env('TELEGRAM_LINK_TOKEN_TTL_MINUTES', 15),
    'webhook_rate_limit_per_minute' => (int) env('TELEGRAM_WEBHOOK_RATE_LIMIT', 60),
    'max_payload_bytes' => (int) env('TELEGRAM_MAX_PAYLOAD_BYTES', 32768),
    'retry_attempts' => (int) env('TELEGRAM_RETRY_ATTEMPTS', 3),
    'retry_backoff_seconds' => [5, 15, 45],
];
