<?php

namespace App\Services\Admin;

use App\Services\EngineCache;
use App\Services\Exchanges\ExchangeSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Admin → Bot Engine → Settings (2026-12-13): what the bot runs with, read
 * from the engine (`GET /admin/settings`, its own .env as loaded at start),
 * and where the website and the bot disagree.
 *
 * Read-only. The engine sends credentials as set / not set only; nothing
 * here adds a value. A check is one plain sentence with the fix, and a
 * level: `warning` (something does not work the way the page says it does)
 * or `info` (true and worth knowing, nothing broken).
 */
class EngineSettings
{
    private const TIMEOUT = 3;

    /** @return array{reachable: bool, started_at: ?string, groups: list<array>, checks: list<array>} */
    public function read(): array
    {
        $engine = $this->fetch();
        if ($engine === null) {
            return ['reachable' => false, 'started_at' => null, 'groups' => [], 'checks' => []];
        }
        $groups = array_values(array_filter((array) ($engine['groups'] ?? []), 'is_array'));

        return [
            'reachable' => true,
            'started_at' => is_string($engine['started_at'] ?? null) ? $engine['started_at'] : null,
            'groups' => $groups,
            'checks' => $this->checks($this->values($groups)),
        ];
    }

    /**
     * Where the two halves disagree, or the bot runs in a way that silently
     * costs something. Each check names what to change.
     *
     * @param  array<string, mixed>  $v  setting key => value, from the engine
     * @return list<array{level: string, key: string, title: string, detail: string}>
     */
    public function checks(array $v): array
    {
        $checks = [];
        $add = function (string $level, string $key, string $title, string $detail) use (&$checks) {
            $checks[] = compact('level', 'key', 'title', 'detail');
        };

        // The minimum deposit: the bot refuses entries below its own figure,
        // the website's customer funnel counts who passes the website's.
        $site = (float) config('services.engine.min_deposit', 1000);
        if (isset($v['min_deposit']) && is_numeric($v['min_deposit']) && abs((float) $v['min_deposit'] - $site) > 0.005) {
            $add('warning', 'min_deposit', 'The website and the bot use different minimum deposits',
                'The bot lets an account trade from $'.self::money((float) $v['min_deposit'])
                .' deposited; the website counts customers as ready from $'.self::money($site)
                .'. Set ENGINE_MIN_DEPOSIT on the website to the bot\'s figure.');
        }

        // Fee rates: the channel's after-fee % (bot) and every after-fee
        // figure on the website must take the same fee off.
        foreach ((array) ($v['taker_fee_rates'] ?? []) as $exchange => $rate) {
            if (! ExchangeSchema::isSupported((string) $exchange) || ! is_numeric($rate)) {
                continue;
            }
            $ours = ExchangeSchema::for((string) $exchange)->takerFeeRate();
            if (abs((float) $rate - $ours) > 1e-9) {
                $label = ExchangeSchema::for((string) $exchange)->brokerLabel;
                $add('warning', 'taker_fee_rates', "The {$label} fee rate differs",
                    'The bot takes '.self::pct((float) $rate).' per side off the channel\'s percentages; the website takes '
                    .self::pct($ours).' off every after-fee figure. Make the two the same.');
            }
        }

        // Venues: open to customers but not traded is a real fault; closed
        // and not traded is a state worth seeing (accounts stay connected).
        $traded = array_map('strval', (array) ($v['exchanges'] ?? []));
        $staffOnly = (array) config('exchanges.staff_only', []);
        foreach (ExchangeSchema::supported() as $exchange) {
            if (in_array($exchange, $traded, true)) {
                continue;
            }
            $schema = ExchangeSchema::for($exchange);
            $connected = DB::table($schema->accountsTable)
                ->whereNull('deleted_at')->where('enabled', 1)->where('is_sandbox', 0)->count();
            if (! in_array($exchange, $staffOnly, true)) {
                $add('warning', 'exchanges', "Customers can connect {$schema->brokerLabel}, but the bot does not trade it",
                    "Signals on {$schema->brokerLabel} are refused. Add {$exchange} to the bot's BINANCE_ABCD_EXCHANGES, "
                    ."or make the venue staff-only again (EXCHANGES_STAFF_ONLY).");
            } elseif ($connected > 0) {
                $add('info', 'exchanges', "{$schema->brokerLabel} is off in the bot",
                    "{$connected} ".($connected === 1 ? 'account is' : 'accounts are')
                    ." still connected there: they keep their keys but get no trades until it is back on.");
            }
        }

        // The admin key: until it has its own, /admin/* opens with the
        // TradingView key, which sits at TradingView and in every .env.
        if (($v['admin_secret_own'] ?? true) === false) {
            $add('warning', 'admin_secret_own', 'The bot\'s admin key is the TradingView key',
                'Its control routes accept the key every alert carries. Set BINANCE_ABCD_ADMIN_SECRET on the bot and the same value as ENGINE_ADMIN_SECRET on the website (the deploy script writes both).');
        }

        // Feeds: the Webhooks page and the manual console read the website's
        // keys; the bot answers with its own.
        foreach ([
            ['test_feed', 'test_webhook_secret', 'test feed', 'ENGINE_TEST_WEBHOOK_SECRET', 'BINANCE_ABCD_TEST_WEBHOOK_SECRET'],
            ['submaster_feed', 'submaster_webhook_secret', 'sub-master feed', 'ENGINE_SUBMASTER_WEBHOOK_SECRET', 'BINANCE_ABCD_SUBMASTER_WEBHOOK_SECRET'],
        ] as [$key, $config, $name, $siteEnv, $botEnv]) {
            if (! array_key_exists($key, $v)) {
                continue;
            }
            $siteHas = (string) config("services.engine.{$config}", '') !== '';
            if ((bool) $v[$key] !== $siteHas) {
                $add('warning', $key, ucfirst($name).': the website and the bot disagree',
                    $siteHas
                        ? "The website has a {$name} key but the bot has the feed off, so its signals are refused. Set {$botEnv} on the bot."
                        : "The bot takes {$name} signals but the website has no key for it, so the manual console cannot send one. Set {$siteEnv} on the website.");
            }
        }

        // Ops alerts with no admin group go to the PUBLIC channel.
        if (($v['telegram_enabled'] ?? false) === true && ($v['telegram_bot_token'] ?? false) === true
            && ($v['telegram_chat_id'] ?? false) === true && ($v['telegram_admin_chat_id'] ?? true) === false) {
            $add('warning', 'telegram_admin_chat_id', 'Ops alerts would go to the public channel',
                'No admin group is set, so failures, account names and capped stacks are posted where anyone can read them. Set BINANCE_ABCD_TELEGRAM_ADMIN_CHAT_ID.');
        }

        // Recap days: the website and the track record use UTC days.
        if (isset($v['report_timezone']) && strtoupper((string) $v['report_timezone']) !== 'UTC') {
            $add('warning', 'report_timezone', 'Recaps use a different day than the website',
                'The bot cuts its daily recap in '.$v['report_timezone'].'; every page on the website uses UTC days, so a day\'s % would not match. Set BINANCE_ABCD_REPORT_TIMEZONE=UTC.');
        }

        if (($v['retry_enabled'] ?? true) === false) {
            $add('warning', 'retry_enabled', 'Failed orders are not tried again',
                'An order that fails on a timeout stays failed until someone acts. Set BINANCE_ABCD_RETRY_ENABLED=true.');
        }
        if (($v['run_pollers'] ?? true) === false) {
            $add('warning', 'run_pollers', 'Balances, positions and closed trades are not being read',
                'Dashboards, invoices and the stack limits all go stale. Set BINANCE_ABCD_RUN_POLLERS=true.');
        }
        if (($v['engine_secret'] ?? true) === false) {
            $add('warning', 'engine_secret', 'The bot has no key for the website',
                'It cannot read accounts or coins, so every signal is refused. Set BINANCE_ABCD_ENGINE_SECRET to the website\'s ENGINE_SECRET.');
        }

        return $checks;
    }

    /** @return array<string, mixed>|null */
    private function fetch(): ?array
    {
        $secret = EngineCache::adminSecret();
        if ($secret === '') {
            return null;
        }
        $base = rtrim((string) config('services.engine.targets.local', 'http://127.0.0.1:5010'), '/');
        try {
            $response = Http::withHeaders(['X-Admin-Secret' => $secret])->timeout(self::TIMEOUT)->get("{$base}/admin/settings");
        } catch (\Throwable) {
            return null;
        }
        $body = $response->successful() ? $response->json() : null;

        return is_array($body) ? $body : null;
    }

    /**
     * @param  list<array>  $groups
     * @return array<string, mixed>
     */
    private function values(array $groups): array
    {
        $values = [];
        foreach ($groups as $group) {
            foreach ((array) ($group['items'] ?? []) as $item) {
                if (is_array($item) && isset($item['key'])) {
                    $values[(string) $item['key']] = $item['value'] ?? null;
                }
            }
        }

        return $values;
    }

    private static function money(float $v): string
    {
        return number_format($v, fmod($v, 1.0) === 0.0 ? 0 : 2);
    }

    private static function pct(float $fraction): string
    {
        return rtrim(rtrim(number_format($fraction * 100, 4), '0'), '.').'%';
    }
}
