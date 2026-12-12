<?php

namespace App\Services\Admin;

use App\Models\Asset;
use App\Models\AssetChange;
use App\Models\TradeLog;
use App\Models\UserCredential;
use App\Services\Exchanges\ExchangeSchema;
use App\Services\Positions\TradeSide;
use App\Services\UserStatsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Admin → Strategies → Sizing (2026-12-11, Dima: "work out the % with past
 * sizes"): one coin's size history beside what each size earned.
 *
 * Three things, all read, nothing written:
 *  - **The size changes an admin made** (base size and max position size).
 *    From the change history where it exists; before it began (the first
 *    `asset_changes` row) from the Signal Log, which has recorded the base
 *    size of every entry since 29 Jul — a change there is dated by the first
 *    entry at the new size, and says so (`source: signal_log`).
 *  - **Every closed trade on the coin** with its % (the one return %:
 *    `ReturnCalculator`'s `day_share`, so the trades add up to the same
 *    figure every other screen shows) and the size it was OPENED at: its own
 *    entries in the Signal Log (same owner, coin and side, after its previous
 *    close). The streak step's size counts as the size used.
 *  - **The periods between changes**, for the per-size table.
 *
 * Scope: the master alone (the strategy's true result) or everyone real
 * (master, customers, sub-master) — each account weighted by its money, as
 * every pooled % is. Stats per period and per date range are added up in the
 * browser from the trades' shares, so a strategy filter or a date range never
 * needs another request.
 */
final class StrategySizing
{
    public const SCOPES = ['master', 'all'];

    private const TRADE_COLUMNS = [...UserStatsService::DAY_TRADE_COLUMNS, 'is_sandbox', 'increments_closed'];

    /** Events whose sizing is LIVE from that moment (`waiting` is not). */
    private const LIVE_EVENTS = [AssetChange::CREATED, AssetChange::UPDATED, AssetChange::APPLIED];

    public function __construct(
        private AdminInsights $insights,
        private UserStatsService $stats,
    ) {}

    /** BTCUSDT, BTC_USDT and btc-usdt are one coin. */
    public static function coinKey(?string $symbol): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $symbol)) ?? '';
    }

    /**
     * The coins the tab can open: every asset row plus any coin with closed
     * trades whose asset row is gone, with its real-money closes counted the
     * way the coin's own view counts them, for both scopes (`master_trades`,
     * `trades` = everyone) — so the picker's number is the number the page
     * then shows. The sub-master's TradingView closes before QuantLab are left
     * out here too.
     *
     * @return list<array<string, mixed>>
     */
    public function coins(): array
    {
        $out = [];
        $since = Carbon::parse(AdminInsights::SUBMASTER_STRATEGIES_SINCE, 'UTC')->toDateTimeString();
        $submasterKeys = $this->insights->submasterAccounts()->pluck('api_key')->flip();
        foreach (ExchangeSchema::supported() as $exchange) {
            $schema = ExchangeSchema::for($exchange);
            $masterKeys = $this->accounts('master', $exchange)->pluck('api_key')->flip();
            $keys = $this->accounts('all', $exchange)->pluck('api_key')->all();
            $counts = [];
            if ($keys) {
                DB::table($schema->pastPositions)
                    ->whereIn('api_key', $keys)
                    ->where('is_sandbox', 0)
                    ->groupBy('symbol', 'api_key')
                    ->selectRaw(
                        'symbol, api_key, COUNT(*) as n, MAX(closed_at) as last_at, '
                        .'SUM(CASE WHEN closed_at >= ? THEN 1 ELSE 0 END) as recent, '
                        .'MAX(CASE WHEN closed_at >= ? THEN closed_at END) as recent_last_at',
                        [$since, $since],
                    )
                    ->get()
                    ->each(function ($r) use (&$counts, $masterKeys, $submasterKeys) {
                        $sub = isset($submasterKeys[$r->api_key]);
                        $n = (int) ($sub ? $r->recent : $r->n);
                        if ($n === 0) {
                            return;
                        }
                        $last = $sub ? $r->recent_last_at : $r->last_at;
                        $k = self::coinKey($r->symbol);
                        $c = $counts[$k] ?? ['symbol' => $r->symbol, 'n' => 0, 'last' => null, 'master_n' => 0, 'master_last' => null];
                        $c['n'] += $n;
                        $c['last'] = self::later($c['last'], $last);
                        if (isset($masterKeys[$r->api_key])) {
                            $c['master_n'] += $n;
                            $c['master_last'] = self::later($c['master_last'], $last);
                        }
                        $counts[$k] = $c;
                    });
            }

            $row = fn (string $ticker, ?Asset $asset, ?array $c) => [
                'exchange' => $exchange,
                'ticker' => $ticker,
                'base_size' => $asset ? (float) $asset->base_size : null,
                'max_size' => $asset ? (float) $asset->max_increments : null,
                'enabled' => $asset ? (bool) $asset->enabled : null,
                'asset_image' => $asset?->asset_image,
                // Signal feeds that may open trades on it; null = every feed.
                'feeds' => $asset ? Asset::normalizeFeeds($asset->feeds) : null,
                'trades' => $c['n'] ?? 0,
                'master_trades' => $c['master_n'] ?? 0,
                'last_closed_at' => self::stamp($c['last'] ?? null),
                'master_last_closed_at' => self::stamp($c['master_last'] ?? null),
            ];

            $seen = [];
            foreach (Asset::where('broker', $schema->brokerLabel)->orderBy('ticker')->get() as $asset) {
                $k = self::coinKey($asset->ticker);
                $seen[$k] = true;
                $out[] = $row($asset->ticker, $asset, $counts[$k] ?? null);
            }
            foreach ($counts as $k => $c) {
                if (! isset($seen[$k])) {
                    $out[] = $row($c['symbol'], null, $c);
                }
            }
        }

        return $out;
    }

    private static function later(?string $a, ?string $b): ?string
    {
        if ($a === null || $b === null) {
            return $a ?? $b;
        }

        return strcmp((string) $a, (string) $b) >= 0 ? $a : $b;
    }

    private static function stamp(?string $at): ?string
    {
        return $at ? Carbon::parse($at, 'UTC')->toDateTimeString() : null;
    }

    /** One coin on one exchange. */
    public function forCoin(string $exchange, string $ticker, string $scope): array
    {
        $key = self::coinKey($ticker);
        $schema = ExchangeSchema::for($exchange);
        $asset = Asset::where('broker', $schema->brokerLabel)->get()
            ->first(fn ($a) => self::coinKey($a->ticker) === $key);

        $accounts = $this->accounts($scope, $exchange);
        $trades = collect();
        if ($accounts->isNotEmpty()) {
            $all = UserStatsService::withFeeBasis(
                $this->stats->pastPositions($accounts, self::TRADE_COLUMNS)
                    ->filter(fn ($t) => (int) $t->is_sandbox === 0)
                    ->values()
            );
            // Stamps every trade with its `day_share`: the walk needs every
            // trade and transfer, so the coin is picked out only afterwards.
            UserStatsService::dailyReturns(
                $all,
                $this->stats->transactions($accounts, UserStatsService::FLOW_COLUMNS),
                $accounts,
            );
            $submasters = $this->insights->submasterAccounts()->pluck('uni_id')->flip();
            $since = Carbon::parse(AdminInsights::SUBMASTER_STRATEGIES_SINCE, 'UTC')->toDateTimeString();
            $trades = $all
                ->filter(fn ($t) => self::coinKey($t->symbol) === $key)
                // The sub-master's TradingView closes before QuantLab are left
                // off the Strategies page (owner, 2026-12-07) — here too.
                ->reject(fn ($t) => isset($submasters[$t->uni_id]) && (string) $t->closed_at < $since)
                ->sortBy('closed_at')
                ->values();
        }

        $log = $this->signalLog($exchange, $key);
        $changes = $this->changes($schema->brokerLabel, $key, $log['points']);
        $current = $asset ? ['base' => (float) $asset->base_size, 'max' => (float) $asset->max_increments] : null;
        $periods = $this->periods($changes, $log['points'], $trades, $current);

        return [
            'exchange' => $exchange,
            'ticker' => $asset->ticker ?? ($trades->first()->symbol ?? $ticker),
            'scope' => $scope,
            'asset' => $asset ? [
                'id' => $asset->id,
                'base_size' => (float) $asset->base_size,
                'max_size' => (float) $asset->max_increments,
                'enabled' => (bool) $asset->enabled,
                'pending' => is_array($asset->pending_sizing) && isset($asset->pending_sizing['base_size'])
                    ? [
                        'base_size' => (float) $asset->pending_sizing['base_size'],
                        'max_size' => isset($asset->pending_sizing['max_increments']) ? (float) $asset->pending_sizing['max_increments'] : null,
                    ]
                    : null,
            ] : null,
            'history_since' => $this->historySince(),
            'signal_log_since' => $log['since'],
            'changes' => array_values(array_filter($changes, fn ($c) => $c['kind'] === 'change')),
            'periods' => $periods,
            'trades' => $this->tradeRows($trades, $log['entries'], $periods),
        ];
    }

    /** master = the master's real-money accounts; all = + customers + sub-master. */
    private function accounts(string $scope, string $exchange): Collection
    {
        $accounts = $this->insights->masterAccounts();
        if ($scope === 'all') {
            $accounts = $accounts
                ->concat($this->insights->customerAccounts())
                ->concat($this->insights->submasterAccounts());
        }

        return $accounts->where('exchange', $exchange)->values();
    }

    /** When the change history began: before it, sizes come from the Signal Log. */
    private function historySince(): ?string
    {
        $first = AssetChange::min('created_at');

        return $first ? Carbon::parse($first, 'UTC')->toDateTimeString() : null;
    }

    /**
     * The coin's entries from the Signal Log, every feed (one asset row sizes
     * them all): the base size in force at each entry signal (`points`), and
     * each FILLED entry per owner + side (`entries`).
     *
     * @return array{since: ?string, points: list<array{at: string, base: float, max: ?float}>, entries: array<string, list<array{at: string, base: ?float, used: ?float}>>}
     */
    private function signalLog(string $exchange, string $key): array
    {
        $rows = TradeLog::query()
            ->where('exchange', $exchange)
            ->whereIn('action', ['BUY', 'SELL'])
            ->whereRaw("UPPER(REPLACE(REPLACE(ticker, '_', ''), '-', '')) = ?", [$key])
            ->orderBy('ts')->orderBy('id')
            ->get(['id', 'action', 'details', 'ts']);

        $points = [];
        $entries = [];
        foreach ($rows as $row) {
            $at = Carbon::parse($row->ts, 'UTC')->toDateTimeString();
            $side = $row->action === 'BUY' ? 'LONG' : 'SHORT';
            $pointed = false;
            foreach ((array) $row->details as $d) {
                if (! is_array($d)) {
                    continue;
                }
                $sizing = is_array($d['sizing'] ?? null) ? $d['sizing'] : [];
                $base = isset($sizing['base_size']) && is_numeric($sizing['base_size']) && (float) $sizing['base_size'] > 0
                    ? (float) $sizing['base_size'] : null;
                if ($base !== null && ! $pointed) {
                    $max = isset($sizing['max_size']) && is_numeric($sizing['max_size'])
                        ? (float) $sizing['max_size']
                        : (isset($sizing['max_increments']) && is_numeric($sizing['max_increments'])
                            ? round($base * (float) $sizing['max_increments'], 8) : null);
                    $points[] = ['at' => $at, 'base' => $base, 'max' => $max];
                    $pointed = true;
                }
                if (($d['status'] ?? null) === 'filled' && ! empty($d['uni_id'])) {
                    $streak = isset($sizing['streak_size']) && is_numeric($sizing['streak_size']) && (float) $sizing['streak_size'] > 0
                        ? (float) $sizing['streak_size'] : null;
                    $entries[$d['uni_id'].'|'.$side][] = ['at' => $at, 'base' => $base, 'used' => $streak ?? $base];
                }
            }
        }

        return ['since' => $rows->isEmpty() ? null : Carbon::parse($rows->first()->ts, 'UTC')->toDateTimeString(), 'points' => $points, 'entries' => $entries];
    }

    /**
     * Every sizing state the coin went through, oldest first. `kind`:
     * `start` (the first size we know), `change` (an admin changed the base
     * or max size). Recorded history wins; the Signal Log fills only the time
     * before the history began.
     *
     * @param  list<array{at: string, base: float, max: ?float}>  $points
     * @return list<array<string, mixed>>
     */
    private function changes(string $broker, string $key, array $points): array
    {
        $since = $this->historySince();
        $out = [];
        $state = null; // ['base' => …, 'max' => …]

        // Before the history: a change is the first entry at a new size.
        $prev = null;
        foreach ($points as $p) {
            if ($since !== null && $p['at'] >= $since) {
                break;
            }
            if ($prev === null) {
                $out[] = ['kind' => 'start', 'at' => $p['at'], 'base_to' => $p['base'], 'max_to' => $p['max'], 'source' => 'signal_log'];
            } elseif (! self::same($prev['base'], $p['base']) || ($prev['max'] !== null && $p['max'] !== null && ! self::same($prev['max'], $p['max']))) {
                $out[] = [
                    'kind' => 'change',
                    'at' => $p['at'],
                    'base_from' => $prev['base'],
                    'base_to' => $p['base'],
                    'max_from' => $prev['max'],
                    'max_to' => $p['max'],
                    'source' => 'signal_log',
                    'by' => null,
                    // The change happened between these two entries.
                    'after' => $prev['at'],
                ];
            }
            $prev = $p;
        }
        if ($prev !== null) {
            $state = ['base' => $prev['base'], 'max' => $prev['max']];
        }

        $events = AssetChange::where('broker', $broker)
            ->orderBy('created_at')->orderBy('id')
            ->get()
            ->filter(fn ($e) => self::coinKey($e->ticker) === $key)
            ->values();
        $waitingBy = null;
        foreach ($events as $e) {
            $c = is_array($e->changes) ? $e->changes : [];
            if ($e->event === AssetChange::WAITING) {
                $waitingBy = $e->actor_name;

                continue;
            }
            if (! in_array($e->event, self::LIVE_EVENTS, true)
                || (! array_key_exists('base_size', $c) && ! array_key_exists('max_increments', $c))) {
                continue;
            }
            $at = Carbon::parse($e->created_at, 'UTC')->toDateTimeString();
            // A field the event did not touch keeps the size it had; a created
            // row has no "from", so it is measured against what came before.
            $baseFrom = (isset($c['base_size']) ? self::num($c['base_size']['from'] ?? null) : null) ?? ($state['base'] ?? null);
            $baseTo = isset($c['base_size']) ? self::num($c['base_size']['to'] ?? null) : ($state['base'] ?? null);
            $maxFrom = (isset($c['max_increments']) ? self::num($c['max_increments']['from'] ?? null) : null) ?? ($state['max'] ?? null);
            $maxTo = isset($c['max_increments']) ? self::num($c['max_increments']['to'] ?? null) : ($state['max'] ?? null);

            if ($state === null || $baseFrom === null) {
                $out[] = ['kind' => 'start', 'at' => $at, 'base_to' => $baseTo, 'max_to' => $maxTo, 'source' => 'history'];
            } elseif (self::same($baseFrom, $baseTo) && self::same($maxFrom, $maxTo)) {
                // Nothing moved (a re-created row at the same size).
            } else {
                $applied = $e->event === AssetChange::APPLIED;
                $out[] = [
                    'kind' => 'change',
                    'at' => $at,
                    'base_from' => $baseFrom,
                    'base_to' => $baseTo,
                    'max_from' => $maxFrom,
                    'max_to' => $maxTo,
                    'source' => 'history',
                    // An applied change was saved by a person and went live
                    // when the position closed: name the person who saved it.
                    'by' => $applied ? $waitingBy : $e->actor_name,
                    'applied_after_close' => $applied,
                ];
                if ($applied) {
                    $waitingBy = null;
                }
            }
            $state = ['base' => $baseTo, 'max' => $maxTo];
        }

        return $out;
    }

    /**
     * The stretches between changes, oldest first; the last runs to now
     * (`to` null). Each is the size live in it.
     *
     * @return list<array{from: string, to: ?string, base_size: ?float, max_size: ?float}>
     */
    private function periods(array $changes, array $points, Collection $trades, ?array $current): array
    {
        $first = collect([
            $points[0]['at'] ?? null,
            $trades->first()?->closed_at ? (string) $trades->first()->closed_at : null,
            $changes[0]['at'] ?? null,
        ])->filter()->min();
        if ($first === null) {
            return [];
        }

        $start = collect($changes)->firstWhere('kind', 'start');
        $firstChange = collect($changes)->firstWhere('kind', 'change');
        $base = $start['base_to'] ?? $firstChange['base_from'] ?? $current['base'] ?? null;
        $max = $start['max_to'] ?? $firstChange['max_from'] ?? $current['max'] ?? null;

        $out = [['from' => $first, 'to' => null, 'base_size' => $base, 'max_size' => $max]];
        foreach ($changes as $c) {
            if ($c['kind'] !== 'change') {
                continue;
            }
            $last = count($out) - 1;
            if ($c['at'] <= $out[$last]['from']) {
                $out[$last]['base_size'] = $c['base_to'];
                $out[$last]['max_size'] = $c['max_to'];

                continue;
            }
            $out[$last]['to'] = $c['at'];
            $out[] = ['from' => $c['at'], 'to' => null, 'base_size' => $c['base_to'], 'max_size' => $c['max_to']];
        }

        return $out;
    }

    /**
     * The coin's closes, each with its share of the return and the size it
     * was opened at.
     *
     * @param  array<string, list<array{at: string, base: ?float, used: ?float}>>  $entries
     */
    private function tradeRows(Collection $trades, array $entries, array $periods): array
    {
        $owners = UserCredential::whereIn('uni_id', $trades->pluck('uni_id')->unique()->values())
            ->get(['uni_id', 'name', 'type'])->keyBy('uni_id');

        $rows = [];
        $previous = []; // owner|side => the last close's time
        foreach ($trades as $t) {
            $side = TradeSide::closed($t->position_side ?? null, $t->side ?? null);
            $closed = (string) $t->closed_at;
            $slot = $t->uni_id.'|'.$side;
            $after = $previous[$slot] ?? null;
            $previous[$slot] = $closed;

            $mine = array_values(array_filter(
                $entries[$slot] ?? [],
                fn ($e) => $e['at'] <= $closed && ($after === null || $e['at'] > $after),
            ));
            $used = array_values(array_filter(array_column($mine, 'used'), fn ($v) => $v !== null));
            $openedAt = $mine[0]['at'] ?? null;
            $base = $mine[0]['base'] ?? null;
            $source = $used ? 'entries' : null;
            if ($base === null) {
                $base = self::periodAt($periods, $openedAt ?? $closed)['base_size'] ?? null;
            }
            if (! $used && $base !== null) {
                $source = 'period';
            }

            $rows[] = [
                'id' => $t->id,
                'closed_at' => $closed,
                'opened_at' => $openedAt,
                'strategy' => $t->strategy,
                'side' => $side,
                'uni_id' => $t->uni_id,
                'owner_name' => $owners[$t->uni_id]->name ?? null,
                'owner_role' => $owners[$t->uni_id]->type ?? null,
                'increments' => (int) ($t->increments_closed ?? 1),
                'pnl' => $t->pnl_net !== null ? round((float) $t->pnl_net, 2) : null,
                'pnl_gross' => $t->pnl_gross !== null ? round((float) $t->pnl_gross, 2) : null,
                // What this close adds to the scope's return, in % points.
                'share' => isset($t->day_share) ? round((float) $t->day_share, 4) : null,
                'share_gross' => isset($t->day_share_gross) ? round((float) $t->day_share_gross, 4) : null,
                'base_size' => $base,
                // The size each entry was actually placed at (a streak step
                // included), averaged over the stack — what a "what if" scales.
                'size_used' => $used ? round(array_sum($used) / count($used), 8) : $base,
                'size_source' => $source,
            ];
        }

        return $rows;
    }

    private static function periodAt(array $periods, string $at): ?array
    {
        $hit = null;
        foreach ($periods as $p) {
            if ($p['from'] <= $at) {
                $hit = $p;
            }
        }

        return $hit ?? ($periods[0] ?? null);
    }

    private static function num(mixed $v): ?float
    {
        return is_numeric($v) ? (float) $v : null;
    }

    private static function same(?float $a, ?float $b): bool
    {
        return $a === null || $b === null ? $a === $b : abs($a - $b) < 1e-9;
    }
}
