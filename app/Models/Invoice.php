<?php

namespace App\Models;

use App\Services\Exchanges\ExchangeSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A monthly billing period for one exchange account. One row per
 * (exchange, account, month). HWM is carried on the row itself
 * (hwm_before/hwm_after) so it stays uniform across every exchange.
 */
class Invoice extends Model
{
    protected $table = 'invoices';

    protected $fillable = [
        'user_id', 'account_id', 'exchange', 'api_key', 'month_year',
        'equity_start', 'equity_end', 'realized_pnl', 'realized_pnl_gross', 'exchange_fees',
        'unrealized_pnl', 'deposit_amount', 'adjusted_equity', 'capital_flow', 'performance_equity',
        'open_profit_set_aside', 'period_return_pct',
        'hwm_before', 'hwm_after', 'new_realized_profit', 'new_unrealized_profit',
        'fee_realized', 'fee_unrealized', 'carried_in', 'carried_out', 'total_fee', 'fee_source', 'status', 'paused_account', 'due_date',
        'paid_at', 'payment_provider', 'payment_reference', 'paid_amount',
        'paid_by', 'manual_method', 'payment_note',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'paused_account' => 'boolean',
            'invoice_sent_at' => 'datetime',
            'paid_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * The amount to charge, in minor units — the single source of truth every
     * payment path uses: what we send the provider, what the webhooks verify
     * against, and what toApiArray() publishes.
     *
     * Deliberately not `(int) round((float) $total_fee * 100)`: total_fee is
     * decimal(20,8) and arrives from PDO as a string, and that expression
     * returns 1234 for '12.34500000' because the double is 12.34499999….
     * bcmath keeps it exact (the extension is in the VPS provision list).
     */
    public function feeCents(): int
    {
        $fee = (string) ($this->total_fee ?? '0');
        if ($fee === '' || ! is_numeric($fee)) {
            return 0;
        }

        // Half-up at the cent, without ever touching binary floating point.
        $scaled = bcmul($fee, '100', 8);
        $rounded = bccomp($scaled, '0', 8) >= 0
            ? bcadd($scaled, '0.5', 0)
            : bcsub($scaled, '0.5', 0);

        return (int) $rounded;
    }

    public function scopeForExchange($query, string $exchange)
    {
        return $query->where('exchange', $exchange);
    }

    public function scopeForUser($query, string $uniId)
    {
        return $query->where('user_id', $uniId);
    }

    /**
     * Unpaid money past its due date — the state that pauses an account. One
     * rule, read three ways like ReferralService::statusesFor reads it: a
     * 'pending' row whose due date has passed, or a row already marked
     * 'overdue' / 'failed' by the sweep. A $0 row never counts — nothing is
     * owed on it.
     */
    public function scopeUnpaidPastDue($query)
    {
        return $query
            ->where('total_fee', '>', 0)
            ->where(function ($q) {
                $q->where(function ($qq) {
                    $qq->where('status', 'pending')
                        ->whereNotNull('due_date')
                        ->whereDate('due_date', '<', today());
                })->orWhereIn('status', ['overdue', 'failed']);
            });
    }

    /**
     * Ids of the accounts on one venue that are PAUSED for non-payment: the
     * accounts an unpaid-past-due invoice bills, which is exactly what
     * OverdueEnforcer switches off. A pause stops new trades, never the exits
     * of positions already open (owner, 2026-11-25), so the engine's account
     * list carries these as exits-only (EngineController::accounts) and Admin
     * → Open positions may close them. Scenario scratch rows (`SBXINV-`) are
     * nobody's real invoice.
     *
     * @return list<int>
     */
    public static function pausedAccountIds(string $exchange): array
    {
        return static::query()
            ->where(function ($q) use ($exchange) {
                $q->where('exchange', $exchange);
                if ($exchange === 'binance') {
                    $q->orWhereNull('exchange');
                }
            })
            ->unpaidPastDue()
            ->whereNotNull('account_id')
            ->where(function ($q) {
                $q->whereNull('api_key')->orWhere('api_key', 'not like', 'SBXINV-%');
            })
            ->distinct()
            ->pluck('account_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * The invoice that keeps this user from connecting or reconnecting an
     * exchange account, or null when nothing blocks them.
     *
     * The two exemptions are OverdueEnforcer's own, so the gate on the way in
     * and the off switch agree: the MASTER is never paused (a sandbox
     * rehearsal left unpaid must not stop the house trading), and a scenario
     * scratch row (`SBXINV-`) is nobody's real invoice. Oldest due first, so
     * the message names the one that has been owed longest.
     */
    public static function blockingFor(string $uniId): ?self
    {
        $type = DB::table('user_credentials')->where('uni_id', $uniId)->value('type');
        if ($type === 'master') {
            return null;
        }

        return static::query()
            ->forUser($uniId)
            ->unpaidPastDue()
            ->where(function ($q) {
                $q->whereNull('api_key')->orWhere('api_key', 'not like', 'SBXINV-%');
            })
            ->orderBy('due_date')
            ->orderBy('id')
            ->first();
    }

    /**
     * The mark each account stands at NOW: its LATEST month's hwm_after,
     * keyed "exchange:account_id" (ids repeat across the per-exchange tables).
     *
     * Never MAX(hwm_after): since 2026-11-08 a withdrawal lowers the mark
     * (InvoiceService::applyHighWaterMark), so an older month can hold a
     * higher figure that no longer applies.
     *
     * @param  iterable<object>  $rows  invoice rows with exchange, account_id, month_year, hwm_after
     * @return array<string, float>
     */
    public static function latestHwmByAccount(iterable $rows): array
    {
        $latest = [];
        foreach ($rows as $r) {
            $key = $r->exchange.':'.$r->account_id;
            if (! isset($latest[$key]) || strcmp((string) $r->month_year, $latest[$key][0]) > 0) {
                $latest[$key] = [(string) $r->month_year, (float) $r->hwm_after];
            }
        }

        return array_map(fn ($v) => $v[1], $latest);
    }

    /**
     * Owning exchange account (may be soft-deleted), on the invoice's OWN
     * venue. Ids repeat across the per-exchange account tables, so reading
     * `binance_accounts` for a MEXC or Bybit invoice would name another
     * account with the same id — possibly another customer's. An unknown
     * venue falls back to Binance, the only one invoiced so far. (An EAGER
     * load builds the relation from a blank model and so reads Binance for
     * every row: when a second venue is invoiced, eager loads of `account`
     * must be grouped by exchange.)
     */
    public function account()
    {
        $exchange = (string) ($this->exchange ?? 'binance');
        $model = in_array($exchange, ExchangeSchema::supported(), true)
            ? ExchangeSchema::for($exchange)->accountModel
            : BinanceAccount::class;

        return $this->belongsTo($model, 'account_id')->withTrashed();
    }

    /**
     * Small fees from earlier months that are PART of this bill's total. 0 on
     * a month that moved on itself, and on a typed fee (exactly as typed).
     */
    public function carriedBilled(): float
    {
        return $this->carried_out === null && ($this->fee_source ?? 'pnl') !== 'manual'
            ? (float) $this->carried_in
            : 0.0;
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }

    /**
     * Normalized shape the frontend maps into its `Invoice` type. `$isFirst`
     * (no earlier invoice for this account) is passed in so list endpoints can
     * compute it once for the whole set instead of a query per row.
     */
    public function toApiArray(?string $accountName = null, bool $isFirst = false): array
    {
        $f = fn ($v) => (float) $v;
        $monthYear = (string) $this->month_year;
        // '!Y-m' zeroes the unspecified fields; plain 'Y-m' would take the day
        // from today and overflow a 30-day month on the 31st.
        $period = Carbon::createFromFormat('!Y-m', $monthYear);
        // Invoiced on the 1st of the month after the billing period.
        $invoiceDate = $period->copy()->addMonthNoOverflow()->startOfMonth();

        $hwmBefore = $f($this->hwm_before);
        $deposit = $f($this->deposit_amount);
        $realized = $f($this->realized_pnl);
        $unrealized = $f($this->unrealized_pnl);

        $referenceValue = $isFirst ? $deposit : $hwmBefore;
        $referenceLabel = $isFirst ? 'Initial Deposit' : 'Previous HWM';
        $performanceGain = $referenceValue > 0
            ? round(($realized + $unrealized) / $referenceValue * 100, 2)
            : 0.0;

        $paid = $this->status === 'paid';
        $feeCents = $this->feeCents();
        $manual = ($this->fee_source ?? 'pnl') === 'manual';

        // Past due the way the PAUSE reads it (scopeUnpaidPastDue): marked
        // overdue / failed, or pending with the due date BEHIND today. Never
        // `due_date->isPast()`: that is true from 00:00 UTC on the due date
        // itself, hours before the billing hour's pause, so the page said
        // "Overdue" beside "Due today".
        $overdue = ! $paid && $feeCents > 0 && (
            in_array($this->status, ['overdue', 'failed'], true)
            || ($this->due_date !== null && $this->due_date->lt(today()))
        );

        // The rate each fee line was charged at, off the row's own unrounded
        // figures — null when no rate applied (nothing charged, a loss, or a
        // fee typed by hand). The page used to divide in the browser, where
        // 17.5% became 18% and a month under the mark became "0% of +$500".
        $rate = fn (float $fee, float $profit): ?float => (! $manual && $fee > 0 && $profit > 0)
            ? round($fee / $profit * 100, 2)
            : null;
        $feeRealized = $f($this->fee_realized);
        $feeUnrealized = $f($this->fee_unrealized);

        return [
            'id' => (string) $this->id,
            'user_id' => $this->user_id,
            'exchange' => $this->exchange,
            'formatted_id' => \sprintf('INV-%s-%04d', $period->format('Y'), $this->id),
            'account_name' => $accountName ?? $this->account?->name ?? 'Account',
            'month_year' => $monthYear,
            'month_label' => $period->format('F Y'),
            'invoice_date' => $invoiceDate->toDateString(),
            'due_date' => $this->due_date?->toDateString()
                ?? $invoiceDate->copy()->addDays(7)->toDateString(),
            // paid_at is authoritative; updated_at is the fallback for rows
            // settled before the payment columns existed.
            'paid_date' => $paid ? ($this->paid_at ?? $this->updated_at)?->toDateString() : null,
            'payment_provider' => $this->payment_provider,
            'status' => $paid ? 'paid' : 'pending',
            'is_overdue' => $overdue,
            // ONE answer to "where does this invoice stand", for every screen
            // that shows it: a $0 month is stored `paid` but nothing was paid
            // and nothing is owed, so it is `no_fee`, never `paid`.
            'state' => $feeCents <= 0 ? 'no_fee' : ($paid ? 'paid' : ($overdue ? 'overdue' : 'outstanding')),
            // Whether a fee was charged at all, and — when none was on a
            // month that made money — that the reason is the high-water mark.
            'chargeable' => $feeCents > 0,
            // CLOSED profit, not the month's total: a closed loss with a
            // bigger open gain (open trades are charged nothing) is a $0
            // month on an account that may be above its mark.
            // Nor a fee that was too small to bill or that an admin waived.
            'below_mark' => $feeCents <= 0 && ! $manual && $realized > 0 && $feeRealized + $feeUnrealized <= 0,
            'realized_rate' => $rate($feeRealized, $realized),
            'unrealized_rate' => $rate($feeUnrealized, $unrealized),
            // Same cents the payment endpoints charge, so the amount the browser
            // echoes back can never disagree with what we bill.
            'total_fee' => $feeCents / 100,
            // 'manual' = an admin typed total_fee; the realized/unrealized fee
            // split is then zero and the screens print one line instead.
            'fee_source' => $this->fee_source ?? 'pnl',
            'currency' => 'USD',
            // DEPRECATED (kept for a page loaded before 2026-12-19): the
            // month's profit over the high-water mark — a second way of
            // computing a return. Screens show `period_return_pct` instead.
            'performance_gain' => $performanceGain,
            // The month's return as every other page computes it: its UTC
            // days' % added, after fees, stored when the invoice was made.
            // Null = not recorded.
            'period_return_pct' => $this->period_return_pct === null ? null : round((float) $this->period_return_pct, 2),
            'current_balance' => round($f($this->equity_end), 2),
            'hwm_before' => round($hwmBefore, 2),
            'hwm_after' => round($f($this->hwm_after), 2),
            'realized_pnl' => round($realized, 2),
            'unrealized_pnl' => round($unrealized, 2),
            'fee_realized' => round($feeRealized, 2),
            'fee_unrealized' => round($feeUnrealized, 2),
            // Small fees from earlier months added to this month's own, and what
            // moved on to the next bill because the two were under the minimum
            // (InvoiceService::withMinimum): fees + in − out = total_fee. A
            // typed fee has no `in`: what waits is not part of it. Null = none.
            'carried_in' => $manual || $this->carried_in === null ? null : round($f($this->carried_in), 2),
            'carried_out' => $this->carried_out === null ? null : round($f($this->carried_out), 2),
            // The smallest bill sent today, so the pages never state a rule
            // that has been switched off. Null = every amount is billed.
            'minimum_bill' => ((float) config('payments.min_invoice_usd', 0)) ?: null,
            'deposit_amount' => round($deposit, 2),
            // Net money added (+) or taken out (−) during the month. It moves
            // the high-water mark with it and is never billed as profit, so a
            // mark that went DOWN is explained on the invoice itself.
            'capital_flow' => round($f($this->capital_flow), 2),
            // The account value with every transfer since the month began set
            // aside — what the high-water mark test compared (2026-11-08 rule).
            'performance_equity' => $this->performance_equity === null ? null : round($f($this->performance_equity), 2),
            // Open profit left out of that comparison, because it is not billed
            // (2026-12-28). NULL = not left out.
            'open_profit_set_aside' => $this->open_profit_set_aside === null ? null : round($f($this->open_profit_set_aside), 2),
            // The month's closes before exchange fees, and those fees, so a
            // screen can show "before − fees = the profit billed" from the row.
            // NULL = not recorded (never a $0 that reads as free trading).
            'realized_pnl_gross' => $this->realized_pnl_gross === null ? null : round($f($this->realized_pnl_gross), 2),
            'exchange_fees' => $this->exchange_fees === null ? null : round($f($this->exchange_fees), 2),
            'is_first_invoice' => $isFirst,
            'reference_label' => $referenceLabel,
            'reference_value' => round($referenceValue, 2),
        ];
    }
}
