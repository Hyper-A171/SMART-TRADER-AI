# Smart Trader AI — Setup & Deployment Guide

> **Safety Notice:** Smart Trader AI is configured strictly for **NSE paper trading only** (`TRADING_PAPER_ONLY=true`, `TRADING_REAL_ENABLED=false`). Real-money broker execution is disabled in configuration and enforced in risk and execution services.

---

## 1. Local Development (Windows 11 + VS Code)

### Prerequisites
- **PHP 8.4+** (with extensions: `bcmath`, `curl`, `fileinfo`, `gd`, `intl`, `mbstring`, `mysqli`, `openssl`, `pdo_mysql`, `pdo_sqlite`, `sodium`, `sqlite3`, `zip`)
- **Composer 2.x**
- **MySQL 8.0+** (installed locally: MySQL 8.4.9)
- **Node.js 20+** and **npm**

### Initial Setup
```powershell
# 1. Start local MySQL (if not running as a Windows service)
mysqld --datadir="$env:LOCALAPPDATA\MySQL\MySQL84\data" --port=3306 --bind-address=127.0.0.1

# 2. Install PHP dependencies
composer install

# 3. Configure environment
Copy-Item .env.example .env
php artisan key:generate
```

Update `.env` with your local MySQL credentials:
```env
APP_NAME="Smart Trader AI"
APP_ENV=local
APP_DEBUG=true
APP_URL=http://127.0.0.1:8000

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=smart_trader_ai
DB_USERNAME=root
DB_PASSWORD=

QUEUE_CONNECTION=database

TRADING_PAPER_ONLY=true
TRADING_REAL_ENABLED=false
TRADING_DEFAULT_EXCHANGE=NSE
TRADING_CURRENCY=INR
TRADING_TIMEZONE=Asia/Kolkata
TRADING_INITIAL_CAPITAL=1000.00
TRADING_RISK_PER_TRADE_PCT=1.00
TRADING_MAX_DAILY_LOSS_PCT=3.00
```

Create the database, run migrations & seed demo NSE watchlist + strategies:
```powershell
mysql -h 127.0.0.1 -P 3306 -u root -e "CREATE DATABASE IF NOT EXISTS smart_trader_ai CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
php artisan migrate
php artisan db:seed
```

### Running Locally
Terminal 1 — Web server:
```powershell
php artisan serve
```

Terminal 2 — Queue worker (processes post-trade error investigation and async jobs):
```powershell
php artisan queue:work --tries=3
```

Optional — Run automated paper-trading scan & SL/Target monitor manually:
```powershell
php artisan trading:run-automation --timeframe=15m
```

Default seeded demo trader credentials:
- **Email:** `trader@smarttrader.ai`
- **Password:** `password`

### Running Automated Tests
```powershell
php artisan test
```

---

## 2. Hostinger Production Deployment

### Option A: Hostinger Shared / Cloud Hosting (hPanel)
1. **PHP Version:** In hPanel → **Advanced → PHP Configuration**, select **PHP 8.3** or **PHP 8.4** and enable `pdo_mysql`, `mbstring`, `openssl`, `bcmath`, `intl`, `zip`, `curl`.
2. **MySQL Database:** Create a MySQL database and user in hPanel → **Databases → Management**. Note host (`localhost`), DB name, username, and password.
3. **Upload / Git Deploy:**
   - Clone or upload the project outside `public_html` (e.g., `/home/<user>/smart-trader-ai`).
   - Point your domain's document root to `/home/<user>/smart-trader-ai/public` (or symlink `public_html` to `smart-trader-ai/public` — never expose `.env`, `app/`, or `storage/` in web root).
4. **Install & Optimize:**
   ```bash
   composer install --no-dev --optimize-autoloader
   cp .env.example .env
   php artisan key:generate
   # Edit .env with production MySQL credentials, APP_ENV=production, APP_DEBUG=false, APP_URL=https://yourdomain.com
   php artisan migrate --force
   php artisan db:seed --class=TradingStrategySeeder --force
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```
5. **Cron Jobs (hPanel → Advanced → Cron Jobs):**
   - Queue processing on shared hosting (runs queued jobs every minute without a persistent daemon):
     ```bash
     * * * * * cd /home/<user>/smart-trader-ai && php artisan queue:work --stop-when-empty --tries=3 >> /dev/null 2>&1
     ```
   - Run the Laravel scheduler every minute. Replace direct scanner cron entries to avoid double execution. Keep the queue consumer above.
     ```bash
     * * * * * cd /home/<user>/smart-trader-ai && php artisan schedule:run >> storage/logs/scheduler.log 2>&1
     ```

   - Verify that the host permits the scheduler to remain alive through the minute. With the paper runner and market sync enabled, the 15-second protection cycle runs inline. Confirm checks at approximately 00/15/30/45 seconds on staging during an open session. Disable supplemental checks with MARKET_DATA_FAST_PROTECTION=false if the host cannot sustain them. Keep the minute schedule and critical alerts, and treat resulting monitoring gaps as a deployment blocker.
   - For upgrades preserve APP_KEY, database, credentials, positions and existing strategy settings. Do not run initial setup or reseed. Check migration status and include new services before updating cached config and restarting workers. Verify the live provider and recipient-side Telegram delivery separately.

### Option B: Hostinger VPS (Ubuntu + Nginx/Apache + Supervisor)
1. Install PHP 8.4-FPM, Composer, MySQL 8, Nginx, and Supervisor.
2. Point Nginx `root` to `/var/www/smart-trader-ai/public`.
3. Configure Supervisor (`/etc/supervisor/conf.d/smart-trader-worker.conf`) for persistent queue processing:
   ```ini
   [program:smart-trader-worker]
   process_name=%(program_name)s_%(process_num)02d
   command=php /var/www/smart-trader-ai/artisan queue:work database --sleep=3 --tries=3 --max-time=3600
   autostart=true
   autorestart=true
   numprocs=1
   redirect_stderr=true
   stdout_logfile=/var/www/smart-trader-ai/storage/logs/worker.log
   ```
4. Reload Supervisor (`supervisorctl reread && supervisorctl update && supervisorctl start smart-trader-worker:*`).

---

## 3. Security Checklist
- Never commit `.env` or real broker/API credentials.
- Keep `APP_DEBUG=false` in production.
- Keep `TRADING_PAPER_ONLY=true` and `TRADING_REAL_ENABLED=false`.
- Ensure `storage/` and `bootstrap/cache/` are writable by the web/PHP user, and `public/` is the sole web document root.
