<?php

namespace App\Services\Admin;

use App\Models\UserCredential;
use App\Services\UserStatsService;
use Illuminate\Support\Collection;

/**
 * Admin → Monthly earnings (`GET /admin/insights/monthly-earnings`,
 * 2026-11-30, Dima: "a table with earnings from the start, divided by month
 * and user").
 *
 * One row per owner — the master, the sub-master, every customer — and one
 * column per calendar month (UTC) since their first closed trade: the month's
 * P&L after and before exchange fees, the fees, the trades, and the month's %.
 *
 * The % is the P&L calendar's own figure added up over the month
 * ({@see UserStatsService::dailyReturns}: each trade over the balance it was
 * sized on, else the day's starting balance), so a row can never disagree
 * with that user's calendar, Period Return or Customers vs Master. Never P&L
 * over today's balance, which a withdrawal would rewrite.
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
            $byMonth = $this->months($accounts);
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
                'total' => self::sum(array_values($byMonth)),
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
     * One owner's months, keyed 'YYYY-MM', ascending.
     *
     * @return array<string, array{pnl: float, pnl_gross: float, fees: float, pct: ?float, pct_gross: ?float, trades: int, unmeasured_days: int}>
     */
    private function months(Collection $accounts): array
    {
        $trades = UserStatsService::withFeeBasis(
            $this->stats->pastPositions($accounts, self::TRADE_COLUMNS)
                ->filter(fn ($t) => (int) $t->is_sandbox === 0)
                ->values()
        );
        if ($trades->isEmpty()) {
            return [];
        }
        $flows = UserStatsService::flowsByDay($this->stats->transactions($accounts, ['type', 'amount', 'created_at']));

        $out = [];
        foreach (UserStatsService::dailyReturns($trades, $flows, $accounts) as $date => $day) {
            $m = substr($date, 0, 7);
            $out[$m] ??= ['pnl' => 0.0, 'pnl_gross' => 0.0, 'pct' => 0.0, 'pct_gross' => 0.0, 'trades' => 0, 'unmeasured_days' => 0, 'measured_days' => 0];
            $out[$m]['pnl'] += $day['pnl'];
            $out[$m]['pnl_gross'] += $day['pnl_gross'];
            $out[$m]['trades'] += $day['trades'];
            if ($day['pct'] === null) {
                $out[$m]['unmeasured_days']++;
            } else {
                $out[$m]['measured_days']++;
                $out[$m]['pct'] += $day['pct'];
                $out[$m]['pct_gross'] += (float) $day['pct_gross'];
            }
        }
        ksort($out);

        return array_map(fn (array $c) => [
            'pnl' => round($c['pnl'], 2),
            'pnl_gross' => round($c['pnl_gross'], 2),
            'fees' => round($c['pnl_gross'] - $c['pnl'], 2),
            // Null only when no day of the month could be measured.
            'pct' => $c['measured_days'] > 0 ? round($c['pct'], 2) : null,
            'pct_gross' => $c['measured_days'] > 0 ? round($c['pct_gross'], 2) : null,
            'trades' => $c['trades'],
            'unmeasured_days' => $c['unmeasured_days'],
        ], $out);
    }

    /**
     * Months added up: dollars and trades summed, the % added (the same
     * "added, not compounded" rule as each month's own %).
     *
     * @param  list<array>  $cells
     */
    private static function sum(array $cells): array
    {
        $pct = array_filter(array_column($cells, 'pct'), fn ($v) => $v !== null);
        $pctGross = array_filter(array_column($cells, 'pct_gross'), fn ($v) => $v !== null);

        return self::money($cells) + [
            'pct' => $pct === [] ? null : round(array_sum($pct), 2),
            'pct_gross' => $pctGross === [] ? null : round(array_sum($pctGross), 2),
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
