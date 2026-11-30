<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The balance a trade was sized on (2026-11-30, Dima: "add a column for the
 * balance when the trade opened, not the beginning or end of the day, so we
 * can be accurate when calculating").
 *
 * The bot sizes every entry from the account's balance at that moment and has
 * always written it to the Signal Log (`trade_logs.details[].sizing.balance`).
 * It now also rides on the entry's tag (`open_strategies`, beside the strategy
 * and the streak step) and lands on the closed trade, so a trade's % is its
 * P&L over the money that sized it — a deposit or withdrawal made while it was
 * open no longer moves it.
 *
 *   open_strategies.entry_balance   size-weighted average over the stack's
 *                                   entries so far (3 entries = 3 balances)
 *   open_strategies.entry_qty       the stack's entered quantity — the weight
 *   {x}_pastpositions.entry_balance the average the closed trade was sized on;
 *                                   NULL = not known (a close from before this,
 *                                   one made outside the bot, or a Signal Log
 *                                   row that never recorded a balance)
 */
return new class extends Migration
{
    private const CLOSED = ['binance_pastpositions', 'mexc_pastpositions', 'bybit_pastpositions'];

    public function up(): void
    {
        foreach (self::CLOSED as $table) {
            if (! Schema::hasTable($table) || Schema::hasColumn($table, 'entry_balance')) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) {
                $t->decimal('entry_balance', 20, 8)->nullable()
                    ->comment('balance the trade was sized on (avg over its entries); NULL = unknown');
            });
        }

        if (Schema::hasTable('open_strategies') && ! Schema::hasColumn('open_strategies', 'entry_balance')) {
            Schema::table('open_strategies', function (Blueprint $t) {
                $t->decimal('entry_balance', 20, 8)->nullable()->comment('size-weighted balance of the entries so far');
                $t->decimal('entry_qty', 30, 8)->nullable()->comment('quantity entered so far — the weight');
            });
        }
    }

    public function down(): void
    {
        foreach (self::CLOSED as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'entry_balance')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn('entry_balance'));
            }
        }
        if (Schema::hasTable('open_strategies') && Schema::hasColumn('open_strategies', 'entry_balance')) {
            Schema::table('open_strategies', fn (Blueprint $t) => $t->dropColumn(['entry_balance', 'entry_qty']));
        }
    }
};
