<?php

namespace Tests\Feature;

use App\Models\TradeLog;
use App\Models\UserCredential;
use App\Console\Commands\ExecutionWeeklyNote;
use App\Services\Admin\ExecutionQuality;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Admin → Execution quality (2026-12-13): order speed and slippage, measured
 * from the Signal Log rows and the exchange's own fill receipts.
 *
 * Every expected figure below is worked out by hand from the prices in the
 * test, never copied from the code: slippage in basis points, positive =
 * worse (paid more on a buy, received less on a sell).
 */
class ExecutionQualityTest extends EngineTestCase
{
    private string $admin;

    private string $master;

    private string $customer;

    private string $demoUser;

    private string $masterKey;

    private string $customerKey;

    private string $demoKey;

    private CarbonImmutable $day;

    private int $ref = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeUser(['type' => 'admin']);
        $this->master = $this->makeUser(['type' => 'master', 'name' => 'Master']);
        $this->customer = $this->makeUser(['type' => 'user', 'name' => 'Alice']);
        $this->demoUser = $this->makeUser(['type' => 'user', 'name' => 'Demo Dan']);
        $this->masterKey = 'mkey-'.$this->master;
        $this->customerKey = 'akey-'.$this->customer;
        $this->demoKey = 'dkey-'.$this->demoUser;
        $this->makeAccount($this->master, ['api_key' => $this->masterKey]);
        $this->makeAccount($this->customer, ['api_key' => $this->customerKey]);
        $this->makeAccount($this->demoUser, ['api_key' => $this->demoKey, 'demo' => 1]);
        $this->day = CarbonImmutable::now('UTC')->subDays(2)->startOfDay();
    }

    private function headers(?string $uni = null): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.UserCredential::find($uni ?? $this->admin)->createToken('t')->plainTextToken];
    }

    /** A filled signal that reached us at `$at` (seconds into the test day). */
    private function signal(string $action, float $price, int $at, array $quote = [], array $uniIds = []): TradeLog
    {
        $received = $this->day->addSeconds($at);
        $uniIds = $uniIds ?: [$this->master, $this->customer, $this->demoUser];

        return TradeLog::create([
            'exchange' => 'binance', 'feed' => 'main', 'action' => $action, 'ticker' => 'LTCUSDT',
            'success' => true, 'price' => $price, 'category' => 'signal',
            'target_count' => count($uniIds), 'filled' => count($uniIds), 'failed' => 0, 'skipped' => 0,
            'details' => array_map(fn ($u) => ['uni_id' => $u, 'status' => 'filled', 'account' => 'acct'], $uniIds),
            'ts' => $received->format('Y-m-d H:i:s'),
            'received_at' => $received,
        ] + ExecutionQuality::arrivalFromPayload($quote[0] ?? null, $quote[1] ?? null, $quote[2] ?? null));
    }

    /** One fill receipt, `$afterMs` after the test day's second `$at`. */
    private function fill(string $uni, string $key, string $side, float $price, float $qty, int $at, int $afterMs, string $symbol = 'LTCUSDT'): void
    {
        DB::table('exchange_fee_receipts')->insert([
            'exchange' => 'binance', 'api_key' => $key, 'uni_id' => $uni, 'symbol' => $symbol,
            'kind' => 'fill', 'ref' => (string) ++$this->ref, 'order_id' => $this->ref, 'side' => $side,
            'position_side' => 'LONG', 'qty' => $qty, 'price' => $price, 'realized_pnl' => 0,
            'amount' => 0.01, 'asset' => 'USDT',
            'charged_at' => $this->day->addSeconds($at)->getTimestampMs() + $afterMs,
        ]);
    }

    /** The BUY at 10:00 and the EXIT_LONG at 10:30 every test reads. */
    private function twoSignals(): array
    {
        $buy = $this->signal('BUY', 100.00, 36_000, [100.02, 100.04, 35.5]);
        $this->fill($this->master, $this->masterKey, 'BUY', 100.05, 1, 36_000, 150);
        $this->fill($this->master, $this->masterKey, 'BUY', 100.07, 1, 36_000, 180);
        $this->fill($this->customer, $this->customerKey, 'BUY', 100.10, 2, 36_000, 300);
        // A demo account's fill never counts.
        $this->fill($this->demoUser, $this->demoKey, 'BUY', 100.50, 2, 36_000, 200);
        // Same coin, wrong side, and long after the window: not this signal's.
        $this->fill($this->customer, $this->customerKey, 'SELL', 99.00, 2, 36_000, 400);
        $this->fill($this->customer, $this->customerKey, 'BUY', 120.00, 2, 36_000, 200_000);
        // Another coin at the same moment.
        $this->fill($this->customer, $this->customerKey, 'BUY', 5.00, 10, 36_000, 250, 'RENDERUSDT');

        $exit = $this->signal('EXIT_LONG', 101.00, 37_800);
        $this->fill($this->master, $this->masterKey, 'SELL', 100.95, 2, 37_800, 100);
        $this->fill($this->customer, $this->customerKey, 'SELL', 100.99, 2, 37_800, 220);

        return [$buy, $exit];
    }

    private function report(array $query = []): array
    {
        $query += ['from' => $this->day->toDateString(), 'to' => $this->day->toDateString()];

        return $this->getJson('/api/admin/execution?'.http_build_query($query), $this->headers())->assertOk()->json();
    }

    public function test_the_engine_quote_is_stored_and_a_bad_one_is_dropped_not_refused(): void
    {
        $post = fn (array $extra) => $this->postJson('/api/engine/binance/trade-logs', [
            'action' => 'BUY', 'ticker' => 'LTCUSDT', 'success' => true, 'category' => 'signal',
            'target_count' => 1, 'filled' => 1, 'failed' => 0, 'skipped' => 0, 'details' => [],
            'ts' => '2026-12-10 10:00:00', 'received_at' => '2026-12-10T10:00:00.000Z',
        ] + $extra, $this->engineHeaders())->assertStatus(201)->json('trade_log_id');

        $good = TradeLog::find($post(['arrival_bid' => 80.10, 'arrival_ask' => 80.12, 'arrival_quote_ms' => 35.5]));
        $this->assertSame(80.10, $good->arrival_bid);
        $this->assertSame(80.12, $good->arrival_ask);
        $this->assertSame(35.5, $good->arrival_quote_ms);

        foreach ([['arrival_bid' => 'x', 'arrival_ask' => 80], ['arrival_bid' => 81, 'arrival_ask' => 80], ['arrival_bid' => -1, 'arrival_ask' => 2]] as $bad) {
            $row = TradeLog::find($post($bad));
            $this->assertNull($row->arrival_bid);
            $this->assertNull($row->arrival_ask);
        }
    }

    public function test_slippage_is_measured_against_the_signal_the_market_and_the_master(): void
    {
        $this->twoSignals();
        $body = $this->report();

        $summary = $body['summary'];
        $this->assertSame(2, $summary['signals']);
        $this->assertSame(4, $summary['fills']);   // master + customer, on two signals; demo never
        // Notional: 100.05 + 100.07 = 200.12; 200.20; 201.90; 201.98.
        $this->assertEqualsWithDelta(804.20, $summary['notional_usd'], 0.001);

        $coin = $body['by_coin'][0];
        $this->assertSame('LTCUSDT', $coin['coin']);
        $this->assertSame(2, $coin['signals']);
        // Buy: master avg 100.06 vs 100.00 = +6 bp; customer 100.10 = +10 bp.
        // Exit long (a sale): master 100.95 vs 101.00 = +4.950 bp worse;
        // customer 100.99 = +0.990 bp. Size-weighted:
        // (6×200.12 + 10×200.20 + 4.950495×201.90 + 0.990099×201.98) / 804.20 = 5.471
        $this->assertEqualsWithDelta(5.47, $coin['slip_signal_bps'], 0.01);
        // Against the book at arrival (buy only: mid 100.03): master 2.999 bp,
        // customer (100.10 − 100.03) / 100.03 = 6.998 bp, weighted by 200.12 / 200.20.
        $this->assertEqualsWithDelta(5.00, $coin['slip_arrival_bps'], 0.01);
        // The market had moved 3 bp against us before the signal reached us.
        $this->assertEqualsWithDelta(3.00, $coin['move_before_bps'], 0.01);
        $this->assertEqualsWithDelta(2.00, $coin['spread_bps'], 0.01);
        // The customer vs the master: buy (100.10 − 100.06)/100.06 = +3.998 bp
        // worse; sale (100.99 − 100.95)/100.95 = −3.962 bp, better. Weighted:
        // (3.998×200.20 − 3.962×201.98) / 402.18 = −0.0005 ≈ 0.
        $this->assertEqualsWithDelta(0.0, $coin['customers_gap_bps'], 0.01);
        // Dollars: 0.120072 + 0.2002 + 0.099950 + 0.019998 = 0.44.
        $this->assertEqualsWithDelta(0.44, $coin['cost_signal_usd'], 0.001);

        // Speed: first fills 150, 300, 100, 220 ms → median 185.
        $this->assertSame(185, $summary['first_fill_ms']);
        // The last account per signal: 300 (buy), 220 (exit) → median 260.
        $this->assertSame(260, $summary['last_fill_ms']);
        // Only the buy had a quote: the master's and the customer's fills on it.
        $this->assertSame(2, $summary['fills_with_quote']);
    }

    public function test_the_place_in_line_and_the_worst_fills(): void
    {
        [$buy] = $this->twoSignals();
        $body = $this->report();

        $places = collect($body['by_place'])->keyBy('place');
        // The master filled first on both signals, the customer second.
        $this->assertSame(2, $places[1]['fills']);
        $this->assertSame(2, $places[2]['fills']);
        $this->assertSame(125, $places[1]['first_fill_ms']);   // 150 and 100
        $this->assertEqualsWithDelta(0.0, $places[2]['customers_gap_bps'], 0.01);

        $this->assertSame(4, collect($body['by_size'])->firstWhere('label', 'Under $1k')['fills']);

        $worst = $body['worst'][0];
        // The customer's buy: 10 bp on 200.20 = $0.2002, the costliest fill.
        $this->assertSame($buy->id, $worst['trade_log_id']);
        $this->assertSame('Alice', $worst['account']);
        $this->assertSame('customer', $worst['role']);
        $this->assertSame(2, $worst['place']);
        $this->assertEqualsWithDelta(0.20, $worst['cost_signal_usd'], 0.001);
        $this->assertEqualsWithDelta(4.00, $worst['gap_master_bps'], 0.01);
    }

    public function test_scopes_narrow_what_is_shown_but_the_master_stays_the_yardstick(): void
    {
        $this->twoSignals();

        $customers = $this->report(['scope' => 'customers']);
        $this->assertSame(2, $customers['summary']['fills']);
        $this->assertEqualsWithDelta(0.0, $customers['summary']['customers_gap_bps'], 0.01);

        $master = $this->report(['scope' => 'master']);
        $this->assertSame(2, $master['summary']['fills']);
        $this->assertNull($master['summary']['customers_gap_bps']);
        // (6×200.12 + 4.950495×201.90) / 402.02 = 5.473
        $this->assertEqualsWithDelta(5.47, $master['summary']['slip_signal_bps'], 0.01);

        $exits = $this->report(['type' => 'exit']);
        $this->assertSame(1, $exits['summary']['signals']);
        $this->assertSame([], $this->report(['coin' => 'BTCUSDT'])['by_coin']);
    }

    public function test_a_fill_goes_to_the_signal_it_followed(): void
    {
        // Two buys 30 s apart: each account's fills belong to the latest
        // signal that arrived before them.
        $first = $this->signal('BUY', 100.00, 36_000, [], [$this->master]);
        $second = $this->signal('BUY', 102.00, 36_030, [], [$this->master]);
        $this->fill($this->master, $this->masterKey, 'BUY', 100.10, 1, 36_000, 200);
        $this->fill($this->master, $this->masterKey, 'BUY', 102.04, 1, 36_030, 200);

        $rows = $this->getJson('/api/admin/trade-logs', $this->headers())->assertOk()->json('logs');
        $byId = collect($rows)->keyBy('id');
        // 100.10 vs 100 = 10 bp; 102.04 vs 102 = 3.92 bp.
        $this->assertEqualsWithDelta(10.0, $byId[$first->id]['execution']['master']['slip_signal_bps'], 0.01);
        $this->assertEqualsWithDelta(3.92, $byId[$second->id]['execution']['master']['slip_signal_bps'], 0.01);
    }

    public function test_the_signal_log_row_carries_its_execution(): void
    {
        [$buy] = $this->twoSignals();
        $row = collect($this->getJson('/api/admin/trade-logs', $this->headers())->assertOk()->json('logs'))
            ->firstWhere('id', $buy->id);

        $execution = $row['execution'];
        $this->assertEquals(100.0, $execution['signal_price']);
        $this->assertEqualsWithDelta(100.03, $execution['arrival']['mid'], 0.0001);
        $this->assertEqualsWithDelta(3.0, $execution['move_before_bps'], 0.01);
        $this->assertSame('Master', $execution['master']['account']);
        $this->assertEqualsWithDelta(100.06, $execution['master']['price'], 0.0001);
        $this->assertEqualsWithDelta(6.0, $execution['master']['slip_signal_bps'], 0.01);
        $this->assertSame(2, $execution['fills']);
        $this->assertEqualsWithDelta(4.0, $execution['accounts'][$this->customer]['gap_master_bps'], 0.01);
        $this->assertArrayNotHasKey($this->demoUser, $execution['accounts']);

        // The same block on the single-row read.
        $this->getJson("/api/admin/trade-logs/{$buy->id}", $this->headers())
            ->assertOk()
            ->assertJsonPath('log.execution.fills', 2);
    }

    public function test_the_price_split_weeks_accounts_and_speed_bands(): void
    {
        [$buy] = $this->twoSignals();
        // The engine's own order times, on the buy only.
        $buy->details = [
            ['uni_id' => $this->master, 'status' => 'filled', 'account' => 'acct', 'order_ms' => 40],
            ['uni_id' => $this->customer, 'status' => 'filled', 'account' => 'acct', 'order_ms' => 95],
            ['uni_id' => $this->demoUser, 'status' => 'filled', 'account' => 'acct', 'order_ms' => 60],
        ];
        $buy->save();
        $body = $this->report();

        $this->assertSame(40, $body['summary']['first_order_ms']);
        $this->assertSame(95, $body['summary']['last_order_ms']);

        // The split covers the buy only (the exit had no quote): master
        // 100.06 and customer 100.10 against the signal's 100.00 = 6 and 10 bp,
        // weighted by 200.12 / 200.20 = 8.000 bp in all. Against the mid
        // 100.03: 2.999 and 6.998 bp = 4.999 bp ours, so 3.001 bp before.
        $split = $body['split'];
        $this->assertSame(1, $split['signals']);
        $this->assertSame(2, $split['fills']);
        $this->assertEqualsWithDelta(8.00, $split['total_bps'], 0.01);
        $this->assertEqualsWithDelta(5.00, $split['ours_bps'], 0.01);
        $this->assertEqualsWithDelta(3.00, $split['before_bps'], 0.01);
        // Dollars: 0.120072 + 0.2002 = 0.32 in all; 0.060018 + 0.140098 = 0.20
        // ours; the rest, 0.12, before it reached us.
        $this->assertEqualsWithDelta(0.32, $split['total_usd'], 0.001);
        $this->assertEqualsWithDelta(0.20, $split['ours_usd'], 0.001);
        $this->assertEqualsWithDelta(0.12, $split['before_usd'], 0.001);

        // First fills 150, 300, 100, 220 ms.
        $bands = collect($body['speed_buckets'])->pluck('fills', 'label');
        $this->assertSame(0, $bands['Under 100 ms']);
        $this->assertSame(2, $bands['100–200 ms']);
        $this->assertSame(1, $bands['200–300 ms']);
        $this->assertSame(1, $bands['300–500 ms']);
        $this->assertSame(4, $bands->sum());

        // One day in the window = one week, clipped to that day.
        $this->assertCount(1, $body['weekly']);
        $week = $body['weekly'][0];
        $this->assertSame($this->day->startOfWeek(CarbonImmutable::MONDAY)->toDateString(), $week['week']);
        $this->assertSame($this->day->toDateString(), $week['from']);
        $this->assertSame($this->day->toDateString(), $week['to']);
        $this->assertSame(4, $week['fills']);
        $this->assertEqualsWithDelta(0.44, $week['cost_signal_usd'], 0.001);

        // The master first, then the customer; the demo account never.
        $accounts = $body['by_account'];
        $this->assertCount(2, $accounts);
        $this->assertSame('Master', $accounts[0]['name']);
        $this->assertSame('master', $accounts[0]['role']);
        $this->assertNull($accounts[0]['gap_master_bps']);
        $this->assertEquals(1.0, $accounts[0]['place']);
        $alice = $accounts[1];
        $this->assertSame('Alice', $alice['name']);
        $this->assertSame(2, $alice['gap_fills']);
        $this->assertEquals(2.0, $alice['place']);
        // (10 × 200.20 + 0.990099 × 201.98) / 402.18 = 5.475 bp.
        $this->assertEqualsWithDelta(5.48, $alice['slip_signal_bps'], 0.01);
        // +3.998 bp on 200.20 and −3.962 bp on 201.98: next to nothing.
        $this->assertEqualsWithDelta(0.0, $alice['gap_master_bps'], 0.01);
        $this->assertEqualsWithDelta(0.0, $alice['cost_gap_usd'], 0.001);
    }

    public function test_the_weekly_note_goes_to_the_admin_group_in_plain_words(): void
    {
        $this->twoSignals();
        config([
            'services.engine.targets.local' => 'http://engine.test',
            'services.engine.admin_secret' => 'engine-admin-token',
        ]);
        Http::fake(['http://engine.test/*' => Http::response(['success' => true], 200)]);
        $day = $this->day->toDateString();

        $this->artisan('execution:weekly-note', ['--from' => $day, '--to' => $day])->assertSuccessful();

        Http::assertSent(function (HttpRequest $r) use ($day) {
            if (! str_ends_with($r->url(), '/admin/team-report')) {
                return false;
            }
            $lines = implode("\n", $r['lines']);

            return str_starts_with($r['title'], 'Order speed and price — ')
                && str_contains($lines, '2 signals · 4 fills · $804 traded')
                && str_contains($lines, 'Speed: the first account filled in 0.')
                // 5.47 bp = 0.05 %, $0.44 (worked out in the slippage test).
                && str_contains($lines, 'Price vs the alert: 0.05% worse · $0.44 lost')
                && str_contains($lines, 'Where it came from (measured on 2 of 4 fills):')
                && str_contains($lines, '• before the alert reached us: 0.03% worse · $0.12 lost')
                && str_contains($lines, '• our own part, after it arrived: 0.05% worse · $0.20 lost')
                && str_contains($lines, 'Customers vs the master: about the same')
                && str_contains($lines, 'Costliest coin: LTC, $0.44 (0.05% worse)')
                // Nothing the day before, so no comparison line.
                && ! str_contains($lines, 'The week before')
                && str_contains($r['link'], "/admin/execution?date=custom&from={$day}&to={$day}");
        });
    }

    public function test_a_quiet_week_sends_nothing(): void
    {
        Http::fake();
        $day = $this->day->toDateString();
        $this->artisan('execution:weekly-note', ['--from' => $day, '--to' => $day])->assertSuccessful();
        Http::assertNothingSent();

        $this->assertSame('0.15% worse', ExecutionWeeklyNote::pct(15.2));
        $this->assertSame('0.02% better', ExecutionWeeklyNote::pct(-2.0));
        $this->assertSame('about the same', ExecutionWeeklyNote::pct(0.3));
    }

    public function test_full_admins_only(): void
    {
        $collaborator = $this->makeUser(['type' => 'collaborator']);
        $this->getJson('/api/admin/execution', $this->headers($collaborator))->assertStatus(403);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/admin/execution')->assertStatus(401);
    }

    public function test_dates_are_clamped_to_the_widest_window_and_the_first_day(): void
    {
        // Nothing before the first day with arrival times, and never wider
        // than MAX_DAYS (the first-day rule is the tighter of the two until
        // late January 2027).
        $f = ExecutionQuality::filters(['from' => '2026-01-01', 'to' => '2026-12-01', 'scope' => 'nobody', 'coin' => 'ltc/usdt']);
        $this->assertSame('2026-12-01', $f['to']);
        $this->assertSame(ExecutionQuality::FIRST_DAY, $f['from']);
        $this->assertLessThan(ExecutionQuality::MAX_DAYS, CarbonImmutable::parse($f['from'])->diffInDays($f['to']));
        // A future end date is today.
        $this->assertSame(
            CarbonImmutable::now('UTC')->toDateString(),
            ExecutionQuality::filters(['to' => '2030-01-01'])['to'],
        );
        $this->assertSame('all', $f['scope']);
        $this->assertSame('LTCUSDT', $f['coin']);

        $f = ExecutionQuality::filters(['from' => '2026-10-01', 'to' => '2026-11-01']);
        $this->assertSame(ExecutionQuality::FIRST_DAY, $f['from']);
    }
}
