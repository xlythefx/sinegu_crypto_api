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
        'hwm_before', 'hwm_after', 'new_realized_profit', 'new_unrealized_profit',
        'fee_realized', 'fee_unrealized', 'total_fee', 'fee_source', 'status', 'due_date',
        'paid_at', 'payment_provider', 'payment_reference', 'paid_amount',
        'paid_by', 'manual_method', 'payment_note',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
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
            'is_overdue' => ! $paid
                && $this->due_date
                && $this->due_date->isPast()
                && $this->feeCents() > 0,
            // Same cents the payment endpoints charge, so the amount the browser
            // echoes back can never disagree with what we bill.
            'total_fee' => $this->feeCents() / 100,
            // 'manual' = an admin typed total_fee; the realized/unrealized fee
            // split is then zero and the screens print one line instead.
            'fee_source' => $this->fee_source ?? 'pnl',
            'currency' => 'USD',
            'performance_gain' => $performanceGain,
            'current_balance' => round($f($this->equity_end), 2),
            'hwm_before' => round($hwmBefore, 2),
            'hwm_after' => round($f($this->hwm_after), 2),
            'realized_pnl' => round($realized, 2),
            'unrealized_pnl' => round($unrealized, 2),
            'fee_realized' => round($f($this->fee_realized), 2),
            'fee_unrealized' => round($f($this->fee_unrealized), 2),
            'deposit_amount' => round($deposit, 2),
            // Net money added (+) or taken out (−) during the month. It moves
            // the high-water mark with it and is never billed as profit, so a
            // mark that went DOWN is explained on the invoice itself.
            'capital_flow' => round($f($this->capital_flow), 2),
            // The account value with every transfer since the month began set
            // aside — what the high-water mark test compared (2026-11-08 rule).
            'performance_equity' => $this->performance_equity === null ? null : round($f($this->performance_equity), 2),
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
