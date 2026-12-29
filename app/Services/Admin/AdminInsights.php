<?php

namespace App\Services\Admin;

use App\Models\BinanceAccount;
use App\Models\ExchangeAccount;
use App\Models\Invoice;
use App\Models\TradeLog;
use App\Models\TronPaymentClaim;
use App\Models\TronTransfer;
use App\Models\UserCredential;
use App\Services\Exchanges\ExchangeSchema;
use App\Services\InvoiceService;
use App\Services\Payments\PaymentEnvironment;
use App\Services\Payments\TronGateway;
use App\Services\Returns\ReturnCalculator;
use App\Services\UserStatsService;
use App\Services\Positions\TradeSide;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only aggregates behind the admin dashboard's tabs (Overview,
 * Customers, Money, System, Strategies).
 *
 * Every figure is a DB read — nothing here calls an exchange, so opening the
 * dashboard costs no API weight. Three scoping rules hold throughout:
 *   - A CUSTOMER is a `user_credentials.type = 'user'` row; staff, developer
 *     and master accounts are never counted as customers.
 *   - Customer money excludes demo (testnet), sandbox and `SBXINV-` scenario
 *     accounts — play money is never business.
 *   - The master's figures follow the published track record's scope: real
 *     accounts only, soft-deleted ones included (a rotated key still traded
 *     real money).
 * Days are UTC, like the rest of the admin side.
 */
class AdminInsights
{
    /** Invoice-scenario scratch accounts (SandboxInvoiceController) — never business. */
    public const SANDBOX_KEY_PREFIX = 'SBXINV-';

    /** The Overview's "Payments received" window. */
    public const RECENT_PAYMENT_DAYS = 7;

    /** The Overview's Platform view: whose money it pools. */
    public const PLATFORM_SCOPES = ['all', 'customers', 'master'];

    /** When the test signal feed went live (UTC); tester trades before it followed the main feed. */
    public const TEST_FEED_SINCE = '2026-10-15 12:00:00';

    /**
     * Where the sub-master's QuantLab era starts on the Strategies page (UTC,
     * 20 Nov 2026): after its last TradingView close ("SubMaster-v1",
     * 03:50:40) and before QuantLab's first signal (04:15). The TradingView
     * trades before it are left off the page (owner, 2026-12-07: "remove this
     * submaster v1 too"); they stay in the sub-master's own history.
     */
    public const SUBMASTER_STRATEGIES_SINCE = '2026-11-20 04:00:00';

    public function __construct(
        private PaymentEnvironment $env,
        private UserStatsService $stats,
        private InvoiceService $invoices,
    ) {}

    // ------------------------------------------------------------------
    // Overview
    // ------------------------------------------------------------------

    public function overview(): array
    {
        $today = Carbon::now('UTC')->startOfDay();
        $monthStart = $today->copy()->startOfMonth();

        $blocked = $this->blockedKeys();
        $invoices = $this->invoiceQuery()->get();
        $unpaid = $invoices->whereIn('status', ['pending', 'overdue', 'failed']);
        $overdue = $unpaid->filter(fn ($i) => $this->isOverdue($i));

        $signalsToday = TradeLog::mainFeed()->where('ts', '>=', $today)->get();
        $outcomes = $this->outcomes($signalsToday);

        $master = $this->masterAccounts();
        $masterToday = $this->pastRows($master)
            ->filter(fn ($p) => $p->closed_at >= $today->toDateTimeString());

        // The approval queue holds VERIFIED sign-ups only: an address nobody
        // has proven is not something the desk should approve. Unverified rows
        // stay findable on User Management.
        $pendingUsers = UserCredential::where('status', 'pending')
            ->where('email_verified', 1)
            ->orderBy('created_at')
            ->get(['uni_id', 'name', 'email', 'created_at']);

        return [
            'attention' => [
                'blocked_keys' => $blocked->take(25)->values(),
                'blocked_keys_count' => $blocked->count(),
                'pending_users' => $pendingUsers->take(10)->map(fn ($u) => [
                    'uni_id' => $u->uni_id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'created_at' => $this->iso($u->created_at),
                ])->values(),
                'pending_users_count' => $pendingUsers->count(),
                'overdue_invoices' => [
                    'count' => $overdue->count(),
                    'amount' => round((float) $overdue->sum('total_fee'), 2),
                ],
                'unpaid_invoices' => [
                    'count' => $unpaid->count(),
                    'amount' => round((float) $unpaid->sum('total_fee'), 2),
                ],
                // The network CUSTOMERS pay on only (mainnet on prod): a
                // developer's testnet rehearsal is never the desk's to act on —
                // and Crypto Transfers no longer lists it for them (2026-11-11).
                'unmatched_transfers' => TronTransfer::where('status', TronTransfer::STATUS_UNMATCHED)
                    ->where('network', $this->env->tronNetworkFor(false))->count(),
                // Every invoice a customer paid in the last 7 days, card and
                // crypto alike (2026-11-11 — a card payment was invisible on
                // Crypto Transfers, the only payments page there was).
                'recent_payments' => $this->recentPayments(),
                // Two customers saying the same crypto payment is theirs — the
                // Overview's caution strip (TronPaymentClaims). Cache-busted by
                // the claim that opens one and the admin action that closes it.
                'disputed_payments' => TronPaymentClaim::openDisputes()
                    ->where('network', $this->env->tronNetworkFor(false))
                    ->distinct()->count('tron_transfer_id'),
                // A customer claimed a payment by transaction ID that their
                // invoice was never asked about: held until a person places
                // it or turns it down (2026-12-19). Same cache-busting.
                'held_claims' => TronPaymentClaim::openHeld()
                    ->where('network', $this->env->tronNetworkFor(false))
                    ->count(),
                // Coins the kill switch switched off and nobody has turned back
                // on (App\Services\Assets\KillSwitch) — the Overview's other
                // caution strip. Cache-busted by the trip and by the re-enable.
                'killed_assets' => \App\Models\Asset::where('enabled', false)
                    ->whereNotNull('killed_at')
                    ->orderByDesc('killed_at')
                    ->get(['asset_id', 'ticker', 'broker', 'kill_switch_losses', 'killed_at', 'killed_reason'])
                    ->map(fn ($a) => [
                        'asset_id' => $a->asset_id,
                        'ticker' => $a->ticker,
                        'broker' => $a->broker,
                        'losses' => $a->kill_switch_losses,
                        'killed_at' => $this->iso($a->killed_at),
                        'reason' => $a->killed_reason,
                    ])->values(),
                // High-risk alerts nobody has resolved yet (RiskAlerts): a trade
                // outside its feed, a stuck close, the kill switch, a house
                // key refused, the engine down, the coin list unavailable.
                // Full admins only (names accounts).
                'risk_alerts' => \App\Models\RiskAlert::open()->orderByDesc('last_seen_at')->limit(20)->get()
                    ->map(fn ($a) => \App\Services\Alerts\RiskAlerts::present($a))->values(),
                'signals_today' => [
                    'signals' => $signalsToday->count(),
                    'with_problems' => $signalsToday->where('success', false)->count(),
                    'filled' => (int) $signalsToday->sum('filled'),
                    'skipped' => (int) $signalsToday->sum('skipped'),
                    'failed' => (int) $signalsToday->sum('failed'),
                    'reasons' => $outcomes['reasons'],
                ],
                'paused_for_payment' => $this->pausedForPayment($overdue)->count(),
                // Trades closed on the exchange without the bot (CloseSource) —
                // informational: the next signal treats that account as empty.
                'outside_closes' => $this->outsideCloses(),
            ],
            'headline' => [
                'master_balance' => $master->isEmpty() ? null
                    : round((float) $master->whereNull('deleted_at')->sum('balance'), 2),
                'master_today_pnl' => round((float) $masterToday->sum('realized_pnl'), 2),
                'master_today_trades' => $masterToday->count(),
                'active_traders_today' => count($outcomes['filled_users']),
                'customers_live' => $this->customerAccounts()
                    ->whereNull('deleted_at')->pluck('uni_id')->unique()->count(),
                'collected_this_month' => round((float) $invoices
                    ->where('status', 'paid')
                    ->filter(fn ($i) => $i->paid_at && Carbon::parse($i->paid_at)->gte($monthStart))
                    ->sum(fn ($i) => (float) ($i->paid_amount ?? $i->total_fee)), 2),
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Platform (Overview → Platform): every real account pooled
    // ------------------------------------------------------------------

    /**
     * The whole platform as ONE portfolio: money under management, realized
     * P&L over a few windows and today's activity, for customers, the master,
     * or both.
     *
     * LIVE accounts only (`deleted_at IS NULL`), unlike the master's track
     * record: this pairs P&L with capital, and a disconnected account's
     * capital is no longer on record, so its trades beside today's capital
     * would describe two different sets of money — the same rule
     * UserStatsService::displayAccounts() applies to every per-user screen.
     * P&L is AFTER fees as the headline, `gross` + `fees` beside it.
     */
    public function platform(string $scope): array
    {
        $now = Carbon::now('UTC');
        $today = $now->copy()->startOfDay();
        $accounts = $this->scopedAccounts($scope);
        $trades = UserStatsService::withFeeBasis(
            $this->platformTrades($accounts, ['uni_id', 'realized_pnl', 'exchange_fee', 'closed_at'])
        );

        $window = function (?Carbon $since) use ($trades): array {
            $rows = $since === null ? $trades
                : $trades->filter(fn ($t) => Carbon::parse($t->closed_at)->gte($since));

            return [
                'net' => round((float) $rows->sum('pnl_net'), 2),
                'gross' => round((float) $rows->sum('pnl_gross'), 2),
                'fees' => round((float) $rows->sum('pnl_fee'), 2),
                'trades' => $rows->count(),
            ];
        };

        $customerIds = UserCredential::where('type', 'user')->pluck('uni_id')->flip();
        $isCustomer = fn ($a) => isset($customerIds[$a->uni_id]);
        $customers = $accounts->filter($isCustomer);
        $master = $accounts->reject($isCustomer);
        $flows30 = $this->flowsSince($accounts, $now->copy()->subDays(30));
        $balance = (float) $accounts->sum('balance');
        $unrealized = (float) $accounts->sum('unrealized_pnl');
        $scored = $trades->whereNotNull('pnl_net');

        return [
            'scope' => $scope,
            'under_management' => [
                // Same keys as money()['under_management'], so one card renders both.
                'customers' => round((float) $customers->sum('balance'), 2),
                'customer_accounts' => $customers->count(),
                'master' => round((float) $master->sum('balance'), 2),
                'deposits_30d' => round($flows30['deposits'], 2),
                'withdrawals_30d' => round($flows30['withdrawals'], 2),
                'balance' => round($balance, 2),
                'unrealized' => round($unrealized, 2),
                'equity' => round($balance + $unrealized, 2),
                'by_exchange' => $accounts->groupBy('exchange')->map(fn ($accs, $ex) => [
                    'exchange' => $ex,
                    'accounts' => $accs->count(),
                    'balance' => round((float) $accs->sum('balance'), 2),
                ])->sortByDesc('balance')->values(),
            ],
            'pnl' => [
                'today' => $window($today),
                'd7' => $window($today->copy()->subDays(7)),
                'month' => $window($today->copy()->startOfMonth()),
                'all' => $window(null),
            ],
            'win_rate' => $scored->isEmpty() ? null
                : round($scored->where('pnl_net', '>', 0)->count() / $scored->count() * 100, 1),
            'accounts_live' => $accounts->count(),
            'owners' => $accounts->pluck('uni_id')->unique()->count(),
            'traders_today' => $trades
                ->filter(fn ($t) => Carbon::parse($t->closed_at)->gte($today))
                ->pluck('uni_id')->unique()->count(),
        ];
    }

    /**
     * The platform's P&L calendar — the same days map as every per-user
     * calendar (UserStatsService::calendarDays), over the pooled accounts:
     * each day's `pct` is the pooled P&L over the pooled capital that day
     * started with, and every trade names its owner.
     */
    public function platformDailyPnl(string $scope): array
    {
        $accounts = $this->scopedAccounts($scope);
        $trades = $this->platformTrades($accounts, UserStatsService::DAY_TRADE_COLUMNS);
        $names = UserCredential::whereIn('uni_id', $accounts->pluck('uni_id')->unique())
            ->pluck('name', 'uni_id')->all();

        return $this->stats->calendarDays($accounts, $trades, $names);
    }

    /** Live real-money accounts of the scope: customers, the master, or both. */
    private function scopedAccounts(string $scope): Collection
    {
        $accounts = match ($scope) {
            'customers' => $this->customerAccounts(),
            'master' => $this->masterAccounts(),
            default => $this->customerAccounts()->concat($this->masterAccounts()),
        };

        return $accounts->whereNull('deleted_at')->values();
    }

    /** Closed trades of $accounts, sandbox-flagged rows dropped like pastRows(). */
    private function platformTrades(Collection $accounts, array $columns): Collection
    {
        return $this->stats->pastPositions($accounts, [...$columns, 'is_sandbox'])
            ->filter(fn ($t) => (int) $t->is_sandbox === 0)
            ->values();
    }

    // ------------------------------------------------------------------
    // Customers
    // ------------------------------------------------------------------

    public function customers(): array
    {
        $now = Carbon::now('UTC');
        $customers = UserCredential::where('type', 'user')
            ->get(['uni_id', 'name', 'email', 'status', 'created_at']);
        $names = $customers->pluck('name', 'uni_id');

        // Every customer account, live AND demo, for the per-exchange split;
        // the funnel and money figures use the live ones only.
        $all = $this->customerAccounts(includeDemo: true);
        $live = $all->where('demo', 0);
        $connected = $live->whereNull('deleted_at');
        $flows = $this->netFlowsByKey($connected);
        $minDeposit = (float) config('services.engine.min_deposit', 1000);

        $funded = $connected->filter(
            fn ($a) => (float) $a->initial_deposit + ($flows[$a->exchange.'|'.$a->api_key] ?? 0.0) >= $minDeposit
        );

        $closed7 = $this->pastRows($live, $now->copy()->subDays(7));

        $logs30 = TradeLog::mainFeed()->where('ts', '>=', $now->copy()->subDays(30))->get();
        $filledSince = fn (Carbon $since) => count($this->outcomes(
            $logs30->filter(fn ($l) => $l->ts && $l->ts->gte($since))
        )['filled_users']);

        // Customers the engine passed over most in the last 7 days.
        $missed = $this->outcomes(
            $logs30->filter(fn ($l) => $l->ts && $l->ts->gte($now->copy()->subDays(7)))
        )['missed_by_user'];
        $customerIds = $names->keys()->flip();
        $mostMissed = collect($missed)
            ->filter(fn ($row, $uni) => isset($customerIds[$uni]))
            ->map(fn ($row, $uni) => [
                'uni_id' => $uni,
                'name' => $names[$uni] ?? $uni,
                'missed' => $row['count'],
                'top_reason' => collect($row['reasons'])->sortDesc()->keys()->first(),
            ])
            ->sortByDesc('missed')->take(10)->values();

        $weeks = [];
        for ($i = 11; $i >= 0; $i--) {
            $start = $now->copy()->startOfWeek()->subWeeks($i);
            $weeks[] = [
                'week' => $start->toDateString(),
                'signups' => $customers->filter(
                    fn ($c) => $c->created_at && Carbon::parse($c->created_at)->between($start, $start->copy()->endOfWeek())
                )->count(),
            ];
        }

        $byExchange = [];
        foreach (ExchangeSchema::supported() as $ex) {
            $rows = $all->where('exchange', $ex)->whereNull('deleted_at');
            $byExchange[] = [
                'exchange' => $ex,
                'live' => $rows->where('demo', 0)->count(),
                'demo' => $rows->where('demo', 1)->count(),
                'capital' => round((float) $rows->where('demo', 0)->sum('balance'), 2),
            ];
        }

        $capitalByUser = $connected->groupBy('uni_id')
            ->map(fn ($rows) => (float) $rows->sum('balance'));

        $top = fn (Collection $values) => $values->sortDesc()->take(10)
            ->map(fn ($v, $uni) => ['uni_id' => $uni, 'name' => $names[$uni] ?? $uni, 'value' => round($v, 2)])
            ->values();

        return [
            'min_deposit' => $minDeposit,
            'funnel' => [
                ['key' => 'signed_up', 'count' => $customers->count()],
                ['key' => 'approved', 'count' => $customers->where('status', 'active')->count()],
                ['key' => 'connected', 'count' => $connected->pluck('uni_id')->unique()->count()],
                ['key' => 'funded', 'count' => $funded->pluck('uni_id')->unique()->count()],
                ['key' => 'traded_7d', 'count' => $closed7->pluck('uni_id')->unique()->count()],
            ],
            'active' => [
                'today' => $filledSince($now->copy()->startOfDay()),
                'd7' => $filledSince($now->copy()->subDays(7)),
                'd30' => $filledSince($now->copy()->subDays(30)),
            ],
            'status' => [
                'pending' => $customers->where('status', 'pending')->count(),
                'active' => $customers->where('status', 'active')->count(),
                'suspended' => $customers->where('status', 'suspended')->count(),
            ],
            'stopped_30d' => [
                'disconnected' => $live->filter(
                    fn ($a) => $a->deleted_at && Carbon::parse($a->deleted_at)->gte($now->copy()->subDays(30))
                )->count(),
                'disabled' => $connected->where('enabled', 0)->count(),
                'key_blocked' => $connected->where('key_status', ExchangeAccount::KEY_BLOCKED)->count(),
            ],
            'signups_weekly' => $weeks,
            'by_exchange' => $byExchange,
            'top_capital' => $top($capitalByUser),
            'profit' => $this->customerProfit($now, $names),
            'most_missed_7d' => $mostMissed,
        ];
    }

    /**
     * Every customer who closed a real-money trade this month and last
     * month, ranked by RETURN, with the master's figure beside them.
     *
     * Replaces "top customers by profit" (2026-11-11, Dima: "not correct").
     * Its dollars were right, but it ranked by dollars over a rolling 30
     * days: a month where the strategy lost read as a top list of losers,
     * and size decided the order. The return is the P&L calendar's own
     * figure — each day's P&L after fees over the capital that day STARTED
     * with ({@see UserStatsService::dailyReturns}), added up like the
     * analytics page's Period Return — so a withdrawal cannot inflate it:
     * a customer who lost 911 on 17k and then took 7k out reads −5%, not −9%
     * of what is left (Lloyd, Oct 2026). Months are UTC, like every P&L day.
     *
     * Real money only (demo, sandbox, SBXINV- excluded). A disconnected
     * account still counts for the months it traded.
     *
     * @param  Collection<string, string>  $names
     */
    private function customerProfit(Carbon $now, Collection $names): array
    {
        $windows = [
            'this_month' => [$now->copy()->startOfMonth()->toDateString(), $now->toDateString()],
            'last_month' => [
                $now->copy()->startOfMonth()->subMonthNoOverflow()->toDateString(),
                $now->copy()->startOfMonth()->subDay()->toDateString(),
            ],
        ];

        $daysFor = function (Collection $accounts): array {
            $trades = UserStatsService::withFeeBasis(
                $this->stats->pastPositions($accounts, [...UserStatsService::DAY_TRADE_COLUMNS, 'is_sandbox'])
                    ->filter(fn ($t) => (int) $t->is_sandbox === 0)
                    ->values()
            );
            $flows = $this->stats->transactions($accounts, UserStatsService::FLOW_COLUMNS);

            return UserStatsService::dailyReturns($trades, $flows, $accounts);
        };

        // The window's days ADDED (ReturnCalculator::period) — the same %
        // every other screen shows for the same person and dates.
        $summarise = function (array $days, string $from, string $to): ?array {
            $p = ReturnCalculator::period($days, $from, $to);
            if ($p['trades'] === 0) {
                return null;
            }

            return [
                'pnl' => $p['pnl'],
                'pnl_gross' => $p['pnl_gross'],
                'fees' => round($p['pnl_gross'] - $p['pnl'], 2),
                // Null only when no day had a balance on record.
                'pct' => $p['pct'],
                'trades' => $p['trades'],
            ];
        };

        $customerDays = $this->customerAccounts()->groupBy('uni_id')
            ->map(fn ($accs) => $daysFor($accs->values()));
        $master = $this->masterAccounts()->values();
        $masterDays = $master->isEmpty() ? [] : $daysFor($master);

        $out = [];
        foreach ($windows as $key => [$from, $to]) {
            $rows = $customerDays
                ->map(fn ($days, $uni) => ($s = $summarise($days, $from, $to))
                    ? ['uni_id' => $uni, 'name' => $names[$uni] ?? $uni] + $s
                    : null)
                ->filter()
                // Best return first; a row with no % goes last, by dollars.
                ->sort(fn ($a, $b) => [$b['pct'] !== null, $b['pct'] ?? 0, $b['pnl']]
                    <=> [$a['pct'] !== null, $a['pct'] ?? 0, $a['pnl']])
                ->values();
            $out[$key] = [
                'from' => $from,
                'to' => $to,
                'master' => $summarise($masterDays, $from, $to),
                'customers' => $rows->all(),
            ];
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Money
    // ------------------------------------------------------------------

    public function money(): array
    {
        $now = Carbon::now('UTC');
        $invoices = $this->invoiceQuery()->get();
        $names = UserCredential::whereIn('uni_id', $invoices->pluck('user_id')->unique())
            ->pluck('name', 'uni_id');

        $months = [];
        for ($i = 11; $i >= 0; $i--) {
            $m = $now->copy()->startOfMonth()->subMonths($i)->format('Y-m');
            $rows = $invoices->where('month_year', $m);
            $months[] = [
                'month' => $m,
                'invoiced' => round((float) $rows->sum('total_fee'), 2),
                'collected' => round((float) $rows->where('status', 'paid')->sum('total_fee'), 2),
                'outstanding' => round((float) $rows->where('status', '!=', 'paid')->sum('total_fee'), 2),
                'count' => $rows->count(),
            ];
        }

        $paid = $invoices->where('status', 'paid')->filter(fn ($i) => $i->paid_at);
        $daysToPay = $paid->map(
            fn ($i) => Carbon::parse($i->created_at)->floatDiffInDays(Carbon::parse($i->paid_at))
        );
        $onTime = $paid->filter(
            fn ($i) => ! $i->due_date || Carbon::parse($i->paid_at)->lte(Carbon::parse($i->due_date)->endOfDay())
        );

        $overdue = $invoices->whereIn('status', ['pending', 'overdue', 'failed'])
            ->filter(fn ($i) => $this->isOverdue($i))
            ->sortBy('due_date')
            ->take(25)
            ->map(fn ($i) => [
                'id' => $i->id,
                'uni_id' => $i->user_id,
                'name' => $names[$i->user_id] ?? $i->user_id,
                'exchange' => $i->exchange,
                'month' => $i->month_year,
                'amount' => round((float) $i->total_fee, 2),
                'due_date' => $this->iso($i->due_date),
                'days_late' => (int) floor(Carbon::parse($i->due_date)->endOfDay()->floatDiffInDays($now)),
            ])->values();

        $customer = $this->customerAccounts()->whereNull('deleted_at');
        $master = $this->masterAccounts()->whereNull('deleted_at');
        $flows30 = $this->flowsSince($customer, $now->copy()->subDays(30));

        return [
            'monthly' => $months,
            'totals' => [
                'invoiced' => round((float) $invoices->sum('total_fee'), 2),
                'collected' => round((float) $invoices->where('status', 'paid')->sum('total_fee'), 2),
                'outstanding' => round((float) $invoices->where('status', '!=', 'paid')->sum('total_fee'), 2),
            ],
            'avg_days_to_pay' => $daysToPay->isEmpty() ? null : round($daysToPay->avg(), 1),
            'on_time_share' => $paid->isEmpty() ? null : round($onTime->count() / $paid->count() * 100, 1),
            'overdue' => $overdue,
            'under_management' => [
                'customers' => round((float) $customer->sum('balance'), 2),
                'customer_accounts' => $customer->count(),
                'master' => round((float) $master->sum('balance'), 2),
                'deposits_30d' => round($flows30['deposits'], 2),
                'withdrawals_30d' => round($flows30['withdrawals'], 2),
            ],
            'transfers' => [
                'unmatched' => TronTransfer::where('status', TronTransfer::STATUS_UNMATCHED)->count(),
                'ignored' => TronTransfer::where('status', TronTransfer::STATUS_IGNORED)->count(),
                'settled' => TronTransfer::where('status', TronTransfer::STATUS_SETTLED)->count(),
            ],
            'forecast' => $this->forecast($now),
        ];
    }

    /**
     * "Future invoice": what the running month would bill if it closed NOW.
     *
     * Every figure comes from InvoiceService::computeForAccount — the same
     * math `generateForAccount` persists, run without writing — so the
     * forecast is the invoice the customer would get, not a second estimate
     * of it. REALIZED fee only (owner, 2026-09-29): the unrealized share
     * swings with open positions until the month closes. The high-water-mark
     * gate is still the invoice's own (InvoiceService::applyHighWaterMark),
     * because that is what decides whether a fee is charged at all.
     *
     * Customers' LIVE, real accounts only. An exchange with no P&L source
     * yet (MEXC, Bybit) is counted, not guessed at.
     */
    private function forecast(Carbon $now): array
    {
        $month = $now->format('Y-m');
        $live = $this->customerAccounts()->whereNull('deleted_at');
        $billable = $live->filter(fn ($a) => InvoiceService::canInvoice($a->exchange));
        $users = UserCredential::whereIn('uni_id', $live->pluck('uni_id')->unique())
            ->get(['uni_id', 'name', 'realized_percentage', 'unrealized_percentage'])
            ->keyBy('uni_id');
        $models = BinanceAccount::whereIn('id', $billable->where('exchange', 'binance')->pluck('id'))
            ->get()->keyBy('id');

        $rows = $billable->map(function ($a) use ($month, $users, $models) {
            $model = $models[$a->id] ?? null;
            if (! $model) {
                return null;
            }
            $user = $users[$a->uni_id] ?? null;
            $rate = (float) ($user?->realized_percentage ?? \App\Models\UserCredential::DEFAULT_REALIZED_PERCENTAGE);
            $inv = $this->invoices->computeForAccount($model, $month, [
                'realized' => $rate,
                'unrealized' => (float) ($user?->unrealized_percentage ?? \App\Models\UserCredential::DEFAULT_UNREALIZED_PERCENTAGE),
            ], $a->exchange);
            $realized = (float) $inv['realized_pnl'];

            return [
                'uni_id' => $a->uni_id,
                'name' => $user?->name ?? $a->uni_id,
                'account' => $a->name,
                'exchange' => $a->exchange,
                'realized_pnl' => round($realized, 2),
                'rate' => $rate,
                'hwm' => round((float) $inv['hwm_before'], 2),
                'equity' => round((float) $inv['performance_equity'], 2),
                // Small fees from earlier months are in the bill; under the
                // minimum nothing is billed and the whole amount moves on.
                'fee' => $inv['carried_out'] !== null ? 0.0 : round((float) $inv['fee_realized'] + (float) $inv['carried_in'], 2),
                'moves_on' => $inv['carried_out'] === null ? null : round((float) $inv['carried_out'], 2),
                // performance_equity, not equity_end: the same test the invoice
                // makes, with this month's deposits/withdrawals set aside.
                'status' => $realized <= 0 ? 'no_profit'
                    : ((float) $inv['performance_equity'] <= (float) $inv['hwm_before'] ? 'below_hwm'
                        : ($inv['carried_out'] !== null ? 'small' : 'billable')),
            ];
        })->filter()->sortByDesc(fn ($r) => [$r['fee'], $r['realized_pnl']])->values();

        return [
            'month' => $month,
            'as_of' => $now->toIso8601String(),
            'total' => round($rows->sum('fee'), 2),
            'realized_pnl' => round($rows->sum('realized_pnl'), 2),
            'billable_accounts' => $rows->where('status', 'billable')->count(),
            'accounts' => $rows->all(),
            'not_supported' => $live->reject(fn ($a) => InvoiceService::canInvoice($a->exchange))
                ->countBy('exchange')
                ->map(fn ($n, $ex) => ['exchange' => $ex, 'accounts' => $n])
                ->values()->all(),
        ];
    }

    // ------------------------------------------------------------------
    // System
    // ------------------------------------------------------------------

    public function system(): array
    {
        $today = Carbon::now('UTC')->startOfDay();
        $venues = [];
        foreach (ExchangeSchema::supported() as $ex) {
            $s = ExchangeSchema::for($ex);
            $logs = TradeLog::mainFeed()->where('exchange', $ex)->where('ts', '>=', $today)->get();
            $errors = [];
            foreach ($logs as $log) {
                foreach (is_array($log->details) ? $log->details : [] as $row) {
                    if (($row['status'] ?? null) === 'failed') {
                        $msg = $this->shortError((string) ($row['error'] ?? $row['reason'] ?? 'unknown'));
                        $errors[$msg] = ($errors[$msg] ?? 0) + 1;
                    }
                }
            }
            arsort($errors);

            $venues[] = [
                'exchange' => $ex,
                'last_signal_at' => $this->iso(TradeLog::mainFeed()->where('exchange', $ex)->max('ts')),
                'last_close_synced_at' => $this->iso(DB::table($s->pastPositions)->max('created_at')),
                'last_key_check_at' => $this->iso(DB::table($s->accountsTable)->max('key_checked_at')),
                'signals_today' => $logs->count(),
                'failed_today' => (int) $logs->sum('failed'),
                'keys_blocked_today' => DB::table($s->accountsTable)
                    ->whereNull('deleted_at')->where('key_blocked_at', '>=', $today)->count(),
                'errors_today' => collect($errors)->take(5)
                    ->map(fn ($n, $msg) => ['message' => $msg, 'count' => $n])->values(),
            ];
        }

        $networks = array_map(function (string $network) {
            $t = $this->env->tron($network);

            return [
                'name' => $network,
                'label' => $t['label'],
                'configured' => $t['configured'],
                'last_scan_at' => TronGateway::lastScanAt($network)?->toIso8601String(),
                'scan_stale' => $t['configured'] && TronGateway::scanIsStale($network),
            ];
        }, array_keys((array) config('payments.tron.networks', [])));

        return ['venues' => $venues, 'payment_watcher' => $networks];
    }

    // ------------------------------------------------------------------
    // Strategies
    // ------------------------------------------------------------------

    /**
     * Closed trades per strategy for a scope, from every exchange's table.
     * The client computes the statistics (lib/strategyStats.ts), so every
     * trade row carries what that math reads plus `exchange` and `uni_id`.
     *
     * `all` also carries TESTER accounts' trades — demo or not — from the
     * moment the test feed went live, so a strategy run on the test feed
     * (QuantLab) gets its own card like any other. Never earlier: a tester
     * account may have followed the main feed before it became one, and
     * those demo trades would otherwise fold into the real strategy's card.
     *
     * `all` also carries the SUB-MASTER's real-money trades (2026-11-27,
     * "QuantLab shall be seen on this page") from SUBMASTER_STRATEGIES_SINCE.
     * They are named "VWMA Reversion - QuantLab (Submaster)" by the ENGINE
     * (hooks.SUBMASTER_STRATEGY, 2026-12-07), whatever QuantLab's alert says —
     * QuantLab sends the master's own "VWMA-Reversion" — so they get their own
     * card and never fold into the master's. A second QuantLab strategy keeps
     * its own name too ("ANN Strategy V3 (QL)", 2026-12-11,
     * hooks.submaster_strategy), so it gets its own card with no change here.
     *
     * @param  'master'|'customers'|'all'  $scope
     */
    public function strategyTrades(string $scope, ?string $exchange = null): Collection
    {
        $accounts = match ($scope) {
            'master' => $this->masterAccounts(),
            'customers' => $this->customerAccounts(),
            default => $this->masterAccounts()->concat($this->customerAccounts()),
        };
        $testers = $scope === 'all' ? $this->testerAccounts() : collect();
        $submasters = $scope === 'all' ? $this->submasterAccounts() : collect();
        if ($exchange) {
            $accounts = $accounts->where('exchange', $exchange);
            $testers = $testers->where('exchange', $exchange);
            $submasters = $submasters->where('exchange', $exchange);
        }

        $rows = $this->pastRows($accounts)
            ->concat($this->pastRows($testers, Carbon::parse(self::TEST_FEED_SINCE, 'UTC')))
            ->concat($this->pastRows($submasters, Carbon::parse(self::SUBMASTER_STRATEGIES_SINCE, 'UTC')))
            ->filter(fn ($p) => trim((string) $p->strategy) !== '');

        // Whose trade it was: the owner's name and role, so the strategy page
        // can name each row and narrow to the master alone (2026-11-19). Read
        // from user_credentials, never the account's free-text name.
        $owners = UserCredential::whereIn('uni_id', $rows->pluck('uni_id')->unique()->values())
            ->get(['uni_id', 'name', 'type'])->keyBy('uni_id');

        return $rows
            ->sortBy('closed_at')
            ->map(fn ($p) => [
                'strategy' => $p->strategy,
                'symbol' => $p->symbol,
                'realized_pnl' => $p->realized_pnl !== null ? (float) $p->realized_pnl : null,
                'exchange_fee' => $p->exchange_fee !== null ? (float) $p->exchange_fee : null,
                'closed_at' => $p->closed_at,
                'exchange' => $p->exchange,
                // LONG / SHORT — the strategy page's side filter (2026-11-23).
                'side' => TradeSide::closed($p->position_side ?? null, $p->side ?? null),
                'uni_id' => $p->uni_id,
                'owner_name' => $owners[$p->uni_id]->name ?? null,
                'owner_role' => $owners[$p->uni_id]->type ?? null,
                'increments' => (int) ($p->increments_closed ?? 1),
                // The closed quantity in coins, unsigned (side says which way) —
                // the day popup prints it like the trader's calendar (2026-12-07).
                'position_amt' => $p->position_amt !== null ? abs((float) $p->position_amt) : null,
            ])
            ->values();
    }

    /**
     * Per-strategy signal reliability (from the engine's own signal log) and
     * how each customer's result compares with the master's on the same
     * strategy over the same window.
     */
    public function strategyInsights(?string $exchange, ?string $from, ?string $to): array
    {
        $logs = TradeLog::mainFeed()
            ->whereNotNull('strategy')->where('strategy', '!=', '')
            ->when($exchange, fn ($q) => $q->where('exchange', $exchange))
            ->when($from, fn ($q) => $q->where('ts', '>=', $from.' 00:00:00'))
            ->when($to, fn ($q) => $q->where('ts', '<=', $to.' 23:59:59'))
            ->get();

        $reliability = [];
        foreach ($logs->groupBy('strategy') as $strategy => $rows) {
            $signals = $rows->where('category', '!=', 'rejected');
            $fanned = $signals->filter(fn ($l) => (int) $l->target_count > 0 || (int) $l->filled + (int) $l->failed + (int) $l->skipped > 0);
            $out = $this->outcomes($rows);

            $reliability[$strategy] = [
                'signals' => $signals->count(),
                'rejected' => $rows->where('category', 'rejected')->count(),
                'full' => $fanned->filter(fn ($l) => (int) $l->filled > 0 && (int) $l->failed + (int) $l->skipped === 0)->count(),
                'partial' => $fanned->filter(fn ($l) => (int) $l->filled > 0 && (int) $l->failed + (int) $l->skipped > 0)->count(),
                'missed' => $fanned->filter(fn ($l) => (int) $l->filled === 0)->count(),
                'account_fills' => (int) $rows->sum('filled'),
                'account_skips' => (int) $rows->sum('skipped'),
                'account_fails' => (int) $rows->sum('failed'),
                'reasons' => $out['reasons'],
                'last_signal_at' => $this->iso($rows->max('ts')),
            ];
        }

        // Customers vs master: the master's result is what the strategy
        // "should" have delivered; a customer far below it on the same
        // strategy missed trades or was sized differently.
        $inRange = function (Collection $rows) use ($from, $to) {
            return $rows->filter(function ($p) use ($from, $to) {
                $d = substr((string) $p['closed_at'], 0, 10);

                return (! $from || $d >= $from) && (! $to || $d <= $to);
            });
        };
        $master = $inRange($this->strategyTrades('master', $exchange));
        $customers = $inRange($this->strategyTrades('customers', $exchange));
        $names = UserCredential::whereIn('uni_id', $customers->pluck('uni_id')->unique())
            ->pluck('name', 'uni_id');

        $compare = [];
        foreach ($master->concat($customers)->pluck('strategy')->unique() as $strategy) {
            $m = $master->where('strategy', $strategy);
            $mTrades = (int) $m->sum('increments');
            $mStats = $this->tradeStats($m);

            $rows = $customers->where('strategy', $strategy)->groupBy('uni_id')
                ->map(function (Collection $t, $uni) use ($mTrades, $names) {
                    $stats = $this->tradeStats($t);

                    return [
                        'uni_id' => $uni,
                        'name' => $names[$uni] ?? $uni,
                        'trades' => (int) $t->sum('increments'),
                        'participation' => $mTrades > 0 ? round(min(1, $t->sum('increments') / $mTrades) * 100, 1) : null,
                    ] + $stats;
                })
                ->sortBy(fn ($r) => $r['participation'] ?? 101)
                ->values();

            $compare[$strategy] = [
                'master' => ['trades' => $mTrades] + $mStats,
                'customers_avg' => [
                    'customers' => $rows->count(),
                    'win_rate' => $rows->whereNotNull('win_rate')->avg('win_rate'),
                    'participation' => $rows->whereNotNull('participation')->avg('participation'),
                ],
                'customers' => $rows->take(15),
            ];
        }

        return ['reliability' => $reliability, 'compare' => $compare];
    }

    // ------------------------------------------------------------------
    // Shared helpers
    // ------------------------------------------------------------------

    /**
     * Win rate and dollars. No % (2026-12-01): it divided by TODAY's balance,
     * a second way of measuring a return that nothing showed; every % comes
     * from ReturnCalculator. A close still waiting for its result is left out
     * of the win rate.
     *
     * @return array{win_rate: float|null, pnl: float}
     */
    private function tradeStats(Collection $trades): array
    {
        $settled = $trades->filter(fn ($t) => ($t['realized_pnl'] ?? null) !== null);
        $n = $settled->count();
        $pnl = (float) $settled->sum(fn ($t) => (float) $t['realized_pnl']);

        return [
            'win_rate' => $n ? round($settled->filter(fn ($t) => (float) $t['realized_pnl'] > 0)->count() / $n * 100, 1) : null,
            'pnl' => round($pnl, 2),
        ];
    }

    /**
     * Every account of the master's that traded real money, soft-deleted
     * included.
     */
    public function masterAccounts(): Collection
    {
        $masterIds = UserCredential::where('type', 'master')->pluck('uni_id');

        return $this->accounts()
            ->filter(fn ($a) => $masterIds->contains($a->uni_id) && (int) $a->demo === 0);
    }

    /** Customer accounts (type = user), soft-deleted included; demo excluded unless asked. */
    public function customerAccounts(bool $includeDemo = false): Collection
    {
        $ids = UserCredential::where('type', 'user')->pluck('uni_id')->flip();

        return $this->accounts()->filter(
            fn ($a) => isset($ids[$a->uni_id]) && ($includeDemo || (int) $a->demo === 0)
        )->values();
    }

    /** Tester accounts (type = tester), demo included — the test feed's accounts. */
    private function testerAccounts(): Collection
    {
        $ids = UserCredential::where('type', 'tester')->pluck('uni_id')->flip();

        return $this->accounts()->filter(fn ($a) => isset($ids[$a->uni_id]))->values();
    }

    /** Sub-master accounts (type = submaster), real money only — the sub-master feed's accounts. */
    public function submasterAccounts(): Collection
    {
        $ids = UserCredential::where('type', UserCredential::SUBMASTER)->pluck('uni_id')->flip();

        return $this->accounts()->filter(
            fn ($a) => isset($ids[$a->uni_id]) && (int) $a->demo === 0
        )->values();
    }

    /** Every non-sandbox account on every exchange, tagged with its exchange. */
    private function accounts(): Collection
    {
        if ($this->accountsCache !== null) {
            return $this->accountsCache;
        }
        $rows = collect();
        foreach (ExchangeSchema::supported() as $ex) {
            $rows = $rows->concat(
                DB::table(ExchangeSchema::for($ex)->accountsTable)
                    ->where('is_sandbox', 0)
                    ->where('api_key', 'not like', self::SANDBOX_KEY_PREFIX.'%')
                    ->get(['id', 'uni_id', 'api_key', 'name', 'balance', 'unrealized_pnl', 'initial_deposit', 'demo',
                        'enabled', 'key_status', 'key_blocked_at', 'deleted_at', 'created_at'])
                    ->each(fn ($a) => $a->exchange = $ex)
            );
        }

        return $this->accountsCache = $rows->values();
    }

    /** One read of every account per request; each tab slices it several ways. */
    private ?Collection $accountsCache = null;

    /** Closed trades of the given accounts, each from its own exchange's table. */
    private function pastRows(Collection $accounts, ?Carbon $since = null): Collection
    {
        $rows = collect();
        foreach ($accounts->groupBy('exchange') as $ex => $accs) {
            $rows = $rows->concat(
                DB::table(ExchangeSchema::for($ex)->pastPositions)
                    ->whereIn('api_key', $accs->pluck('api_key')->all())
                    ->where('is_sandbox', 0)
                    ->when($since, fn ($q) => $q->where('closed_at', '>=', $since))
                    ->get(['uni_id', 'symbol', 'strategy', 'realized_pnl', 'exchange_fee',
                        'closed_at', 'increments_closed', 'position_side', 'side', 'position_amt'])
                    ->each(fn ($p) => $p->exchange = $ex)
            );
        }

        return $rows->values();
    }

    /** @return array<string, float> "exchange|api_key" => deposits − withdrawals */
    private function netFlowsByKey(Collection $accounts): array
    {
        $out = [];
        foreach ($accounts->groupBy('exchange') as $ex => $accs) {
            DB::table(ExchangeSchema::for($ex)->transactions)
                ->whereIn('api_key', $accs->pluck('api_key')->all())
                ->get(['api_key', 'type', 'amount'])
                ->each(function ($t) use ($ex, &$out) {
                    $sign = $t->type === 'DEPOSIT' ? 1 : ($t->type === 'WITHDRAWAL' ? -1 : 0);
                    $out[$ex.'|'.$t->api_key] = ($out[$ex.'|'.$t->api_key] ?? 0.0) + $sign * (float) $t->amount;
                });
        }

        return $out;
    }

    /** @return array{deposits: float, withdrawals: float} */
    private function flowsSince(Collection $accounts, Carbon $since): array
    {
        $in = 0.0;
        $out = 0.0;
        foreach ($accounts->groupBy('exchange') as $ex => $accs) {
            $rows = DB::table(ExchangeSchema::for($ex)->transactions)
                ->whereIn('api_key', $accs->pluck('api_key')->all())
                ->where('created_at', '>=', $since)
                ->get(['type', 'amount']);
            $in += (float) $rows->where('type', 'DEPOSIT')->sum('amount');
            $out += (float) $rows->where('type', 'WITHDRAWAL')->sum('amount');
        }

        return ['deposits' => $in, 'withdrawals' => $out];
    }

    /**
     * Walk the fan-out details of a set of signal-log rows.
     *
     * @return array{reasons: array<string,int>, filled_users: array<string,true>,
     *               missed_by_user: array<string, array{count:int, reasons: array<string,int>}>}
     */
    private function outcomes(iterable $logs): array
    {
        $reasons = [];
        $filled = [];
        $missed = [];
        foreach ($logs as $log) {
            foreach (is_array($log->details) ? $log->details : [] as $row) {
                $status = $row['status'] ?? null;
                $uni = $row['uni_id'] ?? null;
                if ($status === 'filled') {
                    if ($uni) {
                        $filled[$uni] = true;
                    }

                    continue;
                }
                if ($status !== 'skipped' && $status !== 'failed') {
                    continue;
                }
                $reason = $status === 'failed'
                    ? 'order failed'
                    : strtolower(trim((string) ($row['reason'] ?? 'skipped')));
                $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
                if ($uni) {
                    $missed[$uni]['count'] = ($missed[$uni]['count'] ?? 0) + 1;
                    $missed[$uni]['reasons'][$reason] = ($missed[$uni]['reasons'][$reason] ?? 0) + 1;
                }
            }
        }
        arsort($reasons);

        return ['reasons' => $reasons, 'filled_users' => $filled, 'missed_by_user' => $missed];
    }

    /** Blocked keys on live, connected accounts of any owner, most urgent first. */
    private function blockedKeys(): Collection
    {
        $names = UserCredential::pluck('name', 'uni_id');

        return $this->accounts()
            ->whereNull('deleted_at')
            ->where('key_status', ExchangeAccount::KEY_BLOCKED)
            ->map(function ($a) use ($names) {
                $graceEnds = $a->key_blocked_at
                    ? Carbon::parse($a->key_blocked_at)->addDays(ExchangeAccount::KEY_GRACE_DAYS)
                    : null;

                return [
                    'id' => $a->id,
                    'exchange' => $a->exchange,
                    'account' => $a->name,
                    'uni_id' => $a->uni_id,
                    'owner' => $names[$a->uni_id] ?? $a->uni_id,
                    'demo' => (bool) $a->demo,
                    'days_left' => $graceEnds ? (int) ceil(now()->floatDiffInDays($graceEnds, false)) : null,
                ];
            })
            ->sortBy(fn ($r) => $r['days_left'] ?? 99)
            ->values();
    }

    /** Accounts switched off while their owner has an overdue invoice (engine:mark-overdue). */
    private function pausedForPayment(Collection $overdue): Collection
    {
        $owing = $overdue->pluck('user_id')->unique()->flip();

        return $this->customerAccounts()
            ->whereNull('deleted_at')
            ->where('enabled', 0)
            ->filter(fn ($a) => isset($owing[$a->uni_id]));
    }

    private function invoiceQuery()
    {
        return Invoice::query()->where(function ($q) {
            $q->whereNull('api_key')->orWhere('api_key', 'not like', self::SANDBOX_KEY_PREFIX.'%');
        });
    }

    private function isOverdue($invoice): bool
    {
        if ($invoice->status === 'overdue') {
            return true;
        }

        return $invoice->due_date !== null
            && Carbon::parse($invoice->due_date)->endOfDay()->isPast();
    }

    /** First line of an exchange error, capped — the group key for "errors today". */
    private function shortError(string $message): string
    {
        $line = trim(strtok($message, "\n") ?: $message);

        return mb_strlen($line) > 120 ? mb_substr($line, 0, 117).'…' : $line;
    }

    private function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse($value, 'UTC')->toIso8601String();
    }
    /**
     * Closes made outside the bot in the last 7 days, every exchange, real
     * money only: the count and the latest few (account, coin, when, P&L).
     *
     * @return array{count: int, latest: list<array<string, mixed>>}
     */
    /**
     * Invoices CUSTOMERS paid in the last `RECENT_PAYMENT_DAYS`, newest first
     * — fee > 0 (a $0 month is stored paid but collected nothing), real
     * accounts only (invoiceQuery drops `SBXINV-`). Cache-busted by
     * InvoiceService::settle, so a payment shows the moment it lands.
     *
     * @return array{count: int, amount: float, days: int, latest: list<array<string, mixed>>}
     */
    private function recentPayments(): array
    {
        $rows = $this->invoiceQuery()
            ->join('user_credentials as u', 'u.uni_id', '=', 'invoices.user_id')
            ->where('u.type', 'user')
            ->where('invoices.status', 'paid')
            ->where('invoices.total_fee', '>', 0)
            ->where('invoices.paid_at', '>=', now()->subDays(self::RECENT_PAYMENT_DAYS))
            ->orderByDesc('invoices.paid_at')
            ->get(['invoices.id', 'invoices.user_id', 'u.name', 'invoices.exchange', 'invoices.month_year',
                'invoices.total_fee', 'invoices.paid_amount', 'invoices.payment_provider', 'invoices.paid_at']);

        $amount = fn ($r) => round((float) ($r->paid_amount ?? $r->total_fee), 2);

        return [
            'count' => $rows->count(),
            'amount' => round($rows->sum($amount), 2),
            'days' => self::RECENT_PAYMENT_DAYS,
            'latest' => $rows->take(8)->map(fn ($r) => [
                'invoice_id' => (int) $r->id,
                'uni_id' => $r->user_id,
                'name' => $r->name,
                'exchange' => $r->exchange ?: 'binance',
                'month_year' => $r->month_year,
                'amount' => $amount($r),
                'provider' => $r->payment_provider,
                'paid_at' => $this->iso($r->paid_at),
            ])->values()->all(),
        ];
    }

    private function outsideCloses(): array
    {
        $since = now()->subDays(7)->toDateTimeString();
        $rows = collect();
        foreach (ExchangeSchema::supported() as $exchange) {
            $schema = ExchangeSchema::for($exchange);
            $rows = $rows->concat(
                DB::table("{$schema->pastPositions} as t")
                    ->leftJoin("{$schema->accountsTable} as a", 't.api_key', '=', 'a.api_key')
                    ->where('t.close_source', \App\Services\Positions\CloseSource::OUTSIDE)
                    ->where('t.closed_at', '>=', $since)
                    ->where('t.is_sandbox', 0)
                    ->get(['t.id', 't.uni_id', 'a.name as account_name', 'a.demo', 't.symbol', 't.position_side', 't.realized_pnl', 't.closed_at'])
                    ->map(fn ($r) => [
                        'id' => $r->id,
                        'exchange' => $exchange,
                        'uni_id' => $r->uni_id,
                        'account_name' => $r->account_name,
                        'demo' => (bool) $r->demo,
                        'symbol' => $r->symbol,
                        'side' => $r->position_side,
                        'realized_pnl' => $r->realized_pnl === null ? null : round((float) $r->realized_pnl, 2),
                        'closed_at' => $this->iso($r->closed_at),
                    ])
            );
        }

        return [
            'count' => $rows->count(),
            'latest' => $rows->sortByDesc('closed_at')->take(5)->values()->all(),
        ];
    }
}
