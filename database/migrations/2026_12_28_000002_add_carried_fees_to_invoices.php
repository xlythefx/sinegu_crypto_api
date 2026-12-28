<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A fee too small to bill moves to the next month (the user, 2026-12-28;
 * InvoiceService::withMinimum).
 *
 * carried_in  — small fees from earlier months waiting when this one was made.
 * carried_out — what this month passes on to the next, its own fee included.
 * NULL = nothing, on both. Every older row is NULL: it was billed in full.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->decimal('carried_in', 20, 8)->nullable()->after('fee_unrealized')
                ->comment('Small fees from earlier months waiting to be billed; NULL = none');
            $table->decimal('carried_out', 20, 8)->nullable()->after('carried_in')
                ->comment('Too small to bill: moved to the next month; NULL = nothing moved');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['carried_in', 'carried_out']);
        });
    }
};
