<?php

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * "A customer says an unplaced crypto payment is theirs — please check" — to
 * the team (2026-12-19).
 *
 * Sent when a customer pastes the transaction ID of a payment their invoice
 * was never matched to as a possible owner (TronPaymentClaims::hold). A
 * transaction ID is public on any explorer, so it is not proof; nothing is
 * settled until a person places the payment by hand or turns the claim down.
 * Once per claim.
 */
class PaymentClaimHeldNotice extends PixelMail
{
    public function __construct(
        public string $amount,
        public string $asset,
        public string $network,
        public string $txHash,
        public string $receivedAt,
        public string $claimantName,
        public string $claimantEmail,
        public int $claimantInvoiceId,
        public string $claimantPeriod,
        public string $invoiceAmount,
        public string $claimedAt,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine(
            "Payment claim to check: {$this->amount} {$this->asset} claimed by {$this->claimantName}"
        ));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.team-payment-claim-held', with: [
            'reviewUrl' => self::siteUrl('/admin/tron-transfers?status=claimed'),
        ]);
    }
}
