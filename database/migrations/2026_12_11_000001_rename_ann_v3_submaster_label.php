<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The sub-master's ANN Strategy V3 trades are shown as "ANN Strategy V3 (QL)"
 * (owner, evening of 2026-12-11). The engine started naming them that morning
 * as "ANN Strategy V3 - QuantLab (Submaster)" (hooks.SUBMASTER_ANN_V3_STRATEGY);
 * this renames what it stored under that name in between, so the Strategies
 * page shows one ANN card, not two:
 * - the sub-master's closed trades, on every venue;
 * - the tags of its positions still open (an exit reads the label back — the
 *   engine also maps the old name to the new one, so either order is safe);
 * - its Signal Log rows (feed = submaster);
 * - a pause switch saved under the old name, if any (the engine compares it
 *   with the strategy's name, any case).
 *
 * Only the label moves. down() puts the morning's name back.
 */
return new class extends Migration
{
    private const OLD = 'ANN Strategy V3 - QuantLab (Submaster)';

    /** = trading-flask hooks.SUBMASTER_ANN_V3_STRATEGY */
    private const NEW = 'ANN Strategy V3 (QL)';

    private const VENUES = ['binance', 'mexc', 'bybit'];

    public function up(): void
    {
        $this->rename(self::OLD, self::NEW);
    }

    public function down(): void
    {
        $this->rename(self::NEW, self::OLD);
    }

    private function rename(string $from, string $to): void
    {
        $owners = DB::table('user_credentials')->where('type', 'submaster')->pluck('uni_id')->all();
        if ($owners !== []) {
            foreach (self::VENUES as $venue) {
                $accounts = "{$venue}_accounts";
                $closed = "{$venue}_pastpositions";
                if (! Schema::hasTable($accounts) || ! Schema::hasTable($closed)) {
                    continue;
                }
                $keys = DB::table($accounts)->whereIn('uni_id', $owners)->pluck('api_key')->all();
                if ($keys === []) {
                    continue;
                }
                DB::table($closed)->whereIn('api_key', $keys)->where('strategy', $from)->update(['strategy' => $to]);
                DB::table('open_strategies')->where('exchange', $venue)->whereIn('api_key', $keys)
                    ->where('strategy', $from)->update(['strategy' => $to]);
            }
        }

        DB::table('trade_logs')->where('feed', 'submaster')->where('strategy', $from)->update(['strategy' => $to]);

        // The switch is one row per name; never create a second for the new one.
        if (Schema::hasTable('strategies')
            && ! DB::table('strategies')->whereRaw('LOWER(strategy_key) = ?', [mb_strtolower($to)])->exists()) {
            DB::table('strategies')->whereRaw('LOWER(strategy_key) = ?', [mb_strtolower($from)])
                ->update(['strategy_key' => $to]);
        }
    }
};
