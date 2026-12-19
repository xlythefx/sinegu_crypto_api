<?php

namespace App\Http\Controllers;

use App\Models\UserCredential;
use App\Services\Exchanges\ExchangeSchema;
use App\Services\Positions\TradeSide;
use App\Services\Returns\ReturnCalculator;
use App\Services\UserStatsService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Unauthenticated endpoints for the marketing site (no Sanctum, no admin).
 *
 * PRIVACY RULE — everything here is world-readable, so it may only ever expose
 * PERCENTAGES and counts derived from the master account. No balances, no USD
 * amounts, no account names, no user data. Same rule as the public Telegram
 * channel: the track record is a percentage, never an amount.
 */
class PublicStatsController extends Controller
{
    /** How long a computed track record is served from cache. */
    private const CACHE_TTL_SECONDS = 300;

    /** v2 (2026-12-01): one computation, UTC days, days added — never serve a v1 payload. */
    private const CACHE_KEY = 'public.track-record.v2';

    /**
     * Every day on the platform is a UTC day (2026-12-01). Published so a
     * consumer slicing the series (the Telegram recaps) cuts the same days.
     */
    public const TIMEZONE = 'UTC';

    /** The `exchange` value of the record that pools every exchange. */
    public const ALL_EXCHANGES = 'all';

    /**
     * Most tickers one request may narrow to. Every distinct filter is its own
     * cached computation, and the filter is caller-supplied on a public route,
     * so the space of keys is capped here and the route is throttled.
     */
    private const MAX_SYMBOLS = 5;

    /** How many of the latest closes `recent_closes` lists. */
    public const RECENT_CLOSES = 5;

    /**
     * GET /api/public/track-record[?symbols=LTCUSDT,…]
     * The master account's verified track record: daily percentage returns
     * (UTC days), their running sum, and the headline stats — feeds the
     * landing page's track record section. Every supported exchange the master
     * trades on is pooled as ONE portfolio, each account counting by the
     * money it held that day.
     *
     * `symbols` narrows the TRADES to those tickers (the landing page used it
     * for LTC/USDT alone from 2026-09-18 to 2026-11-25). The money is still
     * the whole account's — every position is backed by all of it — so a
     * filtered day is "what those coins added to the day". The applied filter
     * is echoed as `symbols` so the page labels what it shows rather than
     * claiming the whole account.
     *
     * `exclude_symbols` (2026-11-25) does the opposite: the TRADES of those
     * markets are left out, everything else stays, so a coin added later
     * still appears. The landing page uses it to leave out coins the master
     * no longer trades (the user's call); it is echoed as
     * `excluded_symbols`, and the page must say that it leaves them out.
     *
     * `recent_closes` (2026-11-25) lists the latest closes in scope, newest
     * first — the landing page's "latest closed trades" strip. Each one's
     * `pct` is that close's own %: its P&L after fees over the balance it was
     * sized on — the basis the Telegram channel's exit message uses.
     *
     * Always 200. `available: false` means there is nothing to publish yet
     * (no master account, or no closed trades in scope) — the landing page
     * renders its empty state rather than inventing numbers.
     */
    public function trackRecord(Request $request): JsonResponse
    {
        return response()->json($this->publicRecord(null, $request));
    }

    /**
     * GET /api/public/track-record/{exchange}[?symbols=…]
     * The same record restricted to one exchange's accounts, capital and
     * trades. The Telegram recaps read this, one message per exchange, so the
     * channel that labels every entry `LTCUSDT · Binance` recaps the same way.
     * The route's whereIn keeps unknown names out of here. The recaps send no
     * `symbols`: the channel announces every asset's entries and exits, so its
     * recap covers every asset.
     */
    public function trackRecordForExchange(Request $request, string $exchange): JsonResponse
    {
        return response()->json($this->publicRecord($exchange, $request));
    }

    /**
     * The record for an anonymous caller, with its filters reduced to coins
     * the master has actually traded before they reach the cache.
     *
     * The filters are part of the cache key, and until 2026-12-19 any ticker
     * shaped like one made a new key and a full recompute — a stranger could
     * mint keys without end. A coin never traded cannot change the answer:
     * excluding it changes nothing, and asking for it alone is the empty
     * record, answered here without computing or storing anything.
     */
    private function publicRecord(?string $exchange, Request $request): array
    {
        $asked = $this->symbolsFilter($request);
        $excludeAsked = $this->excludeFilter($request);
        if (! $asked && ! $excludeAsked) {
            return $this->cached($exchange, [], []);
        }

        $known = $this->tradedSymbols();
        $symbols = array_values(array_intersect($asked, $known));
        $exclude = array_values(array_intersect($excludeAsked, $known));

        $record = $asked && ! $symbols
            ? $this->unavailable($exchange, $asked, $exclude)
            : $this->cached($exchange, $symbols, $exclude);

        // The echo says what was ASKED, as it always has: the page reads it
        // to know its filter was understood. Only the cache key was reduced.
        foreach (['symbols' => $asked, 'excluded_symbols' => $excludeAsked] as $key => $value) {
            if (array_key_exists($key, $record)) {
                $record[$key] = $value;
            }
        }

        return $record;
    }

    /**
     * Every coin the master has a closed real-money trade on, any venue, as
     * symbolKey()s. Cached like the record itself.
     *
     * @return list<string>
     */
    private function tradedSymbols(): array
    {
        return Cache::remember(self::CACHE_KEY.'.traded-symbols', self::CACHE_TTL_SECONDS, function (): array {
            $master = UserCredential::where('type', 'master')->first();
            if (! $master) {
                return [];
            }

            $keys = [];
            foreach (ExchangeSchema::supported() as $name) {
                $schema = ExchangeSchema::for($name);
                $apiKeys = DB::table($schema->accountsTable)
                    ->where('uni_id', $master->uni_id)
                    ->where('demo', 0)
                    ->where('is_sandbox', 0)
                    ->pluck('api_key')
                    ->all();
                if ($apiKeys === []) {
                    continue;
                }
                foreach (DB::table($schema->pastPositions)->whereIn('api_key', $apiKeys)->distinct()->pluck('symbol') as $symbol) {
                    $key = self::symbolKey((string) $symbol);
                    if ($key !== '') {
                        $keys[$key] = true;
                    }
                }
            }
            $symbols = array_keys($keys);
            sort($symbols);

            return $symbols;
        });
    }

    /**
     * The same payload as GET /api/public/track-record (pooled, every asset),
     * for in-process readers that must publish exactly what the site and the
     * Telegram recaps publish — Admin → Creatives' AI writer quotes its
     * figures from here (App\Services\Creatives\CreativeFacts). Same cache,
     * same computation, so the three can never disagree. Public figures only,
     * by construction: it is the payload the whole internet already reads.
     */
    public function record(): array
    {
        return $this->cached(null, []);
    }

    /**
     * {@see record()} narrowed the way the public routes narrow it: one
     * exchange's slice (`/track-record/{exchange}`; null = every exchange
     * pooled) and/or some markets (`?symbols=`, any venue spelling). The
     * chat agent's get_week_results reads it to quote one exchange or one
     * coin. Same cache key, same computation, so a figure it quotes is the
     * figure those routes publish. An exchange we do not support answers the
     * empty record rather than a pooled one it did not ask for.
     *
     * @param  list<string>  $symbols
     */
    public function recordFor(?string $exchange, array $symbols = []): array
    {
        $keys = [];
        foreach ($symbols as $symbol) {
            $key = self::symbolKey((string) $symbol);
            if ($key !== '' && preg_match('/^[A-Z0-9]{3,20}$/', $key)) {
                $keys[$key] = true;
            }
        }
        $keys = array_keys($keys);
        sort($keys);
        $keys = array_slice($keys, 0, self::MAX_SYMBOLS);

        if ($exchange !== null && ! in_array($exchange, ExchangeSchema::supported(), true)) {
            return $this->unavailable($exchange, $keys);
        }

        return $this->cached($exchange, $keys);
    }

    /**
     * @param  list<string>  $symbols  normalized, sorted, deduplicated
     */
    private function cached(?string $exchange, array $symbols, array $exclude = []): array
    {
        $key = self::CACHE_KEY.'.'.($exchange ?? self::ALL_EXCHANGES)
            .($symbols ? '.'.implode('+', $symbols) : '')
            .($exclude ? '.-'.implode('+', $exclude) : '');

        return Cache::remember($key, self::CACHE_TTL_SECONDS, fn () => $this->compute($exchange, $symbols, $exclude));
    }

    /**
     * The `symbols` query as a canonical list: each name reduced to its
     * {@see symbolKey}, shape-checked, deduplicated, sorted, capped. Anything
     * that does not look like a ticker is dropped rather than rejected — a
     * public route answers 200 with the record it CAN publish.
     *
     * @return list<string>
     */
    private function symbolsFilter(Request $request): array
    {
        return $this->tickerList((string) $request->query('symbols', ''));
    }

    /**
     * `exclude_symbols`, parsed exactly like `symbols` (same shape check,
     * same cap — it is part of the cache key too).
     *
     * @return list<string>
     */
    private function excludeFilter(Request $request): array
    {
        return $this->tickerList((string) $request->query('exclude_symbols', ''));
    }

    /**
     * A comma-separated query value as canonical tickers.
     *
     * @return list<string>
     */
    private function tickerList(string $raw): array
    {
        $keys = [];
        foreach (explode(',', $raw) as $part) {
            $key = self::symbolKey($part);
            if ($key !== '' && preg_match('/^[A-Z0-9]{3,20}$/', $key)) {
                $keys[$key] = true;
            }
        }
        $symbols = array_keys($keys);
        sort($symbols);

        return array_slice($symbols, 0, self::MAX_SYMBOLS);
    }

    /**
     * One name for one market across venues: Binance stores `LTCUSDT`, MEXC
     * `LTC_USDT`. Stripping punctuation and case lets a single filter match
     * the same market wherever the master trades it.
     */
    public static function symbolKey(string $symbol): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $symbol));
    }

    /**
     * Percentage track record of the master account — {@see ReturnCalculator},
     * the one computation every % on the platform uses (2026-12-01).
     *
     * Each trade's % is its P&L over the balance the bot sized it on (else the
     * balance its account started that UTC day with); a day's % is its trades'
     * % added; the total and the cumulative curve are the days ADDED. So the
     * home page, the Telegram recaps, the master's P&L calendar and Admin →
     * Monthly earnings show one figure for one day, month or year.
     *
     * Until that day this walked its own pooled capital in Asia/Manila days,
     * charted `roc` (P&L over all money ever committed) and compounded the
     * days; the whole history was restated on the new method by decision.
     * Telegram posts already sent are never edited.
     *
     * Scoped by API KEY, not by uni_id: the master's uni_id can also own a
     * TESTNET account (demo=1) and invoice-sandbox scratch accounts, whose
     * trades are play money and must never be published as a verified record.
     * Soft-deleted real accounts are kept — a rotated key still traded real
     * money, and dropping it would rewrite history every time a key changes.
     * Several accounts in view (the pooled record) count by the money each
     * held that day.
     */
    private function compute(?string $exchange, array $symbols = [], array $exclude = []): array
    {
        $master = UserCredential::where('type', 'master')->first();

        if (! $master) {
            return $this->unavailable($exchange, $symbols, $exclude);
        }

        $exchanges = $exchange === null ? ExchangeSchema::supported() : [$exchange];

        $contributing = [];   // exchanges on which the master has a real account
        $accounts = collect();
        $trades = collect();
        $transactions = collect();
        foreach ($exchanges as $name) {
            $schema = ExchangeSchema::for($name);
            $rows = DB::table($schema->accountsTable)
                ->where('uni_id', $master->uni_id)
                ->where('demo', 0)
                ->where('is_sandbox', 0)
                ->get(['api_key', 'initial_deposit', 'created_at', 'deleted_at']);
            if ($rows->isEmpty()) {
                continue;
            }
            $contributing[] = $name;
            $stamp = fn ($row) => $row->exchange = $name;
            $accounts = $accounts->concat($rows->each($stamp));
            $apiKeys = $rows->pluck('api_key')->all();
            $trades = $trades->concat(
                DB::table($schema->pastPositions)
                    ->whereIn('api_key', $apiKeys)
                    ->get([
                        'api_key', 'realized_pnl', 'exchange_fee', 'entry_balance', 'closed_at',
                        'symbol', 'increments_closed', 'exit_price', 'position_amt',
                        // For `recent_closes`: the direction, read as TradeSide does.
                        'position_side', 'side',
                    ])
                    ->each($stamp)
            );
            $transactions = $transactions->concat(
                DB::table($schema->transactions)
                    ->whereIn('api_key', $apiKeys)
                    ->get(UserStatsService::FLOW_COLUMNS)
                    ->each($stamp)
            );
        }

        // The filters narrow what is MEASURED; the money is every trade's.
        $keep = function ($t) use ($symbols, $exclude): bool {
            $key = self::symbolKey((string) $t->symbol);

            return (! $symbols || in_array($key, $symbols, true))
                && ! ($exclude && in_array($key, $exclude, true));
        };

        $trades = UserStatsService::withFeeBasis($trades->sortBy('closed_at')->values());
        $kept = $trades->filter($keep)->values();
        if (! $contributing || $kept->isEmpty()) {
            return $this->unavailable($exchange, $symbols, $exclude);
        }

        $days = ReturnCalculator::days($trades, $transactions, $accounts, $keep);

        // A "trade" is an entry-sized INCREMENT, not a row (settled 2026-09-23):
        // Binance merges a stacked position into one close, and the channel
        // announced each entry, so the count follows `Increments Closed (n/cap)`.
        // NULL = not recorded and counts as one.
        $byDay = $kept->groupBy(fn ($t) => ReturnCalculator::day($t->closed_at));

        $cumulative = 0.0;
        $series = [];
        $dayPercents = [];
        foreach ($days as $day => $d) {
            if ($d['pct'] === null) {
                continue; // no balance on record that day: nothing honest to publish
            }
            $cumulative += $d['pct'];
            $dayPercents[] = $d['pct'];
            $series[] = [
                'date' => $day,
                'pct' => $d['pct'],
                // The days ADDED so far — what the cumulative chart draws and
                // where the headline total ends.
                'cumulative' => round($cumulative, 2),
                'trades' => (int) $byDay[$day]->sum(fn ($t) => max(1, (int) $t->increments_closed)),
                'assets' => $this->rankAssets($byDay[$day]),
            ];
        }

        if (! $series) {  // trades exist but no balance was ever recorded
            return $this->unavailable($exchange, $symbols, $exclude);
        }

        // --- Headline stats ---------------------------------------------------
        $wins = array_values(array_filter($dayPercents, fn ($p) => $p > 0));
        $losses = array_values(array_filter($dayPercents, fn ($p) => $p < 0));
        $tradingDays = count($dayPercents);

        $mean = fn (array $values) => $values ? array_sum($values) / count($values) : null;
        $round = fn (?float $value, int $precision = 2) => $value === null ? null : round($value, $precision);

        return [
            'success' => true,
            'available' => true,
            'exchange' => $exchange ?? self::ALL_EXCHANGES,
            // Which exchanges the figures are drawn from — names only, never
            // how many accounts. On the pooled record this is what tells a
            // reader "Binance only, so far".
            'exchanges' => $contributing,
            // The ticker filter applied, canonical form; [] is the whole
            // account. A ticker is already public on every announced entry.
            'symbols' => $symbols,
            // Markets left OUT (`exclude_symbols`), canonical; [] = none.
            'excluded_symbols' => $exclude,
            'timezone' => self::TIMEZONE,
            'method' => 'daily_added',
            'stats' => [
                // Every published day ADDED: the headline and the end of the
                // cumulative curve.
                'total_pnl_pct' => round($cumulative, 2),
                'win_rate' => $tradingDays ? round(count($wins) / $tradingDays * 100, 1) : null,
                // Only trades on PUBLISHED days. The page reads this as
                // "verified from N closed trades over M trading days", so a
                // trade on a day with no balance on record does not belong in it.
                'trades' => array_sum(array_column($series, 'trades')),
                'avg_daily_pct' => $round($mean($dayPercents)),
                'avg_win_pct' => $round($mean($wins)),
                'avg_loss_pct' => $round($mean($losses)),
                'trading_days' => $tradingDays,
                'winning_days' => count($wins),
                'losing_days' => count($losses),
                'first_trade_at' => $series[0]['date'],
                'last_trade_at' => $series[count($series) - 1]['date'],
            ],
            'series' => $series,
            'recent_closes' => $this->recentCloses($kept),
        ];
    }

    /**
     * The latest closes in scope, newest first, each with its OWN % — its P&L
     * after fees over the balance it was sized on, the figure the Telegram
     * channel's exit message posts. A close whose P&L is not recorded yet (the
     * webhook writes the row before the venue indexes the fill) is left out
     * rather than shown as 0.00%; the poller backfills it within minutes.
     *
     * Percentages, a ticker, a direction and a time only — the same privacy
     * rule as the rest of the payload, and all of it already posted by the
     * public channel on the exit message.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $trades  sorted by closed_at, oldest first, stamped by ReturnCalculator
     * @return list<array<string, mixed>>
     */
    private function recentCloses($trades): array
    {
        $out = [];
        foreach ($trades->reverse() as $trade) {
            if (($trade->trade_pct ?? null) === null) {
                continue;
            }
            $out[] = [
                'closed_at' => Carbon::parse((string) $trade->closed_at, 'UTC')->toIso8601ZuluString(),
                'date' => ReturnCalculator::day($trade->closed_at),
                'symbol' => (string) $trade->symbol,
                'side' => TradeSide::closed($trade->position_side, $trade->side),
                'exchange' => (string) $trade->exchange,
                'pct' => round((float) $trade->trade_pct, 3),
                // Entry-sized increments the close took off, as `trades` counts them.
                'trades' => max(1, (int) $trade->increments_closed),
            ];
            if (count($out) >= self::RECENT_CLOSES) {
                break;
            }
        }

        return $out;
    }

    /**
     * One day's assets, best first: each symbol's share of the day's % (its
     * trades' `day_share`, ReturnCalculator), so the shares add up to the
     * day's return (rounding aside) — on one day and across any number of
     * days. Percentages and trade counts only.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $trades  one day's kept trades
     * @return list<array{symbol: string, pct: float, trades: int}>
     */
    private function rankAssets($trades): array
    {
        $ranked = [];
        foreach ($trades->groupBy(fn ($t) => (string) $t->symbol) as $symbol => $rows) {
            $share = (float) $rows->sum(fn ($t) => (float) ($t->day_share ?? 0.0));
            $ranked[] = [
                'symbol' => (string) $symbol,
                'pct' => round($share, 3),
                'trades' => (int) $rows->sum(fn ($t) => max(1, (int) $t->increments_closed)),
                '_share' => $share,
            ];
        }
        usort($ranked, fn ($a, $b) => ($b['_share'] <=> $a['_share']) ?: strcmp($a['symbol'], $b['symbol']));

        return array_map(fn ($row) => [
            'symbol' => $row['symbol'],
            'pct' => $row['pct'],
            'trades' => $row['trades'],
        ], $ranked);
    }

    /** Nothing to publish yet — a shape the landing page can render safely. */
    private function unavailable(?string $exchange, array $symbols = [], array $exclude = []): array
    {
        return [
            'success' => true,
            'available' => false,
            'exchange' => $exchange ?? self::ALL_EXCHANGES,
            'exchanges' => [],
            'symbols' => $symbols,
            'excluded_symbols' => $exclude,
            'timezone' => self::TIMEZONE,
            'method' => 'daily_added',
            'stats' => null,
            'series' => [],
            'recent_closes' => [],
        ];
    }
}
