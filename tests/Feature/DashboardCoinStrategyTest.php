<?php

namespace Tests\Feature;

use App\Models\UserCredential;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Each coin on the dashboard names the strategy of its LATEST trade
 * (2026-12-27): the open position's entry tag while one is open, else the
 * newest closed trade that carries a strategy.
 */
class DashboardCoinStrategyTest extends EngineTestCase
{
    private string $uniId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->uniId = $this->makeUser();
        $this->makeAccount($this->uniId, ['api_key' => 'strat-key', 'balance' => 1000, 'initial_deposit' => 1000]);
        Sanctum::actingAs(UserCredential::query()->find($this->uniId));
    }

    private function close(string $symbol, ?string $strategy, string $closedAt): void
    {
        DB::table('binance_pastpositions')->insert([
            'uni_id' => $this->uniId, 'api_key' => 'strat-key', 'symbol' => $symbol,
            'position_side' => 'LONG', 'position_amt' => 1, 'entry_price' => 100, 'exit_price' => 110,
            'realized_pnl' => 10, 'side' => 'SELL', 'strategy' => $strategy, 'closed_at' => $closedAt,
        ]);
    }

    private function open(string $symbol): void
    {
        DB::table('binance_positions')->insert([
            'uni_id' => $this->uniId, 'api_key' => 'strat-key', 'symbol' => $symbol,
            'position_side' => 'LONG', 'position_amt' => 1, 'entry_price' => 100, 'mark_price' => 101,
            'unrealized_profit' => 1, 'notional' => 101, 'update_time' => 1,
        ]);
    }

    private function tag(string $symbol, ?string $strategy, string $apiKey = 'strat-key', string $side = 'LONG'): void
    {
        DB::table('open_strategies')->insert([
            'exchange' => 'binance', 'api_key' => $apiKey, 'symbol' => $symbol,
            'position_side' => $side, 'strategy' => $strategy,
        ]);
    }

    /** @return array<string, ?string> coin => strategy */
    private function strategies(string $query = ''): array
    {
        $rows = $this->getJson('/api/dashboard/summary'.$query)->assertOk()->json('summary.by_asset');

        return array_column($rows, 'strategy', 'id');
    }

    public function test_the_newest_closed_trade_names_the_strategy(): void
    {
        $this->close('BTCUSDT', 'ANN Original', '2026-12-20 10:00:00');
        $this->close('BTCUSDT', 'ANN V3', '2026-12-24 10:00:00');
        $this->close('LTCUSDT', 'VWMA-Reversion', '2026-12-01 10:00:00');

        $this->assertEquals(['BTCUSDT' => 'ANN V3', 'LTCUSDT' => 'VWMA-Reversion'], $this->strategies());
        $this->assertSame(['BTCUSDT' => 'ANN V3'], $this->strategies('?coins=BTCUSDT'));
    }

    public function test_a_trade_with_no_strategy_does_not_hide_the_last_known_one(): void
    {
        $this->close('BTCUSDT', 'ANN V3', '2026-12-20 10:00:00');
        $this->close('BTCUSDT', null, '2026-12-24 10:00:00');
        $this->close('ETHUSDT', null, '2026-12-24 10:00:00');

        $this->assertEquals(['BTCUSDT' => 'ANN V3', 'ETHUSDT' => null], $this->strategies());
    }

    public function test_an_open_position_wins_over_closed_trades(): void
    {
        $this->close('BTCUSDT', 'ANN Original', '2026-12-24 10:00:00');
        $this->open('BTCUSDT');
        $this->tag('BTCUSDT', 'ANN V3');

        $this->assertSame(['BTCUSDT' => 'ANN V3'], $this->strategies());
    }

    public function test_a_leftover_tag_or_another_accounts_tag_is_ignored(): void
    {
        $this->close('BTCUSDT', 'ANN V3', '2026-12-24 10:00:00');
        $this->tag('BTCUSDT', 'Leftover');              // nothing open any more
        $this->close('LTCUSDT', 'VWMA-Reversion', '2026-12-24 10:00:00');
        $this->open('LTCUSDT');
        $this->tag('LTCUSDT', 'Someone else', 'other-key');
        $this->tag('LTCUSDT', 'Other side', 'strat-key', 'SHORT');

        $this->assertEquals(['BTCUSDT' => 'ANN V3', 'LTCUSDT' => 'VWMA-Reversion'], $this->strategies());
    }
}
