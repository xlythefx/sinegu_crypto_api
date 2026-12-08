<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The sub-master's QuantLab trades carry ONE name of their own (2026-12-07,
 * the owner: "submaster quantlab should be separate — mark as VWMA Reversion -
 * QuantLab (Submaster)").
 *
 * The 27 Nov migration named them "VWMA-Reversion - QuantLab" and counted on
 * QuantLab's alerts sending that name from then on. They never did: every
 * sub-master close from 27 Nov arrived as "VWMA-Reversion", the master's
 * TradingView name, and counted in the master's card on Admin → Strategies.
 * From today the ENGINE names every sub-master signal itself
 * (hooks.SUBMASTER_STRATEGY), whatever the alert says. This renames what came
 * before, from when QuantLab took over (SINCE):
 * - the sub-master's closed trades under either old name;
 * - the tags of its positions still open (an exit reads the label back);
 * - its Signal Log rows (feed = submaster), so the log reads one name too.
 *
 * Only the label moves: no P&L, fee, size or date. The sub-master's
 * TradingView trades before SINCE ("SubMaster-v1") are left as they are, and
 * no other account is touched.
 *
 * down() puts back the 27 Nov state: "VWMA-Reversion - QuantLab" on closed
 * trades and tags (one card of its own), "VWMA-Reversion" — what QuantLab
 * sent — on the Signal Log.
 */
return new class extends Migration
{
    /** = trading-flask hooks.SUBMASTER_STRATEGY */
    private const LABEL = 'VWMA Reversion - QuantLab (Submaster)';

    private const OLD_NAMES = ['VWMA-Reversion', 'VWMA-Reversion - QuantLab'];

    /** = AdminInsights::SUBMASTER_STRATEGIES_SINCE (between the last TradingView close and QuantLab's first signal) */
    private const SINCE = '2026-11-20 04:00:00';

    private const VENUES = ['binance', 'mexc', 'bybit'];

    public function up(): void
    {
        $this->rename(self::OLD_NAMES, self::LABEL, self::LABEL, self::SINCE);
    }

    public function down(): void
    {
        $this->rename([self::LABEL], 'VWMA-Reversion - QuantLab', 'VWMA-Reversion', null);
    }

    /**
     * @param  list<string>  $from
     */
    private function rename(array $from, string $trades, string $signals, ?string $since): void
    {
        $owners = DB::table('user_credentials')->where('type', 'submaster')->pluck('uni_id')->all();
        if ($owners === []) {
            return;
        }

        foreach (self::VENUES as $venue) {
            $accounts = "{$venue}_accounts";
            $closed = "{$venue}_pastpositions";
            if (! Schema::hasTable($accounts) || ! Schema::hasTable($closed)) {
                continue;
            }
            // Soft-deleted and demo accounts included: the engine names every
            // sub-master signal, whichever account it reached.
            $keys = DB::table($accounts)->whereIn('uni_id', $owners)->pluck('api_key')->all();
            if ($keys === []) {
                continue;
            }

            DB::table($closed)
                ->whereIn('api_key', $keys)
                ->whereIn('strategy', $from)
                ->when($since, fn ($q) => $q->where('closed_at', '>=', $since))
                ->update(['strategy' => $trades]);

            DB::table('open_strategies')
                ->where('exchange', $venue)
                ->whereIn('api_key', $keys)
                ->whereIn('strategy', $from)
                ->update(['strategy' => $trades]);
        }

        DB::table('trade_logs')
            ->where('feed', 'submaster')
            ->whereIn('strategy', $from)
            ->when($since, fn ($q) => $q->where('ts', '>=', $since))
            ->update(['strategy' => $signals]);
    }
};
