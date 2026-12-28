<?php

namespace App\Services\Analytics;

use App\Services\Returns\ReturnCalculator;
use App\Services\UserStatsService;
use Illuminate\Support\Collection;

/**
 * One person's closed trades, split by strategy — and, when asked, each
 * strategy by coin. The ONE breakdown behind Performance Analytics'
 * "Strategies" sub-page (`analytics.by_strategy`) and the user page's
 * scoreboard (App\Services\Admin\UserScoreboard), so a strategy reads the
 * same on both.
 *
 * Every % is ReturnCalculator's: the strategy's (or the coin's) share of each
 * day, days added. The money is still every trade's (balances walk
 * everything), so the coins of a strategy add up to it and the strategies add
 * up to the page's Total Return, to the rounding of each day to 2 dp.
 *
 * Plain keys are before exchange fees, `*_net` after, like `by_symbol`.
 * Pure: no DB. The caller loads the rows.
 */
final class StrategyBreakdown
{
    /** Bucket label for closed trades that carry no strategy tag. */
    public const UNTAGGED = 'Untagged';

    /** Untagged trades still need a name, or they could never be filtered. */
    public static function key(?string $raw): string
    {
        $key = trim((string) $raw);

        return $key === '' ? self::UNTAGGED : $key;
    }

    /** Inclusive on both ends, compared on the close DATE only. */
    public static function withinRange(string $closedAt, ?string $from, ?string $to): bool
    {
        $day = substr($closedAt, 0, 10);

        return ($from === null || $day >= $from) && ($to === null || $day <= $to);
    }

    /**
     * Sorted by P&L after fees, best first.
     *
     * @param  Collection  $past  the trades in view (dates + chips), with the fee basis
     * @param  Collection  $everyTrade  every trade of the accounts in view: the money walks all of them
     * @param  callable(object): bool  $passesChips
     * @param  bool  $withCoins  add `coins[]` to each strategy (one more walk per strategy and coin)
     * @return list<array<string, mixed>>
     */
    public static function rows(
        Collection $past,
        Collection $everyTrade,
        Collection $transactions,
        Collection $accounts,
        callable $passesChips,
        ?string $from,
        ?string $to,
        bool $withCoins = false,
    ): array {
        $out = [];
        foreach ($past->groupBy(fn ($p) => self::key($p->strategy)) as $key => $rows) {
            $key = (string) $key;
            $keep = fn ($t) => $passesChips($t)
                && self::key($t->strategy) === $key
                && self::withinRange((string) $t->closed_at, $from, $to);
            $days = ReturnCalculator::days($everyTrade, $transactions, $accounts, $keep);
            $period = ReturnCalculator::period($days);
            $pcts = array_column($days, 'pct');
            $pctsGross = array_column($days, 'pct_gross');
            $measured = fn (array $p) => array_filter($p, fn ($v) => $v !== null) !== [];
            $gross = UserStatsService::tradeRatios($rows, 'pnl_gross');
            $net = UserStatsService::tradeRatios($rows, 'pnl_net');

            $row = [
                'strategy' => $key,
                'trades' => $rows->count(),
                'realized_pnl' => round((float) $rows->sum('pnl_gross'), 2),
                'realized_pnl_net' => round((float) $rows->sum('pnl_net'), 2),
                'fees' => round((float) $rows->sum('pnl_fee'), 2),
                'return_pct' => $period['pct_gross'],
                'return_pct_net' => $period['pct'],
                // Days with no balance on record: skipped, never read as 0%.
                'unmeasured_days' => $period['unmeasured'],
                'max_drawdown_pct' => $measured($pctsGross) ? ReturnCalculator::maxDrawdown($pctsGross) : null,
                'max_drawdown_pct_net' => $measured($pcts) ? ReturnCalculator::maxDrawdown($pcts) : null,
                'win_rate' => $gross['win_rate'],
                'win_rate_net' => $net['win_rate'],
                'profit_factor' => $gross['profit_factor'],
                'profit_factor_net' => $net['profit_factor'],
                'first_close' => (string) $rows->min('closed_at'),
                'last_close' => (string) $rows->max('closed_at'),
                // The days as they add up, for the row's small curve.
                'days' => array_map(fn (string $date, array $d) => [
                    'date' => $date,
                    'pct' => $d['pct'],
                    'pct_gross' => $d['pct_gross'],
                    'pnl' => $d['pnl'],
                    'pnl_gross' => $d['pnl_gross'],
                ], array_keys($days), array_values($days)),
            ];
            if ($withCoins) {
                $row['coins'] = self::coins($rows, $everyTrade, $transactions, $accounts, $keep);
            }
            $out[] = $row;
        }
        usort($out, fn ($a, $b) => $b['realized_pnl_net'] <=> $a['realized_pnl_net']);

        return $out;
    }

    /**
     * One strategy's trades by coin (UserStatsService::coinKey, so LTCUSDT
     * and LTC_USDT are one coin), each measured like its strategy: the coin's
     * share of every day, days added.
     *
     * @param  Collection  $rows  the strategy's trades in view
     * @param  callable(object): bool  $keepStrategy  what the strategy's own row measured
     * @return list<array<string, mixed>>
     */
    private static function coins(
        Collection $rows,
        Collection $everyTrade,
        Collection $transactions,
        Collection $accounts,
        callable $keepStrategy,
    ): array {
        $out = [];
        foreach ($rows->groupBy(fn ($p) => UserStatsService::coinKey($p->symbol)) as $coin => $trades) {
            $coin = (string) $coin;
            $period = ReturnCalculator::period(ReturnCalculator::days(
                $everyTrade,
                $transactions,
                $accounts,
                fn ($t) => $keepStrategy($t) && UserStatsService::coinKey($t->symbol) === $coin,
            ));
            $out[] = [
                'coin' => $coin,
                // As the exchange spells it, for the logo and the label.
                'symbol' => (string) $trades->first()->symbol,
                'trades' => $trades->count(),
                'realized_pnl' => round((float) $trades->sum('pnl_gross'), 2),
                'realized_pnl_net' => round((float) $trades->sum('pnl_net'), 2),
                'fees' => round((float) $trades->sum('pnl_fee'), 2),
                'return_pct' => $period['pct_gross'],
                'return_pct_net' => $period['pct'],
                'unmeasured_days' => $period['unmeasured'],
                'win_rate' => UserStatsService::tradeRatios($trades, 'pnl_gross')['win_rate'],
                'win_rate_net' => UserStatsService::tradeRatios($trades, 'pnl_net')['win_rate'],
                'first_close' => (string) $trades->min('closed_at'),
                'last_close' => (string) $trades->max('closed_at'),
            ];
        }
        usort($out, fn ($a, $b) => $b['realized_pnl_net'] <=> $a['realized_pnl_net']);

        return $out;
    }
}
