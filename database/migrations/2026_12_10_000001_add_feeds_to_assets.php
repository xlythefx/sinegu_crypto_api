<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which signal feeds may OPEN trades on a coin (owner, 2026-12-10: "let DEXE
 * and SANTOS be received by the submaster and turned off at everyone").
 *
 * The on/off switch is one per coin per venue, so switching a coin off for the
 * master and customers also refused the sub-master's own signals on it.
 *
 *   assets.feeds  JSON list of feeds (WebhookPaths::FEEDS): main, test,
 *                 submaster. NULL = every feed — every row today, so nothing
 *                 changes until an admin picks "Who trades it". Exits never
 *                 read it: an open position always closes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('assets', 'feeds')) {
            return;
        }
        Schema::table('assets', function (Blueprint $t) {
            $t->json('feeds')->nullable()->after('side')
                ->comment('signal feeds that may open trades; NULL = every feed');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('assets', 'feeds')) {
            Schema::table('assets', fn (Blueprint $t) => $t->dropColumn('feeds'));
        }
    }
};
