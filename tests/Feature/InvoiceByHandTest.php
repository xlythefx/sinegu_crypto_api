<?php

namespace Tests\Feature;

use App\Mail\PaymentReminder;
use App\Models\Invoice;
use App\Models\UserCredential;
use App\Services\Billing\OverdueEnforcer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

/**
 * Bills an admin makes by hand (the user, 2026-12-29): one for an OLD month
 * leaves 3 days to pay instead of being born overdue, and a disconnected
 * account can be billed, both from its profit and at a typed fee.
 */
class InvoiceByHandTest extends EngineTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::fake(['127.0.0.1*' => Http::response(['ok' => true])]);
        $this->travelTo('2026-12-29 10:00:00');
        Sanctum::actingAs(UserCredential::query()->find($this->makeUser(['type' => 'admin'])));
    }

    /** An account that closed +500 in October and stands at a new high. @return array{0:int,1:string} */
    private function october(array $account = []): array
    {
        $user = $this->makeUser(['email' => 'owner@example.com']);
        $id = $this->makeAccount($user, $account + ['balance' => 10500, 'unrealized_pnl' => 0, 'initial_deposit' => 10000]);
        DB::table('binance_pastpositions')->insert([
            'api_key' => DB::table('binance_accounts')->where('id', $id)->value('api_key'),
            'uni_id' => $user, 'symbol' => 'BTCUSDT', 'position_side' => 'LONG', 'position_amt' => 1,
            'entry_price' => 30000, 'exit_price' => 30500, 'realized_pnl' => 500, 'side' => 'SELL',
            'order_id' => 77001, 'closed_at' => '2026-10-15 12:00:00', 'strategy' => 'Test', 'created_at' => now(),
        ]);

        return [$id, $user];
    }

    private function generate(array $body)
    {
        return $this->postJson('/api/admin/invoices/generate', $body + ['month_year' => '2026-10']);
    }

    private function dueDate(): string
    {
        return substr((string) DB::table('invoices')->value('due_date'), 0, 10);
    }

    public function test_an_old_month_billed_from_profit_leaves_three_days_to_pay(): void
    {
        [$id] = $this->october();

        $this->generate(['account_id' => $id])->assertCreated()
            ->assertJsonPath('invoices.0.total_fee', 100)
            ->assertJsonPath('invoices.0.state', 'outstanding');
        $this->assertSame('2027-01-01', $this->dueDate());

        // The nightly sweep leaves the account trading until the 3 days are over.
        $this->artisan('engine:mark-overdue')->assertSuccessful();
        $this->assertSame(1, (int) DB::table('binance_accounts')->where('id', $id)->value('enabled'));

        $this->travelTo('2027-01-02 00:10:00');
        $this->artisan('engine:mark-overdue')->assertSuccessful();
        $this->assertSame(0, (int) DB::table('binance_accounts')->where('id', $id)->value('enabled'));
    }

    public function test_the_month_that_just_ended_is_still_due_on_the_4th(): void
    {
        [$id] = $this->october();
        $this->travelTo('2026-11-01 09:00:00');

        $this->generate(['account_id' => $id])->assertCreated();

        $this->assertSame('2026-11-04', $this->dueDate());
    }

    public function test_making_an_owed_bill_again_does_not_move_its_due_date(): void
    {
        [$id] = $this->october();
        $this->travelTo('2026-11-01 09:00:00');
        $this->generate(['account_id' => $id])->assertCreated();
        $this->travelTo('2026-12-29 10:00:00');

        $this->generate(['account_id' => $id])->assertCreated();

        $this->assertSame('2026-11-04', $this->dueDate(), 'a late payer gets no new 3 days');
    }

    public function test_a_no_fee_month_that_now_owes_gets_the_three_days(): void
    {
        [$id] = $this->october();
        DB::table('binance_accounts')->where('id', $id)->update(['balance' => 9000]);
        $this->travelTo('2026-11-01 09:00:00');
        $this->generate(['account_id' => $id])->assertCreated()->assertJsonPath('invoices.0.state', 'no_fee');
        DB::table('binance_accounts')->where('id', $id)->update(['balance' => 10500]);
        $this->travelTo('2026-12-29 10:00:00');

        $this->generate(['account_id' => $id])->assertCreated()->assertJsonPath('invoices.0.state', 'outstanding');

        $this->assertSame('2027-01-01', $this->dueDate());
    }

    public function test_a_disconnected_account_is_billed_from_its_profit(): void
    {
        [$id, $user] = $this->october(['deleted_at' => '2026-11-10 08:00:00']);

        $this->generate(['account_id' => $id])->assertCreated()
            ->assertJsonPath('invoices.0.total_fee', 100)
            ->assertJsonPath('invoices.0.user_id', $user);
        $this->assertNotNull(DB::table('binance_accounts')->where('id', $id)->value('deleted_at'), 'still disconnected');
    }

    public function test_a_disconnected_account_is_billed_a_typed_fee(): void
    {
        [$id] = $this->october(['deleted_at' => '2026-11-10 08:00:00']);

        $this->postJson('/api/admin/invoices/manual', ['account_id' => $id, 'month_year' => '2026-10', 'amount' => 42])
            ->assertCreated()
            ->assertJsonPath('invoices.0.total_fee', 42)
            ->assertJsonPath('invoices.0.status', 'pending');
        $this->assertSame('2027-01-01', $this->dueDate());
    }

    public function test_billing_a_whole_user_still_leaves_disconnected_accounts_out(): void
    {
        [, $user] = $this->october(['deleted_at' => '2026-11-10 08:00:00']);

        $this->generate(['uni_id' => $user])->assertStatus(422)->assertJsonPath('error_code', 'NO_ACCOUNTS');
    }

    public function test_a_disconnected_master_is_still_refused(): void
    {
        $id = $this->makeAccount($this->makeUser(['type' => 'master']), ['deleted_at' => now()]);

        $this->postJson('/api/admin/invoices/manual', ['account_id' => $id, 'month_year' => '2026-10', 'amount' => 42])
            ->assertStatus(422)->assertJsonPath('error_code', 'NOT_INVOICEABLE');
    }

    public function test_an_unpaid_bill_on_a_disconnected_account_never_claims_trading_was_paused(): void
    {
        [$id] = $this->october(['deleted_at' => '2026-11-10 08:00:00']);
        $this->generate(['account_id' => $id])->assertCreated();
        $this->travelTo('2027-01-02 00:10:00');

        app(OverdueEnforcer::class)->run(now()->subDay());

        $this->assertSame('overdue', Invoice::first()->status);
        Mail::assertSent(PaymentReminder::class, function (PaymentReminder $m) {
            $html = $m->render();

            return $m->disconnected
                && ! str_contains($m->envelope()->subject, 'paused')
                && ! str_contains($html, 'trading switches back on')
                && ! str_contains($html, 'Paused since')
                && str_contains($html, 'connect an exchange account again');
        });
    }

    public function test_a_connected_account_keeps_the_paused_email(): void
    {
        [$id] = $this->october();
        $this->generate(['account_id' => $id])->assertCreated();
        $this->travelTo('2027-01-02 00:10:00');

        app(OverdueEnforcer::class)->run(now()->subDay());

        Mail::assertSent(PaymentReminder::class, fn (PaymentReminder $m) => ! $m->disconnected
            && str_contains($m->envelope()->subject, 'paused')
            && str_contains($m->render(), 'trading switches back on'));
    }
}
