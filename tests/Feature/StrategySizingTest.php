<?php

namespace Tests\Feature;

use App\Models\AssetChange;
use App\Models\TradeLog;
use App\Models\UserCredential;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/admin/strategy-sizing — Admin → Strategies → Sizing (2026-12-11):
 * a coin's size changes (Signal Log before the change history, the history
 * after it), the periods between them, and every close with its share of
 * the return and the size it was opened at.
 */
class StrategySizingTest extends EngineTestCase
{
    private function headersFor(string $uniId): array
    {
        return ['Authorization' => 'Bearer '.UserCredential::find($uniId)->createToken('spa')->plainTextToken];
    }

    private function closeTrade(int $accountId, array $overrides = []): void
    {
        $account = DB::table('binance_accounts')->find($accountId);
        static $order = 900000;

        DB::table('binance_pastpositions')->insert(array_merge([
            'api_key' => $account->api_key,
            'uni_id' => $account->uni_id,
            'symbol' => 'RENDERUSDT',
            'position_side' => 'SHORT',
            'position_amt' => 100,
            'entry_price' => 2,
            'exit_price' => 1.9,
            'realized_pnl' => 10,
            'exchange_fee' => 0,
            'fee_source' => 'actual',
            'side' => 'BUY',
            'order_id' => ++$order,
            'strategy' => 'VWMA-Reversion',
            'is_sandbox' => 0,
            'created_at' => now(),
        ], $overrides));
    }

    /** One SELL entry signal; `fills` = [uni_id, base, streak size or null]. */
    private function entry(string $at, array $fills, string $action = 'SELL'): void
    {
        TradeLog::create([
            'exchange' => 'binance', 'action' => $action, 'ticker' => 'RENDERUSDT', 'success' => true,
            'strategy' => 'VWMA-Reversion', 'category' => 'signal', 'target_count' => count($fills),
            'filled' => count($fills), 'skipped' => 0, 'failed' => 0, 'ts' => $at,
            'details' => array_map(fn ($f) => [
                'uni_id' => $f[0],
                'status' => 'filled',
                'sizing' => array_filter([
                    'base_size' => $f[1],
                    'max_size' => $f[1] * 3,
                    'max_increments' => 3,
                    'streak_size' => $f[2] ?? null,
                ], fn ($v) => $v !== null),
            ], $fills),
        ]);
    }

    private function change(string $event, string $at, array $changes, ?string $by, string $ticker = 'RENDERUSDT'): void
    {
        AssetChange::create([
            'ticker' => $ticker, 'broker' => 'Binance', 'event' => $event,
            'actor_name' => $by, 'changes' => $changes, 'created_at' => $at,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{admin: string, master: string, alice: string} */
    private function scenario(): array
    {
        Carbon::setTestNow('2026-12-11 12:00:00');
        $admin = $this->makeUser(['type' => 'admin']);
        $master = $this->makeUser(['type' => 'master']);
        $alice = $this->makeUser(['name' => 'Alice Sample']);
        $since = ['created_at' => '2026-10-01 00:00:00'];
        $m = $this->makeAccount($master, ['initial_deposit' => 10000, 'balance' => 10000] + $since);
        $a = $this->makeAccount($alice, ['initial_deposit' => 1000, 'balance' => 1000] + $since);

        DB::table('assets')->insert([
            'ticker' => 'RENDERUSDT', 'type' => 'Cryptocurrency', 'broker' => 'Binance', 'side' => 'ALL',
            'base_size' => 90, 'max_increments' => 270, 'enabled' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Before the change history: sizes from the Signal Log only.
        // 4 Oct at 60 — master +100 on 10,000 (1%), Alice +20 on 1,000 (2%).
        $this->entry('2026-10-04 09:00:00', [[$master, 60], [$alice, 60]]);
        $this->closeTrade($m, ['realized_pnl' => 100, 'closed_at' => '2026-10-04 12:00:00']);
        $this->closeTrade($a, ['realized_pnl' => 20, 'closed_at' => '2026-10-04 12:01:00']);
        // 12 Oct: doubled to 120, two entries; −200 on 13 Oct on 10,100.
        $this->entry('2026-10-12 07:45:00', [[$master, 120]]);
        $this->entry('2026-10-12 08:00:00', [[$master, 120]]);
        $this->closeTrade($m, ['realized_pnl' => -200, 'closed_at' => '2026-10-13 07:30:00']);
        // 20 Oct: back to 60; +50 on 9,900.
        $this->entry('2026-10-20 09:00:00', [[$master, 60]]);
        $this->closeTrade($m, ['realized_pnl' => 50, 'closed_at' => '2026-10-21 10:00:00']);
        // Another coin: in the money walk, never in RENDER's figures.
        $this->closeTrade($m, ['symbol' => 'LTCUSDT', 'realized_pnl' => 999, 'closed_at' => '2026-10-22 10:00:00']);

        // The change history begins (another coin's row is its first).
        $this->change(AssetChange::UPDATED, '2026-10-25 03:47:00', ['base_size' => ['from' => 2.5, 'to' => 1.8]], 'Dima Sample', 'LTCUSDT');
        $this->change(AssetChange::UPDATED, '2026-11-01 10:00:00',
            ['base_size' => ['from' => 60, 'to' => 75], 'max_increments' => ['from' => 180, 'to' => 225]], 'Dima Sample');
        // A loss step: the entry used 50 while the base was 75. +30 on 10,949.
        $this->entry('2026-11-02 09:00:00', [[$master, 75, 50]]);
        $this->closeTrade($m, ['realized_pnl' => 30, 'closed_at' => '2026-11-02 15:00:00']);
        // Saved while a position was open; live at the close.
        $this->change(AssetChange::WAITING, '2026-11-09 10:00:00', ['base_size' => ['from' => 75, 'to' => 90]], 'Christian Sample');
        $this->change(AssetChange::APPLIED, '2026-11-10 08:00:00',
            ['base_size' => ['from' => 75, 'to' => 90], 'max_increments' => ['from' => 225, 'to' => 270]], null);
        // An edit that is not a size: no line.
        $this->change(AssetChange::UPDATED, '2026-11-12 08:00:00', ['leverage' => ['from' => null, 'to' => 10]], 'Dima Sample');

        return compact('admin', 'master', 'alice');
    }

    public function test_master_scope_lists_every_size_change_period_and_trade(): void
    {
        ['admin' => $admin, 'master' => $master] = $this->scenario();

        $res = $this->getJson('/api/admin/strategy-sizing?exchange=binance&ticker=RENDERUSDT&scope=master', $this->headersFor($admin))
            ->assertOk()->json();

        $this->assertSame('2026-10-25 03:47:00', $res['history_since']);
        $this->assertEquals(['base_size' => 90, 'max_size' => 270], array_intersect_key($res['asset'], ['base_size' => 1, 'max_size' => 1]));

        // Two from the Signal Log (dated by the first entry at the new size),
        // two from the history; the leverage edit is not a size change.
        $changes = $res['changes'];
        $this->assertSame(
            ['2026-10-12 07:45:00', '2026-10-20 09:00:00', '2026-11-01 10:00:00', '2026-11-10 08:00:00'],
            array_column($changes, 'at'),
        );
        $this->assertEquals([[60, 120], [120, 60], [60, 75], [75, 90]], array_map(fn ($c) => [$c['base_from'], $c['base_to']], $changes));
        $this->assertSame(['signal_log', 'signal_log', 'history', 'history'], array_column($changes, 'source'));
        $this->assertSame('2026-10-04 09:00:00', $changes[0]['after']);
        $this->assertSame('Dima Sample', $changes[2]['by']);
        $this->assertEquals([180, 225], [$changes[2]['max_from'], $changes[2]['max_to']]);
        // An applied change names whoever saved it.
        $this->assertSame('Christian Sample', $changes[3]['by']);
        $this->assertTrue($changes[3]['applied_after_close']);

        $this->assertEquals([60, 120, 60, 75, 90], array_column($res['periods'], 'base_size'));
        $this->assertSame('2026-10-04 09:00:00', $res['periods'][0]['from']);
        $this->assertSame('2026-10-12 07:45:00', $res['periods'][0]['to']);
        $this->assertNull($res['periods'][4]['to']);

        // The master's RENDER closes only — the LTC close stays out.
        $trades = $res['trades'];
        $this->assertCount(4, $trades);
        $this->assertSame([$master], array_values(array_unique(array_column($trades, 'uni_id'))));
        $this->assertEquals([60, 120, 60, 75], array_column($trades, 'base_size'));
        $this->assertEquals([60, 120, 60, 50], array_column($trades, 'size_used'));
        $this->assertSame(['entries', 'entries', 'entries', 'entries'], array_column($trades, 'size_source'));
        $this->assertSame('2026-10-12 07:45:00', $trades[1]['opened_at']);
        // Each % is on the balance its day started with (the walk counts the
        // LTC +999 too): 100/10,000, −200/10,100, 50/9,900, 30/10,949.
        $this->assertEqualsWithDelta(1.0, $trades[0]['share'], 0.0001);
        $this->assertEqualsWithDelta(-1.9802, $trades[1]['share'], 0.0001);
        $this->assertEqualsWithDelta(0.5051, $trades[2]['share'], 0.0001);
        $this->assertEqualsWithDelta(0.2740, $trades[3]['share'], 0.0001);
        $this->assertSame('SHORT', $trades[0]['side']);
    }

    public function test_everyone_weights_each_account_by_its_money(): void
    {
        ['admin' => $admin, 'alice' => $alice] = $this->scenario();

        $res = $this->getJson('/api/admin/strategy-sizing?exchange=binance&ticker=RENDERUSDT&scope=all', $this->headersFor($admin))
            ->assertOk()->json();

        $day = array_values(array_filter($res['trades'], fn ($t) => str_starts_with($t['closed_at'], '2026-10-04')));
        $this->assertCount(2, $day);
        // 10,000 and 1,000 that day: 1% × 10/11 + 2% × 1/11.
        $this->assertEqualsWithDelta(0.9091, $day[0]['share'], 0.0001);
        $this->assertEqualsWithDelta(0.1818, $day[1]['share'], 0.0001);
        $this->assertSame('Alice Sample', $day[1]['owner_name']);
        $this->assertSame($alice, $day[1]['uni_id']);
        $this->assertEquals(60, $day[1]['size_used']);
    }

    public function test_lists_coins_and_is_for_full_admins_only(): void
    {
        ['admin' => $admin] = $this->scenario();
        // The sub-master: its TradingView close before QuantLab is left off
        // the coin's view, so the picker does not count it either.
        $sub = $this->makeUser(['type' => UserCredential::SUBMASTER]);
        $s = $this->makeAccount($sub, ['initial_deposit' => 2000, 'balance' => 2000, 'created_at' => '2026-11-01 00:00:00']);
        $this->closeTrade($s, ['realized_pnl' => 5, 'closed_at' => '2026-11-19 10:00:00']);
        $this->closeTrade($s, ['realized_pnl' => 5, 'closed_at' => '2026-11-25 10:00:00']);

        $coins = $this->getJson('/api/admin/strategy-sizing', $this->headersFor($admin))->assertOk()->json('coins');
        $render = collect($coins)->firstWhere('ticker', 'RENDERUSDT');
        $this->assertSame('binance', $render['exchange']);
        // Master 4 + Alice 1 + the sub-master's QuantLab close; not its 19 Nov one.
        $this->assertSame(6, $render['trades']);
        $this->assertSame(4, $render['master_trades']);
        $this->assertSame('2026-11-25 10:00:00', $render['last_closed_at']);
        $this->assertSame('2026-11-02 15:00:00', $render['master_last_closed_at']);
        $this->assertNull($render['feeds']);
        $this->assertEquals(90, $render['base_size']);
        // The picker's count is the count the coin's own view then shows.
        $all = $this->getJson('/api/admin/strategy-sizing?ticker=RENDERUSDT&scope=all', $this->headersFor($admin))->json('trades');
        $this->assertCount($render['trades'], $all);
        // A coin with trades and no asset row is still listed.
        $this->assertSame(1, collect($coins)->firstWhere('ticker', 'LTCUSDT')['trades']);

        $this->getJson('/api/admin/strategy-sizing?ticker=RENDERUSDT&scope=nobody', $this->headersFor($admin))->assertStatus(422);
        $this->getJson('/api/admin/strategy-sizing?ticker=RENDER%20USDT', $this->headersFor($admin))->assertStatus(422);
        $collaborator = $this->makeUser(['type' => 'collaborator']);
        $this->app['auth']->forgetGuards(); // the guard keeps the admin between requests
        $this->getJson('/api/admin/strategy-sizing', $this->headersFor($collaborator))->assertForbidden();
    }
}
