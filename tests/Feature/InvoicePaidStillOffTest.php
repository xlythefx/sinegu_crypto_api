<?php

namespace Tests\Feature;

use App\Mail\InvoicePaidNotice;
use App\Mail\PaymentReceived;
use App\Models\Invoice;
use App\Services\Billing\OverdueEnforcer;
use App\Services\InvoiceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * Paying ends a BILLING pause and nothing else (the user, 2026-12-28): an
 * account the team switched off by hand stays off, and the team is told that
 * this customer paid while their trading is still off.
 */
class InvoicePaidStillOffTest extends PaymentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::fake(['127.0.0.1*' => Http::response(['ok' => true])]);
        config([
            'mail.admin_address' => 'desk@pixel-alpha.test',
            'services.engine.targets.local' => 'http://127.0.0.1:5010',
            'services.engine.admin_secret' => 'engine-admin-token',
        ]);
        $this->travelTo('2026-12-04 09:00:00');
    }

    private function enabled(int $id): bool
    {
        return (bool) DB::table('binance_accounts')->where('id', $id)->value('enabled');
    }

    /** @return array{0: int, 1: Invoice, 2: string} */
    private function billed(array $account = [], array $invoice = []): array
    {
        $user = $this->makeUser(['name' => 'Sam Carter', 'email' => 'sam@example.test']);
        $id = $this->makeAccount($user, $account);

        return [$id, $this->makeInvoice($id, $user, $invoice + ['month_year' => '2026-11', 'due_date' => '2026-12-04']), $user];
    }

    private function pay(Invoice $invoice): void
    {
        $this->assertTrue(app(InvoiceService::class)->settle($invoice->fresh(), 'stripe', 'cs_live_x', 12.34));
    }

    private function admin(): array
    {
        return $this->userHeaders($this->makeUser(['type' => 'admin']));
    }

    /** @return list<array<string, mixed>> */
    private function reports(): array
    {
        return Http::recorded()->filter(fn ($p) => str_ends_with($p[0]->url(), '/admin/team-report'))
            ->map(fn ($p) => $p[0]->data())->values()->all();
    }

    public function test_an_account_switched_off_by_hand_stays_off_and_the_team_is_told(): void
    {
        [$id, $invoice] = $this->billed(['enabled' => 0]);

        $this->pay($invoice);

        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertFalse($this->enabled($id));
        Mail::assertSent(InvoicePaidNotice::class, function (InvoicePaidNotice $m) {
            $html = $m->render();

            return $m->stillOff === 'team' && str_contains($m->envelope()->subject, 'trading is still OFF')
                && str_contains($html, 'switched it off') && ! str_contains($html, 'already back on');
        });
        Mail::assertSent(PaymentReceived::class, fn (PaymentReceived $m) => ! $m->wasPaused
            && str_contains($m->render(), 'support@pixel-alpha.com')
            && ! str_contains($m->render(), 'switched back on'));
        $this->assertCount(1, $this->reports());
        $this->assertStringContainsString('Sam Carter', $this->reports()[0]['title']);
    }

    public function test_a_billing_pause_still_ends_when_it_is_paid(): void
    {
        [$id, $invoice] = $this->billed();
        app(OverdueEnforcer::class)->run(now());
        $this->assertFalse($this->enabled($id));

        $this->pay($invoice);

        $this->assertTrue($this->enabled($id));
        Mail::assertSent(PaymentReceived::class, fn ($m) => $m->wasPaused && $m->stillOff === null);
        Mail::assertSent(InvoicePaidNotice::class, fn ($m) => $m->stillOff === null
            && str_contains($m->render(), 'switched back on'));
        $this->assertSame([], $this->reports());
    }

    public function test_an_account_that_was_on_says_nothing_about_trading(): void
    {
        [$id, $invoice] = $this->billed();

        $this->pay($invoice);

        $this->assertTrue($this->enabled($id));
        Mail::assertSent(InvoicePaidNotice::class, fn ($m) => $m->stillOff === null
            && ! str_contains($m->render(), 'switched'));
    }

    /** Already off when the pause ran: the pause was never what stopped it. */
    public function test_an_overdue_invoice_on_a_hand_switched_off_account_leaves_it_off(): void
    {
        [$id, $invoice] = $this->billed(['enabled' => 0]);
        app(OverdueEnforcer::class)->run(now());

        $this->pay($invoice);

        $this->assertFalse($this->enabled($id));
    }

    /** Overdue since before the pause recorded who switched it off: read as ours. */
    public function test_an_older_overdue_row_is_read_as_a_billing_pause(): void
    {
        [$id, $invoice] = $this->billed(['enabled' => 0], ['status' => 'overdue']);

        $this->pay($invoice);

        $this->assertTrue($this->enabled($id));
    }

    /** During a pause an admin switches it on, then off: from then on it is the admin's. */
    public function test_an_admins_own_switch_during_a_pause_wins(): void
    {
        [$id, $invoice] = $this->billed();
        app(OverdueEnforcer::class)->run(now());
        $h = $this->admin();
        $this->putJson("/api/admin/api-keys/binance/{$id}", ['enabled' => true], $h)->assertOk();
        $this->putJson("/api/admin/api-keys/binance/{$id}", ['enabled' => false], $h)->assertOk();

        $this->pay($invoice);

        $this->assertFalse($this->enabled($id));
    }

    /** Two debts, one pause: whichever is paid last ends it, however the other was cleared. */
    public function test_the_pause_carries_over_to_the_debt_that_is_left(): void
    {
        [$id, $first, $user] = $this->billed();
        app(OverdueEnforcer::class)->run(now());
        $this->travelTo('2027-01-05 09:00:00');
        // Past due and not swept yet when the first one is paid.
        $second = $this->makeInvoice($id, $user, ['month_year' => '2026-12', 'due_date' => '2027-01-04']);

        $this->pay($first);
        $this->assertFalse($this->enabled($id));
        Mail::assertSent(InvoicePaidNotice::class, fn ($m) => $m->stillOff === 'owing'
            && str_contains($m->render(), 'another overdue invoice'));

        $this->pay($second);
        $this->assertTrue($this->enabled($id));
    }

    /** Paying the newer bill while the older one still pauses them is not "the team". */
    public function test_paying_the_newer_bill_first_says_the_older_one_is_still_owed(): void
    {
        [$id, $first, $user] = $this->billed();
        app(OverdueEnforcer::class)->run(now());
        $second = $this->makeInvoice($id, $user, ['month_year' => '2026-12', 'due_date' => '2027-01-04']);

        $this->pay($second);

        $this->assertFalse($this->enabled($id));
        Mail::assertSent(InvoicePaidNotice::class, fn ($m) => $m->stillOff === 'owing');
        $this->pay($first);
        $this->assertTrue($this->enabled($id));
    }

    public function test_deleting_one_debt_hands_the_pause_to_the_other(): void
    {
        [$id, $first, $user] = $this->billed();
        app(OverdueEnforcer::class)->run(now());
        $this->travelTo('2027-01-05 09:00:00');
        $second = $this->makeInvoice($id, $user, ['month_year' => '2026-12', 'due_date' => '2027-01-04']);

        $this->deleteJson("/api/admin/invoices/{$first->id}", [], $this->admin())->assertOk();
        $this->assertFalse($this->enabled($id));

        $this->pay($second);
        $this->assertTrue($this->enabled($id));
    }

    public function test_a_disconnected_account_is_not_reported_as_switched_off(): void
    {
        [$id, $invoice] = $this->billed();
        DB::table('binance_accounts')->where('id', $id)->update(['enabled' => 0, 'deleted_at' => now()]);

        $this->pay($invoice);

        Mail::assertSent(InvoicePaidNotice::class, fn ($m) => $m->stillOff === null);
    }
}
