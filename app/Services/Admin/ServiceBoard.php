<?php

namespace App\Services\Admin;

use App\Services\DevBot\SystemStatus;
use App\Services\EngineCache;
use App\Services\System\HostProbe;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Admin → Services (2026-12-09, the user: "a services dashboard"): is every
 * service on the box running, since when, and what went wrong lately.
 *
 * Reported in THREE groups, never one mixed list (CLAUDE.md, "One server,
 * two products"): Pixel Alpha, Pixel Pay, and the shared server. A Pixel Pay
 * fault must not read as a Pixel Alpha problem.
 *
 * Built from what already answers these questions — SystemStatus (the error
 * bot's /status), SignalHealth (the Signal Log banner) — plus HostProbe for
 * the box itself, so this page, /status and the Signal Log cannot disagree.
 * Read-only: nothing here starts or stops anything (Bot Engine keeps the
 * one restart button).
 */
class ServiceBoard
{
    public const CACHE_KEY = 'admin:services-board';

    public const CACHE_SECONDS = 15;

    public const ERROR_HOURS = 24;

    /** unit => what a person reads. The unit is the address; the label is the name. */
    public const SHARED_UNITS = [
        'nginx' => 'Web server (nginx)',
        'mysql' => 'Database (MySQL)',
        'php8.3-fpm' => 'PHP (both websites)',
        'cron' => 'Cron (starts both schedulers)',
        'ufw' => 'Firewall',
        'certbot.timer' => 'Certificate renewals',
    ];

    public const TELEGRAM_UNITS = ['pixel-telegram.timer', 'pixel-telegram-watch.timer', 'pixel-telegram-watch.service'];

    public const DOMAINS = ['pixel-alpha.com', 'pay.pixel-alpha.com'];

    public const PAY_HOST = 'pay.pixel-alpha.com';

    public const PAY_SCHEDULE_LOG = '/var/log/pixelpay-schedule.log';

    public const PAY_PHP_SOCKET = '/run/php/php8.3-fpm-pixelpay.sock';

    /** Pixel Pay's cron writes every minute; past this it has stopped. */
    public const PAY_SCHEDULER_STALE_SECONDS = 180;

    /** certbot renews at 30 days left: under 21 means it has been failing for over a week. */
    public const CERT_WARN_DAYS = 21;

    public const CERT_PROBLEM_DAYS = 7;

    /** A restart this close after an automatic update was that update. */
    private const UPDATE_RESTART_WINDOW_SECONDS = 240;

    public function __construct(
        private HostProbe $host,
        private SystemStatus $status,
        private SignalHealth $signals,
        private EngineCache $engine,
    ) {}

    public function board(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget(self::CACHE_KEY);
        }

        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => $this->build());
    }

    public function build(): array
    {
        $onServer = $this->host->available();
        $engineUnit = (string) config('services.engine.service', 'sinegualerts-engine');
        $units = $this->host->units(array_merge([$engineUnit], self::TELEGRAM_UNITS, array_keys(self::SHARED_UNITS))) ?? [];
        $update = $this->host->lastAutomaticUpdate();
        $checks = [];
        foreach ($this->status->checks() as $c) {
            $checks[$c['key']] = $c;
        }

        $groups = [
            ['key' => 'pixel_alpha', 'name' => 'Pixel Alpha', 'note' => null, 'items' => $this->pixelAlpha($units, $engineUnit, $checks, $update, $onServer)],
            ['key' => 'pixel_pay', 'name' => 'Pixel Pay', 'note' => 'Pixel Pay runs under its own account on this server, so its error log is not read from here.', 'items' => $this->pixelPay($onServer)],
            ['key' => 'server', 'name' => 'Shared server', 'note' => 'Used by both websites.', 'items' => $this->server($units, $update, $checks, $onServer)],
        ];

        $problems = 0;
        $warnings = 0;
        foreach ($groups as $g) {
            foreach ($g['items'] as $i) {
                $problems += $i['state'] === 'problem' ? 1 : 0;
                $warnings += $i['state'] === 'warning' ? 1 : 0;
            }
        }

        return [
            'checked_at' => now('UTC')->toIso8601String(),
            'on_server' => $onServer,
            'summary' => ['status' => $problems > 0 ? 'problem' : ($warnings > 0 ? 'warning' : 'ok'), 'problems' => $problems, 'warnings' => $warnings],
            'groups' => $groups,
            'resources' => $this->resources(),
        ];
    }

    // ---- Pixel Alpha ----------------------------------------------------------

    private function pixelAlpha(array $units, string $engineUnit, array $checks, ?array $update, bool $onServer): array
    {
        $items = [];

        $unit = $units[$engineUnit] ?? null;
        $check = $checks['engine'] ?? null;
        $state = self::fromOk($check['ok'] ?? null);
        $detail = $check['detail'] ?? 'not checked';
        if ($unit && $unit['active'] !== 'active') {
            $state = 'problem';
            $detail = 'STOPPED ('.$unit['active'].'). '.$detail;
        }
        $items[] = $this->item('engine', 'Trading engine', $state, $detail, '/admin/engine', $unit, $update);

        $items[] = $this->signalsItem();
        $items[] = $this->signalQueueItem();

        foreach ([
            ['scheduler', 'Scheduled jobs', null],
            ['crypto', null, '/admin/tron-transfers'],
            ['cards', null, null],
            ['invoicing', null, '/admin/invoices'],
            ['queue', null, null],
            ['alerts', null, '/admin?tab=overview&view=attention'],
        ] as [$key, $name, $href]) {
            $c = $checks[$key] ?? null;
            $items[] = $this->item($key, $name ?? ($c['name'] ?? ucfirst($key)), self::fromOk($c['ok'] ?? null), $c['detail'] ?? 'not checked', $href);
        }

        $items[] = $this->errorsItem();
        $items[] = $this->engineErrorsItem($engineUnit, $onServer);
        $items[] = $this->websiteItem('website', 'Website (pixel-alpha.com)', 'pixel-alpha.com', '/');
        $items[] = $this->telegramItem($units, $onServer);

        $agent = $checks['agent'] ?? null;
        $items[] = $this->item('agent', $agent['name'] ?? 'PC developer agent', 'unknown', $agent['detail'] ?? 'not checked', '/admin/error-bot');

        return $items;
    }

    private function signalsItem(): array
    {
        try {
            $h = $this->signals->health(self::ERROR_HOURS);
        } catch (Throwable) {
            return $this->item('signals', 'Trading (last 24 h)', 'unknown', 'could not be read', '/admin/trade-logs');
        }
        $last = $h['last_signal_at'] ? 'last signal '.SystemStatus::ago(now()->timestamp - Carbon::parse($h['last_signal_at'])->timestamp) : 'no signal yet';
        if ($h['signals'] === 0) {
            return $this->item('signals', 'Trading (last 24 h)', 'warning', "No signal in 24 hours ({$last})", '/admin/trade-logs');
        }
        $state = match (true) {
            $h['breaches'] > 0 || $h['master_missed'] > 0 => 'problem',
            $h['problems'] > 0 => 'warning',
            default => 'ok',
        };
        $parts = [
            "{$h['signals']} signal".($h['signals'] === 1 ? '' : 's'),
            "{$h['filled']} order".($h['filled'] === 1 ? '' : 's').' filled',
            $h['problems'] === 0 ? 'no problems' : "{$h['problems']} problem".($h['problems'] === 1 ? '' : 's'),
        ];
        if ($h['master_missed'] > 0) {
            $parts[] = "the master missed {$h['master_missed']}";
        }
        if ($h['breaches'] > 0) {
            $parts[] = "{$h['breaches']} filled outside their feed";
        }
        $lines = array_map(fn ($i) => $i['label'].' — '.($i['account'] ?? $i['tickers'][0] ?? '').' ('.$i['count'].'×)', array_slice($h['issues'], 0, 3));

        return $this->item('signals', 'Trading (last 24 h)', $state, implode(', ', $parts).' · '.$last, '/admin/trade-logs', lines: $lines);
    }

    /**
     * What the engine is doing right now (its /health, 2026-12-13): signals
     * running, signals waiting for their coin's turn (it runs one signal per
     * coin at a time), any that waited past the limit and ran out of turn,
     * and what the restart that started it found left over. Amber for the
     * last two: each is a signal a person should look at.
     */
    private function signalQueueItem(): array
    {
        $name = 'Signals in progress';
        $href = '/admin/trade-logs';
        $h = $this->engine->health();
        if ($h === null) {
            return $this->item('signal_queue', $name, 'unknown', 'the engine is not answering', $href);
        }
        $flight = is_array($h['in_flight'] ?? null) ? $h['in_flight'] : null;
        $queue = is_array($h['coin_queue'] ?? null) ? $h['coin_queue'] : null;
        if ($flight === null || $queue === null) {
            return $this->item('signal_queue', $name, 'unknown', 'this engine version does not report it', $href);
        }

        $running = max((int) ($flight['accepted_not_finished'] ?? 0), (int) ($flight['jobs_running'] ?? 0));
        $waiting = array_filter(array_map('intval', (array) ($queue['waiting'] ?? [])), fn (int $n) => $n > 0);
        $outOfTurn = (int) ($queue['out_of_turn'] ?? 0);
        $longest = (float) ($queue['longest_wait_ms'] ?? 0);
        $last = is_array($flight['last_restart'] ?? null) ? $flight['last_restart'] : null;
        $rerun = array_values(array_map('strval', (array) ($last['rerun'] ?? [])));
        $reported = array_values(array_map('strval', (array) ($last['reported'] ?? [])));
        $started = is_string($flight['started_at'] ?? null) ? self::clock($flight['started_at']) : null;

        $parts = [$running === 0 ? 'nothing running' : $running.' signal'.($running === 1 ? '' : 's').' running'];
        if ($waiting !== []) {
            $n = array_sum($waiting);
            $parts[] = $n.' waiting for '.(count($waiting) === 1 ? 'their coin' : 'their coins');
        }
        if ($longest >= 1) {
            $parts[] = 'longest wait for a coin '.self::milliseconds($longest);
        }
        if ($outOfTurn > 0) {
            $parts[] = $outOfTurn.' waited too long and ran out of turn';
        }
        if ($reported !== []) {
            $parts[] = count($reported).' signal'.(count($reported) === 1 ? '' : 's').' left by the last restart to check';
        }

        $lines = [];
        if ($waiting !== []) {
            $lines[] = 'Waiting now: '.implode(', ', array_map(fn ($coin, $n) => "{$coin} {$n}", array_keys($waiting), $waiting));
        }
        foreach ($rerun as $signal) {
            $lines[] = 'Run again after the restart: '.$signal;
        }
        foreach ($reported as $signal) {
            $lines[] = 'Left by the restart, check Open positions: '.$signal;
        }
        if ($started) {
            $lines[] = 'Counts since the engine started, '.$started;
        }

        $state = ($outOfTurn > 0 || $reported !== [] || max([0, ...$waiting]) >= 3) ? 'warning' : 'ok';

        return $this->item('signal_queue', $name, $state, implode(', ', $parts), $href, lines: $lines);
    }

    /** "640 ms", "1.2 s". */
    private static function milliseconds(float $ms): string
    {
        return $ms < 1000 ? round($ms).' ms' : number_format($ms / 1000, 1).' s';
    }

    private function errorsItem(): array
    {
        $e = $this->host->appLogErrors(storage_path('logs/laravel.log'), self::ERROR_HOURS);
        if ($e === null) {
            return $this->item('api_errors', 'Website + API errors (24 h)', 'unknown', 'the log could not be read');
        }
        if ($e['count'] === 0) {
            return $this->item('api_errors', 'Website + API errors (24 h)', 'ok', 'none in the last 24 hours');
        }
        $lines = array_map(fn ($g) => $g['count'].'× '.$g['message'].' (last '.self::clock($g['last_at']).')', $e['top']);

        return $this->item('api_errors', 'Website + API errors (24 h)', 'warning',
            $e['count'].' error'.($e['count'] === 1 ? '' : 's').' in the last 24 hours', lines: $lines);
    }

    private function engineErrorsItem(string $unit, bool $onServer): array
    {
        $e = $onServer ? $this->host->journalErrors($unit, self::ERROR_HOURS) : null;
        if ($e === null) {
            return $this->item('engine_errors', 'Engine errors (24 h)', 'unknown', $onServer ? 'the engine log could not be read' : 'only checked on the server', '/admin/engine');
        }
        if ($e['count'] === 0) {
            return $this->item('engine_errors', 'Engine errors (24 h)', 'ok', 'none in the last 24 hours', '/admin/engine');
        }
        $last = HostProbe::shortMessage(preg_replace('/^\S+ \S+\s+(?:ERROR|CRITICAL)\s+/', '', (string) $e['last']));

        return $this->item('engine_errors', 'Engine errors (24 h)', 'warning',
            $e['count'].' error'.($e['count'] === 1 ? '' : 's').' in the last 24 hours (an exchange refusing one call is normal; the bot retries)',
            '/admin/engine', lines: ['Latest'.($e['last_at'] ? ' ('.self::clock($e['last_at']).')' : '').': '.$last]);
    }

    private function telegramItem(array $units, bool $onServer): array
    {
        $report = $units['pixel-telegram.timer'] ?? null;
        $watch = $units['pixel-telegram-watch.timer'] ?? null;
        $run = $units['pixel-telegram-watch.service'] ?? null;
        if (! $onServer || ! $report || ! $watch || $report['load'] === 'not-found') {
            return $this->item('telegram', 'Server reports to Telegram', 'unknown', $onServer ? 'not installed here' : 'only checked on the server');
        }
        $ok = $report['active'] === 'active' && $watch['active'] === 'active' && ($run['result'] ?? 'success') === 'success';
        $last = $run['last_exit'] ?? null;
        $detail = ($ok ? 'on: a report every 4 hours, a check every 2 minutes' : 'NOT running: '.$report['active'].' / '.$watch['active'].($run && $run['result'] !== 'success' ? ', last check '.$run['result'] : ''))
            .($last ? ' · last check '.SystemStatus::ago(now()->timestamp - Carbon::parse($last)->timestamp) : '');

        return $this->item('telegram', 'Server reports to Telegram', $ok ? 'ok' : 'problem', $detail);
    }

    // ---- Pixel Pay ------------------------------------------------------------

    private function pixelPay(bool $onServer): array
    {
        if (! $onServer) {
            return [$this->item('pay', 'Pixel Pay', 'unknown', 'only checked on the server')];
        }
        $items = [$this->websiteItem('pay_web', 'Website (pay.pixel-alpha.com)', self::PAY_HOST, '/')];

        $api = $this->host->httpGet(self::PAY_HOST, '/api/maintenance-status');
        if ($api === null) {
            $items[] = $this->item('pay_api', 'API + database', 'problem', 'no answer');
        } elseif ($api['status'] !== 200) {
            $items[] = $this->item('pay_api', 'API + database', 'problem', "answered {$api['status']}");
        } else {
            $maintenance = (bool) ($api['json']['maintenance_mode'] ?? false);
            $items[] = $this->item('pay_api', 'API + database', $maintenance ? 'warning' : 'ok',
                ($maintenance ? 'answering, but in MAINTENANCE MODE' : 'answering').' ('.self::ms($api['ms']).')');
        }

        $mtime = $this->host->fileModifiedAt(self::PAY_SCHEDULE_LOG);
        if ($mtime === null) {
            $items[] = $this->item('pay_scheduler', 'Scheduled jobs (payment checks)', 'unknown', 'its log was not found');
        } else {
            $age = now()->timestamp - $mtime;
            $items[] = $this->item('pay_scheduler', 'Scheduled jobs (payment checks)', $age <= self::PAY_SCHEDULER_STALE_SECONDS ? 'ok' : 'problem',
                ($age <= self::PAY_SCHEDULER_STALE_SECONDS ? 'running' : 'STOPPED').' (last run '.SystemStatus::ago($age).')');
        }

        $sock = $this->host->fileExists(self::PAY_PHP_SOCKET);
        $items[] = $this->item('pay_php', 'Its PHP worker pool', $sock === null ? 'unknown' : ($sock ? 'ok' : 'problem'), $sock ? 'running' : 'not running');

        return $items;
    }

    // ---- Shared server --------------------------------------------------------

    private function server(array $units, ?array $update, array $checks, bool $onServer): array
    {
        $items = [];
        foreach (self::SHARED_UNITS as $unit => $label) {
            $u = $units[$unit] ?? null;
            if (! $onServer || $u === null) {
                $items[] = $this->item("unit:{$unit}", $label, 'unknown', 'only checked on the server');

                continue;
            }
            if ($u['load'] === 'not-found') {
                $items[] = $this->item("unit:{$unit}", $label, 'unknown', "not installed ({$unit})");

                continue;
            }
            $ok = $u['active'] === 'active';
            $detail = match (true) {
                ! $ok => 'NOT RUNNING ('.$u['active'].')',
                $u['sub'] === 'exited' => 'on',
                $u['sub'] === 'waiting' => 'on, waits for its next run',
                default => 'running',
            };
            $items[] = $this->item("unit:{$unit}", $label, $ok ? 'ok' : 'problem', $detail, null, $u, $update);
        }

        foreach (self::DOMAINS as $domain) {
            $exp = $this->host->certificateExpiry($domain);
            if ($exp === null) {
                $items[] = $this->item("cert:{$domain}", "Certificate · {$domain}", 'unknown', $onServer ? 'could not be read' : 'only checked on the server');

                continue;
            }
            $days = (int) floor(($exp - now()->timestamp) / 86400);
            $state = $days < self::CERT_PROBLEM_DAYS ? 'problem' : ($days < self::CERT_WARN_DAYS ? 'warning' : 'ok');
            $when = Carbon::createFromTimestamp($exp, 'UTC')->format('j M Y');
            $detail = $days < 0 ? "EXPIRED on {$when}" : "valid until {$when} ({$days} days)".($days <= 30 && $state === 'ok' ? ', renews itself about now' : '');
            $items[] = $this->item("cert:{$domain}", "Certificate · {$domain}", $state, $detail);
        }

        $items[] = $this->updatesItem($update, $onServer);

        $disk = $checks['disk'] ?? null;
        $items[] = $this->item('disk', 'Disk', self::fromOk($disk['ok'] ?? null), $disk['detail'] ?? 'not checked');

        return $items;
    }

    private function updatesItem(?array $update, bool $onServer): array
    {
        if (! $onServer) {
            return $this->item('updates', 'Automatic security updates', 'unknown', 'only checked on the server');
        }
        $reboot = $this->host->rebootRequired();
        $lines = [];
        $detail = $update
            ? 'last ran '.self::clock($update['at']).': '.(self::friendlyPackages($update['packages']) ?: 'nothing installed')
            : 'no automatic update in the current log';
        $state = 'ok';
        if ($reboot && $reboot['required']) {
            $state = 'warning';
            $lines[] = 'A server RESTART is needed to finish installing '.(self::friendlyPackages($reboot['packages']) ?: 'an update')
                .($reboot['since'] ? ' (waiting since '.self::clock($reboot['since']).')' : '')
                .'. Until then the old versions keep running. A restart stops trading for a minute or two, so pick a quiet minute between signals.';
        }
        [$scheduleState, $scheduleLine] = self::updateSchedule($this->host->updateTimer());
        if ($scheduleState === 'warning') {
            $state = 'warning';
        }
        $lines[] = $scheduleLine;

        return $this->item('updates', 'Automatic security updates', $state, $detail, lines: $lines);
    }

    /**
     * When the updates install, in words. Signals arrive on the quarter hour,
     * so a fixed quiet minute is fine and a random time is a warning: on
     * 9 Dec 2026 the random time was 06:15 and MySQL refused connections for
     * about 2 s in a signal minute.
     *
     * @param  array{calendar: ?string, random_delay_seconds: ?int, next: ?string}|null  $timer
     * @return array{0: string, 1: string} [state, line]
     */
    public static function updateSchedule(?array $timer): array
    {
        $restart = 'and restart the services that use them for a few seconds.';
        if ($timer === null || ! preg_match('/(\d{1,2}):(\d{2})/', (string) ($timer['calendar'] ?? ''), $m)) {
            return ['ok', "Updates install themselves every day {$restart}"];
        }
        $start = Carbon::createFromTime((int) $m[1], (int) $m[2], 0, 'UTC');
        $delay = (int) ($timer['random_delay_seconds'] ?? 0);
        if ($delay > 0) {
            return ['warning', 'Updates install at a random time between '.$start->format('H:i').' and '
                .$start->copy()->addSeconds($delay)->format('H:i').' UTC '.$restart
                .' That can land on a signal minute: the time should be fixed to a quiet minute.'];
        }

        return ['ok', 'Updates install themselves every day at '.$start->format('H:i').' UTC, a quiet minute between signals, '
            .$restart.($timer['next'] ? ' Next: '.self::clock($timer['next']).'.' : '')];
    }

    // ---- Shared bits ----------------------------------------------------------

    private function websiteItem(string $key, string $name, string $host, string $path): array
    {
        $r = $this->host->httpGet($host, $path);
        if ($r === null) {
            return $this->item($key, $name, $this->host->available() ? 'problem' : 'unknown', $this->host->available() ? 'no answer' : 'only checked on the server');
        }

        return $this->item($key, $name, $r['status'] === 200 ? 'ok' : 'problem',
            ($r['status'] === 200 ? 'answering' : "answered {$r['status']}").' ('.self::ms($r['ms']).')');
    }

    private function resources(): ?array
    {
        $load = $this->host->loadAverage();
        $mem = $this->host->memory();
        $disk = $this->host->disk();
        if ($load === null && $mem === null) {
            return null;
        }
        $cores = $this->host->cores();

        return [
            'load' => $load ? ['one' => $load[0], 'five' => $load[1], 'fifteen' => $load[2], 'cores' => $cores,
                'pct' => $cores ? (int) min(100, round($load[1] / $cores * 100)) : null] : null,
            'memory' => $mem ? ['total_gb' => round($mem['total'] / 1073741824, 1), 'available_gb' => round($mem['available'] / 1073741824, 1),
                'used_pct' => (int) round(($mem['total'] - $mem['available']) / max(1, $mem['total']) * 100)] : null,
            'disk' => $disk ? ['total_gb' => round($disk['total'] / 1e9, 1), 'free_gb' => round($disk['free'] / 1e9, 1),
                'used_pct' => (int) round(($disk['total'] - $disk['free']) / max(1, $disk['total']) * 100)] : null,
            'uptime_seconds' => $this->host->uptimeSeconds(),
        ];
    }

    /**
     * One row. `$unit` adds when it started and how often systemd had to
     * restart it after a crash; `$update` lets it say an automatic update was
     * what restarted it (8 and 9 Dec 2026: MySQL, PHP and the engine).
     */
    private function item(string $key, string $name, string $state, string $detail, ?string $href = null, ?array $unit = null, ?array $update = null, array $lines = []): array
    {
        $since = $unit['since'] ?? null;
        $restartedBy = null;
        if ($since && $update && $unit['sub'] !== 'exited' && $unit['sub'] !== 'waiting') {
            $gap = Carbon::parse($since)->timestamp - Carbon::parse($update['at'])->timestamp;
            if ($gap >= -30 && $gap <= self::UPDATE_RESTART_WINDOW_SECONDS) {
                $restartedBy = 'the automatic update';
            }
        }

        return [
            'key' => $key,
            'name' => $name,
            'state' => $state,
            'detail' => $detail,
            'since' => $since,
            'restarted_by' => $restartedBy,
            'crash_restarts' => $unit['restarts'] ?? null,
            'href' => $href,
            'lines' => array_values(array_filter($lines)),
        ];
    }

    private static function fromOk(?bool $ok): string
    {
        return $ok === true ? 'ok' : ($ok === false ? 'problem' : 'unknown');
    }

    /** Package names in words a person knows ("Linux kernel", not linux-image-6.8.0-155-generic). */
    public static function friendlyPackages(array $packages): string
    {
        $names = [];
        foreach ($packages as $p) {
            $names[] = match (true) {
                str_starts_with($p, 'linux-') => 'Linux kernel',
                in_array($p, ['libc6', 'libc-bin', 'locales'], true) => 'C library',
                str_contains($p, 'dbus') => 'D-Bus',
                str_starts_with($p, 'mysql-') => 'MySQL',
                str_starts_with($p, 'php') => 'PHP',
                str_starts_with($p, 'nginx') => 'nginx',
                str_starts_with($p, 'openssl') || str_starts_with($p, 'libssl') => 'OpenSSL',
                str_starts_with($p, 'python3') || str_starts_with($p, 'libpython') => 'Python',
                str_starts_with($p, 'systemd') || str_starts_with($p, 'libsystemd') || str_starts_with($p, 'libudev') => 'systemd',
                default => $p,
            };
        }
        $names = array_values(array_unique($names));
        $more = count($names) > 6 ? ' and '.(count($names) - 6).' more' : '';

        return implode(', ', array_slice($names, 0, 6)).$more;
    }

    private static function ms(int $ms): string
    {
        return $ms < 1000 ? "{$ms} ms" : round($ms / 1000, 1).' s';
    }

    private static function clock(string $iso): string
    {
        return Carbon::parse($iso)->utc()->format('j M H:i').' UTC';
    }

}
