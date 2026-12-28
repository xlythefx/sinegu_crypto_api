<?php

namespace Tests\Feature;

use App\Models\Asset;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * GET /admin/users/{uniId}/scoreboard — the user page's first screen
 * (2026-12-28). Dima opened the Sub-master to see how the new strategies and
 * coins were doing and could not find it; a coin with an open trade and no
 * closed one showed under no strategy at all.
 *
 * One Binance account, 10,000 in, every trade sized on 10,000 (so a trade's %
 * is its P&L ÷ 100):
 *
 *    3 Nov  LTC     Alpha     +100            = +1.00%
 *    5 Nov  LTC     Alpha      −20            = −0.20%
 *    5 Nov  RENDER  Alpha      +30            = +0.30%
 *   12 Nov  AAVE    Beta       +50 after a 5 fee (+55 before) = +0.50% (+0.55%)
 *   13 Nov  LTC     (no tag)   −10            = −0.10%
 *
 *   Alpha  3 trades  +110  1.00 + 0.10 = +1.10%   (LTC +80 / +0.80%, RENDER +30 / +0.30%)
 *   Beta   1 trade    +50              = +0.50%
 *   Untagged 1 trade  −10              = −0.10%
 *   Total  5 trades  +150  1.00 + 0.10 + 0.50 − 0.10 = +1.50%, 3 wins, 2 losses
 *
 * Open now: COTI long (+2.50, opened by Beta), ATOM long (+1.00, opened by
 * Gamma, which has closed nothing), EGLD short (−1.00, no tag on record).
 */
class AdminUserScoreboardTest extends PaymentTestCase
{
    private const ENGINE = 'http://127.0.0.1:5010';

    private string $admin;

    private string $user;

    private string $apiKey;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 12:00:00');
        Cache::flush();
        config(['services.engine.targets.local' => self::ENGINE]);
        Http::fake([self::ENGINE.'/health' => Http::response(['exchanges' => ['binance' => []]], 200)]);

        $this->admin = $this->makeUser(['type' => 'admin']);
        $this->user = $this->makeUser(['name' => 'Cara Sample']);
        $accountId = $this->makeAccount($this->user, [
            'name' => 'Main', 'initial_deposit' => 10000, 'balance' => 10150, 'created_at' => '2026-10-01 00:00:00',
        ]);
        $this->apiKey = DB::table('binance_accounts')->where('id', $accountId)->value('api_key');

        $this->close('2026-11-03 10:00:00', 'LTCUSDT', 100, 'Alpha');
        $this->close('2026-11-05 09:00:00', 'LTCUSDT', -20, 'Alpha');
        $this->close('2026-11-05 15:00:00', 'RENDERUSDT', 30, 'Alpha');
        $this->close('2026-11-12 10:00:00', 'AAVEUSDT', 50, 'Beta', 5);
        $this->close('2026-11-13 10:00:00', 'LTCUSDT', -10, null);

        $this->open('COTIUSDT', 'LONG', 100, 2.5, 'Beta');
        $this->open('ATOMUSDT', 'LONG', 5, 1.0, 'Gamma');
        $this->open('EGLDUSDT', 'SHORT', -3, -1.0, null);
        // A tag left behind by a position that is no longer open: not counted.
        DB::table('open_strategies')->insert([
            'exchange' => 'binance', 'api_key' => $this->apiKey, 'symbol' => 'LTCUSDT',
            'position_side' => 'LONG', 'strategy' => 'Alpha',
        ]);

        foreach (['LTCUSDT', 'COTIUSDT', 'QNTUSDT'] as $ticker) {
            $this->asset($ticker);
        }
        // Not this person's to trade (another feed), and one switched off.
        $this->asset('DEXEUSDT', ['feeds' => ['submaster']]);
        $this->asset('SANTOSUSDT', ['enabled' => 0]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function asset(string $ticker, array $overrides = []): void
    {
        Asset::create(array_merge([
            'ticker' => $ticker, 'broker' => 'Binance', 'side' => 'ALL',
            'base_size' => 10, 'max_increments' => 30, 'enabled' => 1,
        ], $overrides));
    }

    private function close(string $at, string $symbol, float $pnl, ?string $strategy, float $fee = 0): void
    {
        static $order = 910000;
        DB::table('binance_pastpositions')->insert([
            'api_key' => $this->apiKey, 'uni_id' => $this->user, 'symbol' => $symbol,
            'position_side' => 'LONG', 'position_amt' => 10, 'exit_price' => 52, 'realized_pnl' => $pnl,
            'exchange_fee' => $fee, 'fee_source' => 'actual', 'side' => 'SELL', 'order_id' => ++$order,
            'closed_at' => $at, 'entry_balance' => 10000, 'is_sandbox' => 0, 'created_at' => now(),
            'strategy' => $strategy,
        ]);
    }

    private function open(string $symbol, string $side, float $amt, float $unrealized, ?string $strategy): void
    {
        DB::table('binance_positions')->insert([
            'api_key' => $this->apiKey, 'uni_id' => $this->user, 'symbol' => $symbol,
            'position_side' => $side, 'position_amt' => $amt, 'entry_price' => 10, 'mark_price' => 10.5,
            'unrealized_profit' => $unrealized,
        ]);
        if ($strategy !== null) {
            DB::table('open_strategies')->insert([
                'exchange' => 'binance', 'api_key' => $this->apiKey, 'symbol' => $symbol,
                'position_side' => $side, 'strategy' => $strategy,
            ]);
        }
    }

    private function board(array $query = [], ?string $as = null): array
    {
        return $this->getJson(
            "/api/admin/users/{$this->user}/scoreboard?".http_build_query($query),
            $this->userHeaders($as ?? $this->admin),
        )->assertOk()->json('scoreboard');
    }

    /** @return array<string, array<string, mixed>> strategy name => its row */
    private static function byName(array $board): array
    {
        return collect($board['strategies'])->keyBy('strategy')->all();
    }

    public function test_the_closed_trades_by_strategy_and_coin(): void
    {
        $board = $this->board();

        $this->assertSame(1, $board['accounts']);
        $totals = $board['totals'];
        $this->assertSame(5, $totals['trades']);
        $this->assertEquals(150.0, $totals['realized_pnl_net']);
        $this->assertEquals(155.0, $totals['realized_pnl']);
        $this->assertEquals(5.0, $totals['fees']);
        $this->assertEquals(1.5, $totals['return_pct_net']);
        $this->assertEquals(1.55, $totals['return_pct']);
        $this->assertSame([3, 2], [$totals['wins_net'], $totals['losses_net']]);
        $this->assertEquals(60.0, $totals['win_rate_net']);

        $rows = self::byName($board);
        $alpha = $rows['Alpha'];
        $this->assertSame(3, $alpha['trades']);
        $this->assertEquals(110.0, $alpha['realized_pnl_net']);
        $this->assertEquals(1.1, $alpha['return_pct_net']);
        $this->assertSame('2026-11-03 10:00:00', $alpha['first_close_ever']);
        $this->assertArrayNotHasKey('days', $alpha);

        $coins = collect($alpha['coins'])->keyBy('coin');
        $this->assertSame(['LTCUSDT', 'RENDERUSDT'], $coins->keys()->all());
        $this->assertSame(2, $coins['LTCUSDT']['trades']);
        $this->assertEquals(80.0, $coins['LTCUSDT']['realized_pnl_net']);
        $this->assertEquals(0.8, $coins['LTCUSDT']['return_pct_net']);
        $this->assertEquals(0.3, $coins['RENDERUSDT']['return_pct_net']);
        $this->assertNull($coins['LTCUSDT']['open']);

        $this->assertEquals(0.5, $rows['Beta']['return_pct_net']);
        $this->assertEquals(0.55, $rows['Beta']['return_pct']);
        $this->assertEquals(-0.1, $rows['Untagged']['return_pct_net']);

        // The coins add up to their strategy, the strategies to the total.
        $this->assertEquals($alpha['return_pct_net'], round($coins->sum('return_pct_net'), 2));
        $this->assertEquals(
            $totals['return_pct_net'],
            round(collect($board['strategies'])->sum('return_pct_net'), 2),
        );
        $this->assertEquals(
            $totals['realized_pnl_net'],
            round(collect($board['strategies'])->sum('realized_pnl_net'), 2),
        );
    }

    public function test_a_strategy_reads_the_same_as_performance_analytics(): void
    {
        foreach ([[], ['from' => '2026-11-04', 'to' => '2026-11-12']] as $dates) {
            $board = self::byName($this->board($dates));
            $analytics = $this->getJson(
                "/api/admin/users/{$this->user}/analytics?".http_build_query($dates),
                $this->userHeaders($this->admin),
            )->assertOk()->json('analytics.by_strategy');

            $this->assertNotEmpty($analytics);
            foreach ($analytics as $row) {
                $mine = $board[$row['strategy']];
                foreach (['trades', 'realized_pnl', 'realized_pnl_net', 'fees', 'return_pct', 'return_pct_net', 'win_rate_net', 'first_close', 'last_close'] as $key) {
                    $this->assertEquals($row[$key], $mine[$key], "{$row['strategy']} {$key}");
                }
            }
        }
    }

    public function test_open_positions_sit_under_the_strategy_that_opened_them(): void
    {
        $board = $this->board();

        $this->assertSame(3, $board['open']['count']);
        $this->assertEquals(2.5, $board['open']['unrealized_pnl']);

        $open = collect($board['open_positions'])->keyBy('coin');
        $this->assertSame('Beta', $open['COTIUSDT']['strategy']);
        $this->assertSame('LONG', $open['COTIUSDT']['side']);
        $this->assertSame('Main', $open['COTIUSDT']['account_name']);
        $this->assertSame('Gamma', $open['ATOMUSDT']['strategy']);
        $this->assertNull($open['EGLDUSDT']['strategy']);
        $this->assertSame('SHORT', $open['EGLDUSDT']['side']);
        $this->assertStringNotContainsString($this->apiKey, json_encode($board));

        $rows = self::byName($board);
        // A coin with an open trade and no closed one is listed under its strategy.
        $this->assertSame(1, $rows['Beta']['open']);
        $coti = collect($rows['Beta']['coins'])->firstWhere('coin', 'COTIUSDT');
        $this->assertSame(0, $coti['trades']);
        $this->assertNull($coti['return_pct_net']);
        $this->assertSame(['count' => 1, 'sides' => ['LONG'], 'unrealized_pnl' => 2.5], $coti['open']);

        // A strategy that has closed nothing yet still has its row.
        $this->assertSame(0, $rows['Gamma']['trades']);
        $this->assertNull($rows['Gamma']['return_pct_net']);
        $this->assertNull($rows['Gamma']['first_close_ever']);
        $this->assertSame(1, $rows['Gamma']['open']);
        $this->assertEquals(1.0, $rows['Gamma']['open_unrealized_pnl']);

        // No tag on record: counted beside the untagged closes, never guessed.
        $this->assertSame(1, $rows['Untagged']['open']);
        // The stale LTC tag has no position beside it.
        $this->assertSame(0, $rows['Alpha']['open']);
    }

    public function test_the_dates_narrow_closed_trades_only(): void
    {
        $board = $this->board(['from' => '2026-11-10']);

        $this->assertSame(2, $board['totals']['trades']);
        $this->assertEquals(0.4, $board['totals']['return_pct_net']);
        $this->assertEquals(40.0, $board['totals']['realized_pnl_net']);
        $this->assertSame(3, $board['open']['count']);

        $rows = self::byName($board);
        // Alpha closed nothing in these dates and holds nothing: not listed.
        $this->assertArrayNotHasKey('Alpha', $rows);
        $this->assertSame('2026-11-12 10:00:00', $rows['Beta']['first_close_ever']);

        // In view from the 4th, Alpha's first close shown is the 5th; its first ever is still the 3rd.
        $alpha = self::byName($this->board(['from' => '2026-11-04']))['Alpha'];
        $this->assertSame('2026-11-05 09:00:00', $alpha['first_close']);
        $this->assertSame('2026-11-03 10:00:00', $alpha['first_close_ever']);
        $this->assertEquals(0.1, $alpha['return_pct_net']);

        // An unreadable date is ignored, like the analytics filters.
        $this->assertSame(5, $this->board(['from' => 'yesterday'])['totals']['trades']);
    }

    public function test_coins_set_up_but_never_traded(): void
    {
        $board = $this->board();

        // QNT can trade and never has. LTC traded, COTI is open, DEXE is
        // another feed's, SANTOS is switched off.
        $this->assertSame(['QNTUSDT'], $board['untraded_coins']);
        $this->assertSame('main', $board['trading']['feed']);
        $this->assertSame('feed_only', $board['trading']['coins']['DEXEUSDT']['state']);
        $this->assertArrayNotHasKey('rows', $board['trading']);
    }

    public function test_a_collaborator_reads_nothing_about_open_positions(): void
    {
        $collaborator = $this->makeUser(['type' => 'collaborator']);
        $board = $this->board([], $collaborator);

        $this->assertEquals(1.5, $board['totals']['return_pct_net']);
        $this->assertArrayNotHasKey('open_positions', $board);
        $this->assertArrayNotHasKey('open', $board);

        $rows = self::byName($board);
        $this->assertArrayNotHasKey('Gamma', $rows);
        $this->assertArrayNotHasKey('open', $rows['Beta']);
        $this->assertNull(collect($rows['Beta']['coins'])->firstWhere('coin', 'COTIUSDT'));
        // COTI is held open, so it is still not "never traded".
        $this->assertSame(['QNTUSDT'], $board['untraded_coins']);
    }

    public function test_who_may_read_it(): void
    {
        $this->getJson("/api/admin/users/{$this->user}/scoreboard", $this->userHeaders($this->user))->assertForbidden();
        $this->getJson('/api/admin/users/no-such-user/scoreboard', $this->userHeaders($this->admin))->assertNotFound();
        $this->getJson("/api/admin/users/{$this->user}/scoreboard?exchange=kraken", $this->userHeaders($this->admin))
            ->assertStatus(400);
    }

    public function test_a_user_with_no_account_reads_empty(): void
    {
        $nobody = $this->makeUser();
        $board = $this->getJson("/api/admin/users/{$nobody}/scoreboard", $this->userHeaders($this->admin))
            ->assertOk()->json('scoreboard');

        $this->assertSame(0, $board['accounts']);
        $this->assertSame(0, $board['totals']['trades']);
        $this->assertNull($board['totals']['return_pct_net']);
        $this->assertSame([], $board['strategies']);
        $this->assertSame([], $board['untraded_coins']);
        $this->assertSame([], $board['open_positions']);
    }

    public function test_the_positions_tab_names_the_strategy_of_an_open_position(): void
    {
        $positions = collect($this->getJson(
            "/api/admin/users/{$this->user}/positions",
            $this->userHeaders($this->admin),
        )->assertOk()->json('positions'))->keyBy('symbol');

        $this->assertSame('Beta', $positions['COTIUSDT']['strategy']);
        $this->assertSame('Gamma', $positions['ATOMUSDT']['strategy']);
        $this->assertNull($positions['EGLDUSDT']['strategy']);
    }
}
