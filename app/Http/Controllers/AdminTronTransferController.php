<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\PaymentIntent;
use App\Models\TronPaymentClaim;
use App\Models\TronTransfer;
use App\Models\UserCredential;
use App\Services\Payments\PaymentEnvironment;
use App\Services\Payments\TronGateway;
use App\Services\Payments\TronPaymentClaims;
use App\Services\Payments\TronUnits;
use App\Services\Payments\TronWatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin → Crypto Transfers. Every USDT-TRC20 arrival we have seen, and the one
 * action the automatic matcher cannot take: deciding, as a human, which invoice
 * an unplaceable payment belongs to.
 *
 * This screen is not a stopgap. Wrong amounts, payments an hour after the quote
 * expired, someone paying twice, someone paying from a wallet that rounded —
 * these happen with real customers no matter how good the matcher is, and every
 * one of them is money already sitting in our wallet that has to reach the right
 * invoice.
 *
 * Two rules carried over from AdminApiKeyController:
 *   - the eligibility verdict (`attributable` / `attribution_blocked_reason`) is
 *     computed SERVER-SIDE and shipped with each row, so the UI's disabled
 *     buttons and the server's refusal share one definition;
 *   - and it is RE-EVALUATED when the action arrives, never trusted from the row
 *     the admin was looking at — an invoice can be paid another way between the
 *     page loading and the button being pressed.
 */
class AdminTronTransferController extends Controller
{
    private const PER_PAGE_MAX = 500;

    public function __construct(
        private TronWatcher $watcher,
        private PaymentEnvironment $env,
        private \App\Services\Admin\AdminAudit $audit,
    ) {}

    /**
     * GET /api/admin/tron-transfers?network=&status=
     */
    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $networks = $this->visibleNetworks($request);

        // `disputed` is not a transfer status but a filter: transfers with an
        // open "two customers claim it" row (TronPaymentClaims).
        $disputedIds = TronPaymentClaim::openDisputes()->whereIn('network', $networks)
            ->pluck('tron_transfer_id')->unique()->all();

        // `claimed` likewise: transfers a customer has claimed by transaction
        // ID that no invoice was asked about, waiting for a person (held).
        $heldIds = TronPaymentClaim::openHeld()->whereIn('network', $networks)
            ->pluck('tron_transfer_id')->unique()->all();

        $rows = TronTransfer::query()
            ->whereIn('network', $networks)
            ->when($request->query('network'), fn ($q, $n) => $q->where('network', $n))
            ->when($status === 'disputed', fn ($q) => $q->whereIn('id', $disputedIds))
            ->when($status === 'claimed', fn ($q) => $q->whereIn('id', $heldIds))
            ->when($status && ! in_array($status, ['disputed', 'claimed'], true), fn ($q) => $q->where('status', $status))
            ->orderByDesc('block_timestamp')
            ->limit(self::PER_PAGE_MAX)
            ->get();

        $claims = TronPaymentClaim::whereIn('tron_transfer_id', $rows->pluck('id')->all())
            ->orderBy('id')
            ->get()
            ->groupBy('tron_transfer_id');

        $built = $rows->map(fn (TronTransfer $t) => $this->row($t, $claims->get($t->id, collect())->all()))->all();

        // Owners come from the SUGGESTIONS and the CLAIMS, not from the
        // transfers' invoice_id: an unmatched transfer has no invoice yet, and
        // naming the customer a hint points at is the entire value of it.
        $userIds = collect($built)
            ->flatMap(fn (array $row) => array_merge(
                array_column($row['suggestions'], 'user_id'),
                array_column($row['claims'], 'user_id'),
            ))
            ->filter()
            ->unique()
            ->all();

        $owners = UserCredential::whereIn('uni_id', $userIds)
            ->get(['uni_id', 'name', 'email'])
            ->keyBy('uni_id');

        $withOwner = function (array $item) use ($owners) {
            $owner = $owners->get($item['user_id'] ?? '');
            $item['owner'] = $owner === null ? null : [
                'uni_id' => $owner->uni_id,
                'name' => $owner->name,
                'email' => $owner->email,
            ];

            return $item;
        };

        $built = array_map(function (array $row) use ($withOwner) {
            $row['suggestions'] = array_map($withOwner, $row['suggestions']);
            $row['claims'] = array_map($withOwner, $row['claims']);

            return $row;
        }, $built);

        $counts = TronTransfer::selectRaw('status, COUNT(*) as total')
            ->whereIn('network', $networks)
            ->groupBy('status')
            ->pluck('total', 'status');

        return response()->json([
            'success' => true,
            'networks' => $this->networkHealth($networks),
            'counts' => [
                'all' => (int) $counts->sum(),
                'unmatched' => (int) ($counts[TronTransfer::STATUS_UNMATCHED] ?? 0),
                'settled' => (int) ($counts[TronTransfer::STATUS_SETTLED] ?? 0),
                'ignored' => (int) ($counts[TronTransfer::STATUS_IGNORED] ?? 0),
                'rejected' => (int) ($counts[TronTransfer::STATUS_REJECTED] ?? 0),
                'disputed' => count($disputedIds),
                'claimed' => count($heldIds),
            ],
            'transfers' => $built,
        ]);
    }

    /**
     * POST /api/admin/tron-transfers/claims/{claimId}/resolve
     * Body: { note?: string }
     *
     * Close a "two customers claim the same payment" alarm. The fix itself —
     * un-paying one invoice, attributing the payment to the other — is done
     * with the tools that already exist; this records that a human looked and
     * what they decided, and clears the Overview's caution strip.
     */
    public function resolveClaim(Request $request, int $claimId, TronPaymentClaims $claims): JsonResponse
    {
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $claim = TronPaymentClaim::find($claimId);
        if (! $claim) {
            return $this->notFound('CLAIM_NOT_FOUND', 'Claim not found.');
        }
        $held = $claim->outcome === TronPaymentClaim::OUTCOME_HELD;
        if (! $held && $claim->outcome !== TronPaymentClaim::OUTCOME_DISPUTED) {
            return $this->refused('Only a disputed or waiting claim needs resolving.');
        }
        if ($claim->resolved_at !== null) {
            return $this->refused($held ? 'This claim has already been closed.' : 'This dispute has already been resolved.');
        }

        $claims->resolve($claim, $request->user()->uni_id, $data['note'] ?? null);

        // An admin's decision on a customer's payment claim: who, on whom, what.
        $this->audit->record($request->user()->uni_id, $claim->user_id,
            $held ? 'payment.claim_closed' : 'payment.dispute_resolved',
            sprintf('%s a USDT payment claim (%s) for invoice #%d', $held ? 'Closed' : 'Resolved a dispute on', $this->shortHash($claim->tx_hash), $claim->invoice_id),
            ['claim_id' => $claim->id, 'invoice_id' => $claim->invoice_id, 'transfer_id' => $claim->tron_transfer_id, 'note' => $data['note'] ?? null]);

        $transfer = TronTransfer::find($claim->tron_transfer_id);

        return response()->json([
            'success' => true,
            'message' => $held ? 'Claim closed. The invoice stays unpaid.' : 'Dispute marked as resolved.',
            'transfer' => $transfer
                ? $this->row($transfer, TronPaymentClaim::where('tron_transfer_id', $transfer->id)->orderBy('id')->get()->all())
                : null,
        ]);
    }

    /**
     * POST /api/admin/tron-transfers/{id}/attribute
     * Body: { invoice_id: int, accept_amount?: bool }
     *
     * Three refusals, all 422, all re-evaluated here rather than trusted from
     * the row the admin was looking at:
     *   ATTRIBUTION_REFUSED — the transfer or the invoice is no longer eligible;
     *   NETWORK_MISMATCH    — the transfer is on a network the invoice owner's
     *                         role does not pay on (a testnet transfer must never
     *                         settle a customer's real invoice); final;
     *   AMOUNT_MISMATCH     — the amount is outside the watcher's own tolerance.
     *                         Carries expected_usd / received_usdt / difference
     *                         so the page can show them, and is overridden by
     *                         re-posting with `accept_amount: true` — wrong
     *                         amounts are what this screen is for.
     */
    public function attribute(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'invoice_id' => ['required', 'integer'],
            'accept_amount' => ['sometimes', 'boolean'],
        ]);

        $transfer = TronTransfer::find($id);
        if (! $transfer) {
            return $this->notFound('TRANSFER_NOT_FOUND', 'Transfer not found.');
        }

        // Re-evaluated here, not trusted from the listing.
        $blocked = $this->watcher->attributionBlockedReason($transfer);
        if ($blocked !== null) {
            return $this->refused($blocked);
        }

        $invoice = Invoice::find((int) $data['invoice_id']);
        if (! $invoice) {
            return $this->notFound('INVOICE_NOT_FOUND', 'Invoice not found.');
        }
        if ($invoice->isPaid()) {
            return $this->refused('That invoice has already been paid.');
        }

        // Before the intent is touched, so a refusal consumes nothing.
        $refusal = $this->watcher->manualAttributionRefusal(
            $transfer,
            $invoice,
            (bool) ($data['accept_amount'] ?? false),
        );
        if ($refusal !== null) {
            return response()->json(
                ['success' => false, 'error_code' => $refusal['code']] + array_diff_key($refusal, ['code' => true]),
                422,
            );
        }

        // If a reservation for this invoice exists, close it alongside the
        // settlement so its figure is released and it cannot also be matched
        // automatically a minute later.
        $intent = PaymentIntent::forNetwork($transfer->network)
            ->where('invoice_id', $invoice->id)
            ->orderByDesc('id')
            ->first();

        if ($intent !== null && $intent->isOpen()) {
            $this->watcherClaim($intent, $transfer);
        }

        $settled = $this->watcher->attribute(
            $transfer,
            $invoice,
            $intent,
            'admin:'.$request->user()->uni_id,
        );

        // Whoever was waiting on this payment has their answer now.
        TronPaymentClaims::closeHeld($transfer->id, 'admin:'.$request->user()->uni_id,
            sprintf('Payment matched to invoice #%d by hand.', $invoice->id));

        if ($settled) {
            $this->audit->record($request->user()->uni_id, $invoice->user_id, 'invoice.attributed',
                sprintf('Matched a USDT payment (%s) to invoice #%d by hand', $this->shortHash($transfer->tx_hash), $invoice->id),
                ['invoice_id' => $invoice->id, 'transfer_id' => $transfer->id, 'tx_hash' => $transfer->tx_hash]);
        }

        return response()->json([
            'success' => true,
            'settled' => $settled,
            'invoice_id' => $invoice->id,
            'message' => $settled
                ? sprintf('Invoice #%d settled from %s.', $invoice->id, $this->shortHash($transfer->tx_hash))
                : sprintf('Invoice #%d was already paid; the transfer is now recorded against it.', $invoice->id),
            'transfer' => $this->row($transfer->fresh()),
        ]);
    }

    /**
     * POST /api/admin/tron-transfers/{id}/ignore
     * Body: { note?: string }
     *
     * For arrivals that are simply not ours to place — someone else's mistake,
     * a test send, a refunded payment. Keeps them out of the queue without
     * pretending they never happened.
     */
    public function ignore(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $transfer = TronTransfer::find($id);
        if (! $transfer) {
            return $this->notFound('TRANSFER_NOT_FOUND', 'Transfer not found.');
        }
        if ($transfer->isSettled()) {
            return $this->refused('That transfer has already been attributed to an invoice.');
        }

        $transfer->forceFill([
            'status' => TronTransfer::STATUS_IGNORED,
            'note' => $data['note'] ?? null,
            'settled_by' => 'admin:'.$request->user()->uni_id,
        ])->save();

        TronPaymentClaims::closeHeld($transfer->id, 'admin:'.$request->user()->uni_id, 'Payment set aside (ignored).');

        return response()->json([
            'success' => true,
            'message' => 'Transfer marked as ignored.',
            'transfer' => $this->row($transfer->fresh()),
        ]);
    }

    // ---- helpers ---------------------------------------------------------

    private function watcherClaim(PaymentIntent $intent, TronTransfer $transfer): void
    {
        app(\App\Services\Payments\TronIntentService::class)
            ->claim($intent, $transfer->tx_hash, (string) $transfer->value_units);
    }

    /**
     * The networks this viewer sees: every one for a `developer` (they pay on
     * the testnet), and for everyone else only the network CUSTOMERS pay on
     * here — mainnet on prod, Nile on a sandbox box. Two fake-money rehearsal
     * transfers sat in "Needs attention" for months and read as customers'
     * payments to the desk (2026-11-11). Listing only; the actions still
     * re-check every transfer server-side.
     *
     * @return list<string>
     */
    private function visibleNetworks(Request $request): array
    {
        if ($request->user()?->type === 'developer') {
            return array_keys((array) config('payments.tron.networks', []));
        }

        return [$this->env->tronNetworkFor(false)];
    }

    /**
     * @param  list<string>  $names
     * @return list<array<string, mixed>>
     */
    private function networkHealth(array $names): array
    {
        return array_map(function (string $network) {
            $t = $this->env->tron($network);

            return [
                'name' => $network,
                'configured' => $t['configured'],
                'address' => $t['address'] !== '' ? $t['address'] : null,
                'address_valid' => $t['address_valid'],
                'contract_valid' => $t['contract_valid'],
                'label' => $t['label'],
                'last_scan_at' => TronGateway::lastScanAt($network)?->toIso8601String(),
                // The scheduler is load-bearing for money now. A stale scan means
                // payments are arriving and nothing is noticing.
                'scan_stale' => $t['configured'] && TronGateway::scanIsStale($network),
                // The stall a fresh scan can hide: the page budget ran out inside
                // the overlap window, so the cursor is not moving and anything
                // newer is unreachable. Null once a scan makes progress again.
                'budget_exhausted_at' => TronGateway::budgetExhaustedAt($network)?->toIso8601String(),
                'last_transfer_at' => TronTransfer::forNetwork($network)->max('created_at'),
            ];
        }, $names);
    }

    /**
     * One listing row. Owner details are grafted onto the suggestions and
     * claims afterwards by index(), in one query for the whole page rather than
     * one per row.
     *
     * @param  list<TronPaymentClaim>  $claims
     * @return array<string, mixed>
     */
    private function row(TronTransfer $t, array $claims = []): array
    {
        $tron = $this->env->tron($t->network);
        $decimals = (int) $tron['decimals'];
        $units = (string) ($t->value_units ?? '0');
        $blocked = $this->watcher->attributionBlockedReason($t);

        // Only a transfer that could still be placed needs suggestions.
        $suggestions = $blocked === null ? $this->watcher->suggestionsFor($t) : [];

        return [
            'id' => $t->id,
            'network' => $t->network,
            'tx_hash' => $t->tx_hash,
            'explorer_url' => $tron['explorer_tx'].$t->tx_hash,
            'from_address' => $t->from_address,
            'to_address' => $t->to_address,
            'contract_address' => $t->contract_address,
            // Computed here so the UI never re-derives what counts as our token.
            'contract_trusted' => \App\Services\Payments\TronAddress::equals($t->contract_address, $tron['contract']),
            'token_symbol_reported' => $t->token_symbol,
            'amount' => $t->value_units === null ? null : TronUnits::format($units, $decimals),
            'amount_usd' => $t->value_units === null ? null : round(TronUnits::toUsd($units, $decimals), 2),
            'value_raw' => $t->value_raw,
            'block_timestamp' => $t->block_timestamp,
            'seen_at' => $t->created_at?->toIso8601String(),
            'confirmed' => (bool) $t->confirmed,
            'status' => $t->status,
            'reject_reason' => $t->reject_reason,
            'intent_id' => $t->intent_id,
            'invoice_id' => $t->invoice_id,
            'settled_by' => $t->settled_by,
            'settled_at' => $t->settled_at?->toIso8601String(),
            'note' => $t->note,
            'attributable' => $blocked === null,
            'attribution_blocked_reason' => $blocked,
            'suggestions' => $suggestions,
            // Invoices whose pay sheet is asking for this payment's TXID.
            'candidate_invoice_ids' => array_map('intval', (array) ($t->candidate_invoice_ids ?? [])),
            'claims' => array_map(fn (TronPaymentClaim $c) => [
                'id' => $c->id,
                'invoice_id' => $c->invoice_id,
                'user_id' => $c->user_id,
                'outcome' => $c->outcome,
                'against_invoice_id' => $c->against_invoice_id,
                'created_at' => $c->created_at?->toIso8601String(),
                'resolved_at' => $c->resolved_at?->toIso8601String(),
                'resolved_by' => $c->resolved_by,
                'resolution_note' => $c->resolution_note,
            ], $claims),
            'disputed' => collect($claims)->contains(
                fn (TronPaymentClaim $c) => $c->outcome === TronPaymentClaim::OUTCOME_DISPUTED && $c->resolved_at === null
            ),
            // A customer's transaction-ID claim is waiting for a person.
            'held' => collect($claims)->contains(
                fn (TronPaymentClaim $c) => $c->outcome === TronPaymentClaim::OUTCOME_HELD && $c->resolved_at === null
            ),
        ];
    }

    private function shortHash(?string $hash): string
    {
        $hash = (string) $hash;

        return strlen($hash) > 14 ? substr($hash, 0, 8).'…'.substr($hash, -4) : $hash;
    }

    private function notFound(string $code, string $message): JsonResponse
    {
        return response()->json(['success' => false, 'error_code' => $code, 'message' => $message], 404);
    }

    private function refused(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error_code' => 'ATTRIBUTION_REFUSED',
            'message' => $message,
        ], 422);
    }
}
