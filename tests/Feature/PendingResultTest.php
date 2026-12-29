<?php

namespace Tests\Feature;

use App\Models\UserCredential;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A close is on record before its result is: the exchange reports the P&L a
 * few minutes later (`realized_pnl` NULL until then). It IS a closed trade,
 * but it has neither won nor lost, so no screen may work a win rate out over
 * it (2026-12-29: it read as a trade that did not win until the figure came).
 *
 * One customer: two wins, one loss, and one close still waiting. Every win
 * rate below is 2 of 3, never 2 of 4.
 */
class PendingResultTest extends EngineTestCase
{
    private const WIN_RATE = 200 / 3;

    private string $customer;

    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-11 12:00:00');

        $this->admin = $this->makeUser(['type' => 'admin']);
        $this->customer = $this->makeUser(['name' => 'Alice Sample']);
        $master = $this->makeUser(['type' => 'master']);
        foreach ([$this->customer, $master] as $owner) {
            $id = $this->makeAccount($owner, ['balance' => 1000, 'initial_deposit' => 1000, 'created_at' => '2026-10-01 00:00:00']);
            foreach ([30, -10, 20, null] as $i => $pnl) {
                $this->closeTrade($id, $pnl, '2026-11-0'.($i + 3).' 10:00:00');
            }
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function closeTrade(int $accountId, ?float $pnl, string $closedAt, array $overrides = []): void
    {
        $account = DB::table('binance_accounts')->find($accountId);
        static $order = 900000;
        DB::table('binance_pastpositions')->insert(array_merge([
            'api_key' => $account->api_key, 'uni_id' => $account->uni_id, 'symbol' => 'LTCUSDT',
            'position_side' => 'LONG', 'position_amt' => 10, 'entry_price' => 50, 'exit_price' => $pnl === null ? null : 52,
            'realized_pnl' => $pnl, 'exchange_fee' => $pnl === null ? null : 0, 'side' => 'SELL', 'order_id' => ++$order,
            'closed_at' => $closedAt, 'strategy' => 'ABCD-v1', 'is_sandbox' => 0, 'created_at' => now(),
        ], $overrides));
    }

    private function as(string $uniId): array
    {
        return ['Authorization' => 'Bearer '.UserCredential::find($uniId)->createToken('spa')->plainTextToken];
    }

    public function test_performance_analytics(): void
    {
        $a = $this->getJson('/api/analytics', $this->as($this->customer))->assertOk()->json('analytics');

        foreach (['quality', 'quality_net'] as $basis) {
            $q = $a[$basis];
            $this->assertEqualsWithDelta(self::WIN_RATE, $q['win_rate'], 0.01, $basis);
            // It still counts as a trade, on a line of its own: not a $0 close.
            $this->assertSame([4, 2, 1, 0, 1], [$q['trades'], $q['wins'], $q['losses'], $q['even'], $q['pending']], $basis);
            $this->assertEqualsWithDelta(40 / 3, $q['expectancy'], 0.01, $basis);
        }
        $this->assertSame(4, $a['monthly'][0]['trades']);
        $this->assertEqualsWithDelta(self::WIN_RATE, $a['monthly'][0]['win_rate'], 0.01);
    }

    public function test_analytics_with_only_a_waiting_close_has_no_lowest_or_highest_trade(): void
    {
        $id = $this->makeAccount($owner = $this->makeUser(), ['balance' => 1000, 'initial_deposit' => 1000]);
        $this->closeTrade($id, null, '2026-11-05 10:00:00');

        $q = $this->getJson('/api/analytics', $this->as($owner))->assertOk()->json('analytics.quality_net');

        $this->assertSame([1, 1], [$q['trades'], $q['pending']]);
        $this->assertEquals([0, 0, 0, 0], [$q['win_rate'], $q['expectancy'], $q['largest_win'], $q['largest_loss']]);
    }

    public function test_asset_performance(): void
    {
        $row = $this->getJson('/api/dashboard/asset-performance', $this->as($this->customer))->assertOk()->json('assets.0');

        $this->assertSame(4, $row['total_trades']);
        $this->assertEqualsWithDelta(self::WIN_RATE, $row['winrate'], 0.05);
        $this->assertEqualsWithDelta(self::WIN_RATE, $row['net']['winrate'], 0.05);
    }

    public function test_customers_vs_master_and_the_strategy_comparison(): void
    {
        $res = $this->getJson('/api/admin/insights/vs-master', $this->as($this->admin))->assertOk()->json();
        foreach ([$res['master'], $res['customers'][0]] as $row) {
            $this->assertSame(4, $row['trades']);
            $this->assertEqualsWithDelta(self::WIN_RATE, $row['win_rate'], 0.05);
        }

        $compare = $this->getJson('/api/admin/insights/strategies', $this->as($this->admin))->assertOk()->json('compare.ABCD-v1');
        $this->assertEqualsWithDelta(self::WIN_RATE, $compare['master']['win_rate'], 0.05);
        $this->assertEqualsWithDelta(self::WIN_RATE, $compare['customers'][0]['win_rate'], 0.05);
    }

    public function test_one_user_in_admin(): void
    {
        $m = $this->getJson("/api/admin/users/{$this->customer}/summary", $this->as($this->admin))->assertOk()->json('summary.metrics');
        $this->assertSame(4, $m['total_trades']);
        $this->assertEqualsWithDelta(self::WIN_RATE, $m['win_rate'], 0.05);
    }

    /** Both admin lists send $0 for it, so each row says it is waiting. */
    public function test_the_admin_trade_lists_mark_it(): void
    {
        foreach (["/api/admin/users/{$this->customer}/positions", '/api/admin/positions'] as $url) {
            $waiting = collect($this->getJson($url, $this->as($this->admin))->assertOk()->json('trades'))
                ->mapWithKeys(fn ($t) => [substr($t['closed_at'], 0, 10) => $t['result_pending']]);
            $this->assertTrue($waiting['2026-11-06'], $url);
            $this->assertFalse($waiting['2026-11-05'], $url);
        }
    }

    /** One word for "no strategy" on every page: the dashboard said "Manual". */
    public function test_the_dashboard_calls_a_trade_with_no_strategy_untagged(): void
    {
        $id = $this->makeAccount($owner = $this->makeUser(), ['balance' => 1000, 'initial_deposit' => 1000]);
        $this->closeTrade($id, 5, '2026-11-05 10:00:00', ['strategy' => null]);
        $this->closeTrade($id, 6, '2026-11-06 10:00:00', ['strategy' => ' ']);

        $rows = $this->getJson('/api/dashboard/summary', $this->as($owner))->assertOk()->json('summary.by_strategy');

        $this->assertSame([['Untagged', 2]], array_map(fn ($r) => [$r['id'], $r['trades']], $rows));
    }
}
