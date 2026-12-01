<?php

namespace App\Services\Admin;

use App\Models\UserCredential;
use App\Services\Returns\ReturnCalculator;
use App\Services\UserStatsService;
use Illuminate\Support\Collection;

/**
 * Admin → Monthly earnings (`GET /admin/insights/monthly-earnings`,
 * 2026-11-30, Dima: "a table with earnings from the start, divided by month
 * and user").
 *
 * One row per owner — the master, the sub-master, every customer — and one
 * column per calendar month (UTC) since their first closed trade: the month's
 * P&L after and before exchange fees, the fees, the trades, and the month's
 * % = its days' % ADDED ({@see ReturnCalculator}), the same figure the
 * calendar, Performance Analytics and the Telegram recaps show for the same
 * account and month. Total = every day added.
 *
 * History of the % (so nobody re-litigates it): it first added the daily %,
 * then on 2026-12-01 morning became P&L ÷ the month's average balance
 * (the master's October read +0.95% beside −$124), then the same afternoon
 * the team chose ONE computation everywhere and accepted that cost: in a
 * month with a big deposit or withdrawal the % can point the other way from
 * the dollars. The dollars sit in the same cell.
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
        $days = UserStatsService::dailyReturns(
            $trades,
            $this->stats->transactions($accounts, UserStatsService::FLOW_COLUMNS),
            $accounts,
        );

        $out = [];
        foreach (array_unique(array_map(fn ($d) => substr($d, 0, 7), array_keys($days))) as $m) {
            $out[$m] = self::cell(ReturnCalculator::period($days, "{$m}-01", "{$m}-31"));
        }
        ksort($out);

        return ['months' => $out, 'total' => self::cell(ReturnCalculator::period($days))];
    }

    /**
     * One cell: the period's dollars and its days' % added. `unmeasured`
     * counts days with no balance on record (left out of the %, never 0%).
     *
     * @param  array{pct: ?float, pct_gross: ?float, pnl: float, pnl_gross: float, trades: int, unmeasured: int}  $p
     */
    private static function cell(array $p): array
    {
        return [
            'pnl' => $p['pnl'],
            'pnl_gross' => $p['pnl_gross'],
            'fees' => round($p['pnl_gross'] - $p['pnl'], 2),
            'pct' => $p['pct'],
            'pct_gross' => $p['pct_gross'],
            'trades' => $p['trades'],
            'unmeasured_days' => $p['unmeasured'],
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
