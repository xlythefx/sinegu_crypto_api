<?php

namespace Tests\Feature;

use App\Mail\EmailVerificationCode;
use App\Mail\PasswordResetCode;
use App\Services\Auth\MailSendCap;
use Illuminate\Support\Facades\Mail;

/**
 * The ceiling over the 60-second resend cooldown (2026-12-19 audit), and the
 * greeting of the one email a stranger can aim at someone else's inbox.
 *
 * Extends DiscordTestCase for makeUser() + userHeaders().
 */
class MailSendCapTest extends DiscordTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_verification_resends_stop_at_the_hourly_cap(): void
    {
        $uniId = $this->makeUser(['email' => 'new@test.local', 'email_verified' => 0]);
        $headers = $this->userHeaders($uniId);

        for ($i = 1; $i <= MailSendCap::PER_HOUR; $i++) {
            $this->postJson('/api/auth/email/resend', [], $headers)->assertOk();
            $this->travel(61)->seconds();
        }

        $this->postJson('/api/auth/email/resend', [], $headers)
            ->assertStatus(429)
            ->assertJsonPath('error_code', 'SEND_LIMIT');

        Mail::assertSentCount(MailSendCap::PER_HOUR);

        // The next hour opens it again.
        $this->travel(61)->minutes();
        $this->postJson('/api/auth/email/resend', [], $headers)->assertOk();
    }

    public function test_reset_codes_stop_at_the_hourly_cap_and_still_answer_the_same(): void
    {
        $this->makeUser(['email' => 'owner@test.local']);

        for ($i = 1; $i <= MailSendCap::PER_HOUR + 2; $i++) {
            $this->postJson('/api/auth/forgot-password', ['email' => 'owner@test.local'])
                ->assertOk()
                ->assertJsonPath('success', true);
            $this->travel(61)->seconds();
        }

        Mail::assertSent(PasswordResetCode::class, MailSendCap::PER_HOUR);
    }

    /**
     * Anyone can ask for a reset of any address. If the cap simply refused
     * past its limit, a stranger asking ten times would leave the owner
     * unable to reset for a day: told "a code is on its way", sent nothing.
     * Past the cap the mail slows to one per code window (15 minutes), so a
     * code that works is always in the owner's inbox, never more than that old.
     */
    public function test_a_stranger_cannot_use_the_cap_to_block_the_owners_reset(): void
    {
        $this->makeUser(['email' => 'owner@test.local']);

        // The stranger fills the hour.
        for ($i = 1; $i <= MailSendCap::PER_HOUR; $i++) {
            $this->postJson('/api/auth/forgot-password', ['email' => 'owner@test.local'])->assertOk();
            $this->travel(61)->seconds();
        }
        Mail::assertSent(PasswordResetCode::class, MailSendCap::PER_HOUR);

        // Still inside the live code's window: nothing more goes out…
        $this->postJson('/api/auth/forgot-password', ['email' => 'owner@test.local'])->assertOk();
        Mail::assertSent(PasswordResetCode::class, MailSendCap::PER_HOUR);

        // …but once that code has expired the owner's request is answered,
        // cap or no cap, and again a window later.
        $this->travel(16)->minutes();
        $this->postJson('/api/auth/forgot-password', ['email' => 'owner@test.local'])->assertOk();
        Mail::assertSent(PasswordResetCode::class, MailSendCap::PER_HOUR + 1);

        $this->travel(61)->seconds();
        $this->postJson('/api/auth/forgot-password', ['email' => 'owner@test.local'])->assertOk();
        Mail::assertSent(PasswordResetCode::class, MailSendCap::PER_HOUR + 1);

        $this->travel(16)->minutes();
        $this->postJson('/api/auth/forgot-password', ['email' => 'owner@test.local'])->assertOk();
        Mail::assertSent(PasswordResetCode::class, MailSendCap::PER_HOUR + 2);
    }

    public function test_an_email_change_to_a_flooded_address_is_refused(): void
    {
        // Several accounts aim their email change at one inbox.
        for ($i = 1; $i <= MailSendCap::PER_HOUR; $i++) {
            $uniId = $this->makeUser(['email' => "sender{$i}@test.local"]);
            $this->putJson('/api/user/profile', [
                'name' => 'Sender', 'email' => 'victim@test.local', 'current_password' => 'secret-password',
            ], $this->userHeaders($uniId))->assertOk();
        }

        $uniId = $this->makeUser(['email' => 'one-more@test.local']);
        $this->putJson('/api/user/profile', [
            'name' => 'Sender', 'email' => 'victim@test.local', 'current_password' => 'secret-password',
        ], $this->userHeaders($uniId))
            ->assertStatus(429)
            ->assertJsonPath('error_code', 'SEND_LIMIT');

        Mail::assertSent(EmailVerificationCode::class, MailSendCap::PER_HOUR);
    }

    public function test_the_code_email_greets_with_one_plain_word_only(): void
    {
        $html = (new EmailVerificationCode('Your account is locked, visit evil.example now', '123456', 15))->render();

        $this->assertStringContainsString('Hi Your,', $html);
        $this->assertStringNotContainsString('evil.example', $html);
        $this->assertStringNotContainsString('locked', $html);

        $this->assertStringContainsString('Hi José,', (new EmailVerificationCode('José María', '123456', 15))->render());
        $this->assertStringContainsString('Hi there,', (new EmailVerificationCode('https://evil.example', '123456', 15))->render());
    }

    public function test_sign_up_refuses_a_name_that_is_not_a_name(): void
    {
        $body = fn (string $name) => [
            'name' => $name,
            'email' => 'someone@test.local',
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
            'terms' => true,
            'terms_accepted' => true,
            'telegram' => 'some_one',
            'whatsapp' => '+66812345678',
        ];

        $this->postJson('/api/auth/register', $body('Visit https://evil.example/login'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->postJson('/api/auth/register', $body(str_repeat('a', 101)))
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->postJson('/api/auth/register', $body("José María O'Neil-Smith 2"))
            ->assertJsonMissingValidationErrors('name');
    }
}
