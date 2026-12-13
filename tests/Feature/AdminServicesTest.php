<?php

namespace Tests\Feature;

use App\Services\Admin\ServiceBoard;
use App\Services\DevBot\SystemStatus;
use App\Services\System\HostProbe;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Admin → Services (2026-12-09): every service on the box in three groups —
 * Pixel Alpha, Pixel Pay, shared server — read-only, full admins only.
 * The box is a fake (FakeHostProbe): the test machine's own systemd, disk
 * and logs are not the server's.
 */
class AdminServicesTest extends EngineTestCase
{
    private FakeHostProbe $probe;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.engine.targets.local' => 'http://engine.test',
            'services.dev_bot.check_disk' => false,
        ]);
        Http::fake([
            'engine.test/health' => Http::response(['status' => 'ok', 'exchanges' => ['binance' => [], 'mexc' => [], 'bybit' => []],
                'pollers' => ['balances', 'positions', 'transfers', 'past-positions', 'mexc-history', 'bybit-history'],
                'retry_queue_depth' => 0, 'rate_limited_until' => null,
                'monthly_invoices' => ['enabled' => true, 'next' => '2027-01-01T16:00:00+07:00']]),
            'engine.test/*' => Http::response(['ok' => true]),
        ]);
        Cache::put(SystemStatus::HEARTBEAT_KEY, now()->timestamp, 600);
        \App\Services\Payments\TronGateway::markScanned(app(\App\Services\Payments\PaymentEnvironment::class)->tronNetworkFor(false));
        $this->probe = new FakeHostProbe;
        $this->app->instance(HostProbe::class, $this->probe);
    }

    private function as(string $type): array
    {
        $uni = $this->makeUser(['type' => $type, 'name' => 'Staff '.$type]);
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.\App\Models\UserCredential::where('uni_id', $uni)->firstOrFail()->createToken('t')->plainTextToken];
    }

    /** @return array<string, array> every item keyed by group:key */
    private function items(array $body): array
    {
        $out = [];
        foreach ($body['groups'] as $g) {
            foreach ($g['items'] as $i) {
                $out[$g['key'].':'.$i['key']] = $i;
            }
        }

        return $out;
    }

    public function test_it_reports_three_groups_and_only_full_admins_may_open_it(): void
    {
        $body = $this->getJson('/api/admin/services?fresh=1', $this->as('admin'))->assertOk()
            ->assertJsonPath('on_server', true)
            ->assertJsonPath('groups.0.key', 'pixel_alpha')
            ->assertJsonPath('groups.1.key', 'pixel_pay')
            ->assertJsonPath('groups.2.key', 'server')
            ->json();
        $items = $this->items($body);

        $this->assertSame('ok', $items['pixel_alpha:engine']['state']);
        $this->assertSame('ok', $items['pixel_pay:pay_api']['state']);
        $this->assertSame('ok', $items['server:unit:mysql']['state']);
        $this->assertSame('Database (MySQL)', $items['server:unit:mysql']['name']);
        $this->assertSame(55, $body['resources']['load']['pct']); // 5-minute load 1.1 on 2 cores
        $this->assertSame(2, $body['resources']['load']['cores']);
        $this->assertSame(50, $body['resources']['memory']['used_pct']);

        $this->getJson('/api/admin/services', $this->as('collaborator'))->assertForbidden();
        $this->getJson('/api/admin/services', $this->as('user'))->assertForbidden();
        $this->getJson('/api/admin/services', $this->as('submaster'))->assertForbidden();
    }

    public function test_a_stopped_engine_and_a_dead_pixel_pay_scheduler_are_problems_in_their_own_group(): void
    {
        $this->probe->units['sinegualerts-engine']['active'] = 'failed';
        $this->probe->modified[ServiceBoard::PAY_SCHEDULE_LOG] = now()->subMinutes(20)->timestamp;

        $body = $this->getJson('/api/admin/services?fresh=1', $this->as('admin'))->assertOk()->json();
        $items = $this->items($body);

        $this->assertSame('problem', $items['pixel_alpha:engine']['state']);
        $this->assertStringContainsString('STOPPED', $items['pixel_alpha:engine']['detail']);
        $this->assertSame('problem', $items['pixel_pay:pay_scheduler']['state']);
        // A Pixel Pay fault stays in Pixel Pay: no Pixel Alpha row reports it.
        $this->assertArrayNotHasKey('pixel_alpha:pay_scheduler', $items);
        $this->assertSame('problem', $body['summary']['status']);
        $this->assertSame(2, $body['summary']['problems']);
    }

    public function test_an_automatic_update_restart_and_a_pending_reboot_are_named_in_words(): void
    {
        $this->probe->update = ['at' => '2026-12-09T06:14:52+00:00', 'packages' => ['dbus', 'libc6', 'linux-image-6.8.0-155-generic', 'mysql-server-8.0']];
        $this->probe->units['mysql']['since'] = '2026-12-09T06:15:36+00:00';
        $this->probe->reboot = ['required' => true, 'since' => '2026-12-09T06:15:00+00:00', 'packages' => ['linux-image-6.8.0-155-generic', 'libc6', 'dbus']];

        $items = $this->items($this->getJson('/api/admin/services?fresh=1', $this->as('admin'))->assertOk()->json());

        $this->assertSame('the automatic update', $items['server:unit:mysql']['restarted_by']);
        $this->assertNull($items['server:unit:nginx']['restarted_by']); // started months before
        $updates = $items['server:updates'];
        $this->assertSame('warning', $updates['state']);
        $this->assertStringContainsString('D-Bus, C library, Linux kernel, MySQL', $updates['detail']);
        $this->assertStringContainsString('RESTART is needed to finish installing Linux kernel, C library, D-Bus', $updates['lines'][0]);
    }

    public function test_a_fixed_update_time_is_fine_and_a_random_one_is_flagged(): void
    {
        $items = $this->items($this->getJson('/api/admin/services?fresh=1', $this->as('admin'))->assertOk()->json());
        $this->assertSame('ok', $items['server:updates']['state']);
        $this->assertStringContainsString('every day at 06:05 UTC, a quiet minute between signals', end($items['server:updates']['lines']));
        $this->assertStringContainsString('Next: 10 Dec 06:05 UTC', end($items['server:updates']['lines']));

        // Ubuntu's default: 06:00 plus up to an hour.
        $this->probe->timer = ['calendar' => '*-*-* 6:00', 'random_delay_seconds' => 3600, 'next' => null];
        $items = $this->items($this->getJson('/api/admin/services?fresh=1', $this->as('admin'))->assertOk()->json());
        $this->assertSame('warning', $items['server:updates']['state']);
        $this->assertStringContainsString('random time between 06:00 and 07:00 UTC', end($items['server:updates']['lines']));
    }

    public function test_a_unit_name_with_a_dot_is_still_a_service(): void
    {
        $this->assertSame('php8.3-fpm.service', HostProbe::unitId('php8.3-fpm'));
        $this->assertSame('nginx.service', HostProbe::unitId('nginx'));
        $this->assertSame('certbot.timer', HostProbe::unitId('certbot.timer'));
        $this->assertSame('pixel-telegram-watch.service', HostProbe::unitId('pixel-telegram-watch.service'));
    }

    public function test_systemd_time_spans_read_as_seconds(): void
    {
        $this->assertSame(0, HostProbe::span('0'));
        $this->assertSame(3600, HostProbe::span('1h'));
        $this->assertSame(5400, HostProbe::span('1h 30min'));
        $this->assertSame(45, HostProbe::span('45s'));
        $this->assertSame(1, HostProbe::span('1s'));
        $this->assertSame(43200, HostProbe::span('12h'));
        $this->assertNull(HostProbe::span(''));
        $this->assertNull(HostProbe::span('soon'));
    }

    public function test_certificates_turn_amber_then_red_as_they_near_expiry(): void
    {
        $this->probe->certs = ['pixel-alpha.com' => now()->addDays(12)->timestamp, 'pay.pixel-alpha.com' => now()->addDays(3)->timestamp];

        $items = $this->items($this->getJson('/api/admin/services?fresh=1', $this->as('admin'))->assertOk()->json());

        $this->assertSame('warning', $items['server:cert:pixel-alpha.com']['state']);
        $this->assertSame('problem', $items['server:cert:pay.pixel-alpha.com']['state']);
    }

    public function test_log_errors_are_counted_without_sql_emails_or_signatures(): void
    {
        // The real parser over a fixture file.
        $log = storage_path('framework/testing-services-laravel.log');
        @mkdir(dirname($log), 0777, true);
        $t = now('UTC')->subHour()->format('Y-m-d H:i:s');
        $old = now('UTC')->subDays(3)->format('Y-m-d H:i:s');
        file_put_contents($log, implode("\n", [
            "[{$old}] production.ERROR: Something from three days ago",
            "[{$t}] production.ERROR: SQLSTATE[HY000] [2002] Connection refused (Connection: mysql, Host: 127.0.0.1, SQL: select * from user_credentials where email = jane@example.com)",
            "[{$t}] production.ERROR: SQLSTATE[HY000] [2002] Connection refused (Connection: mysql, SQL: select 1)",
            "[{$t}] production.ERROR: Could not mail jane@example.com {\"exception\":\"[object] ...\"}",
            "[{$t}] production.INFO: fine",
            '#0 stack frame line',
        ]));
        $e = (new HostProbe)->appLogErrors($log, 24);
        @unlink($log);

        $this->assertSame(3, $e['count']);
        $this->assertSame(2, $e['top'][0]['count']);
        $this->assertSame('SQLSTATE[HY000] [2002] Connection refused', $e['top'][0]['message']);
        $this->assertSame('Could not mail [email]', $e['top'][1]['message']);
        $this->assertStringNotContainsString('jane@', json_encode($e));

        $this->assertSame('GET /fapi/v2/account?timestamp=1&signature=…',
            HostProbe::shortMessage('GET /fapi/v2/account?timestamp=1&signature=abcdef0123456789'));
    }

    public function test_the_engine_error_row_shows_the_latest_line_and_api_errors_list_their_messages(): void
    {
        $this->probe->journal = ['count' => 2, 'last_at' => '2026-12-08T15:00:01+00:00',
            'last' => '2026-12-08 15:00:01,392 ERROR   [account_2] [Binance] POST /fapi/v1/leverage: 400 for url: https://fapi.binance.com/fapi/v1/leverage?signature=deadbeef'];
        $this->probe->appErrors = ['count' => 3, 'top' => [['message' => 'SQLSTATE[HY000] [2002] Connection refused', 'count' => 3, 'last_at' => '2026-12-09T06:15:30+00:00']]];

        $body = $this->getJson('/api/admin/services?fresh=1', $this->as('admin'))->assertOk();
        $items = $this->items($body->json());

        $this->assertSame('warning', $items['pixel_alpha:engine_errors']['state']);
        $this->assertStringStartsWith('Latest (8 Dec 15:00 UTC): [account_2] [Binance] POST /fapi/v1/leverage', $items['pixel_alpha:engine_errors']['lines'][0]);
        $this->assertStringNotContainsString('deadbeef', $body->getContent());
        $this->assertSame('3× SQLSTATE[HY000] [2002] Connection refused (last 9 Dec 06:15 UTC)', $items['pixel_alpha:api_errors']['lines'][0]);
    }

    public function test_off_the_server_every_host_check_is_unknown_and_nothing_breaks(): void
    {
        $this->probe->onServer = false;

        $body = $this->getJson('/api/admin/services?fresh=1', $this->as('admin'))->assertOk()
            ->assertJsonPath('on_server', false)
            ->assertJsonPath('resources', null)
            ->json();
        $items = $this->items($body);

        $this->assertSame('unknown', $items['server:unit:nginx']['state']);
        $this->assertSame('unknown', $items['pixel_pay:pay']['state']);
        // The checks that do not need the box still answer.
        $this->assertSame('ok', $items['pixel_alpha:engine']['state']);
        $this->assertSame('ok', $items['pixel_alpha:scheduler']['state']);
    }

    /** Engine /health as an engine from 2026-12-13 on answers it (cached, so the setUp fake is not asked). */
    private function engineHealth(array $inFlight, array $coinQueue): void
    {
        Cache::put('engine:health', ['status' => 'ok', 'exchanges' => ['binance' => [], 'mexc' => [], 'bybit' => []],
            'pollers' => ['balances', 'positions', 'transfers', 'past-positions', 'mexc-history', 'bybit-history'],
            'retry_queue_depth' => 0, 'rate_limited_until' => null,
            'in_flight' => $inFlight + ['accepted_not_finished' => 0, 'jobs_running' => 0, 'started_at' => '2026-12-13T06:05:40Z', 'last_restart' => null],
            'coin_queue' => $coinQueue + ['waited' => 0, 'out_of_turn' => 0, 'longest_wait_ms' => 0, 'waiting' => []],
        ], 30);
    }

    public function test_the_signal_queue_row_says_what_the_engine_is_doing(): void
    {
        $this->engineHealth(['jobs_running' => 2], ['waited' => 3, 'longest_wait_ms' => 640.4, 'waiting' => ['LTCUSDT' => 1]]);

        $row = $this->items($this->getJson('/api/admin/services?fresh=1', $this->as('admin'))->assertOk()->json())['pixel_alpha:signal_queue'];
        $this->assertSame('ok', $row['state']);
        $this->assertSame('Signals in progress', $row['name']);
        $this->assertSame('2 signals running, 1 waiting for their coin, longest wait for a coin 640 ms', $row['detail']);
        $this->assertContains('Waiting now: LTCUSDT 1', $row['lines']);
        $this->assertContains('Counts since the engine started, 13 Dec 06:05 UTC', $row['lines']);
    }

    public function test_a_signal_out_of_turn_or_left_by_a_restart_turns_the_row_amber(): void
    {
        $this->engineHealth(['last_restart' => [
            'at' => '2026-12-13T06:05:40Z',
            'rerun' => ['EXIT_LONG LTCUSDT · Binance · 13 Dec 06:05:02 UTC'],
            'reported' => ['BUY RENDERUSDT · Binance · 13 Dec 06:05:01 UTC'],
        ]], ['out_of_turn' => 1]);

        $row = $this->items($this->getJson('/api/admin/services?fresh=1', $this->as('admin'))->json())['pixel_alpha:signal_queue'];
        $this->assertSame('warning', $row['state']);
        $this->assertStringContainsString('1 waited too long and ran out of turn', $row['detail']);
        $this->assertStringContainsString('1 signal left by the last restart to check', $row['detail']);
        $this->assertContains('Run again after the restart: EXIT_LONG LTCUSDT · Binance · 13 Dec 06:05:02 UTC', $row['lines']);
        $this->assertContains('Left by the restart, check Open positions: BUY RENDERUSDT · Binance · 13 Dec 06:05:01 UTC', $row['lines']);
    }

    public function test_an_older_engine_leaves_the_signal_queue_row_unknown(): void
    {
        $row = $this->items($this->getJson('/api/admin/services?fresh=1', $this->as('admin'))->json())['pixel_alpha:signal_queue'];
        $this->assertSame('unknown', $row['state']);
        $this->assertSame('this engine version does not report it', $row['detail']);
    }

    public function test_it_never_returns_a_secret(): void
    {
        config(['services.engine.admin_secret' => 'engine-admin-secret-xyz']);

        $content = $this->getJson('/api/admin/services?fresh=1', $this->as('admin'))->assertOk()->getContent();

        foreach ([$this->engineSecret, 'engine-admin-secret-xyz'] as $secret) {
            $this->assertStringNotContainsString($secret, $content);
        }
    }
}

/** A healthy box, editable per test. */
class FakeHostProbe extends HostProbe
{
    public bool $onServer = true;

    public array $units;

    public ?array $update = null;

    public ?array $reboot = ['required' => false, 'since' => null, 'packages' => []];

    public ?array $timer = ['calendar' => '*-*-* 06:05:00 UTC', 'random_delay_seconds' => 0, 'next' => '2026-12-10T06:05:00+00:00'];

    public array $certs;

    public array $modified = [];

    public ?array $journal = ['count' => 0, 'last' => null, 'last_at' => null];

    public ?array $appErrors = ['count' => 0, 'top' => []];

    public function __construct()
    {
        $unit = fn (string $sub = 'running') => ['load' => 'loaded', 'active' => 'active', 'sub' => $sub,
            'since' => '2026-10-17T18:16:40+00:00', 'restarts' => 0, 'result' => 'success', 'last_exit' => null];
        $this->units = [
            'sinegualerts-engine' => $unit(),
            'pixel-telegram.timer' => $unit('waiting'),
            'pixel-telegram-watch.timer' => $unit('waiting'),
            'pixel-telegram-watch.service' => ['last_exit' => now()->subMinute()->toIso8601String()] + $unit('dead'),
            'nginx' => $unit(), 'mysql' => $unit(), 'php8.3-fpm' => $unit(), 'cron' => $unit(),
            'ufw' => $unit('exited'), 'certbot.timer' => $unit('waiting'),
        ];
        $this->certs = ['pixel-alpha.com' => now()->addDays(60)->timestamp, 'pay.pixel-alpha.com' => now()->addDays(60)->timestamp];
        $this->modified = [ServiceBoard::PAY_SCHEDULE_LOG => now()->subSeconds(20)->timestamp];
    }

    public function available(): bool
    {
        return $this->onServer;
    }

    public function units(array $units): ?array
    {
        return $this->onServer ? array_intersect_key($this->units, array_flip($units)) : null;
    }

    public function loadAverage(): ?array
    {
        return $this->onServer ? [0.4, 1.1, 0.9] : null;
    }

    public function cores(): ?int
    {
        return $this->onServer ? 2 : null;
    }

    public function memory(): ?array
    {
        return $this->onServer ? ['total' => 8 * 1073741824, 'available' => 4 * 1073741824] : null;
    }

    public function disk(): ?array
    {
        return $this->onServer ? ['total' => 100e9, 'free' => 95e9] : null;
    }

    public function uptimeSeconds(): ?int
    {
        return $this->onServer ? 86400 * 52 : null;
    }

    public function rebootRequired(): ?array
    {
        return $this->onServer ? $this->reboot : null;
    }

    public function lastAutomaticUpdate(): ?array
    {
        return $this->onServer ? $this->update : null;
    }

    public function updateTimer(): ?array
    {
        return $this->onServer ? $this->timer : null;
    }

    public function certificateExpiry(string $domain): ?int
    {
        return $this->onServer ? ($this->certs[$domain] ?? null) : null;
    }

    public function httpGet(string $host, string $path = '/'): ?array
    {
        if (! $this->onServer) {
            return null;
        }

        return ['status' => 200, 'ms' => 40, 'json' => $path === '/api/maintenance-status' ? ['maintenance_mode' => false] : null];
    }

    public function fileModifiedAt(string $path): ?int
    {
        return $this->onServer ? ($this->modified[$path] ?? null) : null;
    }

    public function fileExists(string $path): ?bool
    {
        return $this->onServer ? true : null;
    }

    public function journalErrors(string $unit, int $hours): ?array
    {
        return $this->onServer ? $this->journal : null;
    }

    public function appLogErrors(string $path, int $hours): ?array
    {
        return $this->appErrors ?? parent::appLogErrors($path, $hours);
    }
}
