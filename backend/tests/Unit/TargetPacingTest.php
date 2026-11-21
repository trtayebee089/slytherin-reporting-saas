<?php

namespace Tests\Unit;

use App\Support\Targets\Pacing;
use Tests\TestCase;

/**
 * Target pacing formulas. The same vectors are checked by the front end's
 * tests/unit/targets.test.ts, so mock mode and the API agree.
 */
class TargetPacingTest extends TestCase
{
    public function test_behind_example_from_the_brief(): void
    {
        // Nov 1–10, $100,000 target, $35,000 after five days
        $r = Pacing::additive('higher', 100000, 35000, 10, 5, Pacing::IN_PROGRESS);
        $this->assertEqualsWithDelta(0.35, $r['achievement'], 1e-9);
        $this->assertEquals(65000, $r['remaining']);
        $this->assertEquals(13000, $r['requiredDaily']);
        $this->assertEquals(7000, $r['currentDaily']);
        $this->assertEquals(70000, $r['projected']);
        $this->assertEqualsWithDelta(0.70, $r['projectedAchievement'], 1e-9);
        $this->assertEquals(50000, $r['expectedToDate']);
        $this->assertEquals(-15000, $r['variance']);
        $this->assertSame('behind', $r['status']);
    }

    public function test_ahead_example_from_the_brief(): void
    {
        $r = Pacing::additive('higher', 100000, 60000, 10, 5, Pacing::IN_PROGRESS);
        $this->assertEquals(40000, $r['remaining']);
        $this->assertEquals(8000, $r['requiredDaily']);
        $this->assertEquals(12000, $r['currentDaily']);
        $this->assertEquals(120000, $r['projected']);
        $this->assertEqualsWithDelta(1.2, $r['projectedAchievement'], 1e-9);
        $this->assertEquals(10000, $r['variance']);
        $this->assertSame('ahead', $r['status']);
    }

    public function test_status_thresholds(): void
    {
        $status = fn (float $actualAfterHalf) => Pacing::additive('higher', 1000, $actualAfterHalf, 10, 5, Pacing::IN_PROGRESS)['status'];
        $this->assertSame('ahead', $status(525));     // projected 105 %
        $this->assertSame('on_track', $status(500));  // 100 %
        $this->assertSame('on_track', $status(475));  // 95 %
        $this->assertSame('behind', $status(470));    // 94 %
        $this->assertSame('behind', $status(350));    // 70 %
        $this->assertSame('at_risk', $status(345));   // 69 %
        // Already at the target mid-period
        $this->assertSame('achieved', $status(1000));
    }

    public function test_completed_period(): void
    {
        $hit = Pacing::additive('higher', 1000, 1010, 10, 10, Pacing::COMPLETED);
        $this->assertSame('achieved', $hit['status']);
        $this->assertNull($hit['requiredDaily']); // no days left
        $this->assertEquals(0, $hit['remaining']);
        $this->assertEquals(1010, $hit['projected']);
        $this->assertEquals(1000, $hit['expectedToDate']);

        $this->assertSame('behind', Pacing::additive('higher', 1000, 800, 10, 10, Pacing::COMPLETED)['status']);
        $this->assertSame('at_risk', Pacing::additive('higher', 1000, 500, 10, 10, Pacing::COMPLETED)['status']);
    }

    public function test_period_not_started_or_without_data(): void
    {
        $r = Pacing::additive('higher', 1000, 0, 10, 0, Pacing::UPCOMING);
        $this->assertSame('not_started', $r['status']);
        $this->assertNull($r['currentDaily']);
        $this->assertNull($r['projected']);
        $this->assertEquals(100, $r['requiredDaily']);
        $this->assertEquals(0, $r['expectedToDate']);

        $this->assertSame('awaiting_data', Pacing::additive('higher', 1000, 0, 10, 0, Pacing::AWAITING_DATA)['status']);
        $this->assertSame(Pacing::AWAITING_DATA, Pacing::state(10, 0, true));
        $this->assertSame(Pacing::UPCOMING, Pacing::state(10, 0, false));
        $this->assertSame(Pacing::IN_PROGRESS, Pacing::state(10, 3, true));
        $this->assertSame(Pacing::COMPLETED, Pacing::state(10, 10, true));
    }

    public function test_zero_and_missing_targets(): void
    {
        $none = Pacing::additive('higher', null, 500, 10, 5, Pacing::IN_PROGRESS);
        $this->assertSame('no_target', $none['status']);
        $this->assertNull($none['achievement']);
        $this->assertNull($none['remaining']);
        $this->assertEquals(100, $none['currentDaily']); // actual pacing is still shown

        $zero = Pacing::additive('higher', 0, 500, 10, 5, Pacing::IN_PROGRESS);
        $this->assertNull($zero['achievement']); // no division by zero
        $this->assertNull($zero['projectedAchievement']);
        $this->assertEquals(0, $zero['remaining']);
        $this->assertEquals(0, $zero['requiredDaily']);
        $this->assertSame('on_track', $zero['status']);
    }

    public function test_negative_values(): void
    {
        // Net profit planned as a loss of 1,000; running at −50/day for 10 days → −500
        $loss = Pacing::additive('higher', -1000, -250, 10, 5, Pacing::IN_PROGRESS);
        $this->assertNull($loss['achievement']);
        $this->assertEquals(-500, $loss['projected']);
        $this->assertSame('on_track', $loss['status']);
        // A positive target with a negative actual is at risk, never "ahead"
        $this->assertSame('at_risk', Pacing::additive('higher', 1000, -100, 10, 5, Pacing::IN_PROGRESS)['status']);
        $this->assertEquals(1100, Pacing::additive('higher', 1000, -100, 10, 5, Pacing::IN_PROGRESS)['remaining']);
    }

    public function test_ad_spend_is_a_budget(): void
    {
        $status = fn (float $spentAfterHalf) => Pacing::additive('budget', 1000, $spentAfterHalf, 10, 5, Pacing::IN_PROGRESS)['status'];
        $this->assertSame('on_track', $status(500));
        $this->assertSame('on_track', $status(520));
        $this->assertSame('behind', $status(560));   // 12 % over
        $this->assertSame('behind', $status(440));   // 12 % under
        $this->assertSame('at_risk', $status(600));  // 20 % over
        $this->assertSame('achieved', Pacing::additive('budget', 1000, 990, 10, 10, Pacing::COMPLETED)['status']);
    }

    public function test_ratios_are_computed_from_their_parts(): void
    {
        // ACOS target 30 %; 5 of 10 days: ad spend 300, ad sales 1,200 → 25 %
        $r = Pacing::ratio(0.30, 300, 1200, 10, 5, Pacing::IN_PROGRESS);
        $this->assertEqualsWithDelta(0.25, $r['actual'], 1e-9);
        $this->assertEqualsWithDelta(-0.05, $r['variance'], 1e-9);
        $this->assertEqualsWithDelta(0.25, $r['projected'], 1e-9);
        $this->assertNull($r['achievement']);
        $this->assertNull($r['requiredDaily']);
        $this->assertNull($r['remaining']);
        // Whole period at 30 % on 2,400 projected ad sales allows 720 spend; 420 left on 1,200
        $this->assertEqualsWithDelta(0.35, $r['requiredRatio'], 1e-9);
        $this->assertSame('ahead', $r['status']);

        $this->assertSame('on_track', Pacing::ratio(0.30, 345, 1200, 10, 5, Pacing::IN_PROGRESS)['status']); // 28.75 %
        $this->assertSame('behind', Pacing::ratio(0.30, 390, 1200, 10, 5, Pacing::IN_PROGRESS)['status']);   // 32.5 %
        $this->assertSame('at_risk', Pacing::ratio(0.30, 480, 1200, 10, 5, Pacing::IN_PROGRESS)['status']);  // 40 %
        $this->assertSame('achieved', Pacing::ratio(0.30, 700, 2400, 10, 10, Pacing::COMPLETED)['status']);
    }

    public function test_ratio_edge_cases(): void
    {
        // Spend without sales: no ratio, over any target
        $r = Pacing::ratio(0.30, 100, 0, 10, 5, Pacing::IN_PROGRESS);
        $this->assertNull($r['actual']);
        $this->assertNull($r['variance']);
        $this->assertSame('at_risk', $r['status']);
        // No activity at all meets the target
        $this->assertSame('on_track', Pacing::ratio(0.30, 0, 0, 10, 5, Pacing::IN_PROGRESS)['status']);
        // Already far over: the rest of the period would need a negative ratio → 0
        $this->assertEquals(0, Pacing::ratio(0.10, 1000, 1000, 10, 5, Pacing::IN_PROGRESS)['requiredRatio']);
        $this->assertEqualsWithDelta(0.30, Pacing::ratio(0.30, 0, 0, 10, 0, Pacing::UPCOMING)['requiredRatio'], 1e-9);
        $this->assertSame('no_target', Pacing::ratio(null, 1, 2, 10, 5, Pacing::IN_PROGRESS)['status']);
    }

    public function test_monthly_targets(): void
    {
        $this->assertEquals(350000, Pacing::monthlySum([100000, 120000, 130000]));
        $this->assertNull(Pacing::monthlySum([100000, null, 130000]));
        // ACOS 30 % on 10k ad sales and 20 % on 30k (and 20 % on 0) → 9k / 40k
        $this->assertEqualsWithDelta(0.225, Pacing::monthlyRatioTarget([0.30, 0.20, 0.20], [10000, 30000, 0], [10, 10, 10]), 1e-9);
        // No denominator targets: weighted by period length
        $this->assertEqualsWithDelta((0.3 * 10 + 0.2 * 10 + 0.1 * 11) / 31, Pacing::monthlyRatioTarget([0.3, 0.2, 0.1], [null, null, null], [10, 10, 11]), 1e-9);
        $this->assertNull(Pacing::monthlyRatioTarget([0.3, null, 0.1], [null, null, null], [10, 10, 11]));
    }

    public function test_overall_status(): void
    {
        $m = fn (string $metric, string $status) => ['metric' => $metric, 'status' => $status];
        $this->assertSame('ahead', Pacing::overall([$m('units', 'at_risk'), $m('sales', 'ahead')]));
        $this->assertSame('behind', Pacing::overall([$m('sales', 'no_target'), $m('units', 'on_track'), $m('orders', 'behind')]));
        $this->assertSame('no_target', Pacing::overall([$m('sales', 'no_target')]));
    }
}
