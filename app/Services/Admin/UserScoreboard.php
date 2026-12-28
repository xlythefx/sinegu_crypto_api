<?php

namespace App\Services\Admin;

use App\Services\Analytics\StrategyBreakdown;
use App\Services\Assets\CoinTradingStatus;
use App\Services\Returns\ReturnCalculator;
use App\Services\UserStatsService;
use Illuminate\Support\Collection;

/**
 * The first screen of Admin → Users → one user (2026-12-28): how each
 * strategy and coin is doing on this person's accounts, and what is open now.
 *
 * Built after Dima opened the Sub-master's page to check the new strategies
 * and could not find them: Overview showed nothing by strategy, Performance
 * Analytics kept it a second row of tabs down, and a coin with an open trade
 * but no closed one yet showed under no strategy at all.
 *
 * Nothing here is a second computation. The accounts, trades and transfers
 * are loaded exactly as AnalyticsController loads them, the rows are
 * {@see StrategyBreakdown}'s (the Analytics "Strategies" sub-page) and every
 * % is ReturnCalculator's, so a figure equals Performance Analytics for the
 * same exchange and dates. The dates narrow closed trades only: what is open
 * is always what is open now.
 */
class UserScoreboard
{
    public function __construct(
        private UserStatsService $stats,
        private CoinTradingStatus $coinStatus,
    ) {}

    /**
     * @param  string  $exchange  'all' or one exchange (UserStatsService::normalizeExchange)
     * @param  ?string  $from  'YYYY-MM-DD', inclusive, UTC close date
     * @param  bool  $limited  a read-only collaborator: nothing about open positions
     * @return array<string, mixed>
     */
    public function build(string $uniId, string $exchange, ?string $from, ?string $to, bool $limited): array
    {
        $accounts = $this->stats->displayAccounts($uniId, $exchange);
        $everyTrade = UserStatsService::withFeeBasis($this->stats->pastPositions($accounts));
        $transactions = $this->stats->transactions($accounts);
        $past = $everyTrade
            ->filter(fn ($p) => StrategyBreakdown::withinRange((string) $p->closed_at, $from, $to))
            ->values();

        $strategies = [];
        foreach (StrategyBreakdown::rows($past, $everyTrade, $transactions, $accounts, fn () => true, $from, $to, true) as $row) {
            unset($row['days']);
            $strategies[$row['strategy']] = $row + ['open' => 0, 'open_unrealized_pnl' => 0.0];
        }
        // When each strategy first closed a trade on these accounts, whatever
        // the dates in view: what makes one "new".
        $firstEver = [];
        foreach ($everyTrade as $t) {
            $firstEver[StrategyBreakdown::key($t->strategy)] ??= (string) $t->closed_at;
        }

        // Read for everyone (a coin held open is not "never traded"), but a
        // collaborator's answer says nothing about it.
        $held = $this->openPositions($accounts);
        $open = $limited ? [] : $held;
        foreach ($open as $position) {
            $strategies = $this->placeOpen($strategies, $position);
        }

        $strategies = array_values(array_map(function (array $row) use ($firstEver, $limited) {
            $row['first_close_ever'] = $firstEver[$row['strategy']] ?? null;
            $row['open_unrealized_pnl'] = round($row['open_unrealized_pnl'], 2);
            if ($limited) {
                unset($row['open'], $row['open_unrealized_pnl']);
            } else {
                $row['coins'] = array_map(fn (array $c) => $c + ['open' => null], $row['coins']);
            }

            return $row;
        }, $strategies));

        $status = $this->coinStatus->compute($uniId, $exchange === 'all' ? null : $exchange);
        unset($status['rows']);

        $board = [
            'exchange' => $exchange,
            'from' => $from,
            'to' => $to,
            'accounts' => $accounts->count(),
            'totals' => $this->totals($past, $everyTrade, $transactions, $accounts, $from, $to),
            'strategies' => $strategies,
            'untraded_coins' => $accounts->isEmpty() ? [] : $this->untradedCoins($status['coins'], $everyTrade, $held),
            // The same answer as GET /admin/assets/trading-status for this person.
            'trading' => $status,
        ];
        if (! $limited) {
            $board['open_positions'] = array_map(function (array $p) {
                unset($p['strategy_key']);

                return $p;
            }, $open);
            $board['open'] = [
                'count' => count($open),
                'unrealized_pnl' => round((float) array_sum(array_column($open, 'unrealized_pnl')), 2),
            ];
        }

        return $board;
    }

    /**
     * The closed trades in view, as one line. The % is the account's days
     * added over the dates (ReturnCalculator::period), i.e. the Total Return
     * Performance Analytics shows for the same view.
     *
     * @return array<string, mixed>
     */
    private function totals(
        Collection $past,
        Collection $everyTrade,
        Collection $transactions,
        Collection $accounts,
        ?string $from,
        ?string $to,
    ): array {
        $period = ReturnCalculator::period(ReturnCalculator::days($everyTrade, $transactions, $accounts), $from, $to);
        $gross = UserStatsService::tradeRatios($past, 'pnl_gross');
        $net = UserStatsService::tradeRatios($past, 'pnl_net');

        return [
            'trades' => $past->count(),
            'wins' => $past->where('pnl_gross', '>', 0)->count(),
            'wins_net' => $past->where('pnl_net', '>', 0)->count(),
            'losses' => $past->where('pnl_gross', '<', 0)->count(),
            'losses_net' => $past->where('pnl_net', '<', 0)->count(),
            'win_rate' => $gross['win_rate'],
            'win_rate_net' => $net['win_rate'],
            'profit_factor' => $gross['profit_factor'],
            'profit_factor_net' => $net['profit_factor'],
            'realized_pnl' => round((float) $past->sum('pnl_gross'), 2),
            'realized_pnl_net' => round((float) $past->sum('pnl_net'), 2),
            'fees' => round((float) $past->sum('pnl_fee'), 2),
            'return_pct' => $period['pct_gross'],
            'return_pct_net' => $period['pct'],
            'unmeasured_days' => $period['unmeasured'],
            'first_close' => $past->isEmpty() ? null : (string) $past->min('closed_at'),
            'last_close' => $past->isEmpty() ? null : (string) $past->max('closed_at'),
        ];
    }

    /**
     * Every open position on the accounts in view, each with the strategy
     * that opened it (its `open_strategies` tag; null when none is recorded).
     * Never an API key: the account is named, as on the Positions tab.
     *
     * @return list<array<string, mixed>>
     */
    private function openPositions(Collection $accounts): array
    {
        $rows = $this->stats->openPositions($accounts, [
            'id', 'api_key', 'symbol', 'position_side', 'position_amt', 'entry_price', 'mark_price', 'unrealized_profit',
        ]);
        $tags = UserStatsService::openStrategyTags($rows);
        $byKey = $accounts->keyBy(fn ($a) => ($a->exchange ?? 'binance').'|'.$a->api_key);

        $out = [];
        foreach ($rows as $r) {
            $amt = (float) $r->position_amt;
            $side = strtoupper((string) $r->position_side);
            if (! in_array($side, ['LONG', 'SHORT'], true)) {
                $side = $amt < 0 ? 'SHORT' : 'LONG';
            }
            $account = $byKey[$r->exchange.'|'.$r->api_key] ?? null;
            $strategy = $tags[UserStatsService::openSlot($r)] ?? null;
            $out[] = [
                'id' => (int) $r->id,
                'exchange' => $r->exchange,
                'account_id' => $account?->id,
                'account_name' => $account?->name,
                'coin' => UserStatsService::coinKey($r->symbol),
                'symbol' => (string) $r->symbol,
                'side' => $side,
                'position_amt' => $amt,
                'entry_price' => $r->entry_price === null ? null : round((float) $r->entry_price, 8),
                'price' => round((float) ($r->mark_price ?? $r->entry_price ?? 0), 8),
                'unrealized_pnl' => round((float) ($r->unrealized_profit ?? 0), 2),
                'strategy' => $strategy,
                'strategy_key' => StrategyBreakdown::key($strategy),
            ];
        }

        return $out;
    }

    /**
     * Count one open position under its strategy and coin, adding the row
     * when that strategy (or that coin under it) closed nothing in view —
     * the case that used to show nowhere.
     *
     * @param  array<string, array<string, mixed>>  $strategies
     * @param  array<string, mixed>  $position
     * @return array<string, array<string, mixed>>
     */
    private function placeOpen(array $strategies, array $position): array
    {
        $key = $position['strategy_key'];
        $strategies[$key] ??= [
            'strategy' => $key,
            'trades' => 0,
            'realized_pnl' => 0.0,
            'realized_pnl_net' => 0.0,
            'fees' => 0.0,
            'return_pct' => null,
            'return_pct_net' => null,
            'unmeasured_days' => 0,
            'max_drawdown_pct' => null,
            'max_drawdown_pct_net' => null,
            'win_rate' => null,
            'win_rate_net' => null,
            'profit_factor' => null,
            'profit_factor_net' => null,
            'first_close' => null,
            'last_close' => null,
            'coins' => [],
            'open' => 0,
            'open_unrealized_pnl' => 0.0,
        ];
        $strategies[$key]['open']++;
        $strategies[$key]['open_unrealized_pnl'] += $position['unrealized_pnl'];

        $at = null;
        foreach ($strategies[$key]['coins'] as $i => $coin) {
            if ($coin['coin'] === $position['coin']) {
                $at = $i;
                break;
            }
        }
        if ($at === null) {
            $strategies[$key]['coins'][] = [
                'coin' => $position['coin'],
                'symbol' => $position['symbol'],
                'trades' => 0,
                'realized_pnl' => 0.0,
                'realized_pnl_net' => 0.0,
                'fees' => 0.0,
                'return_pct' => null,
                'return_pct_net' => null,
                'unmeasured_days' => 0,
                'win_rate' => null,
                'win_rate_net' => null,
                'first_close' => null,
                'last_close' => null,
            ];
            $at = array_key_last($strategies[$key]['coins']);
        }
        $held = $strategies[$key]['coins'][$at]['open'] ?? ['count' => 0, 'sides' => [], 'unrealized_pnl' => 0.0];
        $held['count']++;
        $held['unrealized_pnl'] = round($held['unrealized_pnl'] + $position['unrealized_pnl'], 2);
        if (! in_array($position['side'], $held['sides'], true)) {
            $held['sides'][] = $position['side'];
        }
        $strategies[$key]['coins'][$at]['open'] = $held;

        return $strategies;
    }

    /**
     * Coins this account can trade right now that never closed a trade on it
     * and hold nothing open: set up, still waiting for a first signal.
     *
     * @param  array<string, array{trading: bool}>  $coins  CoinTradingStatus::compute()['coins']
     * @param  list<array<string, mixed>>  $open
     * @return list<string> coin keys, A to Z
     */
    private function untradedCoins(array $coins, Collection $everyTrade, array $open): array
    {
        $seen = [];
        foreach ($everyTrade as $t) {
            $seen[UserStatsService::coinKey($t->symbol)] = true;
        }
        foreach ($open as $position) {
            $seen[$position['coin']] = true;
        }

        $out = [];
        foreach ($coins as $coin => $state) {
            if (($state['trading'] ?? false) && ! isset($seen[$coin])) {
                $out[] = (string) $coin;
            }
        }
        sort($out);

        return $out;
    }
}
