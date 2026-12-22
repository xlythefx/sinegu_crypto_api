<?php

namespace Tests\Feature;

use App\Models\Asset;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * "Something to know if it is not trading, like it is turned off" (the user,
 * 2026-12-21): GET /admin/assets/trading-status answers, per coin, whether a
 * new trade can open and, if not, the first gate that stops it.
 */
class CoinTradingStatusTest extends PaymentTestCase
{
    private const ENGINE = 'http://127.0.0.1:5010';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.engine.targets.local' => self::ENGINE]);
        // The engine trades Binance only (the box since 2026-12-13).
        Http::fake([self::ENGINE.'/health' => Http::response(['exchanges' => ['binance' => []]], 200)]);
    }

    private function asset(string $ticker, array $overrides = []): Asset
    {
        return Asset::create(array_merge([
            'ticker' => $ticker, 'broker' => 'Binance', 'side' => 'ALL',
            'base_size' => 10, 'max_increments' => 30, 'enabled' => 1,
        ], $overrides));
    }

    private function fetchStatus(string $asUniId, array $query = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($this->userHeaders($asUniId))
            ->getJson('/api/admin/assets/trading-status?'.http_build_query($query));
    }

    public function test_each_reason_a_coin_is_not_trading_for_a_customer(): void
    {
        $this->asset('LTCUSDT');
        $this->asset('RENDERUSDT', ['enabled' => 0]);
        // A trip is a direct update (KillSwitch::trip), never the model's save.
        Asset::whereKey($this->asset('ATOMUSDT')->asset_id)->update([
            'enabled' => 0, 'killed_at' => now(), 'killed_reason' => 'The master lost 3 trades in a row on ATOMUSDT.',
        ]);
        $this->asset('DEXEUSDT', ['feeds' => ['submaster']]);
        $this->asset('QNT_USDT', ['broker' => 'MEXC']);

        $admin = $this->makeUser(['type' => 'admin']);
        $customer = $this->makeUser();
        $this->makeAccount($customer);

        $res = $this->fetchStatus($admin, ['uni_id' => $customer])->assertOk()
            ->assertJsonPath('feed', 'main')
            ->assertJsonPath('venues', ['binance']);

        $coins = $res->json('coins');
        $this->assertTrue($coins['LTCUSDT']['trading']);
        $this->assertSame('off', $coins['RENDERUSDT']['state']);
        $this->assertSame('killed', $coins['ATOMUSDT']['state']);
        $this->assertSame('The master lost 3 trades in a row on ATOMUSDT.', $coins['ATOMUSDT']['killed_reason']);
        $this->assertSame('feed_only', $coins['DEXEUSDT']['state']);
        // A MEXC-only coin, for someone who trades on Binance: not set up there.
        $this->assertSame('not_added', $coins['QNTUSDT']['state']);
    }

    public function test_the_sub_master_trades_its_own_coins(): void
    {
        $this->asset('DEXEUSDT', ['feeds' => ['submaster']]);
        $admin = $this->makeUser(['type' => 'admin']);
        $sub = $this->makeUser(['type' => 'submaster']);
        $this->makeAccount($sub);

        $this->fetchStatus($admin, ['uni_id' => $sub])->assertOk()
            ->assertJsonPath('feed', 'submaster')
            ->assertJsonPath('coins.DEXEUSDT.trading', true)
            ->assertJsonPath('coins.DEXEUSDT.only_feeds', ['submaster']);
    }

    public function test_an_exchange_the_bot_does_not_trade_is_named(): void
    {
        $this->asset('LTC_USDT', ['broker' => 'MEXC']);
        $admin = $this->makeUser(['type' => 'admin']);
        $customer = $this->makeUser();
        $this->makeAccount($customer, [], 'mexc');

        $this->fetchStatus($admin, ['uni_id' => $customer])->assertOk()
            ->assertJsonPath('venues', ['mexc'])
            ->assertJsonPath('coins.LTCUSDT.state', 'venue_off');
    }

    public function test_a_coin_trades_when_any_venue_in_view_trades_it(): void
    {
        $this->asset('LTCUSDT');
        $this->asset('LTC_USDT', ['broker' => 'MEXC', 'enabled' => 0]);
        $admin = $this->makeUser(['type' => 'admin']);

        // Everyone, every exchange: Binance trades it.
        $res = $this->fetchStatus($admin)->assertOk()->assertJsonPath('feed', null);
        $this->assertTrue($res->json('coins.LTCUSDT.trading'));
        $this->assertNull($res->json('coins.LTCUSDT.only_feeds'));

        // MEXC alone: the engine is off there before the switch is even read.
        $this->fetchStatus($admin, ['exchange' => 'mexc'])->assertOk()
            ->assertJsonPath('coins.LTCUSDT.trading', false)
            ->assertJsonPath('coins.LTCUSDT.state', 'venue_off');

        // Each Trading Assets card is judged on its own row.
        $rows = collect($this->fetchStatus($admin)->json('rows'))->keyBy('exchange');
        $this->assertSame('trading', $rows['binance']['state']);
        $this->assertSame('venue_off', $rows['mexc']['state']);
    }

    public function test_an_engine_that_does_not_answer_never_calls_a_venue_off(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([self::ENGINE.'/health' => Http::response('down', 503)]);
        $this->asset('LTC_USDT', ['broker' => 'MEXC']);
        $admin = $this->makeUser(['type' => 'admin']);

        $this->fetchStatus($admin, ['exchange' => 'mexc'])->assertOk()
            ->assertJsonPath('engine_venues', null)
            ->assertJsonPath('coins.LTCUSDT.state', 'trading');
    }

    public function test_every_staff_role_may_read_it_and_a_trader_may_not(): void
    {
        $this->asset('LTCUSDT', ['enabled' => 0]);
        $collaborator = $this->makeUser(['type' => 'collaborator']);
        $trader = $this->makeUser();

        $res = $this->fetchStatus($collaborator)->assertOk();
        // On / off only: never a size.
        $this->assertStringNotContainsString('base_size', $res->getContent());
        $this->assertStringNotContainsString('max_increments', $res->getContent());

        $this->fetchStatus($trader)->assertForbidden();
        $this->fetchStatus($collaborator, ['uni_id' => 'nobody'])->assertNotFound();
    }

    public function test_a_trader_reads_their_own_coins_in_plain_words(): void
    {
        $this->asset('LTCUSDT');
        $this->asset('RENDERUSDT', ['enabled' => 0]);
        Asset::whereKey($this->asset('ATOMUSDT')->asset_id)->update([
            'enabled' => 0, 'killed_at' => now(), 'killed_reason' => 'The master lost 3 trades in a row on ATOMUSDT.',
        ]);
        $this->asset('DEXEUSDT', ['feeds' => ['submaster']]);

        $trader = $this->makeUser();
        $this->makeAccount($trader);

        $res = $this->withHeaders($this->userHeaders($trader))
            ->getJson('/api/assets/trading-status')->assertOk()
            ->assertJsonPath('venues', ['binance']);

        $coins = $res->json('coins');
        $this->assertTrue($coins['LTCUSDT']['trading']);
        $this->assertSame('off', $coins['RENDERUSDT']['state']);
        // The kill switch reads as a plain switch-off, its reason never sent.
        $this->assertSame('off', $coins['ATOMUSDT']['state']);
        $this->assertSame('off', $coins['ATOMUSDT']['venues'][0]['state']);
        $this->assertSame('feed_only', $coins['DEXEUSDT']['state']);

        // Nothing about other accounts or the asset rows.
        $body = $res->getContent();
        $this->assertStringNotContainsString('killed', $body);
        $this->assertStringNotContainsString('submaster', $body);
        $this->assertStringNotContainsString('master lost', $body);
        $this->assertNull($res->json('rows'));
        $this->assertNull($res->json('feed'));
        $this->assertNull($res->json('engine_venues'));
        $this->assertArrayNotHasKey('only_feeds', $coins['LTCUSDT']);
    }

    public function test_a_trader_sees_only_their_own_verdict(): void
    {
        $this->asset('DEXEUSDT', ['feeds' => ['submaster']]);
        $sub = $this->makeUser(['type' => 'submaster']);
        $this->makeAccount($sub);
        $trader = $this->makeUser();
        $this->makeAccount($trader);

        // A uni_id in the query is ignored: the verdict is always the caller's.
        $this->withHeaders($this->userHeaders($trader))
            ->getJson('/api/assets/trading-status?uni_id='.$sub)->assertOk()
            ->assertJsonPath('coins.DEXEUSDT.trading', false);
        $this->withHeaders($this->userHeaders($sub))
            ->getJson('/api/assets/trading-status')->assertOk()
            ->assertJsonPath('coins.DEXEUSDT.trading', true);
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => ''])->getJson('/api/assets/trading-status')->assertUnauthorized();
    }
}
