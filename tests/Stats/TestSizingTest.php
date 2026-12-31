<?php

declare(strict_types=1);

namespace Tests\Stats;

use PHPUnit\Framework\TestCase;
use Prosper202\Stats\SplitTestAnalysis;
use Prosper202\Stats\TestSizing;

/**
 * What the app adds to the published planner's plan (TestSizingParityTest holds the rest):
 * uneven weights, dates, a power check at an end date and a running test's
 * progress, and the inputs it refuses.
 */
final class TestSizingTest extends TestCase
{
    private const TEXTBOOK = ['variants' => 2, 'base' => 0.1, 'mde' => 0.2, 'daily' => 1000];

    public function testATextbookCaseNeedsTheTextbookCount(): void
    {
        // 10% to 12%, 95% two-sided, 80% power: 3,841 per group (Fleiss, no continuity correction).
        $plan = TestSizing::plan(self::TEXTBOOK);
        self::assertSame(3841, $plan['visitors_needed_per_variant']);
        self::assertSame(7682, $plan['visitors_needed']);
        self::assertSame(2, $plan['weeks']);
        self::assertSame(14, $plan['days']);
        self::assertSame('ok', $plan['status']);
        self::assertGreaterThan(0.8, $plan['at_planned_end']['power']);
        self::assertEqualsWithDelta(0.8, TestSizing::powerAt(0.1, 0.2, 3841), 0.001);
        self::assertEqualsWithDelta(0.2, TestSizing::detectable(0.1, 3841), 0.001);
    }

    public function testTheSmallestWeightSetsThePace(): void
    {
        $uneven = TestSizing::plan(self::TEXTBOOK + ['weights' => [70, 30]]);
        self::assertEqualsWithDelta(300.0, $uneven['visitors_per_variant_per_day'], 1e-9);
        self::assertSame(3841, $uneven['visitors_needed_per_variant']);
        self::assertSame(12804, $uneven['visitors_needed'], 'the 30% version reaches 3,841 after 12,804 visitors in all');
        self::assertSame(2, $uneven['weeks']);

        $even = TestSizing::plan(self::TEXTBOOK + ['weights' => [50, 50]]);
        $plain = TestSizing::plan(self::TEXTBOOK);
        self::assertSame($plain['visitors_needed'], $even['visitors_needed']);
        self::assertSame($plain['curve'], $even['curve']);
    }

    public function testDatesPowerCheckAndProgress(): void
    {
        $plan = TestSizing::plan(self::TEXTBOOK + [
            'start' => '2026-12-02', 'end' => '2026-12-09', 'today' => '2026-12-05', 'visitors_so_far' => [1200, 1000],
        ]);
        self::assertSame('2026-12-02', $plan['start']);
        self::assertSame('2026-12-16', $plan['planned_end']);

        $check = $plan['power_check'];
        self::assertSame(7, $check['days']);
        self::assertSame(3500, $check['visitors_per_variant']);
        self::assertFalse($check['enough'], 'a week is short of 3,841 a version');
        self::assertTrue($check['whole_weeks']);
        self::assertLessThan(0.8, $check['power']);
        self::assertGreaterThan(0.2, $check['detectable_lift']);

        $progress = $plan['progress'];
        self::assertSame(1000, $progress['visitors_per_variant'], 'the version furthest behind');
        self::assertSame(2841, $progress['more_visitors_per_variant']);
        self::assertSame(6, $progress['more_days']);
        self::assertSame('2026-12-11', $progress['enough_visitors_on']);
        self::assertEqualsWithDelta(1000 / 3841, $progress['share_of_needed'], 1e-12);

        $long = TestSizing::plan(self::TEXTBOOK + ['start' => '2026-12-02', 'end' => '2026-12-30']);
        self::assertTrue($long['power_check']['enough']);
    }

    public function testRunningVersionsEachUseTheirOwnScheduledTraffic(): void
    {
        $inputs = self::TEXTBOOK + ['weights' => [90, 10], 'today' => '2026-12-05'];
        $fastArmOnly = TestSizing::plan($inputs + ['visitors_so_far' => [2941, 3841]]);
        self::assertSame(900, $fastArmOnly['progress']['more_visitors_per_variant']);
        self::assertSame(1, $fastArmOnly['progress']['more_days']);
        self::assertSame('2026-12-06', $fastArmOnly['progress']['enough_visitors_on']);

        $both = TestSizing::plan($inputs + ['visitors_so_far' => [2941, 3641]]);
        self::assertSame(2, $both['progress']['more_days'], 'the smaller deficit takes longer on the slower arm');

        $complete = TestSizing::plan($inputs + ['visitors_so_far' => [3841, 4000]]);
        self::assertSame(0, $complete['progress']['more_days']);
        self::assertSame('2026-12-05', $complete['progress']['enough_visitors_on']);
    }

    public function testWeightedProgressRoundsOnlyActualPartialDaysUp(): void
    {
        // The 29% version needs 29 visitors. A fractional daily rate can occur
        // when pace is measured from the test's clicks rather than entered.
        $inputs = [
            'weights' => [71, 29], 'visitors_so_far' => [3841, 3812], 'today' => '2026-12-05',
        ] + self::TEXTBOOK;
        $exact = TestSizing::plan(['daily' => 100] + $inputs);
        self::assertSame(1, $exact['progress']['more_days']);
        self::assertSame('2026-12-06', $exact['progress']['enough_visitors_on']);

        $short = TestSizing::plan(['daily' => 99.999999] + $inputs);
        self::assertSame(2, $short['progress']['more_days']);
        self::assertSame('2026-12-07', $short['progress']['enough_visitors_on']);
    }

    public function testADoneTestNeedsNoMoreDays(): void
    {
        $plan = TestSizing::plan(self::TEXTBOOK + ['visitors_so_far' => [5000, 4000], 'today' => '2026-12-05']);
        self::assertSame(0, $plan['progress']['more_visitors_per_variant']);
        self::assertSame(0, $plan['progress']['more_days']);
        self::assertSame(1.0, $plan['progress']['share_of_needed']);
        self::assertSame('2026-12-05', $plan['progress']['enough_visitors_on']);
    }

    /** A plan longer than TestSizing::MAX_WEEKS is refused before any count is made a whole number or a date. */
    public function testAPlanPastTenYearsIsRefusedAndOneAtTheBoundIsPlanned(): void
    {
        $n = TestSizing::perVariant(0.032, 0.1);
        $atBound = TestSizing::plan(
            ['variants' => 2, 'base' => 0.032, 'mde' => 0.1, 'daily' => 2 * $n / (TestSizing::MAX_WEEKS * 7)]
        );
        self::assertArrayNotHasKey('problems', $atBound);
        self::assertSame(TestSizing::MAX_WEEKS, $atBound['weeks']);

        $past = TestSizing::plan(
            ['variants' => 2, 'base' => 0.032, 'mde' => 0.1, 'daily' => 2 * $n / (TestSizing::MAX_WEEKS * 7 + 1)]
        );
        self::assertSame([TestSizing::TOO_LONG], $past['problems'] ?? null);

        $start = ['variants' => 2, 'start' => '2026-12-01'];
        $tooLong = [
            $start + ['base' => 0.0001, 'mde' => 0.0001, 'daily' => 1, 'weights' => [999999, 1]],
            $start + ['base' => 0.0001, 'mde' => 0.0001, 'daily' => 1],
            $start + ['base' => 0.01, 'mde' => 1.0, 'daily' => 1, 'weights' => [999999, 1]],
            $start + ['base' => 0.000001, 'mde' => 0.01, 'daily' => 1.5, 'weights' => [1, 999999],
                'today' => '2026-12-05', 'visitors_so_far' => [3, 4000000]],
        ];
        foreach ($tooLong as $i => $in) {
            self::assertSame([TestSizing::TOO_LONG], TestSizing::plan($in)['problems'] ?? null, "case $i");
        }
    }

    public function testEveryFasterOptionOfAPlanAtTheBoundStaysWithinIt(): void
    {
        $n = TestSizing::perVariant(0.01, 0.1, ['k' => 4]);
        $plan = TestSizing::plan([
            'variants' => 4, 'base' => 0.01, 'mde' => 0.1, 'daily' => $n / 0.1 / (TestSizing::MAX_WEEKS * 7),
            'weights' => [70, 10, 10, 10], 'upstream' => 0.2, 'start' => '2026-12-01',
        ]);
        self::assertSame(TestSizing::MAX_WEEKS, $plan['weeks']);
        foreach (['two_variants', 'upstream', 'looser'] as $option) {
            self::assertLessThanOrEqual(TestSizing::MAX_WEEKS, $plan['faster'][$option]['weeks'], $option);
        }
    }

    /**
     * @param array<string, mixed> $in
     * @dataProvider refused
     */
    public function testRefusesWhatItCannotPlan(array $in, string $problem): void
    {
        $plan = TestSizing::plan($in + self::TEXTBOOK);
        self::assertArrayHasKey('problems', $plan);
        self::assertContains($problem, $plan['problems']);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refused(): array
    {
        return [
            'no traffic' => [['daily' => 0], 'Enter how many visitors a day reach the test, for example 4,000.'],
            'traffic not a number' => [['daily' => '12abc'], 'Enter how many visitors a day reach the test, for example 4,000.'],
            'rate of 100%' => [['base' => 1], 'Enter the baseline conversion rate as a percentage between 0 and 100, for example 3.2.'],
            'lift past 100%' => [['base' => 0.9], 'A 20% lift on a 90% rate would pass 100%. Use a smaller lift.'],
            'one variant' => [['variants' => 1], 'Use between 2 and 10 variants, counting the control.'],
            'weights miscounted' => [['weights' => [1, 1, 1]], 'Give one weight per variant, none below 0 and not all 0.'],
            'a weight of 0' => [['weights' => [100, 0]], 'A variant with weight 0 gets no visitors, so the test never finishes. Give it a weight or leave it out.'],
            'weights with per-variant traffic' => [['weights' => [1, 1], 'per_variant' => true], 'Give the visitors a day for the whole test when the variants have weights.'],
            'a date that is not a day' => [['start' => '2026-02-30'], 'The start date must be a day written YYYY-MM-DD.'],
            'an end with no start' => [['end' => '2026-12-30'], 'A power check at an end date needs the date the test starts.'],
            'an end before the start' => [['start' => '2026-12-30', 'end' => '2026-12-30'], 'The end date must come after the start date.'],
        ];
    }

    /**
     * The sequential rule sizes a test for the split test results' own call:
     * the visitors a version needs are the ones SplitTestAnalysis says it
     * needs, at every rate, lift and count of versions.
     */
    public function testTheSequentialRuleNeedsWhatTheSplitTestResultsNeed(): void
    {
        $compared = 0;
        foreach ([0.005, 0.01, 0.032, 0.1, 0.4] as $base) {
            foreach ([-0.2, 0.05, 0.1, 0.3, 1.0] as $mde) {
                foreach ([2, 3, 5] as $k) {
                    $ours = TestSizing::perVariant($base, $mde, ['k' => $k, 'rule' => 'sequential']);
                    self::assertSame($ours, TestSizing::perVariant($base, $mde, ['k' => $k, 'rule' => 'sequential', 'sides' => 1, 'correction' => 'none']), 'the rule is two-sided and corrected whatever else is asked');
                    $theirs = (float) SplitTestAnalysis::visitorsPerVersion($base, $mde, $k, 0.95, 0.8);
                    $floor = SplitTestAnalysis::MIN_CONVERSIONS / $base;
                    self::assertGreaterThanOrEqual(max($theirs, ceil($floor - 1e-9)), $ours, "$base $mde $k: at least what the analysis needs");
                    if ($theirs >= $floor) {
                        self::assertSame($theirs, $ours, "$base $mde $k");
                        $compared++;
                    }
                }
            }
        }
        self::assertGreaterThanOrEqual(60, $compared);
    }

    public function testTheSequentialRuleWaitsForThirtyConversionsAVersion(): void
    {
        $n = TestSizing::perVariant(0.01, 3.0, ['rule' => 'sequential']);
        self::assertSame(3000.0, $n, 'no call before 30 conversions a version');
        self::assertLessThan(3000.0, (float) SplitTestAnalysis::visitorsPerVersion(0.01, 3.0));
    }

    /**
     * @param array<string, mixed> $in
     * @dataProvider notTheSplitTestRule
     */
    public function testTheSequentialRuleRefusesWhatTheSplitTestResultsDoNotDo(array $in, string $problem): void
    {
        $plan = TestSizing::plan(['rule' => 'sequential'] + $in + self::TEXTBOOK);
        self::assertSame([$problem], $plan['problems'] ?? null);
        $fixed = TestSizing::plan(['rule' => 'fixed'] + $in + self::TEXTBOOK);
        self::assertArrayNotHasKey('problems', $fixed, 'the fixed-sample rule takes it');
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function notTheSplitTestRule(): array
    {
        return [
            'one-sided' => [['sides' => 1], 'The split test results test both directions, so a plan for them is two-sided.'],
            'uncorrected' => [['variants' => 3, 'correction' => 'none'], 'The split test results split the confidence over the challengers, so a plan for them does too.'],
        ];
    }

    public function testAPlanNamesItsRule(): void
    {
        self::assertSame('fixed', TestSizing::plan(self::TEXTBOOK)['settings']['rule']);
        $plan = TestSizing::plan(['rule' => 'sequential'] + self::TEXTBOOK);
        self::assertSame('sequential', $plan['settings']['rule']);
        self::assertSame(
            ['visitors_needed_per_variant' => (int) SplitTestAnalysis::visitorsPerVersion(0.1, 0.2)],
            array_intersect_key($plan, ['visitors_needed_per_variant' => 1])
        );
        self::assertFalse($plan['faster']['looser']['one_sided'], 'looser is a lower confidence, never one-sided');
        self::assertArrayHasKey('problems', TestSizing::plan(['rule' => 'bayesian'] + self::TEXTBOOK));
    }
}
