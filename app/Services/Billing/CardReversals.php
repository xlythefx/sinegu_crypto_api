<?php

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Models\PaymentEvent;
use App\Models\RiskAlert;
use App\Services\Alerts\RiskAlerts;
use App\Services\Payments\StripeGateway;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Card money that went BACK: refunds and disputes (the user, 2026-12-28).
 *
 * Read from Stripe every half hour (`payments:check-reversals`), because our
 * webhook endpoint is only subscribed to completed checkouts. Nothing is
 * changed here: the invoice stays paid and the team decides, told once per
 * refund or dispute by the `payment_reversed` alert.
 *
 * The Stripe account is shared with another product, so a reversal counts only
 * when its checkout session carries one of our invoices. Every one looked at
 * is written to `payment_events`, which is what makes it once.
 */
class CardReversals
{
    /** How far back each run reads: enough to survive a long outage. */
    private const LOOKBACK_DAYS = 14;

    /** Refunds that moved no money (yet). Looked at again on the next run. */
    private const NOT_MOVED = ['failed', 'canceled', 'requires_action'];

    public function __construct(private StripeGateway $stripe, private RiskAlerts $alerts) {}

    /** @return int how many were reported now */
    public function check(): int
    {
        if ($this->stripe->mode() !== 'live') {
            return 0;
        }

        $told = 0;
        foreach ($this->stripe->reversalsSince(now()->subDays(self::LOOKBACK_DAYS)) as $r) {
            if (in_array($r['status'], self::NOT_MOVED, true)
                || PaymentEvent::where('provider', 'stripe')->where('event_id', $r['id'])->exists()) {
                continue;
            }
            $session = $r['payment_intent'] ? $this->stripe->sessionForPaymentIntent($r['payment_intent']) : null;
            $ours = ($session['invoice_id'] ?? null) !== null;
            if ($ours && ! $this->tell($r, $session)) {
                continue; // could not be recorded: try again next run
            }
            PaymentEvent::create([
                'provider' => 'stripe',
                'event_id' => $r['id'],
                'external_id' => $session['id'] ?? null,
                'invoice_id' => $session['invoice_id'] ?? null,
                'outcome' => $ours ? $r['kind'] : 'ignored',
                'provider_status' => mb_substr((string) $r['status'], 0, 32),
                'amount' => $r['cents'] / 100,
                'amount_currency' => strtoupper($r['currency']),
                'message' => $ours ? null : 'Not a Pixel Alpha payment.',
                'created_at' => now(),
            ]);
            $told += $ours ? 1 : 0;
        }

        return $told;
    }

    /** @param  array{id: string, invoice_id: int}  $session */
    private function tell(array $r, array $session): bool
    {
        $invoice = Invoice::find($session['invoice_id']);
        $name = $invoice ? trim((string) DB::table('user_credentials')->where('uni_id', $invoice->user_id)->value('name')) : '';
        $whose = $name !== '' ? "{$name}'s" : "A customer's";
        $month = $invoice ? Carbon::createFromFormat('!Y-m', (string) $invoice->month_year)->format('F Y').' ' : '';
        $amount = number_format($r['cents'] / 100, 2).' '.strtoupper($r['currency']);
        $dispute = $r['kind'] === 'dispute';

        $lines = [$dispute
            ? 'The customer asked their bank to take the money back. Stripe holds it until the bank decides.'
            : 'The money went back to the customer\'s card.'];
        if ($dispute && $r['reply_by']) {
            $lines[] = 'Answer it in Stripe by '.Carbon::createFromTimestamp($r['reply_by'], 'UTC')->format('j M Y').', or the bank decides without us.';
        }
        $lines[] = match (true) {
            $invoice === null => 'The invoice it was for no longer exists.',
            $invoice->payment_reference !== $session['id'] => "This payment was not the one that paid the invoice (#{$invoice->id}), so the invoice needs no change.",
            default => "The invoice (#{$invoice->id}) still says paid. If they still owe this money, make them a new bill by hand.",
        };
        if ($r['reason']) {
            $lines[] = 'Reason given: '.str_replace('_', ' ', $r['reason']).'.';
        }
        $lines[] = 'In Stripe: '.$r['id'];

        return $this->alerts->raise(
            RiskAlert::PAYMENT_REVERSED,
            'stripe:'.$r['id'],
            "{$whose} {$month}card payment was ".($dispute ? 'disputed' : 'refunded').": {$amount}",
            $lines,
            telegram: true,
        ) !== null;
    }
}
