<?php

namespace App\Services\Billing;

use App\Services\Exchanges\ExchangeSchema;
use App\Services\Returns\ReturnCalculator;
use App\Services\UserStatsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One account's return for one billing month, the way every page computes a
 * return: its UTC days' % added, after exchange fees
 * (ReturnCalculator::days → period). Written onto the invoice when it is
 * generated (`invoices.period_return_pct`), so the invoice and Performance
 * Analytics show the same month the same way.
 *
 * The account alone, a disconnected one included: an invoice bills one
 * account, so its return is that account's, not the customer's pooled one.
 * Best-effort: null when it cannot be measured or the read fails — an invoice
 * is never refused over a percentage.
 */
class InvoiceMonthReturn
{
    public function __construct(private UserStatsService $stats)
    {
    }

    public function for(int $accountId, string $exchange, string $monthYear): ?float
    {
        try {
            if (! in_array($exchange, ExchangeSchema::supported(), true)) {
                return null;
            }

            $row = DB::table(ExchangeSchema::for($exchange)->accountsTable)->where('id', $accountId)->first();
            if (! $row) {
                return null;
            }
            $row->exchange = $exchange;
            $accounts = collect([$row]);

            $trades = UserStatsService::withFeeBasis($this->stats->pastPositions($accounts));
            $days = ReturnCalculator::days(
                $trades,
                $this->stats->transactions($accounts, UserStatsService::FLOW_COLUMNS),
                $accounts,
            );

            // '!Y-m', never 'Y-m': the latter fills the day from today.
            $month = Carbon::createFromFormat('!Y-m', $monthYear, 'UTC');

            return ReturnCalculator::period(
                $days,
                $month->copy()->startOfMonth()->toDateString(),
                $month->copy()->endOfMonth()->toDateString(),
            )['pct'];
        } catch (Throwable $e) {
            Log::warning('Invoice month return could not be worked out.', [
                'exchange' => $exchange, 'account_id' => $accountId, 'month' => $monthYear, 'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
