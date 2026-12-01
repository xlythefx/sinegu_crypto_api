<?php

namespace Tests\Feature;

use App\Services\Returns\ReturnCalculator;
use Tests\TestCase;

/**
 * ReturnCalculator::maxDrawdown — every Max Drawdown % on the platform
 * (dashboard, Performance Analytics, Positions, Asset Performance) since
 * 2026-12-01: the deepest fall of the running sum of the days' % (or a coin's
 * trade shares) from its high so far, in percentage points — the same curve
 * Total Return draws. It used to be a dollar walk divided by a capital figure
 * (the live master once read −3392.46% on it, and a withdrawal moved it).
 *
 * Expected figures are derived by hand from the rule.
 */
class MaxDrawdownTest extends TestCase
{
    public function test_the_deepest_fall_of_the_added_days_from_their_high(): void
    {
        // Sum reads 3, 2, 0, 5: down 3 points from the high of 3.
        $this->assertSame(3.0, ReturnCalculator::maxDrawdown([3.0, -1.0, -2.0, 5.0]));
    }

    public function test_the_deepest_dip_wins_not_the_first_one(): void
    {
        // 1, 0 (−1), 2, −3 (−5 from the high of 2).
        $this->assertSame(5.0, ReturnCalculator::maxDrawdown([1.0, -1.0, 2.0, -5.0]));
    }

    public function test_the_fall_counts_from_the_high_not_from_zero(): void
    {
        // 0.25 then −0.82: 1.07 points below the high of 0.25.
        $this->assertSame(1.07, ReturnCalculator::maxDrawdown([0.25, -1.07]));
        // Losing from the first day: the high is the starting 0.
        $this->assertSame(1.5, ReturnCalculator::maxDrawdown([-1.0, -0.5]));
    }

    public function test_never_falling_is_zero_and_unmeasured_days_are_skipped(): void
    {
        $this->assertSame(0.0, ReturnCalculator::maxDrawdown([1.0, 2.0, 0.5]));
        $this->assertSame(0.0, ReturnCalculator::maxDrawdown([]));
        $this->assertSame(2.0, ReturnCalculator::maxDrawdown([1.0, null, -2.0, 1.0]));
    }
}
