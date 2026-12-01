<?php

namespace Tests\Feature;

use App\Models\UserCredential;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/admin/insights/monthly-earnings — Admin → Monthly earnings
 * (2026-11-30): every owner's P&L and % per calendar month. Since
 * 2026-12-01 the % is the month's P&L over the account's AVERAGE balance
 * that month, so it always points the same way as the dollars. Real money
 * only, full admins only. Every expected figure below is worked by hand.
 */
class AdminMonthlyEarningsTest extends EngineTestCase
{
    private function headersFor(string $uniId): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.UserCredential::find($uniId)->createToken('spa')->plainTextToken];
    }

    private function close(int $accountId, string $closedAt, float $pnl, float $fee = 0.0, string $exchange = 'binance'): void
    {
        static $order = 900000;
        $account = DB::table("{$exchange}_accounts")->find($accountId);
        DB::table("{$exchange}_pastpositions")->insert([
            'api_key' => $account->api_key, 'uni_id' => $account->uni_id, 'symbol' => 'LTCUSDT',
            'position_side' => 'LONG', 'position_amt' => 10, 'exit_price' => 52, 'realized_pnl' => $pnl,
            'exchange_fee' => $fee, 'fee_source' => 'actual', 'side' => 'SELL', 'order_id' => ++$order,
            'closed_at' => $closedAt, 'is_sandbox' => 0, 'created_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_every_owner_by_month_on_the_average_balance(): void
    {
        Carbon::setTestNow('2026-11-11 12:00:00');
        $admin = $this->makeUser(['type' => 'admin']);

        // Master, 10,000 in: +100 on 3 Oct, +202 (fee 2) on 3 Nov.
        $master = $this->makeUser(['type' => 'master', 'name' => 'House']);
        $m = $this->makeAccount($master, ['initial_deposit' => 10000, 'balance' => 10302]);
        $this->close($m, '2026-10-03 10:00:00', 100);
        $this->close($m, '2026-11-03 10:00:00', 202, 2);

        // Alice, 1,000 in: +30 on 3 Nov.
        $alice = $this->makeUser(['name' => 'Alice Sample']);
        $a = $this->makeAccount($alice, ['initial_deposit' => 1000, 'balance' => 1030]);
        $this->close($a, '2026-11-03 10:05:00', 30);

        // Bob only ever traded a demo account: not on the page.
        $bob = $this->makeUser(['name' => 'Bob Sample']);
        $b = $this->makeAccount($bob, ['initial_deposit' => 1000, 'balance' => 1000, 'demo' => 1]);
        $this->close($b, '2026-11-03 10:05:00', 50);

        $r = $this->getJson('/api/admin/insights/monthly-earnings', $this->headersFor($admin))->assertOk()->json();

        $this->assertSame(['2026-10', '2026-11'], $r['months']);
        $this->assertSame(['House', 'Alice Sample'], array_column($r['rows'], 'name'));
        $this->assertSame(['master', 'customer'], array_column($r['rows'], 'role'));

        [$house, $alice] = $r['rows'];
        // October = 3–31 Oct: 10,000 on the 3rd, 10,100 for 28 days →
        // 292,800 / 29 = 10,096.55; 100 / 10,096.55 = 0.99%.
        $this->assertEquals(10096.55, $house['months']['2026-10']['avg_balance']);
        $this->assertEquals(0.99, $house['months']['2026-10']['pct']);
        // November = 1–11 Nov (today): 10,100 for 3 days, 10,302 for 8 →
        // 112,716 / 11 = 10,246.91; 202 / it = 1.97%, 204 / it = 1.99%.
        $this->assertEquals(202.0, $house['months']['2026-11']['pnl']);
        $this->assertEquals(204.0, $house['months']['2026-11']['pnl_gross']);
        $this->assertEquals(2.0, $house['months']['2026-11']['fees']);
        $this->assertEquals(10246.91, $house['months']['2026-11']['avg_balance']);
        $this->assertEquals(1.97, $house['months']['2026-11']['pct']);
        $this->assertEquals(1.99, $house['months']['2026-11']['pct_gross']);
        // Since the start: 405,516 over 40 days = 10,137.90; 302 / it = 2.98%.
        $this->assertEquals(['pnl' => 302.0, 'avg_balance' => 10137.9, 'pct' => 2.98, 'trades' => 2],
            collect($house['total'])->only(['pnl', 'avg_balance', 'pct', 'trades'])->all());
        $this->assertArrayNotHasKey('2026-10', $alice['months']);
        // 1,000 on 3 Nov, 1,030 for 8 days → 9,240 / 9 = 1,026.67; 30 / it = 2.92%.
        $this->assertEquals(1026.67, $alice['months']['2026-11']['avg_balance']);
        $this->assertEquals(2.92, $alice['months']['2026-11']['pct']);

        // The customers' dollars per month; no pooled %.
        $this->assertEquals(30.0, $r['customers_total']['months']['2026-11']['pnl']);
        $this->assertArrayNotHasKey('pct', $r['customers_total']['months']['2026-11']);

        // A venue with nothing on it: no rows.
        $mexc = $this->getJson('/api/admin/insights/monthly-earnings?exchange=mexc', $this->headersFor($admin))->assertOk()->json();
        $this->assertSame([], $mexc['rows']);
        $this->getJson('/api/admin/insights/monthly-earnings?exchange=kraken', $this->headersFor($admin))->assertStatus(400);
    }

    public function test_the_percent_follows_the_dollars_when_money_moves(): void
    {
        Carbon::setTestNow('2026-11-11 12:00:00');
        $admin = $this->makeUser(['type' => 'admin']);

        // Carol: +50 on 1,000, then 9,000 deposited, then −100 on 10,050.
        // Day by day that is +5.00% then −1.00%, "+4%" for a month that lost
        // $50 — the reading Dima flagged. On the average balance it is
        // negative like the dollars: 1,000 + 10,050 + 10,050 + 28 × 9,950
        // = 299,700 / 31 = 9,667.74; −50 / it = −0.52%.
        $carol = $this->makeUser(['name' => 'Carol Sample']);
        $c = $this->makeAccount($carol, ['initial_deposit' => 1000, 'balance' => 9950]);
        $this->close($c, '2026-10-01 10:00:00', 50);
        DB::table('binance_transactions')->insert([
            'uni_id' => $carol, 'api_key' => DB::table('binance_accounts')->find($c)->api_key,
            'type' => 'DEPOSIT', 'amount' => 9000, 'currency' => 'USDT', 'created_at' => '2026-10-02 08:00:00',
        ]);
        $this->close($c, '2026-10-03 10:00:00', -100);

        // Dave: +10 on 1,000, then everything (1,010) withdrawn the next day.
        // The empty days are left out, so they cannot shrink the average:
        // (1,000 + 1,010) / 2 = 1,005; 10 / 1,005 = 1.00%.
        $dave = $this->makeUser(['name' => 'Dave Sample']);
        $d = $this->makeAccount($dave, ['initial_deposit' => 1000, 'balance' => 0]);
        $this->close($d, '2026-10-01 10:00:00', 10);
        DB::table('binance_transactions')->insert([
            'uni_id' => $dave, 'api_key' => DB::table('binance_accounts')->find($d)->api_key,
            'type' => 'WITHDRAWAL', 'amount' => 1010, 'currency' => 'USDT', 'created_at' => '2026-10-02 08:00:00',
        ]);

        $r = $this->getJson('/api/admin/insights/monthly-earnings', $this->headersFor($admin))->assertOk()->json();
        $rows = collect($r['rows'])->keyBy('name');

        $oct = $rows['Carol Sample']['months']['2026-10'];
        $this->assertEquals(-50.0, $oct['pnl']);
        $this->assertEquals(9667.74, $oct['avg_balance']);
        $this->assertEquals(-0.52, $oct['pct']);
        // Since the start adds 11 November days at 9,950: 409,150 / 42.
        $this->assertEquals(9741.67, $rows['Carol Sample']['total']['avg_balance']);
        $this->assertEquals(-0.51, $rows['Carol Sample']['total']['pct']);

        $this->assertEquals(1005.0, $rows['Dave Sample']['months']['2026-10']['avg_balance']);
        $this->assertEquals(1.0, $rows['Dave Sample']['months']['2026-10']['pct']);
    }

    public function test_only_full_admins_read_it(): void
    {
        $collaborator = $this->makeUser(['type' => 'collaborator']);
        $this->getJson('/api/admin/insights/monthly-earnings', $this->headersFor($collaborator))->assertForbidden();
        $customer = $this->makeUser();
        $this->getJson('/api/admin/insights/monthly-earnings', $this->headersFor($customer))->assertForbidden();
    }
}
