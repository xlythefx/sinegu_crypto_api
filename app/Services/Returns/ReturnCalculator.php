<?php

namespace App\Services\Returns;

use App\Services\UserStatsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * THE return percentage (2026-12-01) — the one computation every % on the
 * platform comes from: the P&L calendar, Performance Analytics, the dashboard,
 * Admin → Monthly earnings, Customer profit, Customers vs Master, the public
 * track record (home page + Telegram recaps) and the Creatives facts.
 *
 * Decided with the owner's team after the master's November read three ways
 * (+4.7% / the average-balance figure / +1.344%):
 *
 *  1. A closed trade's % = its P&L ÷ the balance the bot SIZED it on
 *     (`entry_balance`), or — with none recorded (older closes, a close made
 *     outside the bot) — the balance its account started that UTC day with.
 *     A withdrawal makes the next trades smaller in dollars and never moves
 *     their %, which is what Dima asked for.
 *  2. A day's % = its trades' % ADDED, per UTC day. Where several accounts'
 *     money is in view (a customer on two venues, the master pooled, the
 *     platform) each account's day counts in proportion to the money it held
 *     that day — idle accounts included, their money earned 0%. One account:
 *     exactly its own trades' sum. No entry balances: exactly the pooled P&L
 *     over the pooled day start, the figure the calendar always printed.
 *  3. A period's % = its days ADDED ({@see period}) — never compounded,
 *     never divided by an average or a lifetime base.
 *
 * Accepted cost (said on every screen that shows a %): in a month with a big
 * deposit or withdrawal the % can point the other way from the dollars —
 * gains made on a big balance, losses on a small one. The $ always sits
 * beside it.
 *
 * Pure: no DB. The callers read the rows; this decides what they mean.
 */
final class ReturnCalculator
{
    /**
     * Every UTC day that closed a (kept) trade, ascending.
     *
     * Each trade is stamped on the way: `trade_pct` / `trade_pct_gross` (its
     * own %, on the balance it was sized on) and `day_share` /
     * `day_share_gross` (what it adds to its day's % — the same number for
     * one account, weighted by its account's share of the money otherwise).
     * Null when no balance is on record for it: never a divide-by-pennies.
     *
     * $keep narrows what a day MEASURES (a ticker / strategy filter, the home
     * page's retired coins) — never the money: balances always walk every
     * trade and transfer.
     *
     * `pct` is rounded to 2 dp per day, on purpose: periods add the days as
     * they are SHOWN (4.00 + 1.00 = 5.00), never their hidden decimals.
     *
     * @param  Collection  $trades  closed trades with the fee basis ({@see UserStatsService::withFeeBasis}), each with `api_key`, `exchange`, `closed_at`, `entry_balance`
     * @param  Collection  $transactions  the same accounts' transfers: `api_key`, `exchange`, `type`, `amount`, `created_at`
     * @param  Collection  $accounts  the accounts whose money is in view: `api_key`, `exchange`, `initial_deposit`, and `created_at` / `deleted_at` when known
     * @param  (callable(object): bool)|null  $keep
     * @return array<string, array{start_balance: ?float, pnl: float, pnl_gross: float, pct: ?float, pct_gross: ?float, trades: int}>
     */
    public static function days(
        Collection $trades,
        Collection $transactions,
        Collection $accounts,
        ?callable $keep = null,
    ): array {
        $groups = self::groups($trades, $transactions, $accounts);
        $single = count($groups) === 1;

        $allDays = [];
        foreach ($groups as $k => $g) {
            $walk = UserStatsService::capitalWalk(
                $g['trades'],
                UserStatsService::flowsByDay($g['transactions']),
                $g['accounts'],
            );
            $groups[$k]['start'] = $walk['start'];
            $groups[$k]['end'] = $walk['end'];
            $groups[$k]['walkDays'] = array_keys($walk['start']);
            $groups[$k]['byDay'] = $g['trades']->groupBy(fn ($t) => self::day($t->closed_at))->all();
            foreach (array_keys($groups[$k]['byDay']) as $d) {
                $allDays[$d] = true;
            }
        }
        $allDays = array_keys($allDays);
        sort($allDays);

        $out = [];
        foreach ($allDays as $day) {
            // Each account's share of the money that day.
            $weights = [];
            if ($single) {
                $k = array_key_first($groups);
                $weights[$k] = 1.0;
                $start = $groups[$k]['start'][$day] ?? null;
            } else {
                $held = [];
                foreach ($groups as $k => $g) {
                    $b = self::balanceOn($g, $day);
                    if ($b !== null && $b > 0) {
                        $held[$k] = $b;
                    }
                }
                $total = array_sum($held);
                foreach ($held as $k => $b) {
                    $weights[$k] = $b / $total;
                }
                $start = $total > 0 ? $total : null;
            }

            $pct = $pctGross = $pnl = $pnlGross = 0.0;
            $known = true;
            $count = 0;
            foreach ($groups as $k => $g) {
                foreach ($g['byDay'][$day] ?? [] as $t) {
                    [$own, $ownGross] = self::tradePercents($t, $g['start'][$day] ?? null);
                    $w = $weights[$k] ?? null;
                    $t->trade_pct = $own;
                    $t->trade_pct_gross = $ownGross;
                    $t->day_share = $own !== null && $w !== null ? $own * $w : null;
                    $t->day_share_gross = $ownGross !== null && $w !== null ? $ownGross * $w : null;

                    if ($keep !== null && ! $keep($t)) {
                        continue;
                    }
                    $count++;
                    $pnl += (float) ($t->pnl_net ?? 0.0);
                    $pnlGross += (float) ($t->pnl_gross ?? 0.0);
                    if ($t->pnl_net === null) {
                        continue; // not measured yet (the poller backfills it)
                    }
                    if ($t->day_share === null) {
                        $known = false;

                        continue;
                    }
                    $pct += $t->day_share;
                    $pctGross += $t->day_share_gross;
                }
            }
            if ($count === 0) {
                continue;
            }

            $out[$day] = [
                'start_balance' => $start === null ? null : round($start, 2),
                'pnl' => round($pnl, 2),
                'pnl_gross' => round($pnlGross, 2),
                'pct' => $known ? round($pct, 2) : null,
                'pct_gross' => $known ? round($pctGross, 2) : null,
                'trades' => $count,
            ];
        }

        return $out;
    }

    /**
     * A period's return: the days ADDED. A day with no balance on record
     * (`pct` null) is skipped and counted, never read as 0%; `pct` is null
     * only when no day in the window could be measured.
     *
     * @param  array<string, array>  $days  {@see days}
     * @return array{pct: ?float, pct_gross: ?float, pnl: float, pnl_gross: float, trades: int, measured: int, unmeasured: int}
     */
    public static function period(array $days, ?string $from = null, ?string $to = null): array
    {
        $pct = $pctGross = $pnl = $pnlGross = 0.0;
        $trades = $measured = $unmeasured = 0;
        foreach ($days as $date => $d) {
            if (($from !== null && $date < $from) || ($to !== null && $date > $to)) {
                continue;
            }
            $pnl += $d['pnl'];
            $pnlGross += $d['pnl_gross'];
            $trades += $d['trades'];
            if ($d['pct'] === null) {
                $unmeasured++;

                continue;
            }
            $measured++;
            $pct += $d['pct'];
            $pctGross += $d['pct_gross'];
        }

        return [
            'pct' => $measured > 0 ? round($pct, 2) : null,
            'pct_gross' => $measured > 0 ? round($pctGross, 2) : null,
            'pnl' => round($pnl, 2),
            'pnl_gross' => round($pnlGross, 2),
            'trades' => $trades,
            'measured' => $measured,
            'unmeasured' => $unmeasured,
        ];
    }

    /**
     * Max drawdown on the same curve Total Return draws (2026-12-01): the
     * deepest fall of the running sum of a series of % — days, or one coin's
     * trade shares — from its high so far, in percentage points. Positive;
     * 0 = it never fell. Nulls are skipped. Oldest first.
     *
     * Example: days +3, −1, −2, +5 → the sum reads 3, 2, 0, 5: a fall of 3
     * points from the high of 3. Never divided by a balance, so a deposit or
     * withdrawal cannot move it, and it reads in the same points as Total
     * Return beside it.
     *
     * @param  iterable<float|null>  $pcts
     */
    public static function maxDrawdown(iterable $pcts): float
    {
        $sum = $peak = $worst = 0.0;
        foreach ($pcts as $p) {
            if ($p === null) {
                continue;
            }
            $sum += (float) $p;
            $peak = max($peak, $sum);
            $worst = max($worst, $peak - $sum);
        }

        return round($worst, 2);
    }

    /**
     * Sharpe, Sortino and volatility of a series of daily % (2026-12-05) —
     * the days Total Return adds, so the risk figures describe the same days
     * as the return beside them, on the dashboard and on Performance
     * Analytics alike.
     *
     * Until then Analytics walked its own curve seeded at deposits −
     * withdrawals (a customer who withdrew most of the account read 1,125%
     * volatility against a real ~16%) and the dashboard walked a third one,
     * so the master's Sharpe read 2.38, 2.21 and — on the daily % — 1.32.
     *
     * Annualised with √252 over the days that traded; sample deviation
     * (n − 1). Sortino divides by the downside deviation over every day.
     * Null, never 0, when there is nothing to measure: fewer than two days,
     * no deviation, or no losing day (Sortino). Nulls are skipped.
     *
     * @param  iterable<float|null>  $pcts  daily % (1.5 = +1.5%), oldest first
     * @return array{volatility: ?float, sharpe: ?float, sortino: ?float}
     */
    public static function ratios(iterable $pcts): array
    {
        $xs = [];
        foreach ($pcts as $p) {
            if ($p !== null) {
                $xs[] = (float) $p;
            }
        }
        $n = count($xs);
        $out = ['volatility' => null, 'sharpe' => null, 'sortino' => null];
        if ($n < 2) {
            return $out;
        }

        $mean = array_sum($xs) / $n;
        $sumSq = $downSq = 0.0;
        foreach ($xs as $x) {
            $sumSq += ($x - $mean) ** 2;
            $downSq += min($x, 0.0) ** 2;
        }
        $sd = sqrt($sumSq / ($n - 1));
        $downside = sqrt($downSq / $n);
        $annualize = sqrt(252);

        if ($sd > 1e-12) {
            $out['volatility'] = round($sd * $annualize, 2);
            $out['sharpe'] = round($mean / $sd * $annualize, 2);
        }
        if ($downside > 1e-12) {
            $out['sortino'] = round($mean / $downside * $annualize, 2);
        }

        return $out;
    }

    /** The UTC day a stored timestamp falls on — every day bucket uses it. */
    public static function day(mixed $timestamp): string
    {
        return substr((string) $timestamp, 0, 10);
    }

    /**
     * One trade's own %, after and before fees: its P&L over the balance it
     * was sized on, else over its account's balance at the start of the day.
     *
     * @return array{0: ?float, 1: ?float}
     */
    private static function tradePercents(object $t, ?float $dayStart): array
    {
        if ($t->pnl_net === null) {
            return [null, null];
        }
        $entry = (float) ($t->entry_balance ?? 0.0);
        $base = $entry > 0 ? $entry : ($dayStart !== null && $dayStart > 0 ? $dayStart : null);
        if ($base === null) {
            return [null, null];
        }

        return [
            (float) $t->pnl_net / $base * 100,
            (float) ($t->pnl_gross ?? $t->pnl_net) / $base * 100,
        ];
    }

    /**
     * The money one account held at the start of $day: the walk's figure on
     * a day it traded or moved money, else its last close carried forward;
     * before its first trade or transfer, its opening deposit once it was
     * connected; nothing after it was disconnected.
     */
    private static function balanceOn(array $g, string $day): ?float
    {
        if (isset($g['start'][$day])) {
            return $g['start'][$day];
        }
        if ($g['closed'] !== null && $day > $g['closed']) {
            return null;
        }
        $prev = null;
        foreach ($g['walkDays'] as $d) {
            if ($d >= $day) {
                break;
            }
            $prev = $d;
        }
        if ($prev !== null) {
            return $g['end'][$prev];
        }

        // No connection date on record (a hand-built row): open from the start.
        return ($g['opened'] === null || $day >= $g['opened']) && $g['initial'] > 0 ? $g['initial'] : null;
    }

    /**
     * The accounts in view, one group each, with their own trades and
     * transfers. Rows that cannot be told apart (no api_key — hand-built
     * collections) or a single account make ONE group: the whole money.
     *
     * @return array<string, array{accounts: Collection, trades: Collection, transactions: Collection, opened: ?string, closed: ?string, initial: float}>
     */
    private static function groups(Collection $trades, Collection $transactions, Collection $accounts): array
    {
        $unkeyed = fn ($r) => ($r->api_key ?? '') === '';
        if ($accounts->count() <= 1
            || $accounts->contains($unkeyed)
            || $trades->contains($unkeyed)
            || $transactions->contains($unkeyed)) {
            return ['*' => self::group($accounts, $trades, $transactions)];
        }

        $key = fn ($r) => ($r->exchange ?? 'binance').'|'.$r->api_key;
        $trades = $trades->groupBy($key);
        $transactions = $transactions->groupBy($key);
        $groups = [];
        foreach ($accounts->groupBy($key) as $k => $accs) {
            $groups[$k] = self::group($accs->values(), $trades[$k] ?? collect(), $transactions[$k] ?? collect());
        }
        // A trade whose account is not in view still counts, on its own money.
        foreach ($trades as $k => $rows) {
            $groups[$k] ??= self::group(collect(), $rows, $transactions[$k] ?? collect());
        }

        return $groups;
    }

    private static function group(Collection $accounts, Collection $trades, Collection $transactions): array
    {
        $date = fn ($v) => $v ? Carbon::parse((string) $v, 'UTC')->toDateString() : null;
        $opened = $accounts->map(fn ($a) => $date($a->created_at ?? null))->filter()->min();
        $live = $accounts->contains(fn ($a) => ($a->deleted_at ?? null) === null);

        return [
            'accounts' => $accounts,
            'trades' => $trades,
            'transactions' => $transactions,
            'opened' => $opened,
            'closed' => $live || $accounts->isEmpty()
                ? null
                : $accounts->map(fn ($a) => $date($a->deleted_at))->filter()->max(),
            'initial' => (float) $accounts->sum(fn ($a) => (float) ($a->initial_deposit ?? 0)),
        ];
    }
}
