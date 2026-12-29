<?php

namespace App\Http\Controllers;

use App\Services\Engine\WebhookPaths;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureStaff;
use App\Models\Invoice;
use App\Models\ReferralTracking;
use App\Models\UserCredential;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\UserScoreboard;
use App\Services\Discord\DiscordRoleSync;
use App\Services\EngineCache;
use App\Services\InvoiceService;
use App\Services\Exchanges\AccountRefresh;
use App\Services\Exchanges\ExchangeSchema;
use App\Services\Positions\EntryStreak;
use App\Services\UserStatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Admin user-detail endpoints (auth:sanctum + admin middleware) — everything
 * the /admin/users/{uniId} page renders: profile + accounts, headline stats,
 * daily P&L calendar, positions, invoices, and the admin edits (fee
 * percentages, suspend / reactivate).
 *
 * Every read here honours `?exchange=` — the page's exchange pill. It is the
 * same scope the trader's own dashboard applies (UserStatsService), so the
 * admin looking at "MEXC" sees exactly the figures the user sees under their
 * MEXC pill: equity, P&L, calendar, positions and invoices all narrowed to
 * that venue's accounts and tables, never one card filtered beside another
 * still pooling every exchange.
 */
class AdminUserController extends Controller
{
    /** Every value `user_credentials.type` may hold — what an admin may assign. */
    public const ROLES = ['user', ...EnsureAdmin::ROLES, EnsureStaff::COLLABORATOR, UserCredential::TESTER, UserCredential::SUBMASTER];

    /**
     * Keys a read-only collaborator never receives from show() / store() /
     * update()'s profile block: the negotiated fee settings and the referral
     * count (affiliate business). The account list is dropped separately.
     */
    public const LIMITED_HIDDEN_PROFILE_KEYS = [
        'realized_percentage', 'unrealized_percentage', 'affiliate_percentage', 'referrals_count',
    ];

    /** Billing-derived summary keys a collaborator never receives. */
    public const LIMITED_HIDDEN_SUMMARY_KEYS = ['hwm', 'commissions'];

    public function __construct(
        private UserStatsService $stats,
        private InvoiceService $invoices,
        private DiscordRoleSync $discordRoles,
        private AdminAudit $audit,
        private \App\Services\Admin\CustomerStatus $customerStatus,
    ) {}

    /**
     * The `?exchange=` filter: missing/'all' pools every supported exchange,
     * a venue name narrows to it, and a venue we have no tables for (bybit)
     * is a 400 rather than a silent Binance answer under a MEXC label.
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
     * GET /api/admin/users/{uniId}
     * Profile block + every exchange account (incl. demo / disabled /
     * disconnected) with per-account realized P&L and high-water mark.
     */
    public function show(Request $request, string $uniId): JsonResponse
    {
        $user = UserCredential::find($uniId);
        if (! $user) {
            return $this->userNotFound();
        }

        // A collaborator sees the profile only: no fee settings, no referral
        // count, and no account list at all (names, masked keys, balances,
        // deposits, HWM are account details they are not cleared for).
        if (EnsureStaff::isLimited($request)) {
            return response()->json([
                'success' => true,
                'user' => array_diff_key(
                    $this->userPayload($user),
                    array_flip(self::LIMITED_HIDDEN_PROFILE_KEYS),
                ),
            ]);
        }

        $accounts = $this->stats->allAccounts($uniId);

        // Per-account aggregates in one grouped query per exchange (no N+1).
        $realizedByKey = collect();
        foreach (ExchangeSchema::supported() as $ex) {
            $realizedByKey = $realizedByKey->union(
                DB::table(ExchangeSchema::for($ex)->pastPositions)
                    ->where('uni_id', $uniId)
                    ->groupBy('api_key')
                    ->selectRaw('api_key, SUM(realized_pnl) AS pnl')
                    ->pluck('pnl', 'api_key')
            );
        }

        // Each account's CURRENT mark (latest month) — a withdrawal lowers it
        // since 2026-11-08, so MAX(hwm_after) would show a stale, higher one.
        $hwmByAccount = Invoice::latestHwmByAccount(DB::table('invoices')
            ->where('user_id', $uniId)
            ->get(['exchange', 'account_id', 'month_year', 'hwm_after']));

        // Is the bot trading for them, and if not why; what they owe and how
        // they last paid (the admin audit, 2026-11-11). Same answer as the list.
        $standing = $this->customerStatus->forUser($uniId);

        return response()->json([
            'success' => true,
            'user' => $this->userPayload($user) + [
                'standing' => array_diff_key($standing, ['accounts' => 1]) ?: null,
                'referred_by' => $this->referredBy($uniId),
                'accounts' => $accounts->map(fn ($a) => [
                    'id' => $a->id,
                    'name' => $a->name,
                    'exchange' => $a->exchange,
                    'api_key' => $this->maskKey($a->api_key),
                    'demo' => (bool) $a->demo,
                    'enabled' => (bool) $a->enabled,
                    'balance' => round((float) $a->balance, 2),
                    'unrealized_pnl' => round((float) $a->unrealized_pnl, 2),
                    'realized_pnl' => round((float) ($realizedByKey[$a->api_key] ?? 0), 2),
                    'initial_deposit' => round((float) $a->initial_deposit, 2),
                    'currency_type' => $a->currency_type,
                    'hwm' => round((float) ($hwmByAccount[$a->exchange.':'.$a->id] ?? 0), 2),
                    'deleted_at' => $a->deleted_at?->toISOString(),
                    // The key's verdict, shown on the account card (it used to
                    // show only on API Keys) — and why the account is not trading.
                    'key_status' => $a->key_status,
                    'key_error_reason' => $a->key_error_reason,
                    'key_blocked_at' => $a->key_blocked_at?->toISOString(),
                    'trading' => $standing['accounts'][$a->exchange.':'.$a->id] ?? null,
                ])->values(),
                'delete_blockers' => $this->deleteBlockers($user, $request->user()->uni_id),
            ],
        ]);
    }

    /**
     * POST /api/admin/users/{uniId}/refresh
     *
     * Read this user's connected accounts from their exchanges NOW — balance
     * and open positions — instead of waiting for the pollers (300 s). Scoped
     * to the user's keys, so one press costs one exchange read per account.
     * The page then re-reads its figures from the DB the engine just wrote.
     */
    public function refresh(string $uniId, AccountRefresh $refresh): JsonResponse
    {
        if (! UserCredential::find($uniId)) {
            return $this->userNotFound();
        }

        return PositionRefreshController::respond($refresh->forUser($uniId));
    }

    /**
     * DELETE /api/admin/users/{uniId}
     *
     * Permanently remove a SUSPENDED user who has nothing on record — the
     * rejected sign-up, the test account. Guards are re-evaluated here, never
     * trusted from the page: a user with invoices, any exchange account
     * (connected or disconnected — deleting the user would cascade those rows
     * and orphan their trades and transfers) or referred users is refused,
     * because each of those is history someone else reads.
     */
    public function destroy(Request $request, string $uniId): JsonResponse
    {
        $user = UserCredential::find($uniId);
        if (! $user) {
            return $this->userNotFound();
        }

        $blockers = $this->deleteBlockers($user, $request->user()->uni_id);
        if ($blockers !== []) {
            return response()->json([
                'success' => false,
                'error_code' => 'NOT_DELETABLE',
                'message' => $blockers[0],
                'blockers' => $blockers,
            ], 422);
        }

        DB::transaction(function () use ($user) {
            $user->tokens()->delete();
            $user->delete();
        });

        Cache::forget(AdminInsightsController::CACHE_PREFIX.'overview');
        Cache::forget(AdminInsightsController::CACHE_PREFIX.'customers');

        $this->audit->record($request->user()->uni_id, $user->uni_id, 'user.deleted',
            'Deleted '.($user->name ?: $user->email), ['email' => $user->email, 'type' => $user->type]);

        return response()->json(['success' => true, 'message' => 'User deleted.']);
    }

    /**
     * Why this user may not be deleted — empty when they may. Shown on the
     * page before the button is pressed, and checked again by destroy().
     *
     * @return list<string>
     */
    private function deleteBlockers(UserCredential $user, string $actorUniId): array
    {
        if ($user->type === 'master') {
            return ['The master account cannot be deleted.'];
        }
        if ($user->uni_id === $actorUniId) {
            return ['You cannot delete your own account.'];
        }
        if ($user->status !== 'suspended') {
            return ['Only a suspended account can be deleted.'];
        }

        $blockers = [];
        $invoices = Invoice::where('user_id', $user->uni_id)->count();
        if ($invoices > 0) {
            $blockers[] = "Has {$invoices} invoice".($invoices === 1 ? '' : 's').' — billing records are kept.';
        }
        $accounts = $this->stats->allAccounts($user->uni_id)->count();
        if ($accounts > 0) {
            $blockers[] = "Has {$accounts} exchange account".($accounts === 1 ? '' : 's')
                .' on record (connected or disconnected) — their trade history is kept.';
        }
        $referred = ReferralTracking::where('referrer_uni_id', $user->uni_id)->count();
        if ($referred > 0) {
            $blockers[] = "Referred {$referred} user".($referred === 1 ? '' : 's').'.';
        }

        return $blockers;
    }

    /**
     * GET /api/admin/users/{uniId}/summary?exchange=
     * Headline figures computed over LIVE accounts — the same filter the
     * user's own dashboard uses, so both show identical numbers.
     */
    public function summary(Request $request, string $uniId): JsonResponse
    {
        $user = UserCredential::find($uniId);
        if (! $user) {
            return $this->userNotFound();
        }

        $exchange = $this->exchangeScope($request);
        if ($exchange instanceof JsonResponse) {
            return $exchange;
        }

        $accounts = $this->stats->displayAccounts($uniId, $exchange);
        $balance = (float) $accounts->sum('balance');
        $unrealized = (float) $accounts->sum('unrealized_pnl');
        $equity = $balance + $unrealized;

        $past = $this->stats->pastPositions($accounts, ['realized_pnl', 'closed_at']);
        $realized = (float) $past->sum('realized_pnl');

        $flow = $this->stats->capitalFlow($uniId, $exchange);
        $netDeposits = $flow['net_flow'];

        // The % beside the dollars: ReturnCalculator's days added — the same
        // figures the user's own dashboard shows (2026-12-01).
        $returns = UserStatsService::periodReturns(UserStatsService::dailyReturns(
            UserStatsService::withFeeBasis($this->stats->pastPositions($accounts, UserStatsService::DAY_TRADE_COLUMNS)),
            $this->stats->transactions($accounts, UserStatsService::FLOW_COLUMNS),
            $accounts,
        ));

        // Same HWM the user dashboard shows: never below current equity, less
        // the open profit an invoice leaves out (InvoiceService).
        // Invoices are already per exchange (the unified table's
        // discriminator), so the same filter narrows them.
        $hwm = max([0.0, ...array_values(Invoice::latestHwmByAccount(DB::table('invoices')
            ->where('user_id', $uniId)
            ->whereIn('exchange', UserStatsService::exchanges($exchange))
            ->get(['exchange', 'account_id', 'month_year', 'hwm_after'])))]);
        $openRate = (float) ($user->unrealized_percentage ?? UserCredential::DEFAULT_UNREALIZED_PERCENTAGE);
        $hwm = max($hwm, $equity - (float) $accounts->sum(
            fn ($a) => InvoiceService::openProfitSetAside((float) ($a->unrealized_pnl ?? 0), $openRate) ?? 0.0,
        ));

        $wins = $past->where('realized_pnl', '>', 0);
        $losses = $past->where('realized_pnl', '<', 0);
        $grossWin = (float) $wins->sum('realized_pnl');
        $grossLoss = abs((float) $losses->sum('realized_pnl'));
        $tradeCount = $past->count();
        // A close still waiting for its result is a trade, not a loss.
        $settled = $past->whereNotNull('realized_pnl')->count();

        $dailyTotals = $past
            ->groupBy(fn ($p) => substr((string) $p->closed_at, 0, 10))
            ->map(fn ($rows) => round((float) $rows->sum('realized_pnl'), 2))
            ->sortKeys();
        $streaks = $this->stats->dayStreaks($dailyTotals);

        $initialDeposit = (float) $accounts->sum('initial_deposit');

        $summary = [
            'exchange' => $exchange,
            'accounts' => $accounts->count(),
            'balance' => round($balance, 2),
            'unrealized_pnl' => round($unrealized, 2),
            'realized_pnl' => round($realized, 2),
            'total_pnl' => round($realized + $unrealized, 2),
            'equity' => round($equity, 2),
            'net_deposits' => round($netDeposits, 2),
            'returns' => $returns,
            'hwm' => round($hwm, 2),
            'metrics' => [
                'total_trades' => $tradeCount,
                'wins' => $wins->count(),
                'losses' => $losses->count(),
                'win_rate' => $settled ? round($wins->count() / $settled * 100, 1) : null,
                'profit_factor' => $grossLoss > 0 ? round($grossWin / $grossLoss, 2) : null,
                'max_win_streak_days' => $streaks['max_win_streak_days'],
                'max_loss_streak_days' => $streaks['max_loss_streak_days'],
            ],
            'capital_flow' => $flow + [
                'initial_deposit' => round($initialDeposit, 2),
                'capital' => round($initialDeposit + $flow['net_flow'], 2),
            ],
            'commissions' => $this->stats->commissions($uniId, $exchange) + $this->billingNow($user, $exchange),
        ];

        // The HWM and the commission totals come off the user's invoices,
        // which a collaborator is not cleared to see.
        if (EnsureStaff::isLimited($request)) {
            $summary = array_diff_key($summary, array_flip(self::LIMITED_HIDDEN_SUMMARY_KEYS));
        }

        return response()->json([
            'success' => true,
            'summary' => $summary,
        ]);
    }

    /**
     * GET /api/admin/users/{uniId}/scoreboard?exchange=&from=&to=
     * The user page's first screen: the closed trades in view by strategy and
     * coin, what is open now and which strategy opened it, and the coins set
     * up but not traded yet (App\Services\Admin\UserScoreboard). STAFF group:
     * a collaborator gets the closed-trade figures and nothing about open
     * positions, which they may not read anywhere else either.
     *
     * `from` / `to` are inclusive UTC close dates; anything unreadable is
     * ignored, like the analytics filters.
     */
    public function scoreboard(Request $request, string $uniId, UserScoreboard $scoreboard): JsonResponse
    {
        if (! UserCredential::whereKey($uniId)->exists()) {
            return $this->userNotFound();
        }

        $exchange = $this->exchangeScope($request);
        if ($exchange instanceof JsonResponse) {
            return $exchange;
        }

        $date = fn (mixed $raw): ?string => is_string($raw) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($raw)) === 1
            ? trim($raw)
            : null;

        return response()->json([
            'success' => true,
            'scoreboard' => $scoreboard->build(
                $uniId,
                $exchange,
                $date($request->query('from')),
                $date($request->query('to')),
                EnsureStaff::isLimited($request),
            ),
        ]);
    }

    /**
     * GET /api/admin/users/{uniId}/daily-pnl?exchange=
     * Days map — identical shape to GET /admin/daily-pnl so the frontend
     * reuses its DailyPnlMap type.
     */
    public function dailyPnl(Request $request, string $uniId): JsonResponse
    {
        $user = UserCredential::find($uniId);
        if (! $user) {
            return $this->userNotFound();
        }

        $exchange = $this->exchangeScope($request);
        if ($exchange instanceof JsonResponse) {
            return $exchange;
        }

        return response()->json([
            'success' => true,
            'exchange' => $exchange,
            'days' => $this->stats->dailyPnlDays($uniId, $exchange),
        ]);
    }

    /**
     * GET /api/admin/users/{uniId}/positions?exchange=
     * Open positions + closed trades — same row shapes as the admin-wide
     * AdminController::positions, scoped to one user. Every row this user
     * owns on the exchange(s) asked for, read from each exchange's own tables
     * and joined to that exchange's accounts (disconnected ones included —
     * this is the admin's view of everything the user ever traded).
     */
    public function positions(Request $request, string $uniId): JsonResponse
    {
        $user = UserCredential::find($uniId);
        if (! $user) {
            return $this->userNotFound();
        }

        $exchange = $this->exchangeScope($request);
        if ($exchange instanceof JsonResponse) {
            return $exchange;
        }

        $positions = collect();
        $trades = collect();

        // What each closed trade added to its day's % (ReturnCalculator: P&L
        // over the balance it was sized on, scaled by its account's share of
        // the money when several are in view), over every account this user
        // ever had in scope — so the trades listed add up to their return.
        $accounts = $this->stats->allAccounts($uniId)
            ->filter(fn ($a) => in_array($a->exchange, UserStatsService::exchanges($exchange), true))
            ->values();
        $own = UserStatsService::withFeeBasis($this->stats->pastPositions(
            $accounts, ['id', 'api_key', 'realized_pnl', 'exchange_fee', 'entry_balance', 'closed_at', 'position_amt', 'exit_price'],
        ));
        UserStatsService::dailyReturns($own, $this->stats->transactions($accounts, UserStatsService::FLOW_COLUMNS), $accounts);
        $tradePct = [];
        foreach ($own as $t) {
            $tradePct[$t->exchange.':'.$t->id] = [$t->day_share ?? null, $t->day_share_gross ?? null];
        }

        foreach (UserStatsService::exchanges($exchange) as $ex) {
            $schema = ExchangeSchema::for($ex);
            $broker = $schema->brokerLabel;

            $open = DB::table("{$schema->positions} as p")
                ->leftJoin("{$schema->accountsTable} as a", 'p.api_key', '=', 'a.api_key')
                ->where('p.uni_id', $uniId)
                ->get([
                    'p.id', 'p.api_key', 'a.id as account_id', 'a.name as account_name',
                    'a.balance as account_balance', 'p.symbol', 'p.position_side',
                    'p.position_amt', 'p.entry_price', 'p.mark_price', 'p.unrealized_profit',
                ])
                ->each(fn ($p) => $p->exchange = $ex);
            // Which strategy opened each one (its entry tag): until 2026-12-28
            // an open position named no strategy, so a coin with no closed
            // trade yet showed under none.
            $openedBy = UserStatsService::openStrategyTags($open);

            $past = DB::table("{$schema->pastPositions} as t")
                ->leftJoin("{$schema->accountsTable} as a", 't.api_key', '=', 'a.api_key')
                ->where('t.uni_id', $uniId)
                ->get([
                    't.id', 'a.id as account_id', 'a.name as account_name',
                    'a.balance as account_balance', 't.symbol', 't.entry_price', 't.exit_price',
                    't.realized_pnl', 't.exchange_fee', 't.fee_source', 't.position_side', 't.side', 't.strategy',
                    't.closed_at', 't.position_amt', 't.close_source',
                    't.streak_kind', 't.streak_run', 't.streak_step', 't.streak_size', 't.streak_base_size',
                ]);

            $positions = $positions->concat($open->map(fn ($p) => [
                'id' => $p->id,
                'exchange' => $ex,
                'account_id' => $p->account_id,
                'account_name' => $p->account_name,
                'account_balance' => round((float) ($p->account_balance ?? 0), 2),
                'symbol' => $p->symbol,
                'position_side' => $p->position_side,
                'position_amt' => (float) $p->position_amt,
                'price' => round((float) ($p->mark_price ?? $p->entry_price ?? 0), 8),
                'entry_price' => $p->entry_price === null ? null : round((float) $p->entry_price, 8),
                'unrealized_pnl' => round((float) ($p->unrealized_profit ?? 0), 2),
                'strategy' => $openedBy[UserStatsService::openSlot($p)] ?? null,
                'broker' => $broker,
            ]));

            $trades = $trades->concat($past->map(fn ($t) => [
                'id' => $t->id,
                'exchange' => $ex,
                'account_id' => $t->account_id,
                'account_name' => $t->account_name,
                'account_balance' => round((float) ($t->account_balance ?? 0), 2),
                'symbol' => $t->symbol,
                'price' => round((float) ($t->exit_price ?? 0), 8),
                'entry_price' => $t->entry_price === null ? null : round((float) $t->entry_price, 8),
                // Net of the commission, like everywhere else; the fee rides
                // along so an admin looking at a trade sees the same breakdown
                // the customer does rather than a number they cannot reconcile.
                'realized_pnl' => round((float) ($t->realized_pnl ?? 0), 2),
                // The exchange has not reported it yet: the 0 above is "unknown".
                'result_pending' => $t->realized_pnl === null,
                'exchange_fee' => $t->exchange_fee === null ? null : round((float) $t->exchange_fee, 2),
                'fee_source' => $t->fee_source,
                // LONG / SHORT; `side` is the closing order (BUY closes a short).
                'position_side' => $t->position_side,
                'side' => $t->side,
                'strategy' => $t->strategy,
                'closed_at' => $t->closed_at,
                'position_amt' => (float) $t->position_amt,
                // bot | outside | null (not judged) — App\Services\Positions\CloseSource.
                'close_source' => $t->close_source,
                // What this trade added to its day's %, after / before fees
                // (null = no balance on record).
                'pct' => isset($tradePct["{$ex}:{$t->id}"][0]) ? round($tradePct["{$ex}:{$t->id}"][0], 2) : null,
                'pct_gross' => isset($tradePct["{$ex}:{$t->id}"][1]) ? round($tradePct["{$ex}:{$t->id}"][1], 2) : null,
                // Streak sizing at entry, every figure (null = normal size).
                'streak' => EntryStreak::forStaff($t),
                'broker' => $broker,
            ]));
        }

        return response()->json([
            'success' => true,
            'exchange' => $exchange,
            // Same order the single-table version had: open by account then
            // symbol, closed newest first — now across every table read.
            'positions' => $positions
                ->sortBy(fn (array $p) => [(string) $p['account_name'], $p['symbol']])
                ->values(),
            'trades' => $trades
                ->sortByDesc(fn (array $t) => (string) $t['closed_at'])
                ->values(),
        ]);
    }

    /**
     * GET /api/admin/users/{uniId}/invoices?exchange=
     * One user's invoices, newest first — same mapping as the user-facing
     * invoice list.
     */
    public function invoices(Request $request, string $uniId): JsonResponse
    {
        $user = UserCredential::find($uniId);
        if (! $user) {
            return $this->userNotFound();
        }

        $exchange = $this->exchangeScope($request);
        if ($exchange instanceof JsonResponse) {
            return $exchange;
        }

        $invoices = Invoice::with('account')
            ->forUser($uniId)
            ->whereIn('exchange', UserStatsService::exchanges($exchange))
            ->orderByDesc('month_year')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'success' => true,
            'invoices' => $this->invoices->mapList($invoices),
        ]);
    }

    /**
     * POST /api/admin/users
     * Create an account from the admin side (the "Create user" modal on
     * /admin/users) — the manual counterpart of a self-service sign-up.
     *
     * Differences from AuthController::register, all deliberate:
     *  - status defaults to `active`, not `pending`: an admin typing the
     *    account in IS the approval, so it would be absurd to queue it for
     *    their own review. `pending` is still selectable for the rare case
     *    where they want the normal queue.
     *  - no token is issued and no referral code is bound — nobody is signing
     *    in here, and a referral is a claim the referred user makes at sign-up.
     *  - the fee percentages are settable up front, so a negotiated rate does
     *    not need a second edit round-trip.
     * The account is NOT sandbox: `is_sandbox` stays false, so it is a real
     * user everywhere (engine fan-out, invoicing) — unlike SandboxController.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:user_credentials,email'],
            'password' => ['required', 'string', 'min:8'],
            'type' => ['sometimes', Rule::in(self::ROLES)],
            'status' => ['sometimes', Rule::in(['pending', 'active', 'suspended'])],
            'realized_percentage' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'unrealized_percentage' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'affiliate_percentage' => ['sometimes', 'numeric', 'min:0', 'max:100'],
        ]);

        // Same single-master rule update() enforces — "the master" is resolved
        // with ->first() everywhere it is read, so a second one would make
        // which account is the house account silently arbitrary.
        if (($validated['type'] ?? 'user') === 'master') {
            $existing = UserCredential::where('type', 'master')->first();
            if ($existing) {
                return $this->statusRejected(
                    "{$existing->email} is already the master account. Change that account's role first — there can only be one."
                );
            }
        }

        $user = UserCredential::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
            'type' => $validated['type'] ?? 'user',
            'status' => $validated['status'] ?? 'active',
            // Created by hand — there is no address to verify against.
            'email_verified' => true,
        ]);

        // Percentage columns are not fillable — forceFill, as update() does.
        $percentages = array_intersect_key($validated, array_flip([
            'realized_percentage', 'unrealized_percentage', 'affiliate_percentage',
        ]));
        if ($percentages) {
            $user->forceFill($percentages)->save();
            // Read the columns back so the response carries the stored decimals
            // (15 in, "15.00" out) — the same numbers a later GET would return.
            $user->refresh();
        }

        $this->audit->record($request->user()->uni_id, $user->uni_id, 'user.created',
            'Created the account for '.($user->name ?: $user->email), ['type' => $user->type]);

        return response()->json([
            'success' => true,
            'message' => 'User created.',
            'user' => $this->userPayload($user) + ['accounts' => []],
        ], 201);
    }

    /**
     * PUT /api/admin/users/{uniId}
     * Edit fee percentages and/or status (suspend / reactivate). Status
     * guards: master is immutable, pending belongs to the approval queue,
     * and an admin can never change their own status.
     *
     * A role change INTO or OUT OF `tester` moves the user's accounts to the
     * other signal feed (EngineController::accounts derives the feed from the
     * role), so it is refused with 409 OPEN_POSITIONS while they hold an open
     * position: the exit for it would arrive on the feed they just left.
     */
    public function update(Request $request, string $uniId, EngineCache $engine): JsonResponse
    {
        $user = UserCredential::find($uniId);
        if (! $user) {
            return $this->userNotFound();
        }

        $validated = $request->validate([
            'realized_percentage' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'unrealized_percentage' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'affiliate_percentage' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'status' => ['sometimes', Rule::in(['active', 'suspended'])],
            'type' => ['sometimes', Rule::in(self::ROLES)],
        ]);

        if (isset($validated['type']) && $validated['type'] !== $user->type) {
            // Changing your own role is allowed — dropping yourself out of the
            // admin roles is not (to `user`, or to the read-only
            // `collaborator`), because it revokes the very access you would
            // need to undo it, and with one admin left it locks the portal for
            // everyone.
            if ($request->user()->uni_id === $user->uni_id
                && ! in_array($validated['type'], EnsureAdmin::ROLES, true)) {
                return $this->statusRejected(
                    'You cannot demote yourself out of the admin roles — you would lose admin access. Ask another admin to do it.'
                );
            }

            // "The master" is a single row everywhere it is read
            // (AdminController, PublicStatsController, InvoiceService), resolved
            // with ->first(). Two masters would make which one silently
            // arbitrary, so the transfer is explicit: demote, then promote.
            if ($validated['type'] === 'master') {
                $existing = UserCredential::where('type', 'master')
                    ->where('uni_id', '!=', $user->uni_id)
                    ->first();

                if ($existing) {
                    return $this->statusRejected(
                        "{$existing->email} is already the master account. Change that account's role first — there can only be one."
                    );
                }
            }

            // A role change that moves the user's accounts to another signal
            // feed (main ↔ test ↔ submaster, WebhookPaths::feedForRole). A position the old feed opened
            // would then wait for an exit the new feed never sends, so the
            // switch waits until they are flat. Between two roles on the same
            // feed nothing moves, and nothing here blocks it.
            if (WebhookPaths::feedForRole($validated['type']) !== WebhookPaths::feedForRole($user->type)
                && ($venues = $this->openPositionVenues($user)) !== []) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'OPEN_POSITIONS',
                    'message' => ($user->name ?: $user->email).' still holds open positions — close them first. '
                        .'A position opened by one signal feed would never receive its exit from the other.',
                    'exchanges' => $venues,
                ], 409);
            }
        }

        // Status guards apply only to an actual change (echoing the current
        // status back is a harmless no-op).
        if (isset($validated['status']) && $validated['status'] !== $user->status) {
            if ($user->type === 'master') {
                return $this->statusRejected("The master account's status cannot be changed.");
            }
            if ($user->status === 'pending') {
                return $this->statusRejected('Pending registrations are resolved from the approval queue (accept / reject).');
            }
            if ($request->user()->uni_id === $user->uni_id) {
                return $this->statusRejected('You cannot change your own status.');
            }
        }

        $statusChanged = isset($validated['status']) && $validated['status'] !== $user->status;
        $typeChanged = isset($validated['type']) && $validated['type'] !== $user->type;
        $before = $user->only(['status', 'type', 'realized_percentage', 'unrealized_percentage', 'affiliate_percentage']);

        // Percentage columns are not fillable — forceFill is deliberate.
        $user->forceFill($validated)->save();

        $this->recordUpdate($request->user()->uni_id, $user, $before, $validated);

        // The engine caches its account list for 90 s, and two of the fields
        // it trades on are derived from the role: `feed` (tester ↔ test) and
        // `is_master`. Invalidate now rather than let a new tester's account
        // take a minute of main-feed signals. Best-effort, like every ping.
        if ($typeChanged) {
            $engine->refreshAccounts();
        }

        // A suspension ends the user's sessions NOW. Until 2026-10-07 only the
        // next login looked at `status`, so a suspended user kept every open
        // browser signed in — dashboard, exchange keys, payouts — for as long
        // as the token lived, which was for ever. EnsureAccountActive refuses
        // a surviving token too; this makes sure there is none to refuse.
        if ($statusChanged && $validated['status'] === 'suspended') {
            $user->tokens()->delete();
        }

        // Suspend / reactivate moves the Discord roles, and so does a role
        // change (a tester holds no Trader role); a fee edit does not deserve
        // a Discord round trip.
        if ($statusChanged || $typeChanged) {
            $this->discordRoles->syncUser($user);
        }

        return response()->json([
            'success' => true,
            'message' => 'User updated.',
            'user' => $this->userPayload($user),
        ]);
    }

    /**
     * The admin audit (2026-11-11): one row per KIND of change, so the
     * Timeline reads "Suspended" and "Fees changed: realized 20% → 15%" as
     * two lines rather than one blob.
     */
    private function recordUpdate(string $actor, UserCredential $user, array $before, array $validated): void
    {
        $who = $user->name ?: $user->email;
        if (isset($validated['status']) && $validated['status'] !== $before['status']) {
            $this->audit->record($actor, $user->uni_id, 'user.status',
                ($validated['status'] === 'suspended' ? 'Suspended ' : 'Reactivated ').$who,
                ['from' => $before['status'], 'to' => $validated['status']]);
        }
        if (isset($validated['type']) && $validated['type'] !== $before['type']) {
            $this->audit->record($actor, $user->uni_id, 'user.role',
                "Changed {$who}'s role from {$before['type']} to {$validated['type']}",
                ['from' => $before['type'], 'to' => $validated['type']]);
        }
        $fees = AdminAudit::changes(
            array_map(fn ($v) => $v === null ? null : (float) $v, array_intersect_key($before, array_flip(self::FEE_KEYS))),
            array_map(fn ($v) => (float) $v, array_intersect_key($validated, array_flip(self::FEE_KEYS))),
        );
        if ($fees) {
            $parts = array_map(
                fn ($k, $c) => str_replace('_percentage', '', $k).' '.(float) $c['from'].'% → '.(float) $c['to'].'%',
                array_keys($fees), $fees,
            );
            $this->audit->record($actor, $user->uni_id, 'user.fees', "Changed {$who}'s fees: ".implode(', ', $parts), $fees);
        }
    }

    private const FEE_KEYS = ['realized_percentage', 'unrealized_percentage', 'affiliate_percentage'];

    /**
     * Venues on which the user holds an open position (a non-zero
     * `position_amt` row) on a CONNECTED account — what blocks a move between
     * signal feeds.
     *
     * Rows of a disconnected account do not count: such an account receives
     * no signal from either feed, its rows are never re-synced once the key is
     * gone (disconnect keeps them; only a purge deletes them), and counting
     * them would block the role change for ever with nothing the admin could
     * close.
     *
     * @return list<string>
     */
    private function openPositionVenues(UserCredential $user): array
    {
        $venues = [];
        foreach (ExchangeSchema::supported() as $exchange) {
            $schema = ExchangeSchema::for($exchange);
            $open = DB::table("{$schema->positions} as p")
                ->join("{$schema->accountsTable} as a", 'a.api_key', '=', 'p.api_key')
                ->whereNull('a.deleted_at')
                ->where('p.uni_id', $user->uni_id)
                ->where('p.position_amt', '!=', 0)
                ->exists();
            if ($open) {
                $venues[] = $exchange;
            }
        }

        return $venues;
    }

    /**
     * Typed at sign-up / in Settings (unverified), and the Discord confirmed
     * through "Sign in with Discord", which wins on screen. One read.
     */
    private function contactsFor(UserCredential $user): array
    {
        $row = DB::table('user_contact_handles')->where('uni_id', $user->uni_id)->first(['telegram', 'discord', 'whatsapp']);

        return [
            'telegram' => $row?->telegram,
            'discord' => $user->discord_username ?: $row?->discord,
            'discord_linked' => (bool) $user->discord_username,
            'whatsapp' => $row?->whatsapp,
        ];
    }

    /** The profile block shared by show() and update() (accounts excluded). */
    private function userPayload(UserCredential $user): array
    {
        return $user->toAuthPayload() + [
            'realized_percentage' => (float) $user->realized_percentage,
            'unrealized_percentage' => (float) $user->unrealized_percentage,
            'affiliate_percentage' => $user->affiliate_percentage !== null
                ? (float) $user->affiliate_percentage
                : null,
            'last_activity' => $user->last_activity?->toISOString(),
            'referrals_count' => ReferralTracking::where('referrer_uni_id', $user->uni_id)->count(),
            'contacts' => $this->contactsFor($user),
        ];
    }

    /**
     * The fee building up THIS month and the last invoice (2026-11-11). The
     * old "Commission this month" summed invoices FOR the running month,
     * which do not exist until it ends — so every profile read $0.00.
     *
     * The estimate is InvoiceService::computeForAccount over the month so
     * far, the same math the 1st-of-the-month run bills with (the Money tab's
     * forecast reads it too), so it can never drift from the real invoice.
     * Only what the monthly run would bill: a customer (`type = user`), a
     * live real-money account on an invoiced venue. Best-effort: a failed
     * read is null ("not available"), never a 500 on the profile.
     *
     * @return array{month_estimate: ?float, month_estimate_note: string, last_invoice: ?array}
     */
    private function billingNow(UserCredential $user, string $exchange): array
    {
        $last = Invoice::query()->forUser($user->uni_id)
            ->when($exchange !== 'all', fn ($q) => $q->where('exchange', $exchange))
            ->where(fn ($q) => $q->whereNull('api_key')->orWhere('api_key', 'not like', 'SBXINV-%'))
            ->orderByDesc('month_year')->orderByDesc('id')
            ->first();
        $lastInvoice = $last ? [
            'id' => (int) $last->id,
            'month_year' => $last->month_year,
            'total_fee' => $last->feeCents() / 100,
            'status' => $last->status === 'paid' ? 'paid' : ($last->due_date?->isPast() ? 'overdue' : 'pending'),
            'paid_at' => $last->paid_at?->toIso8601String(),
            'kind' => \App\Services\Admin\CustomerStatus::kind($last->payment_provider),
        ] : null;

        // One estimate, shared with the trader's own dashboard card
        // (App\Services\Billing\MonthFeeEstimate) so the two cannot disagree.
        $estimate = app(\App\Services\Billing\MonthFeeEstimate::class)->forUser($user, $exchange);

        return [
            'month_estimate' => $estimate['total'],
            'month_estimate_note' => $estimate['note'],
            'last_invoice' => $lastInvoice,
        ];
    }

    /** Who brought this customer in, through a referral link (null = nobody). */
    private function referredBy(string $uniId): ?array
    {
        $referrer = ReferralTracking::where('referred_user_uni_id', $uniId)->value('referrer_uni_id');
        if (! $referrer) {
            return null;
        }

        return [
            'uni_id' => $referrer,
            'name' => DB::table('user_credentials')->where('uni_id', $referrer)->value('name') ?: $referrer,
        ];
    }

    /** First/last 4 chars of an API key, middle hidden. */
    private function maskKey(?string $key): ?string
    {
        if (! $key) {
            return null;
        }

        return strlen($key) > 8
            ? substr($key, 0, 4).' •••• '.substr($key, -4)
            : '••••';
    }

    private function userNotFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'User not found.',
        ], 404);
    }

    private function statusRejected(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
        ], 422);
    }
}
