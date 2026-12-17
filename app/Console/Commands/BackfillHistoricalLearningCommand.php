<?php

namespace App\Console\Commands;

use App\Services\Learning\PostTradeInvestigationService;
use Illuminate\Console\Command;

/**
 * Safely backfills legacy trade investigations and permanent mode-isolated LearningMemory
 * from historical closed paper trades without altering trade ledgers or balances.
 */
class BackfillHistoricalLearningCommand extends Command
{
    protected $signature = 'trading:backfill-learning
        {--dry-run : Simulate classification and memory aggregation without database writes}
        {--limit=500 : Maximum number of trade investigations to inspect}';

    protected $description = 'Idempotently backfill historical trade decision-quality classifications and mode-isolated LearningMemory.';

    public function handle(PostTradeInvestigationService $investigationService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $limit = max(1, (int) $this->option('limit'));

        $report = $investigationService->backfillHistoricalLearning(
            dryRun: $dryRun,
            limit: $limit,
            onlyMissingOrUnknown: false,
        );

        $this->info(sprintf(
            'Historical Learning Backfill [%s] — Scanned: %d | Eligible: %d | Updated: %d | Memories Before: %d | After: %d',
            $dryRun ? 'DRY-RUN' : 'APPLIED',
            $report['scanned_investigations'],
            $report['eligible_for_backfill'],
            $report['updated_investigations'],
            $report['memories_before_count'],
            $report['memories_after_count'],
        ));

        foreach ($report['by_mode'] as $mode => $stats) {
            $this->line(sprintf(
                '  [%s] trades=%d wins=%d losses=%d unknown=%d memory_buckets=%d categories=%s',
                $mode,
                $stats['trades'],
                $stats['wins'],
                $stats['losses'],
                $stats['unknown_or_insufficient'],
                $stats['unique_memory_keys'],
                json_encode($stats['resolved_categories'])
            ));
        }

        return self::SUCCESS;
    }
}
