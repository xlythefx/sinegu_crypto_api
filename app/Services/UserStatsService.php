<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\UserCredential;
use App\Services\Analytics\StrategyBreakdown;
use App\Services\Exchanges\ExchangeSchema;
use App\Services\Pnl\TradingFee;
use App\Services\Returns\ReturnCalculator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Per-user (uni_id) trading statistics shared by the user dashboard and the
 * admin user-detail endpoints, so both compute identical numbers.
 *
 * Every read here spans EVERY supported exchange by default (Binance + MEXC
 * today, each in its own `{x}_*` tables) and narrows to one when the caller
 * passes the venue the dashboard's top-bar filter names. The scope is decided
 * ONCE, in displayAccounts(): rows come back stamped with `exchange`, and
 * pastPositions() / transactions() follow that stamp to the right table per
 * account — so a screen can never sum MEXC equity beside Binance-only P&L.
 */
class UserStatsService
{
    /**
     * The exchanges a per-user read spans: all supported ones for null/'all',
     * else exactly the one named. Unknown names throw — controllers validate
     * with normalizeExchange() first and answer 400.
     *
     * @return list<string>
     */
    public static function exchanges(?string $exchange = null): array
    {
        return $exchange === null || $exchange === 'all'
            ? ExchangeSchema::supported()
            : [ExchangeSchema::for($exchange)->exchange];
    }

    /**
     * A `?exchange=` query value → 'all' | a supported exchange, or null when
     * it names nothing we have tables for (bybit, a typo). Missing means all.
     */
    public static function normalizeExchange(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return 'all';
        }
        if (! is_string($raw)) {
            return null;
        }
        $value = strtolower(trim($raw));

        return $value === 'all' || ExchangeSchema::isSupported($value) ? $value : null;
    }

    /**
     * Accounts whose money a user's dashboard should show: everything still
     * connected (`deleted_at IS NULL`) on the exchange(s) asked for, each row
     * stamped with its `exchange`.
     *
     * Deliberately NOT filtered by `demo` or `enabled`, because the realized
     * P&L / trade history on the same screens is keyed by uni_id alone. When
     * this filtered demo accounts out, a testnet user saw $0.00 equity beside
     * a real P&L figure — and the percentage divided by the `max($equity, 1)`
     * fallback, producing nonsense like +17515%. `enabled` is excluded for the
     * same reason: the overdue-invoice job flips it to stop trading, and that
     * must not make a user's balance look like it vanished.
     *
     * Who may TRADE is a separate question, answered by EngineController
     * (enabled + non-sandbox + owner not suspended). Billing is likewise
     * independent — invoices are generated per account, demo opt-in.
     *
     * **Real money wins (2026-12-05).** When the scope holds a real-money
     * account, demo accounts in it are left out: the master's "All
     * exchanges" pooled his Bybit DEMO account (~$99,762 of play money) with
     * his real Binance one, so Current Capital read ~$109k against ~$9k real,
     * every % was weighted 10:1 towards a demo account that never traded, and
     * November read +0.21% beside Monthly earnings' +1.60%. A demo account
     * still shows on its own — the scope of its venue (`?exchange=bybit`), or
     * a user whose accounts are all demo — so the $0.00-beside-real-P&L
     * problem above cannot come back: the trades and the balance always
     * describe the same accounts.
     */
    public function displayAccounts(string $uniId, ?string $exchange = null): Collection
    {
        $rows = collect();
        foreach (self::exchanges($exchange) as $ex) {
            $rows = $rows->concat(
                DB::table(ExchangeSchema::for($ex)->accountsTable)
                    ->where('uni_id', $uniId)
                    ->whereNull('deleted_at')
                    ->get()
                    ->each(fn ($a) => $a->exchange = $ex)
            );
        }

        return self::realMoneyFirst($rows)->values();
    }

    /**
     * The accounts whose money a screen pools: the real-money ones when there
     * are any, else (all demo) every one. See displayAccounts().
     */
    public static function realMoneyFirst(Collection $accounts): Collection
    {
        $real = $accounts->filter(fn ($a) => ! (bool) ($a->demo ?? false));

        return $real->isNotEmpty() ? $real : $accounts;
    }

    /**
     * The api_keys behind displayAccounts() — the scope every per-user trade
     * and funding query must use.
     *
     * Trade and transaction rows carry `uni_id` denormalized, so scoping them
     * by uni_id alone counts rows belonging to accounts displayAccounts() has
     * already excluded. Disconnecting an account soft-deletes it but leaves its
     * trades behind, so its P&L kept being reported beside an equity figure
     * that no longer included that account — one screen describing two
     * different sets of money.
     *
     * Same accounts as displayAccounts(), demo rule included: equity and
     * P&L have to agree, so the keys never differ from the balances.
     *
     * Prefer pastPositions() / transactions(), which pair each key with its
     * own exchange's table; this flat list is for callers that already know
     * which table they are reading.
     *
     * @return list<string>
     */
    public function displayApiKeys(string $uniId, ?string $exchange = null): array
    {
        return $this->displayAccounts($uniId, $exchange)->pluck('api_key')->all();
    }

    /**
     * Closed trades of the given accounts, read from each account's own
     * exchange table and merged oldest-first, every row stamped `exchange`.
     * Accounts come from displayAccounts() (or allAccounts()); a row without
     * the stamp is treated as Binance, the only table that predates it.
     */
    public function pastPositions(Collection $accounts, array $columns = ['*']): Collection
    {
        return $this->perExchange($accounts, fn (ExchangeSchema $s) => $s->pastPositions, $columns)
            ->sortBy('closed_at')
            ->values();
    }

    /**
     * Deposits / withdrawals of the given accounts, per exchange table,
     * oldest-first, stamped `exchange`.
     */
    public function transactions(Collection $accounts, array $columns = ['*']): Collection
    {
        return $this->perExchange($accounts, fn (ExchangeSchema $s) => $s->transactions, $columns)
            ->sortBy('created_at')
            ->values();
    }

    /**
     * Open positions of the given accounts, per exchange table, stamped
     * `exchange`, ordered by symbol.
     */
    public function openPositions(Collection $accounts, array $columns = ['*']): Collection
    {
        return $this->perExchange($accounts, fn (ExchangeSchema $s) => $s->positions, $columns)
            ->sortBy('symbol')
            ->values();
    }

    /**
     * One query per exchange present in $accounts against the table $table
     * picks off that exchange's schema, keyed by the api_keys of that
     * exchange's accounts only — a Binance key is never looked up in
     * `mexc_pastpositions` and vice versa.
     */
    private function perExchange(Collection $accounts, callable $table, array $columns): Collection
    {
        $rows = collect();
        foreach ($accounts->groupBy(fn ($a) => $a->exchange ?? 'binance') as $exchange => $group) {
            $schema = ExchangeSchema::for($exchange);
            $rows = $rows->concat(
                DB::table($table($schema))
                    ->whereIn('api_key', $group->pluck('api_key')->all())
                    ->get($columns)
                    ->each(fn ($r) => $r->exchange = $exchange)
            );
        }

        return $rows;
    }

    /**
     * Every exchange account on every supported exchange, including
     * soft-deleted (disconnected) ones, newest first, each model stamped
     * `exchange` — feeds the admin account cards.
     */
    public function allAccounts(string $uniId)
    {
        $rows = collect();
        foreach (ExchangeSchema::supported() as $ex) {
            $model = ExchangeSchema::for($ex)->accountModel;
            $rows = $rows->concat(
                $model::withTrashed()
                    ->where('uni_id', $uniId)
                    ->get()
                    ->each(fn ($a) => $a->exchange = $ex)
            );
        }

        return $rows->sortByDesc('created_at')->values();
    }

    /**
     * The dashboard's equity curve: one point per TRADING DAY, shaped by
     * realized P&L alone and anchored so the last point IS the live equity.
     *
     * Shape and level are computed separately, and that separation is the whole
     * design:
     *
     *  - **Shape** is the daily realized P&L walk over $base. Deposits and
     *    withdrawals are not points on this line; they only move $base. The
     *    chart therefore answers "what did trading do to the capital", and a
     *    withdrawal can never draw itself as a crash.
     *  - **Level** is pinned by a single constant offset, `$equity - $lastCum`,
     *    applied to every point. Shifting the whole series preserves each day's
     *    move exactly while landing the final point on the balance the exchange
     *    itself reports — the one figure here that is not a reconstruction.
     *
     * This replaced a replay of funding + trades accumulated from zero, which
     * could not be made honest. That curve was only ever as complete as
     * `binance_transactions`, and the transfers poller asks Binance for the last
     * three days only: an account trading before it was connected has no early
     * funding rows, so the replay opened at whatever its first trade happened to
     * make. On the live master that was **$2.52** against ~1,050 of real
     * capital, and the drawdown divided by it to publish −3392%. Anchoring
     * needs no complete ledger — unseen transfers, commissions and funding fees
     * all land in the one offset instead of bending the line.
     *
     * Pure (no DB, no clock) so the shape is testable.
     *
     * @param  Collection  $dailyPnl  date string => net realized P&L, ascending
     * @param  float  $base    committed capital (adjustedDeposit)
     * @param  float  $equity  live account equity, the anchor
     */
    public static function buildDailyEquityCurve(Collection $dailyPnl, float $base, float $equity): array
    {
        $curve = [];
        $running = $base;
        foreach ($dailyPnl as $date => $pnl) {
            $running += (float) $pnl;
            $at = Carbon::parse($date)->endOfDay();
            $curve[] = [
                'date' => $at->toDateString(),
                'at' => $at->toIso8601String(),
                'equity' => $running,
            ];
        }

        if ($curve === []) {
            // Funded, nothing closed yet: a single point at today's equity.
            $now = Carbon::now();

            return [[
                'date' => $now->toDateString(),
                'at' => $now->toIso8601String(),
                'equity' => round($equity, 2),
            ]];
        }

        $offset = $equity - $running;

        return array_map(fn (array $p) => [
            'date' => $p['date'],
            'at' => $p['at'],
            'equity' => round($p['equity'] + $offset, 2),
        ], $curve);
    }

    /**
     * Win rate, profit factor, expectancy and average R:R of closed trades on
     * ONE basis: `pnl_gross` (before exchange fees) or `pnl_net` (after), the
     * fields withFeeBasis() stamps. A trade that won on price and lost only
     * through its fee is a win on one basis and a loss on the other, so the
     * two sets differ by more than the fee total. A close whose result is not
     * in yet (NULL) counts in none of them.
     *
     * @return array{win_rate: ?float, profit_factor: ?float, expectancy: ?float, avg_rr: ?float}
     */
    public static function tradeRatios(Collection $past, string $field): array
    {
        // Counted, a close still waiting for its P&L pulled the win rate down
        // until the figure arrived (2026-12-29).
        $past = $past->whereNotNull($field);
        $wins = $past->where($field, '>', 0);
        $losses = $past->where($field, '<', 0);
        $won = (float) $wins->sum($field);
        $lost = abs((float) $losses->sum($field));
        $count = $past->count();

        return [
            'win_rate' => $count ? round($wins->count() / $count * 100, 1) : null,
            'profit_factor' => $lost > 0 ? round($won / $lost, 2) : null,
            'expectancy' => $count ? round((float) $past->sum($field) / $count, 2) : null,
            'avg_rr' => ($losses->count() && $wins->count() && $lost > 0)
                ? round(($won / $wins->count()) / ($lost / $losses->count()), 1)
                : null,
        ];
    }

    /**
     * Stamp every closed-trade row with BOTH P&L bases, so a screen can show
     * the strategy's result before exchange fees and still say what landed.
     *
     * `realized_pnl` on the row is what the account received — net of the
     * exchange's commission + funding from TradingFee::NET_SINCE on, gross
     * before it (a decision, see TradingFee). This adds:
     *  - `pnl_net`    the stored figure, as a float (null while unbackfilled)
     *  - `pnl_fee`    the fee taken out of it; 0.0 when none is recorded
     *  - `fee_known`  whether a fee is recorded at all — false on every
     *                 pre-cutoff row, so a total of `pnl_fee` across the
     *                 cutoff is "fees we know of", not "fees paid"
     *  - `pnl_gross`  pnl_net + pnl_fee: the price move alone, the number the
     *                 trading dashboard and analytics lead with
     *
     * Nothing here reads the DB; the caller's query decides the rows.
     */
    public static function withFeeBasis(Collection $rows): Collection
    {
        return $rows->map(function ($p) {
            $net = $p->realized_pnl === null ? null : (float) $p->realized_pnl;
            $fee = $p->exchange_fee === null ? null : (float) $p->exchange_fee;
            $p->pnl_net = $net;
            $p->pnl_fee = $fee ?? 0.0;
            $p->fee_known = $fee !== null;
            $p->pnl_gross = $net === null ? null : round($net + ($fee ?? 0.0), 8);

            return $p;
        });
    }

    /**
     * The fee block every before-fees screen carries beside its totals: how
     * much the exchange took out of the rows shown, and how many of those rows
     * have no fee on record (history before the cutoff), so the UI can say
     * "fees recorded from …" instead of printing a total that quietly omits
     * a third of the trades.
     */
    public static function feeSummary(Collection $rows): array
    {
        $known = $rows->where('fee_known', true)->count();

        return [
            'total' => round((float) $rows->sum('pnl_fee'), 2),
            'trades_with_fee' => $known,
            'trades_without_fee' => $rows->count() - $known,
            'since' => Carbon::parse(TradingFee::NET_SINCE)->toDateString(),
        ];
    }

    /**
     * The full trading-dashboard summary block (GET /dashboard/summary).
     *
     * BASIS: every P&L-derived figure here — the metrics rail, the equity
     * curve, the by-asset / by-strategy series, the period breakdown — is
     * computed BEFORE exchange fees (`pnl_gross`), because the dashboard's
     * question is "how did the strategy do", and fees are a cost of running
     * it, not a property of it. Each money figure ships its after-fees twin
     * (`*_net`, `equity` beside `equity_gross`, `cum_net` beside `cum`) so the
     * UI can show the three-line breakdown on hover; `realized_pnl` /
     * `total_pnl` keep their after-fees meaning for the readers that list
     * trades beside them (Positions page, admin user detail).
     *
     * SCOPE: $exchange is the top-bar filter — null/'all' pools every
     * supported exchange into one portfolio (equity summed, closed trades
     * merged, one commissions row per venue); a venue name narrows every
     * figure to that venue's accounts and tables alone. The payload names the
     * scope it was computed for (`exchange`, `exchanges`, `accounts`).
     */
    public function summary(string $uniId, ?string $exchange = null, ?Collection $accounts = null, array $coins = []): array
    {
        $exchanges = self::exchanges($exchange);
        $accounts ??= $this->displayAccounts($uniId, $exchange);

        $balance = (float) $accounts->sum('balance');
        $unrealized = (float) $accounts->sum('unrealized_pnl');
        $equity = $balance + $unrealized;

        // Scoped by the same accounts that produced $equity above, not by
        // uni_id — see displayApiKeys(). A caller passing its own $accounts
        // gets its trades narrowed to that same list.
        $everyTrade = self::withFeeBasis($this->pastPositions($accounts));

        // The coin filter (dashboard's floating panel, 2026-12-15): every
        // trade-derived figure below reads the picked coins only; the money
        // (balance, deposits, HWM, invoices) stays the whole account's, and
        // the days' % still walk every trade (ReturnCalculator $keep).
        $coins = self::coinKeys($coins);
        $keep = self::coinFilter($coins);
        $openRows = $this->openPositions($accounts, ['api_key', 'symbol', 'position_side', 'unrealized_profit']);
        $coinList = self::coinList($everyTrade, $openRows);
        $past = $keep === null ? $everyTrade : $everyTrade->filter($keep)->values();
        if ($keep !== null) {
            // Open P&L on the picked coins only, from the open positions.
            $unrealized = (float) $openRows->filter($keep)->sum('unrealized_profit');
        }

        $transactions = $this->transactions($accounts);

        $realized = (float) $past->sum('pnl_net');
        $realizedGross = (float) $past->sum('pnl_gross');
        $fees = self::feeSummary($past);
        $deposits = (float) $transactions->where('type', 'DEPOSIT')->sum('amount');
        $withdrawals = (float) $transactions->where('type', 'WITHDRAWAL')->sum('amount');
        $netDeposits = $deposits - $withdrawals;

        // Committed capital: what the account was funded with plus every net
        // flow since. `initial_deposit` stands in for funding that predates the
        // transfers poller, which only ever asks Binance for the last few days
        // — so an account that traded before it was connected has NO early
        // transfer rows at all. Leaving it out divided the header percentages
        // by transfers alone. Same figure BinancePnlSource::adjustedDeposit
        // bills on, so the dashboard and the invoice agree on the capital base.
        $adjustedDeposit = (float) $accounts->sum('initial_deposit') + $netDeposits;

        // ---- Equity curve ----------------------------------------------
        // Daily realized P&L over the capital base, anchored to live equity.
        // The anchored (after-fees) curve ends on the balance the exchange
        // reports; the before-fees curve is the same walk with each day's fees
        // added back, so it shares the start level and ends at balance +
        // fees — what the account would hold had the exchange charged nothing.
        $byDay = $past->groupBy(fn ($p) => Carbon::parse($p->closed_at)->toDateString());
        $dailyPnl = $byDay->map(fn ($rows) => round((float) $rows->sum('pnl_net'), 2));
        $dailyGross = $byDay->map(fn ($rows) => round((float) $rows->sum('pnl_gross'), 2));
        $dailyFees = $byDay->map(fn ($rows) => round((float) $rows->sum('pnl_fee'), 2));

        $curve = $keep === null
            ? self::buildDailyEquityCurve($dailyPnl, $adjustedDeposit, $equity)
            // Coins picked: the curve is those coins' P&L to date from $0 —
            // a balance cannot be split per coin, so no level is invented.
            : self::coinPnlCurve($dailyPnl);
        $cumFees = 0.0;
        foreach ($curve as $i => $point) {
            $cumFees += (float) ($dailyFees[$point['date']] ?? 0.0);
            $curve[$i]['equity_gross'] = round($point['equity'] + $cumFees, 2);
        }

        // ---- Metrics: before fees, each with its after-fees twin ---------
        // The page leads with whichever basis its switch is on (after fees by
        // default since 2026-11-30), so every strategy figure comes both ways.
        $ratios = self::tradeRatios($past, 'pnl_gross');
        $ratiosNet = self::tradeRatios($past, 'pnl_net');

        // The days' % — ReturnCalculator, the one computation every % uses —
        // read by the drawdown below and by `returns`.
        $days = ReturnCalculator::days($everyTrade, $transactions, $accounts, $keep);

        // Max drawdown on the same curve Total Return draws: the deepest fall
        // of the days' % added, in percentage points (2026-12-01; it was a
        // dollar walk over a capital figure). Negative, like before; each
        // basis on its own days.
        $drawdown = fn (string $key) => -ReturnCalculator::maxDrawdown(array_column($days, $key)) ?: 0.0;
        $maxDrawdown = $drawdown('pct_gross');
        $maxDrawdownNet = $drawdown('pct');

        // Sharpe on the same days' % (ReturnCalculator::ratios), the figure
        // Performance Analytics shows too (2026-12-05; it read the anchored
        // equity curve here and a deposit-seeded walk there).
        $sharpe = ReturnCalculator::ratios(array_column($days, 'pct_gross'))['sharpe'];
        $sharpeNet = ReturnCalculator::ratios(array_column($days, 'pct'))['sharpe'];

        $metrics = [
            'net_pnl' => round($realized + $unrealized, 2),
            'gross_pnl' => round($realizedGross + $unrealized, 2),
            'fees' => $fees['total'],
            'win_rate' => $ratios['win_rate'],
            'win_rate_net' => $ratiosNet['win_rate'],
            'profit_factor' => $ratios['profit_factor'],
            'profit_factor_net' => $ratiosNet['profit_factor'],
            'expectancy' => $ratios['expectancy'],
            'expectancy_net' => $ratiosNet['expectancy'],
            'avg_rr' => $ratios['avg_rr'],
            'avg_rr_net' => $ratiosNet['avg_rr'],
            'max_drawdown' => round($maxDrawdown, 2),
            'max_drawdown_net' => round($maxDrawdownNet, 2),
            'sharpe' => $sharpe,
            'sharpe_net' => $sharpeNet,
            'trades' => $past->count(),
        ];

        // ---- Grouped cumulative P&L (by asset / by strategy) ----------
        $groupSeries = function ($grouped) {
            $out = [];
            foreach ($grouped as $key => $rows) {
                $rows = collect($rows)->sortBy('closed_at')->values();
                $cum = 0.0;
                $cumNet = 0.0;
                $points = [];
                foreach ($rows as $r) {
                    $cum += (float) $r->pnl_gross;
                    $cumNet += (float) $r->pnl_net;
                    $points[] = [
                        'date' => Carbon::parse($r->closed_at)->toDateString(),
                        'cum' => round($cum, 2),
                        'cum_net' => round($cumNet, 2),
                    ];
                }
                $ratios = self::tradeRatios($rows, 'pnl_gross');
                $ratiosNet = self::tradeRatios($rows, 'pnl_net');
                $out[] = [
                    'id' => $key,
                    'total' => round($cum, 2),
                    'total_net' => round($cumNet, 2),
                    'fees' => round((float) $rows->sum('pnl_fee'), 2),
                    'trades' => $rows->count(),
                    'win_rate' => $ratios['win_rate'],
                    'win_rate_net' => $ratiosNet['win_rate'],
                    'profit_factor' => $ratios['profit_factor'],
                    'profit_factor_net' => $ratiosNet['profit_factor'],
                    'curve' => $points,
                ];
            }
            usort($out, fn ($a, $b) => $b['total'] <=> $a['total']);

            return $out;
        };

        // By coin, not by the venue's spelling of it: Binance says LTCUSDT
        // and MEXC LTC_USDT, and grouping on the raw symbol listed one coin
        // twice for anyone trading it on both (2026-12-19).
        // Each coin also names the strategy of its latest trade (2026-12-27).
        $latest = $this->latestStrategies($past, $openRows);
        $byAsset = array_map(
            fn (array $row) => $row + ['strategy' => $latest[$row['id']] ?? null],
            $groupSeries($past->groupBy(fn ($p) => self::coinKey($p->symbol))),
        );
        // "Untagged", every other page's word for no strategy (it said "Manual").
        $byStrategy = $groupSeries($past->groupBy(fn ($p) => StrategyBreakdown::key($p->strategy)));

        // ---- High-water mark & commissions ----------------------------
        // Invoices are already per exchange (the unified table's
        // discriminator), so the same filter narrows them.
        $invoices = DB::table('invoices')
            ->where('user_id', $uniId)
            ->whereIn('exchange', $exchanges)
            // Never the scenario runner's scratch rows: one of them (hwm
            // 99,999 on a throwaway account) would become the card's figure.
            ->where(fn ($q) => $q->whereNull('api_key')->orWhere('api_key', 'not like', 'SBXINV-%'))
            ->get();
        // Each account's CURRENT mark (latest month), never the highest ever —
        // a withdrawal lowers the mark since 2026-11-08 — and each account at
        // ITS OWN mark or balance, whichever is higher, then added up. Until
        // 2026-12-19 this took the highest single mark and compared it with
        // the POOLED balance: marks of 1,000 and nothing, beside balances of
        // 900 and 500, read 1,400 — a peak neither account stands at.
        // Open profit is left out exactly as the invoice leaves it out.
        $marks = Invoice::latestHwmByAccount($invoices);
        $openRate = (float) (DB::table('user_credentials')->where('uni_id', $uniId)->value('unrealized_percentage')
            ?? UserCredential::DEFAULT_UNREALIZED_PERCENTAGE);
        $hwm = 0.0;
        foreach ($accounts as $a) {
            $hwm += max(
                (float) ($marks[$a->exchange.':'.$a->id] ?? 0.0),
                (float) ($a->balance ?? 0) + (float) ($a->unrealized_pnl ?? 0)
                    - (float) InvoiceService::openProfitSetAside((float) ($a->unrealized_pnl ?? 0), $openRate),
            );
        }

        $currentMonth = Carbon::now()->format('Y-m');
        $monthInvoices = $invoices->where('month_year', $currentMonth);
        $commissions = [
            'total' => round((float) $monthInvoices->sum('total_fee'), 2),
            'month' => $currentMonth,
            'rows' => array_map(fn (string $ex) => [
                'exchange' => ExchangeSchema::for($ex)->brokerLabel,
                'amount' => round((float) $monthInvoices->where('exchange', $ex)->sum('total_fee'), 2),
            ], $exchanges),
        ];

        // ---- Realized P&L breakdown (today / 7d / month-to-date) ------
        $today = Carbon::today();
        $sumSince = fn (Carbon $since, string $field) => round(
            (float) $past->filter(fn ($p) => Carbon::parse($p->closed_at)->gte($since))->sum($field),
            2
        );
        $periods = [
            'daily' => $today,
            // Today and the six days before it. `subDays(7)` with "on or
            // after" was EIGHT days under a "Weekly" label.
            'weekly' => $today->copy()->subDays(6),
            'monthly' => $today->copy()->startOfMonth(),
        ];
        $pnlBreakdown = [];
        $pnlBreakdownNet = [];
        $pnlBreakdownFees = [];
        foreach ($periods as $key => $since) {
            $pnlBreakdown[$key] = $sumSince($since, 'pnl_gross');
            $pnlBreakdownNet[$key] = $sumSince($since, 'pnl_net');
            $pnlBreakdownFees[$key] = $sumSince($since, 'pnl_fee');
        }

        // The % beside every one of those dollars — ReturnCalculator, the
        // calendar's own days added (2026-12-01; until then P&L ÷ deposits).
        $returns = self::periodReturns($days);

        return [
            'exchange' => $exchange ?? 'all',
            'exchanges' => $exchanges,
            // Connected accounts inside this scope — zero under a venue filter
            // means "nothing connected on that exchange", which the card shows
            // instead of a $0.00 equity that reads as a wiped account.
            'accounts' => $accounts->count(),
            // How many of those trade on a testnet / demo venue. Equal to
            // `accounts` = the equity card is play money and says so; fewer
            // but not zero = real money pooled with a demo balance.
            'demo_accounts' => $accounts->filter(fn ($a) => (bool) ($a->demo ?? false))->count(),
            'equity' => round($equity, 2),
            'balance' => round($balance, 2),
            'realized_pnl' => round($realized, 2),
            'realized_pnl_gross' => round($realizedGross, 2),
            'unrealized_pnl' => round($unrealized, 2),
            'total_pnl' => round($realized + $unrealized, 2),
            'total_pnl_gross' => round($realizedGross + $unrealized, 2),
            'fees' => $fees,
            'net_deposits' => round($netDeposits, 2),
            'equity_curve' => $curve,
            // The level the curve STARTED at, before its first day's trades.
            // The first point is already that day's close, so "change since
            // the start" measured from it left the first day out. $0 when
            // coins are picked (their curve is P&L from nothing).
            'equity_open' => $keep === null ? round($equity - (float) $dailyPnl->sum(), 2) : 0.0,
            'metrics' => $metrics,
            'daily_pnl' => $dailyPnl,
            'daily_pnl_gross' => $dailyGross,
            'by_asset' => $byAsset,
            'by_strategy' => $byStrategy,
            'hwm' => round($hwm, 2),
            'commissions' => $commissions,
            'pnl_breakdown' => $pnlBreakdown,
            'pnl_breakdown_net' => $pnlBreakdownNet,
            'pnl_breakdown_fees' => $pnlBreakdownFees,
            // {daily, weekly, monthly, all} => {pct, pct_gross}: the % every
            // figure above is shown with — never a dollar over deposits.
            'returns' => $returns,
            // The coins picked (keys, [] = every coin) and every coin the
            // account has traded or holds, for the dashboard's coin filter —
            // never narrowed by the pick, or picking one would hide the rest.
            'coins' => $coins,
            'coin_list' => $coinList,
        ];
    }

    /**
     * One name for one market across venues (LTCUSDT = LTC_USDT), the key
     * the dashboard's coin filter sends. Same rule as
     * {@see \App\Http\Controllers\PublicStatsController::symbolKey}.
     */
    public static function coinKey(?string $symbol): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $symbol));
    }

    /** @param  array<mixed>  $raw  @return list<string> distinct, non-empty, at most 50 */
    public static function coinKeys(array $raw): array
    {
        $out = [];
        foreach ($raw as $v) {
            $k = is_string($v) ? self::coinKey($v) : '';
            if ($k !== '' && strlen($k) <= 30) {
                $out[$k] = true;
            }
        }

        return array_slice(array_keys($out), 0, 50);
    }

    /** A row filter for the picked coins; null = no filter. */
    public static function coinFilter(array $coins): ?callable
    {
        if ($coins === []) {
            return null;
        }
        $set = array_flip($coins);

        return fn ($row) => isset($set[self::coinKey($row->symbol ?? '')]);
    }

    /**
     * Every coin in view, for the filter: closed trades (count + P&L both
     * ways) and coins only held open so far. Most traded first.
     *
     * @return list<array{key: string, symbol: string, trades: int, pnl: float, pnl_gross: float, open: bool}>
     */
    public static function coinList(Collection $trades, Collection $openRows): array
    {
        $list = [];
        foreach ($trades as $t) {
            $k = self::coinKey($t->symbol ?? '');
            if ($k === '') {
                continue;
            }
            $list[$k] ??= ['key' => $k, 'symbol' => (string) $t->symbol, 'trades' => 0, 'pnl' => 0.0, 'pnl_gross' => 0.0, 'open' => false];
            $list[$k]['trades']++;
            $list[$k]['pnl'] += (float) ($t->pnl_net ?? 0.0);
            $list[$k]['pnl_gross'] += (float) ($t->pnl_gross ?? 0.0);
        }
        foreach ($openRows as $r) {
            $k = self::coinKey($r->symbol ?? '');
            if ($k === '') {
                continue;
            }
            $list[$k] ??= ['key' => $k, 'symbol' => (string) $r->symbol, 'trades' => 0, 'pnl' => 0.0, 'pnl_gross' => 0.0, 'open' => false];
            $list[$k]['open'] = true;
        }
        foreach ($list as $k => $c) {
            $list[$k]['pnl'] = round($c['pnl'], 2);
            $list[$k]['pnl_gross'] = round($c['pnl_gross'], 2);
        }
        $list = array_values($list);
        usort($list, fn ($a, $b) => [$b['trades'], $a['key']] <=> [$a['trades'], $b['key']]);

        return $list;
    }

    /**
     * The strategy of each coin's LATEST trade: the entry tag of a position
     * open now, else the newest closed trade that carries one (a close with
     * no strategy never hides the last known name). It says who traded the
     * coin last, NOT that the strategy is still switched on (the user,
     * 2026-12-27: "even though strat is off dont mind it").
     *
     * A tag counts only beside its own open position (same account, coin and
     * side): one can outlive a position that was closed outside the bot.
     *
     * @param  Collection  $trades  closed trades, oldest first
     * @return array<string, string> coinKey => strategy
     */
    private function latestStrategies(Collection $trades, Collection $openRows): array
    {
        $out = [];
        foreach ($trades as $t) {
            $name = trim((string) ($t->strategy ?? ''));
            if ($name !== '') {
                $out[self::coinKey($t->symbol)] = $name;
            }
        }
        foreach (self::openStrategyTags($openRows) as $slot => $name) {
            $out[explode('|', $slot)[2]] = $name;
        }

        return $out;
    }

    /**
     * Which strategy opened each position that is open NOW: the entry tag the
     * engine wrote (`open_strategies`) for the same account, coin and side.
     * A tag counts only beside its own open position, since one can outlive a
     * position that was closed outside the bot. A position with no tag (or a
     * tag with no strategy) is simply absent.
     *
     * @param  Collection  $openRows  open positions stamped `exchange`, with `api_key`, `symbol`, `position_side`
     * @return array<string, string> {@see openSlot} => strategy
     */
    public static function openStrategyTags(Collection $openRows): array
    {
        if ($openRows->isEmpty()) {
            return [];
        }

        $open = $openRows->mapWithKeys(fn ($r) => [self::openSlot($r) => true]);
        $tags = DB::table('open_strategies')
            ->whereIn('api_key', $openRows->pluck('api_key')->unique()->all())
            ->whereNotNull('strategy')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['exchange', 'api_key', 'symbol', 'position_side', 'strategy']);
        $out = [];
        foreach ($tags as $tag) {
            $name = trim((string) $tag->strategy);
            $slot = self::openSlot($tag);
            if ($name !== '' && isset($open[$slot])) {
                $out[$slot] = $name;
            }
        }

        return $out;
    }

    /** One open position's place: exchange | account key | coin | side. */
    public static function openSlot(object $row): string
    {
        return implode('|', [
            $row->exchange ?? 'binance', $row->api_key, self::coinKey($row->symbol), strtoupper((string) $row->position_side),
        ]);
    }

    /**
     * The picked coins' after-fees P&L to date, one point per trading day,
     * from a $0 point the day before the first close.
     *
     * @param  Collection<string, float>  $dailyPnl  date => that day's P&L, ascending
     */
    public static function coinPnlCurve(Collection $dailyPnl): array
    {
        $curve = [];
        $running = 0.0;
        foreach ($dailyPnl as $date => $pnl) {
            if ($curve === []) {
                $at = Carbon::parse($date)->subDay()->endOfDay();
                $curve[] = ['date' => $at->toDateString(), 'at' => $at->toIso8601String(), 'equity' => 0.0];
            }
            $running += (float) $pnl;
            $at = Carbon::parse($date)->endOfDay();
            $curve[] = ['date' => $at->toDateString(), 'at' => $at->toIso8601String(), 'equity' => round($running, 2)];
        }
        if ($curve === []) {
            $now = Carbon::now();
            $curve[] = ['date' => $now->toDateString(), 'at' => $now->toIso8601String(), 'equity' => 0.0];
        }

        return $curve;
    }

    /**
     * The return % for today, the last 7 days (the breakdown's window), this
     * month and all time: {@see ReturnCalculator::period} over the days given
     * — the calendar's own days added (2026-12-01).
     *
     * @param  array<string, array>  $days  {@see ReturnCalculator::days}
     * @return array<string, array{pct: ?float, pct_gross: ?float}>
     */
    public static function periodReturns(array $days): array
    {
        $now = Carbon::now('UTC');
        $today = $now->toDateString();
        $windows = [
            'daily' => $today,
            // Seven days counting today — the same window as the dollars.
            'weekly' => $now->copy()->subDays(6)->toDateString(),
            'monthly' => $now->copy()->startOfMonth()->toDateString(),
            'all' => null,
        ];
        $out = [];
        foreach ($windows as $key => $from) {
            $p = ReturnCalculator::period($days, $from, $today);
            $out[$key] = ['pct' => $p['pct'], 'pct_gross' => $p['pct_gross']];
        }

        return $out;
    }

    /** The columns every P&L calendar reads off a closed trade. */
    public const DAY_TRADE_COLUMNS = [
        // `id` and `exit_price` are what let an admin correct a row straight
        // from the calendar's day popup (PUT/DELETE /admin/past-positions/{id});
        // the write itself is still gated by the admin middleware, this only
        // names the row. Each trade also says which exchange table that id
        // lives in, because ids repeat across the per-exchange tables.
        'id', 'uni_id', 'symbol', 'position_side', 'position_amt', 'realized_pnl',
        'exchange_fee', 'fee_source', 'exit_price', 'side', 'strategy', 'closed_at',
        // What a day's % is measured on (dayPercents): the balance the trade
        // was sized on, and whose account it is. Read, never sent as-is —
        // calendarDays maps every field it returns.
        'api_key', 'entry_balance',
    ];

    /**
     * Closed-trade P&L grouped by calendar day, each day carrying its
     * individual trades — the days map behind every per-user P&L calendar
     * (user dashboard, admin master card and admin user detail).
     */
    public function dailyPnlDays(string $uniId, ?string $exchange = null, array $coins = []): array
    {
        $accounts = $this->displayAccounts($uniId, $exchange);

        return $this->calendarDays(
            $accounts,
            $this->pastPositions($accounts, self::DAY_TRADE_COLUMNS),
            null,
            self::coinFilter(self::coinKeys($coins)),
        );
    }

    /**
     * The calendar days map for ANY set of accounts and their closed trades —
     * one user's (dailyPnlDays) or the whole platform's (the admin Overview).
     * $names, when given (uni_id => name), stamps each trade with its owner,
     * which a calendar pooling several users needs and a per-user one does not.
     *
     * @param  array<string, string>|null  $names
     */
    public function calendarDays(Collection $accounts, Collection $trades, ?array $names = null, ?callable $keep = null): array
    {
        $every = self::withFeeBasis($trades->sortByDesc('closed_at')->values());
        // $keep (the dashboard's coin filter) narrows the days' trades; the
        // balance each day started with still walks every trade.
        $past = $keep === null ? $every : $every->filter($keep)->values();

        // The balance each day STARTED with — after that day's transfers,
        // before its trades — so a cell's percentage is that day's P&L over
        // the money actually at work that day. Dividing by today's balance
        // (what the toggle did before) made a deposit rewrite the percentage
        // of every day already shown. Same walk as Performance Analytics'
        // `daily_capital`, so the two pages agree on any given day.
        $returns = ReturnCalculator::days(
            $every,
            $this->transactions($accounts, self::FLOW_COLUMNS),
            $accounts,
            $keep,
        );

        // The calendar is the one before-fees-era screen that keeps AFTER fees
        // as its headline: a cell is "what landed that day". `total_gross` and
        // `fees` ride along for the hover.
        $days = [];
        foreach ($past->groupBy(fn ($t) => substr((string) $t->closed_at, 0, 10)) as $date => $trades) {
            $day = $returns[$date];
            $days[$date] = [
                'total' => $day['pnl'],
                'total_gross' => $day['pnl_gross'],
                // Null when the walk has no positive capital for the day (an
                // account with no deposit on record) — never a divide-by-pennies.
                'start_balance' => $day['start_balance'],
                'pct' => $day['pct'],
                'pct_gross' => $day['pct_gross'],
                'fees' => round((float) $trades->sum('pnl_fee'), 2),
                // A close with no P&L yet is neither. Both bases, because the
                // popup follows the page's "Profit shown" switch: a trade can
                // win on price and lose to its fee.
                'wins' => $trades->filter(fn ($t) => $t->realized_pnl !== null && $t->pnl_net > 0)->count(),
                'losses' => $trades->filter(fn ($t) => $t->realized_pnl !== null && $t->pnl_net < 0)->count(),
                'wins_gross' => $trades->filter(fn ($t) => $t->realized_pnl !== null && $t->pnl_gross > 0)->count(),
                'losses_gross' => $trades->filter(fn ($t) => $t->realized_pnl !== null && $t->pnl_gross < 0)->count(),
                'trades' => $trades->map(fn ($t) => [
                    'id' => $t->id,
                    'exchange' => $t->exchange,
                    'symbol' => $t->symbol,
                    'position_side' => $t->position_side,
                    'position_amt' => (float) $t->position_amt,
                    // Null = the exchange has not reported this close's P&L
                    // yet. Never 0.0: that printed a green "+$0.00" trade.
                    'realized_pnl' => $t->realized_pnl === null ? null : round((float) $t->realized_pnl, 2),
                    // The fee already taken out of realized_pnl, and whether
                    // it is the estimate or the exchange's receipts (null on
                    // a gross row) — so the popup can mark a pending "est.".
                    'exchange_fee' => $t->exchange_fee === null ? null : round((float) $t->exchange_fee, 2),
                    'fee_source' => $t->fee_source,
                    'exit_price' => $t->exit_price !== null
                        ? round((float) $t->exit_price, 8)
                        : null,
                    'side' => $t->side,
                    'strategy' => $t->strategy,
                    'closed_at' => $t->closed_at,
                    // What this trade added to its day's %, after and before
                    // fees (ReturnCalculator): its P&L over the balance it was
                    // sized on, and with several accounts in view, scaled by
                    // its account's share of the money — so a day's trades
                    // add up to the day's cell.
                    'pct' => isset($t->day_share) ? round($t->day_share, 2) : null,
                    'pct_gross' => isset($t->day_share_gross) ? round($t->day_share_gross, 2) : null,
                ] + ($names === null ? [] : [
                    'uni_id' => $t->uni_id,
                    'name' => $names[$t->uni_id] ?? $t->uni_id,
                ]))->values(),
            ];
        }

        return $days;
    }

    /** The transfer columns a day's % needs: the amount, and whose account it moved. */
    public const FLOW_COLUMNS = ['api_key', 'type', 'amount', 'currency', 'created_at'];

    /** Currencies a transfer is counted in DOLLARS for (USDT-margined accounts). */
    public const DOLLAR_CURRENCIES = ['USDT', 'USDC', 'USD', 'FDUSD', 'BUSD'];

    /**
     * Whether a transfer is dollars (2026-12-05). A BNB top-up for the fee
     * discount or an MX dust withdrawal is a COIN amount: 0.164 BNB is not
     * $0.16, and it never reaches the USDT balance the walk is measuring. No
     * currency on the row (an older one) reads as USDT, as it always did.
     */
    public static function isDollarTransfer(object $tx): bool
    {
        $currency = strtoupper(trim((string) ($tx->currency ?? '')));

        return $currency === '' || in_array($currency, self::DOLLAR_CURRENCIES, true);
    }

    /**
     * Each trading day's P&L and its % — the figure printed on every P&L
     * calendar cell and the row {@see \App\Services\Pnl\DailyReturnStore}
     * saves. Since 2026-12-01 it is {@see ReturnCalculator::days}, the one
     * computation every % on the platform uses: each trade's P&L over the
     * balance it was sized on, added per UTC day.
     *
     * $trades must already carry the fee basis ({@see withFeeBasis});
     * $transactions need {@see FLOW_COLUMNS}.
     *
     * @return array<string, array{start_balance: ?float, pnl: float, pnl_gross: float, pct: ?float, pct_gross: ?float, trades: int}>
     */
    public static function dailyReturns(Collection $trades, Collection $transactions, Collection $accounts): array
    {
        return ReturnCalculator::days($trades, $transactions, $accounts);
    }

    /**
     * Net transfer per day, signed — a deposit positive, a withdrawal
     * negative, both netted when they land on the same day. Only days that
     * actually moved money appear, ascending.
     *
     * It is the capital chart's whole input, and the flow half of the walk
     * below. One map, because a day's transfers must mean the same thing to
     * the chart a customer reads and to the denominator it is measured on.
     *
     * Dollar transfers only ({@see isDollarTransfer}): a coin amount added
     * as if it were dollars put "+$0.16" on the chart for 0.164 BNB.
     *
     * @return array<string, float>
     */
    public static function flowsByDay(Collection $transactions): array
    {
        $cents = [];
        foreach ($transactions as $tx) {
            if (! self::isDollarTransfer($tx)) {
                continue;
            }
            $day = Carbon::parse($tx->created_at)->toDateString();
            $cents[$day] = ($cents[$day] ?? 0) + self::transferCents($tx) * ($tx->type === 'WITHDRAWAL' ? -1 : 1);
        }
        ksort($cents);

        return array_map(fn (int $c) => $c / 100, $cents);
    }

    /**
     * One transfer in whole cents: its amount rounded ONCE, as the transfer
     * list prints it (2026-12-05). Every dollar total of transfers adds these
     * up, so the deposits, the withdrawals, the net flow and the Date Range
     * card's transfers always equal the amounts on screen. Exchanges report
     * more decimals than cents; rounding each total separately made
     * $30,035.45 − $22,157.73 print as a $7,877.71 net beside a $7,877.72.
     */
    public static function transferCents(object $tx): int
    {
        return (int) round(round((float) $tx->amount, 2) * 100);
    }

    /**
     * Capital at the START of every day that carries a trade or a transfer —
     * after that day's deposits/withdrawals, before its P&L. One entry per
     * such day, keyed 'YYYY-MM-DD'.
     *
     * Shared by Performance Analytics (`daily_capital` / `daily_balance`)
     * and the P&L calendar (each cell's percentage), so a day reads the same
     * on both. It exists so the Performance card can report a period return
     * that a deposit cannot move. Dividing a window's P&L by one all-time baseline
     * made a September deposit change the percentage August had already
     * reported; chaining each day's P&L over the capital THAT day started
     * with cannot, because a flow only changes the days after it.
     *
     * The walk is modeled on the one {@see PublicStatsController} publishes,
     * and capital compounds with realized P&L. One difference since
     * 2026-11-11: here a DEPOSIT lands before the day's trades and a
     * WITHDRAWAL after them (the public walk still lands both before), because
     * a customer who empties the account mid-day had those trades sized on
     * the money that was still there — see the loop below.
     *
     * Two details are load-bearing:
     * - **Seeded from `initial_deposit`**, plus flows — the same capital base
     *   `BinancePnlSource` bills on. `{exchange}_transactions` holds only
     *   transfers the poller has SEEN, so an account funded before it was
     *   connected has none; a walk starting at zero divides day one's P&L by
     *   the pennies that happened to precede it, which is how the landing page
     *   once published −980% against a real +46.6%.
     * - **A gross row's commission comes off the CAPITAL.** Rows before
     *   `TradingFee::NET_SINCE` keep gross `realized_pnl` by the 2026-09-11
     *   decision, but the exchange still took the fee, so a walk that
     *   compounds them accumulates money the account never had (1,103 adrift
     *   on the live master). Estimated exactly as `TradingFee::estimate` does,
     *   at the row's own venue rate; `realized_pnl` is never touched.
     *
     * Days are UTC, like every other day bucket on this page — NOT the public
     * track record's Asia/Manila days, so the two use the same method on
     * slightly different boundaries and will not tie out to the decimal.
     *
     * `end` is the same walk read one step later — the balance the day CLOSED
     * on, after its transfers and its P&L. It is what the Date Range card
     * prints as the balance on its end date: the all-time net flow plus P&L to
     * date (what it printed before) counted every transfer made AFTER that
     * date and left out `initial_deposit`, so a range ending in August showed
     * September's deposits.
     *
     * `unrecorded_fees` is the per-day commission the walk charged to capital
     * for gross rows — returned so the Date Range card can print it as its
     * own line. Without it the card's "trading" figure silently carried the
     * estimate and disagreed with the realized P&L beside it (−984 against
     * −157 for August on the master).
     *
     * @return array{start: array<string, float>, end: array<string, float>, unrecorded_fees: array<string, float>}
     */
    public static function capitalWalk(
        Collection $trades,
        array $flowByDay,
        Collection $accounts,
    ): array {
        $pnlByDay = [];
        $unchargedFeeByDay = [];
        foreach ($trades as $trade) {
            if ($trade->pnl_net === null) {
                continue;
            }
            $day = Carbon::parse($trade->closed_at)->toDateString();
            $pnlByDay[$day] = ($pnlByDay[$day] ?? 0.0) + (float) $trade->pnl_net;

            if ($trade->exchange_fee === null) {
                $uncharged = TradingFee::estimate(
                    (float) $trade->position_amt,
                    $trade->exit_price === null ? null : (float) $trade->exit_price,
                    (string) $trade->exchange,
                );
                $unchargedFeeByDay[$day] = ($unchargedFeeByDay[$day] ?? 0.0) + ($uncharged ?? 0.0);
            }
        }

        $days = array_unique(array_merge(array_keys($pnlByDay), array_keys($flowByDay)));
        sort($days);

        $capital = (float) $accounts->sum('initial_deposit');
        $start = [];
        $end = [];
        foreach ($days as $day) {
            $flow = $flowByDay[$day] ?? 0.0;
            // A deposit lands BEFORE the day's trades, a withdrawal AFTER them
            // (2026-11-11). The trades of a withdrawal day were sized on the
            // money still in the account: Lloyd withdrew 15,611 at 16:19 UTC
            // on 22 Oct, between two losing closes on positions sized for
            // ~16k, and "withdrawal first" measured −335 on the 706 left —
            // −47% for a day the master lost −2%.
            $capital += max($flow, 0.0);
            // Recorded even when non-positive: the card's `capital > 0` guard
            // is what drops such a day out of the chain, and a missing key
            // would instead read as "no data for this day".
            $start[$day] = round($capital, 2);
            $capital += ($pnlByDay[$day] ?? 0.0) - ($unchargedFeeByDay[$day] ?? 0.0) + min($flow, 0.0);
            $end[$day] = round($capital, 2);
        }

        $unrecorded = [];
        foreach ($unchargedFeeByDay as $day => $fee) {
            if ($fee > 0) {
                $unrecorded[$day] = round($fee, 2);
            }
        }
        ksort($unrecorded);

        return ['start' => $start, 'end' => $end, 'unrecorded_fees' => $unrecorded];
    }

    /**
     * Longest runs of consecutive winning / losing DAYS over a
     * date-ascending map of daily P&L totals. Zero days break both runs.
     * (The streak loop lifted from AnalyticsController.)
     *
     * @return array{max_win_streak_days: int, max_loss_streak_days: int}
     */
    public function dayStreaks(iterable $dailyTotals): array
    {
        $bestStreak = 0;
        $worstStreak = 0;
        $winRun = 0;
        $lossRun = 0;
        foreach ($dailyTotals as $pnl) {
            if ($pnl > 0) {
                $winRun++;
                $lossRun = 0;
            } elseif ($pnl < 0) {
                $lossRun++;
                $winRun = 0;
            } else {
                $winRun = 0;
                $lossRun = 0;
            }
            $bestStreak = max($bestStreak, $winRun);
            $worstStreak = max($worstStreak, $lossRun);
        }

        return [
            'max_win_streak_days' => $bestStreak,
            'max_loss_streak_days' => $worstStreak,
        ];
    }

    /**
     * Deposit / withdrawal totals and transaction counts over the connected
     * accounts' transfer tables (every exchange, or the one named), plus the
     * transfers themselves, newest first.
     *
     * A transfer is dated by the exchange's own `transaction_time` when the
     * row carries one — rows stored before 2026-09-25 hold the poll time in
     * `created_at`, which can be days after the money moved. Dates are UTC
     * ISO strings with a `Z`, rendered in the reader's zone.
     */
    public function capitalFlow(string $uniId, ?string $exchange = null): array
    {
        $transactions = $this->transactions(
            $this->displayAccounts($uniId, $exchange),
            ['id', 'type', 'amount', 'currency', 'transaction_time', 'created_at'],
        );

        $deposits = $transactions->where('type', 'DEPOSIT');
        $withdrawals = $transactions->where('type', 'WITHDRAWAL');
        $in = (float) $deposits->sum('amount');
        $out = (float) $withdrawals->sum('amount');

        $transfers = $transactions
            ->whereIn('type', ['DEPOSIT', 'WITHDRAWAL'])
            ->map(fn ($t) => [
                'id' => (int) $t->id,
                'exchange' => $t->exchange,
                'type' => $t->type === 'DEPOSIT' ? 'deposit' : 'withdrawal',
                'amount' => round((float) $t->amount, 2),
                'currency' => $t->currency ?: 'USDT',
                'at' => $t->transaction_time
                    ? gmdate('Y-m-d\TH:i:s\Z', intdiv((int) $t->transaction_time, 1000))
                    : Carbon::parse($t->created_at, 'UTC')->format('Y-m-d\TH:i:s\Z'),
            ])
            ->sortByDesc('at')
            ->values()
            ->all();

        return [
            'deposits' => round($in, 2),
            'deposit_count' => $deposits->count(),
            'withdrawals' => round($out, 2),
            'withdrawal_count' => $withdrawals->count(),
            'net_flow' => round($in - $out, 2),
            'transfers' => $transfers,
        ];
    }

    /**
     * Commission (invoices.total_fee) sums for a user: current month,
     * all time, and all time actually paid — every exchange's invoices, or
     * the one named (the table carries the exchange discriminator).
     */
    public function commissions(string $uniId, ?string $exchange = null): array
    {
        $invoices = DB::table('invoices')
            ->where('user_id', $uniId)
            ->whereIn('exchange', self::exchanges($exchange))
            ->get(['month_year', 'total_fee', 'status']);

        $currentMonth = Carbon::now()->format('Y-m');

        return [
            'this_month' => round((float) $invoices->where('month_year', $currentMonth)->sum('total_fee'), 2),
            'all_time' => round((float) $invoices->sum('total_fee'), 2),
            'all_time_paid' => round((float) $invoices->where('status', 'paid')->sum('total_fee'), 2),
        ];
    }
}
