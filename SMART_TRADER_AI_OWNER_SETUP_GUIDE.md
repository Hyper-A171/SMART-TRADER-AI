# SMART TRADER AI — OWNER SETUP & OPERATIONS GUIDE (WINDOWS + HOSTINGER)

**Target Mode:** NSE Equities Paper Trading Only (`₹1,000` Virtual Capital | `1%` Risk/Trade | `3%` Daily Loss & Aggregate Open Risk Limit | Mandatory Stop-Loss)  
**Safety Configuration:** `TRADING_PAPER_ONLY=true` | `TRADING_REAL_ENABLED=false` | `TRADING_AUTOMATION_RUNNER_ENABLED=false` (Keep `false` until all 9 technical readiness gates pass)  
**Mandatory API Cost:** `₹0` (Free Upstox Analytics Token + Free TradingView Lightweight Charts™ Apache-2.0)

---

## 1. Immediate `.env` Cleanup (Local Windows Security Check)

1. Open `C:\Project\SMART TRADER AI\.env`.
2. Ensure the following lines use clean mode identifiers (never paste tokens into `MARKET_DATA_DEFAULT_AUTH_MODE=`):
   ```dotenv
   MARKET_DATA_PRIMARY_PROVIDER=upstox
   MARKET_DATA_DEFAULT_AUTH_MODE=analytics_token
   MARKET_DATA_ACCESS_MODE=OWNER_ONLY
   MARKET_DATA_AUTO_SYNC_ENABLED=false
   TRADING_PAPER_ONLY=true
   TRADING_REAL_ENABLED=false
   TRADING_AUTOMATION_RUNNER_ENABLED=false
   TRADINGVIEW_SHADOW_MODE=true
   ```
   *(Note: Your existing encrypted Analytics Token inside `database/database.sqlite` remains intact — **do not regenerate a new token unless you intentionally want to rotate it**.)*
3. If your earlier `.env.example` (which previously contained a pasted JWT string and has now been cleaned to `analytics_token`) was ever committed or pushed to a remote repository, immediately generate a replacement Analytics Token in **Upstox Developer Apps -> Analytics** and save it via `/settings/integrations` (checking **Replace Existing Valid Token**).

---

## 2. Correct Your Token Expiry Date in `/settings/integrations`

1. Sign in as your authorized owner admin account (`is_admin=true`) and visit:  
   `http://127.0.0.1:8000/settings/integrations`
2. In **Token Expiry Date (IST — JWT exp / Upstox Console)**, select the exact expiry date displayed on your Upstox Developer Console (for example, `2027-12-10`), leave the token input blank, and click **Save Token Securely**.
3. Verify the expiry card displays the exact IST date without +1 day UTC drift and with clean `d M Y, H:i:s IST` formatting.

---

## 3. Complete Watchlist Historical Data Backfill & Live Quotes

1. Open `http://127.0.0.1:8000/settings/integrations`.
2. Make sure a queue worker is running locally in a terminal so queued batch backfill jobs execute:
   ```powershell
   cd "C:\Project\SMART TRADER AI"
   php artisan queue:work database --tries=2
   ```
3. In **Historical Candle Backfill -> Queued Batch Watchlist Backfill**:
   - First select **15m (30d)** -> Lookback `30` -> click **Backfill All Watchlist Instruments**.
   - Once complete, select **1d (90d)** -> Lookback `90` -> click **Backfill All Watchlist Instruments**.
4. Verify in **Watchlist Historical Data Readiness** that all 10 stocks (`BANKBARODA`, `COALINDIA`, `ITC`, `NHPC`, `NTPC`, `ONGC`, `PNB`, `SBIN`, `TATASTEEL`, `WIPRO`) show `READY` for both `15m` and `1d` (`>= 35` completed genuine candles each).
5. To keep automatic quotes & candle syncing active while keeping order execution safely paused (`TRADING_AUTOMATION_RUNNER_ENABLED=false`), set in `.env`:
   ```dotenv
   MARKET_DATA_AUTO_SYNC_ENABLED=true
   ```
6. Click **Test Internal Scanner (Dry-Run)** and **Run Safe Diagnostics** (`0` orders are created during dry-run).

---

## 4. Provisioning Authorized Admin Accounts Safely (CLI Only)

Ordinary registration always creates standard non-admin users (`is_admin=false`). To promote or create an owner admin explicitly via CLI without hardcoded passwords:

```powershell
# Grant admin access to an existing registered user:
php artisan trading:provision-admin owner@example.com

# Or create a brand-new owner admin interactively (prompts securely for password):
php artisan trading:provision-admin owner@example.com --name="Owner Name" --create

# Revoke admin privileges if needed:
php artisan trading:provision-admin user@example.com --revoke
```

---

## 5. Local Windows Scheduler & Queue Worker Guide

The autonomous scheduler and background queue worker operate independently of your web browser (keeping Chrome/Edge closed works cleanly as long as Laravel's scheduler & worker processes run).

### Option A: Development Terminals (Keep Terminals Open While Testing)
- **Inspect schedule:** `php artisan schedule:list`
- **Trigger one single scheduled tick:** `php artisan schedule:run`
- **Continuous local development scheduler (runs until Ctrl+C):** `php artisan schedule:work`
- **Continuous local database queue worker (runs until Ctrl+C):** `php artisan queue:work database --tries=2 --sleep=3`
- **Stop cleanly:** Press `Ctrl + C` in the terminal windows.

### Option B: Persistent Local Execution (Windows Task Scheduler)
Create two basic tasks (only if you intentionally want background execution across reboots):
1. **Scheduler Task:** Repeat every `1 minute` indefinitely -> Action: Start `php.exe` with arguments `artisan schedule:run` in Start-in directory `C:\Project\SMART TRADER AI`.
2. **Queue Worker Task:** Repeat every `1 minute` (or at startup) -> Action: Start `php.exe` with arguments `artisan queue:work database --stop-when-empty --tries=2` in `C:\Project\SMART TRADER AI`.
3. Verify timestamps in `/settings/integrations` (**Scheduler Heartbeat** and **Queue Worker Health**). Keep `TRADING_AUTOMATION_RUNNER_ENABLED=false` during infrastructure testing.

---

## 6. SQLite to MySQL 8.x Migration & Isolated Concurrency Testing (Windows & Hostinger)

### Step 1: Verify & Backup Local SQLite
Run read-only backup + row/balance checksum check:
```powershell
php artisan trading:verify-mysql-migration --backup-sqlite
```

### Step 2: Prepare Isolated MySQL Databases (Local Windows MySQL 8.x)
Start your local MySQL 8.x server on port `3306`, then execute in `mysql`:
```sql
CREATE DATABASE IF NOT EXISTS smart_trader_ai CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS smart_trader_ai_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

### Step 3: Run MySQL Concurrency & Migration Verification on Isolated `smart_trader_ai_test`
Never point tests at your production/application database. In PowerShell:
```powershell
$env:DB_CONNECTION="mysql"
$env:DB_HOST="127.0.0.1"
$env:DB_PORT="3306"
$env:DB_DATABASE="smart_trader_ai_test"
$env:DB_USERNAME="<YOUR_MYSQL_TEST_USER>"
$env:DB_PASSWORD="<YOUR_MYSQL_TEST_PASSWORD>"

php artisan test --group=mysql-concurrency

# Remove overrides afterward:
Remove-Item Env:DB_CONNECTION,Env:DB_DATABASE,Env:DB_USERNAME,Env:DB_PASSWORD -ErrorAction SilentlyContinue
```

### Step 4: Migrate Application Data Cleanly to MySQL (`smart_trader_ai`)
1. Copy your local `.env` `APP_KEY` **exactly** to the target environment before migrating so encrypted `market_data_provider_connections.encrypted_credentials_json` remains decryptable.
2. Point `.env` (or Hostinger `.env`) to `DB_CONNECTION=mysql` and run schema migrations (never run `migrate:fresh` or `db:wipe` on live data):
   ```bash
   php artisan migrate --force
   ```
3. Import table rows in parent-before-child foreign-key order (`users`, `trading_strategies`, `instruments`, `market_data_provider_connections`, `paper_portfolios`, `market_candles`, `market_quotes`, `paper_orders`, `paper_positions`, `paper_trades`, `automation_heartbeats`, etc.) from a non-destructive MySQL dump/export script, preserving primary keys and `AUTO_INCREMENT` values.
4. Validate counts and portfolio balances:
   ```bash
   php artisan trading:verify-mysql-migration
   php artisan trading:diagnose-candles
   ```
5. **Rollback:** Keep the timestamped SQLite snapshot created under `storage/app/backups/sqlite_snapshot_*.sqlite`; switching `DB_CONNECTION=sqlite` back to `.env` immediately restores local state without data loss.

---

## 7. Hostinger Production Cron & Worker Setup (`sta.techdwar.com`)

1. Confirm your exact hosting directory & PHP 8.4 binary path via SSH/hPanel first (for example `/home/<u_account>/domains/sta.techdwar.com/public_html` or project root, and `which php` verifying `PHP >= 8.4.1`).
2. Verify Hostinger's Cron Jobs panel permits **every 1 minute (`* * * * *`)** execution.
   - **Important:** If your shared hosting plan restricts cron frequency to every 5 or 15 minutes, 1-minute intraday SL/Target monitoring (`trading:monitor-positions`) cannot run at 1-minute cadence — operate in **Swing (`1d`) mode only** or use a VPS supporting 1-minute cron/Supervisor.
3. Configure Hostinger Cron Jobs using your verified paths:
   ```cron
   * * * * * cd /actual/path/to/smart-trader-ai && /actual/php84/bin/php artisan schedule:run >> /dev/null 2>&1
   * * * * * cd /actual/path/to/smart-trader-ai && /actual/php84/bin/php artisan queue:work database --stop-when-empty --max-time=50 --tries=2 >> /dev/null 2>&1
   ```
   *(All scheduled tasks use `Cache::lock(...)` and `withoutOverlapping()` to prevent concurrent overlaps on shared hosting.)*

---

## 8. Safe Final Owner Activation Checklist

Only after `/settings/integrations` shows **9 / 9 Technical Gates PASS**:
1. Confirm `TRADING_PAPER_ONLY=true` and `TRADING_REAL_ENABLED=false`.
2. Flip `TRADING_AUTOMATION_RUNNER_ENABLED=true` in `.env` and run `php artisan config:clear`.
3. Enable automation per portfolio in the Dashboard (`Agent Control Center` -> `Start Autonomous Agent`) and verify Gate 10 flips to **10 / 10 PASS** (`Paper Trading Only`).
