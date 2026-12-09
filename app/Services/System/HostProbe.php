<?php

namespace App\Services\System;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Reads the box this API runs on, for Admin → Services (2026-12-09).
 *
 * READ-ONLY by construction: `systemctl show` (any user may ask systemd for a
 * unit's state), `journalctl` (php-fpm's www-data is in systemd-journal, for
 * the Bot Engine page), /proc, world-readable files, and HTTPS requests to
 * our own nginx on 127.0.0.1. Every command is a FIXED argv. Nothing here
 * starts, stops or changes anything, and it needs no permission the box did
 * not already give www-data.
 *
 * Every method answers null when it cannot tell — off the server (WAMP has no
 * systemd), a file it may not read, a command that failed — and never throws:
 * a page about whether things work must not be the thing that breaks.
 * Tests bind a fake subclass.
 */
class HostProbe
{
    /** systemd + /proc exist here? Overridable so tests and WAMP can say. */
    public function available(): bool
    {
        $override = config('services.board.host');

        return $override !== null ? (bool) $override : PHP_OS_FAMILY === 'Linux';
    }

    /**
     * Each unit's state, keyed by the name asked for. A unit that is not
     * installed answers `load = not-found`.
     *
     * @param  list<string>  $units
     * @return array<string, array{load: string, active: string, sub: string, since: ?string, restarts: ?int, result: ?string, last_exit: ?string}>|null
     */
    public function units(array $units): ?array
    {
        if (! $this->available() || $units === []) {
            return null;
        }
        try {
            $r = Process::timeout(8)->run(array_merge(['systemctl', 'show'], $units,
                ['-p', 'Id,LoadState,ActiveState,SubState,ActiveEnterTimestamp,NRestarts,Result,ExecMainExitTimestamp']));
            if (! $r->successful() && trim($r->output()) === '') {
                return null;
            }
            $byId = [];
            foreach (preg_split("/\n\s*\n/", trim($r->output())) as $block) {
                $p = [];
                foreach (preg_split('/\r?\n/', $block) as $line) {
                    if (str_contains($line, '=')) {
                        [$k, $v] = explode('=', $line, 2);
                        $p[$k] = trim($v);
                    }
                }
                if (isset($p['Id'])) {
                    $byId[$p['Id']] = $p;
                }
            }
            $out = [];
            foreach ($units as $unit) {
                $p = $byId[self::unitId($unit)] ?? null;
                $out[$unit] = [
                    'load' => $p['LoadState'] ?? 'not-found',
                    'active' => $p['ActiveState'] ?? 'unknown',
                    'sub' => $p['SubState'] ?? '',
                    'since' => self::systemdTime($p['ActiveEnterTimestamp'] ?? ''),
                    'restarts' => isset($p['NRestarts']) && $p['NRestarts'] !== '' ? (int) $p['NRestarts'] : null,
                    'result' => ($p['Result'] ?? '') !== '' ? $p['Result'] : null,
                    'last_exit' => self::systemdTime($p['ExecMainExitTimestamp'] ?? ''),
                ];
            }

            return $out;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The Id systemctl reports for a name we ask about: a bare name is a
     * service. Judged by the TYPE suffix, never by "has a dot": php8.3-fpm
     * has one and is still php8.3-fpm.service (it read "not installed" on
     * the live box on 9 Dec 2026 until this).
     */
    public static function unitId(string $unit): string
    {
        return preg_match('/\.(service|timer|socket|target|path|mount|slice|scope)$/', $unit) ? $unit : "{$unit}.service";
    }

    /** @return array{0: float, 1: float, 2: float}|null 1, 5 and 15 minute load averages */
    public function loadAverage(): ?array
    {
        $raw = $this->read('/proc/loadavg');
        if ($raw === null) {
            return null;
        }
        $p = preg_split('/\s+/', trim($raw));

        return count($p) >= 3 ? [(float) $p[0], (float) $p[1], (float) $p[2]] : null;
    }

    public function cores(): ?int
    {
        $raw = $this->read('/proc/cpuinfo');
        $n = $raw === null ? 0 : preg_match_all('/^processor\s*:/m', $raw);

        return $n > 0 ? $n : null;
    }

    /** @return array{total: int, available: int}|null bytes */
    public function memory(): ?array
    {
        $raw = $this->read('/proc/meminfo');
        if ($raw === null
            || ! preg_match('/^MemTotal:\s+(\d+)\s*kB/m', $raw, $t)
            || ! preg_match('/^MemAvailable:\s+(\d+)\s*kB/m', $raw, $a)) {
            return null;
        }

        return ['total' => (int) $t[1] * 1024, 'available' => (int) $a[1] * 1024];
    }

    /** @return array{total: float, free: float}|null bytes */
    public function disk(): ?array
    {
        $total = @disk_total_space('/') ?: @disk_total_space(base_path());
        $free = @disk_free_space('/') ?: @disk_free_space(base_path());

        return $total && $free !== false ? ['total' => (float) $total, 'free' => (float) $free] : null;
    }

    public function uptimeSeconds(): ?int
    {
        $raw = $this->read('/proc/uptime');

        return $raw === null ? null : (int) (float) strtok($raw, ' ');
    }

    /**
     * Ubuntu writes /var/run/reboot-required when an installed update (a new
     * kernel, the C library…) only takes effect after a restart.
     *
     * @return array{required: bool, since: ?string, packages: list<string>}|null
     */
    public function rebootRequired(): ?array
    {
        if (! $this->available()) {
            return null;
        }
        $flag = '/var/run/reboot-required';
        if (! @is_file($flag)) {
            return ['required' => false, 'since' => null, 'packages' => []];
        }
        $pkgs = $this->read($flag.'.pkgs') ?? '';
        $mtime = @filemtime($flag);

        return [
            'required' => true,
            'since' => $mtime ? Carbon::createFromTimestamp($mtime, 'UTC')->toIso8601String() : null,
            'packages' => array_values(array_unique(array_filter(array_map('trim', preg_split('/\r?\n/', $pkgs))))),
        ];
    }

    /**
     * The latest run of Ubuntu's automatic security updates: when, and which
     * packages it touched. One run writes several blocks a few seconds apart,
     * so every unattended block within 15 minutes of the last one is the run.
     *
     * @return array{at: string, packages: list<string>}|null
     */
    public function lastAutomaticUpdate(): ?array
    {
        $raw = $this->available() ? $this->read('/var/log/apt/history.log') : null;
        if ($raw === null) {
            return null;
        }
        $runs = [];
        foreach (preg_split("/\n\s*\n/", $raw) as $block) {
            if (! str_contains($block, 'unattended-upgrade')
                || ! preg_match('/^Start-Date:\s*(\d{4}-\d{2}-\d{2})\s+(\d{2}:\d{2}:\d{2})/m', $block, $m)) {
                continue;
            }
            $names = [];
            if (preg_match_all('/^(?:Upgrade|Install|Remove|Purge):\s*(.+)$/m', $block, $lines)) {
                foreach ($lines[1] as $line) {
                    preg_match_all('/(?:^|\),\s*)([a-z0-9][a-z0-9.+\-]*)(?::[a-z0-9]+)?\s\(/', $line, $pk);
                    $names = array_merge($names, $pk[1]);
                }
            }
            $runs[] = ['at' => Carbon::parse("{$m[1]} {$m[2]}", 'UTC'), 'packages' => $names];
        }
        if ($runs === []) {
            return null;
        }
        $last = end($runs)['at'];
        $packages = [];
        $first = $last;
        foreach ($runs as $run) {
            if ($run['at']->gte($last->copy()->subMinutes(15))) {
                $packages = array_merge($packages, $run['packages']);
                $first = $run['at']->lt($first) ? $run['at'] : $first;
            }
        }

        return ['at' => $first->toIso8601String(), 'packages' => array_values(array_unique($packages))];
    }

    /**
     * When the automatic updates INSTALL (apt-daily-upgrade.timer): the
     * calendar it fires on, its random delay and the next run. The deploy
     * script's `pin-updates` fixes it to a quiet minute with no random delay;
     * Ubuntu's default (06:00 + up to an hour) can land a restart on a signal.
     *
     * @return array{calendar: ?string, random_delay_seconds: ?int, next: ?string}|null
     */
    public function updateTimer(): ?array
    {
        if (! $this->available()) {
            return null;
        }
        try {
            $r = Process::timeout(8)->run(['systemctl', 'show', 'apt-daily-upgrade.timer',
                '-p', 'TimersCalendar,RandomizedDelayUSec,NextElapseUSecRealtime']);
            if (! $r->successful()) {
                return null;
            }
            $p = [];
            foreach (preg_split('/\r?\n/', trim($r->output())) as $line) {
                if (str_contains($line, '=')) {
                    [$k, $v] = explode('=', $line, 2);
                    $p[$k] = trim($v);
                }
            }

            return [
                'calendar' => preg_match('/OnCalendar=([^;}]+)/', $p['TimersCalendar'] ?? '', $m) ? trim($m[1]) : null,
                'random_delay_seconds' => self::span($p['RandomizedDelayUSec'] ?? ''),
                'next' => self::systemdTime($p['NextElapseUSecRealtime'] ?? ''),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /** A time span as systemctl prints it ("0", "1h", "1h 30min", "45s") in whole seconds. */
    public static function span(string $raw): ?int
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (ctype_digit($raw)) {
            return intdiv((int) $raw, 1_000_000); // a bare number is microseconds ("0" included)
        }
        $unit = ['d' => 86400, 'h' => 3600, 'min' => 60, 's' => 1, 'ms' => 0.001, 'us' => 0.000001];
        if (! preg_match_all('/(\d+(?:\.\d+)?)\s*(d|h|min|ms|us|s)(?![a-z])/', $raw, $parts, PREG_SET_ORDER)) {
            return null;
        }
        $seconds = 0.0;
        foreach ($parts as [, $n, $u]) {
            $seconds += (float) $n * $unit[$u];
        }

        return (int) round($seconds);
    }

    /** When the certificate nginx serves for this domain expires (unix time). */
    public function certificateExpiry(string $domain): ?int
    {
        if (! $this->available()) {
            return null;
        }
        try {
            $ctx = stream_context_create(['ssl' => [
                'capture_peer_cert' => true, 'peer_name' => $domain, 'SNI_enabled' => true,
                // Our own nginx on loopback: only the date is read, nothing is sent.
                'verify_peer' => false, 'verify_peer_name' => false,
            ]]);
            $s = @stream_socket_client('ssl://127.0.0.1:443', $errno, $errstr, 4, STREAM_CLIENT_CONNECT, $ctx);
            if (! $s) {
                return null;
            }
            $cert = stream_context_get_params($s)['options']['ssl']['peer_certificate'] ?? null;
            fclose($s);
            $x = $cert ? openssl_x509_parse($cert) : false;

            return is_array($x) && isset($x['validTo_time_t']) ? (int) $x['validTo_time_t'] : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * GET one of our own sites through the local nginx (resolved to
     * 127.0.0.1, so it tests this box, not Cloudflare).
     *
     * @return array{status: int, ms: int, json: ?array}|null null = no answer at all
     */
    public function httpGet(string $host, string $path = '/'): ?array
    {
        if (! $this->available()) {
            return null;
        }
        $start = microtime(true);
        try {
            $r = Http::timeout(8)->withOptions(['curl' => [CURLOPT_RESOLVE => ["{$host}:443:127.0.0.1"]]])
                ->get("https://{$host}{$path}");
            $json = $r->json();

            return ['status' => $r->status(), 'ms' => (int) round((microtime(true) - $start) * 1000), 'json' => is_array($json) ? $json : null];
        } catch (Throwable) {
            return null;
        }
    }

    /** Unix time a file last changed; null when it is not there or unreadable. */
    public function fileModifiedAt(string $path): ?int
    {
        if (! $this->available()) {
            return null;
        }
        $t = @filemtime($path);

        return $t ?: null;
    }

    public function fileExists(string $path): ?bool
    {
        return $this->available() ? @file_exists($path) : null;
    }

    /**
     * ERROR / CRITICAL lines a unit logged in the last hours (the engine's
     * Python logging writes "2026-12-09 05:18:58,853 ERROR   [thread] …").
     *
     * @return array{count: int, last: ?string, last_at: ?string}|null
     */
    public function journalErrors(string $unit, int $hours): ?array
    {
        if (! $this->available()) {
            return null;
        }
        try {
            $r = Process::timeout(15)->run(['journalctl', '-u', $unit, '--since=@'.now()->subHours($hours)->timestamp, '-o', 'cat', '--no-pager']);
            if (! $r->successful()) {
                return null;
            }
            $count = 0;
            $last = null;
            foreach (preg_split('/\r?\n/', $r->output()) as $line) {
                if (preg_match('/\s(ERROR|CRITICAL)\s/', $line)) {
                    $count++;
                    $last = $line;
                }
            }
            $at = null;
            if ($last !== null && preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})/', $last, $m)) {
                $at = Carbon::parse($m[1], 'UTC')->toIso8601String();
            }

            return ['count' => $count, 'last' => $last, 'last_at' => $at];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * ERROR-or-worse lines in a Laravel log over the last hours, the same
     * message counted once with how many times it came.
     *
     * @return array{count: int, top: list<array{message: string, count: int, last_at: string}>}|null
     */
    public function appLogErrors(string $path, int $hours): ?array
    {
        if (! @is_readable($path)) {
            return @file_exists($path) ? null : ['count' => 0, 'top' => []];
        }
        $size = @filesize($path) ?: 0;
        $fh = @fopen($path, 'rb');
        if (! $fh) {
            return null;
        }
        // The tail is enough: a day of this app's log is a few hundred KB.
        $max = 4 * 1024 * 1024;
        if ($size > $max) {
            fseek($fh, $size - $max);
            fgets($fh); // drop the partial first line
        }
        $since = now('UTC')->subHours($hours);
        $count = 0;
        $groups = [];
        while (($line = fgets($fh)) !== false) {
            if (! preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\] \w+\.(ERROR|CRITICAL|ALERT|EMERGENCY): (.*)$/', rtrim($line), $m)) {
                continue;
            }
            $at = Carbon::parse($m[1], 'UTC');
            if ($at->lt($since)) {
                continue;
            }
            $count++;
            $msg = self::shortMessage($m[3]);
            $g = $groups[$msg] ?? ['message' => $msg, 'count' => 0, 'last_at' => ''];
            $g['count']++;
            $g['last_at'] = $at->toIso8601String();
            $groups[$msg] = $g;
        }
        fclose($fh);
        usort($groups, fn ($a, $b) => [$b['count'], $b['last_at']] <=> [$a['count'], $a['last_at']]);

        return ['count' => $count, 'top' => array_slice(array_values($groups), 0, 3)];
    }

    /**
     * A log message cut to what a person needs: no SQL, no context JSON, no
     * e-mail address, no request signature — this lands on an admin screen.
     */
    public static function shortMessage(string $message): string
    {
        $m = preg_replace('/\s\((?:Connection|SQL):.*$/s', '', $message);
        $m = preg_replace('/\s\{"(?:exception|userId|message)".*$/s', '', $m);
        $m = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $m);
        $m = preg_replace('/(signature|apiKey|api_key|secret|token)=[^&\s"]+/i', '$1=…', $m);
        $m = trim(preg_replace('/\s+/', ' ', $m));

        return mb_strlen($m) > 180 ? mb_substr($m, 0, 179).'…' : $m;
    }

    private function read(string $path): ?string
    {
        if (! $this->available()) {
            return null;
        }
        $raw = @file_get_contents($path);

        return $raw === false ? null : $raw;
    }

    /** "Wed 2026-12-09 06:15:29 UTC" → ISO; empty / "n/a" → null. */
    private static function systemdTime(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || $value === 'n/a') {
            return null;
        }
        try {
            return Carbon::parse(preg_replace('/^[A-Za-z]{3}\s+/', '', $value))->utc()->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }
}
