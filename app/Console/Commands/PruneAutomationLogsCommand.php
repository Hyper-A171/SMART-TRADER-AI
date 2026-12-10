<?php

namespace App\Console\Commands;

use App\Models\AutomationLog;
use Carbon\Carbon;
use Illuminate\Console\Command;

class PruneAutomationLogsCommand extends Command
{
    protected $signature = 'trading:prune-automation-logs {--days= : Retention period in days (defaults to trading.automation.log_retention_days)}';

    protected $description = 'Prune aged structured automation logs beyond configured retention period.';

    public function handle(): int
    {
        $daysOption = $this->option('days');
        $days = max(1, (int) ($daysOption !== null ? $daysOption : config('trading.automation.log_retention_days', 30)));
        $cutoff = Carbon::now()->subDays($days);

        $deleted = AutomationLog::query()
            ->where('created_at', '<', $cutoff)
            ->delete();

        $this->info(sprintf('Pruned %d automation log record(s) older than %d day(s).', $deleted, $days));

        return self::SUCCESS;
    }
}
