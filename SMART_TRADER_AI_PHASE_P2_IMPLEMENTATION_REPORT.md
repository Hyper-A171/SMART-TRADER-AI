# SMART TRADER AI — PHASE P2 IMPLEMENTATION & VERIFICATION REPORT

**Project:** Smart Trader AI (`c:\Project\SMART TRADER AI`)  
**Target Website:** https://sta.techdwar.com  
**Backend / PHP:** Laravel 13.46.0 / PHP 8.4.28 / Composer 2.11.3  
**Market & Risk Baseline:** NSE Equity | Default Virtual Capital ₹1,000 | Risk/Trade 1% | Max Daily Loss 3% | Max Aggregate Open Risk 3% | Asia/Kolkata  
**Safety Posture:** `TRADING_PAPER_ONLY=true` | `TRADING_REAL_ENABLED=false` | `TRADING_AUTOMATION_RUNNER_ENABLED=false` | `TRADINGVIEW_SHADOW_MODE=true`  
**Audit & Implementation Date:** 2026-12-10  

---

## 1. Executive Classification Summary

Every Phase P2 requirement and pending Phase P0.5/P1 audit item is classified strictly below without assuming mocked checks prove live external connectivity:

| Component / Area | Classification | Evidence & Notes |
| --- | --- | --- |
| PHP 8.4 & Laravel 13 Runtime Checks | **IMPLEMENTED AND VERIFIED** | `php -v` (`PHP 8.4.28`), `composer check-platform-reqs` (all extensions passed including `bcmath`, `curl`, `mbstring`, `openssl`, `pdo_mysql`, `json`), `php artisan about`, zero `php -l` syntax errors. |
| Daily Candle Scheduling (`15:40 IST`) & Next-Session Queue | **IMPLEMENTED AND VERIFIED** | Moved `trading:run-automation --timeframe=1d` from `15:25 IST` to `15:40 IST` (`10 10 * * *` UTC in `schedule:list`), blocked unfinished daily bars via `ExchangeCalendarService::isDailySessionCompleted()`, queued `QueuedStrategySignal` post-close, and verified next-session revalidation & expiration in PHPUnit. |
| Intraday `15m` Candle Boundaries | **IMPLEMENTED AND VERIFIED** | Enforced `is_completed = true` and `candle_end_time <= asOf` via `ExchangeCalendarService::isCandleCompleted()`, preventing incomplete bar look-ahead leakage. |
| Forensic Accounting & Sequential FIFO Fix | **IMPLEMENTED AND VERIFIED** | Reconciled exact P1 E2E cash (`₹1,017.7789`), identified cross-position FIFO allocation leak in `ManualPaperTradingEngine::computeFifoBuyAllocations()`, scoped BUY lot lookup via `TradeDecisionLog::position_id`, and verified full cash conservation (`starting_capital + realised_pnl === available_cash`) in PHPUnit & E2E simulation. |
| Provider-Independent NSE Market Data Layer + Upstox Adapter | **IMPLEMENTED AND VERIFIED (MOCKED HTTP)** | Built `MarketDataProviderInterface`, `UpstoxMarketDataProvider`, `DemoMarketDataProvider`, `HistoricalReplayProvider`, `MarketDataProviderManager`, `MarketDataValidationService`, `MarketDataIngestionService`, `MarketDataHealthService`. **Live Upstox HTTP API & OAuth flow are IMPLEMENTED BUT NOT VERIFIED against live Upstox servers** (sandbox has no outbound network and no OAuth credentials configured; tested cleanly via Laravel `Http::fake`). |
| Strict `DEMO` / `HISTORICAL_REPLAY` / `LIVE_MARKET_PAPER` Mode Isolation | **IMPLEMENTED AND VERIFIED** | Source-aware `candles_inst_tf_time_source_unique` prevents demo/genuine bar collisions; isolated `LIVE_MARKET_PAPER` portfolios preserve existing `DEMO` history; `LIVE_BROKER` forbidden; missing/disconnected provider auto-pauses cleanly instead of falling back to synthetic candles. |
| TradingView Charting, Webhooks (`NATIVE_SECRET` + `HMAC_RELAY`), Cross-Validation & Pine Script v6 | **IMPLEMENTED AND VERIFIED (SHADOW & HTTP TESTED)** | Integrated TradingView Lightweight Charts™ v4 (with offline Chart.js fallback & External TradingView Widget comparison tab), `POST /api/webhooks/tradingview` (`VerifyTradingViewWebhook`), `TradingViewSignalCrossValidationService`, `ProcessTradingViewSignalJob`, `docs/pinescript/ema_rsi_momentum_v6.pine`. Real live webhook delivery from `tradingview.com` IPs is **IMPLEMENTED BUT NOT VERIFIED** on production hosting yet. |
| Admin Market Data Connection Center & TradingView Settings UI | **IMPLEMENTED AND VERIFIED** | Added admin-gated `/market-data/connections` & `/tradingview` views, encrypted credential casts (`encrypted:array`), and zero secret rendering verified via PHPUnit HTTP assertions. |
| Regression + Phase P2 Automated PHPUnit Suite (SQLite in-memory) | **IMPLEMENTED AND VERIFIED** | **94 total tests: 92 passed, 0 failed, 2 skipped (`MySqlConcurrencyAndMigrationTest`), 634 assertions.** |
| MySQL 8.4 Concurrency, Row Locking & InnoDB Verification | **BLOCKED (SANDBOX)** | Windows AppContainer sandbox blocks TCP socket access to `127.0.0.1:3306` (`SQLSTATE[HY000] [2002]`). Test class `MySqlConcurrencyAndMigrationTest` (`#[Group('mysql-concurrency')]`) is written and skips cleanly on non-MySQL drivers; must be executed by project owner against isolated `smart_trader_ai_test` MySQL DB. |
| Laravel Pint Automated Code Style Run | **BLOCKED (SANDBOX)** | Windows sandbox denies temp directory write permissions required by Pint (`FileHandler.php`). Must be run outside sandbox before production release. |
| Hostinger Shared Cron (`1m` heartbeat) & Live Staging | **NOT IMPLEMENTED / HOST-DEPENDENT** | Local codebase provides `trading:monitor-positions`, `trading:run-automation`, and cache lock overlap protection, but live Hostinger production cron cadence & real execution evidence require host verification (`cron` vs VPS worker). Not deployed per safety rules. |
| Live Real-Money Trading / Broker Execution | **PERMANENTLY DISABLED (BY DESIGN)** | Blocked across `config/trading.php`, `ManualPaperTradingEngine`, `AutomationControlService`, `TradingViewSignalCrossValidationService`, and `VirtualPortfolioService`. |

---

## 2. Part A — Pending P0.5 / P1 Verification & Forensic Corrections

### 2.1 PHP Runtime, Extensions & Configuration Verification

Executed inside `c:\Project\SMART TRADER AI`:
- `php -v`: `PHP 8.4.28 (cli) (ZTS Visual C++ 2022 x64)`
- `php -m`: Verified `bcmath`, `curl`, `dom`, `fileinfo`, `filter`, `gd`, `hash`, `iconv`, `intl`, `json`, `libxml`, `mbstring`, `mysqli`, `mysqlnd`, `openssl`, `pcre`, `PDO`, `pdo_mysql`, `pdo_sqlite`, `Phar`, `session`, `SimpleXML`, `sodium`, `SPL`, `sqlite3`, `tokenizer`, `xml`, `xmlwriter`, `zip`, `zlib`.
- `composer check-platform-reqs`: All 18 dependency & PHP extension platform checks passed (`php 8.4.28`, `composer-runtime-api 2.2.2`, `ext-*` success).
- `php artisan about --only=environment`: Confirmed `Laravel Version 13.46.0`, `Composer Version 2.11.3`.
- Safety flags verified in `config/trading.php` and `.env.example`: `paper_only => true`, `real_trading_enabled => false`, `automation.enabled_in_environment => false`.

### 2.2 Daily Candle Scheduling (`15:25 IST` -> `15:40 IST`) & Next-Session Queueing

- **Defect Identified in P1:** `routes/console.php` previously scheduled daily (`1d`) scanning at `15:25 IST`, five minutes before the `15:30 IST` NSE equity close, risking evaluation on an unfinished daily candle.
- **Correction Implemented:**
  - Updated `config/trading.php` (`daily_scan_time_ist => '15:40'`, `post_close_delay_minutes => 10`) and `routes/console.php` (`->dailyAt((string) config('trading.automation.daily_scan_time_ist', '15:40'))`).
  - `php artisan schedule:list` output confirmed:
    - `* * * * * php artisan trading:monitor-positions`
    - `*/15 * * * * php artisan trading:run-automation --timeframe=15m`
    - `10 10 * * * php artisan trading:run-automation --timeframe=1d` (`10:10 UTC` = `15:40 IST`)
    - `30 20 * * * php artisan trading:prune-automation-logs`
  - Added `ExchangeCalendarService::isDailySessionCompleted()` (requires `ist >= close_time + post_close_delay_minutes`) and `MarketDataService::getCandles(..., onlyDemo)` filtering `is_completed = true`.
  - When a confirmed `1d` BUY/SELL signal triggers post-close (`15:40+ IST`), `AutomatedTradingService` stores a `QueuedStrategySignal` row (`status = QUEUED`, `expires_at = nextTradingSessionClose()`). At the next trading session open, `MonitorPaperPositionsJob` invokes `processQueuedNextSessionSignals()`, revalidating stop-loss validity against gap opens, recalculating safe whole-share risk sizing, executing valid entries as regular paper orders, or marking missed/gap-invalidated signals `EXPIRED`/`REJECTED`.

### 2.3 Intraday `15m` Candle Boundaries

- Added `candle_end_time` and `is_completed` columns to `market_candles`.
- `ExchangeCalendarService::isCandleCompleted()` enforces `candle_end_time <= asOf` for intraday bars (`1m`, `5m`, `15m`, `1h`), excluding active forming bars and blocking future candle leakage during both live scans and `HISTORICAL_REPLAY`.

### 2.4 Forensic Portfolio Accounting Audit & Cross-Position FIFO Bug Fix

Investigated the P1 simulation report figures (`NHPC qty=4`, target `₹90.92`, reported net P&L `+₹18.14`, available cash `₹1,017.78`) using a full forensic trace in `scratch/e2e_p1_simulation.php` on isolated SQLite in-memory state:

| Event | Details | Price / Slippage (`5 bps`) | Gross Amount (₹) | Charges (₹) | Cash / Balance Impact (₹) | Verified Balance After (₹) |
| --- | --- | --- | ---: | ---: | ---: | ---: |
| Initial Capital | `PaperPortfolio` default | — | — | — | — | `1,000.0000` |
| **Order #1 (BUY)** | Trade #1 entry (2 shares) | Req `88.5000` -> Exec `88.5443` | `177.0886` | `0.0744` | `-177.1630` | `822.8370` |
| **Order #2 (SELL)** | Trade #1 exit (`STRATEGY_EXIT`, 2 shares) | Req `88.5000` -> Exec `88.4557` | `176.9114` | `0.1133` | `+176.7981` | `999.6351` |
| *Trade #1 Closed* | Net Realised P&L | `88.5443` -> `88.4557` | `-0.1772` | `0.1877` | **Net: `-0.3649`** | **`999.6351`** |
| **Order #3 (BUY)** | Trade #2 entry (4 shares `NHPC`) | Req `86.7000` -> Exec `86.7434` | `346.9736` | `0.1457` | `-347.1193` | `652.5158` |
| **Order #4 (SELL)** | Trade #2 exit (`TARGET` triggered when quote hit `91.42`, filled w/ adverse slippage) | Req `91.4200` -> Exec `91.3743` | `365.4972` | `0.2341` | `+365.2631` | **`1,017.7789`** |
| *Trade #2 Closed* | Net Realised P&L | `86.7434` -> `91.3743` | `+18.5236` | `0.3798` | **Net: `+18.1438`** | **`1,017.7789`** |

**Why Cash Equaled `₹1,017.78` (`1,017.7789`):**
1. Trade #2 exited at the spot market quote trigger (`₹91.42`, after `5 bps` adverse exit slippage = `₹91.3743`, minus `₹0.2341` exit charges and `₹0.1457` entry charges -> exact net P&L `+₹18.1438`, displayed rounded as `+₹18.14`).
2. Trade #1 (earlier losing round-trip on the same `NHPC` instrument) contributed `-₹0.3649`.
3. `1000.0000 - 0.3649 + 18.1438 = ₹1,017.7789` (`₹1,017.78`), total charges `0.1877 + 0.3798 = ₹0.5675`. Every accounting identity reconciles to `DecimalMath` 4-decimal precision (`starting_capital + realised_pnl === available_cash + reserved_cash + open_invested_value + open_charges`).

**FIFO Allocation Defect Discovered & Patched:**
- `ManualPaperTradingEngine::computeFifoBuyAllocations()` previously scanned all historical BUY orders for `(portfolio_id, instrument_id, trading_style)` filtered only by `placed_at >= $position->opened_at->subSecond()`. When two sequential positions on the same stock opened and closed inside the same second (during tests/simulation), Trade #2's `buy_order_allocations` erroneously included Order #1 from Trade #1.
- **Fix:** Updated `computeFifoBuyAllocations()` in [ManualPaperTradingEngine.php](file:///c:/Project/SMART%20TRADER%20AI/app/Services/Trading/ManualPaperTradingEngine.php#L1039-L1065) to scope BUY order lookups to the exact `TradeDecisionLog` `position_id` entries (`ORDER_FILLED` / `ORDER_PARTIALLY_FILLED`), isolating sequential round-trips cleanly. Verified in both `PhaseP2RealDataAndTradingViewTest` and `e2e_p1_simulation.php` (`allocs=[{"buy_order_id":3,...}]`).

---

## 3. Part B — NSE Market Data Provider Research, Selection & Architecture

### 3.1 Legitimate NSE Market Data Provider Comparison (Verified 2026-12-10)

| Provider | Official Source URLs & Docs | Historical OHLCV & Quotes | Auth & Token Lifecycle | Rate Limits | Pricing / Data Terms | Selection Verdict |
| --- | --- | --- | --- | --- | --- | --- |
| **Upstox API v2** | https://upstox.com/developer/api-documentation/ <br> https://upstox.com/developer/api-documentation/get-historical-candle-data <br> https://upstox.com/developer/api-documentation/get-full-market-quote | `GET /v2/historical-candle/{instrument_key}/{interval}/{to_date}/{from_date}`, `GET /v2/market-quote/quotes`, `GET /v2/market-quote/ltp`, public `NSE.json.gz` instrument master (`1m`, `30m`, `day`, `week`, `month` + local aggregation) | OAuth2 authorization code; daily access token expires ~03:30 IST next day (explicit re-auth needed) | 50 req/s, 500 req/min, 2000 req/30min | Free core Developer REST API for individual account holders; **personal single-user analytical/paper usage permitted; public multi-user commercial redistribution restricted** | **SELECTED (Primary)** — Best free official read-only REST compatibility for single-tenant/self-hosted Laravel + Hostinger cron without monthly API fees. |
| **Zerodha Kite Connect** | https://kite.trade/docs/connect/v3/historical/ | Full historical candles & WebSocket ticks | OAuth/request_token daily login | 3 req/s historical, 10 req/s quotes | Paid Connect plan required for historical & WebSocket market data; exchange data licensing rules prohibit redistribution | **Rejected as Primary** — Monthly subscription overhead; interface remains compatible for future adapter. |
| **DhanHQ v2** | https://dhanhq.co/docs/v2/historical-data/ | Historical daily/intraday & option chain | Access token / OAuth | Tiered REST/quote limits | Separate Data APIs plan (~₹499/mo + taxes) | **Rejected as Primary** — Extra Data API fee. |
| **Angel One SmartAPI** | https://smartapi.angelbroking.com/docs/Historical | `getCandleData` (capped candle lookback per call) | Daily TOTP + client code + MPIN login | ~3 req/s historical | Free for clients, smaller per-request bar window & TOTP re-auth complexity | **Rejected as Primary** — Upstox `NSE.json.gz` & OAuth2 flow are cleaner for web Connection Center. |

**Data Licensing & Usage Notice:** Upstox API v2 market data access is strictly bound to the authenticated account holder's API key under Upstox Terms & Conditions (`NSE_EQ` read-only endpoints only — zero order placement endpoints are implemented or permitted). Multi-tenant redistribution or commercial SaaS data resale requires an authorized NSE data vendor license.

### 3.2 Provider-Independent Architecture Implemented

- **Contract:** [MarketDataProviderInterface.php](file:///c:/Project/SMART%20TRADER%20AI/app/Contracts/MarketDataProviderInterface.php) defines `providerCode()`, `capabilities()`, `authorizationUrl()`, `exchangeAuthorizationCode()`, `validateAuthentication()`, `getInstrumentMaster()`, `getInstrumentDetails()`, `getMarketQuotes()`, `getLatestTradedPrice()`, `getHistoricalCandles()`, `getProviderHealth()`, and `subscribeMarketUpdates()`.
- **Providers:**
  - [UpstoxMarketDataProvider.php](file:///c:/Project/SMART%20TRADER%20AI/app/Services/MarketData/Providers/UpstoxMarketDataProvider.php): Strict host allowlist (`api.upstox.com`, `assets.upstox.com`), reads NSE EQ instruments (`NSE.json.gz`), normalizes `1m`/`5m`/`15m`/`1h`/`1d` bars, maps HTTP `401 -> TOKEN_EXPIRED`, `403 -> DATA_ENTITLEMENT_REQUIRED`, `429 -> RATE_LIMIT_EXCEEDED`, `5xx -> PROVIDER_DISCONNECTED`. WebSocket `subscribeMarketUpdates()` cleanly returns shared-hosting REST polling fallback metadata.
  - [DemoMarketDataProvider.php](file:///c:/Project/SMART%20TRADER%20AI/app/Services/MarketData/Providers/DemoMarketDataProvider.php) and [HistoricalReplayProvider.php](file:///c:/Project/SMART%20TRADER%20AI/app/Services/MarketData/Providers/HistoricalReplayProvider.php).
- **Pipeline Services:**
  - [MarketDataProviderManager.php](file:///c:/Project/SMART%20TRADER%20AI/app/Services/MarketData/MarketDataProviderManager.php)
  - [MarketDataValidationService.php](file:///c:/Project/SMART%20TRADER%20AI/app/Services/MarketData/MarketDataValidationService.php): Rejects `high < low`, `high < max(open, close)`, `low > min(open, close)`, non-positive prices, negative volume, duplicate timestamps, incomplete future candles, and classifies quote freshness (`REALTIME <= 30s`, `DELAYED <= 120s`, `STALE > 120s`), persisting audit trails into `market_data_quality_logs`.
  - [MarketDataIngestionService.php](file:///c:/Project/SMART%20TRADER%20AI/app/Services/MarketData/MarketDataIngestionService.php): Upserts instrument master mappings without destroying existing demo series, ingests source-isolated historical candles, aggregates `1m` bars into `5m`/`15m`/`1h` aligned to NSE `09:15 IST`, and persists `MarketQuote` telemetry.
  - [MarketDataHealthService.php](file:///c:/Project/SMART%20TRADER%20AI/app/Services/MarketData/MarketDataHealthService.php): Safe telemetry snapshot exposing status, latency, rate-limit status, and quality counts without leaking secrets.

### 3.3 Database Schema Additions (Backward-Compatible Migration)

Created [2026_01_05_000001_phase_p2_real_market_data_and_tradingview.php](file:///c:/Project/SMART%20TRADER%20AI/database/migrations/2026_01_05_000001_phase_p2_real_market_data_and_tradingview.php):
- `instruments`: Added `provider_code`, `provider_instrument_id`, `isin`, `instrument_type`, `price_updated_at`, `last_synced_at`.
- `market_candles`: Added `candle_end_time`, `provider`, `is_completed`, `is_adjusted`, `adjustment_factor`, `quality_status`, `ingested_at`; replaced legacy uniqueness with source-aware composite index `candles_inst_tf_time_source_unique` (`instrument_id, timeframe, candle_time, is_demo, source`).
- `paper_orders`, `paper_positions`, `paper_trades`: Added `data_mode` & `data_source` provenance columns.
- Created tables: `market_data_provider_connections`, `market_data_sync_runs`, `market_quotes`, `market_data_quality_logs`, `tradingview_webhook_events`, `external_strategy_signals`, `queued_strategy_signals`.

---

## 4. Part C — TradingView Integration, Webhooks, Pine Script & Dashboard

### 4.1 Charting Upgrade ([dashboard.blade.php](file:///c:/Project/SMART%20TRADER%20AI/resources/views/dashboard.blade.php))

- Integrated **TradingView Lightweight Charts™ v4.2.1** as the default dashboard chart engine rendering candlesticks, volume histogram, technical overlays (`SMA 20`, `EMA 9`, `VWAP`, `Bollinger Bands 20,2`), and open position Entry / Stop-Loss / Target horizontal price lines, alongside Chart.js oscillator charts (`RSI 14`, `MACD 12/26/9`, `Volume & RVOL`) and automatic Chart.js offline fallback.
- Added an **External TradingView Widget (Comparison)** tab (`NSE:<SYMBOL>`) explicitly warning users that the external embed uses TradingView's browser feed and never leaks/exports bars into Laravel trading decisions.
- Upgraded the Agent Control Center with explicit data provenance badges, `DEMO DATA` / `PROVIDER DISCONNECTED` / `STALE MARKET DATA` / `NSE MARKET CLOSED` warning banners, quote freshness timestamp display, `LIVE_MARKET_PAPER` mode selector, and an isolated `"Open Isolated LIVE_MARKET_PAPER Portfolio"` workflow button.

### 4.2 Webhook Security & Cross-Validation

- Endpoint: `POST /api/webhooks/tradingview` ([routes/api.php](file:///c:/Project/SMART%20TRADER%20AI/routes/api.php)) protected by `throttle:tradingview-webhook` (`60/min`) and [VerifyTradingViewWebhook.php](file:///c:/Project/SMART%20TRADER%20AI/app/Http/Middleware/VerifyTradingViewWebhook.php).
- Supports two documented authentication modes:
  1. **`NATIVE_SECRET`** (default for direct TradingView alerts, because TradingView webhooks cannot send custom HTTP headers): validates JSON body `secret` via `hash_equals()`, checks 16 KB payload limit, optional TradingView official IP allowlist (`52.89.214.238`, `34.212.75.30`, `54.218.53.128`, `52.32.178.7`), timestamp tolerance window (`120s`), and cache/DB `event_id` replay deduplication (`409`). Secrets are scrubbed before persisting `sanitized_payload`.
  2. **`HMAC_RELAY`**: validates `X-Webhook-Signature`, `X-Webhook-Timestamp`, and `X-Webhook-Nonce` HMAC-SHA256 signatures from a trusted relay.
- Asynchronous Processing: [TradingViewWebhookController.php](file:///c:/Project/SMART%20TRADER%20AI/app/Http/Controllers/Api/TradingViewWebhookController.php) immediately returns `202 QUEUED` and dispatches [ProcessTradingViewSignalJob.php](file:///c:/Project/SMART%20TRADER%20AI/app/Jobs/ProcessTradingViewSignalJob.php) after commit.
- Cross-Validation & Shadow Mode: [TradingViewSignalCrossValidationService.php](file:///c:/Project/SMART%20TRADER%20AI/app/Services/TradingView/TradingViewSignalCrossValidationService.php) evaluates the user's effective internal strategy over verified backend candles.
  - **`TRADINGVIEW_SHADOW_MODE=true` (default):** Logs `AGREED` / `DISAGREED` / `SKIPPED` in `external_strategy_signals` (`SHADOW_RECORDED`) with zero order execution.
  - **Non-Shadow Mode:** Executes paper orders **only** when `paper_only = true`, `real_trading_enabled = false`, automation is active & unpaused, NSE market is open, internal feed is healthy, internal strategy **AGREES** with TradingView's signal, and `RiskManagementService` approves a whole-share size >= 1.

### 4.3 Pine Script v6 Parity Reference

Created non-repainting strategy template [ema_rsi_momentum_v6.pine](file:///c:/Project/SMART%20TRADER%20AI/docs/pinescript/ema_rsi_momentum_v6.pine) (`//@version=6`, `barstate.isconfirmed` + `alert.freq_once_per_bar_close`). Documented parity caveats directly in script & UI: TradingView `ta.vwap` resets intraday per exchange session whereas Smart Trader AI uses `20`-bar rolling VWAP on `1d` daily bars, and Wilder RMA vs SMA-seeded indicator edge bars are adjudicated authoritatively by internal Laravel calculations.

---

## 5. Verification Results & Sandbox Blockers

### 5.1 Automated PHPUnit Execution (Post-Final-Edit)

Command executed inside Windows sandbox against isolated SQLite in-memory database (since Windows AppContainer blocks MySQL socket `127.0.0.1:3306`):
```powershell
$env:APP_ENV='testing'; $env:DB_CONNECTION='sqlite'; $env:DB_DATABASE=':memory:'; $env:QUEUE_CONNECTION='sync'; $env:CACHE_STORE='array'; $env:SESSION_DRIVER='array'; $env:MAIL_MAILER='array'; $env:BROADCAST_CONNECTION='null'; $env:BCRYPT_ROUNDS='4'; $env:TRADING_AUTOMATION_RUNNER_ENABLED='true'; php -d auto_prepend_file="c:\Project\SMART TRADER AI\vendor\autoload.php" vendor/phpunit/phpunit/phpunit --no-configuration tests
```
- **Observed Result:** `Tests: 94 | Passed: 92 | Failed: 0 | Skipped: 2 | Assertions: 634` (`duration_ms: 17144`).
- **Skipped Tests (Expected in SQLite Sandbox):** `Tests\Feature\MySqlConcurrencyAndMigrationTest::test_mysql_innodb_foreign_keys_and_composite_constraints` and `test_mysql_source_aware_candle_uniqueness_and_decimal_precision` (both explicitly check `DB::connection()->getDriverName() === 'mysql'`).
- **Syntax Verification:** `php -l` passed with zero syntax errors across every `.php` file in `app/`, `config/`, `database/`, `routes/`, and `tests/`.

### 5.2 Exact Commands for Project Owner Outside Sandbox Before Activation

Before enabling `TRADING_AUTOMATION_RUNNER_ENABLED=true` or deploying Phase P2 to staging/Hostinger, execute these commands on your local machine / isolated staging environment:

1. **Create & verify isolated MySQL 8.4 test database concurrency:**
   ```powershell
   mysql -u root -p -e "CREATE DATABASE IF NOT EXISTS smart_trader_ai_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   $env:DB_CONNECTION="mysql"; $env:DB_HOST="127.0.0.1"; $env:DB_PORT="3306"; $env:DB_DATABASE="smart_trader_ai_test"; $env:DB_USERNAME="root"; $env:DB_PASSWORD="YOUR_PASSWORD"
   php artisan test
   php artisan test --group=mysql-concurrency
   ```
2. **Run Laravel Pint code-style check cleanly outside sandbox temp lock:**
   ```powershell
   php vendor/bin/pint --test
   ```
3. **Run migration check & test Hostinger / CLI scheduler + queue execution:**
   ```bash
   php artisan migrate --force
   php artisan schedule:list
   php artisan schedule:run
   php artisan queue:work --stop-when-empty
   php artisan trading:monitor-positions
   php artisan trading:run-automation --timeframe=15m
   ```

**Hostinger Hosting Note:** Shared hosting cron minimum intervals of 1 minute (`* * * * * php /path/to/artisan schedule:run`) support `everyMinute()` REST quote polling and `MonitorPaperPositionsJob`, whereas continuous WebSocket streaming (`Upstox WebSocket v3`) requires a persistent daemon supervisor process (VPS / Laravel Cloud worker). Currently `UpstoxMarketDataProvider` defaults safely to shared-hosting REST polling until upgraded to a VPS worker.

---

## 6. Readiness Verdict for Phase P3

- **Codebase Architecture:** Ready for P3, subject to completing the host-side MySQL concurrency suite, Pint check, live Upstox OAuth test credentials check, and Hostinger 1-minute cron heartbeat verification listed in Section 5.2.
- **Safety Guarantees:** Real-money trading remains completely disabled in configuration, services, models, and UI; live broker order endpoints are absent; TradingView operates in Shadow Mode until explicitly turned off by an administrator; demo portfolios and `LIVE_MARKET_PAPER` portfolios cannot cross-contaminate historical candles or cash ledgers.
