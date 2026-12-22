<?php

namespace App\Services\Assets;

use App\Models\Asset;
use App\Services\Engine\WebhookPaths;
use App\Services\EngineCache;
use App\Services\Exchanges\ExchangeSchema;
use App\Services\UserStatsService;
use Illuminate\Support\Facades\DB;

/**
 * "Is this coin trading — and if not, why" (the user, 2026-12-21: "something
 * to know if it is not trading, like it is turned off"). One answer for
 * Admin → Trading Assets, a user's Performance Analytics and the Strategies
 * pages, so the three can never disagree.
 *
 * It mirrors the gates an ENTRY passes, per venue, in the engine's order:
 * the coin has a Trading Assets row on that exchange (else the signal is
 * refused, `asset_not_added`), the bot trades that exchange at all (its
 * /health), the coin is on (or the kill switch tripped it off), and — when a
 * person is named — the coin's "Who trades it" includes their feed. A coin
 * trades when ANY venue in view passes. Exits are never gated, so "not
 * trading" means "no new trades", never "stuck".
 *
 * DB reads plus the engine's cached /health (60 s). An engine that does not
 * answer leaves the venue check out rather than calling every venue off.
 */
class CoinTradingStatus
{
    /** When no venue trades, the reason shown is the first of these that any venue gave. */
    private const EXPLAIN_ORDER = ['killed', 'off', 'feed_only', 'venue_off', 'not_added'];

    /**
     * @param  string|null  $uniId  a person: their feed decides, and only their exchanges count
     * @param  string|null  $exchange  one exchange; null = every one in view
     * @return array{
     *   feed: ?string,
     *   venues: list<string>,
     *   engine_venues: ?list<string>,
     *   coins: array<string, array{trading: bool, state: string, only_feeds: ?list<string>, killed_reason: ?string, venues: list<array{exchange: string, state: string}>}>,
     *   rows: list<array{asset_id: int, exchange: ?string, coin: string, state: string}>
     * }
     */
    public function compute(?string $uniId = null, ?string $exchange = null): array
    {
        $feed = null;
        $venues = ExchangeSchema::supported();

        if ($uniId !== null) {
            $type = DB::table('user_credentials')->where('uni_id', $uniId)->value('type');
            $feed = WebhookPaths::feedForRole($type);
            $own = $this->userVenues($uniId);
            if ($own !== []) {
                $venues = $own;
            }
        }
        if ($exchange !== null && ExchangeSchema::isSupported($exchange)) {
            $venues = [$exchange];
        }

        $traded = app(EngineCache::class)->tradedExchanges();
        $byBroker = [];
        foreach (ExchangeSchema::supported() as $x) {
            $byBroker[strtolower(ExchangeSchema::for($x)->brokerLabel)] = $x;
        }

        $assets = Asset::query()->orderBy('ticker')->get();

        // Every row on its own (Trading Assets' cards), judged without a feed.
        $rows = [];
        // coin => exchange => the row that decides it there
        $grid = [];
        foreach ($assets as $a) {
            $x = $byBroker[strtolower(trim((string) $a->broker))] ?? null;
            $coin = UserStatsService::coinKey($a->ticker);
            $rows[] = [
                'asset_id' => (int) $a->asset_id,
                'exchange' => $x,
                'coin' => $coin,
                'state' => $this->rowState($a, $x, $traded, null),
            ];
            if ($x !== null && $coin !== '') {
                // Two rows for one coin on one venue: an enabled one wins, as in the engine's list.
                $held = $grid[$coin][$x] ?? null;
                if ($held === null || (! $held->enabled && $a->enabled)) {
                    $grid[$coin][$x] = $a;
                }
            }
        }

        $coins = [];
        foreach ($grid as $coin => $perVenue) {
            $states = [];
            $tradingRows = [];
            foreach ($venues as $x) {
                $row = $perVenue[$x] ?? null;
                $state = $row ? $this->rowState($row, $x, $traded, $feed) : 'not_added';
                $states[] = ['exchange' => $x, 'state' => $state];
                if ($state === 'trading') {
                    $tradingRows[] = $row;
                }
            }

            $trading = $tradingRows !== [];
            $killed = collect($venues)->map(fn ($x) => $perVenue[$x] ?? null)
                ->first(fn ($r) => $r && ! $r->enabled && $r->killed_at !== null);

            $coins[$coin] = [
                'trading' => $trading,
                'state' => $trading ? 'trading' : $this->explain(array_column($states, 'state')),
                'only_feeds' => $trading ? $this->onlyFeeds($tradingRows) : null,
                'killed_reason' => $killed?->killed_reason,
                'venues' => $states,
            ];
        }

        return [
            'feed' => $feed,
            'venues' => array_values($venues),
            'engine_venues' => $traded,
            'coins' => $coins,
            'rows' => $rows,
        ];
    }

    /**
     * The same verdict for the signed-in customer's OWN dashboard (the user,
     * 2026-12-22: "show it to the customer too"). Only what they need to
     * read their coin cards: trading or not, and a state worded for them.
     * The kill switch reads as a plain switch-off (`off`), and nothing names
     * another account's feed, the kill switch's reason or the asset rows.
     *
     * @return array{venues: list<string>, coins: array<string, array{trading: bool, state: string, venues: list<array{exchange: string, state: string}>}>}
     */
    public function forTrader(string $uniId, ?string $exchange = null): array
    {
        $full = $this->compute($uniId, $exchange);
        $plain = fn (string $s): string => $s === 'killed' ? 'off' : $s;

        $coins = [];
        foreach ($full['coins'] as $coin => $c) {
            $coins[$coin] = [
                'trading' => $c['trading'],
                'state' => $plain($c['state']),
                'venues' => array_map(
                    fn (array $v) => ['exchange' => $v['exchange'], 'state' => $plain($v['state'])],
                    $c['venues'],
                ),
            ];
        }

        return ['venues' => $full['venues'], 'coins' => $coins];
    }

    /** One asset row on one venue: what stops a new entry there, first gate first. */
    private function rowState(Asset $a, ?string $exchange, ?array $traded, ?string $feed): string
    {
        if ($exchange === null) {
            return 'not_added';
        }
        if ($traded !== null && ! in_array($exchange, $traded, true)) {
            return 'venue_off';
        }
        if (! $a->enabled) {
            return $a->killed_at !== null ? 'killed' : 'off';
        }
        if ($feed !== null && ! $a->tradesFor($feed)) {
            return 'feed_only';
        }

        return 'trading';
    }

    /** @param  list<string>  $states */
    private function explain(array $states): string
    {
        foreach (self::EXPLAIN_ORDER as $state) {
            if (in_array($state, $states, true)) {
                return $state;
            }
        }

        return 'not_added';
    }

    /**
     * Who may open trades on a trading coin: null = everyone (on any venue
     * that trades it), else the feeds named, in the house order.
     *
     * @param  list<Asset>  $rows
     * @return ?list<string>
     */
    private function onlyFeeds(array $rows): ?array
    {
        $union = [];
        foreach ($rows as $row) {
            $feeds = Asset::normalizeFeeds($row->feeds);
            if ($feeds === null) {
                return null;
            }
            $union = array_merge($union, $feeds);
        }

        return array_values(array_filter(WebhookPaths::FEEDS, fn ($f) => in_array($f, $union, true)));
    }

    /** @return list<string> the exchanges this person has a connected account on */
    private function userVenues(string $uniId): array
    {
        $out = [];
        foreach (ExchangeSchema::supported() as $x) {
            $has = DB::table(ExchangeSchema::for($x)->accountsTable)
                ->where('uni_id', $uniId)
                ->whereNull('deleted_at')
                ->exists();
            if ($has) {
                $out[] = $x;
            }
        }

        return $out;
    }
}
