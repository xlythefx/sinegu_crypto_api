<?php

namespace App\Http\Controllers;

use App\Models\UserCredential;
use App\Services\Exchanges\ExchangeSchema;
use App\Services\Pnl\DailyReturnStore;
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
    private const DOLLAR_CURRENCIES = ['USDT', 'USDC', 'USD', 'FDUSD', 'BUSD'];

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
        $symbols = $this->chips($request->query('symbols'));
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

        $passesChips = fn ($p) => $this->passes($symbols, $symbolMode, trim((string) $p->symbol))
            && $this->passes($strategies, $strategyMode, $this->strategyKey($p->strategy));

        // Date-scoped but NOT chip-scoped: this is what the chip lists are built
        // from, so a chip never vanishes the moment you click it.
        $inRange = $everyTrade->filter(
            fn ($p) => $this->withinRange((string) $p->closed_at, $from, $to)
        );

        // The fully filtered set every metric below is computed from.
        $past = $inRange->filter($passesChips)->values();

        // Chip-filtered but ALL-TIME — only the Return on Deposit card uses it.
        $allTimeChipped = $everyTrade->filter($passesChips)->values();

        $availableSymbols = $inRange
            ->map(fn ($p) => trim((string) $p->symbol))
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
        // Deliberately all-time: committed capital is a lifetime figure, so
        // narrowing the date range must not shrink the denominator.
        $deposits = (float) $transactions->where('type', 'DEPOSIT')->sum('amount');
        $withdrawals = (float) $transactions->where('type', 'WITHDRAWAL')->sum('amount');
        $baseline = $deposits - $withdrawals;

        $currentCapital = (float) $accounts->sum('balance');
        $totalUnrealized = (float) $accounts->sum('unrealized_pnl');
        $totalRealized = (float) $past->sum('pnl_gross');
        $totalRealizedNet = (float) $past->sum('pnl_net');
        $fees = UserStatsService::feeSummary($past);

        // Open positions carry a symbol but no strategy tag, so unrealized P&L
        // cannot be attributed to a chip selection. Whenever a chip filter is
        // active the headline drops to the filtered *realized* return instead
        // of mixing filtered realized with whole-account unrealized.
        $chipFiltered = $symbols !== [] || $strategies !== [];
        $totalReturnAbs = $chipFiltered ? $totalRealized : $totalRealized + $totalUnrealized;
        $totalReturnAbsNet = $chipFiltered ? $totalRealizedNet : $totalRealizedNet + $totalUnrealized;
        $totalReturnPct = $baseline > 0 ? round($totalReturnAbs / $baseline * 100, 2) : null;

        // ---- Return on deposit ----------------------------------------
        // Realized P&L measured against money actually paid in: deposits only,
        // withdrawals ignored. Honors the chip filters but stays all-time —
        // a deposit is a lifetime concept, so the date range is not applied.
        $depositRealized = (float) $allTimeChipped->sum('pnl_gross');
        $returnOnDeposit = [
            'pct' => $deposits > 0 ? round($depositRealized / $deposits * 100, 2) : null,
            'realized' => round($depositRealized, 2),
            'realized_net' => round((float) $allTimeChipped->sum('pnl_net'), 2),
            'deposits' => round($deposits, 2),
            'trades' => $allTimeChipped->count(),
        ];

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
        // trade) no longer applies: the selected trades' own daily %, on the
        // same bases as the saved days (UserStatsService::dayPercents — the
        // balance each trade was sized on, else the day's start).
        $dailyPctFiltered = [];
        if ($chipFiltered) {
            $own = UserStatsService::singleCapital($everyTrade, $accounts);
            foreach ($past->groupBy(fn ($p) => Carbon::parse($p->closed_at)->toDateString()) as $date => $rows) {
                [$pct, $pctGross] = UserStatsService::dayPercents($rows, $dailyCapital[$date] ?? null, $own);
                $dailyPctFiltered[$date] = ['pct' => $pct, 'pct_gross' => $pctGross];
            }
            ksort($dailyPctFiltered);
        }

        // The saved daily percentages the Date Range card ADDS up. Saved from
        // the trades and flows already loaded above (no extra query), through
        // the same function as the P&L calendar's cells, then read back — what
        // the page presents is what the table holds. All-time and chip-free on
        // purpose: a stored day is the calendar's day, whatever this view is
        // narrowed to; the card decides which days to add.
        $this->returns->sync(
            $uniId,
            $exchange,
            UserStatsService::dailyReturns($everyTrade, $flowByDay, $accounts),
        );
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

        // ---- Per-symbol breakdown (top 12 by |realized P&L|) ----------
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
        $bySymbol = array_slice($bySymbol, 0, 12);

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
        // The card's dollar totals count dollar currencies only; `baseline`
        // above is unchanged, so no other figure on the page moves.
        $isDollar = fn ($t) => in_array(strtoupper((string) ($t->currency ?: 'USDT')), self::DOLLAR_CURRENCIES, true);
        $dollarTx = $transactions->filter($isDollar);
        $dollarIn = (float) $dollarTx->where('type', 'DEPOSIT')->sum('amount');
        $dollarOut = (float) $dollarTx->where('type', 'WITHDRAWAL')->sum('amount');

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
            'deposits' => round($dollarIn, 2),
            'withdrawals' => round($dollarOut, 2),
            'net_flow' => round($dollarIn - $dollarOut, 2),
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
        $risk = $this->risk($dailyPnl, $baseline);
        $riskNet = $this->risk($dailyPnlNet, $baseline);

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
                'total_return_pct' => $totalReturnPct,
                'return_on_deposit' => $returnOnDeposit,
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
            'wins' => $wins->count(),
            'losses' => $losses->count(),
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
     * @return array<string, int|float|null>
     */
    private function risk(Collection $dailyPnl, float $baseline): array
    {
        // Drawdown on the cumulative daily P&L curve, seeded at baseline.
        $equity = $baseline;
        $peak = $baseline;
        $maxDrawdownAbs = 0.0;
        $peakAtMaxDrawdown = $baseline;
        foreach ($dailyPnl as $pnl) {
            $equity += $pnl;
            if ($equity > $peak) {
                $peak = $equity;
            }
            $drawdown = $peak - $equity;
            if ($drawdown > $maxDrawdownAbs) {
                $maxDrawdownAbs = $drawdown;
                $peakAtMaxDrawdown = $peak;
            }
        }
        $maxDrawdownPct = $peakAtMaxDrawdown > 0
            ? round($maxDrawdownAbs / $peakAtMaxDrawdown * 100, 2)
            : null;

        // Streaks: longest runs of consecutive winning / losing days.
        $streaks = $this->stats->dayStreaks($dailyPnl);

        // Return-based ratios from daily fractional returns: walk an equity
        // curve seeded at baseline; each day's return is pnl / equity BEFORE
        // that day's P&L. Days with equity <= 0 are skipped (no meaningful
        // return when underwater / no capital).
        $returns = [];
        $equityR = $baseline;
        foreach ($dailyPnl as $pnl) {
            if ($equityR > 0) {
                $returns[] = $pnl / $equityR;
            }
            $equityR += $pnl;
        }

        $n = count($returns);
        $annualize = sqrt(252);
        $volatility = null;
        $sharpe = null;
        $sortino = null;
        $riskScore = null;

        if ($n >= 2) {
            $mean = array_sum($returns) / $n;

            // Sample standard deviation (denominator n-1).
            $sumSq = 0.0;
            foreach ($returns as $r) {
                $sumSq += ($r - $mean) ** 2;
            }
            $sd = sqrt($sumSq / ($n - 1));

            if ($sd > 0) {
                $volatility = round($sd * $annualize * 100, 2);
                $sharpe = round(($mean / $sd) * $annualize, 2);
            }

            // Downside deviation: sqrt( sum(min(r,0)^2) / n ). No losing
            // days => 0 => Sortino undefined (null, not infinite).
            $downSq = 0.0;
            foreach ($returns as $r) {
                $downSq += (min($r, 0.0)) ** 2;
            }
            $downsideDev = sqrt($downSq / $n);
            if ($downsideDev > 0) {
                $sortino = round(($mean / $downsideDev) * $annualize, 2);
            }

            // Composite 0-100 heuristic (higher = better): centred at 55,
            // rewards Sharpe, penalises drawdown depth. Clamped to [0,100].
            if ($sharpe !== null) {
                $rawScore = 55 + 12 * $sharpe - 0.4 * abs($maxDrawdownPct ?? 0);
                $riskScore = round(max(0.0, min(100.0, $rawScore)), 2);
            }
        }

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
