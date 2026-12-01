<?php

namespace App\Services\Admin;

use App\Models\UserCredential;
use App\Services\UserStatsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Admin → Monthly earnings (`GET /admin/insights/monthly-earnings`,
 * 2026-11-30, Dima: "a table with earnings from the start, divided by month
 * and user").
 *
 * One row per owner — the master, the sub-master, every customer — and one
 * column per calendar month (UTC) since their first closed trade: the month's
 * P&L after and before exchange fees, the fees, the trades, the account's
 * AVERAGE BALANCE over the month, and the month's % = P&L ÷ that average.
 *
 * Why the average balance (2026-12-01, Dima: "the percentage don't make
 * sense here"): the table first added up the P&L calendar's daily % (each
 * day on the money in the account that day). That is right per dollar, but
 * when a lot of money moves in a month it can point the other way from the
 * dollars — the master's October read +0.95% beside −$124 (gains on ~13.5k
 * before a deposit, losses on ~17.5k after it). P&L ÷ average balance always
 * has the $'s sign, and anyone can check it by hand from the two numbers the
 * cell shows. The calendar, Period Return and Customers vs Master keep the
 * daily method; this table says which one it uses.
 *
 * The average is over every calendar day of the month from the account's
 * first trade or transfer on, up to today (or the day its last account was
 * disconnected), counting only days that held money: each day's balance is
 * the {@see UserStatsService::capitalWalk} figure the day started with
 * (deposits in, before its P&L and withdrawals), a quiet day carrying the
 * previous day's close. Days with nothing in the account (emptied, not yet
 * funded) are left out, so a withdrawal of everything cannot shrink the
 * average and inflate the %.
 *
 * Real money only (demo, sandbox and SBXINV- excluded by the account lists),
 * disconnected accounts included — their history is still theirs. A venue
 * filter narrows every row to that venue's accounts.
 */
class MonthlyEarnings
{
    private const TRADE_COLUMNS = [...UserStatsService::DAY_TRADE_COLUMNS, 'is_sandbox'];

    public function __construct(
        private AdminInsights $insights,
        private UserStatsService $stats,
    ) {}

    /** @return array<string, mixed> */
    public function table(?string $exchange): array
    {
        $groups = [
            'master' => $this->insights->masterAccounts(),
            'submaster' => $this->insights->submasterAccounts(),
            'customer' => $this->insights->customerAccounts(),
        ];

        $owners = [];
        foreach ($groups as $role => $accounts) {
            $accounts = $exchange ? $accounts->where('exchange', $exchange) : $accounts;
            foreach ($accounts->groupBy('uni_id') as $uni => $accs) {
                $owners[] = [$uni, $role, $accs->values()];
            }
        }
        $names = UserCredential::whereIn('uni_id', array_column($owners, 0))->pluck('name', 'uni_id');

        $rows = [];
        $months = [];
        foreach ($owners as [$uni, $role, $accounts]) {
            ['months' => $byMonth, 'total' => $total] = $this->months($accounts);
            if ($byMonth === []) {
                continue; // never closed a trade in this scope
            }
            $months = array_merge($months, array_keys($byMonth));
            $rows[] = [
                'uni_id' => $uni,
                'name' => $names[$uni] ?? $uni,
                'role' => $role,
                'exchanges' => $accounts->pluck('exchange')->unique()->values()->all(),
                'connected' => $accounts->whereNull('deleted_at')->isNotEmpty(),
                'months' => $byMonth,
                'total' => $total,
            ];
        }

        $months = array_values(array_unique($months));
        sort($months);

        $roleOrder = ['master' => 0, 'submaster' => 1, 'customer' => 2];
        usort($rows, fn ($a, $b) => [$roleOrder[$a['role']], strtolower($a['name'])]
            <=> [$roleOrder[$b['role']], strtolower($b['name'])]);

        // The customers' dollars month by month (house accounts kept apart).
        // No %: a % pooled across separate customers' accounts measures nobody.
        $customers = array_values(array_filter($rows, fn ($r) => $r['role'] === 'customer'));
        $customerTotals = [];
        foreach ($months as $m) {
            $cells = array_values(array_filter(array_map(fn ($r) => $r['months'][$m] ?? null, $customers)));
            $customerTotals[$m] = self::money($cells);
        }

        return [
            'exchange' => $exchange,
            'months' => $months,
            'rows' => $rows,
            'customers_total' => [
                'months' => $customerTotals,
                'total' => self::money(array_map(fn ($r) => $r['total'], $customers)),
            ],
        ];
    }

    /**
     * One owner's months, keyed 'YYYY-MM', ascending, plus the whole period
     * ('total') measured the same way.
     *
     * @return array{months: array<string, array>, total: ?array}
     */
    private function months(Collection $accounts): array
    {
        $trades = UserStatsService::withFeeBasis(
            $this->stats->pastPositions($accounts, self::TRADE_COLUMNS)
                ->filter(fn ($t) => (int) $t->is_sandbox === 0)
                ->values()
        );
        if ($trades->isEmpty()) {
            return ['months' => [], 'total' => null];
        }
        $flows = UserStatsService::flowsByDay($this->stats->transactions($accounts, ['type', 'amount', 'created_at']));
        $walk = UserStatsService::capitalWalk($trades, $flows, $accounts);
        $balances = self::dayBalances($walk['start'], $walk['end'], self::lastDay($accounts));

        $sums = [];
        foreach ($trades as $t) {
            if ($t->pnl_net === null) {
                continue;
            }
            $m = substr((string) $t->closed_at, 0, 7);
            $sums[$m] ??= ['pnl' => 0.0, 'pnl_gross' => 0.0, 'trades' => 0];
            $sums[$m]['pnl'] += (float) $t->pnl_net;
            $sums[$m]['pnl_gross'] += (float) $t->pnl_gross;
            $sums[$m]['trades']++;
        }
        ksort($sums);

        $byMonth = [];
        foreach ($balances as $day => $balance) {
            $byMonth[substr($day, 0, 7)][] = $balance;
        }

        $out = [];
        foreach ($sums as $m => $c) {
            $out[$m] = self::cell($c['pnl'], $c['pnl_gross'], $c['trades'], self::average($byMonth[$m] ?? []));
        }
        $total = self::cell(
            array_sum(array_column($sums, 'pnl')),
            array_sum(array_column($sums, 'pnl_gross')),
            (int) array_sum(array_column($sums, 'trades')),
            self::average(array_values($balances)),
        );

        return ['months' => $out, 'total' => $total];
    }

    /**
     * Each calendar day's balance from the walk's first day to $lastDay:
     * the balance the day started with where the walk has one, else the
     * previous day's close carried forward. Days with no money are dropped.
     *
     * @param  array<string, float>  $start
     * @param  array<string, float>  $end
     * @return array<string, float>
     */
    public static function dayBalances(array $start, array $end, string $lastDay): array
    {
        if ($start === []) {
            return [];
        }
        $days = array_keys($start);
        $first = $days[0];
        $last = max($lastDay, end($days));

        $out = [];
        $carry = null;
        for ($d = Carbon::parse($first, 'UTC'); $d->toDateString() <= $last; $d->addDay()) {
            $day = $d->toDateString();
            $balance = $start[$day] ?? $carry;
            $carry = $end[$day] ?? $carry;
            if ($balance !== null && $balance > 0) {
                $out[$day] = (float) $balance;
            }
        }

        return $out;
    }

    /**
     * The last day an owner's money was in view: today while any account
     * is connected, else the day the last one was disconnected.
     */
    private static function lastDay(Collection $accounts): string
    {
        $today = Carbon::now('UTC')->toDateString();
        if ($accounts->contains(fn ($a) => $a->deleted_at === null)) {
            return $today;
        }
        $gone = $accounts->pluck('deleted_at')->filter()->map(fn ($d) => Carbon::parse($d)->toDateString())->max();

        return $gone !== null ? min($gone, $today) : $today;
    }

    /** @param  list<float>  $balances */
    private static function average(array $balances): ?float
    {
        return $balances === [] ? null : round(array_sum($balances) / count($balances), 2);
    }

    /**
     * One cell. The % is the P&L ÷ the average balance as both are SHOWN
     * (rounded to the cent), so the reader's own division gives the same
     * figure. Null when no day held money.
     */
    private static function cell(float $pnl, float $pnlGross, int $trades, ?float $avg): array
    {
        $pnl = round($pnl, 2);
        $pnlGross = round($pnlGross, 2);
        $ok = $avg !== null && $avg > 0;

        return [
            'pnl' => $pnl,
            'pnl_gross' => $pnlGross,
            'fees' => round($pnlGross - $pnl, 2),
            'avg_balance' => $avg,
            'pct' => $ok ? round($pnl / $avg * 100, 2) : null,
            'pct_gross' => $ok ? round($pnlGross / $avg * 100, 2) : null,
            'trades' => $trades,
        ];
    }

    /** @param  list<array>  $cells */
    private static function money(array $cells): array
    {
        return [
            'pnl' => round(array_sum(array_column($cells, 'pnl')), 2),
            'pnl_gross' => round(array_sum(array_column($cells, 'pnl_gross')), 2),
            'fees' => round(array_sum(array_column($cells, 'fees')), 2),
            'trades' => (int) array_sum(array_column($cells, 'trades')),
        ];
    }
}
