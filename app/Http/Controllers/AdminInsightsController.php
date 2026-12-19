<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsureStaff;
use App\Services\Admin\AdminInsights;
use App\Services\Admin\MasterComparison;
use App\Services\Admin\MonthlyEarnings;
use App\Services\Exchanges\ExchangeSchema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * GET /api/admin/insights/* — the admin dashboard's tabs (admin middleware).
 *
 * Each answer is cached for a minute: the dashboard is opened often and
 * every tab walks every exchange's tables, while nothing on it needs to be
 * fresher than the pollers that feed it. POST /admin/cache/clear drops them
 * (its optimize:clear empties the application cache).
 */
class AdminInsightsController extends Controller
{
    public const CACHE_PREFIX = 'admin-insights:';

    private const TTL = 60;

    public function __construct(private AdminInsights $insights) {}

    /**
     * Keys of the Overview a read-only collaborator never receives: invoice
     * and payment figures (billing), the blocked-key list (account / key
     * details) and the accounts paused for an overdue invoice.
     */
    public const LIMITED_HIDDEN_OVERVIEW_KEYS = [
        'attention' => [
            'blocked_keys', 'blocked_keys_count', 'overdue_invoices', 'unpaid_invoices',
            'unmatched_transfers', 'disputed_payments', 'held_claims', 'paused_for_payment', 'recent_payments',
            'risk_alerts',
        ],
        'headline' => ['collected_this_month'],
    ];

    public function overview(Request $request): JsonResponse
    {
        $response = $this->answer('overview', fn () => $this->insights->overview());

        // One cache entry for everyone; the redaction is applied per request.
        if (! EnsureStaff::isLimited($request)) {
            return $response;
        }

        $data = $response->getData(true);
        foreach (self::LIMITED_HIDDEN_OVERVIEW_KEYS as $section => $keys) {
            if (isset($data[$section]) && is_array($data[$section])) {
                $data[$section] = array_diff_key($data[$section], array_flip($keys));
            }
        }

        return response()->json($data);
    }

    public function customers(): JsonResponse
    {
        return $this->answer('customers', fn () => $this->insights->customers());
    }

    public function money(): JsonResponse
    {
        return $this->answer('money', fn () => $this->insights->money());
    }

    public function system(): JsonResponse
    {
        return $this->answer('system', fn () => $this->insights->system());
    }

    /** ?scope=all|customers|master — the Overview's Platform view. */
    public function platform(Request $request): JsonResponse
    {
        $scope = $this->scope($request);
        if ($scope === null) {
            return response()->json(['success' => false, 'error' => 'SCOPE_NOT_SUPPORTED'], 400);
        }

        return $this->answer('platform:'.$scope, fn () => $this->insights->platform($scope));
    }

    /** ?scope= — the pooled P&L calendar, `days` shaped like /admin/daily-pnl. */
    public function platformDailyPnl(Request $request): JsonResponse
    {
        $scope = $this->scope($request);
        if ($scope === null) {
            return response()->json(['success' => false, 'error' => 'SCOPE_NOT_SUPPORTED'], 400);
        }

        return $this->answer(
            'platform-days:'.$scope,
            fn () => ['days' => $this->insights->platformDailyPnl($scope)],
        );
    }

    /** ?exchange=&from=YYYY-MM-DD&to=YYYY-MM-DD */
    public function strategies(Request $request): JsonResponse
    {
        $exchange = $request->query('exchange');
        if ($exchange !== null && $exchange !== '' && $exchange !== 'all' && ! ExchangeSchema::isSupported($exchange)) {
            return response()->json(['success' => false, 'error' => 'EXCHANGE_NOT_SUPPORTED'], 400);
        }
        $exchange = in_array($exchange, [null, '', 'all'], true) ? null : $exchange;
        $from = $this->date($request->query('from'));
        $to = $this->date($request->query('to'));

        return $this->answer(
            'strategies:'.($exchange ?? 'all').':'.($from ?? '').':'.($to ?? ''),
            fn () => $this->insights->strategyInsights($exchange, $from, $to),
        );
    }

    /**
     * ?exchange=&from=YYYY-MM-DD&to=YYYY-MM-DD — Customers vs master: every
     * customer's return beside the master's over the same UTC days, ranked.
     * Defaults to this month so far.
     */
    public function vsMaster(Request $request, MasterComparison $comparison): JsonResponse
    {
        $window = $this->vsWindow($request);
        if ($window instanceof JsonResponse) {
            return $window;
        }
        [$exchange, $from, $to] = $window;

        return $this->answer(
            'vs-master:'.($exchange ?? 'all').':'.$from.':'.$to,
            fn () => $comparison->compare($exchange, $from, $to),
        );
    }

    /**
     * GET /admin/insights/monthly-earnings?exchange= — every owner's P&L and %
     * per calendar month since their first trade (MonthlyEarnings). Full
     * admins only: names, dollars and balances, like Customers vs master.
     */
    public function monthlyEarnings(Request $request, MonthlyEarnings $earnings): JsonResponse
    {
        $exchange = $request->query('exchange');
        if ($exchange !== null && $exchange !== '' && $exchange !== 'all' && ! ExchangeSchema::isSupported($exchange)) {
            return response()->json(['success' => false, 'error' => 'EXCHANGE_NOT_SUPPORTED'], 400);
        }
        $exchange = in_array($exchange, [null, '', 'all'], true) ? null : $exchange;

        return $this->answer(
            'monthly-earnings:'.($exchange ?? 'all'),
            fn () => $earnings->table($exchange),
        );
    }

    /** Same query — one customer's day-by-day % beside the master's (the head-to-head chart). */
    public function vsMasterCustomer(Request $request, MasterComparison $comparison, string $uniId): JsonResponse
    {
        $window = $this->vsWindow($request);
        if ($window instanceof JsonResponse) {
            return $window;
        }
        [$exchange, $from, $to] = $window;
        $data = $comparison->headToHead($uniId, $exchange, $from, $to);
        if ($data === null) {
            return response()->json(['success' => false, 'error' => 'NOT_A_CUSTOMER'], 404);
        }

        return response()->json(['success' => true] + $data);
    }

    /** @return array{0: ?string, 1: string, 2: string}|JsonResponse exchange, from, to — this month by default */
    private function vsWindow(Request $request): array|JsonResponse
    {
        $exchange = $request->query('exchange');
        if ($exchange !== null && $exchange !== '' && $exchange !== 'all' && ! ExchangeSchema::isSupported($exchange)) {
            return response()->json(['success' => false, 'error' => 'EXCHANGE_NOT_SUPPORTED'], 400);
        }
        $exchange = in_array($exchange, [null, '', 'all'], true) ? null : $exchange;
        $from = $this->date($request->query('from')) ?? now('UTC')->startOfMonth()->toDateString();
        $to = $this->date($request->query('to')) ?? now('UTC')->toDateString();
        if ($from > $to) {
            return response()->json(['success' => false, 'error' => 'RANGE_INVALID'], 422);
        }

        return [$exchange, $from, $to];
    }

    /**
     * The payload is cached as PLAIN ARRAYS, never as the Collections and
     * Carbons AdminInsights builds. `cache.serializable_classes` is false, so
     * an object read back from the cache is a `__PHP_Incomplete_Class` — which
     * JSON-encodes as an object, not a list. Only the request that computed
     * the entry was right; every hit for the next minute sent
     * `blocked_keys: {…}` and the Overview tab crashed on `.slice`
     * (2026-09-28). Round-tripping through JSON here yields exactly what the
     * response would have carried.
     */
    private function answer(string $name, callable $compute): JsonResponse
    {
        return response()->json(
            ['success' => true] + Cache::remember(
                self::CACHE_PREFIX.$name,
                self::TTL,
                fn () => json_decode(json_encode($compute()), true),
            )
        );
    }

    /** Missing means all; anything unknown is null (answered 400). */
    private function scope(Request $request): ?string
    {
        $raw = $request->query('scope');
        if ($raw === null || $raw === '') {
            return 'all';
        }

        return is_string($raw) && in_array($raw, AdminInsights::PLATFORM_SCOPES, true) ? $raw : null;
    }

    private function date(mixed $raw): ?string
    {
        return is_string($raw) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) ? $raw : null;
    }
}
