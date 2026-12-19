<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\RateLimiter;

/**
 * How many code emails one account may trigger, and one address may receive.
 *
 * The verification and reset mails each had a 60-second cooldown and nothing
 * above it (2026-12-19 audit): a signed-in but never-verified account could
 * resend once a minute for the 30 days its token lives, about 1,440 mails a
 * day, from the same mailbox that sends invoices and pause notices. The
 * cooldown stays; this is the ceiling over it.
 *
 * Counted per ACCOUNT (the sender) and per RECIPIENT (many accounts can aim an
 * email change at one inbox), per hour and per day. Cache counters, so a
 * cache flush only ever loosens the cap for the rest of its window.
 */
class MailSendCap
{
    public const PER_HOUR = 5;

    public const PER_DAY = 10;

    private const HOUR = 3600;

    private const DAY = 86400;

    /** True when one more send would pass a cap. Counts nothing. */
    public function reached(string $kind, string $uniId, string $recipient): bool
    {
        foreach ($this->buckets($kind, $uniId, $recipient) as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return true;
            }
        }

        return false;
    }

    /** Count one send that is about to go out. */
    public function count(string $kind, string $uniId, string $recipient): void
    {
        foreach ($this->buckets($kind, $uniId, $recipient) as [$key, , $seconds]) {
            RateLimiter::hit($key, $seconds);
        }
    }

    /** Seconds until a send is allowed again (at least 60 once a cap is met). */
    public function retryAfter(string $kind, string $uniId, string $recipient): int
    {
        $wait = 0;
        foreach ($this->buckets($kind, $uniId, $recipient) as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $wait = max($wait, RateLimiter::availableIn($key));
            }
        }

        return max(60, $wait);
    }

    /** @return array<int, array{0: string, 1: int, 2: int}> key, max, window seconds */
    private function buckets(string $kind, string $uniId, string $recipient): array
    {
        $who = 'user:'.$uniId;
        $to = 'to:'.sha1(strtolower(trim($recipient)));

        return [
            ["mailcap:{$kind}:h:{$who}", self::PER_HOUR, self::HOUR],
            ["mailcap:{$kind}:d:{$who}", self::PER_DAY, self::DAY],
            ["mailcap:{$kind}:h:{$to}", self::PER_HOUR, self::HOUR],
            ["mailcap:{$kind}:d:{$to}", self::PER_DAY, self::DAY],
        ];
    }
}
