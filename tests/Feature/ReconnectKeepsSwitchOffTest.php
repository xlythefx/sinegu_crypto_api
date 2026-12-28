<?php

namespace Tests\Feature;

use App\Mail\ExchangeConnectedNotice;
use App\Models\BinanceAccount;
use App\Models\UserCredential;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

/**
 * An account the team switched off by hand stays off when its owner
 * disconnects and connects again (2026-12-28). Until then the reconnect came
 * back switched on: with the same key, and with a new key as well.
 */
class ReconnectKeepsSwitchOffTest extends EngineTestCase
{
    private string $uniId;

    private int $id;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Mail::fake();
        $this->uniId = $this->makeUser();
        $this->id = $this->makeAccount($this->uniId, ['api_key' => 'first-key']);
    }

    private function adminSwitch(bool $on, ?int $id = null): void
    {
        Sanctum::actingAs(UserCredential::query()->find($this->makeUser(['type' => 'admin'])));
        $this->putJson('/api/admin/api-keys/binance/'.($id ?? $this->id), ['enabled' => $on])->assertOk();
    }

    private function disconnect(): void
    {
        Sanctum::actingAs(UserCredential::query()->find($this->uniId));
        $this->deleteJson('/api/exchange/accounts/'.BinanceAccount::where('uni_id', $this->uniId)->value('id'))->assertOk();
    }

    private function connect(string $key, string $exchange = 'binance')
    {
        Sanctum::actingAs(UserCredential::query()->find($this->uniId));

        return $this->postJson("/api/exchange/{$exchange}", ['name' => 'Again '.$key, 'api_key' => $key, 'secret_key' => 's'])
            ->assertStatus(201);
    }

    public function test_the_same_key_comes_back_switched_off(): void
    {
        $this->adminSwitch(false);
        $this->disconnect();
        $this->connect('first-key')->assertJsonPath('reconnected', true)->assertJsonPath('account.enabled', false);
    }

    public function test_a_new_key_comes_back_switched_off_too_and_again_after_that(): void
    {
        $this->adminSwitch(false);
        $this->disconnect();
        $this->connect('second-key')->assertJsonPath('account.enabled', false);
        $this->disconnect();
        $this->connect('third-key')->assertJsonPath('account.enabled', false);
    }

    public function test_switching_it_on_ends_it_for_every_key(): void
    {
        $this->adminSwitch(false);
        $this->disconnect();
        $this->connect('second-key');
        $this->adminSwitch(true, BinanceAccount::where('uni_id', $this->uniId)->value('id'));
        $this->disconnect();
        $this->connect('first-key')->assertJsonPath('account.enabled', true);
    }

    public function test_an_account_switched_off_by_anything_else_still_comes_back_on(): void
    {
        // A finished billing pause or a lifted suspension: off, but not by hand.
        BinanceAccount::whereKey($this->id)->update(['enabled' => 0]);
        $this->disconnect();
        $this->connect('first-key')->assertJsonPath('account.enabled', true);
    }

    public function test_another_customer_is_not_affected(): void
    {
        $this->adminSwitch(false);
        $this->uniId = $this->makeUser();
        $this->connect('someone-elses-key')->assertJsonPath('account.enabled', true);
    }

    public function test_the_team_notice_and_the_answer_say_trading_is_off(): void
    {
        $this->adminSwitch(false);
        $this->disconnect();
        $res = $this->connect('first-key');

        $this->assertStringContainsString('switched off', $res->json('message'));
        $this->assertArrayNotHasKey('switched_off_at', $res->json('account'));
        Mail::assertSent(ExchangeConnectedNotice::class, fn ($m) => $m->stillOff
            && str_contains($m->envelope()->subject, 'still OFF')
            && str_contains($m->render(), 'switched off by hand'));
    }

    public function test_an_ordinary_connect_says_nothing_about_it(): void
    {
        $this->disconnect();
        $this->connect('first-key')->assertJsonPath('message', 'Binance account reconnected');
        Mail::assertSent(ExchangeConnectedNotice::class, fn ($m) => ! $m->stillOff
            && ! str_contains($m->render(), 'switched off by hand'));
    }
}
