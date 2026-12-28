<?php

namespace App\Services\Billing;

use App\Models\UserCredential;
use App\Services\Exchanges\ExchangeSchema;
use App\Services\InvoiceService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The fee building up in the RUNNING month — "if the month ended now".
 *
 * An invoice for a month exists only once that month has ended, so anything
 * that sums invoices for the running month reads $0.00 for ever: the admin
 * profile did until 2026-11-11, and the trader's own dashboard card did
 * until 2026-12-19. This is the one estimate both show.
 *
 * It is InvoiceService::computeForAccount over the month so far — the same
 * math the 1st-of-the-month run bills with — so it cannot drift from the
 * real invoice. Only what that run would bill: a customer (`type = user`),
 * a live real-money account on an invoiced venue. Best-effort: a failed read
 * is `total: null` ("not available"), never an exception on a dashboard.
 */
class MonthFeeEstimate
{
    public function __construct(private InvoiceService $invoices)
    {
    }

    /**
     * @param  string  $exchange  'all' or one venue (the page's scope)
     * @return array{total: ?float, month: string, rows: list<array{exchange: string, amount: float}>, billed: bool, note: string}
     */
    public function forUser(UserCredential $user, string $exchange = 'all'): array
    {
        $month = now()->format('Y-m');

        if ($user->type !== 'user') {
            return [
                'total' => null, 'month' => $month, 'rows' => [], 'billed' => false,
                'note' => 'Not billed: staff and the master are never invoiced.',
            ];
        }

        $rates = [
            'realized' => (float) ($user->realized_percentage ?? UserCredential::DEFAULT_REALIZED_PERCENTAGE),
            'unrealized' => (float) ($user->unrealized_percentage ?? UserCredential::DEFAULT_UNREALIZED_PERCENTAGE),
        ];

        $rows = [];
        $total = 0.0;
        $counted = 0;
        $earlier = 0.0;
        $small = false;
        try {
            foreach (ExchangeSchema::supported() as $venue) {
                if (! InvoiceService::canInvoice($venue) || ($exchange !== 'all' && $exchange !== $venue)) {
                    continue;
                }
                $schema = ExchangeSchema::for($venue);
                $amount = 0.0;
                $here = 0;
                foreach (($schema->accountModel)::where('uni_id', $user->uni_id)->where('demo', 0)->where('is_sandbox', 0)->get() as $account) {
                    $bill = $this->invoices->computeForAccount($account, $month, $rates, $venue);
                    // What is building up, also while it is still too small to bill.
                    $amount += (float) ($bill['carried_out'] ?? $bill['total_fee']);
                    $earlier += (float) $bill['carried_in'];
                    $small = $small || $bill['carried_out'] !== null;
                    $here++;
                }
                if ($here > 0) {
                    $rows[] = ['exchange' => $schema->brokerLabel, 'amount' => round($amount, 2)];
                    $total += $amount;
                    $counted += $here;
                }
            }
        } catch (Throwable $e) {
            Log::warning('Month fee estimate failed.', ['uni_id' => $user->uni_id, 'error' => $e->getMessage()]);

            return [
                'total' => null, 'month' => $month, 'rows' => [], 'billed' => true,
                'note' => 'Could not be worked out right now.',
            ];
        }

        return [
            'total' => $counted ? round($total, 2) : null,
            'month' => $month,
            'rows' => $rows,
            'billed' => true,
            'note' => $counted
                ? 'If the month ended now: '.(float) $rates['realized'].'% of the profit after fees, only if the account is above its high-water mark.'
                    .($earlier > 0 ? ' Includes $'.number_format($earlier, 2).' of small fees from earlier months.' : '')
                    .($small ? ' A bill under $'.(float) config('payments.min_invoice_usd').' is not sent: it moves to the next month.' : '')
                : 'No live account on a billed exchange.',
        ];
    }
}
