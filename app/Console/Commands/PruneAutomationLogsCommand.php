<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PruneAutomationLogsCommand extends Command
{
    protected $signature = 'trading:prune-automation-logs
        {--days= : Retention period in days (defaults to trading.automation.log_retention_days)}
        {--dry-run : Report how many rows would be pruned without deleting any records}';

    protected $description = 'Prune aged operational logs beyond configured retention period while preserving financial trades, orders, and strategy learning records.';

    public function handle(): int
    {
        $daysOption = $this->option('days');
        $days = max(1, (int) ($daysOption !== null ? $daysOption : config('trading.automation.log_retention_days', 30)));
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = Carbon::now()->subDays($days);

        // Operational tables only; financial ledgers (paper_orders, paper_trades, trade_decision_logs) and candles are never pruned.
        $targets = [
            'automation_logs' => 'created_at',
            'market_data_quality_logs' => 'created_at',
            'telegram_webhook_updates' => 'created_at',
            'telegram_notification_logs' => 'created_at',
            'market_intelligence_snapshots' => 'created_at',
        ];

        $total = 0;
        $summaryParts = [];

        foreach ($targets as $table => $column) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $query = DB::table($table)->where($column, '<', $cutoff);
            $count = $dryRun ? $query->count() : $query->delete();
            $total += $count;
            $summaryParts[] = sprintf('%s=%d', $table, $count);
        }

        $actionVerb = $dryRun ? 'Dry-run identified' : 'Pruned';
        $this->info(sprintf(
            '%s %d operational log record(s) older than %d day(s) [%s].',
            $actionVerb,
            $total,
            $days,
            implode(', ', $summaryParts)
        ));

        return self::SUCCESS;
    }
}
