<?php

namespace App\Console\Commands;

use App\Services\Admin\ExecutionQuality;
use App\Services\EngineCache;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * The weekly execution note for the admin Telegram group (2026-12-13, the
 * user: "so nobody has to open the page"): last week's (Mon–Sun, UTC days)
 * order speed and price against the alert, in % and dollars, how much of it
 * happened before the alert reached us, the master, the sub-master and the
 * customers side by side, the costliest coin, and the week before for
 * comparison. A week clearly worse or slower than the 4 weeks before it is
 * flagged at the top (verdict()). Every real-money feed (main + sub-master),
 * every exchange: the figures are ExecutionQuality's, the same as the page
 * the message links to.
 *
 *   php artisan execution:weekly-note            last full week, sent
 *   php artisan execution:weekly-note --dry-run  printed, not sent
 *   php artisan execution:weekly-note --from=2026-12-07 --to=2026-12-13
 */
class ExecutionWeeklyNote extends Command
{
    protected $signature = 'execution:weekly-note {--from=} {--to=} {--dry-run}';

    protected $description = 'Post last week’s order speed and price summary to the admin Telegram group';

    /** "Usual" = the 4 weeks before the week reported. */
    public const USUAL_DAYS = 28;

    /** Too few fills in those weeks to call anything usual: no verdict. */
    public const USUAL_MIN_FILLS = 20;

    /** Worse than usual: at least 0.03 % more than usual AND 1.5 × it. */
    public const WORSE_MIN_BPS = 3.0;

    public const WORSE_RATIO = 1.5;

    /** Slower than usual: a typical first fill at least 150 ms AND 1.5 × slower. */
    public const SLOWER_MIN_MS = 150;

    public const SLOWER_RATIO = 1.5;

    private const GROUP_LABEL = [
        'master' => 'Master',
        'submaster' => 'Sub-master (its own signals)',
        'customer' => 'Customers',
        'staff' => 'Other staff',
    ];

    public function handle(ExecutionQuality $quality, EngineCache $engine): int
    {
        $lastMonday = Carbon::now('UTC')->startOfWeek(Carbon::MONDAY)->subWeek();
        $from = Carbon::parse($this->option('from') ?: $lastMonday->toDateString(), 'UTC');
        $to = Carbon::parse($this->option('to') ?: $lastMonday->copy()->addDays(6)->toDateString(), 'UTC');
        $days = (int) $from->diffInDays($to) + 1;

        $now = $quality->report(['from' => $from->toDateString(), 'to' => $to->toDateString()]);
        $before = $quality->report([
            'from' => $from->copy()->subDays($days)->toDateString(),
            'to' => $from->copy()->subDay()->toDateString(),
        ]);
        $usual = $quality->report([
            'from' => $from->copy()->subDays(self::USUAL_DAYS)->toDateString(),
            'to' => $from->copy()->subDay()->toDateString(),
        ]);
        $site = rtrim((string) config('services.dev_bot.site_url', 'https://pixel-alpha.com'), '/');
        $message = self::message($now, $before, $site, $usual);
        if ($message === null) {
            $this->info('Nothing to report (no fills measured in the window).');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->line($message['title']);
            foreach ($message['lines'] as $line) {
                $this->line($line);
            }
            $this->line($message['link']);

            return self::SUCCESS;
        }

        $sent = $engine->teamReport($message['title'], $message['lines'], $message['link']);
        $this->info($sent ? 'Sent.' : 'The engine did not answer; nothing was sent.');

        return $sent ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $now  ExecutionQuality::report for the week
     * @param  array<string, mixed>|null  $before  the same for the week before
     * @param  array<string, mixed>|null  $usual  the same for the 4 weeks before
     * @return array{title: string, lines: list<string>, link: string, flagged: bool}|null
     */
    public static function message(array $now, ?array $before, string $site, ?array $usual = null): ?array
    {
        $s = $now['summary'];
        if (($s['fills'] ?? 0) === 0) {
            return null;
        }
        $verdict = self::verdict($now, $usual);

        $lines = [
            ...$verdict['flags'],
            "{$s['signals']} signals · {$s['fills']} fills · ".self::money((float) $s['notional_usd']).' traded',
        ];
        if ($s['first_fill_ms'] !== null) {
            $line = 'Speed: the first account filled in '.self::seconds($s['first_fill_ms']);
            if ($s['last_fill_ms'] !== null) {
                $line .= ', the last in '.self::seconds($s['last_fill_ms']);
            }
            $lines[] = $line.' (a typical signal)';
        }
        if ($s['slip_signal_bps'] !== null) {
            $lines[] = 'Price vs the alert: '.self::pct($s['slip_signal_bps']).self::cost($s['cost_signal_usd']);
        }
        $split = $now['split'] ?? null;
        if (is_array($split) && ($split['fills'] ?? 0) > 0) {
            $share = $split['fills'] < $s['fills'] ? " (measured on {$split['fills']} of {$s['fills']} fills)" : '';
            $lines[] = "Where it came from{$share}:";
            $lines[] = '• before the alert reached us: '.self::pct($split['before_bps']).self::cost($split['before_usd']);
            $lines[] = '• our own part, after it arrived: '.self::pct($split['ours_bps']).self::cost($split['ours_usd']);
        }
        $groups = array_values(array_filter($now['groups'] ?? [], fn ($g) => ($g['fills'] ?? 0) > 0));
        if ($groups !== []) {
            $lines[] = 'By group, vs the alert:';
            foreach ($groups as $g) {
                $line = '• '.(self::GROUP_LABEL[$g['role']] ?? $g['role']).': ';
                if ($g['slip_signal_bps'] !== null) {
                    $line .= self::pct($g['slip_signal_bps']).self::cost($g['cost_signal_usd']);
                } elseif (($g['slip_arrival_bps'] ?? null) !== null) {
                    // QuantLab's alerts (the sub-master) carry no price, so
                    // the market when the alert arrived is the only yardstick.
                    $line .= 'its alerts carry no price; vs the market on arrival '
                        .self::pct($g['slip_arrival_bps']).self::cost($g['cost_arrival_usd'] ?? null);
                } else {
                    $line .= 'not measured (its alerts carry no price)';
                }
                if ($g['role'] === 'customer' && $g['gap_master_bps'] !== null) {
                    $line .= '; '.self::vsMaster($g['gap_master_bps']);
                }
                $lines[] = $line;
            }
        } elseif ($s['customers_gap_bps'] !== null) {
            // An API without `groups`.
            $lines[] = 'Customers vs the master: '.self::pct($s['customers_gap_bps']);
        }
        $costly = collect($now['by_coin'] ?? [])->filter(fn ($c) => ($c['cost_signal_usd'] ?? 0) > 0)
            ->sortByDesc('cost_signal_usd')->first();
        if ($costly !== null) {
            $lines[] = 'Costliest coin: '.self::coin($costly['coin']).', '.self::money((float) $costly['cost_signal_usd'])
                .' ('.self::pct($costly['slip_signal_bps']).')';
        }
        $prev = $before['summary'] ?? null;
        if (is_array($prev) && ($prev['fills'] ?? 0) > 0 && $prev['slip_signal_bps'] !== null) {
            $lines[] = 'The week before: '.self::pct($prev['slip_signal_bps']).self::cost($prev['cost_signal_usd'])
                .', first fill in '.self::seconds($prev['first_fill_ms']);
        }
        if ($verdict['normal'] !== null) {
            $lines[] = $verdict['normal'];
        }

        $from = $now['filters']['from'];
        $to = $now['filters']['to'];
        $range = Carbon::parse($from)->format('j M').' – '.Carbon::parse($to)->format('j M Y');

        return [
            'title' => "Order speed and price — {$range}",
            'lines' => $lines,
            'link' => $site.'/admin/execution?'.http_build_query(['date' => 'custom', 'from' => $from, 'to' => $to]),
            'flagged' => $verdict['flags'] !== [],
        ];
    }

    /**
     * Was this week clearly worse or slower than the 4 weeks before it? Both
     * tests need a real difference AND a big share of the usual, so a tiny
     * usual figure (0.01 % → 0.02 %) never raises an alarm. No usual weeks,
     * or too few fills in them, = no verdict at all, rather than a guess.
     *
     * @param  array<string, mixed>  $now
     * @param  array<string, mixed>|null  $usual
     * @return array{flags: list<string>, normal: ?string}
     */
    public static function verdict(array $now, ?array $usual): array
    {
        $s = $now['summary'];
        $u = $usual['summary'] ?? null;
        if (! is_array($u) || ($u['fills'] ?? 0) < self::USUAL_MIN_FILLS) {
            return ['flags' => [], 'normal' => null];
        }

        $flags = [];
        $slip = $s['slip_signal_bps'] ?? null;
        $usualSlip = $u['slip_signal_bps'] ?? null;
        if ($slip !== null && $usualSlip !== null && $slip - $usualSlip >= self::WORSE_MIN_BPS
            && ($usualSlip <= 0 || $slip >= $usualSlip * self::WORSE_RATIO)) {
            $flags[] = '⚠️ Worse than usual: '.self::pct($slip).' than the alert, against '
                .self::pct($usualSlip).' in the 4 weeks before';
        }
        $speed = $s['first_fill_ms'] ?? null;
        $usualSpeed = $u['first_fill_ms'] ?? null;
        if ($speed !== null && $usualSpeed !== null && $speed - $usualSpeed >= self::SLOWER_MIN_MS
            && $speed >= $usualSpeed * self::SLOWER_RATIO) {
            $flags[] = '⚠️ Slower than usual: a typical account filled in '.self::seconds($speed)
                .', against '.self::seconds($usualSpeed).' in the 4 weeks before';
        }

        return [
            'flags' => $flags,
            'normal' => $flags === []
                ? 'A normal week (the 4 weeks before: '.self::pct($usualSlip).', first fill in '.self::seconds($usualSpeed).')'
                : null,
        ];
    }

    /** "0.01% worse than the master", "about the same as the master". */
    private static function vsMaster(float $bps): string
    {
        $words = self::pct($bps);

        return $words === 'about the same' ? 'about the same as the master' : $words.' than the master';
    }

    /** Basis points in words: "0.15% worse", "0.02% better", "about the same". */
    public static function pct(?float $bps): string
    {
        if ($bps === null) {
            return 'not measured';
        }
        if (abs($bps) < 0.5) {
            return 'about the same';
        }

        return number_format(abs($bps) / 100, 2).'% '.($bps > 0 ? 'worse' : 'better');
    }

    private static function cost(?float $usd): string
    {
        if ($usd === null || abs($usd) < 0.005) {
            return '';
        }

        return ' · '.self::money(abs($usd)).($usd > 0 ? ' lost' : ' saved');
    }

    private static function money(float $usd): string
    {
        if ($usd >= 1_000_000) {
            return '$'.number_format($usd / 1_000_000, 2).'M';
        }
        if ($usd >= 10_000) {
            return '$'.number_format($usd / 1_000, 1).'k';
        }

        return '$'.number_format($usd, $usd >= 100 ? 0 : 2);
    }

    private static function seconds(?int $ms): string
    {
        if ($ms === null) {
            return '—';
        }

        return number_format($ms / 1000, 2).' s';
    }

    private static function coin(string $symbol): string
    {
        return preg_replace('/_?USDT$/', '', strtoupper($symbol)) ?: $symbol;
    }
}
