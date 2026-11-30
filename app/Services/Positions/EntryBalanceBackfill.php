<?php

namespace App\Services\Positions;

use App\Services\Exchanges\ExchangeSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fills `{x}_pastpositions.entry_balance` for closes made before the engine
 * carried it (2026-11-30), from the Signal Log: every filled entry has
 * recorded the balance it was sized on (`trade_logs.details[].sizing.balance`)
 * and its quantity. A close's entries are that account's filled entries on
 * the same coin and side since its previous close on that coin and side; the
 * close gets their size-weighted average — what the engine now stores live.
 *
 * Only ever fills a NULL (a value the engine wrote is the truth); a close no
 * logged entry explains stays NULL and keeps the day-start balance.
 * Accounts are matched by owner (`uni_id`) and exchange: one account per user
 * per exchange.
 */
class EntryBalanceBackfill
{
    /** How far before a close an entry is looked for when no earlier close bounds it. */
    private const FIRST_WINDOW_DAYS = 30;

    /**
     * @return array{closes: int, filled: int, unmatched: int, samples: list<array>}
     */
    public function run(string $exchange, bool $dryRun): array
    {
        $entries = $this->loggedEntries($exchange);
        $table = ExchangeSchema::for($exchange)->pastPositions;

        $closes = DB::table($table)
            ->where('is_sandbox', 0)
            ->orderBy('closed_at')
            ->get(['id', 'uni_id', 'symbol', 'position_side', 'side', 'closed_at', 'entry_balance']);

        $previous = [];
        $filled = 0;
        $unmatched = 0;
        $samples = [];
        foreach ($closes as $close) {
            $key = $close->uni_id.'|'.self::coin($close->symbol).'|'.TradeSide::closed($close->position_side, $close->side);
            $at = Carbon::parse($close->closed_at, 'UTC')->getTimestamp();
            $from = $previous[$key] ?? $at - self::FIRST_WINDOW_DAYS * 86400;
            $previous[$key] = $at;

            if ($close->entry_balance !== null) {
                continue;
            }
            $weight = 0.0;
            $sum = 0.0;
            foreach ($entries[$key] ?? [] as [$ts, $balance, $qty]) {
                if ($ts > $from && $ts <= $at) {
                    $sum += $balance * $qty;
                    $weight += $qty;
                }
            }
            if ($weight <= 0) {
                $unmatched++;

                continue;
            }
            $value = round($sum / $weight, 8);
            $filled++;
            if (count($samples) < 5) {
                $samples[] = ['id' => $close->id, 'symbol' => $close->symbol, 'closed_at' => $close->closed_at, 'entry_balance' => $value];
            }
            if (! $dryRun) {
                DB::table($table)->where('id', $close->id)->whereNull('entry_balance')->update(['entry_balance' => $value]);
            }
        }

        return ['closes' => $closes->count(), 'filled' => $filled, 'unmatched' => $unmatched, 'samples' => $samples];
    }

    /**
     * Every filled entry the Signal Log recorded with a balance, keyed
     * "uni_id|COIN|LONG|SHORT" → list of [unix ts, balance, quantity].
     *
     * @return array<string, list<array{0: int, 1: float, 2: float}>>
     */
    private function loggedEntries(string $exchange): array
    {
        $out = [];
        DB::table('trade_logs')
            ->where('exchange', $exchange)
            ->whereIn('action', ['BUY', 'SELL'])
            ->where('filled', '>', 0)
            ->orderBy('id')
            ->select(['id', 'ts', 'action', 'ticker', 'details'])
            ->chunkById(500, function ($rows) use (&$out) {
                foreach ($rows as $row) {
                    $side = strtoupper((string) $row->action) === 'BUY' ? 'LONG' : 'SHORT';
                    $coin = self::coin($row->ticker);
                    $ts = Carbon::parse($row->ts, 'UTC')->getTimestamp();
                    foreach (json_decode((string) $row->details, true) ?: [] as $d) {
                        if (! is_array($d) || ($d['status'] ?? null) !== 'filled' || empty($d['uni_id'])) {
                            continue;
                        }
                        $balance = (float) ($d['sizing']['balance'] ?? 0);
                        $qty = (float) ($d['quantity'] ?? $d['sizing']['quantity'] ?? 0);
                        if ($balance > 0 && $qty > 0) {
                            $out[$d['uni_id'].'|'.$coin.'|'.$side][] = [$ts, $balance, $qty];
                        }
                    }
                }
            });

        return $out;
    }

    /** "LTC_USDT" and "LTCUSDT" are one coin. */
    private static function coin(?string $symbol): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $symbol)) ?? '';
    }
}
