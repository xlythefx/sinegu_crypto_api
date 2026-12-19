<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\UserCredential;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Figures on the trader dashboard that disagreed with each other or with
 * the truth (2026-12-19 audit, phase 2).
 *
 * "Today" is pinned to Tuesday 15 Dec 2026, 12:00 UTC.
 */
class DashboardAuditFixesTest extends EngineTestCase
{
    private string $uniId;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 12:00:00');

        $this->uniId = $this->makeUser();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function actAs(?string $uniId = null): void
    {
        Sanctum::actingAs(UserCredential::query()->find($uniId ?? $this->uniId));
    }

    private function account(array $overrides = [], string $exchange = 'binance', ?string $uniId = null): int
    {
        return $this->makeAccount($uniId ?? $this->uniId, array_merge([
            'api_key' => 'audit-key', 'balance' => 1100, 'unrealized_pnl' => 0, 'initial_deposit' => 1000,
        ], $overrides), $exchange);
    }

    private function close(?float $pnl, string $closedAt, array $overrides = [], string $table = 'binance_pastpositions'): void
    {
        DB::table($table)->insert(array_merge([
            'uni_id' => $this->uniId,
            'api_key' => 'audit-key',
            'symbol' => 'LTCUSDT',
            'position_side' => 'LONG',
            'position_amt' => 1,
            'entry_price' => 100,
            'exit_price' => 110,
            'realized_pnl' => $pnl,
            'side' => 'SELL',
            'strategy' => 'ABCD-v1',
            'closed_at' => $closedAt,
        ], $overrides));
    }

    private function summary(string $query = ''): array
    {
        return $this->getJson('/api/dashboard/summary'.$query)->assertOk()->json('summary');
    }

    // ---- 2.1 the fee building up this month ---------------------------------

    /**
     * The card summed invoices FOR the running month, which never exist until
     * the month has ended — so it read $0.00 for every customer, always.
     */
    public function test_fee_this_month_is_the_running_estimate_not_an_invoice_that_cannot_exist(): void
    {
        $this->account();
        $this->close(100, '2026-12-10 10:00:00');
        $this->actAs();

        $commissions = $this->summary()['commissions'];

        $this->assertTrue($commissions['estimate']);
        $this->assertSame('2026-12', $commissions['month']);
        // 20% of the +100 closed this month, the account being above its mark.
        $this->assertEquals(20.0, $commissions['total']);
        $this->assertEquals(20.0, $commissions['rows'][0]['amount']);
        $this->assertSame('Binance', $commissions['rows'][0]['exchange']);
    }

    public function test_an_account_that_is_never_billed_is_told_so_rather_than_shown_a_fee(): void
    {
        $master = $this->makeUser(['type' => 'master']);
        $this->account(['api_key' => 'master-key'], 'binance', $master);
        $this->actAs($master);

        $commissions = $this->summary()['commissions'];

        $this->assertFalse($commissions['estimate']);
        $this->assertEquals(0.0, $commissions['total']);
        $this->assertNotSame('', $commissions['note']);
    }

    // ---- 2.3 where the curve started ----------------------------------------

    /**
     * The curve's first point is already day one's CLOSE, so "change since
     * the start" measured from it left day one out. The opening level is sent.
     */
    public function test_the_curve_says_where_it_started(): void
    {
        $this->account(['balance' => 1070]);
        $this->close(50, '2026-12-01 10:00:00');
        $this->close(20, '2026-12-02 10:00:00');
        $this->actAs();

        $summary = $this->summary();

        $this->assertEquals(1050.0, $summary['equity_curve'][0]['equity']);
        $this->assertEquals(1070.0, $summary['equity_curve'][1]['equity']);
        $this->assertEquals(1000.0, $summary['equity_open']);

        // Coins picked: the curve is those coins' P&L from $0.
        $this->assertEquals(0.0, $this->summary('?coins=LTCUSDT')['equity_open']);
    }

    // ---- 2.4 / 2.7 the calendar day -----------------------------------------

    /**
     * A day's wins and losses were counted after fees only, so on "Before
     * fees" a trade that won on price and lost to the fee made a green cell
     * over a popup reading 0W / 1L.
     */
    public function test_a_day_counts_its_wins_and_losses_on_both_bases(): void
    {
        $this->account();
        // +0.18 on price, 2.25 in fees: −2.07 after them.
        $this->close(-2.07, '2026-12-10 10:00:00', ['exchange_fee' => 2.25]);
        $this->close(30, '2026-12-10 14:00:00', ['exchange_fee' => 1]);
        $this->actAs();

        $day = $this->getJson('/api/dashboard/daily-pnl')->assertOk()->json('days.2026-12-10');

        $this->assertSame(1, $day['wins']);
        $this->assertSame(1, $day['losses']);
        $this->assertSame(2, $day['wins_gross']);
        $this->assertSame(0, $day['losses_gross']);
    }

    /** A close the exchange has not reported a P&L for yet is unknown, not a $0.00 trade. */
    public function test_a_trade_with_no_result_yet_is_sent_as_unknown(): void
    {
        $this->account();
        $this->close(null, '2026-12-10 10:00:00', ['exit_price' => null]);
        $this->close(12, '2026-12-10 11:00:00');
        $this->actAs();

        $day = $this->getJson('/api/dashboard/daily-pnl')->assertOk()->json('days.2026-12-10');

        $pnls = array_column($day['trades'], 'realized_pnl');
        $this->assertContains(null, $pnls);
        $this->assertContains(12, array_map(fn ($v) => $v === null ? null : (int) $v, $pnls));
        // …and it is neither a win nor a loss.
        $this->assertSame(1, $day['wins']);
        $this->assertSame(0, $day['losses']);
    }

    // ---- 2.5 the high-water mark under "All" --------------------------------

    /**
     * It compared ONE account's mark with the POOLED balance: marks of 1,000
     * (Binance, now at 900) beside a MEXC account at 500 read 1,400, a peak
     * neither account is at. Each account stands at its own mark or balance.
     */
    public function test_the_high_water_mark_pools_each_accounts_own_mark(): void
    {
        $binance = $this->account(['balance' => 900]);
        $this->account(['api_key' => 'mexc-key', 'balance' => 500, 'initial_deposit' => 500], 'mexc');
        Invoice::create([
            'user_id' => $this->uniId, 'account_id' => $binance, 'exchange' => 'binance', 'api_key' => 'audit-key',
            'month_year' => '2026-11', 'total_fee' => 0, 'status' => 'paid', 'hwm_after' => 1000,
        ]);
        // A scenario-runner row under the same user must never count.
        Invoice::create([
            'user_id' => $this->uniId, 'account_id' => 999, 'exchange' => 'binance', 'api_key' => 'SBXINV-scratch',
            'month_year' => '2026-11', 'total_fee' => 0, 'status' => 'paid', 'hwm_after' => 99999,
        ]);
        $this->actAs();

        $this->assertEquals(1500.0, $this->summary()['hwm']);
        $this->assertEquals(1000.0, $this->summary('?exchange=binance')['hwm']);
        $this->assertEquals(500.0, $this->summary('?exchange=mexc')['hwm']);
    }

    // ---- 2.6 "weekly" is seven days ------------------------------------------

    /** It reached back 7 days AND counted today: eight days under a "Weekly" label. */
    public function test_weekly_is_today_and_the_six_days_before_it(): void
    {
        $this->account();
        $this->close(40, '2026-12-08 23:00:00');   // 7 days back: outside
        $this->close(10, '2026-12-09 00:30:00');   // 6 days back: inside
        $this->close(5, '2026-12-15 09:00:00');    // today
        $this->actAs();

        $summary = $this->summary();

        $this->assertEquals(15.0, $summary['pnl_breakdown_net']['weekly']);
        $this->assertEquals(15.0, $summary['pnl_breakdown']['weekly']);

        // The % beside it covers the same days: it must not include 8 Dec.
        $days = $this->getJson('/api/dashboard/daily-pnl')->json('days');
        $expected = round($days['2026-12-09']['pct'] + $days['2026-12-15']['pct'], 2);
        $this->assertEquals($expected, $summary['returns']['weekly']['pct']);
    }

    // ---- 2.12 one coin, two venues -------------------------------------------

    /** Binance spells it LTCUSDT and MEXC LTC_USDT: one coin, one line. */
    public function test_a_coin_traded_on_two_venues_is_one_asset(): void
    {
        $this->account();
        $this->account(['api_key' => 'mexc-key', 'balance' => 500, 'initial_deposit' => 500], 'mexc');
        $this->close(10, '2026-12-10 10:00:00');
        $this->close(7, '2026-12-11 10:00:00', ['api_key' => 'mexc-key', 'symbol' => 'LTC_USDT'], 'mexc_pastpositions');
        $this->actAs();

        $assets = $this->summary()['by_asset'];
        $this->assertCount(1, $assets);
        $this->assertSame('LTCUSDT', $assets[0]['id']);
        $this->assertSame(2, $assets[0]['trades']);
        $this->assertEquals(17.0, $assets[0]['total_net']);

        $perf = $this->getJson('/api/dashboard/asset-performance')->assertOk()->json('assets');
        $this->assertCount(1, $perf);
    }

    public function test_analytics_offers_one_chip_for_a_coin_on_two_venues_and_it_filters_both(): void
    {
        $this->account();
        $this->account(['api_key' => 'mexc-key', 'balance' => 500, 'initial_deposit' => 500], 'mexc');
        $this->close(10, '2026-12-10 10:00:00');
        $this->close(7, '2026-12-11 10:00:00', ['api_key' => 'mexc-key', 'symbol' => 'LTC_USDT'], 'mexc_pastpositions');
        $this->close(3, '2026-12-11 12:00:00', ['symbol' => 'ETHUSDT']);
        $this->actAs();

        $all = $this->getJson('/api/analytics')->assertOk()->json('analytics');
        $this->assertSame(['ETHUSDT', 'LTCUSDT'], $all['filters']['available_symbols']);

        // Either spelling picks the coin on both venues.
        foreach (['LTCUSDT', 'LTC_USDT'] as $spelling) {
            $picked = $this->getJson('/api/analytics?symbol_mode=include&symbols[]='.$spelling)->assertOk()->json('analytics');
            $this->assertSame(2, array_sum(array_column($picked['by_symbol'], 'trades')), $spelling);
        }
    }
}
