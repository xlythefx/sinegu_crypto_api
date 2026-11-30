<?php

namespace Tests\Feature;

use App\Models\UserCredential;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/admin/insights/monthly-earnings — Admin → Monthly earnings
 * (2026-11-30): every owner's P&L and % per calendar month. The % is the
 * P&L calendar's figure added up, real money only, full admins only.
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

    public function test_every_owner_by_month_with_the_calendars_percent(): void
    {
        Carbon::setTestNow('2026-11-11 12:00:00');
        $admin = $this->makeUser(['type' => 'admin']);

        // Master: +100 on 10,000 in October (1%), +202 on 10,100 in November (2%), fee 2.
        $master = $this->makeUser(['type' => 'master', 'name' => 'House']);
        $m = $this->makeAccount($master, ['initial_deposit' => 10000, 'balance' => 10302]);
        $this->close($m, '2026-10-03 10:00:00', 100);
        $this->close($m, '2026-11-03 10:00:00', 202, 2);

        // Alice: +30 on 1,000 in November (3%).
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
        $this->assertEquals(1.0, $house['months']['2026-10']['pct']);
        $this->assertEquals(202.0, $house['months']['2026-11']['pnl']);
        $this->assertEquals(204.0, $house['months']['2026-11']['pnl_gross']);
        $this->assertEquals(2.0, $house['months']['2026-11']['fees']);
        $this->assertEquals(2.0, $house['months']['2026-11']['pct']);
        $this->assertEquals(['pnl' => 302.0, 'pct' => 3.0, 'trades' => 2],
            collect($house['total'])->only(['pnl', 'pct', 'trades'])->all());
        $this->assertArrayNotHasKey('2026-10', $alice['months']);
        $this->assertEquals(3.0, $alice['months']['2026-11']['pct']);

        // The customers' dollars per month; no pooled %.
        $this->assertEquals(30.0, $r['customers_total']['months']['2026-11']['pnl']);
        $this->assertArrayNotHasKey('pct', $r['customers_total']['months']['2026-11']);

        // A venue with nothing on it: no rows.
        $mexc = $this->getJson('/api/admin/insights/monthly-earnings?exchange=mexc', $this->headersFor($admin))->assertOk()->json();
        $this->assertSame([], $mexc['rows']);
        $this->getJson('/api/admin/insights/monthly-earnings?exchange=kraken', $this->headersFor($admin))->assertStatus(400);
    }

    public function test_only_full_admins_read_it(): void
    {
        $collaborator = $this->makeUser(['type' => 'collaborator']);
        $this->getJson('/api/admin/insights/monthly-earnings', $this->headersFor($collaborator))->assertForbidden();
        $customer = $this->makeUser();
        $this->getJson('/api/admin/insights/monthly-earnings', $this->headersFor($customer))->assertForbidden();
    }
}
