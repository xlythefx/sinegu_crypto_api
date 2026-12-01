<?php

namespace Tests\Feature;

use App\Services\Positions\EntryBalanceBackfill;
use App\Services\UserStatsService;
use Illuminate\Support\Facades\DB;

/**
 * A trade's % is its P&L over the balance it was sized on (2026-11-30, Dima:
 * "the balance when the trade opened, not the beginning or end of the day").
 *
 *  - the entry tag keeps a size-weighted average over a stack's entries, and
 *    a first entry starts it over (a stale tag never mixes in);
 *  - the close stores it and a later poller sync never erases it;
 *  - a day's % adds each trade's P&L over its own balance; several accounts
 *    count by the money each held that day (ReturnCalculator);
 *  - the backfill takes it from the Signal Log.
 */
class EntryBalanceTest extends EngineTestCase
{
    private function apiKey(string $owner, array $account = []): string
    {
        return DB::table('binance_accounts')->where('id', $this->makeAccount($owner, $account))->value('api_key');
    }

    private function tagEntry(string $apiKey, float $balance, float $qty, bool $first = false): void
    {
        $this->postJson('/api/engine/binance/open-strategies', [
            'api_key' => $apiKey, 'symbol' => 'RENDERUSDT', 'position_side' => 'LONG',
            'strategy' => 'VWMA-Reversion', 'entry_balance' => $balance, 'entry_qty' => $qty, 'entry_first' => $first,
        ], $this->engineHeaders())->assertOk();
    }

    public function test_the_tag_averages_a_stacks_entries_by_size_and_a_first_entry_starts_over(): void
    {
        $apiKey = $this->apiKey($this->makeUser());

        $this->tagEntry($apiKey, 1000, 60, true);
        $this->tagEntry($apiKey, 1030, 60);
        $this->tagEntry($apiKey, 1060, 120);
        $tag = DB::table('open_strategies')->where('api_key', $apiKey)->first();
        $this->assertEqualsWithDelta(1037.5, (float) $tag->entry_balance, 0.0001); // (1000·60 + 1030·60 + 1060·120) / 240
        $this->assertEqualsWithDelta(240, (float) $tag->entry_qty, 0.0001);

        // A position closed outside the bot left that tag behind: the next
        // FIRST entry must not average with it.
        $this->tagEntry($apiKey, 500, 30, true);
        $tag = DB::table('open_strategies')->where('api_key', $apiKey)->first();
        $this->assertEqualsWithDelta(500, (float) $tag->entry_balance, 0.0001);
        $this->assertEqualsWithDelta(30, (float) $tag->entry_qty, 0.0001);

        $read = $this->getJson("/api/engine/binance/open-strategies?api_key={$apiKey}&symbol=RENDERUSDT", $this->engineHeaders())
            ->assertOk()->json('open_strategies.0');
        $this->assertEqualsWithDelta(500, (float) $read['entry_balance'], 0.0001);
    }

    public function test_the_close_keeps_its_entry_balance_through_a_later_poller_sync(): void
    {
        $apiKey = $this->apiKey($this->makeUser());
        $row = [
            'api_key' => $apiKey, 'symbol' => 'RENDERUSDT', 'position_side' => 'LONG', 'position_amt' => 180,
            'exit_price' => 1.3, 'realized_pnl' => 12, 'side' => 'SELL', 'order_id' => 77,
            'closed_at' => '2026-11-29 06:00:00', 'strategy' => 'VWMA-Reversion',
        ];

        // The poller writes first (no balance), the bot's close fills it…
        $this->postJson('/api/engine/binance/past-positions/sync', ['rows' => [$row]], $this->engineHeaders())->assertOk();
        $this->postJson('/api/engine/binance/past-positions/sync', ['rows' => [$row + ['entry_balance' => 9066.65]]], $this->engineHeaders())->assertOk();
        // …and a later poller pass never erases it.
        $this->postJson('/api/engine/binance/past-positions/sync', ['rows' => [$row]], $this->engineHeaders())->assertOk();

        $this->assertEqualsWithDelta(9066.65, (float) DB::table('binance_pastpositions')->where('order_id', 77)->value('entry_balance'), 0.0001);
    }

    private static function trade(string $apiKey, string $closedAt, float $net, ?float $entryBalance, string $exchange = 'binance'): object
    {
        return (object) [
            'api_key' => $apiKey, 'exchange' => $exchange, 'closed_at' => $closedAt, 'position_amt' => 10,
            'exit_price' => 1, 'realized_pnl' => $net, 'exchange_fee' => 0.0, 'entry_balance' => $entryBalance,
        ];
    }

    public function test_a_days_percent_uses_each_trades_own_balance_when_one_account_is_in_view(): void
    {
        // Day start 17,000; a trade sized on 17,000 made +170, then $8,000 was
        // withdrawn while a second trade (sized on 17,000 too) was still open
        // and it made +85 on the next day, which starts on ~9,170.
        $accounts = collect([(object) ['api_key' => 'K1', 'initial_deposit' => 17000, 'balance' => 9255, 'exchange' => 'binance']]);
        $trades = UserStatsService::withFeeBasis(collect([
            self::trade('K1', '2026-11-20 06:00:00', 170, 17000),
            self::trade('K1', '2026-11-21 06:00:00', 85, 17000),
        ]));
        $flows = collect([(object) ['api_key' => 'K1', 'exchange' => 'binance', 'type' => 'WITHDRAWAL', 'amount' => 8000, 'created_at' => '2026-11-20 12:00:00']]);

        $days = UserStatsService::dailyReturns($trades, $flows, $accounts);
        $this->assertSame(1.0, $days['2026-11-20']['pct']);
        // 85 over the 17,000 it was sized on, not over the 9,170 the day started with.
        $this->assertSame(0.5, $days['2026-11-21']['pct']);
        $this->assertSame(9170.0, $days['2026-11-21']['start_balance']);

        // Without an entry balance it is exactly the old day-start figure.
        $old = UserStatsService::dailyReturns(UserStatsService::withFeeBasis(collect([
            self::trade('K1', '2026-11-20 06:00:00', 170, null),
            self::trade('K1', '2026-11-21 06:00:00', 85, null),
        ])), $flows, $accounts);
        $this->assertSame(round(85 / 9170 * 100, 2), $old['2026-11-21']['pct']);
    }

    public function test_pooled_accounts_count_by_the_money_each_held(): void
    {
        $accounts = collect([
            (object) ['api_key' => 'K1', 'initial_deposit' => 9000, 'balance' => 9000, 'exchange' => 'binance'],
            (object) ['api_key' => 'K2', 'initial_deposit' => 1000, 'balance' => 1000, 'exchange' => 'mexc'],
        ]);
        $trades = UserStatsService::withFeeBasis(collect([
            self::trade('K2', '2026-11-20 06:00:00', 10, 1000, 'mexc'), // 1% of K2, 0.1% of the pool
        ]));

        $days = UserStatsService::dailyReturns($trades, collect(), $accounts);
        $this->assertSame(0.1, $days['2026-11-20']['pct']);
    }

    public function test_the_backfill_takes_the_balance_from_the_signal_logs_entries(): void
    {
        $owner = $this->makeUser();
        $apiKey = $this->apiKey($owner);
        $entry = fn (string $ts, float $balance, float $qty) => DB::table('trade_logs')->insert([
            'exchange' => 'binance', 'action' => 'BUY', 'ticker' => 'RENDERUSDT', 'success' => true,
            'category' => 'signal', 'target_count' => 1, 'filled' => 1, 'ts' => $ts,
            'details' => json_encode([['uni_id' => $owner, 'status' => 'filled', 'quantity' => $qty,
                'sizing' => ['balance' => $balance, 'quantity' => $qty]]]),
        ]);
        $close = fn (int $orderId, string $at, ?float $known = null) => DB::table('binance_pastpositions')->insert([
            'uni_id' => $owner, 'api_key' => $apiKey, 'symbol' => 'RENDERUSDT', 'position_side' => 'LONG',
            'position_amt' => 120, 'realized_pnl' => 5, 'side' => 'SELL', 'order_id' => $orderId,
            'closed_at' => $at, 'entry_balance' => $known, 'created_at' => now(),
        ]);

        $entry('2026-11-28 07:45:00', 2000, 60);
        $entry('2026-11-28 08:00:00', 2010, 60);
        $close(1, '2026-11-29 06:00:00');
        $entry('2026-11-29 09:45:00', 1990, 30);
        $close(2, '2026-11-29 12:00:00');
        $close(3, '2026-11-29 18:00:00');          // no logged entry since the previous close
        $close(4, '2026-11-30 06:00:00', 1234.5);  // the engine wrote it: never touched

        $dry = app(EntryBalanceBackfill::class)->run('binance', true);
        $this->assertSame(2, $dry['filled']);
        $this->assertNull(DB::table('binance_pastpositions')->where('order_id', 1)->value('entry_balance'));

        $r = app(EntryBalanceBackfill::class)->run('binance', false);
        $this->assertSame([2, 1], [$r['filled'], $r['unmatched']]);
        $balance = fn (int $id) => DB::table('binance_pastpositions')->where('order_id', $id)->value('entry_balance');
        $this->assertEqualsWithDelta(2005, (float) $balance(1), 0.0001);
        $this->assertEqualsWithDelta(1990, (float) $balance(2), 0.0001);
        $this->assertNull($balance(3));
        $this->assertEqualsWithDelta(1234.5, (float) $balance(4), 0.0001);
    }
}
