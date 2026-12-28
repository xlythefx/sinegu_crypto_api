<?php

namespace Tests\Feature;

use App\Models\UserCredential;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * The dashboard's floating coin filter (2026-12-15): `?coins=` narrows every
 * trade figure on the trader dashboard (P&L, ratios, %, curve, by-asset,
 * breakdown, calendar) to the coins picked, while the money stays the whole
 * account's — balance, HWM and invoices cannot be split per coin, and the
 * days' % still measure each trade on the balance the account held.
 *
 * One Binance account (1,000): ETH +40 and LTC −10 on 1 June, LTC +20 on
 * 3 June; ETH and LTC open with +1 / +3 unrealized.
 */
class DashboardCoinFilterTest extends EngineTestCase
{
    private string $uniId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->uniId = $this->makeUser();
        $this->makeAccount($this->uniId, [
            'api_key' => 'coin-key', 'balance' => 1050, 'unrealized_pnl' => 4, 'initial_deposit' => 1000,
        ]);

        $this->close('ETHUSDT', 40, '2026-06-01 10:00:00');
        $this->close('LTCUSDT', -10, '2026-06-01 12:00:00');
        $this->close('LTCUSDT', 20, '2026-06-03 10:00:00');
        $this->open('ETHUSDT', 1);
        $this->open('LTCUSDT', 3);

        Sanctum::actingAs(UserCredential::query()->find($this->uniId));
    }

    private function close(string $symbol, float $pnl, string $closedAt): void
    {
        DB::table('binance_pastpositions')->insert([
            'uni_id' => $this->uniId,
            'api_key' => 'coin-key',
            'symbol' => $symbol,
            'position_side' => 'LONG',
            'position_amt' => 1,
            'entry_price' => 100,
            'exit_price' => 110,
            'realized_pnl' => $pnl,
            'side' => 'SELL',
            'strategy' => 'ABCD-v1',
            'closed_at' => $closedAt,
        ]);
    }

    private function open(string $symbol, float $unrealized): void
    {
        DB::table('binance_positions')->insert([
            'uni_id' => $this->uniId,
            'api_key' => 'coin-key',
            'symbol' => $symbol,
            'position_side' => 'LONG',
            'position_amt' => 1,
            'entry_price' => 100,
            'mark_price' => 101,
            'unrealized_profit' => $unrealized,
            'notional' => 101,
            'update_time' => 1,
        ]);
    }

    private function summary(string $query = ''): array
    {
        return $this->getJson('/api/dashboard/summary'.$query)->assertOk()->json('summary');
    }

    public function test_no_coin_picked_is_the_whole_account_and_lists_every_coin(): void
    {
        $s = $this->summary();

        $this->assertSame([], $s['coins']);
        $this->assertEquals(50, $s['realized_pnl']);
        $this->assertEquals(4, $s['unrealized_pnl']);  // the account's own figure
        $this->assertSame(3, $s['metrics']['trades']);
        $this->assertSame(['LTCUSDT', 'ETHUSDT'], array_column($s['coin_list'], 'key')); // most traded first
        $this->assertSame([2, 1], array_column($s['coin_list'], 'trades'));
        $this->assertEquals([10, 40], array_column($s['coin_list'], 'pnl'));
    }

    public function test_a_coin_narrows_every_trade_figure_and_keeps_the_money_whole(): void
    {
        $s = $this->summary('?coins=LTCUSDT');

        $this->assertSame(['LTCUSDT'], $s['coins']);
        $this->assertEquals(10, $s['realized_pnl']);       // −10 + 20
        $this->assertEquals(3, $s['unrealized_pnl']);      // LTC's open position only
        $this->assertEquals(13, $s['total_pnl']);
        $this->assertSame(2, $s['metrics']['trades']);
        $this->assertEquals(50, $s['metrics']['win_rate']);
        $this->assertSame(['LTCUSDT'], array_column($s['by_asset'], 'id'));
        // The money is the account's: equity, and the HWM without the 4 of open profit.
        $this->assertEquals(1054, $s['equity']);
        $this->assertEquals(1050, $s['hwm']);
        // The coin list is never narrowed by the pick.
        $this->assertSame(['LTCUSDT', 'ETHUSDT'], array_column($s['coin_list'], 'key'));

        // The curve is LTC's P&L to date from $0, not a split balance.
        $this->assertSame(['2026-05-31', '2026-06-01', '2026-06-03'], array_column($s['equity_curve'], 'date'));
        $this->assertEquals([0, -10, 10], array_column($s['equity_curve'], 'equity'));

        // The %: each LTC trade on the balance the day started with, walked
        // over EVERY trade (ETH's +40 included) — 1 June −10 / 1,000 = −1.00;
        // 3 June +20 / 1,029.78 (1,000 + 40 − 10 less two 0.11 estimated
        // fees) = +1.94.
        $this->assertEquals(0.94, $s['returns']['all']['pct']);
        $this->assertEquals(-1.0, $s['metrics']['max_drawdown_net']);
    }

    public function test_a_coin_is_matched_across_spellings_and_several_can_be_picked(): void
    {
        $this->assertSame(['LTCUSDT'], $this->summary('?coins=ltc_usdt')['coins']);

        $both = $this->summary('?coins[]=LTCUSDT&coins[]=ETHUSDT');
        $this->assertSame(['LTCUSDT', 'ETHUSDT'], $both['coins']);
        $this->assertEquals(50, $both['realized_pnl']);
        $this->assertEquals(4, $both['unrealized_pnl']);

        $none = $this->summary('?coins=DOGEUSDT');
        $this->assertEquals(0, $none['realized_pnl']);
        $this->assertSame(0, $none['metrics']['trades']);
        $this->assertCount(1, $none['equity_curve']);
    }

    public function test_the_calendar_follows_the_coin_and_keeps_the_days_percent(): void
    {
        $all = $this->getJson('/api/dashboard/daily-pnl')->assertOk()->json('days');
        $this->assertEquals(30, $all['2026-06-01']['total']);

        $res = $this->getJson('/api/dashboard/daily-pnl?coins=LTCUSDT')->assertOk();
        $this->assertSame(['LTCUSDT'], $res->json('coins'));
        $days = $res->json('days');
        $this->assertSame(['2026-06-03', '2026-06-01'], array_keys($days));
        $this->assertEquals(-10, $days['2026-06-01']['total']);
        $this->assertEquals(-1.0, $days['2026-06-01']['pct']);
        $this->assertCount(1, $days['2026-06-01']['trades']);
        $this->assertEquals(1.94, $days['2026-06-03']['pct']);

        $eth = $this->getJson('/api/dashboard/daily-pnl?coins=ETHUSDT')->assertOk()->json('days');
        $this->assertSame(['2026-06-01'], array_keys($eth));
    }
}
