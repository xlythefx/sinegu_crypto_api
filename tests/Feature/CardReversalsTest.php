<?php

namespace Tests\Feature;

use App\Mail\RiskAlertNotice;
use App\Models\Invoice;
use App\Models\RiskAlert;
use App\Services\Payments\PaymentEnvironment;
use App\Services\Payments\StripeGateway;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * A card payment refunded or disputed in Stripe alerts the team, Dima included
 * (the user, 2026-12-28). `payments:check-reversals` reads them from Stripe:
 * our webhook only hears about completed checkouts. The Stripe account is
 * shared with another product, so only OUR invoices' payments count.
 */
class CardReversalsTest extends PaymentTestCase
{
    private object $stripe;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-28 10:00:00');
        $this->usePayments(PaymentEnvironment::PRODUCTION, [
            'payments.stripe.require_https_in_live' => false,
            'mail.admin_address' => 'desk@pixel-alpha.test, dima@pixel-alpha.test',
            'mail.trade_alerts' => 'trading@pixel-alpha.test',
            'services.engine.targets.local' => 'http://engine.test',
            'services.engine.admin_secret' => 'engine-admin-token',
        ]);
        Mail::fake();
        Http::fake(['http://engine.test/*' => Http::response(['success' => true])]);

        $user = $this->makeUser(['name' => 'Sam Carter']);
        $this->invoice = $this->makeInvoice($this->makeAccount($user), $user, [
            'month_year' => '2026-11', 'total_fee' => 24.04, 'status' => 'paid', 'paid_at' => now(),
            'payment_provider' => 'stripe', 'payment_reference' => 'cs_live_ours',
        ]);

        $this->stripe = new class(app(PaymentEnvironment::class)) extends StripeGateway
        {
            public array $reversals = [];

            /** payment intent => checkout session */
            public array $sessions = [];

            public int $lookups = 0;

            public ?\Throwable $fails = null;

            public function reversalsSince(Carbon $since): array
            {
                if ($this->fails) {
                    throw $this->fails;
                }

                return $this->reversals;
            }

            public function sessionForPaymentIntent(string $paymentIntent): ?array
            {
                $this->lookups++;

                return $this->sessions[$paymentIntent] ?? null;
            }
        };
        $this->stripe->sessions['pi_ours'] = ['id' => 'cs_live_ours', 'invoice_id' => (int) $this->invoice->id];
        $this->app->instance(StripeGateway::class, $this->stripe);
    }

    private function reversal(array $o = []): array
    {
        return $o + ['id' => 're_1', 'kind' => 'refund', 'status' => 'succeeded', 'cents' => 2404, 'currency' => 'usd',
            'reason' => 'requested_by_customer', 'payment_intent' => 'pi_ours', 'reply_by' => null];
    }

    public function test_a_refund_alerts_the_billing_team_once(): void
    {
        $this->stripe->reversals = [$this->reversal()];

        $this->artisan('payments:check-reversals')->assertSuccessful();
        $this->artisan('payments:check-reversals')->assertSuccessful();

        $alert = RiskAlert::sole();
        $this->assertSame('payment_reversed', $alert->kind);
        $this->assertSame(1, $alert->occurrences);
        $this->assertStringContainsString("Sam Carter's November 2026 card payment was refunded: 24.04 USD", $alert->title);
        Mail::assertSent(RiskAlertNotice::class, 1);
        Mail::assertSent(RiskAlertNotice::class, fn (RiskAlertNotice $m) => $m->hasTo('dima@pixel-alpha.test')
            && $m->hasTo('desk@pixel-alpha.test') && ! $m->hasTo('trading@pixel-alpha.test')
            && str_starts_with($m->envelope()->subject, 'Payment alert:')
            && str_contains($m->render(), 'still says paid')
            && str_contains($m->render(), '/admin/invoices'));
        Http::assertSent(fn ($r) => $r->url() === 'http://engine.test/admin/risk-alert');
        $this->assertSame('paid', $this->invoice->fresh()->status, 'a person decides, the invoice is left alone');
    }

    public function test_a_dispute_names_the_day_to_answer_by(): void
    {
        $this->stripe->reversals = [$this->reversal(['id' => 'du_1', 'kind' => 'dispute', 'status' => 'needs_response',
            'reason' => 'fraudulent', 'reply_by' => Carbon::parse('2027-01-08 23:59:59')->timestamp])];

        $this->artisan('payments:check-reversals')->assertSuccessful();

        $alert = RiskAlert::sole();
        $this->assertStringContainsString('disputed', $alert->title);
        $this->assertStringContainsString('8 Jan 2027', implode(' ', $alert->lines));
    }

    /** The other product on the same Stripe account is not ours to report. */
    public function test_another_products_payment_is_ignored_and_looked_up_once(): void
    {
        $this->stripe->sessions['pi_nexa'] = ['id' => 'cs_live_nexa', 'invoice_id' => null];
        $this->stripe->reversals = [$this->reversal(['payment_intent' => 'pi_nexa']),
            $this->reversal(['id' => 're_2', 'payment_intent' => 'pi_unknown'])];

        $this->artisan('payments:check-reversals')->assertSuccessful();
        $this->artisan('payments:check-reversals')->assertSuccessful();

        $this->assertSame(0, RiskAlert::count());
        $this->assertSame(2, $this->stripe->lookups);
        Mail::assertNothingSent();
    }

    /** A refund that failed moved no money. When it goes through later, it is told then. */
    public function test_a_failed_refund_is_not_reported(): void
    {
        $this->stripe->reversals = [$this->reversal(['status' => 'failed'])];
        $this->artisan('payments:check-reversals')->assertSuccessful();
        $this->assertSame(0, RiskAlert::count());

        $this->stripe->reversals = [$this->reversal()];
        $this->artisan('payments:check-reversals')->assertSuccessful();
        $this->assertSame(1, RiskAlert::count());
    }

    /** The refund of a charge the invoice never used needs nothing more. */
    public function test_refunding_a_charge_the_invoice_did_not_use_says_so(): void
    {
        $this->stripe->sessions['pi_extra'] = ['id' => 'cs_live_extra', 'invoice_id' => (int) $this->invoice->id];
        $this->stripe->reversals = [$this->reversal(['payment_intent' => 'pi_extra'])];

        $this->artisan('payments:check-reversals')->assertSuccessful();

        $this->assertStringContainsString('was not the one that paid the invoice', implode(' ', RiskAlert::sole()->lines));
    }

    public function test_only_live_money_is_checked(): void
    {
        $this->usePayments(PaymentEnvironment::SANDBOX);
        $this->app->forgetInstance(StripeGateway::class);
        $this->app->instance(StripeGateway::class, new class(app(PaymentEnvironment::class)) extends StripeGateway
        {
            public function reversalsSince(Carbon $since): array
            {
                throw new \LogicException('must not be asked');
            }
        });

        $this->artisan('payments:check-reversals')->assertSuccessful();
        $this->assertSame(0, RiskAlert::count());
    }

    /** Stripe not answering for a moment is not an incident: the next run reads the same two weeks. */
    public function test_stripe_not_answering_is_quiet_but_a_refused_key_is_not(): void
    {
        $this->stripe->fails = new \Stripe\Exception\ApiConnectionException('timeout');
        $this->artisan('payments:check-reversals')->assertSuccessful();

        $this->stripe->fails = new \Stripe\Exception\AuthenticationException('bad key');
        $this->artisan('payments:check-reversals')->assertFailed();
    }

    /** The card alert from before (charged, invoice could not use it) now reaches the same people. */
    public function test_the_card_charged_alert_goes_to_the_billing_team_too(): void
    {
        app(\App\Services\Alerts\RiskAlerts::class)->raise(RiskAlert::PAYMENT_PROBLEM, 'stripe:cs_1', 'Sam paid 5.00 USD');

        Mail::assertSent(RiskAlertNotice::class, fn ($m) => $m->hasTo('dima@pixel-alpha.test') && ! $m->hasTo('trading@pixel-alpha.test'));
    }

    public function test_a_trading_alert_still_goes_to_the_trading_list_only(): void
    {
        app(\App\Services\Alerts\RiskAlerts::class)->raise(RiskAlert::KILL_SWITCH, 'x', 'LTC off');

        Mail::assertSent(RiskAlertNotice::class, fn ($m) => $m->hasTo('trading@pixel-alpha.test') && ! $m->hasTo('dima@pixel-alpha.test')
            && str_starts_with($m->envelope()->subject, 'High-risk:'));
    }

    public function test_the_notice_is_on_the_notifications_page_and_cannot_be_switched_off(): void
    {
        $row = collect(\App\Services\Notifications\TeamNotices::all())->firstWhere('slug', 'team-payment-problem');

        $this->assertTrue($row['critical']);
        $this->assertSame(['desk@pixel-alpha.test', 'dima@pixel-alpha.test'], $row['recipients']);
        $this->assertNotNull(\App\Services\Notifications\EmailCatalogue::find('team-payment-problem'));
    }
}
