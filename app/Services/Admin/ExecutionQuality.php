<?php

namespace App\Services\Admin;

use App\Models\TradeLog;
use App\Services\Exchanges\ExchangeSchema;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Admin → Execution quality (2026-12-13): how fast our orders fill after a
 * signal reaches us, and how far from the signal's price they fill
 * (slippage), per coin, per day, per place in line and per order size.
 *
 * Every figure comes from two records we already keep, never an exchange
 * call:
 * - the Signal Log row (`trade_logs`): the signal's price, when it reached
 *   us (`received_at`, ms, since 25 Oct 2026), which accounts filled, and
 *   (since 13 Dec 2026) Binance's best bid / ask at that moment;
 * - the exchange's own fill receipts (`exchange_fee_receipts`, kind fill):
 *   each fill's price, quantity and the exchange's time. A signal's fills
 *   for an account are that account's fills on the coin, on the side the
 *   signal trades, landing within FILL_WINDOW_MS after the signal arrived.
 *
 * Slippage is in basis points (1 bp = 0.01 %), **positive = worse**: paid
 * more on a buy, received less on a sell. Measured three ways:
 * - vs the signal's price (TradingView's `close` when the alert fired: it
 *   includes the time the alert spent on its way to us);
 * - vs the market when the signal ARRIVED (the middle of the book): our own
 *   part, from rows with a quote only;
 * - a customer vs the master's own fill on the same signal: what following
 *   costs them beyond what the master paid.
 * `move_before_bps` = the market at arrival vs the signal's price, same sign:
 * the part of the slippage that happened before we had the signal.
 *
 * Real money only (demo, sandbox and SBXINV- accounts never count), retries
 * left out (a retry has no arrival time), the test feed left out. Every
 * real-money feed by default (main + the sub-master's own, the user
 * 2026-12-13: "include submaster as everything"), measured per group too:
 * master, sub-master, customers (`groups`). The sub-master trades its own
 * signals alone, so "place in line" and "the last account filled" read only
 * the signals two or more accounts traded (`line`). Fills reach
 * the table with the closed-trades poller, a few minutes after the trade, so
 * the newest signals are measured a little later. Cached CACHE_SECONDS.
 */
class ExecutionQuality
{
    /** Widest window the page reads, days. */
    public const MAX_DAYS = 92;

    /** `received_at` exists from this day on; nothing earlier can be measured. */
    public const FIRST_DAY = '2026-10-25';

    /** A fill belongs to a signal when it lands this long after the signal reached us. */
    public const FILL_WINDOW_MS = 120_000;

    /** The exchange's clock and ours may differ a little: a fill this early still counts. */
    public const CLOCK_SLACK_MS = 2_000;

    public const CACHE_SECONDS = 300;

    /** How many of the most costly fills the page lists. */
    public const WORST = 10;

    /** Order sizes in dollars: [from, to (exclusive, null = no top), label]. */
    public const SIZE_BUCKETS = [
        [0, 1_000, 'Under $1k'],
        [1_000, 5_000, '$1k – $5k'],
        [5_000, 20_000, '$5k – $20k'],
        [20_000, null, '$20k and up'],
    ];

    /** Time to an account's first fill, ms: [from, to (exclusive, null = no top), label]. */
    public const SPEED_BUCKETS = [
        [0, 100, 'Under 100 ms'],
        [100, 200, '100–200 ms'],
        [200, 300, '200–300 ms'],
        [300, 500, '300–500 ms'],
        [500, 1_000, '0.5–1 s'],
        [1_000, 2_000, '1–2 s'],
        [2_000, null, '2 s and more'],
    ];

    public const SCOPES = ['all', 'master', 'submaster', 'customers'];

    /** `all` = every real-money feed (TradeLog::REPORTED_FEEDS: main + sub-master), the default. */
    public const FEEDS = ['all', 'main', 'submaster'];

    /** The groups measured side by side, in this order (`staff` only when it traded). */
    public const GROUPS = ['master', 'submaster', 'customer', 'staff'];

    /**
     * The arrival quote from an engine payload. Lenient like
     * SignalDelivery::fromPayload: anything unreadable is NULL, never a 422
     * that would cost the signal its row. A bid above the ask is no quote.
     *
     * @return array{arrival_bid: ?float, arrival_ask: ?float, arrival_quote_ms: ?float}
     */
    public static function arrivalFromPayload(mixed $bid, mixed $ask, mixed $ms): array
    {
        $b = self::positive($bid);
        $a = self::positive($ask);
        if ($b === null || $a === null || $a < $b) {
            return ['arrival_bid' => null, 'arrival_ask' => null, 'arrival_quote_ms' => null];
        }

        return [
            'arrival_bid' => $b,
            'arrival_ask' => $a,
            'arrival_quote_ms' => is_numeric($ms) && (float) $ms >= 0 && (float) $ms < 600_000
                ? round((float) $ms, 1) : null,
        ];
    }

    /**
     * Normalised filters with defaults; dates clamped to MAX_DAYS and to
     * FIRST_DAY.
     *
     * @param  array<string, mixed>  $input
     * @return array{from: string, to: string, exchange: string, coin: string, type: string, side: string, scope: string, feed: string}
     */
    public static function filters(array $input): array
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $to = self::day($input['to'] ?? null) ?? $today;
        if ($to->greaterThan($today)) {
            $to = $today;
        }
        $from = self::day($input['from'] ?? null) ?? $to->subDays(29);
        if ($from->greaterThan($to)) {
            $from = $to;
        }
        if ($from->diffInDays($to) >= self::MAX_DAYS) {
            $from = $to->subDays(self::MAX_DAYS - 1);
        }
        $first = CarbonImmutable::parse(self::FIRST_DAY, 'UTC');
        if ($from->lessThan($first)) {
            $from = $first->greaterThan($to) ? $to : $first;
        }

        $pick = fn (string $key, array $allowed, string $default) => in_array($input[$key] ?? null, $allowed, true)
            ? (string) $input[$key] : $default;
        $coin = strtoupper(preg_replace('/[^A-Za-z0-9_]/', '', (string) ($input['coin'] ?? '')) ?? '');

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'exchange' => $pick('exchange', ['all', ...ExchangeSchema::supported()], 'all'),
            'coin' => substr($coin, 0, 20),
            'type' => $pick('type', ['all', 'entry', 'exit'], 'all'),
            'side' => $pick('side', ['all', 'long', 'short'], 'all'),
            'scope' => $pick('scope', self::SCOPES, 'all'),
            'feed' => $pick('feed', self::FEEDS, 'all'),
        ];
    }

    /**
     * The page: summary, daily series, per coin, per place in line, per order
     * size and the most costly fills.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function report(array $input): array
    {
        $f = self::filters($input);

        return Cache::remember('execution-quality:v5:'.md5(json_encode($f)), self::CACHE_SECONDS, fn () => $this->build($f));
    }

    /**
     * One block per Signal Log row that has something to say (its fills
     * measured, or a quote): the signal's price against the market at
     * arrival and the master's fill, plus each account's own fill. Keyed by
     * trade_logs.id. Real money only, like the page.
     *
     * @param  Collection<int, TradeLog>  $logs
     * @return array<int, array<string, mixed>>
     */
    public function forSignalLog(Collection $logs): array
    {
        $logs = $logs->filter(fn (TradeLog $l) => $l->received_at !== null && $l->category !== 'retry')->values();
        if ($logs->isEmpty()) {
            return [];
        }
        $records = $this->records($logs);
        $bySignal = [];
        foreach ($records as $r) {
            $bySignal[$r['log_id']][] = $r;
        }

        $out = [];
        foreach ($logs as $log) {
            $own = $bySignal[$log->id] ?? [];
            $signal = $this->signalFacts($log);
            if ($own === [] && $signal['arrival'] === null) {
                continue;
            }
            $master = collect($own)->firstWhere('role', 'master');
            $customers = array_values(array_filter($own, fn ($r) => $r['role'] === 'customer'));
            $out[$log->id] = [
                'signal_price' => $signal['price'],
                'arrival' => $signal['arrival'],
                'move_before_bps' => $signal['move_before_bps'],
                'master' => $master ? [
                    'account' => $master['name'],
                    'price' => $master['vwap'],
                    'slip_signal_bps' => $master['slip_signal_bps'],
                    'slip_arrival_bps' => $master['slip_arrival_bps'],
                    'first_fill_ms' => $master['first_ms'],
                ] : null,
                'fills' => count($own),
                'first_fill_ms' => $own ? min(array_column($own, 'first_ms')) : null,
                'last_fill_ms' => $own ? max(array_column($own, 'last_ms')) : null,
                'slip_signal_bps' => self::weighted($own, 'slip_signal_bps'),
                'customers_gap_bps' => self::weighted($customers, 'gap_master_bps'),
                'accounts' => collect($own)->mapWithKeys(fn ($r) => [$r['uni_id'] => [
                    'price' => $r['vwap'],
                    'first_fill_ms' => $r['first_ms'],
                    'slip_signal_bps' => $r['slip_signal_bps'],
                    'slip_arrival_bps' => $r['slip_arrival_bps'],
                    'gap_master_bps' => $r['gap_master_bps'],
                    'place' => $r['place'],
                ]])->all(),
            ];
        }

        return $out;
    }

    /** @param  array{from: string, to: string, exchange: string, coin: string, type: string, side: string, scope: string, feed: string}  $f */
    private function build(array $f): array
    {
        $logs = $this->signals($f);
        $records = $this->records($logs);
        $records = array_values(array_filter($records, fn ($r) => match ($f['scope']) {
            'master' => $r['role'] === 'master',
            'submaster' => $r['role'] === 'submaster',
            'customers' => $r['role'] === 'customer',
            default => true,
        }));

        $facts = [];
        foreach ($logs as $log) {
            $facts[$log->id] = $this->signalFacts($log);
        }
        $bySignal = [];
        foreach ($records as $r) {
            $bySignal[$r['log_id']][] = $r;
        }
        $measured = array_intersect_key($facts, $bySignal);

        return [
            'filters' => $f,
            'coins' => $this->coinList($f),
            'coverage' => [
                'signals' => $logs->count(),
                'measured' => count($measured),
                'with_quote' => count(array_filter($facts, fn ($s) => $s['arrival'] !== null)),
                'first_day' => self::FIRST_DAY,
            ],
            'summary' => $this->summary($records, $bySignal, $measured),
            'groups' => $this->groups($records, $bySignal),
            'split' => $this->split($records),
            'speed_buckets' => $this->speedBuckets($records),
            'daily' => $this->daily($records, $bySignal, $measured),
            'weekly' => $this->weekly($records, $bySignal, $f),
            'by_coin' => $this->byCoin($records, $bySignal, $measured),
            'by_place' => $this->byPlace($records),
            'by_size' => $this->bySize($records),
            'by_account' => $this->byAccount($records),
            'worst' => $this->worst($records),
            'fills' => $this->fills($records),
        ];
    }

    /**
     * Signals in the window that reached us (received_at) and filled at
     * least one account. Retries carry no arrival time, so they drop out.
     *
     * @return Collection<int, TradeLog>
     */
    private function signals(array $f): Collection
    {
        $feeds = $f['feed'] === 'all' ? TradeLog::REPORTED_FEEDS : [$f['feed']];
        $query = TradeLog::query()
            ->whereBetween('ts', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->whereNotNull('received_at')
            ->where('filled', '>', 0)
            ->whereIn('feed', $feeds)
            ->where(fn ($q) => $q->whereNull('category')->orWhere('category', '!=', 'retry'));
        if ($f['exchange'] !== 'all') {
            $query->where('exchange', $f['exchange']);
        }
        if ($f['coin'] !== '') {
            $query->where('ticker', $f['coin']);
        }
        if ($f['type'] !== 'all') {
            $f['type'] === 'exit'
                ? $query->whereIn('action', ['EXIT_LONG', 'EXIT_SHORT'])
                : $query->whereIn('action', ['BUY', 'SELL']);
        }
        if ($f['side'] !== 'all') {
            $query->whereIn('action', $f['side'] === 'long' ? ['BUY', 'EXIT_LONG'] : ['SELL', 'EXIT_SHORT']);
        }

        return $query->orderBy('received_at')->get();
    }

    /**
     * The coin picker's list (2026-12-15, the user: filters that "don't
     * work"). It used to be the coins of the signals in view, so picking one
     * coin left only that coin in the list, and the next coin could not be
     * picked without going back to "Every coin". Now: every coin traded in the
     * same dates and exchange, whatever the coin, order type and side
     * filters, and only the feed the chosen accounts trade (the master and
     * customers trade the main signals, the sub-master its own), so the list
     * never offers a coin that would show nothing for them.
     *
     * @return list<string>
     */
    private function coinList(array $f): array
    {
        $feed = match ($f['scope']) {
            'master', 'customers' => 'main',
            'submaster' => 'submaster',
            default => $f['feed'],
        };
        $feeds = $feed === 'all' ? TradeLog::REPORTED_FEEDS : [$feed];
        $query = TradeLog::query()
            ->whereBetween('ts', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->whereNotNull('received_at')
            ->where('filled', '>', 0)
            ->whereIn('feed', $feeds)
            ->where(fn ($q) => $q->whereNull('category')->orWhere('category', '!=', 'retry'));
        if ($f['exchange'] !== 'all') {
            $query->where('exchange', $f['exchange']);
        }

        return $query->distinct()->orderBy('ticker')->pluck('ticker')->map(fn ($t) => (string) $t)->values()->all();
    }

    /**
     * One record per (signal, account) whose fills were found: average fill
     * price, size, how fast, and the three slippages. Every record of a
     * signal is built before any scope filter, so a customer's gap to the
     * master and the place in line are always measured against everyone.
     *
     * @param  Collection<int, TradeLog>  $logs
     * @return list<array<string, mixed>>
     */
    private function records(Collection $logs): array
    {
        // Who filled each signal: uni_id per log, from the engine's details.
        $wanted = [];   // "exchange|uni|COIN|SIDE" => list of [received_ms, log_id]
        $byId = [];
        $uniIds = [];
        $coins = [];
        foreach ($logs as $log) {
            $byId[$log->id] = $log;
            $side = self::orderSide((string) $log->action);
            $receivedMs = (int) round($log->received_at->getPreciseTimestamp(3));
            foreach ((array) $log->details as $d) {
                if (! is_array($d) || ($d['status'] ?? null) !== 'filled' || empty($d['uni_id'])) {
                    continue;
                }
                $uni = (string) $d['uni_id'];
                $key = $log->exchange.'|'.$uni.'|'.self::coinKey((string) $log->ticker).'|'.$side;
                $wanted[$key][] = [$receivedMs, $log->id];
                $uniIds[$uni] = true;
                $coins[self::coinKey((string) $log->ticker)] = true;
            }
        }
        if ($wanted === []) {
            return [];
        }
        foreach ($wanted as &$list) {
            usort($list, fn ($a, $b) => $a[0] <=> $b[0]);
        }
        unset($list);

        $realKeys = $this->realMoneyKeys(array_keys($uniIds));
        $times = array_merge(...array_map(fn ($l) => array_column($l, 0), array_values($wanted)));
        $fills = DB::table('exchange_fee_receipts')
            ->where('kind', 'fill')
            ->whereIn('exchange', $logs->pluck('exchange')->unique()->values()->all())
            ->whereBetween('charged_at', [min($times) - self::CLOCK_SLACK_MS, max($times) + self::FILL_WINDOW_MS])
            ->whereIn('uni_id', array_keys($uniIds))
            ->get(['exchange', 'api_key', 'uni_id', 'symbol', 'side', 'qty', 'price', 'charged_at']);

        // Sum each (signal, account)'s fills.
        $acc = [];
        foreach ($fills as $fill) {
            if (! isset($realKeys[$fill->exchange][(string) $fill->api_key])) {
                continue;
            }
            $qty = (float) $fill->qty;
            $price = (float) $fill->price;
            if ($qty <= 0 || $price <= 0) {
                continue;
            }
            $key = $fill->exchange.'|'.$fill->uni_id.'|'.self::coinKey((string) $fill->symbol).'|'.strtoupper((string) $fill->side);
            $logId = self::owningSignal($wanted[$key] ?? [], (int) $fill->charged_at);
            if ($logId === null) {
                continue;
            }
            $id = $logId.'|'.$fill->uni_id;
            $acc[$id] ??= ['log_id' => $logId, 'uni_id' => (string) $fill->uni_id, 'qty' => 0.0, 'notional' => 0.0,
                'first' => PHP_INT_MAX, 'last' => 0];
            $acc[$id]['qty'] += $qty;
            $acc[$id]['notional'] += $qty * $price;
            $acc[$id]['first'] = min($acc[$id]['first'], (int) $fill->charged_at);
            $acc[$id]['last'] = max($acc[$id]['last'], (int) $fill->charged_at);
        }
        if ($acc === []) {
            return [];
        }

        $people = DB::table('user_credentials')
            ->whereIn('uni_id', array_unique(array_column($acc, 'uni_id')))
            ->get(['uni_id', 'name', 'type'])
            ->keyBy('uni_id');

        $records = [];
        foreach ($acc as $a) {
            $log = $byId[$a['log_id']];
            $sign = self::orderSide((string) $log->action) === 'BUY' ? 1 : -1;
            $receivedMs = (int) round($log->received_at->getPreciseTimestamp(3));
            $vwap = $a['notional'] / $a['qty'];
            $price = $log->price !== null ? (float) $log->price : null;
            $mid = self::mid($log);
            $type = $people[$a['uni_id']]->type ?? null;
            $order = $this->detailFor($log, $a['uni_id']);
            $records[] = [
                'log_id' => $log->id,
                'uni_id' => $a['uni_id'],
                'name' => (string) ($people[$a['uni_id']]->name ?? $order['account'] ?? $a['uni_id']),
                'role' => match ($type) {
                    'master' => 'master',
                    'user' => 'customer',
                    'submaster' => 'submaster',
                    default => 'staff',
                },
                'exchange' => (string) $log->exchange,
                'coin' => (string) $log->ticker,
                'action' => (string) $log->action,
                'day' => $log->received_at->copy()->utc()->toDateString(),
                'at' => SignalDelivery::iso($log->received_at),
                'qty' => $a['qty'],
                'notional' => $a['notional'],
                'vwap' => $vwap,
                'first_ms' => max(0, $a['first'] - $receivedMs),
                'last_ms' => max(0, $a['last'] - $receivedMs),
                'order_ms' => SignalDelivery::milliseconds($order['order_ms'] ?? null),
                'slip_signal_bps' => $price !== null && $price > 0 ? $sign * ($vwap - $price) / $price * 10_000 : null,
                'slip_arrival_bps' => $mid !== null ? $sign * ($vwap - $mid) / $mid * 10_000 : null,
                'gap_master_bps' => null,
                'place' => null,
                'line' => 1,
            ];
        }

        // Per signal: the master's fill is the customers' yardstick, and the
        // place in line is the order the accounts' first fills landed in.
        $bySignal = [];
        foreach ($records as $i => $r) {
            $bySignal[$r['log_id']][] = $i;
        }
        foreach ($bySignal as $logId => $indexes) {
            $sign = self::orderSide((string) $byId[$logId]->action) === 'BUY' ? 1 : -1;
            $master = null;
            foreach ($indexes as $i) {
                if ($records[$i]['role'] === 'master') {
                    $master = $records[$i]['vwap'];
                }
            }
            usort($indexes, fn ($x, $y) => [$records[$x]['first_ms'], $records[$x]['role'] !== 'master']
                <=> [$records[$y]['first_ms'], $records[$y]['role'] !== 'master']);
            foreach ($indexes as $n => $i) {
                $records[$i]['place'] = $n + 1;
                $records[$i]['line'] = count($indexes);
                if ($master !== null && $records[$i]['role'] !== 'master') {
                    $records[$i]['gap_master_bps'] = $sign * ($records[$i]['vwap'] - $master) / $master * 10_000;
                }
            }
        }

        foreach ($records as &$r) {
            $r['cost_signal_usd'] = $r['slip_signal_bps'] !== null ? $r['slip_signal_bps'] / 10_000 * $r['notional'] : null;
            $r['cost_arrival_usd'] = $r['slip_arrival_bps'] !== null ? $r['slip_arrival_bps'] / 10_000 * $r['notional'] : null;
        }
        unset($r);

        return $records;
    }

    /**
     * The signal whose fill this is: the latest one that arrived at or before
     * the fill; failing that, one that arrived within CLOCK_SLACK_MS after it
     * (the two clocks). Never one more than FILL_WINDOW_MS before it.
     *
     * @param  list<array{0: int, 1: int}>  $signals  [received_ms, log_id], oldest first
     */
    private static function owningSignal(array $signals, int $chargedMs): ?int
    {
        $owner = null;
        foreach ($signals as [$receivedMs, $logId]) {
            if ($receivedMs <= $chargedMs) {
                $owner = $chargedMs - $receivedMs <= self::FILL_WINDOW_MS ? $logId : null;

                continue;
            }
            if ($owner === null && $receivedMs - $chargedMs <= self::CLOCK_SLACK_MS) {
                return $logId;
            }
            break;
        }

        return $owner;
    }

    /**
     * Real-money api_keys per exchange for these owners: not demo, not
     * sandbox, not an invoice-scenario account. Disconnected rows count (a
     * rotated key still traded real money).
     *
     * @param  list<string>  $uniIds
     * @return array<string, array<string, true>>
     */
    private function realMoneyKeys(array $uniIds): array
    {
        $keys = [];
        foreach (ExchangeSchema::supported() as $exchange) {
            $t = ExchangeSchema::for($exchange)->accountsTable;
            $keys[$exchange] = DB::table($t)
                ->whereIn('uni_id', $uniIds)
                ->where('demo', 0)
                ->where('is_sandbox', 0)
                ->where('api_key', 'not like', 'SBXINV-%')
                ->pluck('api_key')
                ->mapWithKeys(fn ($k) => [(string) $k => true])
                ->all();
        }

        return $keys;
    }

    /** @return array<string, mixed> */
    private function detailFor(TradeLog $log, string $uniId): array
    {
        foreach ((array) $log->details as $d) {
            if (is_array($d) && ($d['uni_id'] ?? null) === $uniId && ($d['status'] ?? null) === 'filled') {
                return $d;
            }
        }

        return [];
    }

    /**
     * The signal's own facts: its price, the book when it arrived, how far
     * the market had moved by then (positive = against us), the spread.
     *
     * @return array{price: ?float, arrival: ?array, move_before_bps: ?float, spread_bps: ?float, transit_ms: ?int}
     */
    private function signalFacts(TradeLog $log): array
    {
        $price = $log->price !== null && (float) $log->price > 0 ? (float) $log->price : null;
        $mid = self::mid($log);
        $sign = self::orderSide((string) $log->action) === 'BUY' ? 1 : -1;
        $spread = $mid !== null ? ((float) $log->arrival_ask - (float) $log->arrival_bid) / $mid * 10_000 : null;

        return [
            'price' => $price,
            'arrival' => $mid !== null ? [
                'bid' => (float) $log->arrival_bid,
                'ask' => (float) $log->arrival_ask,
                'mid' => $mid,
                'spread_bps' => round($spread, 2),
                'quote_ms' => $log->arrival_quote_ms !== null ? (float) $log->arrival_quote_ms : null,
            ] : null,
            'move_before_bps' => $mid !== null && $price !== null ? round($sign * ($mid - $price) / $price * 10_000, 2) : null,
            'spread_bps' => $spread,
            'transit_ms' => $log->transit_ms !== null ? (int) $log->transit_ms : null,
        ];
    }

    private function summary(array $records, array $bySignal, array $facts): array
    {
        $customers = array_values(array_filter($records, fn ($r) => $r['role'] === 'customer'));
        $lastPerSignal = self::lastFills($bySignal);
        // When the orders LEFT (the engine's own times, since 13 Dec 2026):
        // per signal the first and the last account's, then the typical signal.
        $firstOrder = [];
        $lastOrder = [];
        foreach ($bySignal as $rs) {
            $times = self::present(array_column($rs, 'order_ms'));
            if ($times !== []) {
                $firstOrder[] = min($times);
                $lastOrder[] = max($times);
            }
        }

        return [
            'signals' => count($bySignal),
            'fills' => count($records),
            'notional_usd' => round(array_sum(array_column($records, 'notional')), 2),
            'first_order_ms' => self::round0(self::median($firstOrder)),
            'last_order_ms' => self::round0(self::median($lastOrder)),
            'first_fill_ms' => self::round0(self::median(array_column($records, 'first_ms'))),
            'first_fill_p90_ms' => self::round0(self::percentile(array_column($records, 'first_ms'), 90)),
            'last_fill_ms' => self::round0(self::median(array_values($lastPerSignal))),
            'transit_ms' => self::round0(self::median(self::present(array_column($facts, 'transit_ms')))),
            'slip_signal_bps' => self::bps(self::weighted($records, 'slip_signal_bps')),
            'slip_arrival_bps' => self::bps(self::weighted($records, 'slip_arrival_bps')),
            'move_before_bps' => self::bps(self::median(self::present(array_column($facts, 'move_before_bps')))),
            'spread_bps' => self::bps(self::median(self::present(array_column($facts, 'spread_bps')))),
            'customers_gap_bps' => self::bps(self::weighted($customers, 'gap_master_bps')),
            'cost_signal_usd' => self::usd(self::sum($records, 'cost_signal_usd')),
            'cost_arrival_usd' => self::usd(self::sum($records, 'cost_arrival_usd')),
            'fills_with_quote' => count(array_filter($records, fn ($r) => $r['slip_arrival_bps'] !== null)),
        ];
    }

    private function daily(array $records, array $bySignal, array $facts): array
    {
        $days = [];
        foreach ($records as $r) {
            $days[$r['day']][] = $r;
        }
        ksort($days);
        $out = [];
        foreach ($days as $day => $rs) {
            $signals = array_unique(array_column($rs, 'log_id'));
            $last = self::lastFills(array_intersect_key($bySignal, array_flip($signals)));
            $transit = self::present(array_map(fn ($id) => $facts[$id]['transit_ms'] ?? null, $signals));
            $masters = array_values(array_filter($rs, fn ($r) => $r['role'] === 'master'));
            $customers = array_values(array_filter($rs, fn ($r) => $r['role'] === 'customer'));
            $out[] = [
                'day' => $day,
                'signals' => count($signals),
                'fills' => count($rs),
                'first_fill_ms' => self::round0(self::median(array_column($rs, 'first_ms'))),
                'first_fill_p90_ms' => self::round0(self::percentile(array_column($rs, 'first_ms'), 90)),
                'last_fill_ms' => self::round0(self::median($last)),
                'transit_ms' => self::round0(self::median($transit)),
                'slip_signal_bps' => self::bps(self::weighted($rs, 'slip_signal_bps')),
                'master_slip_signal_bps' => self::bps(self::weighted($masters, 'slip_signal_bps')),
                'customers_gap_bps' => self::bps(self::weighted($customers, 'gap_master_bps')),
                'cost_signal_usd' => self::usd(self::sum($rs, 'cost_signal_usd')),
            ];
        }

        return $out;
    }

    /**
     * Where the price difference comes from, on the fills that have BOTH
     * yardsticks (a quote on arrival, so signals from 13 Dec 2026 on):
     * `before` = the market had already moved between the alert and its
     * arrival (TradingView's part), `ours` = arrival to our fill. Per fill
     * before = vs-signal − vs-arrival, so the two parts add up to the total
     * exactly (size-weighted means and dollar sums are both linear).
     */
    private function split(array $records): array
    {
        $rs = array_values(array_filter(
            $records,
            fn ($r) => $r['slip_signal_bps'] !== null && $r['slip_arrival_bps'] !== null,
        ));
        foreach ($rs as &$r) {
            $r['before_bps'] = $r['slip_signal_bps'] - $r['slip_arrival_bps'];
            $r['cost_before_usd'] = $r['before_bps'] / 10_000 * $r['notional'];
        }
        unset($r);

        return [
            'signals' => count(array_unique(array_column($rs, 'log_id'))),
            'fills' => count($rs),
            'notional_usd' => round(array_sum(array_column($rs, 'notional')), 2),
            'total_bps' => self::bps(self::weighted($rs, 'slip_signal_bps')),
            'before_bps' => self::bps(self::weighted($rs, 'before_bps')),
            'ours_bps' => self::bps(self::weighted($rs, 'slip_arrival_bps')),
            'total_usd' => self::usd(self::sum($rs, 'cost_signal_usd')),
            'before_usd' => self::usd(self::sum($rs, 'cost_before_usd')),
            'ours_usd' => self::usd(self::sum($rs, 'cost_arrival_usd')),
        ];
    }

    /** How many fills landed in each time band after the signal reached us. */
    private function speedBuckets(array $records): array
    {
        $out = [];
        foreach (self::SPEED_BUCKETS as [$lo, $hi, $label]) {
            $out[] = [
                'label' => $label,
                'from_ms' => $lo,
                'to_ms' => $hi,
                'fills' => count(array_filter(
                    $records,
                    fn ($r) => $r['first_ms'] >= $lo && ($hi === null || $r['first_ms'] < $hi),
                )),
            ];
        }

        return $out;
    }

    /**
     * Monday-to-Sunday UTC weeks across the whole window, quiet weeks
     * included (no fills = nulls), each clipped to the window's ends.
     */
    private function weekly(array $records, array $bySignal, array $f): array
    {
        $byWeek = [];
        foreach ($records as $r) {
            $monday = CarbonImmutable::parse($r['day'], 'UTC')->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
            $byWeek[$monday][] = $r;
        }
        $from = CarbonImmutable::parse($f['from'], 'UTC');
        $to = CarbonImmutable::parse($f['to'], 'UTC');
        $out = [];
        for ($week = $from->startOfWeek(CarbonImmutable::MONDAY); $week->lessThanOrEqualTo($to); $week = $week->addWeek()) {
            $rs = $byWeek[$week->toDateString()] ?? [];
            $signals = array_values(array_unique(array_column($rs, 'log_id')));
            $last = self::lastFills(array_intersect_key($bySignal, array_flip($signals)));
            $customers = array_values(array_filter($rs, fn ($r) => $r['role'] === 'customer'));
            $out[] = [
                'week' => $week->toDateString(),
                'from' => ($week->lessThan($from) ? $from : $week)->toDateString(),
                'to' => ($week->addDays(6)->greaterThan($to) ? $to : $week->addDays(6))->toDateString(),
                'signals' => count($signals),
                'fills' => count($rs),
                'notional_usd' => round(array_sum(array_column($rs, 'notional')), 2),
                'first_fill_ms' => self::round0(self::median(array_column($rs, 'first_ms'))),
                'last_fill_ms' => self::round0(self::median($last)),
                'slip_signal_bps' => self::bps(self::weighted($rs, 'slip_signal_bps')),
                'slip_arrival_bps' => self::bps(self::weighted($rs, 'slip_arrival_bps')),
                'customers_gap_bps' => self::bps(self::weighted($customers, 'gap_master_bps')),
                'cost_signal_usd' => self::usd(self::sum($rs, 'cost_signal_usd')),
                'cost_arrival_usd' => self::usd(self::sum($rs, 'cost_arrival_usd')),
            ];
        }

        return $out;
    }

    /**
     * One row per account owner: their fills against the signal and against
     * the master on the same signals, and what that gap cost them. The
     * master first, then the sub-master (its own signals: no master gap),
     * then customers, then anyone else; each by size traded.
     */
    private function byAccount(array $records): array
    {
        $people = [];
        foreach ($records as $r) {
            $people[$r['uni_id']][] = $r;
        }
        $out = [];
        foreach ($people as $uni => $rs) {
            $withGap = array_values(array_filter($rs, fn ($r) => $r['gap_master_bps'] !== null));
            foreach ($withGap as &$r) {
                $r['cost_gap_usd'] = $r['gap_master_bps'] / 10_000 * $r['notional'];
            }
            unset($r);
            $out[] = [
                'uni_id' => (string) $uni,
                'name' => $rs[0]['name'],
                'role' => $rs[0]['role'],
                'exchanges' => array_values(array_unique(array_column($rs, 'exchange'))),
                'signals' => count(array_unique(array_column($rs, 'log_id'))),
                'fills' => count($rs),
                'notional_usd' => round(array_sum(array_column($rs, 'notional')), 2),
                'first_fill_ms' => self::round0(self::median(array_column($rs, 'first_ms'))),
                'place' => round((float) self::median(array_column($rs, 'place')), 1),
                'slip_signal_bps' => self::bps(self::weighted($rs, 'slip_signal_bps')),
                'slip_arrival_bps' => self::bps(self::weighted($rs, 'slip_arrival_bps')),
                'gap_master_bps' => self::bps(self::weighted($withGap, 'gap_master_bps')),
                'gap_fills' => count($withGap),
                'cost_signal_usd' => self::usd(self::sum($rs, 'cost_signal_usd')),
                'cost_gap_usd' => self::usd(self::sum($withGap, 'cost_gap_usd')),
            ];
        }
        $rank = ['master' => 0, 'submaster' => 1, 'customer' => 2, 'staff' => 3];
        usort($out, fn ($a, $b) => [$rank[$a['role']] ?? 9, -$a['notional_usd']] <=> [$rank[$b['role']] ?? 9, -$b['notional_usd']]);

        return $out;
    }

    /**
     * The master, the sub-master and the customers side by side: each
     * group's fills against the alert, its own part after arrival, how fast,
     * and (customers) the gap to the master on the same signals. The three
     * always come back, empty ones as zeros, so the page keeps its shape;
     * other staff only when they traded.
     */
    private function groups(array $records, array $bySignal): array
    {
        $out = [];
        foreach (self::GROUPS as $role) {
            $rs = array_values(array_filter($records, fn ($r) => $r['role'] === $role));
            if ($rs === [] && $role === 'staff') {
                continue;
            }
            $signals = array_values(array_unique(array_column($rs, 'log_id')));
            $withGap = array_values(array_filter($rs, fn ($r) => $r['gap_master_bps'] !== null));
            foreach ($withGap as &$r) {
                $r['cost_gap_usd'] = $r['gap_master_bps'] / 10_000 * $r['notional'];
            }
            unset($r);
            $out[] = [
                'role' => $role,
                'accounts' => count(array_unique(array_column($rs, 'uni_id'))),
                'signals' => count($signals),
                'fills' => count($rs),
                'notional_usd' => round(array_sum(array_column($rs, 'notional')), 2),
                'first_fill_ms' => self::round0(self::median(array_column($rs, 'first_ms'))),
                'slip_signal_bps' => self::bps(self::weighted($rs, 'slip_signal_bps')),
                'slip_arrival_bps' => self::bps(self::weighted($rs, 'slip_arrival_bps')),
                'cost_signal_usd' => self::usd(self::sum($rs, 'cost_signal_usd')),
                'cost_arrival_usd' => self::usd(self::sum($rs, 'cost_arrival_usd')),
                'fills_with_quote' => count(array_filter($rs, fn ($r) => $r['slip_arrival_bps'] !== null)),
                'gap_master_bps' => $role === 'master' ? null : self::bps(self::weighted($withGap, 'gap_master_bps')),
                'gap_fills' => count($withGap),
                'cost_gap_usd' => $role === 'master' ? null : self::usd(self::sum($withGap, 'cost_gap_usd')),
            ];
        }

        return $out;
    }

    private function byCoin(array $records, array $bySignal, array $facts): array
    {
        $coins = [];
        foreach ($records as $r) {
            $coins[$r['exchange'].'|'.$r['coin']][] = $r;
        }
        $out = [];
        foreach ($coins as $key => $rs) {
            [$exchange, $coin] = explode('|', $key, 2);
            $signals = array_unique(array_column($rs, 'log_id'));
            $signalFacts = array_map(fn ($id) => $facts[$id] ?? [], $signals);
            $customers = array_values(array_filter($rs, fn ($r) => $r['role'] === 'customer'));
            $out[] = [
                'exchange' => $exchange,
                'coin' => $coin,
                'signals' => count($signals),
                'fills' => count($rs),
                'notional_usd' => round(array_sum(array_column($rs, 'notional')), 2),
                'first_fill_ms' => self::round0(self::median(array_column($rs, 'first_ms'))),
                'slip_signal_bps' => self::bps(self::weighted($rs, 'slip_signal_bps')),
                'slip_arrival_bps' => self::bps(self::weighted($rs, 'slip_arrival_bps')),
                'move_before_bps' => self::bps(self::median(self::present(array_column($signalFacts, 'move_before_bps')))),
                'spread_bps' => self::bps(self::median(self::present(array_column($signalFacts, 'spread_bps')))),
                'customers_gap_bps' => self::bps(self::weighted($customers, 'gap_master_bps')),
                'cost_signal_usd' => self::usd(self::sum($rs, 'cost_signal_usd')),
                'cost_arrival_usd' => self::usd(self::sum($rs, 'cost_arrival_usd')),
            ];
        }
        usort($out, fn ($a, $b) => $b['notional_usd'] <=> $a['notional_usd']);

        return $out;
    }

    /**
     * Place in line: 1st to fill, 2nd, … 6th and later together, on signals
     * two or more accounts traded (a signal traded alone has no line).
     */
    private function byPlace(array $records): array
    {
        $places = [];
        foreach ($records as $r) {
            if ($r['line'] < 2) {
                continue;
            }
            $places[min(6, (int) $r['place'])][] = $r;
        }
        ksort($places);
        $out = [];
        foreach ($places as $place => $rs) {
            $customers = array_values(array_filter($rs, fn ($r) => $r['role'] === 'customer'));
            $out[] = [
                'place' => $place,
                'label' => $place === 6 ? '6th and later' : self::ordinal($place),
                'fills' => count($rs),
                'first_fill_ms' => self::round0(self::median(array_column($rs, 'first_ms'))),
                'slip_signal_bps' => self::bps(self::weighted($rs, 'slip_signal_bps')),
                'slip_arrival_bps' => self::bps(self::weighted($rs, 'slip_arrival_bps')),
                'customers_gap_bps' => self::bps(self::weighted($customers, 'gap_master_bps')),
            ];
        }

        return $out;
    }

    private function bySize(array $records): array
    {
        $out = [];
        foreach (self::SIZE_BUCKETS as [$lo, $hi, $label]) {
            $rs = array_values(array_filter(
                $records,
                fn ($r) => $r['notional'] >= $lo && ($hi === null || $r['notional'] < $hi),
            ));
            $customers = array_values(array_filter($rs, fn ($r) => $r['role'] === 'customer'));
            $out[] = [
                'label' => $label,
                'from_usd' => $lo,
                'to_usd' => $hi,
                'fills' => count($rs),
                'notional_usd' => round(array_sum(array_column($rs, 'notional')), 2),
                'first_fill_ms' => self::round0(self::median(array_column($rs, 'first_ms'))),
                'slip_signal_bps' => self::bps(self::weighted($rs, 'slip_signal_bps')),
                'slip_arrival_bps' => self::bps(self::weighted($rs, 'slip_arrival_bps')),
                'customers_gap_bps' => self::bps(self::weighted($customers, 'gap_master_bps')),
            ];
        }

        return $out;
    }

    /**
     * Every (signal, account) fill in view, oldest first, compact (2026-12-15):
     * the page's Speed vs price, Heatmap, Forecast and Every fill tabs work
     * them out in the browser, so switching tabs never reloads. `hour` and
     * `weekday` (1 = Monday) are UTC, decided here so no browser clock can
     * move a fill to another cell. Same figures as `worst`, every fill.
     */
    private function fills(array $records): array
    {
        $out = array_map(function ($r) {
            $at = CarbonImmutable::parse($r['at'])->utc();

            return [
                'trade_log_id' => $r['log_id'],
                'at' => $r['at'],
                'day' => $r['day'],
                'hour' => (int) $at->format('G'),
                'weekday' => (int) $at->format('N'),
                'exchange' => $r['exchange'],
                'coin' => $r['coin'],
                'action' => $r['action'],
                'account' => $r['name'],
                'uni_id' => $r['uni_id'],
                'role' => $r['role'],
                'place' => $r['place'],
                'line' => $r['line'],
                'notional_usd' => round($r['notional'], 2),
                'price' => $r['vwap'],
                'first_fill_ms' => self::round0($r['first_ms']),
                'slip_signal_bps' => self::bps($r['slip_signal_bps']),
                'slip_arrival_bps' => self::bps($r['slip_arrival_bps']),
                'gap_master_bps' => self::bps($r['gap_master_bps']),
                'cost_signal_usd' => self::usd($r['cost_signal_usd']),
                'cost_arrival_usd' => self::usd($r['cost_arrival_usd']),
            ];
        }, $records);
        usort($out, fn ($a, $b) => [$a['at'], $a['place'] ?? 0] <=> [$b['at'], $b['place'] ?? 0]);

        return $out;
    }

    /** The fills that cost the most against the signal's price. */
    private function worst(array $records): array
    {
        $costly = array_values(array_filter($records, fn ($r) => ($r['cost_signal_usd'] ?? 0) > 0));
        usort($costly, fn ($a, $b) => $b['cost_signal_usd'] <=> $a['cost_signal_usd']);

        return array_map(fn ($r) => [
            'trade_log_id' => $r['log_id'],
            'at' => $r['at'],
            'exchange' => $r['exchange'],
            'coin' => $r['coin'],
            'action' => $r['action'],
            'account' => $r['name'],
            'uni_id' => $r['uni_id'],
            'role' => $r['role'],
            'place' => $r['place'],
            'notional_usd' => round($r['notional'], 2),
            'price' => $r['vwap'],
            'first_fill_ms' => self::round0($r['first_ms']),
            'slip_signal_bps' => self::bps($r['slip_signal_bps']),
            'slip_arrival_bps' => self::bps($r['slip_arrival_bps']),
            'gap_master_bps' => self::bps($r['gap_master_bps']),
            'cost_signal_usd' => self::usd($r['cost_signal_usd']),
        ], array_slice($costly, 0, self::WORST));
    }

    // --- small helpers ----------------------------------------------------

    /** BUY for a buy-type order (an entry long, a short's close), else SELL. */
    public static function orderSide(string $action): string
    {
        return in_array(strtoupper($action), ['BUY', 'EXIT_SHORT'], true) ? 'BUY' : 'SELL';
    }

    /** LTC_USDT and LTCUSDT are one coin. */
    public static function coinKey(string $symbol): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $symbol) ?? '');
    }

    private static function mid(TradeLog $log): ?float
    {
        $bid = $log->arrival_bid !== null ? (float) $log->arrival_bid : 0.0;
        $ask = $log->arrival_ask !== null ? (float) $log->arrival_ask : 0.0;

        return $bid > 0 && $ask >= $bid ? ($bid + $ask) / 2 : null;
    }

    /**
     * When the last account in view filled, per signal two or more accounts
     * traded. A signal one account traded alone (the sub-master's own) has
     * no "last account", and counting it would read as a fast fan-out.
     *
     * @param  array<int, list<array<string, mixed>>>  $bySignal
     * @return list<int>
     */
    private static function lastFills(array $bySignal): array
    {
        $out = [];
        foreach ($bySignal as $rs) {
            if ($rs !== [] && $rs[0]['line'] >= 2) {
                $out[] = max(array_column($rs, 'last_ms'));
            }
        }

        return $out;
    }

    /** Size-weighted mean of a field over the records that have it. */
    private static function weighted(array $records, string $field): ?float
    {
        $sum = 0.0;
        $weight = 0.0;
        foreach ($records as $r) {
            if ($r[$field] !== null && $r['notional'] > 0) {
                $sum += $r[$field] * $r['notional'];
                $weight += $r['notional'];
            }
        }

        return $weight > 0 ? $sum / $weight : null;
    }

    private static function sum(array $records, string $field): ?float
    {
        $values = self::present(array_column($records, $field));

        return $values === [] ? null : array_sum($values);
    }

    /** @return list<float|int> */
    private static function present(array $values): array
    {
        return array_values(array_filter($values, fn ($v) => $v !== null));
    }

    private static function median(array $values): ?float
    {
        return self::percentile($values, 50);
    }

    /** Linear-interpolated percentile; null for no values. */
    private static function percentile(array $values, float $p): ?float
    {
        $values = self::present($values);
        if ($values === []) {
            return null;
        }
        sort($values);
        $rank = ($p / 100) * (count($values) - 1);
        $lo = (int) floor($rank);
        $hi = (int) ceil($rank);

        return (float) ($values[$lo] + ($values[$hi] - $values[$lo]) * ($rank - $lo));
    }

    private static function bps(?float $v): ?float
    {
        return $v === null ? null : round($v, 2);
    }

    private static function usd(?float $v): ?float
    {
        return $v === null ? null : round($v, 2);
    }

    private static function round0(int|float|null $v): ?int
    {
        return $v === null ? null : (int) round($v);
    }

    private static function ordinal(int $n): string
    {
        return $n.match ($n) {
            1 => 'st',
            2 => 'nd',
            3 => 'rd',
            default => 'th',
        };
    }

    private static function positive(mixed $v): ?float
    {
        return is_numeric($v) && is_finite((float) $v) && (float) $v > 0 ? (float) $v : null;
    }

    private static function day(mixed $v): ?CarbonImmutable
    {
        if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return null;
        }
        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', $v, 'UTC');
        } catch (\Throwable) {
            return null;
        }
    }
}
