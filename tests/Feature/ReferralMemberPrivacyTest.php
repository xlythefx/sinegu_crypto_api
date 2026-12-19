<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Services\ReferralService;
use Illuminate\Support\Facades\DB;

/**
 * What a REFERRER may read about the people they referred (owner decision,
 * 2026-12-19): a first name, when they joined, whether they are trading, and
 * the commission the referrer earns. Never their profit and loss, their fee
 * rates, what they owe, or their account id. The admin surface is unchanged.
 *
 * Extends DiscordTestCase for makeUser() / makeAccount() / userHeaders().
 */
class ReferralMemberPrivacyTest extends DiscordTestCase
{
    private const MEMBER_KEYS = [
        'commission',
        'last_earnings_month',
        'member_id',
        'name',
        'payment_release_status',
        'referred_at',
        'status',
        'your_fee',
    ];

    private const COMMISSION_KEYS = ['exchange', 'paid_commission', 'released_commission', 'unreleased_commission'];

    /** A referrer on 10% with one referred customer; returns [referrer, referred, tracking id]. */
    private function network(string $referredName = 'Maria Santos'): array
    {
        $referrer = $this->makeUser(['name' => 'Rhea Referrer', 'affiliate_percentage' => 10]);
        $referred = $this->makeUser(['name' => $referredName, 'realized_percentage' => 17.5]);

        DB::table('referral_codes')->insert([
            'user_uni_id' => $referrer, 'code' => 'RHEA'.substr($referrer, 0, 6), 'created_at' => now(),
        ]);
        $code = DB::table('referral_codes')->where('user_uni_id', $referrer)->value('code');
        $trackingId = DB::table('referral_tracking')->insertGetId([
            'referral_code' => $code,
            'referrer_uni_id' => $referrer,
            'referred_user_uni_id' => $referred,
            'created_at' => now(),
        ]);

        return [$referrer, $referred, $trackingId];
    }

    private function invoice(string $uniId, int $accountId, array $overrides = []): void
    {
        Invoice::create(array_merge([
            'user_id' => $uniId,
            'account_id' => $accountId,
            'exchange' => 'binance',
            'api_key' => DB::table('binance_accounts')->where('id', $accountId)->value('api_key'),
            'month_year' => '2026-10',
            'total_fee' => 200,
            'status' => 'paid',
            'due_date' => '2026-11-04',
        ], $overrides));
    }

    public function test_a_referrer_sees_a_first_name_and_their_commission_and_nothing_else(): void
    {
        [$referrer, $referred, $trackingId] = $this->network();
        $accountId = $this->makeAccount($referred);
        $this->invoice($referred, $accountId);
        DB::table('binance_pastpositions')->insert([
            'uni_id' => $referred,
            'api_key' => DB::table('binance_accounts')->where('id', $accountId)->value('api_key'),
            'symbol' => 'LTCUSDT',
            'position_side' => 'LONG',
            'position_amt' => 1,
            'entry_price' => 100,
            'exit_price' => 110,
            'realized_pnl' => 1234.56,
            'side' => 'SELL',
            'strategy' => 'ABCD-v1',
            'closed_at' => now(),
        ]);

        $response = $this->getJson('/api/referrals', $this->userHeaders($referrer))->assertOk();

        $member = $response->json('referrals.0');
        $keys = array_keys($member);
        sort($keys);
        $this->assertSame(self::MEMBER_KEYS, $keys);

        $this->assertSame($trackingId, $member['member_id']);
        $this->assertSame('Maria', $member['name']);
        $this->assertSame('active', $member['status']);
        $this->assertSame('2026-10', $member['last_earnings_month']);
        $this->assertEquals(20.0, $member['your_fee']);

        $commissionKeys = array_keys($member['commission'][0]);
        sort($commissionKeys);
        $this->assertSame(self::COMMISSION_KEYS, $commissionKeys);
        $this->assertEquals(20.0, $member['commission'][0]['paid_commission']);

        // Nothing about the person's money, rates or identity anywhere in the body.
        $body = $response->getContent();
        foreach ([$referred, 'Santos', '1234.56', '17.5', 'realized', 'pending_fee', 'paid_fee', 'has_overdue', 'payment_status'] as $leak) {
            $this->assertStringNotContainsString($leak, $body, "the referrer's payload carries \"{$leak}\"");
        }
    }

    public function test_an_unpaid_referred_customer_only_reads_as_not_active(): void
    {
        [$referrer, $referred] = $this->network();
        $accountId = $this->makeAccount($referred);
        $this->invoice($referred, $accountId, [
            'status' => 'pending', 'due_date' => now()->subDays(5)->toDateString(), 'total_fee' => 75,
        ]);

        $response = $this->getJson('/api/referrals', $this->userHeaders($referrer))->assertOk();

        $this->assertSame('inactive', $response->json('referrals.0.status'));
        $body = $response->getContent();
        foreach (['overdue', 'suspended', 'pending_commission'] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }
    }

    public function test_a_person_who_has_not_connected_reads_as_new(): void
    {
        [$referrer] = $this->network('Solo');

        $this->getJson('/api/referrals', $this->userHeaders($referrer))
            ->assertOk()
            ->assertJsonPath('referrals.0.status', 'new')
            ->assertJsonPath('referrals.0.name', 'Solo');
    }

    public function test_a_member_is_removed_by_the_listed_id_and_only_by_their_own_referrer(): void
    {
        [$referrer, , $trackingId] = $this->network();
        [$other] = $this->network('Someone Else');

        $this->postJson('/api/referrals/members/remove', ['member_id' => $trackingId], $this->userHeaders($other))
            ->assertStatus(404)
            ->assertJsonPath('error_code', 'REFERRAL_NOT_FOUND');
        $this->assertDatabaseHas('referral_tracking', ['id' => $trackingId]);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/referrals/members/remove', ['member_id' => $trackingId], $this->userHeaders($referrer))
            ->assertOk();
        $this->assertDatabaseMissing('referral_tracking', ['id' => $trackingId]);
    }

    public function test_the_older_remove_request_still_works_for_one_release(): void
    {
        [$referrer, $referred, $trackingId] = $this->network();

        $this->postJson('/api/referrals/members/remove', ['referred_user_uni_id' => $referred], $this->userHeaders($referrer))
            ->assertOk();
        $this->assertDatabaseMissing('referral_tracking', ['id' => $trackingId]);
    }

    public function test_the_admin_surface_still_carries_everything(): void
    {
        [$referrer, $referred] = $this->network();

        $member = app(ReferralService::class)->membersFor($referrer, '10', 'admin')['members'][0];

        $this->assertSame($referred, $member['user_uni_id']);
        $this->assertSame('Maria Santos', $member['name']);
        foreach (['realized_pnl', 'unrealized_pnl', 'realized_percentage', 'fee', 'payment_status', 'broker_breakdown'] as $key) {
            $this->assertArrayHasKey($key, $member);
        }
    }
}
