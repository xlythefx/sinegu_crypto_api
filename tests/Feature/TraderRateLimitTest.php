<?php

namespace Tests\Feature;

use App\Models\UserCredential;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;

/**
 * Limits on what ONE signed-in trader may repeat (2026-12-19 audit).
 *
 * Until then the signed-in group carried no limiter at all, so a stolen
 * bearer token could guess the account's password at bcrypt speed through
 * change-password or the email-change check, and a loop of connects mailed
 * the team once per turn. The limiters are NAMED and keyed on the user, so
 * they never share a bucket with each other or with the pay sheet's poll.
 *
 * Extends DiscordTestCase for makeUser() + userHeaders().
 */
class TraderRateLimitTest extends DiscordTestCase
{
    /** The USDT contract: a real, checksum-valid TRON address. */
    private const TRON = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function trader(array $overrides = []): array
    {
        $uniId = $this->makeUser($overrides);

        return [$uniId, $this->userHeaders($uniId)];
    }

    public function test_the_sixth_wrong_password_in_a_minute_is_throttled(): void
    {
        [, $headers] = $this->trader();
        $body = ['current_password' => 'not-it', 'new_password' => 'new-secret-1', 'new_password_confirmation' => 'new-secret-1'];

        for ($i = 1; $i <= 5; $i++) {
            $this->putJson('/api/user/password', $body, $headers)
                ->assertStatus(422)
                ->assertJsonPath('error_code', 'INVALID_PASSWORD');
        }

        $this->putJson('/api/user/password', $body, $headers)->assertStatus(429);
    }

    public function test_password_guesses_through_the_email_change_are_throttled_too(): void
    {
        [, $headers] = $this->trader(['email' => 'owner@test.local']);
        $body = ['name' => 'Owner', 'email' => 'elsewhere@test.local', 'current_password' => 'not-it'];

        for ($i = 1; $i <= 5; $i++) {
            $this->putJson('/api/user/profile', $body, $headers)
                ->assertStatus(422)
                ->assertJsonPath('error_code', 'INVALID_PASSWORD');
        }

        $this->putJson('/api/user/profile', $body, $headers)->assertStatus(429);
    }

    public function test_one_trader_being_throttled_does_not_touch_another(): void
    {
        [, $first] = $this->trader();
        [, $second] = $this->trader();
        $body = ['current_password' => 'not-it', 'new_password' => 'new-secret-1', 'new_password_confirmation' => 'new-secret-1'];

        for ($i = 1; $i <= 6; $i++) {
            $this->putJson('/api/user/password', $body, $first);
        }

        $this->app['auth']->forgetGuards();
        $this->putJson('/api/user/password', $body, $second)->assertStatus(422);
    }

    /**
     * Laravel keys every plain `throttle:N,1` on the user alone, so all of a
     * trader's numeric throttles used to share ONE counter: ten refused
     * calls to one route locked them out of an unrelated one.
     */
    public function test_one_routes_limit_does_not_use_up_anothers(): void
    {
        [, $headers] = $this->trader();

        for ($i = 1; $i <= 10; $i++) {
            // Not a tester: refused 403 by the controller, but counted.
            $this->postJson('/api/user/positions/refresh', [], $headers)->assertStatus(403);
        }

        $status = $this->postJson('/api/user/discord/link', [], $headers)->getStatusCode();
        $this->assertNotSame(429, $status, 'the Discord link route was throttled by the positions-refresh counter');
    }

    public function test_an_email_that_is_taken_is_only_said_after_the_password_is_right(): void
    {
        $this->makeUser(['email' => 'taken@test.local']);
        [, $headers] = $this->trader(['email' => 'owner@test.local']);

        // Wrong password: the answer is about the password, not the address.
        $this->putJson('/api/user/profile', [
            'name' => 'Owner', 'email' => 'taken@test.local', 'current_password' => 'not-it',
        ], $headers)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVALID_PASSWORD')
            ->assertJsonMissingPath('errors.email');

        // Right password: now the address is refused as taken, nothing parked.
        $this->putJson('/api/user/profile', [
            'name' => 'Owner', 'email' => 'taken@test.local', 'current_password' => 'secret-password',
        ], $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->assertNull(DB::table('user_credentials')->where('email', 'owner@test.local')->value('pending_email'));
    }

    public function test_an_eleventh_payout_wallet_is_refused(): void
    {
        [, $headers] = $this->trader();
        $wallet = ['network' => 'TRC20', 'address' => self::TRON, 'name' => 'Main'];

        for ($i = 1; $i <= 10; $i++) {
            $this->postJson('/api/payout-methods/wallets', $wallet, $headers)->assertStatus(201);
        }

        $this->postJson('/api/payout-methods/wallets', $wallet, $headers)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'PAYOUT_LIMIT');
    }

    public function test_an_eleventh_bank_account_is_refused(): void
    {
        [, $headers] = $this->trader();

        for ($i = 1; $i <= 10; $i++) {
            $this->postJson('/api/payout-methods/banks', ['label' => "Bank {$i}"], $headers)->assertStatus(201);
        }

        $this->postJson('/api/payout-methods/banks', ['label' => 'One more'], $headers)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'PAYOUT_LIMIT');
    }

    public function test_a_payout_wallet_needs_a_real_tron_address(): void
    {
        [, $headers] = $this->trader();

        // One character off the real contract: passes a shape check, fails the checksum.
        $typo = substr(self::TRON, 0, -1).'u';
        $this->postJson('/api/payout-methods/wallets', ['network' => 'TRC20', 'address' => $typo, 'name' => 'Main'], $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors('address');

        $this->postJson('/api/payout-methods/wallets', ['network' => 'ERC20', 'address' => self::TRON, 'name' => 'Main'], $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors('network');

        $this->postJson('/api/payout-methods/wallets', ['network' => 'TRC20', 'address' => ' '.self::TRON.' ', 'name' => 'Main'], $headers)
            ->assertStatus(201)
            ->assertJsonPath('wallet.address', self::TRON);
    }

    public function test_a_new_profile_image_replaces_the_old_file(): void
    {
        Storage::fake('public');
        [$uniId, $headers] = $this->trader();

        $this->post('/api/user/image', ['type' => 'profile', 'image' => UploadedFile::fake()->image('a.png')], $headers)
            ->assertOk();
        $first = UserCredential::find($uniId)->getRawOriginal('user_profile');

        $this->app['auth']->forgetGuards();
        $this->post('/api/user/image', ['type' => 'profile', 'image' => UploadedFile::fake()->image('b.png')], $headers)
            ->assertOk();
        $second = UserCredential::find($uniId)->getRawOriginal('user_profile');

        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);
        $this->assertCount(1, Storage::disk('public')->allFiles('profiles'));
    }

    /**
     * Every `throttle:N,M` in the route table carries its own prefix. A bare
     * one keys on the caller alone, so all of a caller's bare throttles share
     * ONE counter: reaching one route's limit locks them out of the others.
     * A new route that forgets the prefix fails here.
     */
    public function test_no_route_shares_a_throttle_counter_by_accident(): void
    {
        $bare = [];
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && preg_match('/^throttle:\d+,\d+$/', $middleware)) {
                    $bare[] = implode('|', $route->methods()).' '.$route->uri().' ('.$middleware.')';
                }
            }
        }

        $this->assertSame([], $bare, "Routes with a numeric throttle and no prefix (write throttle:N,M,name):\n".implode("\n", $bare));
    }
}
