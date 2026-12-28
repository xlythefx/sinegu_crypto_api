<?php

namespace Tests\Feature;

use App\Models\BinanceAccount;
use App\Models\Invoice;
use App\Services\InvoiceService;
use App\Services\UserStatsService;
use Illuminate\Support\Facades\DB;

/**
 * Open profit is not billed (20% flat, 2026-11-26), so it does not raise the
 * high-water mark either (the user, 2026-12-28). Until then a trade open on
 * the 1st lifted the mark by its profit and, when it closed the next month,
 * the account stood AT its mark, so that profit was never billed.
 *
 * Every figure is derived by hand from the rule.
 */
class InvoiceOpenProfitTest extends EngineTestCase
{
    private const FLAT = ['realized' => 20.0, 'unrealized' => 0.0];

    private function account(array $user = []): BinanceAccount
    {
        return BinanceAccount::find($this->makeAccount($this->makeUser($user), ['unrealized_pnl' => 0, 'created_at' => '2026-10-01']));
    }

    private function trade(BinanceAccount $a, string $closedAt, float $pnl): void
    {
        static $orderId = 910000;
        DB::table('binance_pastpositions')->insert([
            'api_key' => $a->api_key, 'uni_id' => $a->uni_id, 'symbol' => 'LTCUSDT', 'position_side' => 'LONG',
            'position_amt' => 1, 'realized_pnl' => $pnl, 'side' => 'SELL', 'order_id' => ++$orderId, 'closed_at' => $closedAt,
        ]);
    }

    /** The account as the 1st's run reads it: wallet balance + open P&L. */
    private function stands(BinanceAccount $a, float $balance, float $open): BinanceAccount
    {
        DB::table('binance_accounts')->where('id', $a->id)->update(['balance' => $balance, 'unrealized_pnl' => $open]);

        return $a->refresh();
    }

    private function bill(BinanceAccount $a, string $month, array $rates = self::FLAT): Invoice
    {
        return app(InvoiceService::class)->generateForAccount($a, $month, $rates);
    }

    public function test_profit_still_open_is_billed_in_the_month_it_closes(): void
    {
        $a = $this->account(); // started with 1,000
        $this->trade($a, '2026-11-10 10:00:00', 100);
        $nov = $this->bill($this->stands($a, 1100, 200), '2026-11');

        $this->assertEqualsWithDelta(20, (float) $nov->total_fee, 0.001, '20% of the 100 closed');
        $this->assertEqualsWithDelta(1100, (float) $nov->hwm_after, 0.001, 'the open 200 does not raise the mark');

        $this->trade($a, '2026-12-05 10:00:00', 200);
        $dec = $this->bill($this->stands($a, 1300, 0), '2026-12');

        $this->assertEqualsWithDelta(40, (float) $dec->total_fee, 0.001, '20% of the 200 that closed');
        $this->assertEqualsWithDelta(1300, (float) $dec->hwm_after, 0.001);
    }

    /** Neither side of the test counts it: open profit cannot open billing under the mark. */
    public function test_open_profit_alone_does_not_lift_an_account_over_its_mark(): void
    {
        $a = $this->account();
        $this->trade($a, '2026-11-10 10:00:00', 50);
        Invoice::create(['user_id' => $a->uni_id, 'account_id' => $a->id, 'exchange' => 'binance', 'api_key' => $a->api_key,
            'month_year' => '2026-10', 'hwm_before' => 1300, 'hwm_after' => 1300, 'total_fee' => 0, 'status' => 'paid']);

        $nov = $this->bill($this->stands($a, 1250, 100), '2026-11');

        $this->assertEqualsWithDelta(0, (float) $nov->total_fee, 0.001, '1,250 closed is under 1,300');
        $this->assertEqualsWithDelta(1300, (float) $nov->hwm_after, 0.001);
    }

    /** An open LOSS still counts, as the customer's protection it always was. */
    public function test_an_open_loss_still_counts_against_the_mark(): void
    {
        $a = $this->account();
        $this->trade($a, '2026-11-10 10:00:00', 100);

        $nov = $this->bill($this->stands($a, 1100, -150), '2026-11');

        $this->assertEqualsWithDelta(0, (float) $nov->total_fee, 0.001, '1,100 − 150 = 950, under the 1,000 start');
        $this->assertEqualsWithDelta(1000, (float) $nov->hwm_after, 0.001);
    }

    /** Someone whose own rate bills open profit has paid for it, so it raises their mark. */
    public function test_open_profit_that_is_billed_still_raises_the_mark(): void
    {
        $a = $this->account();
        $this->trade($a, '2026-11-10 10:00:00', 100);

        $nov = $this->bill($this->stands($a, 1100, 200), '2026-11', ['realized' => 20.0, 'unrealized' => 6.0]);

        $this->assertEqualsWithDelta(32, (float) $nov->total_fee, 0.001, '20 + 6% of 200');
        $this->assertEqualsWithDelta(1300, (float) $nov->hwm_after, 0.001);
        $this->assertNull($nov->toApiArray('x', true)['open_profit_set_aside']);
    }

    /** A typed fee keeps the mark the monthly run would have set for that person. */
    public function test_a_manual_fee_sets_the_same_mark(): void
    {
        $a = $this->account();
        $this->trade($a, '2026-11-10 10:00:00', 100);
        $flat = app(InvoiceService::class)->generateManual($this->stands($a, 1100, 200), '2026-11', 5);
        $this->assertEqualsWithDelta(1100, (float) $flat->hwm_after, 0.001);

        $b = $this->account(['unrealized_percentage' => 6]);
        $this->trade($b, '2026-11-10 10:00:00', 100);
        $own = app(InvoiceService::class)->generateManual($this->stands($b, 1100, 200), '2026-11', 5);
        $this->assertEqualsWithDelta(1300, (float) $own->hwm_after, 0.001);
    }

    /** The bill explains itself: value 1,300 less 200 open = 1,100 compared. */
    public function test_the_invoice_states_the_open_profit_it_left_out(): void
    {
        $a = $this->account();
        $this->trade($a, '2026-11-10 10:00:00', 100);
        $row = $this->bill($this->stands($a, 1100, 200), '2026-11')->refresh()->toApiArray('x', true);

        $this->assertEquals(1300, $row['current_balance']);
        $this->assertEquals(200, $row['open_profit_set_aside']);
        $this->assertEquals(1100, $row['performance_equity']);
    }

    public function test_the_dashboard_mark_leaves_open_profit_out(): void
    {
        $a = $this->stands($this->account(), 1100, 200);

        $this->assertEquals(1100, app(UserStatsService::class)->summary($a->uni_id)['hwm']);
        $admin = $this->makeUser(['type' => 'admin']);
        $token = \App\Models\UserCredential::find($admin)->createToken('t')->plainTextToken;
        $this->getJson("/api/admin/users/{$a->uni_id}/summary", ['Authorization' => 'Bearer '.$token])
            ->assertOk()->assertJsonPath('summary.hwm', 1100);
    }

    /** Admin → Money's forecast says "Equity X ≤ mark Y": X must be the value compared. */
    public function test_the_forecast_shows_the_value_it_compared(): void
    {
        $a = $this->account(['type' => 'user']);
        $this->trade($a, now()->startOfMonth()->addHours(1)->toDateTimeString(), 50);
        Invoice::create(['user_id' => $a->uni_id, 'account_id' => $a->id, 'exchange' => 'binance', 'api_key' => $a->api_key,
            'month_year' => now()->startOfMonth()->subMonth()->format('Y-m'), 'hwm_before' => 1300, 'hwm_after' => 1300, 'total_fee' => 0, 'status' => 'paid']);
        $this->stands($a, 1250, 100);

        $row = app(\App\Services\Admin\AdminInsights::class)->money()['forecast']['accounts'][0];

        $this->assertSame('below_hwm', $row['status']);
        $this->assertEquals(1250, $row['equity'], 'not 1350, which would read as above the mark');
    }
}
