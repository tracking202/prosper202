<?php

declare(strict_types=1);

namespace Tests\Stats;

use PHPUnit\Framework\TestCase;
use Prosper202\Stats\SplitTestAnalysis;

/**
 * What the app adds to the split test checker's engine, and what it refuses
 * (SplitTestAnalysisParityTest holds the rest to the checker's answers).
 */
final class SplitTestAnalysisTest extends TestCase
{
    /** @return list<array{name: string, visitors: int, conversions: int}> */
    private static function two(int $n1, int $c1, int $n2, int $c2): array
    {
        return [
            ['name' => 'A', 'visitors' => $n1, 'conversions' => $c1],
            ['name' => 'B', 'visitors' => $n2, 'conversions' => $c2],
        ];
    }

    public function testNumbersItCannotReadAreProblemsNamingTheVersion(): void
    {
        self::assertSame(['A test needs at least two versions.'], SplitTestAnalysis::analyze([
            ['name' => 'A', 'visitors' => 10, 'conversions' => 1],
        ])['problems']);
        self::assertSame(['B has no visitors yet.'], SplitTestAnalysis::analyze(self::two(10, 1, 0, 0))['problems']);
        self::assertSame(['B has more conversions than visitors.'], SplitTestAnalysis::analyze(self::two(10, 1, 5, 6))['problems']);
        $same = self::two(10, 1, 10, 2);
        $same[1]['name'] = 'A';
        self::assertSame(['Two versions are named A.'], SplitTestAnalysis::analyze($same)['problems']);
    }

    public function testSettingsOutsideTheirRangeAreRefused(): void
    {
        foreach ([['confidence' => 0.5], ['confidence' => 1.0], ['mde' => 0.0], ['mde' => 10.5], ['draws' => 999]] as $bad) {
            try {
                SplitTestAnalysis::analyze(self::two(100, 5, 100, 6), $bad);
                self::fail('took ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        SplitTestAnalysis::analyze(self::two(100, -1, 100, 6));
    }

    public function testTheSameNumbersGiveTheSameAnswer(): void
    {
        self::assertSame(
            SplitTestAnalysis::analyze(self::two(4000, 200, 4000, 230), ['days' => 9]),
            SplitTestAnalysis::analyze(self::two(4000, 200, 4000, 230), ['days' => 9])
        );
    }

    public function testRevenuePerVisitorIsComparedWhenEveryVersionHasItsSums(): void
    {
        $versions = self::two(5000, 250, 5000, 300);
        // A: 250 sales of 10.00; B: 300 of 15.00.
        $versions[0] += ['revenue' => 2500.0, 'revenue_squares' => 25000.0];
        $versions[1] += ['revenue' => 4500.0, 'revenue_squares' => 67500.0];
        $r = SplitTestAnalysis::analyze($versions, ['days' => 10])['revenue_per_visitor'];
        self::assertSame('B', $r['best']);
        self::assertEqualsWithDelta(0.5, $r['versions'][0]['revenue_per_visitor'], 1e-12);
        self::assertEqualsWithDelta(0.9, $r['versions'][1]['revenue_per_visitor'], 1e-12);
        self::assertGreaterThan(0.99, $r['versions'][1]['chance_beats_control']);

        unset($versions[1]['revenue_squares']);
        self::assertArrayNotHasKey('revenue_per_visitor', SplitTestAnalysis::analyze($versions, ['days' => 10]));
    }

    public function testDaysLeftFollowTheTrafficGivenOverTheAverage(): void
    {
        $average = SplitTestAnalysis::analyze(self::two(2000, 100, 2000, 112), ['days' => 10])['plan'];
        $slower = SplitTestAnalysis::analyze(self::two(2000, 100, 2000, 112), ['days' => 10, 'visitors_per_day' => 40.0])['plan'];
        self::assertSame($average['more_visitors'], $slower['more_visitors']);
        self::assertGreaterThan($average['more_days'], $slower['more_days']);
        self::assertNull(SplitTestAnalysis::analyze(self::two(2000, 100, 2000, 112))['plan']['more_days']);
    }

    public function testTheSummaryNeverCallsAChanceCertain(): void
    {
        $r = SplitTestAnalysis::analyze(self::two(50000, 500, 50000, 1500), ['days' => 10]);
        self::assertSame('winner', $r['verdict']['kind']);
        self::assertStringNotContainsString('100%', $r['verdict']['summary']);
        self::assertStringContainsString('more than 99.9% chance', $r['verdict']['summary']);
    }

    public function testTheSummaryNamesNoCountOfVisitors(): void
    {
        $noDays = SplitTestAnalysis::analyze(self::two(2000, 100, 2000, 112));
        self::assertSame('Too early to call: B leads with an 80% chance of being best. About 14.8 times the visitors so far'
            . ' would confirm the 12% difference it shows now, if it is real.', $noDays['verdict']['summary']);
        $withDays = SplitTestAnalysis::analyze(self::two(2000, 100, 2000, 112), ['days' => 10]);
        self::assertSame('Too early to call: B leads with an 80% chance of being best. About 138 more days at the current traffic'
            . ' would confirm the 12% difference it shows now, if it is real.', $withDays['verdict']['summary']);
        self::assertStringNotContainsString((string) $withDays['plan']['more_visitors_to_call'], $withDays['verdict']['summary']);
    }

    public function testTheSummaryPromisesNoWaitForADifferenceItHasNotSeen(): void
    {
        $equal = SplitTestAnalysis::analyze(self::two(200, 3, 200, 3), ['days' => 10]);
        self::assertSame(0.0, $equal['plan']['observed_lift']);
        self::assertNull($equal['plan']['more_visitors_to_call']);
        self::assertNull($equal['plan']['more_days_to_call']);
        self::assertSame('Too early to call: no version converts better than the others yet.', $equal['verdict']['summary']);
        self::assertSame('Too early to call: no version converts better than the others yet.',
            SplitTestAnalysis::analyze(self::two(200, 3, 200, 3))['verdict']['summary']);
        // A tie names no leader, whichever the draws favour.
        self::assertSame('Too early to call: no version converts better than the others yet.',
            SplitTestAnalysis::analyze(self::two(100, 0, 100, 0))['verdict']['summary']);
    }

    /**
     * A control that has not converted has no lift to size a wait by; the
     * rates themselves do, so the wait is one that arrives, and a clear
     * difference is called.
     */
    public function testAControlWithoutConversionsIsSizedFromTheRates(): void
    {
        $early = SplitTestAnalysis::analyze(self::two(50, 0, 50, 2), ['days' => 10]);
        self::assertSame(95, $early['plan']['more_days_to_call']);
        self::assertSame('Too early to call: B leads with an 88% chance of being best. About 95 more days at the current traffic'
            . ' would confirm the difference it shows now, if it is real.', $early['verdict']['summary']);
        $clear = SplitTestAnalysis::analyze(self::two(50000, 0, 50000, 1500), ['days' => 30]);
        self::assertSame(['kind' => 'winner', 'best' => 'B', 'held' => null, 'held_by' => []], array_diff_key($clear['verdict'], ['summary' => 1]));
        self::assertSame('B wins: a more than 99.9% chance it converts best, and A has not converted.', $clear['verdict']['summary']);
        // The checker's plan for the same numbers sizes a lift of nothing.
        self::assertGreaterThan(1e9, $clear['plan']['more_visitors']);
        self::assertSame(0, $clear['plan']['more_visitors_to_call']);
    }

    /**
     * A version that converts poorly, or not at all, holds no call: the
     * conversions are counted between the versions.
     */
    public function testAVersionThatConvertsPoorlyHoldsNothing(): void
    {
        foreach ([[10000, 300, 10000, 15], [50000, 1500, 50000, 0]] as $counts) {
            $r = SplitTestAnalysis::analyze(self::two(...$counts), ['days' => 30]);
            self::assertSame('control', $r['verdict']['kind'], json_encode($counts));
            self::assertSame([], $r['verdict']['held_by']);
            self::assertStringStartsWith('A (the control) is best', $r['verdict']['summary']);
        }
    }

    /**
     * The visitors a call waits for are each side's own: a side sent a tenth
     * of the traffic is not read as the average side.
     */
    public function testASmallSideHoldsTheCall(): void
    {
        $r = SplitTestAnalysis::analyze(self::two(9000, 270, 1000, 45), ['days' => 10, 'weights' => [90, 10]]);
        self::assertSame(0, $r['plan']['more_visitors'], 'the checker\'s plan, on the average side, is met');
        self::assertSame(['kind' => 'running', 'best' => 'B', 'held' => 'winner', 'held_by' => ['sample_size']],
            array_diff_key($r['verdict'], ['summary' => 1]));
        self::assertSame(10, $r['plan']['more_days_to_call']);
        self::assertStringEndsWith(' About 10 more days at the current traffic would confirm the 50% difference it shows now, if it is real.',
            $r['verdict']['summary']);
    }

    public function testNoExpectedLossBeforeAnyVersionConverts(): void
    {
        $none = SplitTestAnalysis::analyze(self::two(200, 0, 200, 0), ['days' => 5]);
        self::assertSame([null, null], array_column($none['versions'], 'expected_loss'));
        $one = SplitTestAnalysis::analyze(self::two(200, 0, 200, 1), ['days' => 5]);
        foreach ($one['versions'] as $v) {
            self::assertIsFloat($v['expected_loss']);
            self::assertLessThan(10.0, $v['expected_loss']);
        }
    }

    public function testACallOnEarlyLuckIsHeldBack(): void
    {
        $early = SplitTestAnalysis::analyze(self::two(100, 0, 100, 5), ['days' => 1]);
        self::assertSame(['kind' => 'running', 'best' => 'B', 'held' => 'winner', 'held_by' => ['short_run', 'few_conversions', 'sample_size']],
            array_diff_key($early['verdict'], ['summary' => 1]));
        self::assertSame('Too early to call: B leads with a 99% chance of being best. It calls a result once the versions have 60'
            . ' conversions between them and the test has run a week. About 2 more days at the current traffic would confirm the'
            . ' difference it shows now, if it is real.', $early['verdict']['summary']);
        $control = SplitTestAnalysis::analyze(self::two(1000, 5, 1000, 0), ['days' => 10]);
        self::assertSame('running', $control['verdict']['kind']);
        self::assertSame('control', $control['verdict']['held']);
        self::assertStringStartsWith('Too early to call: A leads', $control['verdict']['summary']);
    }

    /**
     * Each case trips one condition alone, so removing any one of them turns
     * its case into a call.
     *
     * @return array<string, array{0: list<int>, 1: array<string, int>, 2: string, 3: string}>
     */
    public static function heldByOneCondition(): array
    {
        return [
            'a short run' => [[50000, 500, 50000, 1500], ['days' => 3], 'short_run', ' It calls a result once the test has run a week.'],
            'few conversions' => [[3000, 5, 3000, 40], ['days' => 10], 'few_conversions', ' It calls a result once the versions have 60 conversions between them.'],
            'too few visitors' => [[3000, 90, 3000, 120], ['days' => 10], 'sample_size', ' About 14 more days at the current traffic would confirm the 33.3% difference it shows now, if it is real.'],
        ];
    }

    /**
     * @dataProvider heldByOneCondition
     * @param list<int> $counts
     * @param array<string, int> $options
     */
    public function testEachConditionHoldsACallAlone(array $counts, array $options, string $by, string $why): void
    {
        $r = SplitTestAnalysis::analyze(self::two(...$counts), $options);
        self::assertSame('running', $r['verdict']['kind']);
        self::assertSame('winner', $r['verdict']['held']);
        self::assertSame([$by], $r['verdict']['held_by']);
        self::assertStringEndsWith($why, $r['verdict']['summary']);
    }

    public function testACallWithTheNumbersIsMade(): void
    {
        foreach ([['days' => 10], []] as $options) {
            $r = SplitTestAnalysis::analyze(self::two(50000, 500, 50000, 1500), $options);
            self::assertSame('winner', $r['verdict']['kind']);
            self::assertNull($r['verdict']['held']);
            self::assertSame([], $r['verdict']['held_by']);
        }
        // Days not known hold nothing by themselves; the other conditions still do.
        self::assertSame(['few_conversions', 'sample_size'], SplitTestAnalysis::analyze(self::two(100, 0, 100, 5))['verdict']['held_by']);
    }

    /**
     * Two versions that convert the same, looked at every day for 30 days as
     * the Setup page does: the checker's call alone named a winner or a best
     * control at some look in about a third of such tests.
     */
    public function testLookingEveryDayRarelyCallsADifferenceThatIsNotThere(): void
    {
        mt_srand(20261201);
        $runs = 60;
        $called = 0;
        $calledUnheld = 0;
        for ($r = 0; $r < $runs; $r++) {
            $n = [0, 0];
            $c = [0, 0];
            $once = false;
            $onceUnheld = false;
            for ($day = 1; $day <= 30; $day++) {
                for ($j = 0; $j < 2; $j++) {
                    for ($i = 0; $i < 100; $i++) {
                        $n[$j]++;
                        $c[$j] += mt_rand(1, 100) <= 3 ? 1 : 0;
                    }
                }
                $verdict = SplitTestAnalysis::analyze(self::two($n[0], $c[0], $n[1], $c[1]), ['days' => $day, 'draws' => 1000])['verdict'];
                $once = $once || in_array($verdict['kind'], ['winner', 'control', 'beats_control'], true);
                $onceUnheld = $onceUnheld || $verdict['held'] !== null || in_array($verdict['kind'], ['winner', 'control', 'beats_control'], true);
            }
            $called += $once ? 1 : 0;
            $calledUnheld += $onceUnheld ? 1 : 0;
        }
        // The same runs make the checker's calls often; held, almost never.
        self::assertGreaterThan(0.15 * $runs, $calledUnheld);
        self::assertLessThanOrEqual(0.05 * $runs, $called);
    }

    /**
     * The same, with the control sent 90% of the traffic: the side sent 10%
     * was read as the average side, and the checker's call held to that
     * named a winner or a best control in about a fifth of such tests.
     */
    public function testLookingEveryDayAtAnUnequalSplitRarelyCallsADifferenceThatIsNotThere(): void
    {
        mt_srand(20261202);
        $runs = 60;
        $called = 0;
        for ($r = 0; $r < $runs; $r++) {
            $n = [0, 0];
            $c = [0, 0];
            for ($day = 1; $day <= 30; $day++) {
                for ($i = 0; $i < 1000; $i++) {
                    $j = mt_rand(1, 10) === 1 ? 1 : 0;
                    $n[$j]++;
                    $c[$j] += mt_rand(1, 100) <= 3 ? 1 : 0;
                }
                $verdict = SplitTestAnalysis::analyze(self::two($n[0], $c[0], $n[1], $c[1]), ['days' => $day, 'draws' => 1000, 'weights' => [90, 10]])['verdict'];
                if (in_array($verdict['kind'], ['winner', 'control', 'beats_control'], true)) {
                    $called++;
                    break;
                }
            }
        }
        self::assertLessThanOrEqual(0.05 * $runs, $called);
    }

    public function testAnUnevenSplitIsCalledBeforeAnyWinner(): void
    {
        $r = SplitTestAnalysis::analyze(self::two(7000, 350, 3000, 160), ['days' => 5]);
        self::assertSame('srm', $r['verdict']['kind']);
        self::assertSame('equal', $r['sample_ratio']['weights']);
        $asMeant = SplitTestAnalysis::analyze(self::two(7000, 350, 3000, 160), ['days' => 5, 'weights' => [70, 30]]);
        self::assertFalse($asMeant['sample_ratio']['mismatch']);
        self::assertSame('test', $asMeant['sample_ratio']['weights']);
    }

    public function testAnAdaptiveTestHasNoSampleRatioCheckAndNoFixedSplitTests(): void
    {
        // Maxx sent B most of the traffic on purpose: no srm verdict.
        $r = SplitTestAnalysis::analyze(self::two(1000, 50, 9000, 540), ['adaptive' => true]);
        self::assertNotSame('srm', $r['verdict']['kind']);
        self::assertArrayNotHasKey('sample_ratio', $r);
        self::assertTrue($r['settings']['adaptive']);
        self::assertContains('adaptive_split', $r['warnings']);
        foreach (['expected_visitors', 'split_share', 'z', 'p_value', 'p_value_holm'] as $key) {
            self::assertArrayNotHasKey($key, $r['versions'][1], $key);
            self::assertArrayNotHasKey($key, $r['versions'][0], $key);
        }
        self::assertArrayHasKey('chance_best', $r['versions'][1]);
        self::assertArrayHasKey('expected_loss', $r['versions'][1]);
        // The same numbers read as a fixed split are a mismatch.
        $fixed = SplitTestAnalysis::analyze(self::two(1000, 50, 9000, 540));
        self::assertSame('srm', $fixed['verdict']['kind']);
        self::assertArrayNotHasKey('adaptive', $fixed['settings']);
        self::assertNotContains('adaptive_split', $fixed['warnings']);
    }

    public function testTheSlowestContenderDecidesTheDaysLeft(): void
    {
        $versions = [
            ['name' => 'A', 'visitors' => 2000, 'conversions' => 100],
            ['name' => 'B', 'visitors' => 2400, 'conversions' => 134],
            ['name' => 'C', 'visitors' => 300, 'conversions' => 3],
        ];
        $fast = SplitTestAnalysis::analyze($versions, ['adaptive' => true, 'visitors_per_day_each' => [200, 240, 5]]);
        $need = $fast['plan']['visitors_needed_per_version'];
        self::assertGreaterThan(2400, $need);
        // C has no chance of being best, so its trickle of traffic decides nothing.
        self::assertLessThan(0.01, $fast['versions'][2]['chance_best']);
        self::assertSame((int) max(ceil(($need - 2000) / 200), ceil(($need - 2400) / 240)), $fast['plan']['more_days']);
        self::assertSame(($need - 2000) + ($need - 2400), $fast['plan']['more_visitors']);
        // The test's traffic is the versions' together.
        self::assertSame(445.0, $fast['plan']['visitors_per_day']);

        $slowControl = SplitTestAnalysis::analyze($versions, ['adaptive' => true, 'visitors_per_day_each' => [20, 240, 5]]);
        self::assertSame((int) ceil(($need - 2000) / 20), $slowControl['plan']['more_days']);

        // A control that has fallen behind still counts: every lift is read against it.
        $behind = SplitTestAnalysis::analyze([
            ['name' => 'A', 'visitors' => 600, 'conversions' => 12],
            ['name' => 'B', 'visitors' => 5000, 'conversions' => 250],
            ['name' => 'C', 'visitors' => 5000, 'conversions' => 255],
        ], ['adaptive' => true, 'visitors_per_day_each' => [2, 300, 300]]);
        self::assertLessThan(0.01, $behind['versions'][0]['chance_best']);
        self::assertGreaterThan(600, $behind['plan']['visitors_needed_per_version']);
        self::assertSame((int) ceil(($behind['plan']['visitors_needed_per_version'] - 600) / 2), $behind['plan']['more_days']);

        $stalled = SplitTestAnalysis::analyze($versions, ['adaptive' => true, 'visitors_per_day_each' => [0, 240, 5]]);
        self::assertNull($stalled['plan']['more_days']);
        self::assertNull(SplitTestAnalysis::analyze($versions, ['adaptive' => true])['plan']['more_days']);
    }

    public function testAnAdaptiveCallWaitsForTheVisitorsAtTheTrafficEachVersionGetsNow(): void
    {
        $versions = [
            ['name' => 'A', 'visitors' => 3000, 'conversions' => 90],
            ['name' => 'B', 'visitors' => 3000, 'conversions' => 120],
        ];
        $even = SplitTestAnalysis::analyze($versions, ['adaptive' => true, 'days' => 14, 'visitors_per_day_each' => [200, 200]]);
        $tilted = SplitTestAnalysis::analyze($versions, ['adaptive' => true, 'days' => 14, 'visitors_per_day_each' => [20, 380]]);
        self::assertSame('running', $even['verdict']['kind']);
        self::assertContains('sample_size', $even['verdict']['held_by']);
        // The same 400 a day, but the control's side now fills at a twentieth of it.
        self::assertGreaterThan($even['plan']['more_visitors_to_call'], $tilted['plan']['more_visitors_to_call']);
        self::assertSame((int) ceil($tilted['plan']['more_visitors_to_call'] / 400), $tilted['plan']['more_days_to_call']);
        // A side that gets no traffic now confirms nothing.
        $starved = SplitTestAnalysis::analyze($versions, ['adaptive' => true, 'days' => 14, 'visitors_per_day_each' => [0, 400]]);
        self::assertNull($starved['plan']['more_visitors_to_call']);
        self::assertNull($starved['plan']['more_days_to_call']);
    }

    public function testAnAdaptiveAnalysisMaskedGainsNoFiguresItDidNotHave(): void
    {
        foreach ([self::two(2000, 100, 2400, 134), self::two(200, 5, 240, 9)] as $versions) {
            $r = SplitTestAnalysis::analyze($versions, ['adaptive' => true, 'days' => 10]);
            $m = SplitTestAnalysis::masked($r);
            self::assertArrayNotHasKey('sample_ratio', $m);
            foreach ($m['versions'] as $v) {
                self::assertSame(array_keys($r['versions'][$v['control'] ? 0 : 1]), array_keys($v));
                self::assertNull($v['visitors']);
                self::assertNull($v['conversions']);
            }
            self::assertNotSame('', $m['verdict']['summary']);
        }
    }

    public function testAdaptiveSettingsThatCannotBeReadAreRefused(): void
    {
        foreach ([
            ['adaptive' => true, 'weights' => [50, 50]],
            ['visitors_per_day_each' => [1.0, 2.0]],
            ['adaptive' => true, 'visitors_per_day_each' => [1.0]],
            ['adaptive' => true, 'visitors_per_day_each' => [1.0, -2.0]],
            ['adaptive' => true, 'visitors_per_day_each' => [1.0, '2']],
            ['adaptive' => true, 'visitors_per_day_each' => [1.0, NAN]],
            ['adaptive' => true, 'visitors_per_day_each' => [1.0, INF]],
        ] as $bad) {
            try {
                SplitTestAnalysis::analyze(self::two(100, 5, 100, 6), $bad);
                self::fail('took ' . var_export($bad, true));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
