<?php

namespace App\Services\Billing;

use App\Mail\PaymentReminder;
use App\Models\Invoice;
use App\Services\EngineCache;
use App\Services\Exchanges\ExchangeSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The billing gate's off switch, shared by its two callers:
 *
 * - the engine's schedule on the 4th at the billing hour (EngineInvoiceController::enforce),
 *   which pauses invoices due THAT DAY — the moment the owner chose;
 * - `engine:mark-overdue` nightly at 00:10 UTC, the safety net, which pauses
 *   anything due BEFORE today (an engine that was down on the 4th).
 *
 * Pending invoices with a fee whose due date is on/before the cutoff become
 * 'overdue' and the account they bill is disabled — on the invoice's OWN
 * venue, resolved through ExchangeSchema, because ids repeat across the
 * per-exchange tables and a MEXC invoice must never switch off Binance
 * account #N (InvoiceService::settle turns it back on when paid, and
 * ExchangeAccountController::store refuses to connect around it). Selecting
 * status = 'pending' only makes it exactly-once. The MASTER's account is never
 * disabled (a sandbox rehearsal left unpaid must not stop the house trading);
 * its invoice still goes overdue.
 */
class OverdueEnforcer
{
    public function __construct(
        private EngineCache $engineCache,
        private InvoiceNotifier $notifier,
    ) {}

    /**
     * @return array{overdue: Collection<int, Invoice>, disabled: int, emailed: int}
     */
    public function run(Carbon $dueOnOrBefore, ?string $monthYear = null): array
    {
        $due = Invoice::where('status', 'pending')
            ->where('total_fee', '>', 0)
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<=', $dueOnOrBefore->toDateString())
            ->when($monthYear, fn ($q) => $q->where('month_year', $monthYear))
            ->get();

        $masterUniIds = DB::table('user_credentials')->where('type', 'master')->pluck('uni_id')->all();

        $disabled = 0;
        $emailed = 0;
        $overdue = new Collection;
        foreach ($due as $row) {
            $isMaster = in_array($row->user_id, $masterUniIds, true);
            $invoice = $this->markOverdue($row, ! $isMaster, $disabled);
            if ($invoice === null) {
                continue;   // paid (or cleared) since the list was read
            }
            $overdue->push($invoice);
            if ($isMaster) {
                continue;
            }

            // "Trading is paused — paying switches it back on." Sandbox
            // scratch rows are nobody's real invoice.
            if (! str_starts_with((string) $invoice->api_key, 'SBXINV-')
                && $this->notifier->reminder($invoice, PaymentReminder::STAGE_PAUSED)) {
                $emailed++;
            }
        }

        if ($disabled > 0) {
            $this->engineCache->refreshAccounts();
        }

        return ['overdue' => $overdue, 'disabled' => $disabled, 'emailed' => $emailed];
    }

    /**
     * Mark one invoice overdue and switch its account off, or null when it is
     * no longer owed. The list above was read before the loop and each round
     * sends an email, so an invoice can be PAID in between: writing the old
     * copy back turned a paid invoice overdue and paused a customer who had
     * just paid (found 2026-12-28). Both writes happen under the row lock
     * InvoiceService::settle takes, so a payment lands wholly before this (and
     * is left alone) or wholly after it (and switches the account back on).
     */
    private function markOverdue(Invoice $row, bool $pause, int &$disabled): ?Invoice
    {
        return DB::transaction(function () use ($row, $pause, &$disabled) {
            $invoice = Invoice::whereKey($row->getKey())->lockForUpdate()->first();
            if (! $invoice || $invoice->status !== 'pending' || $invoice->feeCents() <= 0) {
                return null;
            }

            $exchange = (string) ($invoice->exchange ?: 'binance');
            $paused = false;
            if ($pause && $invoice->account_id && ExchangeSchema::isSupported($exchange)) {
                // Did the pause switch it off, now or for another invoice still
                // owed? If not, an admin had, and only an admin switches it on.
                $paused = Invoice::query()
                    ->where('exchange', $exchange)->where('account_id', $invoice->account_id)
                    ->where('paused_account', true)->unpaidPastDue()->exists();
                $accounts = ExchangeSchema::for($exchange)->accountQuery()->whereKey($invoice->account_id);
                $paused = (clone $accounts)->where('enabled', 1)->exists() || $paused;
                $disabled += $accounts->update(['enabled' => 0]);
            }

            $invoice->status = 'overdue';
            $invoice->paused_account = $paused;
            $invoice->save();

            return $invoice;
        });
    }
}
