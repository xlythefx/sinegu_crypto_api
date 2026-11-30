<?php

namespace App\Console\Commands;

use App\Services\Exchanges\ExchangeSchema;
use App\Services\Positions\EntryBalanceBackfill;
use Illuminate\Console\Command;
use Throwable;

/**
 * One-off (2026-11-30): give closes made before the engine carried it the
 * balance they were sized on, from the Signal Log. Run once after deploying;
 * `pnl:daily-returns` then rewrites the saved daily % on its next pass (or run
 * it by hand). Safe to repeat: it only ever fills an empty value.
 */
class PositionsBackfillEntryBalance extends Command
{
    protected $signature = 'positions:backfill-entry-balance
        {--dry-run : Write nothing; count what would be filled}';

    protected $description = 'Fill each closed trade\'s entry balance (what it was sized on) from the Signal Log';

    public function handle(EntryBalanceBackfill $backfill): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $failed = 0;
        foreach (ExchangeSchema::supported() as $exchange) {
            try {
                $r = $backfill->run($exchange, $dryRun);
                $verb = $dryRun ? 'would fill' : 'filled';
                $this->info("{$exchange}: {$r['closes']} closes, {$verb} {$r['filled']}, no logged entry for {$r['unmatched']}");
                foreach ($r['samples'] as $s) {
                    $this->line("  #{$s['id']} {$s['symbol']} {$s['closed_at']} → {$s['entry_balance']}");
                }
            } catch (Throwable $e) {
                $failed++;
                $this->error("{$exchange}: {$e->getMessage()}");
                report($e);
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
