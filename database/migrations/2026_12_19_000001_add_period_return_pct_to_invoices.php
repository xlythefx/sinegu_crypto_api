<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The month's return on an invoice, computed the ONE way every page computes
 * a return (2026-12-19 audit).
 *
 * Invoices showed a "Performance Gain": the month's profit divided by the
 * high-water mark (or the first deposit). That is a second return method —
 * exactly what "One return % everywhere" (2026-12-01) removed from every
 * other screen — so an invoice's percent never matched the same month on
 * Performance Analytics.
 *
 * period_return_pct = the account's UTC days of that month added
 * (ReturnCalculator::period, after exchange fees), written when the invoice
 * is generated. STORED, not computed on read: the printable invoice is a
 * record that restates its row and never recomputes, and a later correction
 * to a trade must not silently change a document a customer has filed.
 * NULL = not recorded (invoices made before this column, until the one-off
 * `invoices:backfill-month-return` fills them) — never a 0% that reads as a
 * flat month.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->decimal('period_return_pct', 10, 2)->nullable()->after('performance_equity')
                ->comment("The month's return: its UTC days' % added, after fees (ReturnCalculator)");
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('period_return_pct');
        });
    }
};
