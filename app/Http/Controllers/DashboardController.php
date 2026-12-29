<?php

namespace App\Http\Controllers;

use App\Services\Billing\MonthFeeEstimate;
use App\Services\Positions\EntryStreak;
use App\Services\Returns\ReturnCalculator;
use App\Services\UserStatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class DashboardController extends Controller
{
    public function __construct(private UserStatsService $stats, private MonthFeeEstimate $monthFee) {}

    /**
     * The `?exchange=` filter every endpoint here honours: the dashboard's
     * top-bar pills. Missing/'all' pools every supported exchange; a venue
     * name narrows to it; a venue we have no tables for (bybit) is a 400
     * rather than a silent Binance answer under a MEXC label.
     *
     * @return string|JsonResponse  the normalized scope, or the error response
     */
    private function exchangeScope(Request $request): string|JsonResponse
    {
        $exchange = UserStatsService::normalizeExchange($request->query('exchange'));
        if ($exchange === null) {
            return response()->json([
                'success' => false,
                'error' => 'EXCHANGE_NOT_SUPPORTED',
                'message' => 'That exchange is not available yet.',
            ], 400);
        }

        return $exchange;
    }

    /**
     * GET /api/dashboard/asset-performance?exchange=
     * Per-asset trading metrics + cumulative-P&L equity series, ranked by
     * total P&L. Mirrors the mother dashboard's UserAssetPerformance math.
     */
    public function assetPerformance(Request $request): JsonResponse
    {
        $exchange = $this->exchangeScope($request);
        if ($exchange instanceof JsonResponse) {
            return $exchange;
        }
        $uniId = $request->user()->uni_id;

        $accounts = $this->stats->displayAccounts($uniId, $exchange);
        $balance = (float) $accounts->sum('balance') + (float) $accounts->sum('unrealized_pnl');

        // Same account scope as $balance above — see
        // UserStatsService::displayApiKeys().
        // BASIS: both. The plain keys are before exchange fees, `net` holds the
        // same figures after them, and each curve point carries
        // `cumulative_net` beside `cumulative` — the page leads with whichever
        // basis its switch is on (after fees by default since 2026-11-30).
        $past = UserStatsService::withFeeBasis($this->stats->pastPositions($accounts));
        // Stamps every trade's share of its day's % (ReturnCalculator): a
        // coin's return is its trades' shares added, so the coins add up to
        // the account's return (2026-12-01; it was P&L over today's balance).
        UserStatsService::dailyReturns($past, $this->stats->transactions($accounts, UserStatsService::FLOW_COLUMNS), $accounts);
        $share = fn (Collection $trades, string $field) => round(
            (float) $trades->sum(fn ($t) => (float) ($t->$field ?? 0.0)), 2,
        );

        $assets = [];
        // One coin is one row, whatever each venue calls it (LTCUSDT on
        // Binance, LTC_USDT on MEXC): grouped on the raw symbol it was listed
        // twice. The row keeps the first spelling seen for its label.
        foreach ($past->groupBy(fn ($t) => UserStatsService::coinKey($t->symbol)) as $symbol => $trades) {
            $gross = $this->assetStats($trades, 'pnl_gross') + [
                'return_pct' => $share($trades, 'day_share_gross'),
                // The deepest fall of the coin's return, in % points.
                'max_drawdown_pct' => ReturnCalculator::maxDrawdown($trades->pluck('day_share_gross')),
            ];
            $series = [];
            $cumulative = 0.0;
            $cumulativeNet = 0.0;
            foreach ($trades as $t) {
                $cumulative += (float) $t->pnl_gross;
                $cumulativeNet += (float) $t->pnl_net;
                $series[] = [
                    'date' => (string) $t->closed_at,
                    'cumulative' => round($cumulative, 2),
                    'cumulative_net' => round($cumulativeNet, 2),
                ];
            }

            $assets[] = [
                'ticker' => $symbol,
                'total_trades' => $trades->count(),
                ...$gross,
                'total_pnl_net' => round($cumulativeNet, 2),
                'fees' => round((float) $trades->sum('pnl_fee'), 2),
                // The same figures after exchange fees (2026-11-30): a trade
                // that won on price and lost through its fee is a loss here.
                'net' => $this->assetStats($trades, 'pnl_net') + [
                    'return_pct' => $share($trades, 'day_share'),
                    'max_drawdown_pct' => ReturnCalculator::maxDrawdown($trades->pluck('day_share')),
                ],
                'equity_series' => $series,
            ];
        }

        usort($assets, fn ($a, $b) => $b['total_pnl'] <=> $a['total_pnl']);

        return response()->json([
            'success' => true,
            'exchange' => $exchange,
            'balance' => round($balance, 2),
            'assets' => $assets,
        ]);
    }

    /**
     * One asset's trade figures on one basis: `pnl_gross` (before exchange
     * fees) or `pnl_net` (after). `profit_factor` null = no losing trade yet.
     * A close still waiting for its result counts in none of them.
     *
     * @return array<string, int|float|null>
     */
    private function assetStats(Collection $trades, string $field): array
    {
        $trades = $trades->whereNotNull($field);
        $wins = [];
        $losses = [];
        $cumulative = 0.0;
        $peak = 0.0;
        $maxDrawdown = 0.0;
        $winStreak = 0;
        $maxWinStreak = 0;

        foreach ($trades as $t) {
            $pnl = (float) $t->$field;
            $cumulative += $pnl;
            $peak = max($peak, $cumulative);
            $maxDrawdown = max($maxDrawdown, $peak - $cumulative);

            if ($pnl > 0) {
                $wins[] = $pnl;
                $winStreak++;
                $maxWinStreak = max($maxWinStreak, $winStreak);
            } elseif ($pnl < 0) {
                $losses[] = abs($pnl);
                $winStreak = 0;
            } else {
                $winStreak = 0;
            }
        }

        $won = array_sum($wins);
        $lost = array_sum($losses);
        $count = $trades->count();

        return [
            'wins' => count($wins),
            'losses' => count($losses),
            'winrate' => $count ? round(count($wins) / $count * 100, 1) : 0,
            'total_pnl' => round($won - $lost, 2),
            'profit_factor' => $lost > 0 ? round($won / $lost, 2) : null,
            'max_drawdown' => round($maxDrawdown, 2),
            'avg_win' => count($wins) ? round($won / count($wins), 2) : 0,
            'avg_loss' => count($losses) ? round($lost / count($losses), 2) : 0,
            'largest_win' => count($wins) ? round(max($wins), 2) : 0,
            'largest_loss' => count($losses) ? round(max($losses), 2) : 0,
            'max_win_streak' => $maxWinStreak,
        ];
    }

    /**
     * GET /api/dashboard/daily-pnl?exchange=&coins=
     * The authenticated user's closed-trade P&L grouped by calendar day, each
     * day carrying its individual trades — feeds the dashboard P&L calendar
     * (grid coloring + the per-day trades modal).
     */
    public function dailyPnl(Request $request): JsonResponse
    {
        $exchange = $this->exchangeScope($request);
        if ($exchange instanceof JsonResponse) {
            return $exchange;
        }

        return response()->json([
            'success' => true,
            'exchange' => $exchange,
            'coins' => UserStatsService::coinKeys($this->coins($request)),
            'days' => $this->stats->dailyPnlDays($request->user()->uni_id, $exchange, $this->coins($request)),
        ]);
    }

    /**
     * GET /api/binance/positions?exchange=
     * Current open positions for the authenticated user on every connected
     * account, each row stamped `exchange` and `strategy` (what opened it).
     * The path keeps its historical name; the rows have not been Binance-only
     * since MEXC landed.
     */
    public function openPositions(Request $request): JsonResponse
    {
        $exchange = $this->exchangeScope($request);
        if ($exchange instanceof JsonResponse) {
            return $exchange;
        }

        $rows = $this->stats->openPositions(
            $this->stats->displayAccounts($request->user()->uni_id, $exchange),
            [
                'id', 'api_key', 'symbol', 'position_side', 'position_amt',
                'entry_price', 'mark_price', 'unrealized_profit', 'notional',
                'update_time',
            ],
        );
        // Which strategy opened each one, so the page's strategy filter can
        // narrow open positions too (it narrowed closed trades only until
        // 2026-12-29). Null = no strategy on record.
        $openedBy = UserStatsService::openStrategyTags($rows);
        $rows = $rows->map(function (object $row) use ($openedBy) {
            $row->strategy = $openedBy[UserStatsService::openSlot($row)] ?? null;
            // The account's API key joins a row to its account; the page has
            // no use for it, and it is a credential half (2026-12-19 audit:
            // it was sent on every row, into every HAR file and screenshot).
            unset($row->api_key);

            return $row;
        })->values();

        return response()->json(['success' => true, 'exchange' => $exchange, 'positions' => $rows]);
    }

    /**
     * GET /api/binance/past-positions?exchange=
     * Closed positions for the authenticated user, newest first, every
     * exchange's table merged and each row stamped `exchange`.
     *
     * `realized_pnl` is NET of `exchange_fee` for closes from
     * TradingFee::NET_SINCE on — the figure the customer's own exchange app
     * shows — and GROSS, with a null fee, for anything earlier. Both columns
     * are sent so the UI can explain the difference rather than just quoting
     * a smaller number.
     */
    public function pastPositions(Request $request): JsonResponse
    {
        $exchange = $this->exchangeScope($request);
        if ($exchange instanceof JsonResponse) {
            return $exchange;
        }

        $accounts = $this->stats->displayAccounts($request->user()->uni_id, $exchange);
        $rows = UserStatsService::withFeeBasis($this->stats->pastPositions(
            $accounts,
            [
                'id', 'api_key', 'symbol', 'position_side', 'position_amt',
                'entry_price', 'exit_price', 'realized_pnl', 'exchange_fee', 'fee_source',
                'side', 'order_id', 'closed_at', 'strategy', 'entry_balance',
                ...EntryStreak::COLUMNS,
            ],
        ));
        // Stamps what each trade added to its day's % (ReturnCalculator), the
        // figure the table prints beside its P&L — so the trades in view add
        // up to the Total Return — never P&L over deposits (2026-12-01).
        UserStatsService::dailyReturns($rows, $this->stats->transactions($accounts, UserStatsService::FLOW_COLUMNS), $accounts);

        $rows = $rows->map(function (object $row) {
            // A customer reads whether a streak set the size and which way —
            // never the sizes themselves (base_size and the ladder stay staff-only).
            $row->streak = EntryStreak::forCustomer($row);
            $row->pct = isset($row->day_share) ? round($row->day_share, 2) : null;
            $row->pct_gross = isset($row->day_share_gross) ? round($row->day_share_gross, 2) : null;
            // api_key: needed above to walk each account's balance, never by
            // the page (see openPositions).
            foreach ([...EntryStreak::COLUMNS, 'api_key', 'entry_balance', 'pnl_net', 'pnl_fee', 'fee_known', 'pnl_gross',
                'trade_pct', 'trade_pct_gross', 'day_share', 'day_share_gross'] as $col) {
                unset($row->$col);
            }

            return $row;
        })->sortByDesc('closed_at')->values();

        return response()->json(['success' => true, 'exchange' => $exchange, 'positions' => $rows]);
    }

    /**
     * GET /api/dashboard/summary?exchange=&coins=
     * Everything the trading dashboard renders, computed from the connected
     * accounts' `{exchange}_*` tables — every exchange pooled, or the one the
     * top-bar filter names. `coins` narrows every trade figure to those coins
     * (the floating coin filter); the balance, HWM and invoices stay whole.
     */
    public function summary(Request $request): JsonResponse
    {
        $exchange = $this->exchangeScope($request);
        if ($exchange instanceof JsonResponse) {
            return $exchange;
        }

        $summary = $this->stats->summary($request->user()->uni_id, $exchange, null, $this->coins($request));

        // "Fee this month": the estimate for the RUNNING month. The summary's
        // own figure sums invoices for this month, which cannot exist until
        // it has ended — so the customer's card read $0.00 always (the admin
        // profile had the same fault until 2026-11-11). One estimate, shared.
        $estimate = $this->monthFee->forUser($request->user(), $exchange);
        $summary['commissions'] = [
            'total' => $estimate['total'] ?? 0.0,
            'month' => $estimate['month'],
            'rows' => $estimate['rows'],
            // False = this account is not billed (staff, master) or the
            // figure could not be worked out; the card then shows the note.
            'estimate' => $estimate['billed'] && $estimate['total'] !== null,
            'note' => $estimate['note'],
        ];

        return response()->json(['success' => true, 'summary' => $summary]);
    }

    /**
     * The dashboard's coin filter: `coins=LTCUSDT,RENDER_USDT` or
     * `coins[]=…`. Absent or empty = every coin. Keys are normalised by
     * UserStatsService::coinKeys (LTC_USDT = LTCUSDT).
     *
     * @return list<mixed>
     */
    private function coins(Request $request): array
    {
        $raw = $request->query('coins');
        if (is_string($raw)) {
            return explode(',', $raw);
        }

        return is_array($raw) ? array_values($raw) : [];
    }
}
