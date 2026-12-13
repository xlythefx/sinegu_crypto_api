<?php

namespace Tests\Feature;

use App\Models\UserCredential;
use App\Services\Admin\EngineSettings;
use Illuminate\Support\Facades\Http;

/**
 * Admin → Bot Engine → Settings (2026-12-13): the bot's settings as the
 * engine reports them, and the warnings where the website and the bot
 * disagree. Read-only, full admins only, never a secret value.
 */
class AdminEngineSettingsTest extends EngineTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.engine.admin_secret' => 'admin-own-key',
            'services.engine.min_deposit' => 1000,
            'services.engine.test_webhook_secret' => null,
            'services.engine.submaster_webhook_secret' => 'sub-key',
            'exchanges.staff_only' => ['mexc', 'bybit'],
        ]);
    }

    private function headers(string $type = 'admin'): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.UserCredential::find($this->makeUser(['type' => $type]))->createToken('t')->plainTextToken];
    }

    /** The engine's answer, every value in agreement with the website unless overridden. */
    private function engine(array $overrides = []): array
    {
        $values = $overrides + [
            'exchanges' => ['binance'],
            'test_feed' => false,
            'submaster_feed' => true,
            'taker_fee_rates' => ['binance' => 0.0005, 'mexc' => 0.0002, 'bybit' => 0.00055],
            'min_deposit' => 1000.0,
            'retry_enabled' => true,
            'run_pollers' => true,
            'report_timezone' => 'UTC',
            'telegram_enabled' => true,
            'telegram_bot_token' => true,
            'telegram_chat_id' => true,
            'telegram_admin_chat_id' => true,
            'admin_secret_own' => true,
            'engine_secret' => true,
        ];

        return [
            'success' => true,
            'started_at' => '2026-12-13T02:36:00Z',
            'groups' => [[
                'id' => 'all', 'title' => 'All',
                'items' => array_map(
                    fn ($k, $v) => ['key' => $k, 'label' => $k, 'value' => $v, 'unit' => 'text', 'env' => null],
                    array_keys($values), $values,
                ),
            ]],
        ];
    }

    private function fakeEngine(array $overrides = []): void
    {
        Http::fake(['127.0.0.1:5010/admin/settings' => Http::response($this->engine($overrides))]);
    }

    public function test_the_card_shows_the_bot_settings_with_no_warning_when_both_agree(): void
    {
        $this->fakeEngine();

        $this->getJson('/api/admin/engine/settings', $this->headers())
            ->assertOk()
            ->assertJsonPath('reachable', true)
            ->assertJsonPath('started_at', '2026-12-13T02:36:00Z')
            ->assertJsonPath('groups.0.items.0.key', 'exchanges')
            ->assertJsonPath('checks', []);

        Http::assertSent(fn ($request) => $request->hasHeader('X-Admin-Secret', 'admin-own-key'));
    }

    public function test_every_disagreement_is_named_with_its_fix(): void
    {
        config(['exchanges.staff_only' => ['bybit']]);
        $this->makeAccount($this->makeUser(), [], 'bybit');
        $this->fakeEngine([
            'min_deposit' => 500.0,
            'taker_fee_rates' => ['binance' => 0.0004, 'mexc' => 0.0002, 'bybit' => 0.00055],
            'admin_secret_own' => false,
            'test_feed' => true,
            'submaster_feed' => false,
            'telegram_admin_chat_id' => false,
            'report_timezone' => 'Asia/Manila',
            'retry_enabled' => false,
            'run_pollers' => false,
        ]);

        $checks = collect($this->getJson('/api/admin/engine/settings', $this->headers())->assertOk()->json('checks'));
        $byKey = $checks->groupBy('key');

        $this->assertStringContainsString('$500', $byKey['min_deposit'][0]['detail']);
        $this->assertStringContainsString('0.04%', $byKey['taker_fee_rates'][0]['detail']);
        // MEXC is open to customers here and not traded: a fault. Bybit is
        // staff-only with one account connected: worth knowing.
        $this->assertSame('warning', $byKey['exchanges']->firstWhere('title', 'Customers can connect MEXC, but the bot does not trade it')['level']);
        $this->assertSame('info', $byKey['exchanges']->firstWhere('title', 'Bybit is off in the bot')['level']);
        $this->assertStringContainsString('1 account is', $byKey['exchanges']->firstWhere('level', 'info')['detail']);
        foreach (['admin_secret_own', 'test_feed', 'submaster_feed', 'telegram_admin_chat_id', 'report_timezone', 'retry_enabled', 'run_pollers'] as $key) {
            $this->assertSame('warning', $byKey[$key][0]['level'] ?? null, $key);
        }
    }

    public function test_a_silent_engine_is_unreachable_not_an_error(): void
    {
        Http::fake(['127.0.0.1:5010/*' => Http::response([], 500)]);
        $this->getJson('/api/admin/engine/settings', $this->headers())
            ->assertOk()
            ->assertJsonPath('reachable', false)
            ->assertJsonPath('groups', []);
    }

    public function test_full_admins_only(): void
    {
        $this->fakeEngine();
        $this->getJson('/api/admin/engine/settings', $this->headers('collaborator'))->assertStatus(403);
        $this->getJson('/api/admin/engine/settings', $this->headers('user'))->assertStatus(403);
    }

    public function test_an_engine_without_the_newer_keys_raises_nothing(): void
    {
        // An older engine names fewer settings: a missing one is not a fault.
        $this->assertSame([], app(EngineSettings::class)->checks(['exchanges' => ['binance', 'mexc', 'bybit']]));
    }
}
