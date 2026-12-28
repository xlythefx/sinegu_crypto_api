<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Services\Billing\OverdueEnforcer;
use App\Services\InvoiceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * The billing pause and how it ends (2026-12-28).
 *
 *  - Clearing the debt any way — not only paying it — ends the pause. A
 *    deleted / zeroed / replaced invoice left the account switched off AND
 *    out of the exits-only list, so its open positions were never closed.
 *  - A payment that lands while the pause run is working is never undone.
 */
class InvoicePauseReleaseTest extends PaymentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::fake(['127.0.0.1*' => Http::response(['ok' => true])]);
        $this->travelTo('2026-12-04 09:00:00'); // the 4th, 16:00 Asia/Bangkok
    }

    /** @return array{0: int, 1: Invoice} an account paused by the 4th's run */
    private function paused(array $account = []): array
    {
        $user = $this->makeUser();
        $id = $this->makeAccount($user, $account);
        $invoice = $this->makeInvoice($id, $user, ['month_year' => '2026-11', 'due_date' => '2026-12-04']);
        app(OverdueEnforcer::class)->run(now());

        return [$id, $invoice->refresh()];
    }

    private function enabled(int $id): bool
    {
        return (bool) DB::table('binance_accounts')->where('id', $id)->value('enabled');
    }

    private function admin(): array
    {
        return $this->userHeaders($this->makeUser(['type' => 'admin']));
    }

    public function test_the_run_pauses_the_account(): void
    {
        [$id, $invoice] = $this->paused();

        $this->assertSame('overdue', $invoice->status);
        $this->assertFalse($this->enabled($id));
    }

    public function test_deleting_the_overdue_invoice_ends_the_pause(): void
    {
        [$id, $invoice] = $this->paused();

        $this->deleteJson("/api/admin/invoices/{$invoice->id}", [], $this->admin())->assertOk();

        $this->assertTrue($this->enabled($id));
    }

    public function test_setting_the_overdue_fee_to_zero_ends_the_pause(): void
    {
        [$id, $invoice] = $this->paused();

        $this->putJson("/api/admin/invoices/{$invoice->id}", ['total_fee' => 0], $this->admin())->assertOk();

        $this->assertTrue($this->enabled($id));
    }

    public function test_replacing_it_with_a_manual_fee_ends_the_pause_until_the_new_due_date(): void
    {
        [$id] = $this->paused();
        $this->travelTo('2026-12-05 09:00:00');

        $this->postJson('/api/admin/invoices/manual', ['account_id' => $id, 'month_year' => '2026-11', 'amount' => 5], $this->admin())
            ->assertCreated();
        $this->assertTrue($this->enabled($id));

        $this->travelTo('2026-12-08 09:00:00');
        app(OverdueEnforcer::class)->run(now());
        $this->assertFalse($this->enabled($id), 'still unpaid on the new due date');
    }

    public function test_regenerating_it_to_nothing_ends_the_pause(): void
    {
        [$id] = $this->paused(); // no closed trades, so the real bill is $0

        $this->postJson('/api/admin/invoices/generate', ['account_id' => $id, 'month_year' => '2026-11'], $this->admin())->assertCreated();

        $this->assertTrue($this->enabled($id));
    }

    public function test_the_sandbox_wipe_ends_the_pause(): void
    {
        [$id, $invoice] = $this->paused();

        $this->deleteJson("/api/admin/sandbox/users/{$invoice->user_id}/invoices", [], $this->admin())->assertOk();

        $this->assertTrue($this->enabled($id));
    }

    public function test_the_pause_stays_while_another_invoice_is_owed(): void
    {
        [$id, $invoice] = $this->paused();
        $this->makeInvoice($id, $invoice->user_id, ['month_year' => '2026-10', 'status' => 'overdue', 'due_date' => '2026-11-04']);

        $this->deleteJson("/api/admin/invoices/{$invoice->id}", [], $this->admin())->assertOk();

        $this->assertFalse($this->enabled($id));
    }

    /** Two debts, cleared one after the other: the second one ends the pause. */
    public function test_clearing_the_last_of_two_debts_ends_the_pause(): void
    {
        [$id, $first] = $this->paused();
        $second = $this->makeInvoice($id, $first->user_id, ['month_year' => '2026-12', 'due_date' => '2027-01-04']);
        $this->travelTo('2027-01-04 09:00:00');
        app(OverdueEnforcer::class)->run(now());

        $h = $this->admin();
        $this->deleteJson("/api/admin/invoices/{$first->id}", [], $h)->assertOk();
        $this->assertFalse($this->enabled($id));
        $this->deleteJson("/api/admin/invoices/{$second->id}", [], $h)->assertOk();
        $this->assertTrue($this->enabled($id));
    }

    /** An account an admin had switched off before the pause was not ours to switch on. */
    public function test_an_account_an_admin_switched_off_stays_off(): void
    {
        [$id, $invoice] = $this->paused(['enabled' => 0]);

        $this->deleteJson("/api/admin/invoices/{$invoice->id}", [], $this->admin())->assertOk();

        $this->assertFalse($this->enabled($id));
    }

    /** The pause ended with the first bill; an admin's own switch-off after it is the admin's. */
    public function test_an_ended_pause_is_not_remembered_against_a_later_switch_off(): void
    {
        [$id, $invoice] = $this->paused();
        $this->travelTo('2026-12-05 09:00:00');
        $h = $this->admin();
        $this->postJson('/api/admin/invoices/manual', ['account_id' => $id, 'month_year' => '2026-11', 'amount' => 5], $h)->assertCreated();
        DB::table('binance_accounts')->where('id', $id)->update(['enabled' => 0]);

        $this->travelTo('2026-12-09 09:00:00');
        app(OverdueEnforcer::class)->run(now());
        $this->deleteJson("/api/admin/invoices/{$invoice->id}", [], $h)->assertOk();

        $this->assertFalse($this->enabled($id));
    }

    public function test_an_invoice_paid_while_the_run_works_stays_paid_and_trading(): void
    {
        [$firstUser, $secondUser] = [$this->makeUser(), $this->makeUser()];
        $first = $this->makeInvoice($this->makeAccount($firstUser), $firstUser, ['month_year' => '2026-11', 'due_date' => '2026-12-04']);
        $secondAccount = $this->makeAccount($secondUser);
        $second = $this->makeInvoice($secondAccount, $secondUser, ['month_year' => '2026-11', 'due_date' => '2026-12-04']);

        // The second customer's card payment lands while the first is processed.
        Invoice::updated(function (Invoice $m) use ($first, $second) {
            if ($m->is($first) && $m->status === 'overdue') {
                app(InvoiceService::class)->settle(Invoice::find($second->id), 'stripe', 'cs_live_x', 12.34, notify: false);
            }
        });
        $result = app(OverdueEnforcer::class)->run(now());

        $this->assertSame('paid', $second->fresh()->status);
        $this->assertTrue($this->enabled($secondAccount));
        $this->assertSame([$first->id], $result['overdue']->pluck('id')->all(), 'the paid one is not reported as paused');
        $this->assertSame(1, $result['emailed']);
    }
}
