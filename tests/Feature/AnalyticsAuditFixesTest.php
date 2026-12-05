<?php

namespace Tests\Feature;

use App\Models\UserCredential;
use App\Services\Returns\ReturnCalculator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Performance Analytics audit (2026-12-05), each fix pinned on one account:
 * coin transfers are not dollars, a $0 trade is still a trade, the risk
 * ratios are measured on the same days' % as Total Return, and every coin
 * reaches the coin breakdown.
 */
class AnalyticsAuditFixesTest extends EngineTestCase
{
    private int $order = 800000;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function headersFor(string $uniId): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.UserCredential::find($uniId)->createToken('spa')->plainTextToken];
    }

    private function close(int $accountId, string $at, float $pnl, string $symbol = 'LTCUSDT'): void
    {
        $account = DB::table('binance_accounts')->find($accountId);
        DB::table('binance_pastpositions')->insert([
            'api_key' => $account->api_key, 'uni_id' => $account->uni_id, 'symbol' => $symbol,
            'position_side' => 'LONG', 'position_amt' => 1, 'exit_price' => 50, 'realized_pnl' => $pnl,
            'exchange_fee' => 0, 'fee_source' => 'actual', 'side' => 'SELL', 'order_id' => ++$this->order,
            'closed_at' => $at, 'entry_balance' => 1000, 'is_sandbox' => 0, 'created_at' => now(),
        ]);
    }

    private function transfer(int $accountId, string $at, string $type, float $amount, string $currency): void
    {
        $account = DB::table('binance_accounts')->find($accountId);
        DB::table('binance_transactions')->insert([
            'uni_id' => $account->uni_id, 'api_key' => $account->api_key, 'type' => $type,
            'amount' => $amount, 'currency' => $currency, 'created_at' => $at,
        ]);
    }

    /** @return array{0: string, 1: int} */
    private function customer(): array
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        Cache::flush();
        $user = $this->makeUser(['type' => 'user']);
        $account = $this->makeAccount($user, ['initial_deposit' => 1000, 'balance' => 1000, 'created_at' => '2026-10-01']);

        return [$user, $account];
    }

    public function test_every_transfer_total_adds_up_to_the_cent(): void
    {
        [$user, $account] = $this->customer();
        // Exchanges report more decimals than cents. Rounding each total
        // separately printed deposits − withdrawals one cent away from the net
        // flow, and the net flow one cent away from the days added up.
        $this->transfer($account, '2026-11-02 09:00:00', 'DEPOSIT', 100.004, 'USDT');
        $this->transfer($account, '2026-11-02 10:00:00', 'DEPOSIT', 100.004, 'USDT');
        $this->transfer($account, '2026-11-04 09:00:00', 'WITHDRAWAL', 50.006, 'USDT');
        $this->close($account, '2026-11-06 10:00:00', 15);

        $a = $this->getJson('/api/analytics', $this->headersFor($user))->assertOk()->json('analytics');

        $this->assertEquals(['2026-11-02' => 200.0, '2026-11-04' => -50.01], $a['daily_flows']);
        $this->assertEquals(200.0, $a['flows']['deposits']);
        $this->assertEquals(50.01, $a['flows']['withdrawals']);
        $this->assertEquals(149.99, $a['flows']['net_flow']);
        $this->assertEquals(149.99, $a['baseline']);
        $this->assertEquals(
            $a['flows']['net_flow'],
            round(array_sum($a['daily_flows']), 2),
        );
    }

    public function test_a_coin_transfer_is_not_counted_as_dollars(): void
    {
        [$user, $account] = $this->customer();
        $this->transfer($account, '2026-11-02 09:00:00', 'DEPOSIT', 500, 'USDT');
        $this->transfer($account, '2026-11-05 09:00:00', 'DEPOSIT', 0.16413397, 'BNB');
        $this->close($account, '2026-11-06 10:00:00', 15);

        $a = $this->getJson('/api/analytics', $this->headersFor($user))->assertOk()->json('analytics');

        // Only the USDT deposit moves money: no "+$0.16" bar on 5 Nov.
        $this->assertEquals(['2026-11-02' => 500.0], $a['daily_flows']);
        $this->assertEquals(500, $a['baseline']);
        $this->assertEquals(500, $a['flows']['deposits']);
        // The BNB row is still listed, as a coin amount, outside the totals.
        $bnb = collect($a['flows']['recent'])->firstWhere('currency', 'BNB');
        $this->assertFalse($bnb['in_totals']);
        // 6 Nov starts on 1,000 + 500 = 1,500, not 1,500.16.
        $this->assertEquals(1500, $a['daily_capital']['2026-11-06']);
    }

    public function test_a_trade_closed_at_zero_still_counts_as_a_trade(): void
    {
        [$user, $account] = $this->customer();
        $this->close($account, '2026-11-03 10:00:00', 10);
        $this->close($account, '2026-11-04 10:00:00', -5);
        $this->close($account, '2026-11-05 10:00:00', 0);

        $a = $this->getJson('/api/analytics', $this->headersFor($user))->assertOk()->json('analytics');

        foreach (['quality', 'quality_net'] as $key) {
            $this->assertSame(3, $a[$key]['trades']);
            $this->assertSame(1, $a[$key]['wins']);
            $this->assertSame(1, $a[$key]['losses']);
            $this->assertSame(1, $a[$key]['even']);
        }
    }

    public function test_risk_ratios_are_measured_on_the_days_total_return_adds(): void
    {
        [$user, $account] = $this->customer();
        // Sized on 1,000 each: +3%, −1%, +2%.
        $this->close($account, '2026-11-03 10:00:00', 30);
        $this->close($account, '2026-11-04 10:00:00', -10);
        $this->close($account, '2026-11-05 10:00:00', 20);
        // A big withdrawal after the trades must not move a single ratio:
        // the old walk was seeded at deposits − withdrawals, so it did.
        $this->transfer($account, '2026-11-06 09:00:00', 'WITHDRAWAL', 900, 'USDT');

        $a = $this->getJson('/api/analytics', $this->headersFor($user))->assertOk()->json('analytics');

        $pcts = array_column($a['daily_returns'], 'pct');
        $this->assertEquals([3.0, -1.0, 2.0], $pcts);
        $expected = ReturnCalculator::ratios($pcts);
        $this->assertEquals($expected['sharpe'], $a['risk_net']['sharpe']);
        $this->assertEquals($expected['volatility'], $a['risk_net']['volatility']);
        $this->assertEquals($expected['sortino'], $a['risk_net']['sortino']);
        // By hand: mean 4/3, sample σ = 2.0817 → 1.3333 / 2.0817 × 15.8745.
        $this->assertEquals(10.17, $a['risk_net']['sharpe']);

        // The dashboard reads the same Sharpe.
        $summary = $this->getJson('/api/dashboard/summary', $this->headersFor($user))->assertOk()->json();
        $this->assertEquals(10.17, data_get($summary, 'metrics.sharpe_net') ?? data_get($summary, 'summary.metrics.sharpe_net'));
    }

    public function test_every_coin_reaches_the_coin_breakdown(): void
    {
        [$user, $account] = $this->customer();
        foreach (range(1, 13) as $i) {
            $this->close($account, '2026-11-03 10:00:00', $i, "COIN{$i}USDT");
        }

        $a = $this->getJson('/api/analytics', $this->headersFor($user))->assertOk()->json('analytics');

        $this->assertCount(13, $a['by_symbol']);
        $this->assertSame(13, array_sum(array_column($a['by_symbol'], 'trades')));
    }
}
