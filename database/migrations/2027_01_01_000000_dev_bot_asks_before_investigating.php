<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The error bot asks first (2027-01-01, Christian): a new error no longer
 * starts the PC agent by itself; the message shows the Investigate button.
 * The switch stays on Admin → Error Bot. The column's own default is left
 * alone: DevBotSetting::current() always writes the value.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('dev_bot_settings')->update(['auto_investigate' => false]);
    }

    public function down(): void
    {
        // The earlier choice is not known; turn it on from Admin → Error Bot.
    }
};
