# SMART TRADER AI — MASTER TECHNICAL AUDIT REPORT

**Audit Mode:** Strictly Read-Only Code, Schema, Strategy, Quantitative Risk & Architecture Audit  
**Workspace:** `c:\Project\SMART TRADER AI`  
**Git Branch Audited:** `fix/p0-security-risk-management` (Commit `dceeb61` + untracked root `.htaccess` added for Shared Hosting routing)  
**Target Stack:** PHP `^8.3` (runtime `8.4+` required by `vendor/symfony/* >= 8.4.1`), Laravel `^13.17`, MySQL/MariaDB, Bootstrap `5.3.3`, Chart.js `4.4.7` (`chartjs-chart-financial 0.2.1`, `luxon 3.5.0`)  

> [!IMPORTANT]
> Real-money trading is disabled (`config('trading.real_trading_enabled') === false` hardcoded in `config/trading.php:11`, `TRADING_PAPER_ONLY=true`). No external broker order SDKs or live market-data clients exist in the repository.

---

## 1. Executive Summary

**Smart Trader AI** has a genuinely working **NSE Paper-Trading Core** and a solid **P0 Security & Risk Control Foundation**, backed by clean service boundaries, BCMath decimal arithmetic (`DecimalMath`), database row locking (`lockForUpdate()`), transaction-atomic order fills, itemized NSE statutory charge + 5 bps slippage simulation, and deterministic post-trade audit logging.

However, the audit uncovered **several critical quantitative, algorithmic, self-learning, market-data, and autonomous-operations gaps** that explain why backtests frequently produce **zero trades**, why "AI / Self-Learning" does not yet genuinely learn or adapt strategies reliably, and why the app currently behaves as a **manually triggered demo simulator** rather than an autonomous NSE agent:

1. **Zero-Trade Backtests (Empirically Verified across 60 runs):**
   - `BOLLINGER_MEAN_REVERSION` produced **0 trades in 20/20** backtests (`10` stocks × `1d` & `15m`) because `MarketDataService::seedDemoCandles()` generates a smooth positive-drift sine wave where `Close <= BB_Lower * 1.005` triggered **0 times out of 1,220 bars**.
   - `EMA_RSI_MOMENTUM` and `SMA_ADX_BREAKOUT` produced **0 trades on 50–70% of seeded stocks** because **₹1,000 capital × 1% risk = ₹10.00 max risk/trade** makes `floor(10 / (atrMult × ATR)) === 0` shares on any stock priced above ~₹240–₹290 (`118/198` `EMA_RSI` BUY signals on `15m`+`1d` and `126/201` `SMA_ADX` BUY signals dropped silently with `quantity = 0`).
   - On `'1d'` daily candles, `TechnicalIndicatorService::vwap($candles, resetDaily: true)` resets VWAP on **every single day**, degrading VWAP into single-bar `TypicalPrice = (H+L+C)/3`.
2. **Broken Self-Learning Validation & Parameter Mapping:**
   - `ExperimentValidationService::validateOnUnseenData()` (`L66-68`) certifies an experiment as `VALIDATED` using `>=` without requiring `total_trades > 0`, meaning **two 0-trade backtests (`₹1,000 >= ₹1,000` and `PF 0 >= 0`) vacously PASS validation**.
   - `PostTradeInvestigationService::proposeExperimentForPattern()` (`L234-242`) mutates `adx_min` and `reward_ratio` even on strategies (`EMA_RSI_MOMENTUM`, `BOLLINGER_MEAN_REVERSION`) that **never read those parameters**.
   - Zero ML/Python models exist; `ModelVersion` stores rule-parameter JSON snapshots only.
3. **No Autonomous Loop or Live NSE Feed:**
   - `RunAutomatedPaperTradingCommand` (`trading:run-automation`) is **not scheduled** in `routes/console.php`, SL/Target monitoring only evaluates current LTP (ignoring intrabar high/low unless cron runs every tick/minute), and all prices/candles default to deterministic synthetic demo series unless an admin manually uploads a CSV.

---

## 2. Laravel Architecture Map

### 2.1 Technology & Packages (`composer.json`, `package.json`, Blade Views)
- **Backend:** PHP `^8.3` declared in `composer.json:9`, while installed Symfony 8 dependencies (`vendor/composer/installed.json`) enforce `PHP >= 8.4.1` via `vendor/composer/platform_check.php:7`. Framework: `laravel/framework: ^13.17`, `laravel/tinker: ^3.0`.
- **Frontend:** Server-rendered Blade templates loading Bootstrap `5.3.3`, Chart.js `4.4.7`, `luxon 3.5.0`, and `chartjs-chart-financial 0.2.1` via jsDelivr CDN (`resources/views/layouts/app.blade.php:8,101`, `resources/views/dashboard.blade.php:586-589`). Vite/Tailwind (`package.json`) is present as default scaffold (`resources/views/welcome.blade.php`, unused by any route).
- **Async / Queue / Cache:** Default `QUEUE_CONNECTION=database` (`jobs` table) and `CACHE_STORE=database` (`cache` table). No Redis or Horizon configured.

### 2.2 HTTP Surface & Middleware (`routes/web.php`, `app/Providers/AppServiceProvider.php`)

| Area | Route | Controller Method | Middleware / Policy |
|---|---|---|---|
| Entry & Auth | `GET /`, `GET/POST /login`, `GET/POST /register`, `POST /logout` | `AuthController` | `guest` / `auth`, `throttle:auth-login` (`5/min` by email+IP), `throttle:auth-register` (`5/min` by IP) |
| Dashboard | `GET /dashboard` | `DashboardController@index` | `auth` |
| Manual Orders | `POST /paper-orders`, `POST /paper-orders/{order}/cancel`, `POST /paper-orders/{order}/fill-demo` | `PaperOrderController@store/cancel/fillDemo` | `auth`, `throttle:paper-orders` (`30/min` user), `StorePaperOrderRequest`, `PaperOrderPolicy` |
| Demo Simulation | `POST /watchlist/{instrument}/demo-price`, `POST /portfolio/reset-demo` | `PaperOrderController@updateDemoPrice/resetDemoPortfolio` | `auth`, `throttle:paper-orders`, `allow_demo_price_override` & `is_demo_data` check |
| Market Data | `GET /market-data/candles`, `POST /market-data/import-csv`, `POST /market-data/seed-demo` | `MarketDataController` | `auth`, `throttle:csv-import` (`10/min` user), `InstrumentPolicy::manageMarketData` (`isAdmin()`) |
| Strategies & Backtest | `GET /strategies`, `POST /strategies/{strategy}/toggle-auto`, `POST /strategies/run-automation`, `POST /backtests/run` | `StrategyBacktestController` | `auth`, `throttle:automation` (`15/min`), `throttle:backtests` (`15/min`), `TradingStrategyPolicy` |
| Self-Learning | `GET /learning`, `POST /learning/investigate-pending`, `POST /learning/experiments/{experiment}/validate`, `.../promote`, `POST /learning/alerts/{alert}/read` | `LearningController` | `auth`, `throttle:automation`, `LearningExperimentPolicy`, `LearningAlertPolicy` |
| Future Webhooks | *(Not mounted yet)* | `VerifyWebhookSignature` middleware (`app/Http/Middleware/VerifyWebhookSignature.php`) | `webhooks` rate limiter (`60/min` IP), disabled via `config('trading.webhook.enabled') = false` |

### 2.3 Service, Job, Policy, and Console Layer
- **Trading Core (`app/Services/Trading/`):** `VirtualPortfolioService`, `ManualPaperTradingEngine`, `RiskManagementService`, `TransactionChargesService`, `AutomatedTradingService`, `DecimalMath`.
- **Quantitative & Strategy (`app/Services/Math/`, `Strategy/`, `Backtesting/`):** `StatisticsMathService`, `TechnicalIndicatorService`, `PerformanceMathService`, `StrategySignalEvaluator`, `BacktestService`, `MarketDataService`.
- **Self-Learning (`app/Services/Learning/`):** `PostTradeInvestigationService`, `ExperimentValidationService`.
- **Background Jobs (`app/Jobs/`) & CLI (`app/Console/Commands/`):** `MonitorPaperPositionsJob`, `RunAutomatedStrategyJob`, `RunStrategyBacktestJob`, `InvestigateCompletedTradeJob`, `RunAutomatedPaperTradingCommand` (`trading:run-automation {--timeframe=15m}`).

---

## 3. Database Schema Audit

Defined across **21 migrations** (`database/migrations/`), creating **25 tables**:

| Domain | Tables | Key Constraints, Precision & Indexes |
|---|---|---|
| Core & Queue | `users`, `password_reset_tokens`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs` | `users.is_admin` (`boolean`, non-fillable in `User.php:15`); unique `email` |
| Market Data | `instruments`, `market_candles`, `technical_indicators` | `instruments`: unique `(exchange, symbol)`, index `(is_active, is_watchlist)`, prices `decimal(16,4)`. `market_candles`: unique `(instrument_id, timeframe, candle_time)`, FK cascade delete. `technical_indicators`: unique `(instrument_id, timeframe, candle_time, indicator_name, params_hash)`, `value decimal(18,6)` |
| Multi-User Isolation | `user_strategy_settings`, `user_demo_quotes` | Unique `(user_id, strategy_id)` and `(user_id, instrument_id)`, FK cascade delete |
| Paper Trading | `paper_portfolios`, `paper_orders`, `paper_positions`, `paper_trades`, `trade_decision_logs` | Monetary columns `decimal(16,4)` / `decimal(8,4)`; `paper_orders.idempotency_key` unique; `paper_orders.instrument_id` FK `restrictOnDelete()`; `trade_decision_logs` links portfolio, instrument, order, position, trade, strategy with JSON snapshots |
| Strategies & Self-Learning | `trading_strategies`, `backtest_results`, `model_versions`, `trade_error_reports`, `learning_experiments`, `learning_alerts` | `trading_strategies.code` unique, `created_by_user_id` FK; `backtest_results.user_id`, `learning_experiments.user_id`, `trade_error_reports.user_id`, `learning_alerts.user_id` for per-user isolation |

### Schema Observations & Minor Risks
1. `paper_orders.idempotency_key` has a **global** unique index (`paper_orders_idempotency_unique`) rather than composite `(portfolio_id, idempotency_key)`, creating theoretical cross-user collision if deterministic keys are used outside `auto:` keys (`auto:{strategy_id}:{instrument_id}:{candleKey}` does not include `portfolio_id`! Look at `AutomatedTradingService.php:129,162` — **if two users auto-trade the same strategy, stock, and candle timestamp, User B's order silently returns User A's `PaperOrder` via `$existingOrder` lookup in `ManualPaperTradingEngine.php:110-116`!!** See Finding **CRIT-01**).
2. `trade_decision_logs` stores snapshots inline (`json`) without pruning/partitioning; high-frequency 5m scanning across many users would bloat the table over time.

---

## 4. End-to-End Trade Lifecycle (Signal → Completed Trade)

### 4.1 Manual Order Lifecycle
1. **UI Submission (`dashboard.blade.php:100` → `POST /paper-orders`):** Client JS estimates `risk = (entry - SL) * qty` (note: JS preview omits slippage and charges!) and submits `StorePaperOrderRequest`.
2. **Controller (`PaperOrderController@store`):** Resolves user's active portfolio (`getOrCreateDefaultPortfolio`), delegates to `ManualPaperTradingEngine::placeOrder()`.
3. **Atomic Validation & Execution (`ManualPaperTradingEngine::placeOrder` L85-279):**
   - Opens `DB::transaction()`.
   - Acquires `lockForUpdate()` on `PaperPortfolio` → resets daily tracking if IST date rolled over (`resetDailyLossTrackingIfNewDay`) → checks `idempotency_key` → locks `Instrument` → locks matching `PaperPosition` (`portfolio_id + instrument_id + trading_style + OPEN`).
   - Resolves market price (`UserDemoQuote` override if `is_demo_data && allow_demo_price_override`, else `Instrument::last_price`).
   - Simulates execution price (`TransactionChargesService::simulateExecutionPrice`) and charges (`calculateCharges`).
   - Calls `RiskManagementService::validateOrder()`. On failure: persists `REJECTED` `PaperOrder` + `TradeDecisionLog(RISK_CHECK_FAILED)` and throws `PaperOrderRejectedException` after transaction commit? Wait — `return null` commits the `REJECTED` order & `TradeDecisionLog` inside `DB::transaction`, then `L281-283` throws `PaperOrderRejectedException` so rejections are durably audited!
   - Non-marketable `LIMIT` (`BUY` limit < LTP, or `SELL` limit > LTP) calls `createOpenLimitOrder()` (`status = OPEN`, reserves cash on `BUY`, logs `LIMIT_ORDER_OPENED`).
   - Marketable `BUY` calls `executeBuyFill()` → `applyBuyFillToExistingOrder()`: marks order `FILLED`, creates or averages `PaperPosition`, debits `available_cash`, recomputes `invested_capital` & `virtual_balance`, logs `ORDER_FILLED`.
   - Marketable `SELL` calls `executeSellFill()` → `applySellFillToExistingOrder()`: marks order `FILLED`, computes pro-rata cost (`$sellQty / $openPosition->quantity`), creates `PaperTrade`, updates/closes `PaperPosition`, credits `available_cash`, updates `realised_pnl` and `daily_realised_pnl`, logs `ORDER_FILLED` / `POSITION_CLOSED`.
   - **Dispatches `InvestigateCompletedTradeJob::dispatch($trade->id)->afterCommit()`** (`L903`).

### 4.2 Automated Signal Lifecycle
1. **Trigger:** Either manual UI click (`POST /strategies/run-automation` → `StrategyBacktestController@runAutomation`) or Artisan CLI (`php artisan trading:run-automation --timeframe=15m`). **No automatic scheduler/cron exists.**
2. **Position/Limit Monitor (`AutomatedTradingService::monitorOpenPositionsAndLimitOrders` L206-295):**
   - Checks `OPEN` `LIMIT` orders against current LTP; fills crossed orders via `ManualPaperTradingEngine::fillOpenLimitOrder()`.
   - Checks `OPEN` `PaperPosition` rows against current LTP: `$ltp <= stop_loss_price` triggers Market `SELL` (`exit_reason = STOP_LOSS`); `$ltp >= target_price` triggers Market `SELL` (`exit_reason = TARGET`).
3. **Strategy Evaluation (`AutomatedTradingService::evaluateAndExecute` L35-199):**
   - Verifies `paper_only`, `UserStrategySetting` (or strategy fallback), `status === 'ACTIVE'`, and `!is_experimental`.
   - Loads latest `120` candles (`min 25`), calls `StrategySignalEvaluator::evaluate()`.
   - If `BUY` and no `OPEN` position exists for `(portfolio, instrument, style)`: computes safe quantity via `RiskManagementService::calculateSafeOrderQuantity()` and submits via `ManualPaperTradingEngine::placeOrder()`.
   - If `SELL` and matching `OPEN` position exists: squares off entire `quantity` via `ManualPaperTradingEngine::placeOrder()` (`exit_reason = STRATEGY_SELL`).

---

## 5. Exact Entry & Exit Conditions for All Three Strategies

Defined in `database/seeders/TradingStrategySeeder.php` and evaluated in `app/Services/Strategy/StrategySignalEvaluator.php`:

### Strategy 1: `EMA_RSI_MOMENTUM` (`EMA 9/21 + RSI Momentum`)
- **Style / Status:** `INTRADAY` | `ACTIVE` | `is_experimental = false`
- **Minimum Warmup:** `ema_9`, `ema_21`, `rsi_14` non-null (`>= 21` bars).
- **Seeded Parameters:** `ema_fast=9`, `ema_slow=21`, `rsi_period=14`, `rsi_min=50`, `rsi_max=70`, `atr_sl_multiplier=1.5`, `reward_ratio=2.0`. *(Note: `ema_fast`, `ema_slow`, `rsi_period` are hardcoded to 9, 21, 14 in `computeIndicatorSeries()` L32-34 rather than read dynamically from `$params`!)*
- **Trend Reference Filter:** `$referenceFilter = vwap ?? sma_20 ?? close`.
- **BUY Entry (`L145`):**
  - `EMA(9) > EMA(21)` **AND** `RSI(14) ∈ [50, 70]` **AND** `Close >= $referenceFilter`
  - **Stop-Loss:** `round(max(0.05, Close - 1.5 * ATR_eff), 2)` where `ATR_eff = max(Close * 0.008, ATR_14 ?? Close * 0.012)`
  - **Target:** `round(Close + (1.5 * ATR_eff * 2.0), 2)` (1:2 Risk/Reward)
- **SELL Exit (`L167`):** `EMA(9) < EMA(21)` **OR** `RSI(14) > 75.0` (plus SL/Target hits in monitor/backtest).

### Strategy 2: `BOLLINGER_MEAN_REVERSION` (`Bollinger Band + RSI Mean Reversion`)
- **Style / Status:** `SWING` | `ACTIVE` | `is_experimental = false`
- **Minimum Warmup:** `bb_lower`, `bb_middle`, `rsi_14` non-null (`>= 20` bars).
- **Seeded Parameters:** `bb_period=20`, `bb_stddev=2.0`, `rsi_period=14`, `rsi_entry_max=38`, `adx_max=30`, `atr_sl_multiplier=1.5`. *(`bb_period`, `bb_stddev`, `rsi_period` are hardcoded to 20, 2.0, 14 in `computeIndicatorSeries()`.)*
- **BUY Entry (`L202`):**
  - `Close <= BB_Lower(20, 2.0) * 1.005` **AND** `RSI(14) <= 38` **AND** (`ADX(14) === null` **OR** `ADX(14) <= 30`)
  - **Stop-Loss:** `round(max(0.05, Close - 1.5 * ATR_eff), 2)` where `ATR_eff = max(Close * 0.008, ATR_14 ?? Close * 0.012)`
  - **Target:** `round(max(Close * 1.01, BB_Middle_SMA20), 2)`
- **SELL Exit (`L222`):** `Close >= BB_Middle(20)` **OR** `RSI(14) >= 65.0`.

### Strategy 3: `SMA_ADX_BREAKOUT` (`SMA 20 + ADX Trend & RVOL Breakout`)
- **Style / Status:** `SWING` | `EXPERIMENTAL` | `is_experimental = true` (blocked from auto-trading)
- **Minimum Warmup:** `sma_20`, `adx_14`, `rvol_20` non-null (`>= 28` bars).
- **Seeded Parameters:** `sma_period=20`, `adx_period=14`, `adx_min=20`, `rvol_min=1.2`, `atr_sl_multiplier=2.0`, `reward_ratio=2.5`. *(`sma_period`, `adx_period` hardcoded to 20, 14 in `computeIndicatorSeries()`.)*
- **BUY Entry (`L257`):**
  - `Close > SMA(20)` **AND** `ADX(14) >= 20` **AND** `+DI(14) > -DI(14)` **AND** `RVOL(20) >= 1.2`
  - **Stop-Loss:** `round(max(0.05, Close - 2.0 * ATR_eff), 2)` where `ATR_eff = max(Close * 0.008, ATR_14 ?? Close * 0.015)`
  - **Target:** `round(Close + (2.0 * ATR_eff * 2.5), 2)` (1:2.5 Risk/Reward)
- **SELL Exit (`L279`):** `Close < SMA(20)` **OR** `-DI(14) > +DI(14)`.

---

## 6. Investigation: Why Backtests Often Produce Zero Trades

We executed a read-only diagnostic against in-memory seeded data (`NseDemoWatchlistSeeder` + `TradingStrategySeeder`, `90` bars per instrument/timeframe) across all **60 combinations** (3 strategies × 10 NSE stocks × `1d` & `15m`, Full `[idx 28..88]` and Out-of-Sample `[idx 63..88]`):

| Strategy | Timeframe | Zero-Trade Stocks (Full / OOS) | Total BUY Signals | Blocked by `qty == 0` | Total Executed Trades (Full) |
|---|---|---|---|---|---|
| `EMA_RSI_MOMENTUM` | `1d` | **6 / 10** (Full), **6 / 10** (OOS) | 56 | **34 (60.7%)** | 10 |
| `EMA_RSI_MOMENTUM` | `15m` | **5 / 10** (Full), **6 / 10** (OOS) | 142 | **84 (59.2%)** | 21 |
| `BOLLINGER_MEAN_REVERSION` | `1d` | **10 / 10** (Full), **10 / 10** (OOS) | **0** | 0 | **0** |
| `BOLLINGER_MEAN_REVERSION` | `15m` | **10 / 10** (Full), **10 / 10** (OOS) | **0** | 0 | **0** |
| `SMA_ADX_BREAKOUT` | `1d` | **7 / 10** (Full), **7 / 10** (OOS) | 88 | **60 (68.2%)** | 9 |
| `SMA_ADX_BREAKOUT` | `15m` | **7 / 10** (Full), **7 / 10** (OOS) | 113 | **66 (58.4%)** | 8 |

### Five Root Causes Identified

1. **₹1,000 Capital × 1% Risk Cap (₹10) Makes Higher-Priced NSE Stocks Untradeable (`qty = 0`):**
   - `BacktestService.php:160` sizes positions via `PerformanceMathService::positionSizing(capital: $cash, riskPct: 1.0, ...)`, so `maxRisk = ₹10.00`.
   - With `ATR_eff >= 0.8%` (typically `1.2%–1.8%` in demo candles) and `atr_sl_multiplier` of `1.5` or `2.0`, per-share SL distance exceeds ₹10 whenever `Price > ~₹240–₹290` (`ONGC ₹268.80`, `WIPRO ₹294.50`, `NTPC ₹362.00`, `COALINDIA ₹418.75`, `ITC ₹472.30`, `SBIN ₹785.00`, plus `BANKBARODA ₹242.40` on 2x ATR). `floor(10 / riskPerUnit)` evaluates to `0`, so every signal is silently skipped.
   - Note: `AutomatedTradingService` encounters the exact same mathematical constraint via `calculateSafeOrderQuantity()` — **7 out of 10 seeded stocks are structurally difficult or impossible to auto-trade with ₹1,000 capital and 1% risk under ATR stops.**
2. **Smooth Positive-Drift Demo Candles Never Touch Bollinger Lower Band (`BOLLINGER_MEAN_REVERSION` = 0/20 runs):**
   - Across `1,220` bar evaluations (`610` `1d` + `610` `15m`), `Close <= BB_Lower * 1.005` triggered **0 times** (`RSI <= 38` happened 34 times on `1d` and 38 times on `15m`, `ADX <= 30` ~415–425 times, but `Close` never touched `BB_Lower * 1.005`).
   - Cause: `MarketDataService::seedDemoCandles()` (`L170-175`) generates `wave = sin(...) * 0.012` + positive drift `+0.0012/bar`, keeping prices comfortably inside the 2-sigma envelope.
3. **VWAP Resets Daily on `'1d'` Candles (`TechnicalIndicatorService.php:213`):**
   - `StrategySignalEvaluator::computeIndicatorSeries()` passes `resetDaily: true` even when evaluating `'1d'` daily bars. Since every daily bar has a new `YYYY-MM-DD`, `VWAP` resets every bar to `(H+L+C)/3`, losing multi-session trend context.
4. **Very Short OOS Window (`26` evaluation bars) & Hardcoded Indicator Periods:**
   - Default seeding uses `90` bars. In Out-of-Sample mode (`outOfSampleFraction = 0.30`), `evalStartIdx = 63` leaving only indices `63..88` (**26 bars**). Strategies needing 20–28-bar setups or rare crossovers frequently emit zero signals in 26 bars. Meanwhile, changing `ema_fast`, `sma_period`, `bb_period`, or `rsi_period` in `strategy->parameters` has no effect because `computeIndicatorSeries()` hardcodes `9, 21, 14, 20`.
5. **Backtest Sizing/Risk Divergence & Zero-Diagnostic Persistence:**
   - `BacktestService` uses `PerformanceMathService::positionSizing()` (which omits slippage and buy/sell charges when sizing `qty`), whereas `AutomatedTradingService` uses `RiskManagementService::calculateSafeOrderQuantity()` (which includes 5 bps × 2 slippage + statutory charges). `BacktestResult` records no counts of skipped signals (`signals_total`, `skipped_qty_zero`, `skipped_daily_loss`, `skipped_cash`).

---

## 7. Paper Trading, Execution, Position Sizing & Charges Verification

| Feature | Implementation & File | Audit Verdict |
|---|---|---|
| Order Types & Sides | `MARKET` & `LIMIT`; `BUY` (LONG entry/add) & `SELL` (LONG exit) in `ManualPaperTradingEngine` | **WORKING** for LONG trades. Short selling is **not implemented** (`validateSellOrder` requires existing LONG position), even though `RiskManagementService::calculateSlippageAdjustedOrderRisk` & `computeOtherOpenExposure` contain `SHORT` formulas. |
| Slippage Simulation | `TransactionChargesService::simulateExecutionPrice` (`L16-49`): Market orders apply `5 bps` (`0.05%`) adverse slippage (`+5 bps` BUY, `-5 bps` SELL, floor `₹0.05`). Limit orders fill at `min(LTP, limit)` (BUY) or `max(LTP, limit)` (SELL) with `0` slippage. | **ACCURATE**. Verified realistic adverse direction. |
| NSE Charges | `TransactionChargesService::calculateCharges` (`L67-117`) | **VERIFIED**: Intraday brokerage `0.03%` (cap ₹20), Delivery `0%`; Intraday STT `0.025%` sell-side, Delivery STT `0.10%` both sides; NSE txn `0.00297%`; SEBI `0.0001%`; Stamp duty `0.003%` (Intraday buy) / `0.015%` (Swing buy); GST `18%` on `(brokerage + exchange_txn + sebi)`. |
| Position Sizing | `RiskManagementService::calculateSafeOrderQuantity` (`L112-173`) iterates lots checking full `validateOrder()` (incl. slippage + round-trip charges + aggregate exposure + cash). `PerformanceMathService::positionSizing` (`L75-124`) computes simple risk/capital cap. | **SOUND** in live/auto path; **INCONSISTENT** in `BacktestService` (uses simple sizing without charge/slippage deduction in sizing step). |
| SL & Target Handling | Stored on `PaperOrder` & `PaperPosition`; evaluated in `AutomatedTradingService::monitorOpenPositionsAndLimitOrders()` against current LTP and in `BacktestService` against bar `low <= SL` (priority over target) / `high >= target`. | **PARTIAL GAP**: Live/paper positions **do not auto-close** unless `trading:run-automation` or UI `"Run Auto Scan"` runs; no broker/background ticker checks SL/Target continuously. |
| Position Averaging | `RiskManagementService::validateBuyOrder` (`L370-430`) recomputes weighted-average entry `(oldInvested + newValue) / totalQty`, checks SL `< newAvgEntry`, adds historical + estimated exit charges + slippage, and prevents MTM double-counting on remaining daily budget. | **SOLID** after P0 fix. Minor attribution quirk: `PaperTrade::buy_order_id` (`ManualPaperTradingEngine.php:813-820`) grabs only the single `latest()` filled BUY order when closing an averaged position. |
| Arithmetic & Rounding | `DecimalMath` wraps `bcadd/bcsub/bcmul/bcdiv` at scale `8` and rounds to `4`. | **SAFE**, provided PHP `bcmath` extension is enabled (verified enabled on Hostinger PHP 8.4). Note `DecimalMath::str()` casts via `(float)` before formatting (`L44`), which is safe at INR equity scales (< $10^7$) though true string inputs lose precision beyond float53 if ever used at huge notional values. |

---

## 8. Risk Management & Security Controls Audit

### 8.1 Controls Verified as Strong
- **Paper-Only Enforcement:** Hardcoded `'real_trading_enabled' => false` in `config/trading.php:11`, enforced at entry of `RiskManagementService::validateOrder` (`L242`), `AutomatedTradingService::evaluateAndExecute` (`L41`), and `RunAutomatedPaperTradingCommand` (`L21`).
- **Concurrency & Locking:** `ManualPaperTradingEngine` runs `placeOrder`, `cancelOrder`, and `fillOpenLimitOrder` inside `DB::transaction()` acquiring `lockForUpdate()` on `PaperPortfolio`, `Instrument`, `PaperPosition`, and `PaperOrder`.
- **Multi-User Authorization / IDOR Protection:**
  - `LearningController` scopes queries to `Auth::id()` and enforces `Gate::authorize` (`LearningAlertPolicy`, `LearningExperimentPolicy`).
  - `StrategyBacktestController::toggleAuto` writes only to per-user `UserStrategySetting`, leaving shared `TradingStrategy::is_auto_enabled` untouched; backtest view checks `user_id` ownership (`L50-61`).
  - `PaperOrderController` enforces `PaperOrderPolicy` (`cancel`, `fillDemo`), isolates `updateDemoPrice` into per-user `UserDemoQuote` blocked in production / on non-demo instruments (`L101-107`), and `MarketDataController` enforces `InstrumentPolicy::manageMarketData` (`isAdmin()`).
  - `User::$fillable` (`User.php:15`) only allows `['name', 'email', 'password']`, preventing `is_admin` mass-assignment escalation.
- **Rate Limiting & Webhook Prep:** `AppServiceProvider::configureRateLimiters()` binds `throttle:*` to auth (`5/min`), orders (`30/min`), CSV (`10/min`), backtests (`15/min`), automation (`15/min`). `VerifyWebhookSignature` implements strict fail-closed HMAC-SHA256 + timestamp skew + `Cache::add` nonce replay check.

### 8.2 Remaining Security, Concurrency & Logic Findings

| ID | Severity | Location | Finding & Impact |
|---|---|---|---|
| **CRIT-01** | **CRITICAL** | `AutomatedTradingService.php:129,162` & `ManualPaperTradingEngine.php:110-116` | **Cross-User Idempotency Key Collision:** Automated orders build `idempotency_key` as `'auto:'.$strategy->id.':'.$instrument->id.':'.$candleKey.':BUY'` **without `portfolio_id`**. Because `paper_orders.idempotency_key` is globally unique (`ManualPaperTradingEngine::placeOrder` queries without `portfolio_id`), if User A's auto-trade executes on a candle, **User B's auto-trade for the same strategy/stock/candle matches User A's `PaperOrder` and returns User A's order object without placing User B's trade**! |
| **HIGH-01** | **HIGH** | `ExperimentValidationService.php:66-68` | **Vacuous 0-Trade Validation Pass:** `validateOnUnseenData()` marks an experiment `VALIDATED` using `>=` (`final_capital >= baseline && profit_factor >= baseline`) with no `total_trades > 0` requirement. Two 0-trade backtests automatically pass validation. |
| **HIGH-02** | **HIGH** | `ManualPaperTradingEngine.php:220-237,483-487` | **Unreserved Shares on Multiple `OPEN SELL LIMIT` Orders:** `placeOrder` validates `quantity <= openPosition->quantity` against total position size but does not reserve shares for existing `OPEN SELL LIMIT` orders. A user can submit multiple `OPEN SELL LIMIT` orders summing > held shares (subsequent fills throw at fill time). |
| **MED-01** | **MEDIUM** | `PostTradeInvestigationService.php:234-242` | **Mismatched Experiment Parameters:** Repeated loss proposals modify `adx_min` and `reward_ratio`, but `BOLLINGER_MEAN_REVERSION` ignores both (`adx_max` / `bb_middle`) and `EMA_RSI_MOMENTUM` ignores `adx_min` and indicator periods (`ema_fast`/`slow`). |
| **MED-02** | **MEDIUM** | `MarketDataService.php:35` & `TechnicalIndicatorService.php:213` | **VWAP Resets Every Bar on `1d` Timeframe:** `resetDaily: true` resets VWAP on every daily candle date, making daily `VWAP === TypicalPrice`. |
| **MED-03** | **MEDIUM** | `BacktestService.php:160` vs `AutomatedTradingService.php:111` | **Backtest Sizing Divergence:** Backtest sizing ignores entry/exit slippage and charges (`PerformanceMathService::positionSizing`) while live automation includes them (`calculateSafeOrderQuantity`), causing optimistic backtest fills compared to live execution. |
| **LOW-01** | **LOW** | `ManualPaperTradingEngine.php:521,526` | **Demo Override Ignored in Limit Open Log:** `createOpenLimitOrder` logs `$instrument->last_price` in `TradeDecisionLog` instead of `$portfolioService->resolveMarketPrice($instrument, $portfolio->user_id)`. |
| **LOW-02** | **LOW** | `ManualPaperTradingEngine.php:813-820` | **Partial/Averaged Trade `buy_order_id` Attribution:** `PaperTrade` only links `latest('executed_at')` `BUY` order rather than weighted/FIFO attribution across multiple fills. |
| **INFO-01** | **INFO** | `tests/` (Windows Sandbox) | Running `php artisan test` inside the Windows sandbox failed at PHPUnit bootstrap (`Cannot open bootstrap script "...\vendor/autoload.php"`), so the PHPUnit suite was **not executed** in this audit session; only direct PHP CLI scripts (`diag_backtest.php`, `diag_bb.php`) executed against SQLite `:memory:`. |

---

## 9. Self-Learning & AI Claims Evaluation

| Claimed Capability | Actual Implementation | Honest Assessment |
|---|---|---|
| Post-trade audit on win & loss | `InvestigateCompletedTradeJob` → `PostTradeInvestigationService::investigate()` | **IMPLEMENTED (Deterministic):** Reconciles arithmetic, checks planned R:R (`< 1.5`), detects fee erosion, classifies SL in `CHOPPY_LOW_ADX` (`ADX < 18`), records market regime (`rsi_14, atr_14, adx_14, rvol_20`). Requires `queue:work` running if `QUEUE_CONNECTION=database` (otherwise queued jobs sit in `jobs` table unless `"Investigate Pending"` is clicked!). |
| Learning alerts | `LearningAlert` created on calc errors, losses, repeated patterns, validation & promotion | **IMPLEMENTED:** Properly user-scoped; supports read/unread marking. |
| Propose experiments & guard promotion | `proposeExperimentForPattern()` creates `PROPOSED` `LearningExperiment`; `ExperimentValidationService::promoteExperiment()` requires `VALIDATED` + admin/owner | **PARTIALLY IMPLEMENTED / FLAWED:** Guardrails prevent auto-promotion, **but** proposals apply hardcoded +0.25/+0.5 parameter tweaks (often to parameters unused by that strategy), `validateOnUnseenData()` runs on only 1 stock/timeframe (not walk-forward multi-fold), **passes 0-trade runs**, and promotion mutates the **global** `TradingStrategy::$parameters`! |
| Machine Learning / AI Models | Zero Python scripts (`*.py`), zero ML libraries (`composer.json`), `ModelVersion.artifact_path` always `null` | **PLANNED ONLY (Not Implemented):** Only `StatisticsMathService::linearRegressionTrend()` (20-bar OLS slope/R²) is computed as chart telemetry. "AI" is currently purely deterministic IF/ELSE rules. |

---

## 10. Market Data Sources, Demo Candles, Real NSE & TradingView Roadmap

### 10.1 Why Demo Candles Appear Everywhere
1. `NseDemoWatchlistSeeder` marks all 10 equities `is_demo_data = true` and seeds 90 synthetic bars (`1d`, `15m`) with `source = 'demo_simulated'`, `is_demo = true`.
2. `MarketDataService::buildChartAndIndicatorPayload()` (`L258-261`) **automatically generates and saves 90 synthetic demo candles on the fly** whenever a requested `(instrument_id, timeframe)` has 0 rows (e.g., switching the chart dropdown to `5m` or `1h`).
3. Only manual admin CSV import (`POST /market-data/import-csv`) creates `is_demo = false` candles.

### 10.2 Required Steps for Real NSE Data (Compliant Architecture)
1. **Licensed Data Provider Adapter (`MarketDataProviderInterface`):** Integrate an official Indian broker/vendor API (e.g., **Zerodha Kite Connect Historical + WebSocket**, **Upstox API v2**, **Angel One SmartAPI**, or **DhanHQ**) — never use fragile unofficial exchange scraping.
2. **Real-Time Ingestion & Scheduler:** Add an authenticated quote/candle ingestion command scheduled during NSE trading hours (`09:15–15:30 IST`, Mon–Fri, excluding NSE holidays) updating `instruments.last_price` (`is_demo_data = false`) and upserting completed `5m`/`15m`/`1h`/`1d` `market_candles`.
3. **Demo vs Live Isolation:** Guard `MarketDataService::buildChartAndIndicatorPayload()` so non-demo instruments (`is_demo_data = false`) never auto-seed `demo_simulated` candles (`L258-261`), and enforce `TRADING_ALLOW_DEMO_PRICE_OVERRIDE=false` in production.

### 10.3 Required Steps for TradingView Integration
> [!NOTE]
> An embedded TradingView widget runs client-side in the user's browser and **does not** grant programmatic access to NSE OHLCV candle arrays. TradingView must be paired with an independent backend NSE data feed (above) plus Pine Script webhooks:

1. **Charting Layer (External UI):** Embed TradingView's official Advanced Real-Time Chart Widget (`tv.js`) or Lightweight Charts alongside Smart Trader AI's indicator telemetry panel (`NSE:SBIN`, etc., subject to TradingView's NSE delayed/data availability).
2. **Signal Webhook Endpoint (`POST /api/webhooks/tradingview`):** Mount `VerifyWebhookSignature` middleware (`app/Http/Middleware/VerifyWebhookSignature.php`), create a `TradingViewWebhookController` + `WebhookSignalLog` table, validate JSON schema (`symbol`, `action`, `timeframe`, `price`, `sl`, `tp`, `strategy_code`), cross-check against internal `StrategySignalEvaluator` + `RiskManagementService`, and log TradingView-vs-Internal agreement/conflict before executing paper trades.

---

## 11. UI Review: Missing Pieces for an Autonomous Agent

Inspecting `layouts/app.blade.php`, `dashboard.blade.php`, `strategies/index.blade.php`, and `learning/index.blade.php` revealed the following UX/operational gaps:

1. **No Autonomous Agent Control Bar / Heartbeat:** No visibility into whether Laravel Scheduler or `queue:work` is running, pending `jobs` / `failed_jobs` counts, last scan time, or a global/per-portfolio **Emergency Kill Switch**.
2. **No Per-Stock Auto Scope & Signal Telemetry Matrix:** Users cannot see *live* indicator readiness per watchlist stock (`EMA9 vs EMA21`, `RSI`, `ADX`, `RVOL`, `"HOLD"` reason, or `"QTY=0 under ₹10 risk"`) nor select which instruments/timeframes a strategy auto-trades.
3. **No Live Quotes / Chart Auto-Refresh:** `dashboard.blade.php` requires manual page reloads to reflect updated LTP, unrealised P&L, or auto-triggered trades.
4. **Zero-Trade Backtest Opacity:** `strategies/index.blade.php` shows `0 trades` with no diagnostic breakdown (total bars evaluated, BUY signals fired, signals blocked by ₹10 risk cap vs daily loss limit vs cash).
5. **Broken UX Elements for Non-Admins & Production:**
   - `dashboard.blade.php:280-286` renders the watchlist `"Simulate Price → Set"` form even in `production` (where clicking it triggers `HTTP 403`).
   - `dashboard.blade.php:331-365` renders `"Import CSV Candles"` to ordinary users (where uploading triggers `HTTP 403`).
   - `LearningController@index` passes `$modelVersions` (`L73`) to `learning/index.blade.php`, **but the Blade view never renders `$modelVersions`** or parameter diffs (`baseline_parameters` vs `candidate_parameters`).
6. **No Risk Utilization Gauge or TradingView/Webhook Settings Page:** Dashboard lacks an **Aggregate Open Risk Bar** (e.g., `₹18.52 / ₹30.00` open risk used) and has no UI to configure TradingView webhook endpoints, inspect Pine alert logs, or manage NSE watchlist instruments (Admin CRUD).

---

## 12. Phased Action Roadmap (Ready for Step-by-Step Prompts)

### Phase P0.5 — Critical Fixes Before Any Further Feature Work
1. **Fix `CRIT-01` (Idempotency Key Scoping):** Include `portfolio_id` in automated `idempotency_key` (`auto:{portfolio_id}:{strategy_id}:{instrument_id}:{candleKey}:{side}`) and migrate `paper_orders` unique index to `(portfolio_id, idempotency_key)`.
2. **Fix `HIGH-01` (Validation Gate):** Require `total_trades >= 5` (configurable min trades) and strict positive improvement (`>` or positive PF/expectancy) in `ExperimentValidationService::validateOnUnseenData()`.
3. **Fix `HIGH-02` (Open Sell Limit Reservation):** Reserve held share quantity across `OPEN` `SELL` limit orders inside `RiskManagementService::validateSellOrder()` / `PaperPosition`.
4. **Fix `MED-01`, `MED-02`, `MED-03`:**
   - Disable `resetDaily` VWAP reset on `'1d'` timeframe in `StrategySignalEvaluator` / `MarketDataService`.
   - Dynamically read strategy parameters (`ema_fast`, `ema_slow`, `bb_period`, `rsi_period`, `sma_period`, etc.) in `StrategySignalEvaluator::computeIndicatorSeries()`.
   - Align `BacktestService` sizing with `RiskManagementService::calculateSafeOrderQuantity()` and persist skip/diagnostic counters in `BacktestResult::metrics_json`.
   - Fix `PostTradeInvestigationService::proposeExperimentForPattern()` to propose strategy-appropriate parameters (`rsi_entry_max` / `adx_max` for Bollinger, `rsi_min`/`atr_sl_multiplier` for EMA/RSI, `adx_min`/`rvol_min` for Breakout).
5. **Cleanup Small UI/Audit Gaps:** Guard CSV import & Demo Price forms in `dashboard.blade.php`, render `$modelVersions` + parameter diffs in `learning/index.blade.php`, and delete unused `welcome.blade.php` or repurpose it cleanly.

### Phase P1 — Paper-Trading Completeness & Automated Runner
1. Schedule `trading:run-automation` in `routes/console.php` (`everyFiveMinutes()` / `everyMinute()` during NSE hours `09:15–15:30 IST`) + configure Hostinger cron (`* * * * * php artisan schedule:run` + `queue:work --stop-when-empty`).
2. Add **INTRADAY auto square-off** at `15:15–15:20 IST` so `INTRADAY` paper positions do not carry overnight indefinitely.
3. Add **Aggregate Open Risk KPI Bar**, **Pre-trade Slippage/Charges Preview**, **Per-Strategy Stock/Timeframe Scope**, and **Backtest Zero-Trade Diagnostics** in UI.
4. Decide portfolio capital/fractional-testing policy (e.g., either keep ₹1,000 strict on sub-₹250 stocks and surface a clear `"₹10/1% budget requires stock <= ~₹250"` indicator in UI, or support configurable virtual paper starting capital tiers like ₹10,000 / ₹1,00,000 for broader NSE stocks like `SBIN`/`TCS`).

### Phase P2 — Real NSE Market Data & TradingView Integration
1. Build `MarketDataProviderInterface` + broker API adapter (Kite / Upstox / SmartAPI / DhanHQ) with encrypted token config, rate-limited candle sync, and strict `is_demo_data = false` isolation (never auto-seeding demo candles on real instruments).
2. Add TradingView Advanced Chart Widget embed on Dashboard + `TradingViewWebhookController` behind `VerifyWebhookSignature`, with Pine Script JSON validation, signal cross-check vs `StrategySignalEvaluator`, and UI Webhook/Signal Audit tab.

### Phase P3 — Quantitative Intelligence & Walk-Forward Learning
1. Upgrade `TechnicalIndicatorService` & `StatisticsMathService`: add Supertrend, OBV, Covariance, Median, Z-score, Sortino Ratio, and proper multi-day Anchored/Rolling VWAP for swing timeframes.
2. Replace single-stock 30% validation with **rolling Walk-Forward Validation** across multiple unseen time windows & NSE symbols, plus per-user/cloned strategy versioning so promoting an experiment doesn't silently overwrite global strategies for all users.

### Phase P4 — Real Machine Learning & Agent Autonomy (Python/ML Phase)
1. Build a Python ML microservice or batch pipeline (`scikit-learn` / `XGBoost` / `LightGBM`) trained chronologically on exported `market_candles` + `technical_indicators` + `paper_trades` with strict **no-lookahead feature engineering**, probability calibration, and baseline comparison.
2. Store trained model metadata & metrics in `model_versions` (`artifact_path`), expose prediction probabilities + uncertainty intervals (`BUY` / `SELL` / `HOLD` / `NO TRADE`) alongside rule signals, and enforce shadow-mode paper testing before live-paper activation.
