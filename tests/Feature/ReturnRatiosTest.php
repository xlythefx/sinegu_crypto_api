<?php

namespace Tests\Feature;

use App\Services\Returns\ReturnCalculator;
use Tests\TestCase;

/**
 * ReturnCalculator::ratios — Sharpe, Sortino and volatility of the daily %
 * Total Return adds (2026-12-05), shared by the dashboard and Performance
 * Analytics. Expected figures derived by hand: √252 = 15.8745079.
 */
class ReturnRatiosTest extends TestCase
{
    public function test_ratios_of_a_winning_and_a_losing_day(): void
    {
        // +3% then −1%: mean 1, sample σ = √((2² + 2²) / 1) = 2.8284,
        // downside σ = √((0² + 1²) / 2) = 0.7071.
        $this->assertSame(
            ['volatility' => 44.9, 'sharpe' => 5.61, 'sortino' => 22.45],
            ReturnCalculator::ratios([3.0, -1.0]),
        );
    }

    public function test_the_same_days_score_the_same_whatever_the_account_size(): void
    {
        // A % is already size-free: +10/+20 and +2/+4 have the same mean/σ.
        // Mean 15, σ 7.0711 → 15 / 7.0711 × 15.8745 = 33.67; no losing day.
        $this->assertSame(
            ['volatility' => 112.25, 'sharpe' => 33.67, 'sortino' => null],
            ReturnCalculator::ratios([10.0, 20.0]),
        );
        $this->assertSame(33.67, ReturnCalculator::ratios([2.0, null, 4.0])['sharpe']);
    }

    public function test_nothing_to_measure_is_null_never_zero(): void
    {
        $none = ['volatility' => null, 'sharpe' => null, 'sortino' => null];
        $this->assertSame($none, ReturnCalculator::ratios([]));
        $this->assertSame($none, ReturnCalculator::ratios([1.5]));          // one day
        $this->assertSame($none, ReturnCalculator::ratios([null, 2.0]));    // one measured day
        $this->assertSame($none, ReturnCalculator::ratios([1.5, 1.5, 1.5])); // no deviation, no loss
    }
}
