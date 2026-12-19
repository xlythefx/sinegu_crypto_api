<?php

namespace App\Providers;

use App\Services\Creatives\ClaudeAgent;
use App\Services\Creatives\ClaudeWriter;
use App\Services\Creatives\CreativeAgentModel;
use App\Services\Creatives\CreativeWriter;
use App\Services\Payments\PaymentEnvironment;
use App\Support\RetryingRateLimiter;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Singleton so the machine signals are read (and memoised) once per
        // process — every payment path must see the same verdict.
        $this->app->singleton(PaymentEnvironment::class, fn () => new PaymentEnvironment);

        // Admin → Creatives' AI writer. Tests bind a fake in its place, so the
        // suite never reaches Anthropic.
        $this->app->bind(CreativeWriter::class, ClaudeWriter::class);
        // …and its chat agent (Claude with tools). Same: tests bind a fake.
        $this->app->bind(CreativeAgentModel::class, ClaudeAgent::class);

        // Every throttle retries a cache write that lost a MySQL deadlock
        // (see RetryingRateLimiter). `extend`, not `singleton`: the cache
        // provider is deferred and would re-bind the stock limiter over ours
        // the first time it is asked for.
        $this->app->extend(CacheRateLimiter::class, fn ($limiter, $app) => new RetryingRateLimiter(
            $app->make('cache')->driver($app['config']->get('cache.limiter'))
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();

        // A scheduled job that ends with a failure code is told to the
        // developer error bot (a thrown error is told by the exception hook).
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Console\Events\ScheduledTaskFinished::class,
            function (\Illuminate\Console\Events\ScheduledTaskFinished $event): void {
                $code = $event->task->exitCode;
                if ($code !== null && (int) $code !== 0) {
                    app(\App\Services\DevBot\DevBotReporter::class)
                        ->scheduledFailure((string) ($event->task->description ?: $event->task->command), (int) $code);
                }
            },
        );
    }

    /**
     * Named limiters for the four unauthenticated auth writes; routes/api.php
     * binds them as `throttle:login` and so on.
     *
     * Each pairs a per-IP limit with a per-EMAIL one. The per-IP limit is the
     * old `throttle:N,1` and only ever slowed one machine: an attacker working
     * through a proxy pool answers from a fresh address every few requests
     * and never meets it, which until 2026-10-07 left credential stuffing
     * against one login, and "forgot → five guesses → forgot again" against
     * one reset code, bounded by nothing but patience. The per-email key is
     * what closes that: it counts every request that names the SAME account,
     * whoever sends it and from wherever, so the ceiling is per account per
     * minute rather than per source. Deliberately NOT suffixed with the IP —
     * that would be the per-IP limit again under another name.
     *
     * The price is a one-minute 429 for the real owner while someone hammers
     * their address. Accepted: the account itself is never locked, the window
     * is a minute, and the alternative is an attacker with unlimited guesses.
     *
     * A named limiter hashes `name + key`, so 'login|…' and 'forgot|…' never
     * share a bucket for the same address.
     */
    private function configureRateLimiting(): void
    {
        // Login: 10/min per IP is still generous for a person mistyping;
        // 5/min per account is the same ceiling the per-code attempt caps use.
        // An account here holds exchange API keys — this is the endpoint
        // credential stuffing aims at.
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(10)->by($request->ip()),
            Limit::perMinute(5)->by('login|'.$this->emailKey($request)),
        ]);

        // Register: a bot creating accounts has no legitimate rate at all.
        // There is no account to key on yet, so the IP alone.
        RateLimiter::for('register', fn (Request $request) => [
            Limit::perMinute(5)->by($request->ip()),
        ]);

        // Forgot SENDS MAIL on every accepted call, and reissuing the code is
        // how an attacker would try to buy more guesses — the per-email limit
        // is what stops the rotation. 2/min is one request and one "it did
        // not arrive" retry; PasswordResetController's 60 s cooldown sends
        // nothing for the second anyway.
        RateLimiter::for('forgot-password', fn (Request $request) => [
            Limit::perMinute(3)->by($request->ip()),
            Limit::perMinute(2)->by('forgot|'.$this->emailKey($request)),
        ]);

        // Reset sits ABOVE its per-code attempt cap
        // (PasswordResetController::MAX_ATTEMPTS, 5) on purpose: the cap is
        // what voids a guessed-at code, and it must be reachable before the
        // throttle hides it. These are the backstop against hammering many
        // accounts' codes from one IP, or one account's from many.
        RateLimiter::for('reset-password', fn (Request $request) => [
            Limit::perMinute(10)->by($request->ip()),
            Limit::perMinute(10)->by('reset|'.$this->emailKey($request)),
        ]);

        // The visitor counter's ping. Only the backstop that keeps a flood
        // from reaching PHP: VisitRecorder::FLOOD_PER_MINUTE (30) trips first,
        // drops the rest and marks the IP suspicious. A person opens a page
        // every few seconds at most.
        RateLimiter::for('visits', fn (Request $request) => [
            Limit::perMinute(120)->by('visits|'.$request->ip()),
        ]);

        // The AI connector (POST /api/mcp): per IP, BEFORE the key check, so
        // guessing keys is slow. The per-KEY limit (60/min, 3,000/day) is in
        // VerifyAiAccessKey — a throttle listed after it would be sorted to
        // run before it and could not see the key.
        RateLimiter::for('ai-guard', fn (Request $request) => [
            Limit::perMinute(120)->by('ai-guard|'.$request->ip()),
        ]);

        $this->configureTraderLimiting();
    }

    /**
     * What ONE signed-in trader may repeat (2026-12-19 audit). Until then the
     * signed-in group had no limiter at all — the framework adds a default
     * one only when asked, and a global one would also count the engine, the
     * provider webhooks and the PC agent, which share the `api` group.
     *
     * Named, and keyed on the user: a plain `throttle:N,1` keys on the user
     * ALONE, so every numeric throttle a person meets shares one counter
     * (ten polls of one route used up another route's ten). A named limiter
     * hashes its own name into the key.
     */
    private function configureTraderLimiting(): void
    {
        // Every place the CURRENT password is checked for a signed-in user:
        // change-password, and the email change inside the profile save. A
        // stolen bearer token must not turn either into a password oracle —
        // the password is what guards the email change. Both routes share
        // this one budget. Saving a profile WITHOUT a password (a name edit)
        // checks nothing and only meets the general write limit.
        RateLimiter::for('trader-password', function (Request $request) {
            $user = $this->userKey($request);

            if ($request->routeIs('user.profile.update') && ! $request->filled('current_password')) {
                return [Limit::perMinute(60)->by('profile|'.$user)];
            }

            return [
                Limit::perMinute(5)->by('pw|'.$user),
                Limit::perHour(20)->by('pw-hour|'.$user),
            ];
        });

        // Connecting an exchange mails the team, pings the engine and syncs
        // Discord roles on every success. A person connects once or twice.
        RateLimiter::for('exchange-connect', fn (Request $request) => [
            Limit::perMinute(6)->by('connect|'.$this->userKey($request)),
            Limit::perDay(20)->by('connect-day|'.$this->userKey($request)),
        ]);

        // Each upload writes up to 5 MB to disk.
        RateLimiter::for('profile-image', fn (Request $request) => [
            Limit::perMinute(10)->by('image|'.$this->userKey($request)),
        ]);

        // Every other trader write: far above what a person does by hand, low
        // enough that a script cannot grind on it.
        RateLimiter::for('trader-write', fn (Request $request) => [
            Limit::perMinute(60)->by('write|'.$this->userKey($request)),
        ]);
    }

    /** The signed-in user, else the IP (a limiter must never throw). */
    private function userKey(Request $request): string
    {
        return (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());
    }

    /**
     * The email a request names, normalised so "Bob@X.com " and "bob@x.com"
     * land in one bucket. '' when absent or not a string: validation refuses
     * that a step later, but the limiter runs first and must not throw.
     */
    private function emailKey(Request $request): string
    {
        $email = $request->input('email');

        return is_string($email) ? strtolower(trim($email)) : '';
    }
}
