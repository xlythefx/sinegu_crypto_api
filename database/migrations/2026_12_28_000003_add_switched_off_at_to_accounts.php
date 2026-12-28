<?php

use App\Services\Exchanges\ExchangeSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When an admin switched this account off by hand; NULL = nobody did.
 * `enabled = 0` alone cannot say so: a billing pause and a suspension write it
 * too, and those must not follow a customer who connects again.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (ExchangeSchema::supported() as $exchange) {
            Schema::table(ExchangeSchema::for($exchange)->accountsTable, function (Blueprint $table) {
                $table->timestamp('switched_off_at')->nullable()->after('enabled')
                    ->comment('Switched off by hand by the team; NULL = not by hand');
            });
        }
    }

    public function down(): void
    {
        foreach (ExchangeSchema::supported() as $exchange) {
            Schema::table(ExchangeSchema::for($exchange)->accountsTable, function (Blueprint $table) {
                $table->dropColumn('switched_off_at');
            });
        }
    }
};
