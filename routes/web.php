<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\AutomationController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LearningController;
use App\Http\Controllers\MarketDataConnectionController;
use App\Http\Controllers\MarketDataController;
use App\Http\Controllers\MarketIntelligenceController;
use App\Http\Controllers\PaperOrderController;
use App\Http\Controllers\StrategyBacktestController;
use App\Http\Controllers\TelegramSettingsController;
use App\Http\Controllers\TradingViewIntegrationController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return Auth::check()
        ? redirect()->route('dashboard')
        : redirect()->route('login');
});

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:auth-login')
        ->name('login.submit');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])
        ->middleware('throttle:auth-register')
        ->name('register.submit');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::post('/paper-orders', [PaperOrderController::class, 'store'])
        ->middleware('throttle:paper-orders')
        ->name('paper-orders.store');
    Route::post('/paper-orders/{order}/cancel', [PaperOrderController::class, 'cancel'])
        ->middleware('throttle:paper-orders')
        ->name('paper-orders.cancel');
    Route::post('/paper-orders/{order}/fill-demo', [PaperOrderController::class, 'fillDemo'])
        ->middleware('throttle:paper-orders')
        ->name('paper-orders.fill-demo');
    Route::post('/watchlist/{instrument}/demo-price', [PaperOrderController::class, 'updateDemoPrice'])
        ->middleware('throttle:paper-orders')
        ->name('watchlist.demo-price');
    Route::post('/portfolio/reset-demo', [PaperOrderController::class, 'resetDemoPortfolio'])
        ->middleware('throttle:paper-orders')
        ->name('portfolio.reset-demo');

    Route::get('/market-data/candles', [MarketDataController::class, 'candles'])->name('market-data.candles');
    Route::get('/intelligence/snapshot', [MarketIntelligenceController::class, 'snapshot'])->name('intelligence.snapshot');
    Route::post('/intelligence/compute', [MarketIntelligenceController::class, 'compute'])
        ->middleware('throttle:automation')
        ->name('intelligence.compute');
    Route::post('/market-data/import-csv', [MarketDataController::class, 'importCsv'])
        ->middleware('throttle:csv-import')
        ->name('market-data.import-csv');
    Route::post('/market-data/seed-demo', [MarketDataController::class, 'seedDemo'])
        ->middleware('throttle:csv-import')
        ->name('market-data.seed-demo');

    Route::get('/strategies', [StrategyBacktestController::class, 'index'])->name('strategies.index');
    Route::post('/strategies/{strategy}/toggle-auto', [StrategyBacktestController::class, 'toggleAuto'])
        ->middleware('throttle:automation')
        ->name('strategies.toggle-auto');
    Route::post('/strategies/{strategy}/settings', [StrategyBacktestController::class, 'updateSettings'])
        ->middleware('throttle:automation')
        ->name('strategies.update-settings');
    Route::post('/strategies/run-automation', [StrategyBacktestController::class, 'runAutomation'])
        ->middleware('throttle:automation')
        ->name('strategies.run-automation');
    Route::post('/backtests/run', [StrategyBacktestController::class, 'runBacktest'])
        ->middleware('throttle:backtests')
        ->name('backtests.run');

    Route::get('/automation/status', [AutomationController::class, 'status'])
        ->middleware('throttle:automation-status')
        ->name('automation.status');
    Route::get('/automation/logs', [AutomationController::class, 'logs'])->name('automation.logs');
    Route::post('/automation/start', [AutomationController::class, 'start'])
        ->middleware('throttle:automation')
        ->name('automation.start');
    Route::post('/automation/pause', [AutomationController::class, 'pause'])
        ->middleware('throttle:automation')
        ->name('automation.pause');
    Route::post('/automation/resume', [AutomationController::class, 'resume'])
        ->middleware('throttle:automation')
        ->name('automation.resume');
    Route::post('/automation/emergency-stop', [AutomationController::class, 'emergencyStop'])
        ->middleware('throttle:automation')
        ->name('automation.emergency-stop');
    Route::post('/automation/emergency-clear', [AutomationController::class, 'clearEmergencyStop'])
        ->middleware('throttle:automation')
        ->name('automation.emergency-clear');
    Route::post('/automation/close-all', [AutomationController::class, 'closeAllPositions'])
        ->middleware('throttle:automation')
        ->name('automation.close-all');
    Route::post('/automation/scan-now', [AutomationController::class, 'scanNow'])
        ->middleware('throttle:automation')
        ->name('automation.scan-now');
    Route::post('/automation/simulation-mode', [AutomationController::class, 'updateSimulationMode'])
        ->middleware('throttle:automation')
        ->name('automation.simulation-mode');
    Route::post('/automation/live-paper-portfolio', [AutomationController::class, 'createLiveMarketPaperPortfolio'])
        ->middleware('throttle:automation')
        ->name('automation.live-paper-portfolio');
    Route::post('/automation/portfolio/select', [AutomationController::class, 'selectPortfolio'])
        ->middleware('throttle:automation')
        ->name('automation.select-portfolio');
    Route::post('/automation/global-emergency-stop', [AutomationController::class, 'globalEmergencyStop'])
        ->middleware('throttle:automation')
        ->name('automation.global-emergency-stop');
    Route::post('/automation/global-emergency-clear', [AutomationController::class, 'clearGlobalEmergencyStop'])
        ->middleware('throttle:automation')
        ->name('automation.global-emergency-clear');

    // Integration Setup Center & Market Data Connection Center (Admin-only)
    Route::get('/settings/integrations', [MarketDataConnectionController::class, 'integrations'])->name('settings.integrations');
    Route::post('/settings/integrations/test-scanner', [MarketDataConnectionController::class, 'testScanner'])->name('settings.integrations.test-scanner');
    Route::post('/settings/integrations/diagnostics', [MarketDataConnectionController::class, 'runDiagnostics'])->name('settings.integrations.diagnostics');
    Route::post('/settings/integrations/queue-diagnostic', [MarketDataConnectionController::class, 'dispatchQueueDiagnostic'])->name('settings.integrations.queue-diagnostic');
    Route::get('/market-data/connections', [MarketDataConnectionController::class, 'index'])->name('market-data.connections');
    Route::post('/market-data/connections/save', [MarketDataConnectionController::class, 'saveSettings'])->name('market-data.connections.save');
    Route::get('/market-data/oauth/redirect', [MarketDataConnectionController::class, 'redirectOAuth'])->name('market-data.oauth.redirect');
    Route::get('/market-data/oauth/callback', [MarketDataConnectionController::class, 'handleOAuthCallback'])->name('market-data.oauth.callback');
    Route::post('/market-data/connections/disconnect', [MarketDataConnectionController::class, 'disconnect'])->name('market-data.connections.disconnect');
    Route::post('/market-data/connections/test', [MarketDataConnectionController::class, 'testConnection'])->name('market-data.connections.test');
    Route::post('/market-data/connections/sync-instruments', [MarketDataConnectionController::class, 'syncInstruments'])->name('market-data.connections.sync-instruments');
    Route::post('/market-data/connections/backfill', [MarketDataConnectionController::class, 'backfill'])->name('market-data.connections.backfill');
    Route::post('/market-data/connections/backfill-all', [MarketDataConnectionController::class, 'backfillAll'])->name('market-data.connections.backfill-all');
    Route::post('/market-data/connections/retry-failed-backfill', [MarketDataConnectionController::class, 'retryFailedBackfill'])->name('market-data.connections.retry-failed-backfill');
    Route::post('/market-data/connections/refresh-quotes', [MarketDataConnectionController::class, 'refreshQuotes'])->name('market-data.connections.refresh-quotes');
    Route::post('/market-data/watchlist/{instrument}/toggle', [MarketDataConnectionController::class, 'toggleWatchlist'])->name('market-data.watchlist.toggle');

    // TradingView Integration Center & Audit Logs
    Route::get('/tradingview', [TradingViewIntegrationController::class, 'index'])->name('tradingview.index');
    Route::post('/tradingview/settings', [TradingViewIntegrationController::class, 'updateSettings'])->name('tradingview.settings');
    Route::post('/tradingview/test-webhook', [TradingViewIntegrationController::class, 'sendTestWebhook'])->name('tradingview.test-webhook');

    Route::get('/learning', [LearningController::class, 'index'])->name('learning.index');
    Route::post('/learning/investigate-pending', [LearningController::class, 'investigatePending'])
        ->middleware('throttle:automation')
        ->name('learning.investigate-pending');
    Route::post('/learning/experiments/{experiment}/validate', [LearningController::class, 'validateExperiment'])
        ->middleware('throttle:automation')
        ->name('learning.experiments.validate');
    Route::post('/learning/experiments/{experiment}/promote', [LearningController::class, 'promoteExperiment'])
        ->middleware('throttle:automation')
        ->name('learning.experiments.promote');
    Route::post('/learning/alerts/{alert}/read', [LearningController::class, 'markAlertRead'])
        ->middleware('throttle:automation')
        ->name('learning.alerts.read');

    // Authenticated Telegram Bot Linking & Notification Preferences (User-scoped)
    Route::get('/settings/telegram', [TelegramSettingsController::class, 'index'])->name('settings.telegram');
    Route::post('/settings/telegram/token', [TelegramSettingsController::class, 'generateToken'])
        ->middleware('throttle:automation')
        ->name('settings.telegram.token');
    Route::post('/settings/telegram/test', [TelegramSettingsController::class, 'sendTest'])
        ->middleware('throttle:2,1')
        ->name('settings.telegram.test');
    Route::post('/settings/telegram/preferences', [TelegramSettingsController::class, 'updatePreferences'])
        ->middleware('throttle:automation')
        ->name('settings.telegram.preferences');
    Route::post('/settings/telegram/unlink', [TelegramSettingsController::class, 'unlink'])
        ->middleware('throttle:automation')
        ->name('settings.telegram.unlink');
    Route::post('/settings/telegram/webhook-sync', [TelegramSettingsController::class, 'syncWebhook'])
        ->middleware('throttle:automation')
        ->name('settings.telegram.webhook-sync');
});
