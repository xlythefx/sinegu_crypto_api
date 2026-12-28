<?php

namespace App\Http\Controllers;

use App\Models\BinanceAccount;
use App\Models\Invoice;
use App\Services\Admin\AdminAudit;
use App\Services\Billing\PaymentMethod;
use App\Services\InvoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin invoice management (auth:sanctum + admin middleware): list/inspect,
 * manually generate from an account's P&L, edit, manually settle, and delete.
 * This is the "charge manually first" surface — the sandbox drives generate +
 * mark-paid; live Stripe/Coinsbuy providers arrive in a later phase.
 */
class AdminInvoiceController extends Controller
{
    public function __construct(
        private InvoiceService $invoices,
        private PaymentMethod $methods,
        private AdminAudit $audit,
    ) {}

    /** GET /api/admin/invoices — every invoice + filters + summary. */
    public function index(Request $request): JsonResponse
    {
        $query = Invoice::with('account');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($exchange = $request->query('exchange')) {
            $query->where('exchange', $exchange);
        }

        $invoices = $query->orderByDesc('month_year')->orderByDesc('id')->get();

        $rows = $this->invoices->mapList($invoices);

        // Attach user name/email for the admin table.
        $users = DB::table('user_credentials')
            ->whereIn('uni_id', $invoices->pluck('user_id')->unique()->all())
            ->get(['uni_id', 'name', 'email'])
            ->keyBy('uni_id');
        $rows = array_map(function ($row) use ($users) {
            $u = $users->get($row['user_id']);
            $row['user_name'] = $u->name ?? null;
            $row['user_email'] = $u->email ?? null;

            return $row;
        }, $rows);

        // Optional free-text search over account/user/formatted id.
        if ($search = trim((string) $request->query('search'))) {
            $needle = mb_strtolower($search);
            $rows = array_values(array_filter($rows, function ($r) use ($needle) {
                return str_contains(mb_strtolower($r['account_name'].' '.$r['formatted_id'].' '
                    .($r['user_name'] ?? '').' '.($r['user_email'] ?? '')), $needle);
            }));
        }

        // A $0 month (a loss, or still under the high-water mark) is stored
        // `paid` but collected nothing and owes nothing: it is neither a paid
        // invoice nor an outstanding one, so it counts as "no fee" on its own
        // (2026-11-11 — "13 paid" read as 13 customers paying, against 9).
        $charged = $invoices->filter(fn (Invoice $i) => $i->feeCents() > 0);
        $paid = $charged->where('status', 'paid');
        $unpaid = $charged->where('status', '!=', 'paid');

        return response()->json([
            'success' => true,
            'invoices' => $rows,
            'summary' => [
                'total_collected' => round((float) $paid->sum('total_fee'), 2),
                'count_total' => $invoices->count(),
                'count_paid' => $paid->count(),
                'count_pending' => $unpaid->count(),
                'count_no_fee' => $invoices->count() - $charged->count(),
                'outstanding_amount' => round((float) $unpaid->sum('total_fee'), 2),
            ],
        ]);
    }

    /** GET /api/admin/invoices/{id}. */
    public function show(int $id): JsonResponse
    {
        $invoice = Invoice::with('account')->find($id);

        if (! $invoice) {
            return $this->notFound();
        }

        $user = DB::table('user_credentials')->where('uni_id', $invoice->user_id)->first(['name', 'email']);

        return response()->json([
            'success' => true,
            'invoice' => $invoice->toApiArray($invoice->account?->name, $this->invoices->isFirstInvoice($invoice)) + [
                // The admin invoice page (/admin/invoices/{id}) is opened straight
                // from a link, so it carries its own customer and payment.
                'user_name' => $user->name ?? null,
                'user_email' => $user->email ?? null,
                // How it was paid (card / crypto / by hand), the reference and,
                // for USDT, the TronScan link — null while unpaid.
                'payment' => $this->methods->details($invoice),
            ],
        ]);
    }

    /**
     * POST /api/admin/invoices/generate
     * Generate invoice(s) for a month from an account's closed P&L. Target a
     * single account (`account_id`, a disconnected one included) or every
     * connected account of a user (`uni_id`).
     */
    public function generate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'uni_id' => ['nullable', 'string', 'exists:user_credentials,uni_id'],
            'account_id' => ['nullable', 'integer', 'exists:binance_accounts,id'],
            'exchange' => ['nullable', 'in:binance,bybit,mexc'],
            'month_year' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'invoice_demo' => ['nullable', 'boolean'],
            // Sent by Admin → Sandbox → Invoice Testing only: lets the master be billed there.
            'sandbox' => ['nullable', 'boolean'],
        ]);
        $sandbox = (bool) ($validated['sandbox'] ?? false);

        $exchange = $validated['exchange'] ?? 'binance';
        if ($exchange !== 'binance') {
            return response()->json([
                'success' => false,
                'error_code' => 'EXCHANGE_UNSUPPORTED',
                'message' => "Invoice generation for '{$exchange}' is not available yet.",
            ], 422);
        }

        if (empty($validated['account_id']) && empty($validated['uni_id'])) {
            return response()->json([
                'success' => false,
                'error_code' => 'TARGET_REQUIRED',
                'message' => 'Provide account_id or uni_id.',
            ], 422);
        }

        // Resolve target accounts.
        if (! empty($validated['account_id'])) {
            // Named one by one, so a disconnected account may be billed: its
            // balance and transfers both stopped at the disconnect, so the
            // month is still measured on figures that belong together.
            $accounts = BinanceAccount::withTrashed()->where('id', $validated['account_id'])->get();
        } else {
            $accounts = BinanceAccount::where('uni_id', $validated['uni_id'])
                ->when(! ($validated['invoice_demo'] ?? true), fn ($q) => $q->where('demo', 0))
                ->get();
        }

        if ($accounts->isEmpty()) {
            return response()->json([
                'success' => false,
                'error_code' => 'NO_ACCOUNTS',
                'message' => 'No matching exchange accounts to invoice.',
            ], 422);
        }

        // The master is never billed (InvoiceService::notInvoiceableReason).
        // Said out loud rather than silently skipped, so an admin who picked
        // the master sees why nothing was made.
        $accounts = $accounts->reject(fn ($a) => InvoiceService::notInvoiceableReason($a, $sandbox) !== null)->values();
        if ($accounts->isEmpty()) {
            return response()->json([
                'success' => false,
                'error_code' => 'NOT_INVOICEABLE',
                'message' => 'The master account is never invoiced.',
            ], 422);
        }

        $created = [];
        foreach ($accounts as $account) {
            $cred = DB::table('user_credentials')->where('uni_id', $account->uni_id)->first();
            $rates = [
                'realized' => (float) ($cred->realized_percentage ?? \App\Models\UserCredential::DEFAULT_REALIZED_PERCENTAGE),
                'unrealized' => (float) ($cred->unrealized_percentage ?? \App\Models\UserCredential::DEFAULT_UNREALIZED_PERCENTAGE),
            ];
            $created[] = $this->invoices->generateForAccount($account, $validated['month_year'], $rates, $exchange, $sandbox);
        }

        $collection = Invoice::with('account')
            ->whereIn('id', array_map(fn ($i) => $i->id, $created))
            ->get();

        return response()->json([
            'success' => true,
            'invoices' => $this->invoices->mapList($collection),
        ], 201);
    }

    /**
     * POST /api/admin/invoices/manual
     * One invoice for ONE account + month at a fee the admin typed
     * (InvoiceService::generateManual). Replaces that month's unpaid invoice
     * if there is one; refuses a paid one. Binance only, like generate —
     * settle() re-enables by binance_accounts id, so an invoice on another
     * venue's account would re-enable the wrong row.
     */
    public function manual(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'account_id' => ['required', 'integer', 'exists:binance_accounts,id'],
            'month_year' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:1000000'],
            // Sent by Admin → Sandbox → Invoice Testing only: lets the master be billed there.
            'sandbox' => ['nullable', 'boolean'],
        ]);
        $sandbox = (bool) ($validated['sandbox'] ?? false);

        // A disconnected account can still owe for a month it traded in.
        $account = BinanceAccount::withTrashed()->findOrFail($validated['account_id']);

        try {
            $invoice = $this->invoices->generateManual($account, $validated['month_year'], (float) $validated['amount'], 'binance', $sandbox);
        } catch (\DomainException $e) {
            // The service refuses for exactly two reasons; the master is the other one.
            $alreadyPaid = InvoiceService::notInvoiceableReason($account, $sandbox) === null;

            return response()->json([
                'success' => false,
                'error_code' => $alreadyPaid ? 'INVOICE_ALREADY_PAID' : 'NOT_INVOICEABLE',
                'message' => $e->getMessage(),
            ], $alreadyPaid ? 409 : 422);
        }

        $collection = Invoice::with('account')->whereKey($invoice->id)->get();

        return response()->json([
            'success' => true,
            'invoices' => $this->invoices->mapList($collection),
        ], 201);
    }

    /**
     * PUT /api/admin/invoices/{id}
     * Edit total_fee and/or status. Setting status → paid runs the single
     * settlement path (idempotent mark-paid + re-enable account).
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'total_fee' => ['nullable', 'numeric', 'min:0'],
            'status' => ['nullable', 'in:pending,paid,failed,overdue'],
            // Admin → Sandbox → Invoice Testing marks its rehearsal invoices
            // paid through this same route; it sends sandbox: true so nobody
            // is thanked for (or told about) a payment that never happened.
            'sandbox' => ['sometimes', 'boolean'],
            // Marking paid BY HAND says how the money came and why (2026-11-11
            // — "we don't know how it was paid"). Required for a real invoice;
            // a sandbox rehearsal is exempt.
            'method' => ['nullable', Rule::in(PaymentMethod::MANUAL_METHODS)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $invoice = Invoice::find($id);
        if (! $invoice) {
            return $this->notFound();
        }

        $sandbox = $request->boolean('sandbox');
        $marksPaid = ($validated['status'] ?? null) === 'paid' && $invoice->status !== 'paid';
        if ($marksPaid && ! $sandbox) {
            $errors = [];
            if (empty($validated['method'])) {
                $errors['method'] = ['Say how the money came: bank transfer, crypto to another wallet, cash or other.'];
            }
            if (mb_strlen(trim((string) ($validated['note'] ?? ''))) < 3) {
                $errors['note'] = ['Add a short note: who paid, where it arrived, any reference.'];
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
        }

        $actor = $request->user()->uni_id;
        $label = $this->label($invoice);

        if (array_key_exists('total_fee', $validated) && $validated['total_fee'] !== null
            && round((float) $validated['total_fee'], 2) !== round((float) $invoice->total_fee, 2)) {
            $before = round((float) $invoice->total_fee, 2);
            $was = clone $invoice;
            $invoice->total_fee = $validated['total_fee'];
            // The admin has decided this month's bill, so none of it moves on.
            $invoice->carried_out = null;
            // A $0 month is stored 'paid' though nobody paid it. With a fee it
            // is owed, and never born overdue.
            if ($was->feeCents() <= 0 && $was->status === 'paid' && $was->paid_at === null) {
                $invoice->status = 'pending';
                $invoice->due_date = InvoiceService::manualDueDate((string) $invoice->month_year)->toDateString();
            }
            // Nothing is owed, so nothing is overdue. Raised again later, it is
            // an ordinary unpaid invoice the pause run can see.
            if ($invoice->feeCents() <= 0 && in_array($invoice->status, ['overdue', 'failed'], true)) {
                $invoice->status = 'pending';
            }
            $invoice->save();
            $resumed = $this->invoices->releasePause($was);
            if (! $sandbox) {
                $this->audit->record($actor, $invoice->user_id, 'invoice.fee_changed',
                    \sprintf('Changed %s from $%s to $%s%s', $label, number_format($before, 2), number_format((float) $validated['total_fee'], 2),
                        $resumed ? ', which switched trading back on' : ''),
                    ['invoice_id' => $invoice->id, 'from' => $before, 'to' => round((float) $validated['total_fee'], 2)]);
            }
        }

        if (! empty($validated['status'])) {
            if ($validated['status'] === 'paid') {
                $method = $validated['method'] ?? null;
                $note = trim((string) ($validated['note'] ?? '')) ?: null;
                $settled = $this->invoices->settle($invoice, 'manual', notify: ! $sandbox, record: [
                    'paid_by' => $actor,
                    'manual_method' => $method,
                    'payment_note' => $note,
                ]);
                if ($settled && ! $sandbox) {
                    $this->audit->record($actor, $invoice->user_id, 'invoice.marked_paid',
                        \sprintf('Marked %s paid ($%s): %s', $label, number_format($invoice->feeCents() / 100, 2),
                            PaymentMethod::manualLabel($method)),
                        ['invoice_id' => $invoice->id, 'method' => $method, 'note' => $note]);
                }
            } else {
                $was = clone $invoice;
                $invoice->status = $validated['status'];
                $invoice->save();
                $this->invoices->releasePause($was);
            }
        }

        $invoice->refresh()->load('account');

        return response()->json([
            'success' => true,
            'invoice' => $invoice->toApiArray($invoice->account?->name, $this->invoices->isFirstInvoice($invoice)),
        ]);
    }

    /** DELETE /api/admin/invoices/{id}. */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $invoice = Invoice::find($id);
        if (! $invoice) {
            return $this->notFound();
        }

        $label = $this->label($invoice);
        $fee = $invoice->feeCents() / 100;
        $invoice->delete();
        $resumed = $this->invoices->releasePause($invoice);

        $this->audit->record($request->user()->uni_id, $invoice->user_id, 'invoice.deleted',
            \sprintf('Deleted %s ($%s, %s)%s', $label, number_format($fee, 2), $invoice->status,
                $resumed ? ', which switched trading back on' : ''),
            ['invoice_id' => $id, 'month_year' => $invoice->month_year, 'total_fee' => $fee, 'status' => $invoice->status]);

        return response()->json(['success' => true, 'deleted' => $id]);
    }

    /** "invoice #15 (October 2026)" — how the audit names an invoice. */
    private function label(Invoice $invoice): string
    {
        $period = \Illuminate\Support\Carbon::createFromFormat('!Y-m', (string) $invoice->month_year);

        return "invoice #{$invoice->id} ({$period->format('F Y')})";
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error_code' => 'INVOICE_NOT_FOUND',
            'message' => 'Invoice not found.',
        ], 404);
    }
}
