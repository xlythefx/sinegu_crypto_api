<?php

namespace Tests\Feature;

use App\Mail\InvoiceIssued;
use App\Models\BinanceAccount;
use App\Models\Invoice;
use App\Models\UserCredential;
use App\Services\Admin\AdminInsights;
use App\Services\Billing\InvoiceNotifier;
use App\Services\Billing\MonthFeeEstimate;
use App\Services\InvoiceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * A bill under the minimum is not sent (the user, 2026-12-28): the amount moves
 * to the next month's bill until the two together reach it. The live minimum is
 * $10; the cases below are worked out at $5. `payments.min_invoice_usd`
 * is the switch; 0 bills every amount, as before.
 *
 * Every figure is derived by hand: 20% of the closed profit, account always
 * above its mark unless the test says otherwise.
 */
class InvoiceMinimumTest extends EngineTestCase
{
    private const FLAT = ['realized' => 20.0, 'unrealized' => 0.0];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['payments.min_invoice_usd' => 5]);
        $this->travelTo('2027-03-01 09:00:00');
    }

    /** Dima raised it from $5 to $10 on 2026-12-28; the FAQ and the Terms say $10. */
    public function test_the_minimum_is_ten_dollars_unless_the_box_says_otherwise(): void
    {
        config(['payments.min_invoice_usd' => (require config_path('payments.php'))['min_invoice_usd']]);

        $this->assertSame(['total_fee' => 0.0, 'carried_in' => null, 'carried_out' => 9.99], InvoiceService::withMinimum(9.99, 0));
        $this->assertSame(['total_fee' => 10.0, 'carried_in' => null, 'carried_out' => null], InvoiceService::withMinimum(10, 0));
        $this->assertSame(['total_fee' => 14.0, 'carried_in' => 6.0, 'carried_out' => null], InvoiceService::withMinimum(8, 6));
    }

    private function account(): BinanceAccount
    {
        return BinanceAccount::find($this->makeAccount($this->makeUser(['name' => 'Sam Carter']), ['unrealized_pnl' => 0, 'created_at' => '2026-10-01']));
    }

    /** One closed trade in the month, and the balance it leaves behind. */
    private function month(BinanceAccount $a, string $month, float $pnl): BinanceAccount
    {
        static $orderId = 920000;
        DB::table('binance_pastpositions')->insert([
            'api_key' => $a->api_key, 'uni_id' => $a->uni_id, 'symbol' => 'LTCUSDT', 'position_side' => 'LONG',
            'position_amt' => 1, 'realized_pnl' => $pnl, 'side' => 'SELL', 'order_id' => ++$orderId, 'closed_at' => "{$month}-10 10:00:00",
        ]);
        DB::table('binance_accounts')->where('id', $a->id)->increment('balance', $pnl);

        return $a->refresh();
    }

    private function bill(BinanceAccount $a, string $month): Invoice
    {
        return app(InvoiceService::class)->generateForAccount($a, $month, self::FLAT)->refresh();
    }

    private function admin(): array
    {
        $id = $this->makeUser(['type' => 'admin']);

        return ['Authorization' => 'Bearer '.UserCredential::find($id)->createToken('t')->plainTextToken];
    }

    private function assertBill(Invoice $i, float $fee, ?float $in, ?float $out, string $status): void
    {
        $this->assertEqualsWithDelta($fee, (float) $i->total_fee, 0.0001, 'total_fee');
        $in === null ? $this->assertNull($i->carried_in) : $this->assertEqualsWithDelta($in, (float) $i->carried_in, 0.0001, 'carried_in');
        $out === null ? $this->assertNull($i->carried_out) : $this->assertEqualsWithDelta($out, (float) $i->carried_out, 0.0001, 'carried_out');
        $this->assertSame($status, $i->status);
    }

    public function test_a_small_fee_moves_on_until_the_bills_together_reach_five(): void
    {
        $a = $this->account();
        $nov = $this->bill($this->month($a, '2026-11', 10), '2026-11');      // 2.00
        $dec = $this->bill($this->month($a, '2026-12', 8), '2026-12');       // 1.60 + 2.00 = 3.60
        $jan = $this->bill($this->month($a, '2027-01', 15), '2027-01');      // 3.00 + 3.60 = 6.60
        $feb = $this->bill($this->month($a, '2027-02', 100), '2027-02');     // 20.00, nothing left over

        $this->assertBill($nov, 0, null, 2, 'paid');
        $this->assertBill($dec, 0, 2, 3.6, 'paid');
        $this->assertBill($jan, 6.6, 3.6, null, 'pending');
        $this->assertBill($feb, 20, null, null, 'pending');
        $this->assertEqualsWithDelta(1010, (float) $nov->hwm_after, 0.001, 'the high-water mark moves as usual');
    }

    public function test_exactly_five_is_billed(): void
    {
        $this->assertBill($this->bill($this->month($this->account(), '2026-11', 25), '2026-11'), 5, null, null, 'pending');
    }

    public function test_a_losing_month_keeps_the_amount_waiting(): void
    {
        $a = $this->account();
        $this->bill($this->month($a, '2026-11', 10), '2026-11');
        $dec = $this->bill($this->month($a, '2026-12', -50), '2026-12');
        $jan = $this->bill($this->month($a, '2027-01', 100), '2027-01'); // 1,060 > 1,010 → 20 + 2

        $this->assertBill($dec, 0, 2, 2, 'paid');
        $this->assertBill($jan, 22, 2, null, 'pending');
    }

    /** The rollback: the switch off bills every amount again, and what was waiting is not lost. */
    public function test_switched_off_every_amount_is_billed_and_what_waited_comes_along(): void
    {
        $a = $this->account();
        $this->bill($this->month($a, '2026-11', 10), '2026-11');
        config(['payments.min_invoice_usd' => 0]);

        $this->assertBill($this->bill($this->month($a, '2026-12', 5), '2026-12'), 3, 2, null, 'pending');
    }

    /** Making the same month again must not add the amount twice, and can turn it into a bill. */
    public function test_generating_a_month_again_works_from_the_month_before(): void
    {
        $a = $this->account();
        $this->bill($this->month($a, '2026-11', 10), '2026-11');
        $this->bill($this->month($a, '2026-12', 5), '2026-12');
        $this->assertBill($this->bill($a, '2026-12'), 0, 2, 3, 'paid');

        $this->month($a, '2026-12', 30); // a late close: 7.00 + 2.00
        $this->assertBill($this->bill($a, '2026-12'), 9, 2, null, 'pending');
    }

    /** A bill under $5 that was really PAID before the rule must not come back next month. */
    public function test_a_small_bill_already_paid_is_never_charged_again(): void
    {
        $a = $this->account();
        config(['payments.min_invoice_usd' => 0]);
        $nov = $this->bill($this->month($a, '2026-11', 10), '2026-11');
        app(InvoiceService::class)->settle($nov, 'stripe', 'cs_live_x', 2.0, notify: false);
        config(['payments.min_invoice_usd' => 5]);

        $this->assertBill($this->bill($a, '2026-11'), 2, null, null, 'paid');
        $this->assertBill($this->bill($this->month($a, '2026-12', 100), '2026-12'), 20, null, null, 'pending');
    }

    /** A typed amount is exactly what was typed, however small; what was waiting keeps waiting. */
    public function test_a_typed_fee_is_exact_and_keeps_the_waiting_amount(): void
    {
        $a = $this->account();
        $this->bill($this->month($a, '2026-11', 10), '2026-11');
        $dec = app(InvoiceService::class)->generateManual($this->month($a, '2026-12', 8), '2026-12', 3)->refresh();

        $this->assertBill($dec, 3, 2, 2, 'pending');
        $this->assertBill($this->bill($this->month($a, '2027-01', 100), '2027-01'), 22, 2, null, 'pending');
    }

    /** An admin who sets the fee by hand has decided this month: nothing of it moves on. */
    public function test_an_admins_own_fee_on_a_moved_month_settles_it(): void
    {
        $a = $this->account();
        $nov = $this->bill($this->month($a, '2026-11', 10), '2026-11');

        $this->putJson("/api/admin/invoices/{$nov->id}", ['total_fee' => 2], $this->admin())->assertOk();

        $nov->refresh();
        $this->assertNull($nov->carried_out);
        $this->assertSame('pending', $nov->status, 'owed, not already paid');
        $this->assertTrue($nov->due_date->gte(today()), 'not born overdue');
        $this->assertBill($this->bill($this->month($a, '2026-12', 100), '2026-12'), 20, null, null, 'pending');
    }

    public function test_the_page_is_told_what_moved_and_not_that_it_was_below_the_mark(): void
    {
        $a = $this->account();
        $nov = $this->bill($this->month($a, '2026-11', 10), '2026-11')->toApiArray('x', true);
        $dec = $this->bill($this->month($a, '2026-12', 40), '2026-12')->toApiArray('x', false);

        $this->assertSame('no_fee', $nov['state']);
        $this->assertFalse($nov['below_mark']);
        $this->assertSame(2.0, $nov['carried_out']);
        $this->assertNull($nov['carried_in']);
        $this->assertEquals(10, $dec['total_fee']);
        $this->assertSame(8.0, $dec['fee_realized']);
        $this->assertSame(2.0, $dec['carried_in']);
        $this->assertNull($dec['carried_out']);
        $this->assertEquals(5, $dec['minimum_bill']);

        // A second small month states both halves: 1.00 + 0 waiting is a new start…
        $jan = $this->bill($this->month($a, '2027-01', 5), '2027-01')->toApiArray('x', false);
        $feb = $this->bill($this->month($a, '2027-02', 5), '2027-02')->toApiArray('x', false);
        $this->assertSame([null, 1.0], [$jan['carried_in'], $jan['carried_out']]);
        // …and 1.00 + 1.00 waiting moves on together.
        $this->assertSame([1.0, 2.0], [$feb['carried_in'], $feb['carried_out']]);

        config(['payments.min_invoice_usd' => 0]);
        $this->assertNull(Invoice::first()->toApiArray('x', true)['minimum_bill']);
    }

    /** The rows of the "invoice ready" email must add up to its total. */
    public function test_the_email_lists_the_amount_from_earlier_months(): void
    {
        $a = $this->account();
        $this->bill($this->month($a, '2026-11', 10), '2026-11');
        app(InvoiceNotifier::class)->issued($this->bill($this->month($a, '2026-12', 40), '2026-12'));

        Mail::assertSent(InvoiceIssued::class, function (InvoiceIssued $m) {
            $text = preg_replace('/\s+/', ' ', strip_tags($m->render()));

            return str_contains($text, 'Pixel Alpha fee (20%) $8.00')
                && str_contains($text, 'Small fees from earlier months $2.00')
                && str_contains($text, 'Total due $10.00');
        });
    }

    /** The 1st's run: nobody is emailed or reminded about an amount that moved on. */
    public function test_the_monthly_run_says_which_amounts_moved_and_emails_nobody(): void
    {
        $this->travelTo('2026-12-01 09:00:00');
        $a = $this->month($this->account(), '2026-11', 10);

        $res = $this->postJson('/api/engine/binance/invoices/monthly', ['month_year' => '2026-11'], $this->engineHeaders())->assertOk();

        $res->assertJsonPath('totals.billed', 0)->assertJsonPath('totals.moved_to_next_month', 1)
            ->assertJsonPath('created.0.carried_out', 2)->assertJsonPath('created.0.emailed', false);
        Mail::assertNothingSent();
        $this->assertSame([], Invoice::pausedAccountIds('binance'));
        $this->assertSame($a->id, Invoice::first()->account_id);
    }

    /** "Fee this month so far" counts what is building up, small or not. */
    public function test_the_months_estimate_shows_what_is_building_up(): void
    {
        $a = $this->account();
        $this->bill($this->month($a, '2027-02', 10), '2027-02');
        $this->travelTo('2027-03-15 09:00:00');
        $this->month($a, '2027-03', 5);

        $e = app(MonthFeeEstimate::class)->forUser(UserCredential::find($a->uni_id));

        $this->assertSame(3.0, $e['total'], '1.00 this month + 2.00 from February');
        $this->assertStringContainsString('under $5', $e['note']);
        $this->assertStringContainsString('$2.00', $e['note']);
    }

    /** The admin's forecast is the invoice they would get: nothing billed yet, and why. */
    public function test_the_forecast_says_an_amount_would_move_on(): void
    {
        $a = $this->account();
        $this->travelTo('2027-03-15 09:00:00');
        $this->month($a, '2027-03', 10);

        $f = app(AdminInsights::class)->money()['forecast'];
        $this->assertSame('small', $f['accounts'][0]['status']);
        $this->assertEquals(0, $f['total']);
        $this->assertEquals(2, $f['accounts'][0]['moves_on']);

        $this->month($a, '2027-03', 90);
        $f = app(AdminInsights::class)->money()['forecast'];
        $this->assertSame('billable', $f['accounts'][0]['status']);
        $this->assertEquals(20, $f['total']);
    }

    /** Grok: a month nobody was billed for is not a paid invoice. */
    public function test_the_ai_connector_does_not_count_it_as_paid(): void
    {
        $a = $this->account();
        $this->bill($this->month($a, '2026-11', 10), '2026-11');

        $out = app(\App\Services\Ai\Tools\MoneyTools::class)->call('invoices', ['status' => 'all']);

        $this->assertSame(0, $out['summary']['paid']['count']);
        $this->assertSame(1, $out['summary']['nothing_owed']['count']);
        $this->assertSame(2.0, $out['invoices'][0]['carried_out']);
    }

    public function test_the_customers_timeline_says_it_moved(): void
    {
        $a = $this->account();
        $this->bill($this->month($a, '2026-11', 10), '2026-11');

        $body = $this->getJson("/api/admin/users/{$a->uni_id}/timeline", $this->admin())->assertOk()->getContent();

        $this->assertStringContainsString('moved to the next bill', $body);
        $this->assertStringNotContainsString('no profit above its high-water mark', $body);
    }
}
