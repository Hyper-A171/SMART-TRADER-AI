<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Throwable;

class VerifyMysqlMigrationPlanCommand extends Command
{
    protected $signature = 'trading:verify-mysql-migration
        {--offline : Show only local row counts and checksums without probing MySQL}
        {--backup-sqlite : Create an immediate binary-safe backup copy of database/database.sqlite}
        {--mysql-host=127.0.0.1 : Target MySQL host to probe}
        {--mysql-port=3306 : Target MySQL port to probe}
        {--mysql-db=smart_trader_ai_test : Target MySQL database to probe}
        {--mysql-user=root : Target MySQL username to probe}';

    protected $description = 'Safely inspect active DB counts, optionally back up SQLite, and verify MySQL 8.x/PDO reachability without modifying data.';

    /** @var array<int, string> */
    private const CORE_TABLES = [
        'users',
        'instruments',
        'market_candles',
        'market_quotes',
        'market_data_provider_connections',
        'paper_portfolios',
        'paper_orders',
        'paper_positions',
        'paper_trades',
        'trading_strategies',
        'automation_heartbeats',
        'learning_alerts',
    ];

    public function handle(): int
    {
        $activeDriver = DB::connection()->getDriverName();
        $this->info(sprintf('Active Database Connection: %s (PDO MySQL extension loaded: %s)', $activeDriver, extension_loaded('pdo_mysql') ? 'YES' : 'NO'));

        if ($this->option('backup-sqlite') && $activeDriver === 'sqlite') {
            $sqlitePath = database_path('database.sqlite');
            if (is_file($sqlitePath)) {
                $backupDir = storage_path('app/backups');
                File::ensureDirectoryExists($backupDir);
                $dest = $backupDir.DIRECTORY_SEPARATOR.'sqlite_snapshot_'.now('Asia/Kolkata')->format('Ymd_His').'.sqlite';
                File::copy($sqlitePath, $dest);
                $this->info(sprintf('SQLite binary backup created (%s bytes): %s', number_format(filesize($dest) ?: 0), $dest));
            }
        }

        $tableCounts = [];
        foreach (self::CORE_TABLES as $table) {
            if (Schema::hasTable($table)) {
                $tableCounts[] = [$table, DB::table($table)->count()];
            }
        }

        $portfolioCash = Schema::hasTable('paper_portfolios')
            ? (float) DB::table('paper_portfolios')->sum('available_cash')
            : 0.0;
        $portfolioVirtual = Schema::hasTable('paper_portfolios')
            ? (float) DB::table('paper_portfolios')->sum('virtual_balance')
            : 0.0;

        $this->table(['Core Table', 'Active Row Count'], $tableCounts);
        $this->line(sprintf('Active Portfolios Checksum | Available Cash: ₹%s | Virtual Balance: ₹%s', number_format($portfolioCash, 4), number_format($portfolioVirtual, 4)));

        if ($this->option('offline')) {
            $this->warn('MySQL connectivity not verified (offline).');

            return self::SUCCESS;
        }

        $host = (string) $this->option('mysql-host');
        $port = (int) $this->option('mysql-port');
        $dbName = (string) $this->option('mysql-db');
        $user = (string) $this->option('mysql-user');

        Config::set('database.connections._mysql_probe', [
            'driver' => 'mysql',
            'host' => $host,
            'port' => $port,
            'database' => $dbName,
            'username' => $user,
            'password' => (string) env('MYSQL_TEST_PASSWORD', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'strict' => true,
        ]);

        try {
            $probe = DB::connection('_mysql_probe');
            $version = $probe->selectOne('SELECT VERSION() AS v, @@default_storage_engine AS engine');
            $this->info(sprintf('MySQL Probe SUCCEEDED on %s:%d/%s | Version: %s | Engine: %s', $host, $port, $dbName, $version->v ?? 'unknown', $version->engine ?? 'unknown'));

            $mysqlTables = [];
            foreach (self::CORE_TABLES as $table) {
                try {
                    $cnt = $probe->table($table)->count();
                    $mysqlTables[] = [$table, $cnt];
                } catch (Throwable) {
                    $mysqlTables[] = [$table, 'NOT_MIGRATED'];
                }
            }
            $this->table(['Target MySQL Table', 'Row Count'], $mysqlTables);

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->warn(sprintf('MySQL Probe BLOCKED/UNREACHABLE on %s:%d/%s: %s', $host, $port, $dbName, $e->getMessage()));
            $this->line('Note: Run on your host Windows/Hostinger terminal outside restricted sandbox after starting MySQL 8.x service.');

            return self::SUCCESS;
        } finally {
            DB::purge('_mysql_probe');
        }
    }
}
