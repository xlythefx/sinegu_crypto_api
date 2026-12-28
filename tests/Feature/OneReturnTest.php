<?php

namespace Tests\Feature;

use App\Models\UserCredential;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * ONE return % everywhere (2026-12-01). The master's November read +4.7% on
 * Performance Analytics, another figure on Monthly earnings and +1.344% in the
 * Telegram recap: each screen divided by something different. Every % is now
 * ReturnCalculator's — each trade's P&L over the balance it was sized on,
 * added per UTC day, days added over a period — and this test reads the same
 * person and month off every screen and requires one number.
 *
 * The scenario carries everything that used to split them: a trade with an
 * entry balance, one without, a withdrawal mid-month, and an idle account on
 * a second exchange. Expected figures are worked by hand below.
 */
class OneReturnTest extends EngineTestCase
{
    private function headersFor(string $uniId): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.UserCredential::find($uniId)->createToken('spa')->plainTextToken];
    }

    private function close(string $exchange, int $accountId, string $at, float $pnl, ?float $entryBalance, ?string $strategy = null): void
    {
        static $order = 700000;
        $account = DB::table("{$exchange}_accounts")->find($accountId);
        DB::table("{$exchange}_pastpositions")->insert([
            'api_key' => $account->api_key, 'uni_id' => $account->uni_id, 'symbol' => 'LTCUSDT',
            'position_side' => 'LONG', 'position_amt' => 10, 'exit_price' => 52, 'realized_pnl' => $pnl,
            'exchange_fee' => 0, 'fee_source' => 'actual', 'side' => 'SELL', 'order_id' => ++$order,
            'closed_at' => $at, 'entry_balance' => $entryBalance, 'is_sandbox' => 0, 'created_at' => now(),
            'strategy' => $strategy,
        ]);
    }

    private function withdraw(string $exchange, int $accountId, string $at, float $amount): void
    {
        $account = DB::table("{$exchange}_accounts")->find($accountId);
        DB::table("{$exchange}_transactions")->insert([
            'uni_id' => $account->uni_id, 'api_key' => $account->api_key, 'type' => 'WITHDRAWAL',
            'amount' => $amount, 'currency' => 'USDT', 'created_at' => $at,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Binance, 10,000 in:
     *   3 Nov  +100 sized on 10,000                    = +1.00%
     *  10 Nov  5,000 withdrawn
     *  12 Nov  +50, no entry balance, on the 5,100 the day started with = +0.98%
     * One account's money (Binance alone): 1.00 + 0.98 = 1.98%.
     *
     * Both accounts (an idle 1,000 on MEXC counts as money that earned 0%):
     *   3 Nov  1.00% × 10,000 / 11,000 = 0.909 → 0.91
     *  12 Nov  0.98% × 5,100 / 6,100  = 0.820 → 0.82
     * = 1.73%.
     *
     * @return array{admin: string, user: string, binance: int}
     */
    private function scenario(string $type = 'user'): array
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        Cache::flush();
        $admin = $this->makeUser(['type' => 'admin']);
        $user = $this->makeUser(['type' => $type, 'name' => 'Cara Sample']);
        $since = ['created_at' => '2026-10-01 00:00:00'];
        $binance = $this->makeAccount($user, ['initial_deposit' => 10000, 'balance' => 5150] + $since);
        $this->makeAccount($user, ['initial_deposit' => 1000, 'balance' => 1000] + $since, 'mexc');

        $this->close('binance', $binance, '2026-11-03 10:00:00', 100, 10000);
        $this->withdraw('binance', $binance, '2026-11-10 09:00:00', 5000);
        $this->close('binance', $binance, '2026-11-12 10:00:00', 50, null);

        return ['admin' => $admin, 'user' => $user, 'binance' => $binance];
    }

    private static function sumDays(array $days, string $key = 'pct'): float
    {
        return round(array_sum(array_column($days, $key)), 2);
    }

    public function test_one_customer_reads_the_same_on_every_screen(): void
    {
        ['admin' => $admin, 'user' => $user] = $this->scenario();
        $mine = $this->headersFor($user);

        // ---- Binance alone: 1.98% ---------------------------------------
        $calendar = $this->getJson('/api/dashboard/daily-pnl?exchange=binance', $mine)->assertOk()->json('days');
        $this->assertEquals(['2026-11-03' => 1.0, '2026-11-12' => 0.98], array_map(fn ($d) => $d['pct'], $calendar));
        $this->assertEquals(1.98, self::sumDays($calendar));
        // The trade carries its own %, too.
        $this->assertEquals(1.0, $calendar['2026-11-03']['trades'][0]['pct']);

        $analytics = $this->getJson('/api/analytics?exchange=binance', $mine)->assertOk()->json('analytics');
        $this->assertEquals(1.98, self::sumDays($analytics['daily_returns']));

        $this->app['auth']->forgetGuards();
        $adminView = $this->getJson("/api/admin/users/{$user}/analytics?exchange=binance", $this->headersFor($admin))
            ->assertOk()->json('analytics');
        $this->assertEquals(1.98, self::sumDays($adminView['daily_returns']));

        // The user page's scoreboard (2026-12-28): its total, and its
        // strategies added up (every close here is untagged, so one row).
        $board = $this->getJson("/api/admin/users/{$user}/scoreboard?exchange=binance", $this->headersFor($admin))
            ->assertOk()->json('scoreboard');
        $this->assertEquals(1.98, $board['totals']['return_pct_net']);
        $this->assertEquals(1.98, round(array_sum(array_column($board['strategies'], 'return_pct_net')), 2));

        $earnings = $this->getJson('/api/admin/insights/monthly-earnings?exchange=binance', $this->headersFor($admin))
            ->assertOk()->json('rows');
        $this->assertEquals(1.98, collect($earnings)->firstWhere('name', 'Cara Sample')['months']['2026-11']['pct']);

        $vs = $this->getJson('/api/admin/insights/vs-master?exchange=binance', $this->headersFor($admin))
            ->assertOk()->json('customers');
        $this->assertEquals(1.98, collect($vs)->firstWhere('name', 'Cara Sample')['pct']);

        // ---- Both exchanges: 1.73% ----------------------------------------
        $calendarAll = $this->getJson('/api/dashboard/daily-pnl', $this->headersFor($user))->assertOk()->json('days');
        $this->assertEquals(['2026-11-03' => 0.91, '2026-11-12' => 0.82], array_map(fn ($d) => $d['pct'], $calendarAll));

        $analyticsAll = $this->getJson('/api/analytics', $this->headersFor($user))->assertOk()->json('analytics');
        $this->assertEquals(1.73, self::sumDays($analyticsAll['daily_returns']));

        $boardAll = $this->getJson("/api/admin/users/{$user}/scoreboard", $this->headersFor($admin))
            ->assertOk()->json('scoreboard');
        $this->assertEquals(1.73, $boardAll['totals']['return_pct_net']);
        $this->assertEquals(1.73, round(array_sum(array_column($boardAll['strategies'], 'return_pct_net')), 2));

        $earningsAll = $this->getJson('/api/admin/insights/monthly-earnings', $this->headersFor($admin))
            ->assertOk()->json('rows');
        $this->assertEquals(1.73, collect($earningsAll)->firstWhere('name', 'Cara Sample')['months']['2026-11']['pct']);

        $profit = $this->getJson('/api/admin/insights/customers', $this->headersFor($admin))->assertOk()->json('profit');
        $this->assertEquals(1.73, collect($profit['this_month']['customers'])->firstWhere('name', 'Cara Sample')['pct']);

        $vsAll = $this->getJson('/api/admin/insights/vs-master', $this->headersFor($admin))
            ->assertOk()->json('customers');
        $this->assertEquals(1.73, collect($vsAll)->firstWhere('name', 'Cara Sample')['pct']);
    }

    /**
     * A demo account beside real money is left out of "All" (2026-12-05).
     * The master's All pooled his ~$99,762 Bybit DEMO account with his real
     * Binance one: Current Capital read ~$109k, and every day's % was weighted
     * by the play money (+0.21% for a +1.60% November). Binance 10,000, +100
     * on 3 Nov sized on 10,000 = +1.00%, whatever the demo account holds; the
     * demo account still shows when its own venue is picked.
     */
    public function test_a_demo_account_beside_real_money_is_left_out_of_all(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        Cache::flush();
        $admin = $this->makeUser(['type' => 'admin']);
        $user = $this->makeUser(['type' => 'master', 'name' => 'Dee Sample']);
        $since = ['created_at' => '2026-10-01 00:00:00'];
        $binance = $this->makeAccount($user, ['initial_deposit' => 10000, 'balance' => 10100] + $since);
        $this->makeAccount($user, ['initial_deposit' => 99762.72, 'balance' => 99762.72, 'demo' => 1] + $since, 'bybit');
        $this->close('binance', $binance, '2026-11-03 10:00:00', 100, 10000);

        $analytics = $this->getJson('/api/analytics', $this->headersFor($user))->assertOk()->json('analytics');
        $this->assertEquals(10100, $analytics['current_capital']);
        $this->assertEquals(1.0, self::sumDays($analytics['daily_returns']));
        $this->assertEquals(10000, $analytics['initial_deposit']);

        $calendar = $this->getJson('/api/dashboard/daily-pnl', $this->headersFor($user))->assertOk()->json('days');
        $this->assertEquals(1.0, $calendar['2026-11-03']['pct']);

        $adminView = $this->getJson("/api/admin/users/{$user}/analytics", $this->headersFor($admin))
            ->assertOk()->json('analytics');
        $this->assertEquals(1.0, self::sumDays($adminView['daily_returns']));

        $earnings = $this->getJson('/api/admin/insights/monthly-earnings', $this->headersFor($admin))
            ->assertOk()->json('rows');
        $this->assertEquals(1.0, collect($earnings)->firstWhere('name', 'Dee Sample')['months']['2026-11']['pct']);

        // On its own venue the demo account is what there is to show.
        $bybit = $this->getJson('/api/analytics?exchange=bybit', $this->headersFor($user))->assertOk()->json('analytics');
        $this->assertEquals(99762.72, $bybit['current_capital']);
    }

    /**
     * The master: its calendar, Monthly earnings and the PUBLIC track record
     * (home page + Telegram recaps) — the three that disagreed on November.
     */
    public function test_the_master_reads_the_same_in_public(): void
    {
        ['admin' => $admin] = $this->scenario('master');

        $calendar = $this->getJson('/api/admin/daily-pnl', $this->headersFor($admin))->assertOk()->json('days');
        $this->assertEquals(1.73, self::sumDays($calendar));

        $earnings = $this->getJson('/api/admin/insights/monthly-earnings', $this->headersFor($admin))
            ->assertOk()->json('rows');
        $this->assertEquals(1.73, collect($earnings)->firstWhere('role', 'master')['months']['2026-11']['pct']);

        $public = $this->getJson('/api/public/track-record')->assertOk()->json();
        $this->assertSame('UTC', $public['timezone']);
        $this->assertEquals([0.91, 0.82], array_column($public['series'], 'pct'));
        $this->assertEquals(1.73, $public['stats']['total_pnl_pct']);

        // The Binance slice the Telegram recap posts: Binance's money alone.
        $slice = $this->getJson('/api/public/track-record/binance')->assertOk()->json();
        $this->assertEquals(1.98, $slice['stats']['total_pnl_pct']);
        $binanceEarnings = $this->getJson('/api/admin/insights/monthly-earnings?exchange=binance', $this->headersFor($admin))
            ->assertOk()->json('rows');
        $this->assertEquals(1.98, collect($binanceEarnings)->firstWhere('role', 'master')['months']['2026-11']['pct']);

        // Strategies → Sizing: one coin on one exchange, its closes' shares added.
        $sizing = $this->getJson('/api/admin/strategy-sizing?exchange=binance&ticker=LTCUSDT&scope=master', $this->headersFor($admin))
            ->assertOk()->json('trades');
        $this->assertEquals(1.98, round(array_sum(array_column($sizing, 'share')), 2));
    }

    /**
     * Max drawdown is measured on the same curve on every screen: the days'
     * % added. +2%, −3%, +1% on one account: the sum reads 2, −1, 0, so the
     * deepest fall is 3 points from the high of 2.
     */
    public function test_max_drawdown_reads_the_same_on_every_screen(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        $user = $this->makeUser(['name' => 'Dee Sample']);
        $acc = $this->makeAccount($user, ['initial_deposit' => 1000, 'balance' => 1000, 'created_at' => '2026-10-01 00:00:00']);
        $this->close('binance', $acc, '2026-11-03 10:00:00', 20, 1000);     // +2%
        $this->close('binance', $acc, '2026-11-04 10:00:00', -30.6, 1020);  // −3%
        $this->close('binance', $acc, '2026-11-05 10:00:00', 9.894, 989.4); // +1%

        $dashboard = $this->getJson('/api/dashboard/summary', $this->headersFor($user))->assertOk()->json('summary.metrics');
        $this->assertEquals(-3.0, $dashboard['max_drawdown_net']);

        $analytics = $this->getJson('/api/analytics', $this->headersFor($user))->assertOk()->json('analytics');
        $this->assertEquals(3.0, $analytics['risk_net']['max_drawdown_pct']);

        $asset = $this->getJson('/api/dashboard/asset-performance', $this->headersFor($user))->assertOk()->json('assets.0');
        $this->assertEquals(3.0, $asset['net']['max_drawdown_pct']);
        $this->assertEquals(0.0, $asset['net']['return_pct']);   // 2 − 3 + 1
    }

    /**
     * Per-strategy figures (2026-12-22, the admin's Strategies sub-page) read
     * the same % as the page with that strategy's chip picked, and add up to
     * the page's Total Return. Binance, 10,000:
     *   3 Nov  VWMA +100 sized on 10,000 = +1.00%
     *   3 Nov  ANN   +50 sized on 10,000 = +0.50%   (day: 1.50%)
     *   5 Nov  ANN   −30 sized on 10,150 = −0.2956% → −0.30
     * VWMA 1.00%, ANN 0.50 − 0.30 = 0.20%, the page 1.50 − 0.30 = 1.20%.
     */
    public function test_each_strategy_reads_the_same_as_its_chip(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        Cache::flush();
        $admin = $this->makeUser(['type' => 'admin']);
        $user = $this->makeUser(['name' => 'Eve Sample']);
        $acc = $this->makeAccount($user, ['initial_deposit' => 10000, 'balance' => 10120, 'created_at' => '2026-10-01 00:00:00']);
        $this->close('binance', $acc, '2026-11-03 10:00:00', 100, 10000, 'VWMA');
        $this->close('binance', $acc, '2026-11-03 11:00:00', 50, 10000, 'ANN');
        $this->close('binance', $acc, '2026-11-05 10:00:00', -30, 10150, 'ANN');
        $headers = $this->headersFor($admin);

        $page = $this->getJson("/api/admin/users/{$user}/analytics", $headers)->assertOk()->json('analytics');
        $this->assertEquals(1.20, self::sumDays($page['daily_returns']));
        $rows = collect($page['by_strategy'])->keyBy('strategy');
        $this->assertSame(['VWMA', 'ANN'], $rows->keys()->all()); // best after fees first
        $this->assertEquals(1.00, $rows['VWMA']['return_pct_net']);
        $this->assertEquals(0.20, $rows['ANN']['return_pct_net']);
        $this->assertEquals(1.20, round($rows->sum('return_pct_net'), 2));
        $this->assertEquals(round($page['total_realized_net'], 2), round($rows->sum('realized_pnl_net'), 2));
        $this->assertSame(2, $rows['ANN']['trades']);
        $this->assertEquals(50.0, $rows['ANN']['win_rate_net']);
        $this->assertEquals(1.67, $rows['ANN']['profit_factor_net']);
        $this->assertEquals(0.30, $rows['ANN']['max_drawdown_pct_net']); // 0.50 → 0.20
        $this->assertCount(2, $rows['ANN']['days']);

        // The page with ANN's chip picked reads the same 0.20%.
        $chip = $this->getJson("/api/admin/users/{$user}/analytics?strategies[]=ANN&strategy_mode=include", $headers)
            ->assertOk()->json('analytics');
        $this->assertEquals(0.20, self::sumDays($chip['daily_pct_filtered']));
        $this->assertSame(['ANN'], array_column($chip['by_strategy'], 'strategy'));

        // A date range narrows the strategy's days too.
        $one = $this->getJson("/api/admin/users/{$user}/analytics?from=2026-11-05&to=2026-11-05", $headers)
            ->assertOk()->json('analytics.by_strategy');
        $this->assertSame(['ANN'], array_column($one, 'strategy'));
        $this->assertEquals(-0.30, $one[0]['return_pct_net']);
    }
}
