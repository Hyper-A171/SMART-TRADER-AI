<?php

use App\Http\Controllers\Api\TelegramWebhookController;
use App\Http\Controllers\Api\TradingViewWebhookController;
use App\Http\Middleware\VerifyTelegramWebhook;
use App\Http\Middleware\VerifyTradingViewWebhook;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/tradingview', [TradingViewWebhookController::class, 'ingest'])
    ->middleware(['throttle:tradingview-webhook', VerifyTradingViewWebhook::class])
    ->name('api.webhooks.tradingview');

Route::post('/webhooks/telegram', [TelegramWebhookController::class, 'ingest'])
    ->middleware(['throttle:telegram-webhook', VerifyTelegramWebhook::class])
    ->name('api.webhooks.telegram');
