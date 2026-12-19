<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Covers GET /api/public/track-record — the unauthenticated landing-page feed.
 *
 * The load-bearing assertion is the privacy one: this endpoint must never leak
 * a balance, a USD amount, an account name or a uni_id, because anyone on the
 * internet can read it.
 */
class PublicTrackRecordTest extends EngineTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();  // the endpoint caches for 5 minutes
    }

    /** The master's real account key — what the record is scoped to. */
    private const KEY = 'test-api-key';

    /**
     * A master user plus one REAL binance_accounts row keyed {@see self::KEY}.
     * `initial_deposit` is 0 by default so these fixtures keep measuring
     * against their explicit deposit rows; the seeding of capital from
     * `initial_deposit` gets its own test below.
     */
    private function makeMaster(array $accountOverrides = []): string
    {
        $uniId = $this->makeUser(['type' => 'master']);
        $this->makeAccount($uniId, array_merge([
            'api_key' => self::KEY,
            'initial_deposit' => 0,
        ], $accountOverrides));

        return $uniId;
    }

    private function makeTrade(string $uniId, string $closedAt, float $pnl, string $apiKey = self::KEY, string $symbol = 'BTCUSDT', ?int $increments = null): void
    {
        DB::table('binance_pastpositions')->insert([
            'uni_id' => $uniId,
            'api_key' => $apiKey,
            'symbol' => $symbol,
            'position_side' => 'LONG',
            'position_amt' => 0.01,
            'increments_closed' => $increments,
            'entry_price' => 100000,
            'exit_price' => 101000,
            'realized_pnl' => $pnl,
            // Fee KNOWN and already taken out, so the capital walk has nothing
            // to correct and every expectation below is the plain arithmetic.
            // `makeGrossTrade` is the opposite case.
            'exchange_fee' => 0.0,
            'side' => 'BUY',
            'closed_at' => $closedAt,
        ]);
    }

    /** A pre-cutoff row: P&L stored GROSS, `exchange_fee` NULL. */
    private function makeGrossTrade(
        string $uniId, string $closedAt, float $pnl, float $quantity, float $exitPrice,
    ): void {
        DB::table('binance_pastpositions')->insert([
            'uni_id' => $uniId,
            'api_key' => self::KEY,
            'symbol' => 'BTCUSDT',
            'position_side' => 'LONG',
            'position_amt' => $quantity,
            'entry_price' => $exitPrice,
            'exit_price' => $exitPrice,
            'realized_pnl' => $pnl,
            'exchange_fee' => null,
            'side' => 'BUY',
            'closed_at' => $closedAt,
        ]);
    }

    private function makeDeposit(string $uniId, string $at, float $amount, string $type = 'DEPOSIT', string $apiKey = self::KEY): void
    {
        DB::table('binance_transactions')->insert([
            'uni_id' => $uniId,
            'api_key' => $apiKey,
            'type' => $type,
            'amount' => $amount,
            'currency' => 'USDT',
            'created_at' => $at,
        ]);
    }

    /* ============ availability ============ */

    public function test_no_master_account_reports_unavailable_not_an_error(): void
    {
        $this->getJson('/api/public/track-record')
            ->assertOk()
            ->assertJson(['success' => true, 'available' => false, 'stats' => null, 'series' => []]);
    }

    public function test_master_without_closed_trades_reports_unavailable(): void
    {
        $uniId = $this->makeMaster();
        $this->makeDeposit($uniId, '2026-01-01 09:00:00', 1000);

        $this->getJson('/api/public/track-record')
            ->assertOk()
            ->assertJson(['available' => false]);
    }

    public function test_trades_before_any_deposit_are_skipped(): void
    {
        $uniId = $this->makeMaster();
        $this->makeTrade($uniId, '2026-01-05 12:00:00', 50);  // no capital yet

        $this->getJson('/api/public/track-record')
            ->assertOk()
            ->assertJson(['available' => false]);
    }

    /* ============ the maths ============ */

    public function test_daily_percentages_are_measured_against_that_day_capital(): void
    {
        $uniId = $this->makeMaster();
        $this->makeDeposit($uniId, '2026-01-01 09:00:00', 1000);
        $this->makeTrade($uniId, '2026-01-02 12:00:00', 100);   // +10% on 1000
        $this->makeTrade($uniId, '2026-01-03 12:00:00', -110);  // -10% on 1100
        $this->makeTrade($uniId, '2026-01-03 15:00:00', 55);    //  +5% on 1100 (same day)

        $body = $this->getJson('/api/public/track-record')->assertOk()->json();

        $this->assertTrue($body['available']);
        $this->assertEquals(
            // cumulative is the days ADDED (2026-12-01, one computation
            // everywhere): 10 − 5 = 5.
            [['date' => '2026-01-02', 'pct' => 10.0, 'cumulative' => 10.0, 'trades' => 1,
                'assets' => [['symbol' => 'BTCUSDT', 'pct' => 10.0, 'trades' => 1]]],
                ['date' => '2026-01-03', 'pct' => -5.0, 'cumulative' => 5.0, 'trades' => 2,
                    'assets' => [['symbol' => 'BTCUSDT', 'pct' => -5.0, 'trades' => 2]]]],
            $body['series'],
        );
        $this->assertEquals(5.0, $body['stats']['total_pnl_pct']);
        $this->assertArrayNotHasKey('return_on_capital_pct', $body['stats']);
        $this->assertSame('daily_added', $body['method']);
        $this->assertSame(3, $body['stats']['trades']);
        $this->assertSame(2, $body['stats']['trading_days']);
        $this->assertEquals(50.0, $body['stats']['win_rate']);      // 1 of 2 days
        $this->assertEquals(2.5, $body['stats']['avg_daily_pct']);  // (10 - 5) / 2
        $this->assertEquals(10.0, $body['stats']['avg_win_pct']);
        $this->assertEquals(-5.0, $body['stats']['avg_loss_pct']);
    }

    /**
     * Each day carries its own leaderboard: every symbol's share of that day's
     * return, best first, measured on the day's capital so the shares add up
     * to the day's `pct`. The order is per DAY — yesterday's winner is not
     * today's — which is what the Telegram daily recap ranks with medals.
     */
    public function test_each_day_ranks_its_assets_by_their_share_of_the_return(): void
    {
        $uniId = $this->makeMaster();
        $this->makeDeposit($uniId, '2026-01-01 09:00:00', 1000);
        $this->makeTrade($uniId, '2026-01-02 10:00:00', 50, self::KEY, 'LTCUSDT');   // +5% on 1000
        $this->makeTrade($uniId, '2026-01-02 11:00:00', -30, self::KEY, 'BTCUSDT');  // -3%
        $this->makeTrade($uniId, '2026-01-02 12:00:00', 30, self::KEY, 'LTCUSDT');   // +3% (LTC 8% in 2)
        $this->makeTrade($uniId, '2026-01-03 10:00:00', 105, self::KEY, 'BTCUSDT');  // +10% on 1050
        $this->makeTrade($uniId, '2026-01-03 11:00:00', -10.5, self::KEY, 'LTCUSDT'); // -1%

        $series = $this->getJson('/api/public/track-record')->assertOk()->json('series');

        $this->assertEquals(5.0, $series[0]['pct']);
        $this->assertEquals(
            [['symbol' => 'LTCUSDT', 'pct' => 8.0, 'trades' => 2],
                ['symbol' => 'BTCUSDT', 'pct' => -3.0, 'trades' => 1]],
            $series[0]['assets'],
        );
        $this->assertEquals(9.0, $series[1]['pct']);
        $this->assertEquals(
            [['symbol' => 'BTCUSDT', 'pct' => 10.0, 'trades' => 1],
                ['symbol' => 'LTCUSDT', 'pct' => -1.0, 'trades' => 1]],
            $series[1]['assets'],
        );
    }

    /**
     * Days are UTC days (2026-12-01), like every % on the platform — fixed in
     * code, so a box still carrying TRACK_RECORD_TIMEZONE=Asia/Manila cannot
     * cut the public record on other days than the calendar. Until then a
     * close at 20:00 UTC was the NEXT day here and the same day everywhere
     * else. The zone is published so the Telegram recaps slice the same days.
     */
    public function test_days_are_utc_days_whatever_the_config_says(): void
    {
        config(['services.track_record.timezone' => 'Asia/Manila']);
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        $this->makeTrade($uniId, '2026-01-02 12:00:00', 100);  // 20:00 Manila
        $this->makeTrade($uniId, '2026-01-02 20:00:00', 110);  // 04:00 Manila the next day

        $body = $this->getJson('/api/public/track-record')->assertOk()->json();

        $this->assertSame('UTC', $body['timezone']);
        $this->assertSame(['2026-01-02'], array_column($body['series'], 'date'));
        $this->assertEquals(21.0, $body['series'][0]['pct']);  // 100 + 110 on the 1000 the day started with
    }

    /**
     * A trade is an entry-sized INCREMENT, not a close order. Binance merges a
     * stacked position, so two announced entries come back as ONE row with
     * `increments_closed = 2` — counting rows published "1 trade" for a day the
     * channel had announced two, which is what the owner rejected on 09-23.
     * A row without the figure (history, poller rows) is at least one.
     */
    public function test_trade_counts_are_increments_closed_not_rows(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        $this->makeTrade($uniId, '2026-01-02 10:00:00', 30, self::KEY, 'LTCUSDT', 3);
        $this->makeTrade($uniId, '2026-01-02 11:00:00', 10, self::KEY, 'LTCUSDT', 1);
        $this->makeTrade($uniId, '2026-01-02 12:00:00', 10, self::KEY, 'BTCUSDT', null);

        $body = $this->getJson('/api/public/track-record')->assertOk()->json();

        $this->assertSame(5, $body['series'][0]['trades']);
        $this->assertSame(5, $body['stats']['trades']);
        $this->assertEquals(
            [['symbol' => 'LTCUSDT', 'pct' => 4.0, 'trades' => 4],
                ['symbol' => 'BTCUSDT', 'pct' => 1.0, 'trades' => 1]],
            $body['series'][0]['assets'],
        );
    }

    /**
     * A gross row's commission never came out of `realized_pnl` (the 09-11
     * decision), but the exchange did take it — so the CAPITAL the next day is
     * measured against must still pay it. Without this the walk compounds
     * money the account never had: on the live master it stood 1,103 above the
     * balance Binance reported, which made every published daily ~9% too small
     * and impossible to reconcile with the close the channel had announced.
     */
    public function test_a_gross_rows_commission_still_leaves_the_capital(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        // 1 unit at 100,000 = 100,000 notional -> 100.00 round trip at 0.05%/side.
        $this->makeGrossTrade($uniId, '2026-01-02 10:00:00', 100, 1.0, 100000);
        $this->makeGrossTrade($uniId, '2026-01-03 10:00:00', 100, 1.0, 100000);

        $series = $this->getJson('/api/public/track-record')->assertOk()->json('series');

        $this->assertEquals(10.0, $series[0]['pct']);          // 100 on 1000
        // Day two's capital is 1000 + 100 - 100 of fee, not 1100.
        $this->assertEquals(10.0, $series[1]['pct']);
    }

    /** A row whose fee is known and stored is already net — never charged twice. */
    public function test_a_net_rows_fee_is_not_taken_off_the_capital_again(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        $this->makeTrade($uniId, '2026-01-02 10:00:00', 100);   // exchange_fee = 0.0
        $this->makeTrade($uniId, '2026-01-03 10:00:00', 110);

        $series = $this->getJson('/api/public/track-record')->assertOk()->json('series');

        $this->assertEquals(10.0, $series[0]['pct']);
        $this->assertEquals(10.0, $series[1]['pct']);           // 110 on 1100
    }

    public function test_a_mid_history_deposit_does_not_rewrite_earlier_days(): void
    {
        $uniId = $this->makeMaster();
        $this->makeDeposit($uniId, '2026-01-01 09:00:00', 1000);
        $this->makeTrade($uniId, '2026-01-02 12:00:00', 100);   // +10% on 1000
        $this->makeDeposit($uniId, '2026-01-03 09:00:00', 8900);
        $this->makeTrade($uniId, '2026-01-04 12:00:00', 1000);  // +10% on 10,000

        $body = $this->getJson('/api/public/track-record')->assertOk()->json();

        $this->assertEquals(10.0, $body['series'][0]['pct']);   // unchanged by the top-up
        $this->assertEquals(10.0, $body['series'][1]['pct']);
        $this->assertEquals(20.0, $body['stats']['total_pnl_pct']);  // 10 + 10
    }

    /**
     * Dima's rule (2026-12-01): money taken out makes later trades smaller in
     * dollars and never moves a %. 10% before the withdrawal and 10% after it
     * is 20%, whatever is left in the account.
     */
    public function test_a_withdrawal_never_moves_the_percent(): void
    {
        $uniId = $this->makeMaster();
        $this->makeDeposit($uniId, '2026-01-01 09:00:00', 1000);
        $this->makeTrade($uniId, '2026-01-02 12:00:00', 100);   // +10% on 1000
        $this->makeDeposit($uniId, '2026-01-03 09:00:00', 500, 'WITHDRAWAL');
        $this->makeTrade($uniId, '2026-01-04 12:00:00', 60);    // +10% on the 600 left

        $body = $this->getJson('/api/public/track-record')->assertOk()->json();

        $this->assertEquals([10.0, 10.0], array_column($body['series'], 'pct'));
        $this->assertEquals(20.0, $body['stats']['total_pnl_pct']);
    }

    /**
     * A withdrawal lands AFTER that day's trades: they were sized on the money
     * still in the account (the calendar's rule since 2026-11-11, now the
     * public record's too).
     */
    public function test_a_withdrawal_counts_after_that_days_trades(): void
    {
        $uniId = $this->makeMaster();
        $this->makeDeposit($uniId, '2026-01-01 09:00:00', 1000);
        $this->makeDeposit($uniId, '2026-01-02 09:00:00', 500, 'WITHDRAWAL');
        $this->makeTrade($uniId, '2026-01-02 12:00:00', 50);  // +5% on the 1000 it was sized on

        $body = $this->getJson('/api/public/track-record')->assertOk()->json();

        $this->assertEquals(5.0, $body['series'][0]['pct']);
    }

    public function test_losing_only_history_reports_null_average_win(): void
    {
        $uniId = $this->makeMaster();
        $this->makeDeposit($uniId, '2026-01-01 09:00:00', 1000);
        $this->makeTrade($uniId, '2026-01-02 12:00:00', -100);

        $stats = $this->getJson('/api/public/track-record')->assertOk()->json('stats');

        $this->assertNull($stats['avg_win_pct']);
        $this->assertEquals(-10.0, $stats['avg_loss_pct']);
        $this->assertEquals(0.0, $stats['win_rate']);
    }

    /**
     * The live-master regression: an account funded BEFORE it was connected has
     * no transaction rows at all, so `initial_deposit` is the only record of its
     * capital. Starting the walk at zero divided day one's P&L by whatever
     * pennies preceded it and published a −980% track record against a real
     * +46%.
     */
    public function test_initial_deposit_is_the_capital_base_when_no_transfers_were_polled(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        $this->makeTrade($uniId, '2026-01-02 12:00:00', 0.5);   // +0.05% on 1000
        $this->makeTrade($uniId, '2026-01-03 12:00:00', 100);   // +10% on 1000.50

        $body = $this->getJson('/api/public/track-record')->assertOk()->json();

        $this->assertEquals(0.05, $body['series'][0]['pct']);
        $this->assertEquals(10.0, $body['series'][1]['pct']);  // 100 / 1000.50 = 9.995, 2 dp
        $this->assertEquals(10.05, $body['stats']['total_pnl_pct']);
    }

    /**
     * The total is the days ADDED (2026-12-01): three +10% days are +30%,
     * the figure the calendar, the dashboard and the Telegram recaps show for
     * the same days. (It was compounded until then: +33.1%.)
     */
    public function test_total_is_the_days_added(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        $this->makeTrade($uniId, '2026-01-02 12:00:00', 100);  // +10% on 1000
        $this->makeTrade($uniId, '2026-01-03 12:00:00', 110);  // +10% on 1100
        $this->makeTrade($uniId, '2026-01-04 12:00:00', 121);  // +10% on 1210

        $body = $this->getJson('/api/public/track-record')->assertOk()->json();

        $this->assertEquals(30.0, $body['stats']['total_pnl_pct']);
        $this->assertEquals(30.0, $body['series'][2]['cumulative']);
        $this->assertEquals(10.0, $body['stats']['avg_daily_pct']);
    }

    /**
     * A testnet account trades play money and a sandbox account trades figures
     * an admin invented. Both can live under the master's uni_id, which is why
     * the record is scoped by API KEY rather than by user.
     */
    public function test_testnet_and_sandbox_accounts_are_not_published(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        $this->makeTrade($uniId, '2026-01-02 12:00:00', 100);   // +10%, real

        $this->makeAccount($uniId, ['api_key' => 'demo-key', 'demo' => 1, 'initial_deposit' => 5000]);
        $this->makeDeposit($uniId, '2026-01-01 09:00:00', 5000, 'DEPOSIT', 'demo-key');
        $this->makeTrade($uniId, '2026-01-02 13:00:00', -900, 'demo-key');

        $this->makeAccount($uniId, ['api_key' => 'SBXINV-key', 'is_sandbox' => 1, 'initial_deposit' => 200]);
        $this->makeTrade($uniId, '2026-01-02 14:00:00', 400, 'SBXINV-key');

        $body = $this->getJson('/api/public/track-record')->assertOk()->json();

        $this->assertSame(1, $body['stats']['trades']);
        $this->assertEquals(10.0, $body['stats']['total_pnl_pct']);
    }

    /** A rotated key still traded real money — its history stays in the record. */
    public function test_a_disconnected_real_account_is_still_counted(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000, 'deleted_at' => '2026-02-01 00:00:00']);
        $this->makeTrade($uniId, '2026-01-02 12:00:00', 100);

        $body = $this->getJson('/api/public/track-record')->assertOk()->json();

        $this->assertEquals(10.0, $body['stats']['total_pnl_pct']);
    }

    /**
     * Two real accounts are one portfolio: their opening capital adds up and a
     * day's return is the pair's P&L over the pair's capital.
     */
    public function test_multiple_real_accounts_are_measured_as_one_portfolio(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 600]);
        $this->makeAccount($uniId, ['api_key' => 'second-key', 'initial_deposit' => 400]);
        $this->makeTrade($uniId, '2026-01-02 12:00:00', 60);
        $this->makeTrade($uniId, '2026-01-02 13:00:00', 40, 'second-key');

        $body = $this->getJson('/api/public/track-record')->assertOk()->json();

        $this->assertEquals(10.0, $body['series'][0]['pct']);  // 100 / 1000
        $this->assertSame(2, $body['series'][0]['trades']);
    }

    /* ============ symbol filter ============ */

    /**
     * `?symbols=` narrows the TRADES, never the capital: every position is
     * backed by the whole account, so a filtered day is that strategy's P&L
     * over all the capital it had. The landing page shows LTC/USDT alone this
     * way and labels it from the echoed `symbols`.
     */
    public function test_symbols_filter_narrows_trades_but_not_capital(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        $this->makeTrade($uniId, '2026-01-02 10:00:00', 50, self::KEY, 'LTCUSDT');   // +5% on 1000
        $this->makeTrade($uniId, '2026-01-02 11:00:00', -30, self::KEY, 'BTCUSDT');
        $this->makeTrade($uniId, '2026-01-03 10:00:00', -20, self::KEY, 'BTCUSDT');  // a BTC-only day

        $body = $this->getJson('/api/public/track-record?symbols=LTCUSDT')->assertOk()->json();

        $this->assertSame(['LTCUSDT'], $body['symbols']);
        $this->assertCount(1, $body['series']);  // the BTC-only day is not a trading day here
        $this->assertEquals(5.0, $body['series'][0]['pct']);
        $this->assertSame(1, $body['series'][0]['trades']);
        $this->assertEquals([['symbol' => 'LTCUSDT', 'pct' => 5.0, 'trades' => 1]], $body['series'][0]['assets']);
        $this->assertEquals(5.0, $body['stats']['total_pnl_pct']);
        $this->assertSame(1, $body['stats']['trades']);

        // The unfiltered record is untouched — and separately cached.
        $all = $this->getJson('/api/public/track-record')->assertOk()->json();
        $this->assertSame([], $all['symbols']);
        $this->assertSame(3, $all['stats']['trades']);
    }

    /** One market, two spellings: Binance `LTCUSDT`, MEXC `LTC_USDT`. */
    public function test_symbols_filter_matches_the_same_market_across_venue_spellings(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        $this->makeMexcAccount($uniId, 1000);
        $this->makeTrade($uniId, '2026-01-02 10:00:00', 100, self::KEY, 'LTCUSDT');
        $this->makeTrade($uniId, '2026-01-02 11:00:00', 999, self::KEY, 'BTCUSDT');
        $this->makeMexcTrade($uniId, '2026-01-02 12:00:00', 100);  // LTC_USDT

        $body = $this->getJson('/api/public/track-record?symbols=ltc_usdt')->assertOk()->json();

        $this->assertSame(['LTCUSDT'], $body['symbols']);
        $this->assertEquals(10.0, $body['series'][0]['pct']);  // 200 on 2000, BTC left out
        $this->assertSame(2, $body['series'][0]['trades']);
    }

    public function test_symbols_filter_with_nothing_in_scope_is_unavailable_not_zeros(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        $this->makeTrade($uniId, '2026-01-02 10:00:00', 50, self::KEY, 'BTCUSDT');

        $this->getJson('/api/public/track-record?symbols=DOGEUSDT')->assertOk()
            ->assertJson(['available' => false, 'symbols' => ['DOGEUSDT'], 'series' => []]);
    }

    /** A public route answers with what it can publish; junk is dropped, not 4xx'd. */
    public function test_symbols_filter_drops_anything_that_is_not_a_ticker_and_caps_the_list(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        $this->makeTrade($uniId, '2026-01-02 10:00:00', 50, self::KEY, 'LTCUSDT');

        // Punctuation-only, too short, too long, and a duplicate in another
        // case — everything but one canonical LTCUSDT survives.
        $body = $this->getJson('/api/public/track-record?symbols=<!>,ltcusdt,LTCUSDT,x,'.str_repeat('A', 30))
            ->assertOk()->json();
        $this->assertSame(['LTCUSDT'], $body['symbols']);
        $this->assertEquals(5.0, $body['series'][0]['pct']);

        $many = implode(',', ['AAAUSDT', 'BBBUSDT', 'CCCUSDT', 'DDDUSDT', 'EEEUSDT', 'LTCUSDT']);
        $capped = $this->getJson('/api/public/track-record?symbols='.$many)->assertOk()->json();
        $this->assertCount(5, $capped['symbols']);
        $this->assertNotContains('LTCUSDT', $capped['symbols']);  // sorted, then capped
    }

    /* ============ privacy ============ */

    public function test_needs_no_token_and_leaks_no_amounts_or_identity(): void
    {
        $uniId = $this->makeMaster(['name' => 'Master Live', 'balance' => 12345.67]);
        DB::table('user_credentials')->where('uni_id', $uniId)
            ->update(['name' => 'Master Trader', 'email' => 'master@example.com']);
        $this->makeDeposit($uniId, '2026-01-01 09:00:00', 1000);
        $this->makeTrade($uniId, '2026-01-02 12:00:00', 100);

        $response = $this->getJson('/api/public/track-record')->assertOk();
        // A vacuous pass would be the worst outcome here — an empty payload
        // leaks nothing either. Assert there IS a record before frisking it.
        $response->assertJson(['available' => true]);
        $raw = $response->content();

        foreach (['12345', 'Master Live', 'Master Trader', 'master@example.com', $uniId,
            'balance', 'realized_pnl', 'api_key', 'equity'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw, "leaked: {$secret}");
        }
    }

    /* ============ recent closes ============ */

    /** One closed trade on the master's Binance key, direction as stored. */
    private function makeClose(
        string $uniId, string $closedAt, ?float $pnl, string $positionSide = 'LONG',
        string $symbol = 'LTCUSDT', ?int $increments = null,
    ): void {
        DB::table('binance_pastpositions')->insert([
            'uni_id' => $uniId,
            'api_key' => self::KEY,
            'symbol' => $symbol,
            'position_side' => $positionSide,
            'position_amt' => 1,
            'increments_closed' => $increments,
            'entry_price' => 100,
            'exit_price' => 101,
            'realized_pnl' => $pnl,
            'exchange_fee' => $pnl === null ? null : 0.0,
            // The ORDER that closed it — the opposite of the direction.
            'side' => $positionSide === 'SHORT' ? 'BUY' : 'SELL',
            'closed_at' => $closedAt,
        ]);
    }

    /**
     * The landing strip: newest first, each close's P&L over the capital its
     * day started with — the share rankAssets gives, one close at a time.
     */
    public function test_recent_closes_list_the_latest_closes_newest_first_on_that_days_capital(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        $this->makeClose($uniId, '2026-01-02 03:00:00', 100);                    // 10% of 1000
        $this->makeClose($uniId, '2026-01-03 03:00:00', -11, 'SHORT', 'LTCUSDT', 2);  // day 2 starts on 1100
        $this->makeClose($uniId, '2026-01-03 05:00:00', 22);

        $recent = $this->getJson('/api/public/track-record')->assertOk()->json('recent_closes');

        $this->assertCount(3, $recent);
        $this->assertSame('2026-01-03T05:00:00Z', $recent[0]['closed_at']);
        $this->assertEquals(2.0, $recent[0]['pct']);    // 22 on 1100
        $this->assertSame('LONG', $recent[0]['side']);
        $this->assertEquals(-1.0, $recent[1]['pct']);   // -11 on 1100
        $this->assertSame('SHORT', $recent[1]['side']);
        $this->assertSame(2, $recent[1]['trades']);     // increments, as `trades` counts them
        $this->assertEquals(10.0, $recent[2]['pct']);
        $this->assertSame('binance', $recent[0]['exchange']);
        $this->assertSame('LTCUSDT', $recent[0]['symbol']);
    }

    public function test_recent_closes_are_capped_and_skip_a_close_with_no_pnl_yet(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        foreach (range(2, 8) as $day) {
            $this->makeClose($uniId, sprintf('2026-01-%02d 03:00:00', $day), 10);
        }
        // The webhook writes the row before the venue indexes the fill: no
        // P&L yet. It must not be published as a 0.00% close.
        $this->makeClose($uniId, '2026-01-09 03:00:00', null);

        $recent = $this->getJson('/api/public/track-record')->assertOk()->json('recent_closes');

        $this->assertCount(\App\Http\Controllers\PublicStatsController::RECENT_CLOSES, $recent);
        $this->assertSame('2026-01-08T03:00:00Z', $recent[0]['closed_at']);
    }

    public function test_recent_closes_follow_the_symbols_filter(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        $this->makeClose($uniId, '2026-01-02 03:00:00', 10, 'LONG', 'LTCUSDT');
        $this->makeClose($uniId, '2026-01-02 05:00:00', 10, 'LONG', 'BTCUSDT');

        $recent = $this->getJson('/api/public/track-record?symbols=LTCUSDT')->assertOk()->json('recent_closes');

        $this->assertSame(['LTCUSDT'], array_column($recent, 'symbol'));
    }

    /**
     * The landing page hides coins the master no longer trades: their trades
     * leave what is MEASURED (series, stats, latest closes) but not the money
     * — the account really held what their losses left, so every shown day
     * is measured on that. The list is echoed so the page can say it leaves
     * them out.
     */
    public function test_exclude_symbols_drops_those_trades_but_not_the_capital(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        $this->makeClose($uniId, '2026-01-02 03:00:00', -200, 'LONG', 'BTCUSDT');   // the excluded loser
        $this->makeClose($uniId, '2026-01-03 03:00:00', 40, 'LONG', 'LTCUSDT');

        $body = $this->getJson('/api/public/track-record?exclude_symbols=BTCUSDT,algo_usdt')->assertOk()->json();

        $this->assertSame(['ALGOUSDT', 'BTCUSDT'], $body['excluded_symbols']);
        $this->assertSame([], $body['symbols']);
        $this->assertCount(1, $body['series']);
        $this->assertSame('2026-01-03', $body['series'][0]['date']);
        // The BTC loss is out of the record but the account really held the
        // 800 it left: +40 on 800 is 5%, the day and the close alike.
        $this->assertEquals(5.0, $body['series'][0]['pct']);
        $this->assertSame(1, $body['stats']['trades']);
        $this->assertSame(['LTCUSDT'], array_column($body['recent_closes'], 'symbol'));
        $this->assertEquals(5.0, $body['recent_closes'][0]['pct']);
    }

    public function test_no_exclusion_is_the_whole_record_and_echoes_nothing(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        $this->makeClose($uniId, '2026-01-02 03:00:00', 10, 'LONG', 'BTCUSDT');
        $this->makeClose($uniId, '2026-01-03 03:00:00', 10, 'LONG', 'LTCUSDT');

        $body = $this->getJson('/api/public/track-record')->assertOk()->json();

        $this->assertSame([], $body['excluded_symbols']);
        $this->assertSame(2, $body['stats']['trades']);
    }

    public function test_nothing_to_publish_lists_no_recent_closes(): void
    {
        $this->getJson('/api/public/track-record')->assertOk()
            ->assertJson(['available' => false, 'recent_closes' => []]);
    }

    /* ============ per exchange ============ */

    private function makeMexcAccount(string $uniId, float $initialDeposit, string $apiKey = 'mexc-key'): void
    {
        $this->makeAccount($uniId, ['api_key' => $apiKey, 'initial_deposit' => $initialDeposit], 'mexc');
    }

    private function makeMexcTrade(string $uniId, string $closedAt, float $pnl, string $apiKey = 'mexc-key'): void
    {
        DB::table('mexc_pastpositions')->insert([
            'uni_id' => $uniId, 'api_key' => $apiKey, 'symbol' => 'LTC_USDT',
            'position_side' => 'LONG', 'position_amt' => 1, 'entry_price' => 50, 'exit_price' => 51,
            'realized_pnl' => $pnl, 'side' => 'SELL', 'closed_at' => $closedAt,
        ]);
    }

    /**
     * The pooled record is one portfolio across exchanges; the per-exchange
     * routes slice it. The Telegram recaps post one message per exchange from
     * the slices, so each must be measured on ITS OWN capital, not the pool's.
     */
    public function test_the_record_pools_exchanges_and_slices_per_exchange(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        $this->makeMexcAccount($uniId, 4000);
        $this->makeTrade($uniId, '2026-01-02 12:00:00', 100);       // Binance: +10% of 1000
        $this->makeMexcTrade($uniId, '2026-01-02 13:00:00', 400);   // MEXC: +10% of 4000

        $all = $this->getJson('/api/public/track-record')->assertOk()->json();
        $this->assertSame('all', $all['exchange']);
        $this->assertSame(['binance', 'mexc'], $all['exchanges']);
        $this->assertEquals(10.0, $all['series'][0]['pct']);   // 500 on 5000
        $this->assertSame(2, $all['series'][0]['trades']);

        $binance = $this->getJson('/api/public/track-record/binance')->assertOk()->json();
        $this->assertSame('binance', $binance['exchange']);
        $this->assertSame(['binance'], $binance['exchanges']);
        $this->assertEquals(10.0, $binance['series'][0]['pct']);
        $this->assertSame(1, $binance['series'][0]['trades']);
        $this->assertSame('BTCUSDT', $binance['series'][0]['assets'][0]['symbol']);

        $mexc = $this->getJson('/api/public/track-record/mexc')->assertOk()->json();
        $this->assertEquals(10.0, $mexc['series'][0]['pct']);
        $this->assertSame('LTC_USDT', $mexc['series'][0]['assets'][0]['symbol']);
    }

    /**
     * A close's % is its own (on its account's balance), as the channel's exit
     * message posts it; the pooled DAY counts each venue by the money it held.
     */
    public function test_the_pooled_records_closes_are_measured_on_their_own_exchanges_capital(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        $this->makeMexcAccount($uniId, 4000);
        $this->makeClose($uniId, '2026-01-02 03:00:00', 100);      // Binance: 10% of 1000
        $this->makeMexcTrade($uniId, '2026-01-02 05:00:00', 200);  // MEXC: 5% of 4000

        $all = $this->getJson('/api/public/track-record')->assertOk()->json();

        $this->assertEquals(6.0, $all['series'][0]['pct']);   // the pooled day: 300 on 5000
        $this->assertSame(['mexc', 'binance'], array_column($all['recent_closes'], 'exchange'));
        $this->assertEquals([5.0, 10.0], array_column($all['recent_closes'], 'pct'));
    }

    public function test_an_exchange_the_master_does_not_trade_is_unavailable_not_empty_zeros(): void
    {
        $uniId = $this->makeMaster(['initial_deposit' => 1000]);
        $this->makeTrade($uniId, '2026-01-02 12:00:00', 100);

        $this->getJson('/api/public/track-record/mexc')->assertOk()
            ->assertJson(['available' => false, 'exchange' => 'mexc', 'exchanges' => []]);
        // ...and the pooled record says which exchanges it is actually drawn from.
        $this->getJson('/api/public/track-record')->assertOk()
            ->assertJson(['available' => true, 'exchanges' => ['binance']]);
    }

    public function test_unknown_exchange_is_a_404_not_a_query(): void
    {
        // Bybit became a real slice on 2026-09-24, so the name that proves the
        // rule has to be one with no tables behind it.
        $this->getJson('/api/public/track-record/kraken')->assertNotFound();
    }

    /**
     * A wired venue the master has no account on is `available: false` — an
     * ANSWER, not a 404, and never invented numbers. Same state MEXC is in.
     */
    public function test_a_wired_venue_with_no_master_account_is_unavailable(): void
    {
        $this->getJson('/api/public/track-record/bybit')->assertOk()
            ->assertJson(['available' => false]);
    }

    public function test_other_users_trades_are_not_counted(): void
    {
        $master = $this->makeMaster();
        $this->makeDeposit($master, '2026-01-01 09:00:00', 1000);
        $this->makeTrade($master, '2026-01-02 12:00:00', 100);

        $other = $this->makeUser();
        $otherKey = 'other-user-key';
        $this->makeAccount($other, ['api_key' => $otherKey, 'initial_deposit' => 0]);
        $this->makeDeposit($other, '2026-01-01 09:00:00', 1000, 'DEPOSIT', $otherKey);
        $this->makeTrade($other, '2026-01-02 12:00:00', 900, $otherKey);

        $body = $this->getJson('/api/public/track-record')->assertOk()->json();

        $this->assertSame(1, $body['stats']['trades']);
        $this->assertEquals(10.0, $body['stats']['total_pnl_pct']);
    }

    /**
     * 2026-12-19 audit: the filters are part of the cache key, and any ticker
     * shaped like one used to mint a new key and a full recompute. A coin the
     * master never traded cannot change the answer, so it never reaches the
     * cache.
     */
    public function test_a_coin_never_traded_does_not_make_a_new_cache_entry(): void
    {
        $this->getJson('/api/public/track-record?symbols=ZZZUSDT')
            ->assertOk()
            ->assertJsonPath('available', false)
            ->assertJsonPath('symbols', ['ZZZUSDT']);
        $this->assertFalse(\Illuminate\Support\Facades\Cache::has('public.track-record.v2.all.ZZZUSDT'));

        $this->getJson('/api/public/track-record?exclude_symbols=ZZZUSDT,YYYUSDT')
            ->assertOk()
            ->assertJsonPath('excluded_symbols', ['YYYUSDT', 'ZZZUSDT']);
        $this->assertFalse(\Illuminate\Support\Facades\Cache::has('public.track-record.v2.all.-YYYUSDT+ZZZUSDT'));
        $this->assertTrue(\Illuminate\Support\Facades\Cache::has('public.track-record.v2.all'));
    }
}
