<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Services\Billing\InvoiceMonthReturn;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off (2026-12-19): give invoices made before `period_return_pct` existed
 * the month's return, computed the one way every page computes it
 * (InvoiceMonthReturn). Run once after deploying the column.
 *
 * Safe to repeat: it only ever fills an EMPTY value, so an invoice a customer
 * may already have printed with a figure is never rewritten. Scenario-runner
 * rows (`SBXINV-`) are left alone. Nothing about the fee is touched.
 */
class InvoicesBackfillMonthReturn extends Command
{
    protected $signature = 'invoices:backfill-month-return
        {--dry-run : Write nothing; show what would be filled}';

    protected $description = 'Fill each older invoice\'s month return (its days\' % added) where it is not recorded yet';

    public function handle(InvoiceMonthReturn $monthReturn): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $filled = 0;
        $unmeasured = 0;

        $invoices = Invoice::query()
            ->whereNull('period_return_pct')
            ->whereNotNull('account_id')
            ->where(fn ($q) => $q->whereNull('api_key')->orWhere('api_key', 'not like', 'SBXINV-%'))
            ->orderBy('id')
            ->get(['id', 'exchange', 'account_id', 'month_year']);

        foreach ($invoices as $invoice) {
            $pct = $monthReturn->for((int) $invoice->account_id, (string) $invoice->exchange, (string) $invoice->month_year);
            if ($pct === null) {
                $unmeasured++;

                continue;
            }

            $filled++;
            $this->line(sprintf('  #%d %s %s → %+.2f%%', $invoice->id, $invoice->exchange, $invoice->month_year, $pct));
            if (! $dryRun) {
                // Quietly: this is not an edit of the invoice. `updated_at` is
                // the fallback "paid on" date of rows settled before paid_at
                // existed, and MySQL would stamp it on ANY update of the row
                // (ON UPDATE CURRENT_TIMESTAMP) — so it is set to itself.
                Invoice::whereKey($invoice->id)->whereNull('period_return_pct')
                    ->toBase()->update(['period_return_pct' => $pct, 'updated_at' => DB::raw('updated_at')]);
            }
        }

        $verb = $dryRun ? 'would fill' : 'filled';
        $this->info("{$invoices->count()} invoices without a month return: {$verb} {$filled}, {$unmeasured} could not be measured.");

        return self::SUCCESS;
    }
}
