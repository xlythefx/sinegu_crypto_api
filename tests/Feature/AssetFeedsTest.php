<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetChange;
use Illuminate\Support\Facades\Http;

/**
 * "Who trades it" per coin (owner, 2026-12-10: "let DEXE and SANTOS be
 * received by the submaster and turned off at everyone"). The on/off switch is
 * one per coin per venue, so switching a coin off for the master and customers
 * also refused the sub-master's own signals on it. `assets.feeds` names the
 * signal feeds that may OPEN trades; NULL = every feed.
 */
class AssetFeedsTest extends PaymentTestCase
{
    private const ENGINE = 'http://127.0.0.1:5010';

    private string $adminUniId;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.engine.targets.local' => self::ENGINE,
            'services.engine.webhook_secrets.binance' => 'engine-hook-secret',
            'services.engine.admin_secret' => null,
        ]);
        Http::fake([self::ENGINE.'/*' => Http::response(['success' => true], 200)]);
        $this->adminUniId = $this->makeUser(['type' => 'admin', 'name' => 'Ops Admin']);
    }

    private function asset(array $overrides = []): Asset
    {
        return Asset::create(array_merge([
            'ticker' => 'DEXEUSDT', 'broker' => 'Binance', 'side' => 'SHORT',
            'base_size' => 54, 'max_increments' => 162, 'enabled' => 1,
        ], $overrides));
    }

    private function save(Asset $asset, array $fields): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($this->userHeaders($this->adminUniId))
            ->putJson("/api/admin/assets/{$asset->asset_id}", array_merge([
                'ticker' => $asset->ticker, 'broker' => $asset->broker, 'side' => $asset->side,
                'enabled' => $asset->enabled ? 1 : 0,
            ], $fields));
    }

    public function test_a_coin_can_be_set_to_the_sub_master_only_and_it_is_recorded(): void
    {
        $asset = $this->asset();

        // Multipart (the asset form) sends a CSV string.
        $this->save($asset, ['feeds' => 'submaster'])->assertOk()->assertJsonPath('asset.feeds', ['submaster']);

        $this->assertSame(['submaster'], $asset->fresh()->feeds);
        $change = AssetChange::where('asset_id', $asset->asset_id)->latest('id')->first();
        $this->assertSame(['from' => null, 'to' => ['submaster']], $change->changes['feeds']);
    }

    public function test_absent_is_unchanged_empty_is_everyone_and_all_three_is_everyone(): void
    {
        $asset = $this->asset(['feeds' => ['submaster']]);

        // The card's on/off switch posts no feeds: it must not widen the coin.
        $this->save($asset, ['enabled' => 0])->assertOk();
        $this->assertSame(['submaster'], $asset->fresh()->feeds);

        $this->save($asset->fresh(), ['feeds' => ''])->assertOk()->assertJsonPath('asset.feeds', null);
        $this->assertNull($asset->fresh()->feeds);

        // One spelling for "everyone", whatever the order or case sent.
        $this->save($asset->fresh(), ['feeds' => 'Submaster, main,test'])->assertOk();
        $this->assertNull($asset->fresh()->feeds);

        // A list is kept in the house order, duplicates folded.
        $this->save($asset->fresh(), ['feeds' => ['submaster', 'main', 'main']])->assertOk();
        $this->assertSame(['main', 'submaster'], $asset->fresh()->feeds);
    }

    public function test_an_unknown_feed_or_an_empty_list_is_refused(): void
    {
        $asset = $this->asset();

        $this->save($asset, ['feeds' => 'customers'])->assertStatus(422)->assertJsonValidationErrors('feeds');
        $this->save($asset, ['feeds' => []])->assertStatus(422)->assertJsonValidationErrors('feeds');
        $this->save($asset, ['feeds' => [['main']]])->assertStatus(422)->assertJsonValidationErrors('feeds');
        $this->assertNull($asset->fresh()->feeds);
    }

    public function test_a_new_coin_can_be_created_for_the_sub_master_only(): void
    {
        $this->withHeaders($this->userHeaders($this->adminUniId))->postJson('/api/admin/assets', [
            'ticker' => 'ASRUSDT', 'broker' => 'Binance', 'side' => 'ALL',
            'base_size' => 48, 'max_increments' => 144, 'enabled' => 1, 'feeds' => 'submaster',
        ])->assertCreated()->assertJsonPath('asset.feeds', ['submaster']);
    }

    public function test_the_engine_reads_each_coins_feeds(): void
    {
        $this->asset(['feeds' => ['submaster']]);
        $this->asset(['ticker' => 'LTCUSDT']);

        $assets = collect($this->getJson('/api/engine/binance/assets?broker=Binance', $this->engineHeaders())
            ->assertOk()->json('assets'))->keyBy('ticker');

        $this->assertSame(['submaster'], $assets['DEXEUSDT']['feeds']);
        $this->assertNull($assets['LTCUSDT']['feeds']);
    }

    public function test_the_trader_catalog_lists_only_the_coins_the_bot_trades_for_the_caller(): void
    {
        $this->asset(['feeds' => ['submaster']]);
        $this->asset(['ticker' => 'LTCUSDT']);
        $customer = $this->makeUser(['type' => 'user']);
        $subMaster = $this->makeUser(['type' => 'submaster']);

        $tickers = fn (string $uniId) => array_column(
            $this->withHeaders($this->userHeaders($uniId))->getJson('/api/assets')->assertOk()->json('assets'),
            'ticker',
        );

        $this->assertSame(['LTCUSDT'], $tickers($customer));
        $this->assertSame(['DEXEUSDT', 'LTCUSDT'], $tickers($subMaster));
    }
}
