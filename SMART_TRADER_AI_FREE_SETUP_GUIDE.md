# SMART TRADER AI — FREE-FIRST SETUP & PRODUCTION GUIDE (PHASE P2.5)

**Website:** https://sta.techdwar.com  
**Project Directory:** `C:\Project\SMART TRADER AI`  
**Mandatory Additional API Cost:** **₹0** (Free-First NSE Architecture)  
**Default Execution Mode:** Paper Trading Only (`TRADING_PAPER_ONLY=true`, `TRADING_REAL_ENABLED=false`)  
**Default Portfolio Risk Rules:** ₹1,000 Starting Virtual Capital | 1% Risk Per Trade (₹10 initial budget) | 3% Max Daily Loss | 3% Max Aggregate Open Risk | NSE Asia/Kolkata  

---

## 1. Free-First Architecture Overview

Smart Trader AI is engineered so you never need a paid TradingView subscription, TradingView API key, or third-party broker paid add-on to run automated paper trading and chart analytics:

```text
Upstox Analytics Token (Free, 1-Year Read-Only, No Static IP Needed)
  -> Authorized Upstox Market Data (REST Quotes, V3 Historical & Intraday Candles, NSE Master)
  -> Laravel Validation & Quality Filtering (OHLC integrity, complete bars, staleness check)
  -> MySQL Storage (Source-isolated demo vs genuine NSE data, OWNER_ONLY access)
  -> Technical Indicator Engine (SMA, EMA, RSI, MACD, VWAP, ATR, ADX, Bollinger, RVOL)
  -> Internal Laravel Strategy Engine (Independent BUY / SELL / HOLD / NO TRADE signals)
  -> Portfolio Risk Engine (1% per trade, 3% daily/aggregate cap, slippage + NSE charges)
  -> Paper Trading Engine & TradingView Lightweight Charts™ (Free Apache-2.0 charts)
  -> Post-Trade Investigation & Learning Reports
```

**Optional Integrations (Not Required):**
- **TradingView Pine Script Webhooks** (`/tradingview`) are disabled by default and require a paid TradingView plan only if you choose to send external alert webhooks. Your core application works 100% without them.

---

## 2. Step 1–6: Generating Your Free Upstox Analytics Token

According to Upstox official Developer API documentation:
- **Cost:** Free  
- **Validity:** 1 year from generation (no daily OAuth login required)  
- **Permissions:** Strictly read-only `GET` endpoints (cannot place, modify, or cancel orders)  
- **Static IP Requirement:** **None** required for market quotes, historical candles, intraday candles, option chain, market holidays, market timings, or market-data WebSockets. (Do not enable account/profile/order endpoints.)  
- **Account Limit:** Only **1** active Analytics Token exists per Upstox account at a time (generating a new one invalidates the previous one).

### Official Documentation Links
- Analytics Token Guide: https://upstox.com/developer/api-documentation/analytics-token/
- Upstox API Overview: https://upstox.com/developer/api-documentation/
- API Usage Policy: https://upstox.com/developer/api-documentation/api-usage-policy/
- Rate Limiting Rules: https://upstox.com/developer/api-documentation/rate-limiting/
- TradingView Lightweight Charts™: https://www.tradingview.com/lightweight-charts/ & https://tradingview.github.io/lightweight-charts/

### Token Generation Steps
1. **Step 1:** Sign in to your Upstox account at https://account.upstox.com.
2. **Step 2:** Open the Upstox Developer Apps console at https://account.upstox.com/developer/apps.
3. **Step 3:** Navigate to the **Analytics** tab.
4. **Step 4:** Click **Generate Token**.
5. **Step 5:** Confirm token generation (read-only access confirmation).
6. **Step 6:** Copy the generated **Analytics Token** immediately and keep it confidential. *(Never paste your token into `.env.example`, Git commits, screenshots, or chat.)*

---

## 3. Step 7–13: Connecting Your Token Inside Smart Trader AI

7. **Step 7:** Sign in as the **Administrator / Account Owner** and visit `/settings/integrations` (from top navigation: **Integrations**).
8. **Step 8:** Keep **Authentication Method** set to `Upstox Analytics Token (Recommended — Free, 1-Year, Read-Only, No Static IP)` and paste your token into **Analytics Token**. Leave **Token Expiry Date** blank (defaults cleanly to `+1 year`) or enter the exact expiry date shown in Upstox.
9. **Step 9:** Click **Save Token Securely**. Smart Trader AI encrypts your token in MySQL (`market_data_provider_connections.encrypted_credentials_json`) and binds it strictly to your owner user ID (`MARKET_DATA_ACCESS_MODE=OWNER_ONLY`).
   - *Safety Note:* Submitting the form later with another token while an active token exists will be blocked unless you explicitly check **Replace Existing Valid Token**.
10. **Step 10:** Click **Test Connection**. Smart Trader AI calls the public read-only `GET /v2/market/status/NSE` endpoint (requiring zero static IP) and updates provider health to `CONNECTED` with measured latency.
11. **Step 11:** Click **Sync NSE Instruments** to download `NSE.json.gz` and map approved watchlist symbols (`RELIANCE`, `TCS`, `INFY`, `NHPC`, etc.) to Upstox `NSE_EQ|...` instrument keys without overwriting demo histories.
12. **Step 12:** Under **Historical Candle Backfill**, select a mapped watchlist stock (e.g., `NHPC`), select `15m` or `1d`, set lookback `30` days, and click **Download Historical Candles**.
13. **Step 13:** Click **Refresh Quotes**, then open **Dashboard** (`/dashboard`) and confirm:
    - Quotes show `REALTIME` or `DELAYED` freshness badge with IST timestamp.
    - **TradingView Lightweight Charts™** renders real candlesticks, volume histogram, EMA/SMA/VWAP/Bollinger overlays, and trade markers directly from your backend data.
    - Click **Open Isolated LIVE_MARKET_PAPER Portfolio** to test paper trading in an isolated ledger separate from `DEMO` balances.

---

## 4. Environment Configuration Inventory (`.env` vs Database)

Smart Trader AI keeps sensitive integration tokens in encrypted database storage rather than requiring repeated `.env` edits or allowing web forms to rewrite `.env`.

| Variable Name | Purpose | Required / Optional | Safe Default | Managed By | Sensitivity |
| --- | --- | --- | --- | --- | --- |
| `TRADING_PAPER_ONLY` | Master safeguard enforcing virtual paper trading only | Required | `true` | `.env` (Automatic default) | Non-sensitive |
| `TRADING_REAL_ENABLED` | Master real-money blocker (must ALWAYS stay false) | Required | `false` | `.env` (Automatic default) | Non-sensitive |
| `TRADING_AUTOMATION_RUNNER_ENABLED` | Master switch enabling scheduled background scans | Required (for automation) | `false` | `.env` (Owner sets `true` ONLY after readiness check) | Non-sensitive |
| `TRADING_DAILY_SCAN_TIME_IST` | Post-close daily candle scanner time (`Asia/Kolkata`) | Optional | `15:40` | `.env` (Automatic) | Non-sensitive |
| `MARKET_DATA_PRIMARY_PROVIDER` | Primary NSE data adapter key | Required | `upstox` | `.env` (Automatic) | Non-sensitive |
| `MARKET_DATA_DEFAULT_AUTH_MODE` | Default provider auth workflow | Required | `analytics_token` | `.env` (Automatic) | Non-sensitive |
| `MARKET_DATA_ACCESS_MODE` | Restricts personal Upstox feeds strictly to token owner | Required | `OWNER_ONLY` | `.env` (Automatic) | Non-sensitive |
| `MARKET_DATA_AUTO_SYNC_ENABLED` | Enables scheduled quote/candle REST sync command | Optional | `false` | `.env` (Owner sets `true` after testing connection) | Non-sensitive |
| `MARKET_DATA_QUOTE_POLL_SECONDS` | REST quote polling interval baseline (seconds) | Optional | `60` | `.env` (Automatic) | Non-sensitive |
| `UPSTOX_USE_V3_ENDPOINTS` | Enables Upstox V3 historical/intraday/LTP endpoints with V2 fallback | Optional | `true` | `.env` (Automatic) | Non-sensitive |
| `UPSTOX_CLIENT_ID` / `UPSTOX_CLIENT_SECRET` / `UPSTOX_REDIRECT_URI` | Optional OAuth 2.0 daily login credentials | **Optional** (Not needed for Analytics Token) | *(empty)* | Database UI or `.env` | **Sensitive** |
| `TRADINGVIEW_WEBHOOK_ENABLED` | Optional external TradingView alert webhook toggle | **Optional** | `false` | `.env` or `/tradingview` | Non-sensitive |
| `TRADINGVIEW_SHADOW_MODE` | Keeps any optional external webhooks in audit-only shadow mode | Optional | `true` | `.env` or `/tradingview` | Non-sensitive |
| `TRADINGVIEW_WEBHOOK_SECRET` / `TRADINGVIEW_HMAC_SECRET` | Optional webhook verification secret | **Optional** | *(empty)* | Encrypted DB or `.env` | **Sensitive** |

*(The live Upstox Analytics Token itself is stored exclusively in MySQL encrypted JSON column `market_data_provider_connections.encrypted_credentials_json` via Laravel `APP_KEY` encryption.)*

---

## 5. Pre-Activation Verification Steps (Host Machine & Hostinger)

Execute these commands in a standard terminal outside restricted sandboxes before turning on `TRADING_AUTOMATION_RUNNER_ENABLED=true`:

### A. Isolated MySQL Concurrency & Migration Verification
1. Create an isolated MySQL test database (`smart_trader_ai_test` — **never** run tests against your live production schema):
   ```powershell
   mysql -u root -p -e "CREATE DATABASE IF NOT EXISTS smart_trader_ai_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   ```
2. Run migrations, the full test suite, and the MySQL concurrency tests:
   ```powershell
   $env:DB_CONNECTION="mysql"
   $env:DB_HOST="127.0.0.1"
   $env:DB_PORT="3306"
   $env:DB_DATABASE="smart_trader_ai_test"
   $env:DB_USERNAME="root"
   $env:DB_PASSWORD="YOUR_MYSQL_PASSWORD"
   php artisan test
   php artisan test --group=mysql-concurrency
   ```

### B. Laravel Pint Code-Style Verification
```powershell
php vendor/bin/pint --test
```

### C. Hostinger Cron & Queue Worker Setup
1. In **Hostinger hPanel -> Advanced -> Cron Jobs**, add a Custom 1-minute (`* * * * *`) cron job pointing to the PHP 8.4 binary on your hosting plan:
   ```bash
   * * * * * cd /home/USERNAME/domains/sta.techdwar.com/public_html && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
   ```
2. If your shared hosting plan does not allow a persistent `queue:work` supervisor daemon, add a queue-drain cron step (or verify Hostinger's minimum cron interval supports 1 minute):
   ```bash
   * * * * * cd /home/USERNAME/domains/sta.techdwar.com/public_html && /usr/bin/php artisan queue:work --stop-when-empty --max-time=50 >> /dev/null 2>&1
   ```
   > **Shared Hosting Note:** Periodic 1-minute REST polling works cleanly over shared hosting cron without requiring a VPS. True sub-second tick-by-tick WebSocket streaming requires a persistent supervisor worker/VPS and is intentionally not required for `15m` / `1d` paper trading.
3. Verify scheduler & manual diagnostics on Hostinger SSH:
   ```bash
   php artisan migrate --force
   php artisan schedule:list
   php artisan schedule:run
   php artisan trading:sync-market-data --mode=quotes --force
   php artisan trading:monitor-positions
   php artisan queue:work --stop-when-empty
   ```
4. Verify in `/settings/integrations` (**Production Readiness Gate**) that **Scheduler Heartbeat** updates to green `PASS` from actual cron executions (do **not** rely on `schedule:list` alone!).

---

## 6. Activating Private Paper Trading (After All Readiness Gates Pass)

Once all 10 prerequisite readiness gates on `/settings/integrations` show `PASS`:
1. Update production `.env` manually on Hostinger:
   ```dotenv
   MARKET_DATA_AUTO_SYNC_ENABLED=true
   TRADING_AUTOMATION_RUNNER_ENABLED=true
   TRADING_PAPER_ONLY=true
   TRADING_REAL_ENABLED=false
   TRADINGVIEW_SHADOW_MODE=true
   ```
2. Clear config cache (`php artisan config:clear && php artisan config:cache`).
3. On `/dashboard`, ensure your active portfolio is `LIVE_MARKET_PAPER` (not `DEMO`) and click **Start Automation**.
4. Verify on `/settings/integrations` that all 11 required readiness gates now display `PASS`.

---

## 7. Token Renewal & Troubleshooting

### Renewing Your 1-Year Analytics Token
- Smart Trader AI creates a **WARNING** `LearningAlert` and shows an expiry banner **14 days before** `token_expires_at` (and pauses sync if expired).
- To renew: visit Upstox Developer Apps -> **Analytics** tab -> Generate New Token -> open `/settings/integrations` -> paste the new token -> check **Replace Existing Valid Token** -> click **Save Token Securely** -> click **Test Connection**.

### Common Errors & Resolutions
- **`TOKEN_EXPIRED` / HTTP 401:** Token reached 1-year expiry or was invalidated because another Analytics Token was generated on Upstox. Generate a fresh token and replace it cleanly.
- **`RATE_LIMIT_EXCEEDED` / HTTP 429:** Smart Trader AI automatically applies a 5-minute cooldown (`cooldown_until`). Ensure only one scheduler cron is active (`php artisan schedule:list`).
- **`DATA_ENTITLEMENT_REQUIRED` on Non-Owner Account:** Expected under `MARKET_DATA_ACCESS_MODE=OWNER_ONLY`. Other users should use `DEMO` or `HISTORICAL_REPLAY` portfolios rather than sharing one personal Upstox token.
- **`STALE_MARKET_DATA`:** Market is closed (`09:15–15:30 IST` Mon–Fri excluding NSE holidays) or `MARKET_DATA_AUTO_SYNC_ENABLED=false`. Click **Refresh Quotes** during open hours or check Hostinger cron heartbeats.
- **External TradingView Tab Shows Blank / Error:** External TradingView widgets are browser-embedded (`s3.tradingview.com`) and optional; your main **TradingView Lightweight Charts™** tab runs solely on backend candles and continues working normally.

---

## 8. Phase P3 Quantitative Intelligence & Mock/Historical Paper Trading (Works Before Upstox Token)

> **IMPORTANT STATUS NOTICE:** Phase **P2.5 is incomplete** until you add your Upstox Analytics Token in `/settings/integrations`, verify live NSE connectivity, and complete host MySQL/Pint/cron checks. **No production change may go live until then** (`TRADING_AUTOMATION_RUNNER_ENABLED=false`, `TRADING_PAPER_ONLY=true`, `TRADING_REAL_ENABLED=false`).

Even without a live Upstox token, **Phase P3 Quantitative & Market Behaviour Intelligence** and **TradingView Lightweight Charts™ (Open-Source Apache-2.0, zero paid API, zero broker integration)** operate cleanly on isolated `DEMO` and `HISTORICAL_REPLAY` candles:
- **Chart Overlays & Oscillators (`/dashboard`):** Toggle `SMA (20)`, `EMA (9)`, `VWAP`, `Bollinger (20,2)`, and `Supertrend (10,3)` directly on Lightweight Charts, or inspect `RSI (14)`, `MACD`, `OBV (On-Balance Volume)`, and `Volume & RVOL`.
- **P3 Market Intelligence & Behaviour Telemetry Panel:** Displays `Market Regime`, `Fear/Greed Proxy (0–100)`, `Z-Score / Median`, `Watchlist Breadth`, `Panic Selling / FOMO Buying` volume-price proxies, and portfolio `Sortino Ratio` via `GET /intelligence/snapshot` and `POST /intelligence/compute`.
- **Rolling Walk-Forward Validation:** `ExperimentValidationService::validateWalkForward()` evaluates candidate rules across chronological out-of-sample windows (`learning_experiments.walk_forward_json`) without auto-promoting unapproved rules.
