<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Fatigue\FatigueModel;

/**
 * Days no trend describes, and inputs with nothing to read, answer "not
 * judged" with a reason, never a figure no ad could have (a rate of 2e54 a
 * week, a target of 0).
 */
final class FatigueModelEdgeTest extends TestCase
{
    /**
     * @param list<int> $events
     * @return array{name: string, days: list<array<string, int|float>>}
     */
    private static function ad(string $name, array $events, float $spend = 10.0): array
    {
        $days = [];
        foreach ($events as $t => $n) {
            $days[] = ['d' => 100 + $t, 'impr' => 1000, 'clicks' => $n, 'spend' => $spend, 'conv' => $n];
        }

        return ['name' => $name, 'days' => $days];
    }

    /**
     * @param list<array{name: string, days: list<array<string, int|float>>}> $ads
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    private static function analyze(array $ads, array $opts = []): array
    {
        $last = 100;
        foreach ($ads as $ad) {
            $last = max($last, $ad['days'][count($ad['days']) - 1]['d']);
        }

        return FatigueModel::analyze(
            ['ads' => $ads, 'has_spend' => true, 'has_conv' => true, 'first' => 100, 'last' => $last],
            $opts + ['events' => 'sales']
        );
    }

    public function testAFitThatNeverSettlesIsNoFit(): void
    {
        $rows = [];
        foreach ([0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 200] as $t => $n) {
            $rows[] = ['t' => $t, 'impr' => 1000, 'clicks' => $n];
        }
        self::assertNull(FatigueModel::fitDecay($rows), 'all events on the last day have no finite slope');
    }

    public function testOneDayHoldingMostSalesIsNotReadAsATrend(): void
    {
        foreach ([
            'only that day' => [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 200],
            'last' => [2, 2, 2, 2, 2, 2, 2, 2, 2, 2, 2, 2, 2, 300],
            'first' => [300, 2, 2, 2, 2, 2, 2, 2, 2, 2, 2, 2, 2, 2],
            'middle' => [2, 2, 2, 2, 2, 2, 300, 2, 2, 2, 2, 2, 2, 2],
        ] as $case => $events) {
            $a = self::analyze([self::ad('A', $events)])['ads'][0];
            self::assertSame('thin', $a['status'], $case);
            self::assertStringStartsWith('One day holds', (string) $a['why'], $case);
            self::assertArrayNotHasKey('week', $a, $case);
            self::assertNull($a['crossIn'], $case);
        }
    }

    public function testARateSteppingUpIsNotReadAsATrend(): void
    {
        $a = self::analyze([self::ad('A', [0, 0, 0, 1, 0, 1, 1, 0, 1, 1, 0, 1, 236, 239])])['ads'][0];
        self::assertSame('thin', $a['status']);
        self::assertStringStartsWith('Its rate climbs more than tenfold', (string) $a['why']);
        self::assertArrayNotHasKey('week', $a);
    }

    public function testNoJudgedAdHasAnAbsurdWeeklyChange(): void
    {
        // Seeded, so the same days every run.
        $rng = new FatigueRandom(20261202);
        for ($i = 0; $i < 3000; $i++) {
            $n = 5 + (int) floor(10 * $rng->next());
            $base = (int) floor(7 * $rng->next());
            $events = [];
            for ($k = 0; $k < $n; $k++) {
                $events[] = (int) floor(($base + 1) * $rng->next());
            }
            for ($j = 0; $j < 3; $j++) {
                $events[(int) floor($n * $rng->next())] += 5 + (int) floor(296 * $rng->next());
            }
            $a = self::analyze([self::ad('A', $events)])['ads'][0];
            if (isset($a['week'])) {
                self::assertLessThanOrEqual(9.0, $a['week'], json_encode($events));
                self::assertTrue(is_finite($a['ctrNow']), json_encode($events));
            }
        }
    }

    public function testNoCostIsNoTargetNotAZeroOne(): void
    {
        $steady = [20, 22, 19, 21, 20, 18, 22, 21, 20, 19, 21, 20, 22, 20];
        $m = self::analyze([self::ad('A', $steady, 0.0), self::ad('B', $steady, 0.0)]);
        self::assertNull($m['avgCpa']);
        self::assertNull($m['target']);
        self::assertFalse($m['targetAuto']);
    }

    public function testACrossingTheUnsettledDaysPassedIsAlready(): void
    {
        // Falling 8% a day: settled two days before the end, a crossing two
        // days past the last settled day is already behind the ad's last day.
        $events = [];
        for ($t = 0; $t < 14; $t++) {
            $events[] = (int) round(60 * exp(-0.08 * $t));
        }
        $ad = self::ad('A', $events);
        $plain = self::analyze([$ad], ['target' => 1.0])['ads'][0];
        self::assertIsInt($plain['crossIn']);
        self::assertGreaterThan(2, $plain['crossIn']);
        // A target the settled fit crosses within the two unsettled days.
        $settled = self::analyze([$ad], ['settled' => 111])['ads'][0];
        $target = $settled['cpaNow'] * exp(-$settled['fit']['b'] * 1.5);
        $read = self::analyze([$ad], ['settled' => 111, 'target' => $target])['ads'][0];
        self::assertSame(0, $read['crossIn'], 'crossed a day and a half after the last settled day');
        self::assertSame('worn', $read['status']);
    }

    public function testTheTrendIsTheRecentOne(): void
    {
        // Fell for two weeks, then held for two: weighted, it falls less.
        $rows = [];
        for ($t = 0; $t < 28; $t++) {
            $rows[] = ['t' => $t, 'impr' => 1000, 'clicks' => (int) round(100 * exp(-0.05 * min($t, 14)))];
        }
        $even = FatigueModel::fitDecay($rows);
        $recent = FatigueModel::fitDecay($rows, FatigueModel::HALF_LIFE);
        self::assertNotNull($even);
        self::assertNotNull($recent);
        self::assertLessThan(-0.02, $even['b']);
        self::assertGreaterThan($even['b'] * 0.8, $recent['b'], 'the held weeks count most');
        self::assertLessThan(28.0, $recent['df'], 'weighted days count as fewer');
    }

    public function testRunsOfGoodAndBadDaysWidenTheRange(): void
    {
        $noisy = [];
        $quiet = [];
        foreach ([90, 130, 70, 120, 85, 140, 60, 110, 95, 125, 75, 115, 80, 135] as $t => $n) {
            $noisy[] = ['t' => $t, 'impr' => 1000, 'clicks' => $n];
            $quiet[] = ['t' => $t, 'impr' => 1000, 'clicks' => 100];
        }
        $plain = FatigueModel::fitDecay($noisy, FatigueModel::HALF_LIFE);
        $drifting = FatigueModel::fitDecay($noisy, FatigueModel::HALF_LIFE, 0.5);
        self::assertNotNull($plain);
        self::assertNotNull($drifting);
        self::assertSame($plain['b'], $drifting['b'], 'the slope is the same');
        self::assertGreaterThan($plain['se'] * 1.3, $drifting['se']);
        // Days that scatter no more than chance carry nothing over to widen.
        self::assertSame(
            FatigueModel::fitDecay($quiet, FatigueModel::HALF_LIFE)['se'],
            FatigueModel::fitDecay($quiet, FatigueModel::HALF_LIFE, 0.5)['se']
        );
    }

    /**
     * @return list<int>
     */
    private static function falling(float $perDay, int $start = 200): array
    {
        $events = [];
        for ($t = 0; $t < 21; $t++) {
            $events[] = (int) round($start * exp(-$perDay * $t));
        }

        return $events;
    }

    public function testAFallTheWholeAccountSharesIsWithTheAccount(): void
    {
        $m = self::analyze([
            self::ad('A', self::falling(0.03)), self::ad('B', self::falling(0.03, 180)),
            self::ad('C', self::falling(0.03, 220)), self::ad('D', self::falling(0.03, 160)),
        ]);
        foreach ($m['ads'] as $ad) {
            self::assertContains($ad['status'], ['worn', 'wearing'], $ad['name']);
            self::assertTrue($ad['withAccount'], $ad['name'] . ' falls with the rest');
        }
    }

    public function testAnAdFallingFasterThanTheRestIsItsOwnWear(): void
    {
        $m = self::analyze([
            self::ad('Fast', self::falling(0.08)), self::ad('B', self::falling(0.03, 180)),
            self::ad('C', self::falling(0.03, 220)), self::ad('D', self::falling(0.03, 160)),
        ]);
        $fast = array_values(array_filter($m['ads'], static fn (array $a): bool => $a['name'] === 'Fast'))[0];
        self::assertSame('worn', $fast['status']);
        self::assertGreaterThanOrEqual(0.9, $fast['pFaster']);
        self::assertFalse($fast['withAccount'], 'surely faster than the rest');
    }

    public function testOneBigFallingAdIsNotTheWholeAccount(): void
    {
        // A small noisy ad, tired at 2% a day, beside one big ad falling 6% a
        // day and two holding: the account reads as falling beside it, but
        // only one of the others falls.
        $tired = [];
        foreach ([3, -4, 2, -1, 5, -3, 0, 4, -2, -5, 3, 1, -3, 2, 4, -4, 1, -2, 3, 0, -1] as $t => $z) {
            $tired[] = (int) round(40 * exp(-0.02 * $t)) + $z;
        }
        $m = self::analyze([
            self::ad('Tired', $tired), self::ad('Big', self::falling(0.06, 400)),
            self::ad('B', self::falling(0.0, 150)), self::ad('C', self::falling(-0.005, 150)),
        ]);
        $ad = array_values(array_filter($m['ads'], static fn (array $a): bool => $a['name'] === 'Tired'))[0];
        self::assertSame('worn', $ad['status']);
        self::assertLessThanOrEqual(-0.05, $ad['acctWeek']);
        self::assertLessThan(0.9, $ad['pFaster']);
        self::assertFalse($ad['withAccount'], 'most of the others hold');
    }
}
