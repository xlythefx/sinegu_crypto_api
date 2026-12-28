<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two facts an invoice has to remember (2026-12-28).
 *
 * open_profit_set_aside — the open profit left out of the high-water-mark test
 *   because it is not billed (InvoiceService::applyHighWaterMark). Stored so
 *   the invoice can explain "value 1,300, less 200 still open = 1,100
 *   compared" from its own row. NULL = not left out: an older invoice, or a
 *   person whose own rate bills open profit.
 *
 * paused_account — whether the billing pause is what switched this account off
 *   (OverdueEnforcer). Clearing the debt without paying it switches the
 *   account back on only then, never an account an admin had switched off.
 *   NULL = marked overdue before this column existed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->decimal('open_profit_set_aside', 20, 8)->nullable()->after('performance_equity')
                ->comment('Open profit left out of the high-water-mark test (not billed); NULL = not left out');
            $table->boolean('paused_account')->nullable()->after('status')
                ->comment('The billing pause switched the account off for this invoice; NULL = not recorded');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['open_profit_set_aside', 'paused_account']);
        });
    }
};
