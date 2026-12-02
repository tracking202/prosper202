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
}
