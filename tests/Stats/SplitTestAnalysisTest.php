<?php

declare(strict_types=1);

namespace Tests\Stats;

use PHPUnit\Framework\TestCase;
use Prosper202\Stats\SplitTestAnalysis;

/**
 * What a split test's answer says, and how often it is right: the
 * simulations are seeded, so each run reads the same tests.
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

    /** A binomial count, normal above 30 expected each way. */
    private static function binomial(int $n, float $p): int
    {
        if ($n * $p > 30 && $n * (1 - $p) > 30) {
            $u1 = max(mt_rand() / mt_getrandmax(), 1e-12);
            $u2 = mt_rand() / mt_getrandmax();
            $z = sqrt(-2 * log($u1)) * cos(2 * M_PI * $u2);

            return max(0, min($n, (int) round($n * $p + $z * sqrt($n * $p * (1 - $p)))));
        }
        $c = 0;
        for ($i = 0; $i < $n; $i++) {
            $c += mt_rand() / mt_getrandmax() < $p ? 1 : 0;
        }

        return $c;
    }

    private static function normal(): float
    {
        $u1 = max(mt_rand() / mt_getrandmax(), 1e-12);

        return sqrt(-2 * log($u1)) * cos(2 * M_PI * mt_rand() / mt_getrandmax());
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

    /**
     * The stated chance that a challenger beats the control, against how
     * often it does, over tests whose real differences are the size the
     * prior expects (a log lift of standard deviation 10%): a flat prior
     * on each rate read such tests as surer than they were.
     */
    public function testTheChanceOfBeatingTheControlIsRightAsOftenAsItSays(): void
    {
        mt_srand(20261204);
        $stated = 0.0;
        $right = 0;
        $count = 0;
        for ($s = 0; $s < 1500; $s++) {
            $logLift = 0.1 * self::normal();
            $n = mt_rand(3000, 30000);
            $r = SplitTestAnalysis::analyze(
                self::two($n, self::binomial($n, 0.03), $n, self::binomial($n, 0.03 * exp($logLift))),
                ['draws' => 1000]
            );
            $chance = $r['versions'][1]['chance_beats_control'];
            $sure = max($chance, 1 - $chance);
            if ($sure >= 0.9) {
                $stated += $sure;
                $right += ($chance >= 0.5) === ($logLift > 0) ? 1 : 0;
                $count++;
            }
        }
        self::assertGreaterThan(300, $count);
        $what = 'stated ' . round($stated / $count, 3) . ', right ' . round($right / $count, 3);
        self::assertEqualsWithDelta($stated / $count, $right / $count, 0.02, $what);
    }

    /**
     * Two versions that convert the same, read every day for 30 days as the
     * Setup page reads them: the fixed-sample p-value is below 0.05 at some
     * look in a large share of such tests; the call, rarely.
     */
    public function testLookingEveryDayRarelyCallsADifferenceThatIsNotThere(): void
    {
        mt_srand(20261201);
        $runs = 60;
        $called = 0;
        $fixedSample = 0;
        for ($r = 0; $r < $runs; $r++) {
            $n = [0, 0];
            $c = [0, 0];
            $once = false;
            $onceFixed = false;
            for ($day = 1; $day <= 30; $day++) {
                for ($j = 0; $j < 2; $j++) {
                    $n[$j] += 100;
                    $c[$j] += self::binomial(100, 0.03);
                }
                $a = SplitTestAnalysis::analyze(self::two($n[0], $c[0], $n[1], $c[1]), ['days' => $day, 'draws' => 1000]);
                $once = $once || in_array($a['verdict']['kind'], ['winner', 'control', 'beats_control'], true);
                $onceFixed = $onceFixed || ($a['versions'][1]['p_value'] !== null && $a['versions'][1]['p_value'] < 0.05);
                if ($a['verdict']['held'] !== null || $a['verdict']['kind'] === 'running') {
                    self::assertDoesNotMatchRegularExpression('/\d% chance/', $a['verdict']['summary']);
                }
            }
            $called += $once ? 1 : 0;
            $fixedSample += $onceFixed ? 1 : 0;
        }
        self::assertGreaterThan(0.15 * $runs, $fixedSample);
        self::assertLessThanOrEqual(0.05 * $runs, $called);
    }

    /**
     * The same, with the control sent 90% of the traffic and read for 90
     * days with three versions as well.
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
                $n[0] += 900;
                $n[1] += 100;
                $c[0] += self::binomial(900, 0.03);
                $c[1] += self::binomial(100, 0.03);
                $options = ['days' => $day, 'draws' => 1000, 'weights' => [90, 10]];
                $verdict = SplitTestAnalysis::analyze(self::two($n[0], $c[0], $n[1], $c[1]), $options)['verdict'];
                if (in_array($verdict['kind'], ['winner', 'control', 'beats_control'], true)) {
                    $called++;
                    break;
                }
            }
        }
        self::assertLessThanOrEqual(0.05 * $runs, $called);
    }

    /**
     * A test run to the visitors visitorsPerVersion() asks for finds a
     * difference of the size it was planned for about as often as the plan
     * says (80%): the plan is sized with the call's own rule. A test sized
     * for a fixed-sample z-test (about half the visitors) found it about
     * a third of the time.
     */
    public function testATestRunToItsPlanFindsTheDifferenceItWasPlannedFor(): void
    {
        $n = SplitTestAnalysis::visitorsPerVersion(0.03, 0.1);
        self::assertNotNull($n);
        mt_srand(20261203);
        $runs = 200;
        $called = 0;
        for ($r = 0; $r < $runs; $r++) {
            $versions = self::two($n, self::binomial($n, 0.03), $n, self::binomial($n, 0.033));
            $a = SplitTestAnalysis::analyze($versions, ['days' => 30, 'draws' => 1000]);
            $called += $a['verdict']['kind'] === 'winner' && $a['verdict']['best'] === 'B' ? 1 : 0;
        }
        self::assertGreaterThan(0.72 * $runs, $called);
        self::assertLessThan(0.9 * $runs, $called);
    }

    /**
     * B ahead by 4% on 60,000 visitors each: a 10%-wide "no difference"
     * band once called this flat with an 87% chance that B converts better.
     */
    public function testAVersionLikelyAheadIsNotCalledFlat(): void
    {
        $r = SplitTestAnalysis::analyze(self::two(60000, 1800, 60000, 1872), ['days' => 30]);
        self::assertSame('running', $r['verdict']['kind']);
        self::assertGreaterThan(0.85, $r['versions'][1]['chance_beats_control']);
        self::assertStringStartsWith('Too early to call: B is ahead so far, but not by enough to rule out chance.', $r['verdict']['summary']);

        // Inside the 5% band, and still most likely ahead: no flat call says it is not.
        $leaning = SplitTestAnalysis::analyze(self::two(666667, 20000, 666667, 20300), ['days' => 30]);
        self::assertLessThan(0.05, $leaning['versions'][1]['sequential_lift_high']);
        self::assertGreaterThan(-0.05, $leaning['versions'][1]['sequential_lift_low']);
        self::assertGreaterThan(0.9, $leaning['versions'][1]['chance_beats_control']);
        self::assertSame('running', $leaning['verdict']['kind']);

        $alike = SplitTestAnalysis::analyze(self::two(400000, 12000, 400000, 12000), ['days' => 60]);
        self::assertSame('flat', $alike['verdict']['kind']);
        self::assertSame(
            'No version is more than 5% apart from A (95% sure, however often the test is read):'
                . ' pick whichever is easier to keep.',
            $alike['verdict']['summary']
        );
        // Flat is a call too, and waits for the week.
        $early = SplitTestAnalysis::analyze(self::two(400000, 12000, 400000, 12000), ['days' => 3]);
        self::assertSame(['kind' => 'running', 'best' => 'B', 'held' => 'flat', 'held_by' => ['short_run']], array_diff_key($early['verdict'], ['summary' => 1]));
        self::assertSame('Too early to call: the versions look alike so far. It calls a result once the test has run a week.', $early['verdict']['summary']);
    }

    /**
     * The wait the summary names is for the smallest difference worth
     * finding, never for the difference the numbers show now, which is
     * larger than the real one when it is luck.
     */
    public function testTheWaitIsForTheSmallestDifferenceWorthFinding(): void
    {
        $noDays = SplitTestAnalysis::analyze(self::two(2000, 100, 2000, 112));
        self::assertSame('Too early to call: B is ahead so far, but not by enough to rule out chance. About 30.6 times the visitors so far'
            . ' would find a 10% difference, if there is one.', $noDays['verdict']['summary']);
        $withDays = SplitTestAnalysis::analyze(self::two(2000, 100, 2000, 112), ['days' => 10]);
        self::assertSame('Too early to call: B is ahead so far, but not by enough to rule out chance. About 296 more days at the current traffic'
            . ' would find a 10% difference, if there is one.', $withDays['verdict']['summary']);
        self::assertSame(0.1, $withDays['plan']['mde']);
        self::assertSame(
            SplitTestAnalysis::visitorsPerVersion(101 / 2002, 0.1),
            $withDays['plan']['visitors_needed_per_version']
        );
        self::assertEqualsWithDelta(2 * $withDays['plan']['visitors_needed_per_version'] - 4000, $withDays['plan']['more_visitors'], 2);
        $wider = SplitTestAnalysis::analyze(self::two(2000, 100, 2000, 112), ['days' => 10, 'mde' => 0.2]);
        self::assertLessThan($withDays['plan']['more_days'], $wider['plan']['more_days']);

        $tie = SplitTestAnalysis::analyze(self::two(200, 3, 200, 3), ['days' => 10]);
        self::assertStringStartsWith('Too early to call: no version converts better than the others yet. About ', $tie['verdict']['summary']);
        // A test with the visitors it was sized for and no call says so rather than asking for more.
        $met = SplitTestAnalysis::analyze(self::two(200000, 6000, 200000, 6010), ['days' => 30]);
        self::assertSame(0, $met['plan']['more_visitors']);
        self::assertStringStartsWith('No call: the test has the visitors to find a 10% difference and has found none', $met['verdict']['summary']);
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
        self::assertStringStartsWith('B wins: it converts better than A by at least ', $r['verdict']['summary']);
    }

    /**
     * A held call says who is ahead and what it waits for, and gives no
     * chance: read every day, a leader's chance reached 95% at some look in
     * most tests of two versions that convert the same.
     */
    /** Every call of a test whose split has no time recorded says it is not certain, and every figure stays. */
    public function testACallOfATestWithNoSplitTimeSaysItIsNotCertain(): void
    {
        $said = SplitTestAnalysis::SPLIT_TIME_UNKNOWN;
        $three = [...self::two(20000, 600, 20000, 900), ['name' => 'C', 'visitors' => 20000, 'conversions' => 905]];
        $cases = [
            'winner' => [self::two(20000, 600, 20000, 900), 'Not certain: %2$s If they do not, %1$s'],
            'control' => [self::two(20000, 900, 20000, 600), 'Not certain: %2$s If they do not, %1$s'],
            'beats_control' => [$three, 'Not certain: %2$s If they do not, %1$s'],
            'flat' => [self::two(900000, 90000, 900000, 90010), 'Not certain: %2$s If they do not, n%3$s'],
            'running' => [self::two(2000, 60, 2000, 66), '%1$s %2$s'],
            'srm' => [self::two(20000, 600, 10000, 300), '%1$s %2$s'],
            'early' => [self::two(200, 2, 210, 3), '%1$s %2$s'],
        ];
        foreach ($cases as $kind => [$versions, $words]) {
            $options = ['days' => 20, 'weights' => array_fill(0, count($versions), 1)];
            $known = SplitTestAnalysis::analyze($versions, $options);
            $unknown = SplitTestAnalysis::analyze($versions, $options + ['split_time_unknown' => true]);
            self::assertSame($kind === 'early' ? 'running' : $kind, $known['verdict']['kind']);
            foreach ([[$known, $unknown], [SplitTestAnalysis::masked($known), SplitTestAnalysis::masked($unknown)]] as [$was, $is]) {
                self::assertSame(sprintf($words, $was['verdict']['summary'], $said, substr($was['verdict']['summary'], 1)), $is['verdict']['summary']);
                self::assertSame([...$was['warnings'], 'split_time_unknown'], $is['warnings']);
                unset($was['verdict']['summary'], $is['verdict']['summary'], $was['warnings'], $is['warnings']);
                self::assertSame($was, $is, $kind);
            }
        }
    }

    public function testAHeldCallGivesNoChance(): void
    {
        $short = SplitTestAnalysis::analyze(self::two(50000, 500, 50000, 1500), ['days' => 3]);
        self::assertSame(['kind' => 'running', 'best' => 'B', 'held' => 'winner', 'held_by' => ['short_run']], array_diff_key($short['verdict'], ['summary' => 1]));
        self::assertSame('Too early to call: B is ahead so far. It calls a result once the test has run a week.', $short['verdict']['summary']);
        $few = SplitTestAnalysis::analyze(self::two(3000, 5, 3000, 40), ['days' => 10]);
        self::assertSame(['kind' => 'running', 'best' => 'B', 'held' => 'winner', 'held_by' => ['few_conversions']], array_diff_key($few['verdict'], ['summary' => 1]));
        self::assertSame('Too early to call: B is ahead so far. It calls a result once the versions have 60 conversions between them.', $few['verdict']['summary']);
        $both = SplitTestAnalysis::analyze(self::two(3000, 5, 3000, 40), ['days' => 2]);
        self::assertSame(['short_run', 'few_conversions'], $both['verdict']['held_by']);
        self::assertSame('Too early to call: B is ahead so far. It calls a result once the versions have 60 conversions between them'
            . ' and the test has run a week.', $both['verdict']['summary']);
    }

    /**
     * An eightfold lift on 45 conversions is a call the numbers support
     * (held only for the conversions): the prior allows a few changes that
     * move a rate a lot, not only the usual few percent.
     */
    public function testALargeDifferenceIsCalledOnFewConversions(): void
    {
        $r = SplitTestAnalysis::analyze(self::two(3000, 5, 3000, 40), ['days' => 10]);
        self::assertSame('winner', $r['verdict']['held']);
        self::assertLessThan(0.05, $r['versions'][1]['sequential_p_value']);
        self::assertGreaterThan(0.99, $r['versions'][1]['chance_beats_control']);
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

    /** A version every visitor of which converted has a spread, not none. */
    public function testAVersionEveryVisitorOfWhichConvertedIsRead(): void
    {
        foreach ([[2, 2, 3, 1], [1, 1, 1, 0], [5, 5, 5, 5]] as $counts) {
            $r = SplitTestAnalysis::analyze(self::two(...$counts), ['days' => 10, 'draws' => 1000]);
            self::assertArrayNotHasKey('problems', $r, json_encode($counts));
            foreach (array_slice($r['versions'], 1) as $v) {
                self::assertTrue(is_finite($v['lift_low']) && is_finite($v['lift_high']), json_encode($counts));
                self::assertLessThan($v['lift_high'], $v['lift_low'], json_encode($counts));
            }
            self::assertContains($r['verdict']['kind'], SplitTestAnalysis::VERDICTS, json_encode($counts));
        }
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

    public function testRevenuePerVisitorIsComparedWhenEveryVersionHasItsSums(): void
    {
        $versions = self::two(5000, 250, 5000, 300);
        // A: 250 sales of 10.00; B: 300 of 15.00.
        $versions[0] += ['revenue' => 2500.0, 'revenue_squares' => 25000.0];
        $versions[1] += ['revenue' => 4500.0, 'revenue_squares' => 67500.0];
        $r = SplitTestAnalysis::analyze($versions, ['days' => 10])['revenue_per_visitor'];
        self::assertSame('B', $r['best']);
        self::assertFalse($r['held']);
        self::assertEqualsWithDelta(0.5, $r['versions'][0]['revenue_per_visitor'], 1e-12);
        self::assertEqualsWithDelta(0.9, $r['versions'][1]['revenue_per_visitor'], 1e-12);
        self::assertGreaterThan(0.99, $r['versions'][1]['chance_beats_control']);

        unset($versions[1]['revenue_squares']);
        self::assertArrayNotHasKey('revenue_per_visitor', SplitTestAnalysis::analyze($versions, ['days' => 10]));
    }

    /**
     * A version with no revenue, or a single sale, says nothing of how its
     * revenue varies: its own spread is 0 (or one number) and read as
     * certainty, 0 against 1 sale was "84% B earns more". It takes the
     * versions' pooled spread, and the chances wait as the rates' do.
     */
    public function testRevenueOfOneSaleOrNoneIsNoCertainty(): void
    {
        $versions = self::two(1000, 0, 1000, 1);
        $versions[0] += ['revenue' => 0.0, 'revenue_squares' => 0.0];
        $versions[1] += ['revenue' => 100.0, 'revenue_squares' => 10000.0];
        $r = SplitTestAnalysis::analyze($versions, ['days' => 10])['revenue_per_visitor'];
        self::assertTrue($r['held']);
        self::assertNull($r['best']);
        self::assertSame([null, null], array_column($r['versions'], 'chance_best'));
        self::assertNull($r['versions'][1]['chance_beats_control']);
        self::assertSame($r['versions'][0]['standard_error'], $r['versions'][1]['standard_error']);
        self::assertGreaterThan(0, $r['versions'][0]['standard_error']);

        // Sales that earned nothing are no spread of 0 either.
        $zero = self::two(4000, 100, 4000, 100);
        $zero[0] += ['revenue' => 0.0, 'revenue_squares' => 0.0];
        $zero[1] += ['revenue' => 1000.0, 'revenue_squares' => 10000.0];
        $z = SplitTestAnalysis::analyze($zero, ['days' => 10])['revenue_per_visitor'];
        self::assertGreaterThan(0, $z['versions'][0]['standard_error']);
        self::assertNotNull($z['best']);

        // One version short of two sales holds the comparison, however many the others have.
        $one = self::two(5000, 1, 5000, 100);
        $one[0] += ['revenue' => 40.0, 'revenue_squares' => 1600.0];
        $one[1] += ['revenue' => 4000.0, 'revenue_squares' => 160000.0];
        $o = SplitTestAnalysis::analyze($one, ['days' => 10])['revenue_per_visitor'];
        self::assertTrue($o['held']);
        self::assertNull($o['best']);
    }

    public function testAnUnevenSplitIsCalledBeforeAnyWinner(): void
    {
        $r = SplitTestAnalysis::analyze(self::two(7000, 350, 3000, 160), ['days' => 5]);
        self::assertSame('srm', $r['verdict']['kind']);
        self::assertSame('equal', $r['sample_ratio']['weights']);
        // Counts that may straddle a change of the weights say how to read past it.
        self::assertStringEndsWith(' If the weights changed during these dates, read only the days since the change.', $r['verdict']['summary']);
        $known = SplitTestAnalysis::analyze(self::two(7000, 350, 3000, 160), ['days' => 5, 'weights_known' => true]);
        self::assertStringEndsWith('find what sends visitors unevenly before reading them.', $known['verdict']['summary']);
        $asMeant = SplitTestAnalysis::analyze(self::two(7000, 350, 3000, 160), ['days' => 5, 'weights' => [70, 30]]);
        self::assertFalse($asMeant['sample_ratio']['mismatch']);
        self::assertSame('test', $asMeant['sample_ratio']['weights']);
    }

    public function testTheSequentialBoundaryIsWiderThanAFixedSampleOne(): void
    {
        foreach ([1e-4, 1e-3, 0.02] as $variance) {
            $z = SplitTestAnalysis::boundaryZ($variance, 0.05);
            self::assertGreaterThan(1.96, $z);
        }
        // The boundary grows as the estimate sharpens, as a mixture test's does.
        self::assertGreaterThan(SplitTestAnalysis::boundaryZ(1e-2, 0.05), SplitTestAnalysis::boundaryZ(1e-5, 0.05));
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
        foreach ([0, 500] as $nonContenderRate) {
            $other = SplitTestAnalysis::analyze($versions, [
                'adaptive' => true, 'visitors_per_day_each' => [200, 240, $nonContenderRate],
            ]);
            self::assertSame($fast['plan']['more_days'], $other['plan']['more_days']);
        }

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
        $withoutCurrentRates = SplitTestAnalysis::analyze($versions, ['adaptive' => true, 'days' => 10]);
        self::assertNull($withoutCurrentRates['plan']['more_days']);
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
