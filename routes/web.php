<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LearningController;
use App\Http\Controllers\MarketDataController;
use App\Http\Controllers\PaperOrderController;
use App\Http\Controllers\StrategyBacktestController;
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
    Route::post('/strategies/run-automation', [StrategyBacktestController::class, 'runAutomation'])
        ->middleware('throttle:automation')
        ->name('strategies.run-automation');
    Route::post('/backtests/run', [StrategyBacktestController::class, 'runBacktest'])
        ->middleware('throttle:backtests')
        ->name('backtests.run');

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
});
