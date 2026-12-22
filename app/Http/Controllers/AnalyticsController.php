<?php

namespace App\Http\Controllers;

use App\Models\UserCredential;
use App\Services\Exchanges\ExchangeSchema;
use App\Services\Pnl\DailyReturnStore;
use App\Services\Returns\ReturnCalculator;
use App\Services\UserStatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class AnalyticsController extends Controller
{
    /** Bucket label for closed trades that carry no strategy tag. */
    private const UNTAGGED = 'Untagged';

    /** Transfers counted in the Capital Flow card's dollar totals; anything
     *  else (a BNB fee top-up) is listed in its own coin and left out. */

    /** The card lists every transfer; this only bounds the payload. */
    private const FLOW_LIST_LIMIT = 200;

    public function __construct(
        private UserStatsService $stats,
        private DailyReturnStore $returns,
    ) {}

    /**
     * GET /api/analytics
     * Aggregated performance analytics for the authenticated user over every
     * connected account's `{exchange}_*` tables (UserStatsService decides
     * the scope; `by_exchange` carries one entry per venue in it).
     *
     * Query filters — every one of them narrows the closed-trade set that
     * feeds EVERY metric below, so the page can never mix a filtered headline
     * with unfiltered detail:
     *   exchange       all | binance | mexc (a venue without tables is a 400)
     *   from, to       inclusive 'YYYY-MM-DD' bounds on the close date
     *   symbols[]      + symbol_mode   = include | exclude (default exclude)
     *   strategies[]   + strategy_mode = include | exclude (default exclude)
     * An empty chip list means "no filter", matching the UI.
     */
    public function index(Request $request): JsonResponse
    {
        return $this->respond($request, $request->user()->uni_id);
    }

    /**
     * GET /api/admin/users/{uniId}/analytics — the same payload for any user,
     * behind the admin middleware. The admin dashboard's Master Account tab
     * reads the master's analytics through it, so the owner sees exactly the
     * page the master would see under their own login, never a second
     * computation of the same figures.
     */
    public function forUser(Request $request, string $uniId): JsonResponse
    {
        if (! UserCredential::where('uni_id', $uniId)->exists()) {
            return response()->json([
                'success' => false,
                'error' => 'USER_NOT_FOUND',
                'message' => 'User not found.',
            ], 404);
        }

        return $this->respond($request, $uniId);
    }

    private function respond(Request $request, string $uniId): JsonResponse
    {
        $exchange = UserStatsService::normalizeExchange($request->query('exchange'));
        if ($exchange === null) {
            return response()->json([
                'success' => false,
                'error' => 'EXCHANGE_NOT_SUPPORTED',
                'message' => 'That exchange is not available yet.',
            ], 400);
        }
        $from = $this->date($request->query('from'));
        $to = $this->date($request->query('to'));
        // Coins are compared by UserStatsService::coinKey, never by a venue's
        // spelling: LTCUSDT (Binance) and LTC_USDT (MEXC) are one coin, and
        // as raw names they were two chips, each filtering half its trades.
        $symbols = array_values(array_unique(array_filter(array_map(
            fn (string $s) => UserStatsService::coinKey($s),
            $this->chips($request->query('symbols')),
        ))));
        $symbolMode = $this->mode($request->query('symbol_mode'));
        $strategies = $this->chips($request->query('strategies'));
        $strategyMode = $this->mode($request->query('strategy_mode'));

        $accounts = $this->stats->displayAccounts($uniId, $exchange);

        // Scoped by the accounts above rather than by uni_id, so a
        // disconnected account's trades stop counting once its balance no
        // longer does — see UserStatsService::displayApiKeys(). Each account
        // is read from its own exchange's tables.
        // BASIS: everything below is computed BEFORE exchange fees
        // (`pnl_gross`) — the page reports the strategy, and fees are its
        // running cost, shown as their own figure (`fees`) and as the `*_net`
        // twin beside each money figure for the hover breakdown.
        $everyTrade = UserStatsService::withFeeBasis($this->stats->pastPositions($accounts));

        $transactions = $this->stats->transactions($accounts);

        $passesChips = fn ($p) => $this->passes($symbols, $symbolMode, UserStatsService::coinKey($p->symbol))
            && $this->passes($strategies, $strategyMode, $this->strategyKey($p->strategy));

        // Date-scoped but NOT chip-scoped: this is what the chip lists are built
        // from, so a chip never vanishes the moment you click it.
        $inRange = $everyTrade->filter(
            fn ($p) => $this->withinRange((string) $p->closed_at, $from, $to)
        );

        // The fully filtered set every metric below is computed from.
        $past = $inRange->filter($passesChips)->values();

        $availableSymbols = $inRange
            ->map(fn ($p) => UserStatsService::coinKey($p->symbol))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        $availableStrategies = $inRange
            ->map(fn ($p) => $this->strategyKey($p->strategy))
            ->unique()
            ->sort()
            ->values()
            ->all();

        // ---- Capital & returns ----------------------------------------
        // `baseline` = dollar deposits − withdrawals, all time. Kept for older
        // pages only: it is no longer a return's denominator (2026-12-01),
        // the risk ratios' seed (2026-12-05, ReturnCalculator::ratios) or
        // the cumulative chart's starting level (2026-12-05).
        // Whole cents, each transfer rounded once (UserStatsService::transferCents),
        // so deposits − withdrawals = the net flow = the days' transfers, to the cent.
        $dollarTx = $transactions->filter(fn ($t) => UserStatsService::isDollarTransfer($t));
        $centsOf = fn (string $type) => (int) $dollarTx->where('type', $type)
            ->sum(fn ($t) => UserStatsService::transferCents($t));
        $inCents = $centsOf('DEPOSIT');
        $outCents = $centsOf('WITHDRAWAL');
        $dollarIn = $inCents / 100;
        $dollarOut = $outCents / 100;
        $baseline = ($inCents - $outCents) / 100;

        $currentCapital = (float) $accounts->sum('balance');
        $totalUnrealized = (float) $accounts->sum('unrealized_pnl');
        $totalRealized = (float) $past->sum('pnl_gross');
        $totalRealizedNet = (float) $past->sum('pnl_net');
        $fees = UserStatsService::feeSummary($past);

        // Open positions carry a symbol but no strategy tag, so unrealized P&L
        // cannot be attributed to a chip selection. Whenever a chip filter is
        // active the dollar total drops to the filtered *realized* P&L instead
        // of mixing filtered realized with whole-account unrealized.
        $chipFiltered = $symbols !== [] || $strategies !== [];
        $totalReturnAbs = $chipFiltered ? $totalRealized : $totalRealized + $totalUnrealized;
        $totalReturnAbsNet = $chipFiltered ? $totalRealizedNet : $totalRealizedNet + $totalUnrealized;

        // ---- Daily realized P&L (ascending by close date) -------------
        $byDay = $past
            ->groupBy(fn ($p) => Carbon::parse($p->closed_at)->toDateString())
            ->sortKeys();
        $dailyPnl = $byDay->map(fn ($rows) => round((float) $rows->sum('pnl_gross'), 2));
        $dailyPnlNet = $byDay->map(fn ($rows) => round((float) $rows->sum('pnl_net'), 2));

        // Capital the account traded on, per day — the denominator of the
        // card's period return — and the transfers that moved it. Both are
        // built from EVERY trade and flow, never $past: the chips and the date
        // range narrow what is MEASURED, not the money that was at work.
        $flowByDay = UserStatsService::flowsByDay($transactions);
        [
            'start' => $dailyCapital,
            'end' => $dailyBalance,
            'unrecorded_fees' => $dailyUnrecordedFees,
        ] = UserStatsService::capitalWalk($everyTrade, $flowByDay, $accounts);
        $initialDeposit = (float) $accounts->sum('initial_deposit');

        // A ticker / strategy chip narrows the trades, so a saved day (every
        // trade) no longer applies: the selected trades' share of each day,
        // from the same computation (ReturnCalculator, $keep = the chips) —
        // the money is still every trade's.
        $dailyPctFiltered = [];
        if ($chipFiltered) {
            foreach (ReturnCalculator::days($everyTrade, $transactions, $accounts, $passesChips) as $date => $d) {
                $dailyPctFiltered[$date] = ['pct' => $d['pct'], 'pct_gross' => $d['pct_gross']];
            }
        }

        // The saved daily percentages the Date Range card ADDS up. Saved from
        // the trades and flows already loaded above (no extra query), through
        // the same function as the P&L calendar's cells, then read back — what
        // the page presents is what the table holds. All-time and chip-free on
        // purpose: a stored day is the calendar's day, whatever this view is
        // narrowed to; the card decides which days to add.
        $allDays = UserStatsService::dailyReturns($everyTrade, $transactions, $accounts);
        $this->returns->sync($uniId, $exchange, $allDays);
        $dailyReturns = $this->returns->read($uniId, $exchange);

        $tradingDays = $dailyPnl->count();
        $avgDailyPnl = $tradingDays > 0 ? round($totalRealized / $tradingDays, 2) : null;
        $avgDailyPnlNet = $tradingDays > 0 ? round($totalRealizedNet / $tradingDays, 2) : null;

        $bestDay = null;
        $worstDay = null;
        foreach ($dailyPnl as $date => $pnl) {
            if ($bestDay === null || $pnl > $bestDay['pnl']) {
                $bestDay = ['date' => $date, 'pnl' => $pnl, 'pnl_net' => $dailyPnlNet[$date]];
            }
            if ($worstDay === null || $pnl < $worstDay['pnl']) {
                $worstDay = ['date' => $date, 'pnl' => $pnl, 'pnl_net' => $dailyPnlNet[$date]];
            }
        }

        // ---- Day-of-week breakdown (always all 7 keys, Mon..Sun) ------
        $dayOfWeek = [];
        foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $day) {
            $dayOfWeek[$day] = ['pnl' => 0.0, 'pnl_net' => 0.0, 'trades' => 0];
        }
        foreach ($past as $p) {
            $day = Carbon::parse($p->closed_at)->format('D');
            $dayOfWeek[$day]['pnl'] += (float) $p->pnl_gross;
            $dayOfWeek[$day]['pnl_net'] += (float) $p->pnl_net;
            $dayOfWeek[$day]['trades']++;
        }
        foreach ($dayOfWeek as $day => $row) {
            $dayOfWeek[$day]['pnl'] = round($row['pnl'], 2);
            $dayOfWeek[$day]['pnl_net'] = round($row['pnl_net'], 2);
        }

        // ---- Monthly breakdown (ascending) ----------------------------
        $monthly = [];
        $byMonth = $past
            ->groupBy(fn ($p) => Carbon::parse($p->closed_at)->format('Y-m'))
            ->sortKeys();
        foreach ($byMonth as $month => $rows) {
            $wins = $rows->where('pnl_gross', '>', 0)->count();
            $monthly[] = [
                'month' => $month,
                'pnl' => round((float) $rows->sum('pnl_gross'), 2),
                'pnl_net' => round((float) $rows->sum('pnl_net'), 2),
                'fees' => round((float) $rows->sum('pnl_fee'), 2),
                'trades' => $rows->count(),
                'win_rate' => $rows->count() ? round($wins / $rows->count() * 100, 2) : 0.0,
            ];
        }

        // ---- Per-symbol breakdown (every coin, by |realized P&L|) -------
        // No top-12 cut any more (2026-12-05): the donut's total is the sum of
        // what it is handed, so a 13th coin would have silently left it.
        $bySymbol = [];
        foreach ($past->groupBy('symbol') as $symbol => $rows) {
            $bySymbol[] = [
                'symbol' => $symbol,
                'trades' => $rows->count(),
                'realized_pnl' => round((float) $rows->sum('pnl_gross'), 2),
                'realized_pnl_net' => round((float) $rows->sum('pnl_net'), 2),
                'fees' => round((float) $rows->sum('pnl_fee'), 2),
            ];
        }
        usort($bySymbol, fn ($a, $b) => abs($b['realized_pnl']) <=> abs($a['realized_pnl']));

        $byStrategy = $this->byStrategy($past, $everyTrade, $transactions, $accounts, $passesChips, $from, $to);

        // ---- Per-exchange: one entry per venue in scope ----------------
        // `accounts` is what lets the page tell "this venue made nothing" from
        // "you have no account on this venue". Without it both render as a
        // wall of zeros, and narrowing to a venue you never connected reads as
        // the filter being broken.
        $byExchange = array_map(fn (string $ex) => [
            'exchange' => ExchangeSchema::for($ex)->brokerLabel,
            'accounts' => $accounts->where('exchange', $ex)->count(),
            'balance' => round((float) $accounts->where('exchange', $ex)->sum('balance'), 2),
            'unrealized' => round((float) $accounts->where('exchange', $ex)->sum('unrealized_pnl'), 2),
        ], UserStatsService::exchanges($exchange));

        // ---- Flows -----------------------------------------------------
        // Every transfer, newest first (2026-11-10: the card showed the last
        // five, so a customer's big early deposits were never on screen), each
        // with its currency. A BNB top-up for the fee discount is a coin
        // amount, not dollars: until then "0.0196 BNB" printed as "+$0.02".
        // The card's dollar totals count dollar currencies only, like
        // `baseline` and the daily flows (UserStatsService::isDollarTransfer).
        $isDollar = fn ($t) => UserStatsService::isDollarTransfer($t);

        $flowRows = $transactions->whereIn('type', ['DEPOSIT', 'WITHDRAWAL']);
        $recentFlows = $flowRows
            ->sortByDesc('created_at')
            ->take(self::FLOW_LIST_LIMIT)
            ->map(function ($t) use ($isDollar) {
                $dollar = $isDollar($t);

                return [
                    'type' => $t->type,
                    // A coin amount keeps its decimals: 0.0196 BNB is not 0.02.
                    'amount' => round((float) $t->amount, $dollar ? 2 : 8),
                    'currency' => strtoupper((string) ($t->currency ?: 'USDT')),
                    'in_totals' => $dollar,
                    'date' => Carbon::parse($t->created_at)->toDateString(),
                ];
            })
            ->values()
            ->all();

        $flows = [
            'deposits' => $dollarIn,
            'withdrawals' => $dollarOut,
            'net_flow' => ($inCents - $outCents) / 100,
            'count' => $flowRows->count(),
            'recent' => $recentFlows,
        ];

        // ---- Trade quality + risk, on both bases -----------------------
        // Before fees under the plain keys, after fees under `*_net`: the page
        // leads with whichever basis its switch is on (after fees by default
        // since 2026-11-30). A trade that won on price and lost only through
        // its fee is a win on one basis and a loss on the other.
        $quality = $this->quality($past, 'pnl_gross');
        $qualityNet = $this->quality($past, 'pnl_net');
        // The days in view's % (saved days, or the chips' share of them) —
        // what the drawdown % is measured on, like Total Return.
        $viewPct = fn (string $key) => $dailyPnl->keys()->map(
            fn ($date) => $chipFiltered ? ($dailyPctFiltered[$date][$key] ?? null) : ($allDays[$date][$key] ?? null)
        )->all();
        $risk = $this->risk($dailyPnl, $viewPct('pct_gross'));
        $riskNet = $this->risk($dailyPnlNet, $viewPct('pct'));

        return response()->json([
            'success' => true,
            'analytics' => [
                'baseline' => round($baseline, 2),
                'current_capital' => round($currentCapital, 2),
                'total_unrealized' => round($totalUnrealized, 2),
                'total_realized' => round($totalRealized, 2),
                'total_realized_net' => round($totalRealizedNet, 2),
                'fees' => $fees,
                'total_return_abs' => round($totalReturnAbs, 2),
                'total_return_abs_net' => round($totalReturnAbsNet, 2),
                'filters' => [
                    // True once any chip is picked — the UI relabels the
                    // headline "Filtered Return" and drops the unrealized note.
                    'filtered' => $chipFiltered,
                    'available_symbols' => $availableSymbols,
                    'available_strategies' => $availableStrategies,
                ],
                'trading_days' => $tradingDays,
                'avg_daily_pnl' => $avgDailyPnl,
                'avg_daily_pnl_net' => $avgDailyPnlNet,
                'best_day' => $bestDay,
                'worst_day' => $worstDay,
                'daily_pnl' => $dailyPnl,
                'daily_pnl_net' => $dailyPnlNet,
                'daily_capital' => $dailyCapital,
                'daily_balance' => $dailyBalance,
                // Estimated commission on trades closed before fees were
                // recorded (TradingFee::NET_SINCE), per day — already inside
                // daily_balance, broken out so it can be shown.
                'daily_unrecorded_fees' => $dailyUnrecordedFees,
                'daily_flows' => $flowByDay,
                // Saved per-day % of the starting balance (`daily_returns`),
                // the P&L calendar's figure — summed by the Period Return.
                'daily_returns' => (object) $dailyReturns,
                // Only with a chip on: the selected trades' daily % (above).
                'daily_pct_filtered' => (object) $dailyPctFiltered,
                // Capital the account held before any transfer we have on
                // record — the walk's seed. NOT `baseline`, which is net flows
                // alone and leaves this out.
                'initial_deposit' => round($initialDeposit, 2),
                'day_of_week' => $dayOfWeek,
                'monthly' => $monthly,
                'by_symbol' => $bySymbol,
                'by_strategy' => $byStrategy,
                'by_exchange' => $byExchange,
                'flows' => $flows,
                'quality' => $quality,
                'quality_net' => $qualityNet,
                'risk' => $risk,
                'risk_net' => $riskNet,
            ],
        ]);
    }

    /**
     * One entry per strategy in view (2026-12-22, the admin's "Strategies"
     * sub-page): its money, win / loss figures and its return %.
     *
     * The % is the one every screen uses (ReturnCalculator, "one return %
     * everywhere"): the strategy's trades' share of each UTC day, the days
     * added — exactly what the page reads with that strategy's chip picked.
     * The money is still every trade's (balances walk everything), so the
     * strategies' %s add up to the page's Total Return, to the rounding of
     * each day to 2 dp. Plain keys are before fees, `*_net` after, like
     * `by_symbol`. Sorted by P&L after fees, best first.
     *
     * @param  Collection  $past  the trades in view (dates + chips)
     * @param  callable(object): bool  $passesChips
     * @return list<array<string, mixed>>
     */
    private function byStrategy(
        Collection $past,
        Collection $everyTrade,
        Collection $transactions,
        Collection $accounts,
        callable $passesChips,
        ?string $from,
        ?string $to,
    ): array {
        $out = [];
        foreach ($past->groupBy(fn ($p) => $this->strategyKey($p->strategy)) as $key => $rows) {
            $key = (string) $key;
            $keep = fn ($t) => $passesChips($t)
                && $this->strategyKey($t->strategy) === $key
                && $this->withinRange((string) $t->closed_at, $from, $to);
            $days = ReturnCalculator::days($everyTrade, $transactions, $accounts, $keep);
            $period = ReturnCalculator::period($days);
            $pcts = array_column($days, 'pct');
            $pctsGross = array_column($days, 'pct_gross');
            $measured = fn (array $p) => array_filter($p, fn ($v) => $v !== null) !== [];
            $gross = UserStatsService::tradeRatios($rows, 'pnl_gross');
            $net = UserStatsService::tradeRatios($rows, 'pnl_net');

            $out[] = [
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
        }
        usort($out, fn ($a, $b) => $b['realized_pnl_net'] <=> $a['realized_pnl_net']);

        return $out;
    }

    /**
     * Win / loss figures of the closed trades in view on one basis:
     * `pnl_gross` (before exchange fees) or `pnl_net` (after).
     *
     * @return array<string, int|float|null>
     */
    private function quality(Collection $past, string $field): array
    {
        $wins = $past->where($field, '>', 0);
        $losses = $past->where($field, '<', 0);
        $won = (float) $wins->sum($field);
        $lost = abs((float) $losses->sum($field));
        $count = $past->count();

        return [
            // Every closed trade, breakeven ones included (2026-12-05): the
            // card printed wins + losses, so a trade that closed at exactly
            // $0 vanished from "Total Trades" (284 against 289 elsewhere).
            'trades' => $count,
            'wins' => $wins->count(),
            'losses' => $losses->count(),
            'even' => $count - $wins->count() - $losses->count(),
            'win_rate' => $count ? round($wins->count() / $count * 100, 2) : 0.0,
            'profit_factor' => $lost > 0 ? round($won / $lost, 2) : null,
            'avg_win' => $wins->count() ? round($won / $wins->count(), 2) : 0.0,
            'avg_loss' => $losses->count() ? round(-$lost / $losses->count(), 2) : 0.0,
            'largest_win' => $count ? round(max(0.0, (float) $past->max($field)), 2) : 0.0,
            'largest_loss' => $count ? round(min(0.0, (float) $past->min($field)), 2) : 0.0,
            'expectancy' => $count ? round((float) $past->sum($field) / $count, 2) : 0.0,
        ];
    }

    /**
     * Drawdown, day streaks and the return-based ratios of one daily P&L
     * series (ascending by day) — the before-fees or the after-fees one.
     *
     * @param  Collection<string, float>  $dailyPnl
     * @param  list<float|null>  $dayPcts  the same days' % (ReturnCalculator), oldest first
     * @return array<string, int|float|null>
     */
    private function risk(Collection $dailyPnl, array $dayPcts): array
    {
        // Drawdown in dollars on the cumulative daily P&L curve.
        $equity = 0.0;
        $peak = 0.0;
        $maxDrawdownAbs = 0.0;
        foreach ($dailyPnl as $pnl) {
            $equity += $pnl;
            $peak = max($peak, $equity);
            $maxDrawdownAbs = max($maxDrawdownAbs, $peak - $equity);
        }
        // …and in % on the curve Total Return draws: the deepest fall of the
        // days' % added, in percentage points (2026-12-01; it was the dollar
        // drawdown over a capital walk seeded at deposits − withdrawals).
        $measured = array_filter($dayPcts, fn ($p) => $p !== null);
        $maxDrawdownPct = $measured ? ReturnCalculator::maxDrawdown($dayPcts) : null;

        // Streaks: longest runs of consecutive winning / losing days.
        $streaks = $this->stats->dayStreaks($dailyPnl);

        // Sharpe, Sortino and volatility on the same days' % as Total Return
        // and the drawdown above (ReturnCalculator::ratios, 2026-12-05) — the
        // dashboard reads the same function. They used to walk a curve seeded
        // at deposits − withdrawals, which a withdrawal shrank: 1,125%
        // "volatility" for a customer whose days moved ~1%.
        ['volatility' => $volatility, 'sharpe' => $sharpe, 'sortino' => $sortino]
            = ReturnCalculator::ratios($dayPcts);

        // Composite 0-100 heuristic (higher = better): centred at 55,
        // rewards Sharpe, penalises drawdown depth. Clamped to [0,100].
        $riskScore = $sharpe === null
            ? null
            : round(max(0.0, min(100.0, 55 + 12 * $sharpe - 0.4 * abs($maxDrawdownPct ?? 0))), 2);

        return [
            'max_drawdown_abs' => round($maxDrawdownAbs, 2),
            'max_drawdown_pct' => $maxDrawdownPct,
            'best_streak' => $streaks['max_win_streak_days'],
            'worst_streak' => $streaks['max_loss_streak_days'],
            'volatility' => $volatility,
            'sharpe' => $sharpe,
            'sortino' => $sortino,
            'risk_score' => $riskScore,
        ];
    }

    /* ================= Filter-input parsing ============================
     * Filters are a view preference, not a command: anything unparseable is
     * ignored so a malformed query still renders a page instead of a 422.
     * ==================================================================*/

    /** A 'YYYY-MM-DD' bound, or null when absent / malformed. */
    private function date(mixed $raw): ?string
    {
        $value = is_string($raw) ? trim($raw) : '';

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }

    /** Chips arrive as `symbols[]=A&symbols[]=B`; a bare scalar is tolerated. */
    private function chips(mixed $raw): array
    {
        $values = is_array($raw) ? $raw : (is_string($raw) && $raw !== '' ? [$raw] : []);

        $out = [];
        foreach ($values as $value) {
            if (! is_string($value)) {
                continue;
            }
            $value = trim($value);
            if ($value !== '') {
                $out[] = $value;
            }
        }

        return array_values(array_unique($out));
    }

    /** Exclude is the default — it is the non-destructive reading of a chip. */
    private function mode(mixed $raw): string
    {
        return $raw === 'include' ? 'include' : 'exclude';
    }

    /** An empty selection passes everything, matching "no chips = no filter". */
    private function passes(array $selected, string $mode, string $value): bool
    {
        if ($selected === []) {
            return true;
        }

        $has = in_array($value, $selected, true);

        return $mode === 'include' ? $has : ! $has;
    }

    /** Untagged trades still need a chip, or they could never be filtered. */
    private function strategyKey(?string $raw): string
    {
        $key = trim((string) $raw);

        return $key === '' ? self::UNTAGGED : $key;
    }

    /** Inclusive on both ends, compared on the close DATE only. */
    private function withinRange(string $closedAt, ?string $from, ?string $to): bool
    {
        $day = substr($closedAt, 0, 10);

        return ($from === null || $day >= $from) && ($to === null || $day <= $to);
    }
}
