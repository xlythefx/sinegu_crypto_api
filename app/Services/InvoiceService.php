<?php

namespace App\Services;

use App\Models\BinanceAccount;
use App\Http\Controllers\AdminInsightsController;
use App\Models\Invoice;
use App\Services\Billing\InvoiceMonthReturn;
use App\Services\Billing\PaymentNotifier;
use App\Services\Exchanges\ExchangeSchema;
use App\Services\Pnl\BinancePnlSource;
use App\Services\Pnl\PnlSource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The one place invoices are generated and settled. `generateForAccount` is the
 * reusable core the admin sandbox calls now and the monthly scheduler will call
 * later; `settle` is the single settlement path that manual admin action calls
 * now and the Stripe/Coinsbuy webhooks + auto-charge will call later.
 */
class InvoiceService
{
    public function __construct(
        private BinancePnlSource $binance,
        private EngineCache $engineCache,
        private PaymentNotifier $payments,
        private InvoiceMonthReturn $monthReturn,
    ) {}

    private function sourceFor(string $exchange): PnlSource
    {
        return match ($exchange) {
            'binance' => $this->binance,
            // 'bybit' => $this->bybit,  'mexc' => $this->mexc,  (adapters land with those tables)
            default => throw new \InvalidArgumentException("No P&L source for exchange '{$exchange}' yet."),
        };
    }

    /**
     * Why this account must never be invoiced, or null when it may be.
     *
     * The MASTER account is the house's own trading (2026-09-25, owner's
     * decision): it publishes the track record, it pays nobody a fee. Checked
     * here, in the one place invoices are made, so the admin screen today and
     * the monthly scheduler later cannot disagree about it. Invoice-scenario
     * scratch accounts (`SBXINV-`) are exempt — the runner may be pointed at
     * any user, the master included, and never bills anyone real.
     *
     * `$sandbox` (2026-09-30, owner's request) lifts the master rule for Admin →
     * Sandbox → Invoice Testing ONLY, so a real payment can be rehearsed on the
     * house's own account. It is an explicit opt-in per request, never a
     * default: the monthly run and every other caller still refuse the master.
     * The other half of making that safe is engine:mark-overdue, which never
     * disables a master's account — a test invoice left unpaid must not stop
     * the house trading.
     */
    public static function notInvoiceableReason(BinanceAccount $account, bool $sandbox = false): ?string
    {
        if ($sandbox || str_starts_with((string) $account->api_key, 'SBXINV-')) {
            return null;
        }
        $type = DB::table('user_credentials')->where('uni_id', $account->uni_id)->value('type');

        return $type === 'master' ? 'The master account is never invoiced.' : null;
    }

    /**
     * Compute and upsert one invoice for an account + month. Idempotent per
     * (exchange, account, month): regenerating updates the existing row.
     *
     * @param  array{realized: float, unrealized: float}  $rates  fee percentages (e.g. 20, 0)
     *
     * @throws \DomainException for an account that is never invoiced
     */
    public function generateForAccount(
        BinanceAccount $account,
        string $monthYear,
        array $rates,
        string $exchange = 'binance',
        bool $sandbox = false
    ): Invoice {
        if ($reason = self::notInvoiceableReason($account, $sandbox)) {
            throw new \DomainException($reason);
        }

        $attributes = $this->computeForAccount($account, $monthYear, $rates, $exchange);
        // Regenerating from P&L replaces a manual fee on an unpaid row, so the
        // row must stop claiming it was typed by hand.
        $attributes['fee_source'] = 'pnl';
        // The month's return, the one way every page computes it — stored on
        // the row so the printed invoice restates it (InvoiceMonthReturn).
        $attributes['period_return_pct'] = $this->monthReturn->for((int) $account->id, $exchange, $monthYear);

        $key = ['exchange' => $exchange, 'account_id' => $account->id, 'month_year' => $monthYear];
        $existing = Invoice::where($key)->first();

        // Regenerating a month refreshes the figures but must never wipe a real
        // payment — a paid row keeps its status and its provenance. A $0 month
        // is stored 'paid' too, but nobody paid it: with a fee now, it is owed.
        if ($existing && $existing->status === 'paid' && $existing->feeCents() > 0) {
            // Paid in full, so no part of it may move to the next bill.
            $attributes['total_fee'] = $attributes['carried_out'] ?? $attributes['total_fee'];
            $attributes['carried_out'] = null;
        } else {
            $attributes['status'] = $attributes['total_fee'] > 0 ? 'pending' : 'paid';
        }

        // A bill made late, for a month whose 4th has passed, leaves 3 days to
        // pay instead of being born overdue (the user, 2026-12-29). One that
        // was already owed keeps its date: making it again is no extension.
        $attributes['due_date'] = $existing && $existing->feeCents() > 0 && $existing->due_date
            ? $existing->due_date->toDateString()
            : self::manualDueDate($monthYear)->toDateString();

        $invoice = Invoice::updateOrCreate($key, $attributes);
        if ($existing) {
            $this->releasePause($existing);
        }

        return $invoice;
    }

    /**
     * Create (or replace an unpaid) invoice for an account + month whose fee
     * an admin TYPED rather than one computed from P&L — a one-off charge, or
     * a real payment test at a chosen amount.
     *
     * It is still the month's invoice: the performance figures and the HWM
     * are computed exactly as generateForAccount would, so next month's
     * invoice chains from the same watermark either way. Only the fee differs
     * — total_fee is the typed amount, the realized/unrealized split is zero
     * (a split that does not add up to the total would be a second, divergent
     * statement of what is owed), and fee_source says so.
     *
     * Due on the 4th of the month after the billing month — the same due
     * date as the monthly run (owner, 2026-10-02). When that 4th has already
     * passed (an invoice issued late), it is due 3 days from TODAY instead:
     * a past due date would be born overdue, and engine:mark-overdue would
     * disable the account the same night.
     *
     * @throws \DomainException for an account that is never invoiced, or when
     *                          that month's invoice is already paid
     */
    public function generateManual(
        BinanceAccount $account,
        string $monthYear,
        float $amount,
        string $exchange = 'binance',
        bool $sandbox = false
    ): Invoice {
        if ($reason = self::notInvoiceableReason($account, $sandbox)) {
            throw new \DomainException($reason);
        }

        $key = ['exchange' => $exchange, 'account_id' => $account->id, 'month_year' => $monthYear];
        $existing = Invoice::where($key)->first();
        // A zero-fee month is stored 'paid' by generateForAccount with nothing
        // collected, so only a paid row that actually charged something is final.
        if ($existing && $existing->isPaid() && $existing->feeCents() > 0) {
            throw new \DomainException('That month\'s invoice for this account is already paid.');
        }

        // The person's own open-profit rate decides the mark (applyHighWaterMark);
        // the fee figures it produces are replaced by the typed one below.
        $openRate = DB::table('user_credentials')->where('uni_id', $account->uni_id)->value('unrealized_percentage');
        $attributes = $this->computeForAccount($account, $monthYear, [
            'realized' => 0,
            'unrealized' => (float) ($openRate ?? \App\Models\UserCredential::DEFAULT_UNREALIZED_PERCENTAGE),
        ], $exchange);

        $invoice = Invoice::updateOrCreate($key, array_merge($attributes, [
            'period_return_pct' => $this->monthReturn->for((int) $account->id, $exchange, $monthYear),
            'fee_realized' => 0,
            'fee_unrealized' => 0,
            'total_fee' => round($amount, 2),
            // Exactly the typed amount, so small fees from earlier months are
            // not in it: they keep waiting for the next month's bill.
            'carried_out' => $attributes['carried_in'],
            'fee_source' => 'manual',
            'status' => 'pending',
            'due_date' => self::manualDueDate($monthYear)->toDateString(),
        ]));
        if ($existing) {
            $this->releasePause($existing);
        }

        return $invoice;
    }

    /** When a bill made TODAY for that month is due: the billing 4th, or today + 3 once it has passed. */
    public static function manualDueDate(string $monthYear): Carbon
    {
        $fourth = Carbon::createFromFormat('!Y-m', $monthYear)->addMonthNoOverflow()->startOfMonth()->addDays(3);

        return $fourth->lt(today()) ? today()->addDays(3) : $fourth;
    }

    /**
     * The invoice figures for an account + month, WITHOUT writing anything —
     * the one place the fee math lives. `generateForAccount` persists it; the
     * admin Money tab's "Future invoice" forecast (AdminInsights::forecast)
     * reads it for the running month, so a forecast can never drift from the
     * invoice the customer is eventually sent.
     *
     * @param  array{realized: float, unrealized: float}  $rates
     * @return array<string, mixed>  the invoice row's attributes (no key, no status)
     */
    public function computeForAccount(
        object $account,
        string $monthYear,
        array $rates,
        string $exchange = 'binance'
    ): array {
        // '!Y-m', never 'Y-m': without the '!' PHP fills the missing day from
        // TODAY, so parsing '2026-06' on the 31st overflows to 2026-07-01 and
        // the invoice would bill the wrong month's trades.
        $period = Carbon::createFromFormat('!Y-m', $monthYear);
        $monthStart = $period->copy()->startOfMonth();
        $monthEnd = $period->copy()->endOfMonth();

        $snap = $this->sourceFor($exchange)->periodSnapshot($account, $monthStart, $monthEnd);
        $equityEnd = $snap['balance'] + $snap['unrealized'];

        $prior = Invoice::forExchange($exchange)
            ->where('account_id', $account->id)
            ->where('month_year', '<', $monthYear)
            ->orderByDesc('month_year')
            ->first();
        $isFirst = ! $prior;

        // The mark as it stood when the month BEGAN: last month's closing mark,
        // or — first invoice — the capital the account held on the 1st.
        $hwmBefore = $isFirst
            ? (float) $account->initial_deposit + $snap['flowBefore']
            : (float) $prior->hwm_after;

        $hwm = self::applyHighWaterMark(
            $hwmBefore,
            $equityEnd,
            $snap['capitalFlow'],
            $snap['flowAfter'],
            $snap['realized'],
            $snap['unrealized'],
            $rates,
        );
        // Due the 4th of the following month (owner, 2026-10-01): invoiced the
        // 1st, reminded the 2nd and 3rd, paused on the 4th if still unpaid.
        $dueDate = $period->copy()->addMonthNoOverflow()->startOfMonth()->addDays(3);

        return [
            'user_id' => $account->uni_id,
            'api_key' => $account->api_key,
            'equity_start' => $hwmBefore,
            'equity_end' => $equityEnd,
            'realized_pnl' => $snap['realized'],
            // The same closes before exchange fees, and the fees between the
            // two, so the invoice can show "+189.70 before, −69.52 fees" from
            // its own row. Fees are derived, so the three always add up.
            'realized_pnl_gross' => isset($snap['realizedGross']) ? $snap['realizedGross'] : null,
            'exchange_fees' => isset($snap['realizedGross']) ? $snap['realizedGross'] - $snap['realized'] : null,
            'unrealized_pnl' => $snap['unrealized'],
            'deposit_amount' => $snap['adjustedDeposit'],
            'adjusted_equity' => $equityEnd,
            'capital_flow' => $snap['capitalFlow'],
            'hwm_before' => $hwmBefore,
            'due_date' => $dueDate->toDateString(),
        ] + self::withMinimum($hwm['total_fee'], (float) $prior?->carried_out) + $hwm;
    }

    /**
     * The smallest bill (`payments.min_invoice_usd`, $10; 0 = off): a month's
     * fee plus what is still waiting from earlier months is billed once the
     * two together reach it. Under it the month is a $0 invoice, and the whole
     * amount moves on. So a customer pays the same money in fewer payments,
     * and a small fee can never pause anyone.
     *
     * Always worked out from the month BEFORE's row, so making a month again
     * never adds the amount twice.
     *
     * @return array{total_fee: float, carried_in: ?float, carried_out: ?float}
     */
    public static function withMinimum(float $fee, float $waiting): array
    {
        $due = round($fee + $waiting, 8);
        $small = $due > 0 && round($due, 2) < (float) config('payments.min_invoice_usd', 0);

        return [
            'total_fee' => $small ? 0.0 : $due,
            'carried_in' => $waiting > 0 ? $waiting : null,
            'carried_out' => $small ? $due : null,
        ];
    }

    /**
     * The high-water-mark rule, pure — the ONE definition, used by
     * computeForAccount and by any correction re-run on an invoice's stored
     * figures.
     *
     * A fee is charged only while the account stands above its previous high
     * point, and money the customer adds or takes out is neither profit nor
     * loss (2026-11-08). Until then the test compared the raw balance with
     * the mark: a withdrawal read as a trading loss, so a winning month with
     * a withdrawal was billed nothing (October 2026: +120.18 closed, 254.99
     * withdrawn, $0 invoice), and a deposit read as a gain that could open
     * billing on a losing month.
     *
     * So the balance is first put back to what it would be had no money
     * moved since the month began ("performance equity"): less every deposit,
     * plus every withdrawal, from the 1st up to the moment the balance was
     * read — the run reads it on the 1st, so a transfer made that morning is
     * already in it. The closing mark is then carried into the money the
     * account holds at month END: the month's own transfers move the mark
     * with them (5,000 withdrawn lowers it by 5,000), so next month is
     * measured against the same money, never against cash that has left.
     *
     * OPEN PROFIT that is not billed is left out of the comparison on both
     * sides (the user, 2026-12-28): it neither opens billing nor raises the
     * mark. Until then a trade open on the 1st raised the mark by its profit,
     * so when it closed the account stood AT its mark and that profit was
     * never billed (100 closed + 200 open, then the 200 closes: 20 billed
     * instead of 60). An open LOSS still counts. Someone whose own rate bills
     * open profit has paid for it, so for them it counts as before.
     *
     * The fee itself is unchanged: rate × the month's realized profit (and
     * rate × open profit), whenever the account is above its mark.
     *
     * @param  float  $hwmBefore    the mark when the month began
     * @param  float  $equityNow    balance + open P&L, as read now
     * @param  float  $flowInMonth  net deposits − withdrawals inside the month
     * @param  float  $flowAfter    net deposits − withdrawals after it ended, before the read
     * @param  array{realized?: float, unrealized?: float}  $rates  fee percentages (e.g. 20, 0)
     * @return array{performance_equity: float, open_profit_set_aside: ?float, hwm_after: float, new_realized_profit: float, new_unrealized_profit: float, fee_realized: float, fee_unrealized: float, total_fee: float}
     */
    public static function applyHighWaterMark(
        float $hwmBefore,
        float $equityNow,
        float $flowInMonth,
        float $flowAfter,
        float $realized,
        float $unrealized,
        array $rates
    ): array {
        $realizedRate = (float) ($rates['realized'] ?? \App\Models\UserCredential::DEFAULT_REALIZED_PERCENTAGE) / 100;
        $unrealizedRate = (float) ($rates['unrealized'] ?? \App\Models\UserCredential::DEFAULT_UNREALIZED_PERCENTAGE) / 100;

        $setAside = self::openProfitSetAside($unrealized, $unrealizedRate);
        $performanceEquity = $equityNow - (float) $setAside - $flowInMonth - $flowAfter;

        // Fee-eligible profit for the period.
        $newRealizedProfit = max(0, $realized);
        $newUnrealizedProfit = max(0, $unrealized);

        // Charge only when the account, money moved aside, is above its mark.
        $chargeable = $performanceEquity > $hwmBefore;
        $feeRealized = $chargeable ? $newRealizedProfit * $realizedRate : 0.0;
        $feeUnrealized = $chargeable ? $newUnrealizedProfit * $unrealizedRate : 0.0;

        return [
            'performance_equity' => $performanceEquity,
            'open_profit_set_aside' => $setAside,
            'hwm_after' => max($hwmBefore, $performanceEquity) + $flowInMonth,
            'new_realized_profit' => $newRealizedProfit,
            'new_unrealized_profit' => $newUnrealizedProfit,
            'fee_realized' => $feeRealized,
            'fee_unrealized' => $feeUnrealized,
            'total_fee' => round($feeRealized + $feeUnrealized, 8),
        ];
    }

    /**
     * Open profit the high-water mark ignores because nobody is billed for it;
     * null when this person's rate does bill it, so it counts. Shared with the
     * dashboards' own mark, so they never show a peak the invoice does not use.
     */
    public static function openProfitSetAside(float $unrealized, float $unrealizedRate): ?float
    {
        return $unrealizedRate > 0 ? null : max(0.0, $unrealized);
    }

    /** Whether a P&L source exists for this exchange yet — keep in step with sourceFor(). */
    public static function canInvoice(string $exchange): bool
    {
        return $exchange === 'binance';
    }

    /**
     * Shape a full set of invoices for the frontend. "First invoice" is the
     * earliest month per (exchange, account) within the set — so index endpoints
     * that load the complete relevant set compute it without a query per row.
     */
    public function mapList($invoices): array
    {
        $firstMonth = [];
        foreach ($invoices as $inv) {
            $k = $inv->exchange.'|'.$inv->account_id;
            if (! isset($firstMonth[$k]) || $inv->month_year < $firstMonth[$k]) {
                $firstMonth[$k] = $inv->month_year;
            }
        }

        return $invoices->map(function ($inv) use ($firstMonth) {
            $k = $inv->exchange.'|'.$inv->account_id;

            return $inv->toApiArray($inv->account?->name, $inv->month_year === $firstMonth[$k]);
        })->values()->all();
    }

    /** Whether an invoice is the account's earliest (single-row lookups). */
    public function isFirstInvoice(Invoice $invoice): bool
    {
        return ! Invoice::forExchange($invoice->exchange)
            ->where('account_id', $invoice->account_id)
            ->where('month_year', '<', $invoice->month_year)
            ->exists();
    }

    /**
     * End the billing pause when its debt is gone WITHOUT being paid: the
     * overdue invoice was deleted, set to $0, or replaced by a new one that is
     * not due yet (2026-12-28). Until then the account stayed switched off,
     * and because nothing was owed any more it also left the exits-only list
     * (Invoice::pausedAccountIds), so the bot never closed its open positions.
     *
     * Call it AFTER the change, with the invoice as it stood BEFORE it.
     * Paying is settle()'s job, not this.
     *
     * @return bool  true if this switched the account back on
     */
    public function releasePause(Invoice $was): bool
    {
        // Switched off by an admin, not by the pause: not ours to switch on.
        if (! self::billingPaused($was)) {
            return false;
        }
        $exchange = (string) ($was->exchange ?: 'binance');
        if (! $was->account_id || ! ExchangeSchema::isSupported($exchange)) {
            return false;
        }
        if ($this->passPauseOn($was, $exchange)) {
            return false;
        }

        // This pause is over: if the row survived (a new fee), a later
        // switch-off by an admin must not be read as ours.
        Invoice::whereKey($was->getKey())->update(['paused_account' => null]);

        $on = ExchangeSchema::for($exchange)->accountQuery()
            ->whereKey($was->account_id)
            ->where('enabled', 0)
            ->update(['enabled' => 1]);
        if ($on > 0) {
            $this->engineCache->refreshAccounts();
        }

        return $on > 0;
    }

    /**
     * Whether the BILLING pause is what holds this unpaid invoice's account
     * off — the one test both ways out of a pause use (settle, releasePause).
     *
     * `paused_account` false = the account was already off when the pause ran,
     * or an admin has used its switch since (AdminApiKeyController): theirs.
     * NULL on an overdue row = older than the column, read as ours.
     */
    public static function billingPaused(Invoice $invoice): bool
    {
        if ($invoice->status === 'paid') {
            return false;
        }

        return $invoice->paused_account
            ?? in_array($invoice->status, ['overdue', 'failed'], true);
    }

    /**
     * Another past-due invoice on the same account still holds the pause? Then
     * it takes it over, so clearing THAT one switches the account back on.
     * Without the hand-over it would read as switched off by an admin.
     */
    private function passPauseOn(Invoice $cleared, string $exchange): bool
    {
        $owed = Invoice::query()
            ->where('exchange', $exchange)
            ->where('account_id', $cleared->account_id)
            ->whereKeyNot($cleared->getKey())
            ->unpaidPastDue();

        // The row itself counts too when it survived the change (a new fee).
        $itself = Invoice::whereKey($cleared->getKey())->unpaidPastDue()->exists();
        if (! $itself && ! (clone $owed)->exists()) {
            return false;
        }
        $owed->update(['paused_account' => true]);

        return true;
    }

    /**
     * Mark an invoice paid — idempotently. Locks the row, no-ops if already paid,
     * flips status, records who took the money, and ends the billing pause on
     * the owning account. An account the TEAM switched off by hand stays off
     * (the user, 2026-12-28) and the team is told so. HWM already lives on the row from generation, so nothing else
     * recomputes.
     *
     * Every parameter after the invoice is optional, so the admin manual path
     * (`settle($invoice, 'manual')`) is unchanged. The lock + already-paid
     * short-circuit still runs first, so a replayed webhook returns false and
     * cannot overwrite the provenance: the FIRST successful settlement owns it.
     *
     * A settlement is ANNOUNCED (2026-11-11, `Billing\PaymentNotifier`):
     * the customer's thank-you, the team's "invoice paid" and the admin
     * Telegram line, once, after the commit, and only by the call that did the
     * settling. `$notify = false` is the rehearsal opt-out (Admin → Sandbox,
     * the scenario runner); $0 invoices and `SBXINV-` rows are never announced.
     *
     * @param  string       $method     'manual' | 'stripe' | 'coinsbuy' | 'tron'
     * @param  string|null  $reference  provider handle (cs_… / Coinsbuy deposit id / tx hash)
     * @param  float|null   $paid       amount actually received; defaults to total_fee
     * @param  array{paid_by?: string|null, manual_method?: string|null, payment_note?: string|null}  $record
     *   a payment marked by an ADMIN (2026-11-11): who, how the money came and
     *   their note — written in the same transaction, so the notices carry it.
     * @return bool  true if this call did the settling, false if already settled
     */
    public function settle(
        Invoice $invoice,
        string $method = 'manual',
        ?string $reference = null,
        ?float $paid = null,
        bool $notify = true,
        array $record = [],
    ): bool {
        // Set inside the transaction: trading was switched off for this invoice
        // and settling it switched it back on — the thank-you says so.
        $wasPaused = false;
        // Why the account is still off after this payment, or null when it is
        // on: 'team' = switched off by hand, 'owing' = another overdue invoice.
        $stillOff = null;

        $settled = DB::transaction(function () use ($invoice, $method, $reference, $paid, $record, &$wasPaused, &$stillOff) {
            $locked = Invoice::whereKey($invoice->getKey())->lockForUpdate()->first();
            if (! $locked || $locked->status === 'paid') {
                return false;
            }
            $pausedByBilling = self::billingPaused($locked);

            $locked->status = 'paid';
            $locked->paid_at = now();
            $locked->payment_provider = $method;
            $locked->payment_reference = $reference;
            $locked->paid_amount = $paid ?? $locked->feeCents() / 100;
            $locked->paid_by = $record['paid_by'] ?? null;
            $locked->manual_method = $record['manual_method'] ?? null;
            $locked->payment_note = $record['payment_note'] ?? null;
            $locked->save();

            // Paying ends the billing pause — and only that. Not while another
            // invoice on the account is still overdue, and never on an account
            // the team switched off by hand (until 2026-12-28 any payment
            // switched it on). On the invoice's OWN venue: ids repeat across
            // the per-exchange tables.
            $exchange = (string) ($locked->exchange ?: 'binance');
            if ($locked->account_id && ExchangeSchema::isSupported($exchange)) {
                $off = ExchangeSchema::for($exchange)->accountQuery()
                    ->whereKey($locked->account_id)->where('enabled', 0);

                if ($pausedByBilling && $this->passPauseOn($locked, $exchange)) {
                    $stillOff = (clone $off)->exists() ? 'owing' : null;
                } elseif ($pausedByBilling) {
                    $wasPaused = $off->update(['enabled' => 1]) > 0;
                } elseif ((clone $off)->exists()) {
                    // Not this invoice's pause: another one's, or the team's.
                    $pausedByAnother = Invoice::query()->where('exchange', $exchange)
                        ->where('account_id', $locked->account_id)->whereKeyNot($locked->getKey())
                        ->unpaidPastDue()->get()->contains(fn (Invoice $i) => self::billingPaused($i));
                    $stillOff = $pausedByAnother ? 'owing' : 'team';
                }
            }

            return true;
        });

        // AFTER the commit, never inside it: the engine reloads the moment it
        // is told to, and from inside the transaction it would read the
        // pre-commit rows and cache the account as still disabled — the exact
        // staleness this is meant to remove. Trading resumes on the next signal
        // rather than at the next TTL expiry.
        if ($settled) {
            $this->engineCache->refreshAccounts();
            // The Overview's "Payments received" card is cached for a minute;
            // a payment should be on it the moment it lands.
            Cache::forget(AdminInsightsController::CACHE_PREFIX.'overview');

            if ($notify) {
                $this->payments->paid($invoice->fresh() ?? $invoice, $wasPaused, $stillOff);
            }
        }

        return $settled;
    }
}
