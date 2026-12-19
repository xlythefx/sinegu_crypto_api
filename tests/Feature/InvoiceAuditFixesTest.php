<?php

namespace Tests\Feature;

use App\Models\BinanceAccount;
use App\Models\Invoice;
use App\Models\UserCredential;
use App\Services\InvoiceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * What a customer's invoice says about itself (2026-12-19 audit, phase 2).
 *
 * The page used to work these out in the browser, each its own way: a $0
 * month read "Paid", an invoice read "Overdue" hours before the pause, a
 * profitable month under the high-water mark read "0% of +$500 · No profit
 * was made", and "Performance Gain" was a second way of computing a return.
 * The API now says each of them once.
 *
 * "Today" is pinned to 4 Dec 2026, 02:00 UTC — the due date of November's
 * invoice, before the billing hour.
 */
class InvoiceAuditFixesTest extends EngineTestCase
{
    private string $uniId;

    private int $accountId;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-04 02:00:00');

        $this->uniId = $this->makeUser();
        $this->accountId = $this->makeAccount($this->uniId, [
            'api_key' => 'inv-key', 'balance' => 1100, 'unrealized_pnl' => 0, 'initial_deposit' => 1000,
        ]);
        Sanctum::actingAs(UserCredential::query()->find($this->uniId));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function invoice(array $overrides = []): Invoice
    {
        static $month = 0;
        $month++;

        return Invoice::create(array_merge([
            'user_id' => $this->uniId,
            'account_id' => $this->accountId,
            'exchange' => 'binance',
            'api_key' => 'inv-key',
            // A different month each, so the unique key never collides.
            'month_year' => sprintf('2025-%02d', (($month - 1) % 12) + 1),
            'realized_pnl' => 500,
            'unrealized_pnl' => 0,
            'fee_realized' => 100,
            'fee_unrealized' => 0,
            'total_fee' => 100,
            'hwm_before' => 1000,
            'hwm_after' => 1500,
            'status' => 'pending',
            'due_date' => '2026-12-04',
        ], $overrides));
    }

    private function shown(Invoice $invoice): array
    {
        return $this->getJson("/api/invoices/{$invoice->id}")->assertOk()->json('invoice');
    }

    // ---- one state -------------------------------------------------------

    public function test_an_invoice_is_not_overdue_on_its_due_date(): void
    {
        // Due today: the pause comes at today's billing hour, and "overdue"
        // was already showing from midnight beside a "Due today" pill.
        $dueToday = $this->shown($this->invoice(['due_date' => '2026-12-04']));
        $this->assertSame('outstanding', $dueToday['state']);
        $this->assertFalse($dueToday['is_overdue']);

        $dueYesterday = $this->shown($this->invoice(['due_date' => '2026-12-03']));
        $this->assertSame('overdue', $dueYesterday['state']);
        $this->assertTrue($dueYesterday['is_overdue']);

        // Marked overdue by the enforcer: overdue whatever the date says.
        $enforced = $this->shown($this->invoice(['status' => 'overdue', 'due_date' => '2026-12-04']));
        $this->assertSame('overdue', $enforced['state']);
        $this->assertTrue($enforced['is_overdue']);
    }

    public function test_a_month_with_no_fee_is_not_called_paid(): void
    {
        $noFee = $this->shown($this->invoice([
            'realized_pnl' => -40, 'fee_realized' => 0, 'total_fee' => 0, 'status' => 'paid',
        ]));

        $this->assertSame('no_fee', $noFee['state']);
        $this->assertFalse($noFee['is_overdue']);
        $this->assertFalse($noFee['chargeable']);
        $this->assertFalse($noFee['below_mark']);

        $paid = $this->shown($this->invoice(['status' => 'paid', 'paid_at' => now()]));
        $this->assertSame('paid', $paid['state']);
    }

    // ---- the rate and the reason -------------------------------------------

    public function test_the_rate_charged_comes_from_the_row_unrounded(): void
    {
        // A customer on 17.5%: 87.50 on +500. The browser used to round it to 18%.
        $shown = $this->shown($this->invoice(['fee_realized' => 87.5, 'total_fee' => 87.5]));

        $this->assertEquals(17.5, $shown['realized_rate']);
        $this->assertNull($shown['unrealized_rate']);
        $this->assertTrue($shown['chargeable']);
        $this->assertFalse($shown['below_mark']);
    }

    public function test_a_profitable_month_under_the_mark_says_so(): void
    {
        // +500 closed, but the account is still under its high-water mark.
        $shown = $this->shown($this->invoice([
            'fee_realized' => 0, 'total_fee' => 0, 'status' => 'paid', 'hwm_before' => 5000, 'hwm_after' => 5000,
        ]));

        $this->assertSame('no_fee', $shown['state']);
        $this->assertTrue($shown['below_mark']);
        $this->assertFalse($shown['chargeable']);
        // No rate was applied, so none is quoted ("0% of +$500" is not a rate).
        $this->assertNull($shown['realized_rate']);
    }

    /**
     * A closed LOSS with a bigger open gain, on a customer charged nothing on
     * open trades: no fee, and the reason is not the high-water mark. Only
     * closed profit that went uncharged is "below the mark".
     */
    public function test_a_month_that_lost_on_closed_trades_is_not_called_below_the_mark(): void
    {
        $shown = $this->shown($this->invoice([
            'realized_pnl' => -50, 'unrealized_pnl' => 120, 'fee_realized' => 0, 'fee_unrealized' => 0,
            'total_fee' => 0, 'status' => 'paid',
        ]));

        $this->assertSame('no_fee', $shown['state']);
        $this->assertFalse($shown['below_mark']);
    }

    public function test_a_fee_typed_by_hand_quotes_no_rate(): void
    {
        $shown = $this->shown($this->invoice([
            'fee_realized' => 0, 'fee_unrealized' => 0, 'total_fee' => 25, 'fee_source' => 'manual',
        ]));

        $this->assertTrue($shown['chargeable']);
        $this->assertFalse($shown['below_mark']);
        $this->assertNull($shown['realized_rate']);
    }

    // ---- the customer never gets the admin's fields ------------------------

    public function test_the_customers_invoice_carries_no_admin_only_field(): void
    {
        $invoice = $this->invoice([
            'status' => 'paid', 'paid_at' => now(), 'payment_provider' => 'tron',
            'payment_reference' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90',
            'paid_by' => 'admin-uni-id', 'manual_method' => 'cash', 'payment_note' => 'Paid in the office',
        ]);

        $shown = $this->shown($invoice);
        foreach (['payment_reference', 'paid_by', 'manual_method', 'payment_note', 'paid_amount', 'api_key'] as $key) {
            $this->assertArrayNotHasKey($key, $shown, "the customer's invoice carries {$key}");
        }

        $body = $this->getJson('/api/invoices')->assertOk()->getContent();
        foreach (['a1b2c3d4e5f6', 'admin-uni-id', 'Paid in the office', 'inv-key'] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }
    }

    // ---- the month's return, the one way every page computes it -------------

    public function test_a_generated_invoice_stores_the_months_return_as_the_calendar_shows_it(): void
    {
        foreach ([['2026-11-05 10:00:00', 50], ['2026-11-20 10:00:00', 50], ['2026-12-01 10:00:00', 30]] as [$at, $pnl]) {
            DB::table('binance_pastpositions')->insert([
                'uni_id' => $this->uniId, 'api_key' => 'inv-key', 'symbol' => 'LTCUSDT',
                'position_side' => 'LONG', 'position_amt' => 1, 'entry_price' => 100, 'exit_price' => 110,
                'realized_pnl' => $pnl, 'side' => 'SELL', 'strategy' => 'ABCD-v1', 'closed_at' => $at,
            ]);
        }

        $invoice = app(InvoiceService::class)->generateForAccount(
            BinanceAccount::findOrFail($this->accountId), '2026-11', ['realized' => 20, 'unrealized' => 0],
        );

        // The calendar's own November days, added — the same figure, by
        // construction, never a second formula (profit ÷ the high-water mark).
        $days = $this->getJson('/api/dashboard/daily-pnl')->assertOk()->json('days');
        $expected = round($days['2026-11-05']['pct'] + $days['2026-11-20']['pct'], 2);

        $this->assertGreaterThan(0, $expected);
        $this->assertEquals($expected, (float) $invoice->fresh()->period_return_pct);
        $this->assertEquals($expected, $this->shown($invoice)['period_return_pct']);
    }

    public function test_an_invoice_made_before_the_return_was_stored_shows_none(): void
    {
        $this->assertNull($this->shown($this->invoice())['period_return_pct']);
    }

    public function test_the_backfill_fills_old_invoices_and_leaves_filled_ones_alone(): void
    {
        DB::table('binance_pastpositions')->insert([
            'uni_id' => $this->uniId, 'api_key' => 'inv-key', 'symbol' => 'LTCUSDT',
            'position_side' => 'LONG', 'position_amt' => 1, 'entry_price' => 100, 'exit_price' => 110,
            'realized_pnl' => 50, 'side' => 'SELL', 'strategy' => 'ABCD-v1', 'closed_at' => '2026-11-05 10:00:00',
        ]);
        $old = $this->invoice(['month_year' => '2026-11']);
        $kept = $this->invoice(['month_year' => '2026-10', 'period_return_pct' => 1.23]);

        $this->artisan('invoices:backfill-month-return', ['--dry-run' => true])->assertSuccessful();
        $this->assertNull($old->fresh()->period_return_pct);

        $this->artisan('invoices:backfill-month-return')->assertSuccessful();

        $this->assertEquals(5.0, (float) $old->fresh()->period_return_pct);   // +50 on 1,000
        $this->assertEquals(1.23, (float) $kept->fresh()->period_return_pct);
    }
}
