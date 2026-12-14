# SMART TRADER AI — COMPLETE CODEBASE INTELLIGENCE & PROJECT STATUS AUDIT

**Audit Date:** 2026-12-14 (IST)  
**Project Root:** `C:\Project\SMART TRADER AI`  
**Git Branch / HEAD:** `fix/p0-security-risk-management` @ `7ec7404` (clean working tree)  
**Production Target:** `https://sta.techdwar.com` (Hostinger MariaDB `12.3.4-MariaDB-log` InnoDB)  
**Safety Baseline:** `TRADING_PAPER_ONLY=true` | `TRADING_REAL_ENABLED=false` | Zero real-money broker execution  

---

## 1. Executive Summary

**Smart Trader AI** is an NSE equity **paper-trading**, **market-intelligence**, **deterministic self-learning**, and **Telegram notification/ops** platform built on **Laravel 13 (`^13.17`)** and **PHP `8.4.28`**. Real-money trading is permanently disabled across configuration, controllers, console commands, queue jobs, and database constraints (`TRADING_PAPER_ONLY=true`, `TRADING_REAL_ENABLED=false`).

### What Is Actually Built & Verified Today
- **Deterministic Paper-Trading Engine (`PASS` on SQLite `:memory:`):** Full virtual portfolio lifecycle (default `₹1,000` capital, `1%` slippage-and-charge-inclusive per-trade risk limit, `3%` daily loss circuit breaker, `3%` aggregate open-risk cap, mandatory stop-loss, FIFO multi-lot BUY attribution, BUY cash reservation, SELL share reservation, intraday NSE calendar square-off, emergency stops, and portfolio isolation across `DEMO`, `HISTORICAL_REPLAY`, and `LIVE_MARKET_PAPER`).
- **Authorized Market Data & Open-Source Charting (`PASS` locally; live sync `NOT VERIFIED` automatically):** Free-first **Upstox v3 / Analytics Token** integration (1-year read-only token, gzip NSE instrument streaming, quote freshness checks, 10 validation rejection codes) paired with **TradingView Lightweight Charts v4.2.1** (Apache-2.0) and optional **TradingView Webhook** shadow/cross-validation (`NATIVE_SECRET` / `HMAC_RELAY`).
- **Autonomous Self-Learning Engine (`PASS` on SQLite `:memory:`):** Post-trade `afterCommit` investigation (`PostTradeInvestigationService`), point-in-time historical indicator reconstruction without future look-ahead, loss/win insight classification (`CONFIRMED` / `LIKELY` / `POSSIBLE` / `INSUFFICIENT_DATA`), deduplicated hypotheses (`owner_scope_id` unique constraint), chronological multi-fold walk-forward out-of-sample validation (`ExperimentValidationService`), and manual admin-only parameter promotion (`TradingStrategy` + `UserStrategySetting` isolation).
- **Telegram Bot Integration (`PASS` on SQLite `:memory:` + live `getMe`; live webhook/Hostinger `NOT VERIFIED`):** Secret-token webhook validation (`X-Telegram-Bot-Api-Secret-Token`), `update_id` deduplication, cryptographically random single-use `SHA-256` `/start <token>` linking bound to `telegram_chat_id` + `telegram_user_id`, read-only/pause bot commands, opt-in `database`-queued alerts for `LearningAlert` & filled orders/trades, token redaction, and readiness-gated webhook auto-registration (`trading:telegram-register-local`, `trading:telegram-sync`).

### Critical Reality Checks for the Next Assistant
1. **No Real Machine Learning Exists Yet:** Despite table names (`model_versions`, `learning_hypotheses`, `learning_experiments`), there is **zero Python**, **zero ML training/inference pipeline**, and **zero serialized `.pkl`/`.onnx` model artifacts**. Strategies are deterministic rule engines over classic technical indicators (`EMA`, `RSI`, `MACD`, `VWAP`, `ATR`, `ADX`, `Bollinger`, `OBV`, `Supertrend`).
2. **MariaDB / InnoDB Concurrency Tests Are Unverified (`5` Skipped):** `.env.testing` is absent and local `127.0.0.1:3306` refuses TCP connections. All `5` multi-process concurrency/deadlock tests in `tests/Feature/MySqlConcurrencyAndMigrationTest.php` skipped on SQLite `:memory:`.
3. **Hostinger Production DB Already Migrated (`29/29 [Ran]`), Local Env Warning Exists:** `php artisan migrate:status` against `u223765582_sta_trader` shows all `29` migrations `[Ran]` (Batch 1 + Batch 2), while dormant local `database/database.sqlite` only has `26` migrations. Meanwhile local `.env` currently has `TRADING_AUTOMATION_RUNNER_ENABLED=true`, `APP_DEBUG=true`, and `DB_DATABASE=u223765582_sta_trader` (`TRADING_AUTOMATION_RUNNER_ENABLED=false` in `.env.production`).
4. **Live Hostinger Runtime & Frontend Build Pending:** `public/build/manifest.json` does not exist (affecting `welcome.blade.php`), live Hostinger cron/queue-worker execution is `NOT VERIFIED`, and Telegram live webhook shows `has_url=false` (`pending=2` updates waiting).

---

## 2. Actual Technology Stack

| Layer | Configured / Installed Technology | Evidence Source |
| :--- | :--- | :--- |
| **Runtime** | PHP `^8.3` (running `8.4.28` CLI; extensions `bcmath`, `curl`, `gd`, `mbstring`, `mysqli`, `openssl`, `pdo_mysql`, `pdo_sqlite`, `zip`) | `composer.json`, `php -m` |
| **Backend Framework** | Laravel Framework `^13.17` (`13.46.0`) | `composer.json` |
| **Primary Database (Hostinger)** | MariaDB `12.3.4-MariaDB-log` (`InnoDB`, `utf8mb4_unicode_ci`, `READ-COMMITTED`, strict SQL mode) via Laravel `mysql` driver | `config/database.php`, `.env`, Hostinger read-only query |
| **Testing / Dormant Local DB** | SQLite `:memory:` (`phpunit.xml`), `database/database.sqlite` (`26` migrations) | `phpunit.xml`, `database/database.sqlite` |
| **Queue & Cache & Session** | `QUEUE_CONNECTION=database` (`jobs`, `failed_jobs` UUIDs); `.env`: `database` cache/session; `.env.production`: `file` cache/session | `.env`, `.env.production`, `config/queue.php` |
| **Frontend UI** | Server-rendered Blade + Bootstrap `5.3.3` (CDN) + `lightweight-charts@4.2.1` (CDN) + `chart.js@4.4.7` (CDN); Vite `8.0.0` + Tailwind CSS `4.0.0` in `package.json` (`welcome.blade.php` only) | `resources/views/layouts/app.blade.php`, `dashboard.blade.php`, `strategies/index.blade.php`, `package.json` |
| **Market Data Provider** | Upstox API v3 / Analytics Token (or OAuth 2.0 optional) + NSE gzip instrument master | `config/trading.php`, `UpstoxMarketDataProvider.php` |
| **Notifications / Bot** | Telegram Bot API (`https://api.telegram.org`) via Laravel HTTP client + queued jobs | `config/telegram.php`, `TelegramApiClient.php` |
| **Testing & Style QA** | PHPUnit `^12.5.12` (`12.5.48`), Laravel Pint `^1.27`, Mockery `^1.6`; no Larastan/PHPStan installed | `composer.json` |
| **Python / ML Stack** | **None installed or present in repository** | Full `*.py`/`*.ipynb`/`*.pkl`/`*.onnx` repo scan |

---

## 3. Complete Project Structure

Application-owned directories (excluding `vendor/`, `node_modules/`, `.git/`, `storage/`):

```text
SMART TRADER AI/
├── app/
│   ├── Console/Commands/        (13 Artisan commands: trading loop, sync, diagnostics, concurrency worker, Telegram)
│   ├── Contracts/               (MarketDataProviderInterface)
│   ├── Enums/                   (5 backed enums: OrderSide, OrderStatus, OrderType, PositionStatus, TradingStyle)
│   ├── Exceptions/              (PaperOrderRejectedException, TelegramApiException)
│   ├── Http/
│   │   ├── Controllers/         (11 web controllers + Api/TradingViewWebhookController, Api/TelegramWebhookController)
│   │   ├── Middleware/          (VerifyTelegramWebhook, VerifyTradingViewWebhook, VerifyWebhookSignature)
│   │   └── Requests/            (StorePaperOrderRequest)
│   ├── Jobs/                    (9 queued/sync jobs across trading, backfill, TV, learning, diagnostics, Telegram)
│   ├── Models/                  (31 Eloquent models covering trading, market data, learning, TV, and Telegram)
│   ├── Policies/                (7 authorization policies registered in AppServiceProvider)
│   ├── Providers/               (AppServiceProvider: policies, 8 named rate limiters, LearningAlert hook)
│   └── Services/
│       ├── Backtesting/         (BacktestService)
│       ├── Intelligence/        (MarketIntelligenceService)
│       ├── Learning/            (ExperimentValidationService, LearningPatternService, PostTradeInvestigationService)
│       ├── MarketData/          (7 core services + Providers/: Demo, HistoricalReplay, Upstox)
│       ├── Math/                (PerformanceMathService, StatisticsMathService, TechnicalIndicatorService)
│       ├── Strategy/            (StrategySignalEvaluator)
│       ├── Telegram/            (5 services: ApiClient, AccountLink, Command, Notification, WebhookRegistration)
│       ├── Trading/             (8 services: AutomatedTrading, AutomationControl, DecimalMath, ManualPaperTradingEngine, ProductionReadiness, RiskManagement, TransactionCharges, VirtualPortfolio)
│       └── TradingView/         (TradingViewSignalCrossValidationService)
├── bootstrap/                   (app.php routing + JSON exception config, providers.php)
├── config/                      (12 Laravel/app config files incl. trading.php, telegram.php, queue.php, database.php)
├── database/
│   ├── backups/                 (4 SQLite backup snapshots from pre-MySQL migration work)
│   ├── factories/               (UserFactory)
│   ├── migrations/              (29 migration files: core Laravel + trading + P0.5..P3 + Telegram)
│   └── seeders/                 (DatabaseSeeder, NseDemoWatchlistSeeder, TradingStrategySeeder)
├── public/                      (.htaccess; public/build/manifest.json currently missing)
├── resources/
│   ├── css/ & js/               (app.css Tailwind v4 entry, app.js minimal stub)
│   └── views/                   (11 Blade views across auth, dashboard, strategies, learning, automation, settings, tradingview)
├── routes/                      (web.php, api.php, console.php)
└── tests/
    ├── TestCase.php             (Safety guard blocking non-testing or non-`*_test`/`:memory:` DBs)
    ├── Feature/                 (19 feature test suites)
    └── Unit/                    (5 unit test suites)
```

---

## 4. Important File-by-File Documentation

### 4.1 Core Configuration & Providers

| Relative File Path | Responsibility & Implementation | Dependents | Status |
| :--- | :--- | :--- | :--- |
| `config/trading.php` | Master safety flags (`paper_only`, hardcoded `real_trading_enabled=false`), ₹1,000/1%/3% risk rules, `nse_calendar` timings/2026 holidays, automation staleness limits, Upstox v3 endpoints, TradingView webhook config, exact NSE brokerage/STT/GST/slippage rates. | Nearly all trading, market data, readiness, and TV services | **Complete** |
| `config/telegram.php` | Telegram bot enablement, token/secret/username env bindings, `webhook_url`, `auto_register_enabled`, `allow_production_webhook_registration`, `blocked_production_hosts`, rate limits (`60`), TTL (`15m`), retries (`3`). | All `App\Services\Telegram\*`, webhook middleware, jobs, commands | **Complete** |
| `config/queue.php` | Configures `QUEUE_CONNECTION` (`database`), `jobs` table, `retry_after => 90`, `after_commit => false`, `database-uuids` failed job storage. | Scheduler `--queued` jobs, Telegram & learning jobs | **Complete** |
| `config/database.php` | Configures `sqlite`, `mysql` (`strict => true`, `utf8mb4_unicode_ci`, SSL CA), `mariadb`, `pgsql`. | All models, migrations, `MySqlConcurrencyAndMigrationTest` | **Complete** |
| `app/Providers/AppServiceProvider.php` | Registers 7 model policies (`Gate::policy`), 8 `RateLimiter` rules (`auth-login`, `auth-register`, `paper-orders`, `csv-import`, `backtests`, `automation`, `automation-status`, `tradingview-webhook`, `webhooks`, `telegram-webhook`), and `LearningAlert::created` after-commit Telegram hook. | Auth routes, controllers, webhooks, learning alerts | **Complete** |
| `bootstrap/app.php` | Loads `web.php`, `api.php` (under `/api`), `console.php`, `/up` health endpoint; forces JSON exception rendering for `api/*`. | Global HTTP kernel | **Complete** |

### 4.2 Controllers & Middleware

| Relative File Path | Responsibility & Implementation | Dependents | Status |
| :--- | :--- | :--- | :--- |
| `app/Http/Controllers/AuthController.php` | Login, registration (auto-creates ₹1,000 `PaperPortfolio`), logout, session regeneration. | `web.php` guest/auth routes | **Complete** |
| `app/Http/Controllers/DashboardController.php` | Main cockpit: portfolio valuation/summary, active mode watchlist prices, open positions, orders, trades, decision logs, chart payload, P3 intelligence snapshot, automation status. | `dashboard.blade.php` | **Complete** |
| `app/Http/Controllers/PaperOrderController.php` | Manual paper BUY/SELL (`StorePaperOrderRequest`), order cancellation, demo LIMIT fill, user-isolated demo price update, ₹1,000 demo reset. Uses `PaperOrderPolicy`. | `dashboard.blade.php` | **Complete** |
| `app/Http/Controllers/AutomationController.php` | Agent status JSON, logs UI, start/pause/resume/emergency-stop/clear/close-all/scanNow, mode switching (`DEMO`/`HISTORICAL_REPLAY`/`LIVE_MARKET_PAPER`), portfolio selector, global admin emergency stop. | `dashboard.blade.php`, `automation/logs.blade.php` | **Complete** |
| `app/Http/Controllers/StrategyBacktestController.php` | Strategies & backtests UI, personal strategy auto-toggle & parameter customization (`TradingStrategyPolicy`), queued/sync backtest execution, manual automation trigger (blocked if env runner disabled). | `strategies/index.blade.php` | **Complete** |
| `app/Http/Controllers/LearningController.php` | Self-learning dashboard (user-scoped hypotheses, snapshots, investigations, alerts), pending trade investigation, walk-forward experiment validation, admin-only promotion (`LearningExperimentPolicy`), mark-alert-read (`LearningAlertPolicy`). | `learning/index.blade.php` | **Complete** |
| `app/Http/Controllers/MarketDataController.php` | Chart candles JSON endpoint (with indicators + trade markers + `OWNER_ONLY` live filter), CSV OHLCV import, demo candle seeding. | Dashboard Lightweight Charts JS | **Complete** |
| `app/Http/Controllers/MarketDataConnectionController.php` | Admin-only Integration Setup Center (`/settings/integrations`) & Upstox Connection Center (`/market-data/connections`): token save (preserves valid token unless `replace_token`), OAuth redirect/callback, test connection, instrument sync, batch backfill, queue diagnostic dispatch, dry-run scanner, diagnostics. | `settings/integrations.blade.php`, `market_data/connections.blade.php` | **Complete** |
| `app/Http/Controllers/MarketIntelligenceController.php` | `GET /intelligence/snapshot` & `POST /intelligence/compute` computing/persisting P3 behavioral/statistical telemetry snapshots under `OWNER_ONLY` checks. | Dashboard JS, API consumers | **Complete** |
| `app/Http/Controllers/TradingViewIntegrationController.php` | Admin-only TradingView connection settings UI and self-signed test webhook trigger. | `tradingview/index.blade.php` | **Complete** |
| `app/Http/Controllers/Api/TradingViewWebhookController.php` | Public webhook (`POST /api/webhooks/tradingview`): payload structure validation, `event_id` deduplication (`409`), secret sanitization, dispatches `ProcessTradingViewSignalJob` `afterCommit`. | External TradingView alerts | **Complete** |
| `app/Http/Controllers/TelegramSettingsController.php` | Authenticated `/settings/telegram`: shows masked link status, logs, webhook readiness gates; generates single-use token, saves preferences, unlinks, and admin-only manual webhook sync. | `settings/telegram.blade.php` | **Complete** |
| `app/Http/Controllers/Api/TelegramWebhookController.php` | Public webhook (`POST /api/webhooks/telegram`): validates JSON & `update_id`, deduplicates (`200 DUPLICATE`), dispatches `ProcessTelegramWebhookUpdateJob` `afterCommit`. | Telegram Bot API webhooks | **Complete** |
| `app/Http/Middleware/VerifyTradingViewWebhook.php` | Enforces enabled flag, 16KB body limit, optional IP allowlist, `NATIVE_SECRET` or `HMAC_RELAY` (`X-Webhook-Signature` + timestamp skew + `Cache::add` nonce replay check). | `routes/api.php` | **Complete** |
| `app/Http/Middleware/VerifyTelegramWebhook.php` | Enforces `telegram.enabled`, constant-time `hash_equals` on `X-Telegram-Bot-Api-Secret-Token`, and 32KB payload cap. | `routes/api.php` | **Complete** |
| `app/Http/Middleware/VerifyWebhookSignature.php` | Earlier generic HMAC signature middleware prepared for future webhooks; superseded on `/api/webhooks/tradingview` by `VerifyTradingViewWebhook`. | None currently wired in routes | **Potentially Redundant** |

### 4.3 Domain Services

| Relative File Path | Responsibility & Implementation | Dependents | Status |
| :--- | :--- | :--- | :--- |
| `app/Services/Trading/ManualPaperTradingEngine.php` | Transactional paper order engine (`DB::transaction` + `lockForUpdate`): cash/share reservation, FIFO lot allocation across partial/full closes, simulated charges/slippage, `PaperTrade` completion, dispatches `InvestigateCompletedTradeJob` + `TelegramNotificationService` `afterCommit`. Supports internal `$replayExecutionPriceOverride`. | `PaperOrderController`, `AutomatedTradingService`, `AutomationControlService`, `TradingViewSignalCrossValidationService` | **Complete** |
| `app/Services/Trading/AutomatedTradingService.php` | Multi-timeframe strategy scanner (`scanPortfolio`, `evaluateAndExecute`): enforces schedule/market hours, `OWNER_ONLY` live-feed strictness, `auto:{portfolio}:{strategy}:{inst}:{tf}:{candle}:{side}` idempotency, next-session queued signal processing (`1d`), SL/Target/LIMIT monitoring, EOD intraday square-off, outage/recovery alert deduplication. | `RunAutomatedStrategyJob`, `MonitorPaperPositionsJob`, commands, controllers | **Complete** |
| `app/Services/Trading/AutomationControlService.php` | Runtime paper-only/runner checks, global & portfolio emergency stops (cancels open `auto:*` BUYs), pause/resume, close-all with fresh live-quote enforcement, auto-pause, `AutomationHeartbeat` tracking. | Jobs, commands, controllers, Telegram commands | **Complete** |
| `app/Services/Trading/RiskManagementService.php` | Slippage-and-charge-inclusive risk sizing (`evaluateSimulatedBuyState`, live portfolio risk checks): enforces mandatory SL direction, `1%` per-trade risk, `3%` daily loss circuit breaker, `3%` cumulative open-position risk, safe position-averaging math. | `ManualPaperTradingEngine`, `BacktestService`, `AutomatedTradingService` | **Complete** |
| `app/Services/Trading/VirtualPortfolioService.php` | Deterministic active/live-paper portfolio retrieval, session selector, IST daily P&L reset, portfolio valuation & metrics (`getSummary`, Sharpe/drawdown/win-rate), mode-strict `resolveMarketPrice()` (`0.0` if live quote stale/missing). | Controllers, engines, Telegram commands | **Complete** |
| `app/Services/Trading/TransactionChargesService.php` | Deterministic NSE equity charges (intraday 0.03% capped ₹20 / swing 0%, STT, NSE txn, SEBI, stamp duty, 18% GST) + BPS slippage simulation (`LIMIT` incurs 0 slippage). | `ManualPaperTradingEngine`, `RiskManagementService`, `BacktestService` | **Complete** |
| `app/Services/Trading/DecimalMath.php` | `bcmath` helper wrappers (`add`, `sub`, `mul`, `div`, scale 4) avoiding binary float drift in financial balances. | Portfolio, engine, risk, charges | **Complete** |
| `app/Services/Trading/ProductionReadinessService.php` | Evaluates 14 readiness gates (`provider_auth`, `owner_licensing`, `fresh_quotes`, `indicator_history`, `database_migrations`, `mysql_concurrency`, `scheduler_heartbeat`, `queue_worker`, `investigation_health`, `learning_pipeline`, `risk_paper_safety`, `emergency_stop`, `owner_activation`, `tradingview_optional`) returning `status` + explicit `health_status`. | `MarketDataConnectionController`, `TelegramWebhookRegistrationService`, `integrations.blade.php` | **Complete** |
| `app/Services/Strategy/StrategySignalEvaluator.php` | Evaluates 3 deterministic strategies (`EMA_RSI_MOMENTUM`, `BOLLINGER_MEAN_REVERSION`, `SMA_ADX_BREAKOUT`) with strict parameter schema/bound validation (`validateParametersForCode`) and dynamic warmup bar calculation. | `AutomatedTradingService`, `BacktestService`, `ExperimentValidationService`, `TradingViewSignalCrossValidationService` | **Complete** |
| `app/Services/Backtesting/BacktestService.php` | Runs historical OHLCV simulations using identical `RiskManagementService`, `TransactionChargesService`, and whole-share sizing; supports explicit out-of-sample index slices (`evalStartOverride`, `evalEndOverride`) and `onlyDemo` isolation; persists `BacktestResult`. | `StrategyBacktestController`, `ExperimentValidationService`, `RunStrategyBacktestJob` | **Complete** |
| `app/Services/Intelligence/MarketIntelligenceService.php` | Computes P3 statistical/behavioral proxies (`TRENDING_BULLISH`/`BEARISH`/`HIGH_VOLATILITY_BREAKOUT`/`CHOPPY_RANGE`, bounded RSI/BB/Z-score `fear_greed_index`, RVOL/Z-score `panic_selling`/`fomo_buying`, `breadth_ratio`, pairwise correlation, portfolio `sortinoRatio`). Persists `MarketIntelligenceSnapshot`. | `DashboardController`, `MarketIntelligenceController` | **Complete** |
| `app/Services/Learning/PostTradeInvestigationService.php` | Investigates every completed `PaperTrade` using point-in-time candles strictly `<= asOf` (UTC/IST aligned, zero future look-ahead), detects P&L calculation drift, SL/regime/R:R/slippage causes, classifies findings (`CONFIRMED`..`INSUFFICIENT_DATA`), records winning patterns, triggers `LearningPatternService`. | `InvestigateCompletedTradeJob`, `LearningController` | **Complete** |
| `app/Services/Learning/LearningPatternService.php` | Tracks recurring failure/win patterns per `(owner_scope_id, portfolio_id, strategy_id)`, creates hypotheses once `>= 2` supporting trades accrue (`Support >= 2`), generates `PROPOSED` experiments with valid rule-parameter adjustments, deduplicates `LearningAlert` via DB unique key, records investigation failure/recovery alerts. | `PostTradeInvestigationService`, `InvestigateCompletedTradeJob`, `ExperimentValidationService` | **Complete** |
| `app/Services/Learning/ExperimentValidationService.php` | Validates `PROPOSED` experiments via out-of-sample backtests + rolling chronological multi-fold `validateWalkForward()` with hypothesis-window overlap exclusion, minimum completed trade threshold (`config('trading.learning.min_validation_trades', 5)`), baseline hash locking, and admin-only `promoteExperiment()` preserving other auto-enabled users' `custom_parameters`. | `LearningController` | **Complete** |
| `app/Services/Math/TechnicalIndicatorService.php` | Pure tested implementations of `sma`, `ema`, `rsi`, `macd`, `vwap` (daily reset + rolling), `atr`, `adx`, `bollingerBands`, `relativeVolume`, `obv`, `supertrend`. | Strategy evaluator, MarketData, Learning, Intelligence | **Complete** |
| `app/Services/Math/StatisticsMathService.php` | `mean`, `variance`, `standardDeviation`, `correlation`, `linearRegression`, `linearRegressionTrend`, `median`, `covariance`, `zScore`, `percentageReturns`, `logReturns`. | `MarketIntelligenceService`, `MarketDataService` | **Complete** |
| `app/Services/Math/PerformanceMathService.php` | `riskRewardRatio`, `positionSizing`, `maximumDrawdown`, `winRate`, `profitFactor`, `expectancy`, `sharpeRatio`, `sortinoRatio`. | `VirtualPortfolioService`, `BacktestService`, `MarketIntelligenceService` | **Complete** |
| `app/Services/MarketData/*` | `MarketDataService` (CSV import, demo seeding, candle lookup, replay clock, chart payloads), `MarketDataIngestionService` (sync runs, chunked instrument upsert, 1m->15m rollup), `MarketDataValidationService` (10 rejection codes), `MarketDataHealthService` (token expiry UTC/IST, cooldowns), `MarketDataAccessService` (`OWNER_ONLY`), `ExchangeCalendarService` (UTC<->IST conversion, NSE session hours/2026 holidays), `MarketDataProviderManager` + `UpstoxMarketDataProvider` (gzip streaming, v3 OHLC/LTP/status), `DemoMarketDataProvider`, `HistoricalReplayProvider`. | Dashboard, Trading, Intelligence, Backtesting, Learning, Readiness | **Complete** |
| `app/Services/TradingView/TradingViewSignalCrossValidationService.php` | Validates untrusted TradingView alerts, enforces `SHADOW_MODE`, cross-checks external signal against internal `StrategySignalEvaluator` + live feed before optional paper execution; persists `ExternalStrategySignal`. | `ProcessTradingViewSignalJob`, `TradingViewIntegrationController` | **Complete** |
| `app/Services/Telegram/*` | `TelegramApiClient` (`sendMessage`, `getMe`, `getWebhookInfo`, `setWebhook`, `[REDACTED_BOT_TOKEN]`), `TelegramAccountLinkService` (single-use SHA-256 token + `/start` binding + prefs + unlink), `TelegramCommandService`, `TelegramNotificationService`, `TelegramWebhookRegistrationService` (gated local & opted-in prod webhook sync). | Telegram controllers, jobs, Artisan commands, `AppServiceProvider`, `ManualPaperTradingEngine` | **Complete** |

### 4.4 Jobs, Console Commands & Policy Summary
- **Jobs (`9`):** All critical runtime jobs (`MonitorPaperPositionsJob`, `RunAutomatedStrategyJob`, `InvestigateCompletedTradeJob`, `ProcessTradingViewSignalJob`, `ProcessTelegramWebhookUpdateJob`, `SendTelegramNotificationJob`) implement `ShouldQueue`, bounded `$tries` (`2`–`3`) & `$backoff`, `ShouldBeUnique` (all except `SendTelegramNotificationJob`, which relies on DB `dedup_key`), and explicit `failed()` error logging. (`BackfillWatchlistCandlesJob`, `QueueHealthDiagnosticJob`, `RunStrategyBacktestJob` cover backfill batching, worker liveness heartbeat, and queued backtesting.)
- **Console Commands (`13`):** Operational commands cover `trading:sync-market-data`, `trading:monitor-positions`, `trading:run-automation`, `trading:queue-diagnostic`, `trading:prune-automation-logs`, `trading:diagnose-candles`, `trading:repair-candles`, `trading:concurrency-worker`, `trading:verify-mysql-migration`, `trading:provision-admin`, `trading:telegram-check`, `trading:telegram-register-local`, `trading:telegram-sync`.
- **Policies (`7`):** `BacktestResultPolicy`, `InstrumentPolicy`, `LearningAlertPolicy`, `LearningExperimentPolicy`, `PaperOrderPolicy`, `TradeErrorReportPolicy`, `TradingStrategyPolicy`.

---

## 5. Phase-by-Phase Implementation Audit

| Phase | Objective | Key Implementation & Migrations | Status | Deployment / Live Status |
| :--- | :--- | :--- | :---: | :--- |
| **Core / P0** | Core NSE paper trading, math engine, auth, IDOR & risk fixes | `2026_01_01_*`, `2026_01_02_*`; `P0AuthorizationAndSecurityTest` (7), `P0CumulativeRiskAndAveragingTest` (5), `PaperTradingEngineTest` (8), Math unit suites (19) | **PASS** (SQLite) | Migrated on `u223765582_sta_trader` (Batch 1) |
| **Phase P0.5** | Cross-user order collision (`portfolio_id` idempotency), zero-trade validation guard, cash/SELL reservation, FIFO accounting | `2026_01_03_000001`; `PhaseP05FixesAndIntegrityTest` (11) | **PASS** (SQLite) | Migrated (Batch 1); MariaDB concurrency `NOT VERIFIED` |
| **Phase P1 & P1.2** | Autonomous scheduled scanner/monitor, NSE calendar, replay price isolation, emergency stop, env runner guard on HTTP endpoints | `2026_01_04_000001`; `PhaseP1AutonomousTradingTest` (17) | **PASS** (SQLite) | Migrated (Batch 1); Hostinger cron `NOT VERIFIED`; local `.env` currently flips runner `true` |
| **Phase P2** | Real Upstox provider architecture, candle validation, `LIVE_MARKET_PAPER` isolation, TradingView webhook shadow validation | `2026_01_05_000001`; `PhaseP2RealDataAndTradingViewTest` (10) | **PASS** (SQLite / `Http::fake`) | Migrated (Batch 1); `7,950` market candles on Hostinger DB |
| **Phase P2.5** | Free-first Upstox 1-yr Analytics Token, gzip streaming under 128MB, TradingView optional, `ProductionReadinessService`, queue diagnostic | `2026_01_06_000001`; `PhaseP25FinalVerificationTest` (7), `PhaseP25FreeFirstTest` (7) | **PASS** (SQLite) / **PARTIAL** (Host) | Migrated (Batch 1); Hostinger `queue:work` & live backfill completion depend on operator setup |
| **Phase P3 (Quant)** | Statistics (`zScore`, `covariance`, `sortinoRatio`), `OBV`, `Supertrend`, `MarketIntelligenceService`, walk-forward validation, Lightweight Charts UI | `2026_01_07_000001`; `PhaseP3MarketIntelligenceTest` (4) | **PASS** (SQLite) | Migrated (Batch 1); works without Upstox token on demo/mock candles |
| **Phase P2 (Self-Learning) & P2.1** | Post-trade investigation, loss/win pattern classification, hypotheses, snapshots, UTC/IST alignment, mode isolation, `owner_scope_id` DB dedup | `2026_01_08_000001`, `2026_01_09_000001`; `PhaseP2SelfLearningEngineTest` (5), `PhaseP21IntegrityAndValidationTest` (5), `SelfLearningSystemTest` (5) | **PASS** (SQLite) | **Recently migrated on Hostinger (Batch 2)**; zero production trades (`0`) generated yet |
| **Phase P2.2 & P2.3** | Queue/scheduler/E2E readiness verification, readiness `health_status`, MariaDB concurrency & InnoDB audit | `PhaseP22EndToEndReadinessTest` (3), `MySqlConcurrencyAndMigrationTest` (5 skipped) | **PARTIAL** (**SQLite PASS / MariaDB NOT VERIFIED**) | Engine confirmed Hostinger **MariaDB `12.3.4` InnoDB**; multi-worker DB concurrency `NOT VERIFIED` |
| **Phase P3 (Telegram & Auto-Sync)** | Secure Bot API client, `/start` SHA-256 linking, webhook secret & dedup, commands, queued opt-in notifications, readiness-gated webhook auto-sync | `2026_01_07_900001`; `PhaseP3TelegramIntegrationTest` (8); live `getMe` + `getWebhookInfo` | **PASS** (Local tests + live `getMe`) / **NOT VERIFIED** (Live webhook) | Migrated on Hostinger (Batch 2); `has_url=false` (awaiting deploy + `queue:work` + domain sync) |

---

## 6. Trading Engine Architecture

### End-to-End Flow

```mermaid
flowchart TD
    MD["Market Data (Upstox v3 / CSV / Demo Seed / Replay Cursor)"] --> VAL["MarketDataValidationService (10 Rejection Codes, IST->UTC)"]
    VAL --> MC["market_candles & market_quotes (is_demo separated)"]
    MC --> SCHED["Scheduler (Asia/Kolkata, withoutOverlapping) or Manual HTTP"]
    SCHED -->|"Runner Gate + Emergency Stop Check"| EVAL["StrategySignalEvaluator (3 Rule Strategies)"]
    EVAL -->|"Signal + Mandatory SL + Target"| RISK["RiskManagementService (1% Trade / 3% Daily / 3% Aggregate)"]
    RISK -->|"Whole-share sizing <= Cap"| ENGINE["ManualPaperTradingEngine (DB Transaction + lockForUpdate)"]
    ENGINE -->|"BUY Reserve Cash / Fill"| POS["paper_orders & paper_positions (FIFO Lots)"]
    ENGINE -->|"SELL Reserve Shares / SL / Target / Intraday 15:15 Square-off"| TRADE["paper_trades (Net P&L + NSE Charges/Slippage)"]
    TRADE -->|"afterCommit"| INV["InvestigateCompletedTradeJob -> PostTradeInvestigationService"]
    TRADE -->|"afterCommit"| TGN["TelegramNotificationService -> SendTelegramNotificationJob"]
```

### Detailed Mechanics & Edge Cases
- **Three Execution Data Modes (`paper_portfolios.data_mode`):**
  1. `DEMO`: Uses simulated candles (`is_demo = true`) or `user_demo_quotes` / `instruments.last_price` (blocked in `APP_ENV=production` unless explicitly allowed).
  2. `HISTORICAL_REPLAY`: Advances deterministic `replay_cursor_at` without future leakage and passes internal `$replayExecutionPriceOverride` to `ManualPaperTradingEngine` without mutating shared `instruments.last_price`.
  3. `LIVE_MARKET_PAPER`: Restricted to the authorized `OWNER_ONLY` user (`MarketDataAccessService`). Strictly rejects stale (`> 120s`), `DISCONNECTED`, or demo fallback prices (`resolveMarketPrice()` returns `0.0`).
- **Execution Accounting Integrity:**
  - Single-row `PaperPortfolio` & `PaperPosition` locking inside `DB::transaction`.
  - BUY LIMIT orders lock `reserved_cash`; SELL orders lock `paper_positions.reserved_quantity` preventing overselling across concurrent requests.
  - Partial & full SELLs allocate cost basis proportionally across historical FIFO BUY lots via `TradeDecisionLog` (`buy_order_allocations`), persisting exact `DecimalMath` `decimal(16,4)` balances.
  - Idempotency keys are composite-unique per portfolio `(portfolio_id, idempotency_key)` and include timeframe for automated trades (`auto:{portfolio}:{strategy}:{instrument}:{tf}:{candle}:{side}`).
- **Gaps / Potential Inconsistencies Observed:**
  - No short-selling engine implemented for live equity execution (`PaperOrderRejectedException` / LONG-oriented position averaging; math service has short helpers prepared only).
  - Queue worker (`queue:work`) is not started automatically by `schedule:run` — Hostinger shared/cloud hosting must configure a separate 1-minute `queue:work --stop-when-empty` cron alongside `schedule:run`.

---

## 7. AI & Self-Learning System Audit

### Truth-Labeled Component Classification

| Component / File | Actual Mechanism | Classification | Honest Assessment |
| :--- | :--- | :--- | :--- |
| `StrategySignalEvaluator` | Fixed boolean rule checks over `EMA(9/21)`, `RSI(14)`, `SMA(20)`, `Bollinger(20,2)`, `ADX(14)`, `RVOL(20)`, `ATR(14)` | **Rule-Based Engine** (Zero ML) | Fully implemented deterministic evaluator; `SMA_ADX_BREAKOUT` defaults `EXPERIMENTAL` until validated. |
| `MarketIntelligenceService` | Weighted formulas combining `RSI`, Bollinger `%B`, `Z-score`, `ADX`, `OBV`, `Supertrend`, `breadth_ratio`, pairwise `correlation`/`covariance`, `Sortino` | **Quantitative Proxy Engine** | Implemented & persisted (`market_intelligence_snapshots`), zero predictive ML model or statistical backtest of proxy alpha. |
| `PostTradeInvestigationService` | Post-trade reconciliation + point-in-time candle indicator snapshot + categorical `if/elseif` diagnostics (`STOP_LOSS_IN_CHOPPY_MARKET`, `FEE_AND_SLIPPAGE_EROSION`, etc.) + correlation-vs-causation labels (`CONFIRMED`..`INSUFFICIENT_DATA`) | **Heuristic Diagnostic Engine** | Implemented with strict UTC/IST no-lookahead guarantees (`>= 20` bar minimum, staleness check). Not causal ML inference. |
| `LearningPatternService` | Counts recurring pattern categories per `(owner_scope_id, portfolio_id, strategy_id)`; generates deterministic parameter tweaks (`atr_sl_multiplier`, `reward_ratio`, `rsi_max`, `adx_min`) when `count >= 2` | **Rule-Heuristic Recommender** | Implemented; avoids single-trade noise, but tweaks fixed step deltas rather than Bayesian/grid/ML optimization. |
| `ExperimentValidationService` | Runs baseline vs candidate `BacktestService` across unseen tail + chronological rolling walk-forward folds (`>= 2` folds, non-overlapping hypothesis window, `min_validation_trades = 5`), locks baseline param hash, requires admin approval | **Deterministic Validation Gate** | Fully implemented guardrail; note `min_validation_trades = 5` is a preliminary engineering minimum, not statistical significance (`p`-value/Monte Carlo missing). |
| `ModelVersion` (`model_versions` table) | Stores `model_type`, `hyperparameters`, `validation_metrics`, `artifact_path` | **Schema / Audit Metadata Only** | No training job writes serialized models, Python subprocesses, LLM APIs, or sklearn/PyTorch inference. |
| **Python / External AI APIs** | None | **NOT IMPLEMENTED** | Zero `.py`, `.ipynb`, `.pkl`, `.onnx`, or AI SDK calls exist in repository. |

### What Is Required for a Genuine Adaptive AI Platform
1. Feature-store extraction pipeline exporting aligned multi-timeframe point-in-time feature vectors & forward-return/MFE/MAE labels without survivorship or look-ahead bias.
2. Offline Python ML sidecar/service (scikit-learn / LightGBM / PyTorch) writing versioned artifacts (`artifact_path` on `ModelVersion`) and exposing a local inference API or batch scorer with calibrated probabilities + feature importances (SHAP).
3. Statistical validation upgrades: higher sample minimums (`>= 30–100` out-of-sample trades), Deflated Sharpe / bootstrap confidence intervals, transaction-cost stress tests, and drift monitoring (`PSI` / calibration decay alerts).

---

## 8. Telegram Integration Audit

```mermaid
sequenceDiagram
    participant User as Web User (Auth)
    participant Web as TelegramSettingsController
    participant TG as Telegram Bot API
    participant WH as TelegramWebhookController (/api/webhooks/telegram)
    participant Q as Queue (database)
    participant Cmd as TelegramCommandService

    User->>Web: POST /settings/telegram/token
    Web-->>User: Single-use token shown once (SHA-256 stored, 15m TTL)
    User->>TG: /start <plain_token>
    TG->>WH: POST + X-Telegram-Bot-Api-Secret-Token
    WH->>WH: VerifyTelegramWebhook (hash_equals, <=32KB) + update_id dedup
    WH->>Q: Dispatch ProcessTelegramWebhookUpdateJob (afterCommit)
    Q->>Cmd: Verify token hash, bind chat_id + telegram_user_id under lockForUpdate
    Cmd->>TG: Reply "Telegram linked cleanly (PAPER ONLY)"
```

### Audit Checklist & Current Reality
- **Bot Client (`TelegramApiClient`):** Supports `sendMessage`, `getMe`, `getWebhookInfo`, `setWebhook` (HTTPS enforced). Redacts `[REDACTED_BOT_TOKEN]` from all exceptions/error strings. Live `getMe` verified against `@SmartTraderAI_AssistantBot` (`id=9272331509`, `is_bot=true`).
- **Webhook Endpoint & Auth:** `POST /api/webhooks/telegram` protected by `throttle:telegram-webhook` (`60/min/IP`) and `VerifyTelegramWebhook` (`telegram.enabled`, `hash_equals` on `X-Telegram-Bot-Api-Secret-Token`, 32KB cap). Note CSRF is naturally absent on `api.php`.
- **Account Linking & Security:** `@username` is ignored for authorization. Both `telegram_chat_id` and `telegram_user_id` must match active `telegram_links` rows. Expired, reused, or hijacked tokens are rejected.
- **Commands (`/start`, `/help`, `/status`, `/portfolio`, `/positions`, `/alerts`, `/pause`, `/unlink`):** Strictly scoped to caller's linked `user_id`; `/buy`, `/sell`, `/enable_real`, `/run_auto`, `/resume` return explicit refusal (`REJECTED`).
- **Notifications & Preferences:** Opt-in booleans (`notify_executions`, `notify_learning_alerts`, `notify_system_alerts`, `notify_daily_summary`) checked in `TelegramNotificationService`, queued `afterCommit` via `SendTelegramNotificationJob` (`$tries=3`, `[5, 15, 45]`, `429 Retry-After` mapped), logged in `telegram_notification_logs` with `dedup_key`.
- **Auto-Registration (`TelegramWebhookRegistrationService` & `trading:telegram-sync`):** Blocks registration unless `database_migrations === HEALTHY`, Telegram tables exist, `queue_worker === HEALTHY` (`database` queue verified), paper-only checks hold, valid secret (`>= 16` chars) + public HTTPS URL exist, and in `production` requires `TELEGRAM_ALLOW_PRODUCTION_WEBHOOK=true` + `APP_DEBUG=false`.
- **Unverified / Local Gaps:**
  - Live `getWebhookInfo` currently reports `has_url=false`, `pending=2`, `last_error=none` (not registered live yet).
  - Live queue worker processing on Hostinger & end-to-end delivery to a linked user phone chat remain `NOT VERIFIED`.
  - `.env` contains an unused `TELEGRAM_CHAT_ID` env key (never read by `config/telegram.php` — correctly ignored for security).

---

## 9. Database Architecture

- **Driver & Hostinger Engine:** Laravel `mysql` connection -> Hostinger `srv2204.hstgr.io:3306` / `u223765582_sta_trader` (**MariaDB `12.3.4-MariaDB-log`**, `InnoDB`, `utf8mb4_unicode_ci`, `READ-COMMITTED`, strict SQL mode). `u223765582_sta_user` only sees `information_schema` and `u223765582_sta_trader` (no separate `*_test` DB accessible).
- **Migrations (`29` total):**
  - `0001_01_01_000000..000002`: Laravel `users`, `password_reset_tokens`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`.
  - `2026_01_01_000001..000014`: Core domain (`instruments`, `market_candles`, `technical_indicators`, `trading_strategies`, `model_versions`, `paper_portfolios`, `paper_orders`, `paper_positions`, `paper_trades`, `backtest_results`, `trade_decision_logs`, `trade_error_reports`, `learning_experiments`, `learning_alerts`).
  - `2026_01_02_000001..000004`: Multi-user `is_admin`, `user_id` scoping, `user_strategy_settings`, `user_demo_quotes`.
  - `2026_01_03_000001`: P0.5 composite `(portfolio_id, idempotency_key)` uniqueness, BUY/SELL reservations, FIFO `buy_order_allocations`.
  - `2026_01_04_000001`: P1 `paper_portfolios` automation/mode/emergency columns, `automation_heartbeats`, `automation_logs`, P1 unique `trade_error_reports_trade_unique` + FK.
  - `2026_01_05_000001`: P2 Upstox provider (`market_data_provider_connections`, `market_data_sync_runs`, `market_quotes`, `market_data_quality_logs`), TradingView (`tradingview_webhook_events`, `external_strategy_signals`), `queued_strategy_signals`, candle source uniqueness `(instrument_id, timeframe, candle_time, is_demo, source)`.
  - `2026_01_06_000001`: P2.5 analytics token & expiry metadata on `market_data_provider_connections`.
  - `2026_01_07_000001`: P3 `market_intelligence_snapshots` + `learning_experiments.walk_forward_json`.
  - `2026_01_07_900001`: Phase 3 Telegram (`telegram_links`, `telegram_link_tokens`, `telegram_webhook_updates`, `telegram_notification_logs`).
  - `2026_01_08_000001`: P2 self-learning (`trade_investigations`, `trade_learning_insights`, `learning_hypotheses`, `strategy_performance_snapshots`, FK links).
  - `2026_01_09_000001`: P2.1 non-null `owner_scope_id` deduplication unique constraints on `learning_hypotheses` & `learning_alerts`.
- **Migration Currency & Ordering Note:**
  - **Hostinger (`u223765582_sta_trader`):** All **`29/29`** migrations `[Ran]` (`26` Batch 1 + `3` Batch 2). Production data snapshot previously observed includes `7,950`+ `market_candles`, `2` `paper_portfolios`, `10` watchlist `instruments`, `3` `trading_strategies`, `1` user, `0` `paper_orders`, `0` `paper_trades`.
  - **Dormant Local `database/database.sqlite`:** `26/29` applied (`2026_01_07_900001`, `2026_01_08_000001`, `2026_01_09_000001` pending).
  - **Chronological Quirk:** `2026_01_07_900001_phase_p3_telegram_integration` is dated earlier than `2026_01_08` / `2026_01_09` so existing Phase 2 rollback tests using `migrate:rollback --step=1` stay deterministic without modifying existing tests.
- **Unverified / Potential Data Issues:** InnoDB row-lock & deadlock handling under simultaneous processes (`MySqlConcurrencyAndMigrationTest`) has **NOT** been verified against live MariaDB in the current codebase state.

---

## 10. Security & Trading Safeguards Audit

### Flag Verification (`.env` vs `.env.production` — Credentials Redacted)

| Flag | `.env` (Local Workstation) | `.env.production` (Hostinger Config) | Assessment |
| :--- | :--- | :--- | :--- |
| `TRADING_PAPER_ONLY` | `true` | `true` | **PASS** |
| `TRADING_REAL_ENABLED` | `false` | `false` | **PASS** |
| `TRADING_AUTOMATION_RUNNER_ENABLED` | **`true` (WARNING: modified locally)** | **`false`** | **LOCAL WARNING** (must stay `false` in prod until readiness gates verified) |
| `TRADINGVIEW_SHADOW_MODE` | `true` | `true` | **PASS** |
| `MARKET_DATA_ACCESS_MODE` | `OWNER_ONLY` | `OWNER_ONLY` | **PASS** |
| `APP_ENV` / `APP_DEBUG` | `local` / `true` | `production` / `false` | **WARNING** (Local `.env` points to `u223765582_sta_trader` with `APP_DEBUG=true`) |
| `SESSION_SECURE_COOKIE` / `SESSION_ENCRYPT` | `false` / `false` | `true` / `true` | **PASS** |
| `TELEGRAM_ENABLED` / `AUTO_REGISTER` / `ALLOW_PROD` | `true` / `true` / `true` | `true` / `true` / `true` | **INFO** (Gated in prod by `APP_DEBUG=false`, `0` pending migrations, & `queue_worker=HEALTHY`) |

### Confirmed vs Theoretical Risks
- **Confirmed Local Operational Risk (Not Code Flaw):** `.env` on the workstation points `DB_DATABASE=u223765582_sta_trader` while `APP_DEBUG=true` and `TRADING_AUTOMATION_RUNNER_ENABLED=true`. Although `tests/TestCase.php` blocks PHPUnit from touching non-`_test` DBs, manual Artisan scripts/browser actions in local dev hit the Hostinger DB directly unless switched to an isolated local DB.
- **Confirmed Controls Verified:** IDOR/Policy authorization on learning, orders, backtests, and demo prices; CSRF on all `web.php` routes; timing-safe webhook verification (`VerifyTradingViewWebhook`, `VerifyTelegramWebhook`); Eloquent parameterized queries + `#[Fillable]` mass-assignment guards (no raw unsanitized SQL interpolation observed in trading paths); named rate limiters; bot-token/Upstox-credential encryption/redaction; root `.htaccess` blocking dotfiles & internal directories (`app`, `config`, `database`, `storage`, `vendor`).
- **Theoretical / Unverified Risks:** MariaDB 12.3.4 live multi-process deadlock recovery & foreign-key cascade edge cases remain `NOT VERIFIED`; `npm run build` Vite manifest missing (`welcome.blade.php` throws `ViteManifestNotFoundException` if rendered directly via guest route if `/` didn't redirect, though `/` currently redirects to `/login` or `/dashboard`).

---

## 11. Frontend & User Experience Audit

All authenticated views extend `resources/views/layouts/app.blade.php` using **Bootstrap 5.3.3 CDN** (`app.blade.php`), persistent **PAPER ONLY** and **REAL TRADING DISABLED** header badges, and CSRF-protected forms (`resources/js/app.js` is empty; `resources/css/app.css` is Tailwind v4 used only by `welcome.blade.php`):

| View / Route | Functionality Status | Backend Connection Details |
| :--- | :--- | :--- |
| `dashboard.blade.php` (`GET /dashboard`) | **Fully Functional** | Portfolio KPIs, portfolio mode selector (`DEMO`/`HISTORICAL_REPLAY`/`LIVE_MARKET_PAPER`), manual BUY/SELL order form, watchlist, open positions, recent orders/trades/decisions, Lightweight Charts v4.2.1 (`SMA`/`EMA`/`VWAP`/`Bollinger`/`Supertrend` + `RSI`/`MACD`/`OBV`), P3 Quantitative Proxy panel (`/intelligence/snapshot`, `/intelligence/compute`), inline Agent control panel (`Start`/`Pause`/`Resume`/`Scan Now`/`Emergency Stop`/`Close All`). |
| `strategies/index.blade.php` (`GET /strategies`) | **Fully Functional** | Lists 3 strategies, personal auto-enable toggles, validated parameter editor, backtest runner + Chart.js v4.4.7 equity curve, diagnostics for zero-trade backtests. |
| `learning/index.blade.php` (`GET /learning`) | **Fully Functional** | Displays user-scoped KPIs, failure-category summary, recent `LearningAlert` list with `Mark Read`, open `LearningHypothesis` cards, `PROPOSED`/`VALIDATED`/`REJECTED`/`PROMOTED` experiments (`Validate Walk-Forward` + admin `Approve & Promote`), `StrategyPerformanceSnapshot` table, `TradeInvestigation` & `TradeErrorReport` logs. |
| `automation/logs.blade.php` (`GET /automation/logs`) | **Fully Functional** | Filterable agent decision audit trail (`decision`, `rejection_code`, `timeframe`, `execution_mode`), indicator/signal snapshots. |
| `settings/integrations.blade.php` (`GET /settings/integrations`) | **Fully Functional (Admin-Only)** | `ProductionReadinessService` 14-gate table (with `health_status`), 13-step Upstox Analytics Token wizard, batch backfill progress + retry controls, dry-run scanner, diagnostics, and database queue-worker diagnostic trigger. |
| `market_data/connections.blade.php` (`GET /market-data/connections`) | **Fully Functional (Admin-Only)** | Upstox token/OAuth settings, watchlist toggle, instrument sync, backfill trigger, sync runs & quality logs. |
| `tradingview/index.blade.php` (`GET /tradingview`) | **Fully Functional (Admin-Only)** | Webhook auth mode (`NATIVE_SECRET`/`HMAC_RELAY`), `SHADOW_MODE` toggle, Pine Script payload schema reference, internal webhook self-test button, audit log. |
| `settings/telegram.blade.php` (`GET /settings/telegram`) | **Fully Functional** | Single-use token generator, chat link status (masked Chat ID), 4 opt-in notification switches, unlink, Webhook Auto-Registration Readiness matrix (+ Admin `Verify & Sync Webhook Now`), notification delivery log. |
| `auth/login.blade.php` & `auth/register.blade.php` | **Fully Functional** | Session login/registration with `auth-login`/`auth-register` throttling (`5/min`). |
| `welcome.blade.php` | **Unused / Asset Gap** | Uses `@vite(['resources/css/app.css', 'resources/js/app.js'])`, but `public/build/manifest.json` does not exist. `/` redirects to `/dashboard` or `/login`, so users normally never hit it. |

---

## 12. Testing & Code Quality Report

Executed read-only against HEAD `7ec7404` on SQLite `:memory:` (`phpunit.xml`):

- **Full PHPUnit Run (`php vendor\bin\phpunit`):**
  - **Total:** `144` tests | **Passed:** `139` | **Failed:** `0` | **Skipped:** `5` | **Assertions:** `1,279` | **Duration:** `50,412 ms`
  - **Test Database Used:** SQLite `:memory:` (`QUEUE_CONNECTION=sync` default, overridden to `'database'` inside queue tests). Production DB `u223765582_sta_trader` was never touched (`tests/TestCase.php` safety stop).
  - **Tests Not Executed on Target Engine (`5` skipped):** All `5` tests in `tests/Feature/MySqlConcurrencyAndMigrationTest.php` (InnoDB foreign keys/constraints, candle uniqueness/decimal precision, reservation/FIFO accounting, simultaneous multiprocess workers, multiprocess InnoDB deadlock recovery).
- **PHP Syntax (`php -l` across `app/`, `routes/`, `config/`, `database/migrations/`, `tests/`):** **`PASS`** (`PHP_SYNTAX_OK`, `0` errors).
- **Laravel Pint (`php vendor\bin\pint --test`):** **`PASS`** (`{"tool":"pint","result":"passed"}`).
- **Static Analysis (Larastan / PHPStan):** **NOT CONFIGURED / NOT INSTALLED**.
- **Missing Test Coverage Identified:**
  1. Live MariaDB `12.3.4` multi-process concurrency/deadlock execution (`MySqlConcurrencyAndMigrationTest` requires isolated `*_test` MariaDB DB).
  2. Hostinger cron `schedule:run` + continuous `queue:work --stop-when-empty` integration latency tests.
  3. End-to-end live Upstox network contract test (only tested with `Http::fake()` / stubs).
  4. Real `SendTelegramNotificationJob` retries via full Laravel queue worker loop (currently retry state transition + `failed()` hook tested directly).

---

## 13. Deployment & Infrastructure Readiness (Local vs Hostinger)

| Infrastructure Item | Local (Windows 11) | Hostinger (`sta.techdwar.com`) | Status |
| :--- | :--- | :--- | :---: |
| **Web Root & `.htaccess`** | `php artisan serve` (`http://localhost:8000`) | Root `.htaccess` routes to `public/` & blocks dotfiles/internal dirs | **PASS (Code Ready)** |
| **Database & Schema** | Dormant `database/database.sqlite` (`26/29`); MySQL 8.4.9 stopped; `.env` points to Hostinger DB | `u223765582_sta_trader` (`MariaDB 12.3.4`, `29/29 [Ran]`) | **PASS (Schema) / NOT VERIFIED (Test DB)** |
| **Queue Worker (`database`)** | Simulated in tests via `queue:work --stop-when-empty` | **Requires separate Hostinger cron:** `* * * * * php artisan queue:work database --stop-when-empty --tries=3 --timeout=60 --sleep=1` | **NOT VERIFIED** |
| **Scheduler Cron (`Asia/Kolkata`)** | Verified in `routes/console.php` (8 jobs incl. hourly `trading:telegram-sync`) | **Requires Hostinger cron:** `* * * * * php artisan schedule:run >> /dev/null 2>&1` | **NOT VERIFIED** |
| **Frontend Build (`npm run build`)** | `public/build/manifest.json` absent (`False`) | Run `npm run build` before/during deploy for `welcome.blade.php` | **PARTIAL** |
| **HTTPS & Telegram Webhook** | No local `cloudflared`/`ngrok`; live `has_url=false` | Hostinger HTTPS configured (`APP_URL=https://sta.techdwar.com`); `trading:telegram-sync` will auto-register once deployed, worker healthy, & `APP_DEBUG=false` | **NOT VERIFIED** |

---

## 14. Git & Development Status

- **Current Branch:** `fix/p0-security-risk-management`
- **Current HEAD:** `7ec7404` (`feat: add Telegram webhook registration, settings controller, and management UI`)
- **Working Tree (`git status --short`):** Clean (`0` modified, `0` untracked files).
- **Recent Key Commits:**
  - `7ec7404` — Telegram webhook registration service, console commands, settings sync UI
  - `3de5f84` & `96ea6a8` — Phase 3 Telegram integration services, jobs, models, middleware, migration, tests
  - `02e11f8` — Phase 2.2 `ProductionReadinessService` (`health_status`), integrations view, E2E test
  - `d3cf1b6` & `27faefc` — Phase 2/2.1 self-learning engine, walk-forward validation, `owner_scope_id` dedup
  - `5add365` / `154fee6` / `64d3add` — Phase P2.5 free-first Upstox Analytics Token & Phase P3 quantitative intelligence
  - `ec96c79`..`e5f0280` — Phase P1 autonomous trading foundation & multi-process concurrency suite

---

## 15. Technical Debt

1. **Redundant Legacy Middleware:** `app/Http/Middleware/VerifyWebhookSignature.php` is unused in routes (superseded by `VerifyTradingViewWebhook.php` and `VerifyTelegramWebhook.php`).
2. **Test Fixture / Environment Sensitivity:** Local `.env` mixes Hostinger production DB credentials (`u223765582_sta_trader`), `APP_DEBUG=true`, `TRADING_AUTOMATION_RUNNER_ENABLED=true`, and unused `TELEGRAM_CHAT_ID`, creating operator footguns when running CLI commands locally.
3. **Rule-Based Parameters Stored as "Models":** `ModelVersion` mixes rule-engine parameter versioning with ML artifact fields (`hyperparameters`, `artifact_path`), which currently remain empty/unpopulated by any trainer.
4. **Static Analysis Absent:** No PHPStan/Larastan configuration (`phpstan.neon`) for compile-time array-shape and strict type verification across complex financial calculations.
5. **Dual Frontend Stack:** Authenticated views use Bootstrap 5 CDN + inline Blade JS (`dashboard.blade.php` is 1,442 lines), while `welcome.blade.php` + `package.json` retain Vite + Tailwind CSS without a built `public/build/manifest.json`.
6. **Hardcoded NSE Holidays:** `config/trading.php` hardcodes 2026 NSE holidays; requires annual update or dynamic population from Upstox `/v2/market/holidays` (endpoint helper exists in `UpstoxMarketDataProvider::getMarketHolidays`, not wired to automatic holiday refresh).

---

## 16. Missing Features & Gap Analysis

| Module | Existing Implementation | Missing Work | Priority | Dependencies | Status |
| :--- | :--- | :--- | :---: | :--- | :---: |
| **MariaDB Concurrency QA** | `MySqlConcurrencyAndMigrationTest` (5 multi-process tests written) | Provision isolated MariaDB `*_test` DB + `.env.testing` & pass all 5 tests | **P0 (Critical)** | Isolated MariaDB test DB | **NOT VERIFIED** |
| **Hostinger Runtime & Cron** | Scheduler (`routes/console.php`), `queue:work`, `QueueDiagnosticCommand`, `trading:telegram-sync` | Deploy `7ec7404` to Hostinger, run `npm run build`, configure both 1-min crons (`schedule:run` + `queue:work --stop-when-empty`), verify heartbeats | **P0 (Critical)** | Hostinger deploy + isolated MariaDB check | **NOT VERIFIED** |
| **Environment Hygiene** | `.env` vs `.env.production` separated | Revert local `.env` `TRADING_AUTOMATION_RUNNER_ENABLED` / isolated local SQLite DB; remove unused `TELEGRAM_CHAT_ID` | **P1 (High)** | Operator action | **PARTIAL** |
| **Genuine ML Prediction & Training** | `ModelVersion` schema, mathematical/statistical indicators, `MarketIntelligenceSnapshot` | Python ML pipeline (feature store, gradient-boosted/ensemble training, calibrated probabilities, SHAP explainability, out-of-sample drift monitoring) | **P2 (Medium)** | Real accumulated trade & candle history | **NOT IMPLEMENTED** |
| **Dynamic Holiday & Market-Sync Resiliency** | Static 2026 list in `config/trading.php`; `UpstoxMarketDataProvider::getMarketHolidays()` exists | Scheduled annual/monthly sync of NSE holidays & Upstox token-expiry proactive Telegram escalation | **P2 (Medium)** | Connected Upstox token | **PARTIAL** |
| **Static Analysis & Frontend Refactor** | Pint passes; `dashboard.blade.php` (1,442 lines) works via inline JS | Add Larastan Level 5+, extract dashboard JS into modular ES modules or components | **P3 (Low)** | None | **PARTIAL** |

---

## 17. Recommended Future Roadmap

```mermaid
flowchart LR
    R1["Stage 1: Host & MariaDB Verification (Immediate)"] --> R2["Stage 2: Live Paper Data Observation (1-2 Weeks)"]
    R2 --> R3["Stage 3: Statistical Walk-Forward & Portfolio Analytics Upgrade"]
    R3 --> R4["Stage 4: Python ML Feature Store & Predictive Scoring Sidecar"]
    R4 --> R5["Stage 5: Adaptive Strategy Regime Selection (Shadow Mode Only)"]
```

- **Stage 1 — Isolated MariaDB & Hostinger Deployment Verification (Immediate Blocker Release)**
  - *Objective:* Verify InnoDB concurrency/deadlocks on MariaDB `12.3.4`, deploy `7ec7404` safely to Hostinger, activate crons & `queue:work --stop-when-empty`, auto-register Telegram webhook cleanly, and verify `/settings/integrations` + `/settings/telegram`.
  - *Acceptance Criteria:* `5/5` `MySqlConcurrencyAndMigrationTest` pass on isolated `*_test` MariaDB; `scheduler_heartbeat`, `queue_worker`, `database_migrations`, and Telegram `getWebhookInfo` all report `HEALTHY` with `TRADING_AUTOMATION_RUNNER_ENABLED=false` initially. *Complexity:* Low-Medium.
- **Stage 2 — Controlled Paper-Only Live Market Validation (With `TRADING_AUTOMATION_RUNNER_ENABLED` Explicitly Gated)**
  - *Objective:* Sync 30d `15m` and 365d `1d` NSE candles via Upstox, enable automated paper runner strictly in `LIVE_MARKET_PAPER`, monitor Telegram alerts + post-trade investigations across 30+ closed paper trades.
  - *Extend:* `AutomatedTradingService`, `ProductionReadinessService` (add Upstox holiday auto-sync command). *Complexity:* Low.
- **Stage 3 — Quantitative Validation & Statistical Rigor**
  - *Objective:* Raise `min_validation_trades` from `5` to statistically defensible thresholds (`>= 30`), add Monte Carlo / bootstrap drawdown confidence bands and Sharpe/Sortino significance checks before allowing experiment promotion.
  - *Extend:* `ExperimentValidationService`, `PerformanceMathService`, `BacktestService`. *Complexity:* Medium.
- **Stage 4 — Python Machine Learning Feature Store & Inference Sidecar**
  - *Objective:* Build reproducible point-in-time feature extraction (multi-timeframe technicals, volatility regimes, RVOL, breadth) and train calibrated classification/meta-labeling models (e.g., LightGBM predicting P(hit target before SL)) in an isolated Python service writing `ModelVersion` artifacts.
  - *New Files:* `python_ml/` service + Laravel `MlScoringService` & `TrainMetaLabelModelCommand`. *Dependencies:* Stage 2 data accumulation (>= 6–12 months intraday/daily bars), isolated Python runtime or API container. *Complexity:* High.
- **Stage 5 — Adaptive Strategy & Portfolio Regime Allocation (Paper Shadow Mode)**
  - *Objective:* Dynamically weight strategy eligibility and risk budgets (`<= 1%` cap preserved) by detected market regime (`TRENDING` vs `CHOPPY` vs `HIGH_VOLATILITY`) using ML meta-confidence filters, keeping manual approval for live rule/model promotions.
  - *Complexity:* High.

---

## 18. Critical Decisions & Dependencies

1. **Laravel `mysql` Driver on Hostinger MariaDB `12.3.4`:** Code uses Laravel's `mysql` connection name (not `mariadb`) intentionally so migrations, `MySqlConcurrencyAndMigrationTest`, and Hostinger PDO behavior align cleanly; **do not split into MongoDB or a second primary DB**.
2. **Free-First Market Data (`OWNER_ONLY`) + Open-Source Charting:** Paid TradingView API/broker integrations were intentionally replaced with Upstox Analytics Token (free for account holders, 1-year JWT) + Apache-2.0 Lightweight Charts v4.2.1; TradingView webhooks remain optional shadow validation.
3. **Production Auto-Sync Safety Contract:** `trading:telegram-sync` refuses to register `https://sta.techdwar.com/api/webhooks/telegram` unless `APP_DEBUG=false`, `TELEGRAM_ALLOW_PRODUCTION_WEBHOOK=true`, `0` pending migrations, and `queue_worker=HEALTHY`.
4. **No Unattended Parameter Mutation:** Self-learning experiments can propose and walk-forward-validate parameter sets, but **only an administrator** can promote them, while snapshotting other auto-enabled users' `custom_parameters`.

---

## 19. Glossary of Project-Specific Terms

- **`DEMO` / `HISTORICAL_REPLAY` / `LIVE_MARKET_PAPER`:** The three `paper_portfolios.data_mode` isolation modes separating simulated candles, point-in-time replay clocks, and genuine `OWNER_ONLY` Upstox feeds (`is_demo = false`).
- **`OWNER_ONLY` (`MARKET_DATA_ACCESS_MODE`):** Licensing restriction allowing only the Upstox token owner to view/trade genuine NSE market feeds; non-owners remain restricted to isolated `DEMO` portfolios.
- **`owner_scope_id`:** Non-nullable unsigned integer (`COALESCE(user_id, 0)`) introduced in P2.1 to enforce true composite `UNIQUE` deduplication in MariaDB/SQLite where nullable `user_id` rows would otherwise allow duplicate `NULL` tuples.
- **FIFO Allocation (`buy_order_allocations`):** JSON cost-basis trace linking each closed/partial SELL `PaperTrade` to the exact historical BUY `PaperOrder` lots & proportional entry charges.
- **Walk-Forward Overlap Exclusion (`hypothesis_window`):** Validation safeguard in `ExperimentValidationService` excluding any out-of-sample fold whose timestamps overlap the trade window that originally inspired the hypothesis (preventing in-sample leakage).
- **`SHADOW_MODE` (`TRADINGVIEW_SHADOW_MODE`):** Mode in which incoming TradingView webhooks are logged, cross-validated against internal rules, and audited without placing paper orders.
- **After-Commit Dispatch (`->afterCommit()`):** Pattern ensuring queue jobs (`InvestigateCompletedTradeJob`, `ProcessTelegramWebhookUpdateJob`, `SendTelegramNotificationJob`) dispatch strictly after enclosing DB transactions commit, preventing race conditions where workers read uncommitted rows.
