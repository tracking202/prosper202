<?php

declare(strict_types=1);

namespace Tests\Alerts;

use PHPUnit\Framework\TestCase;
use Prosper202\Alerts\ClickIdShare;

/**
 * The missing click id decision run hour by hour over seeded, simulated
 * traffic, as the hourly alert run calls it: a source whose volume swings
 * from 3 clicks an hour at night to 20 in the afternoon and whose clicks
 * carry the id 93% of the time.
 */
final class ClickIdShareSimulationTest extends TestCase
{
    private const SHARE = 0.93;
    private const DAYS = 14;

    /** Clicks an hour: 3 at 04:00 UTC up to 20 at 16:00. */
    private static function volume(int $hourOfDay): float
    {
        return 3 + 17 * (0.5 - 0.5 * cos(2 * M_PI * ($hourOfDay - 4) / 24));
    }

    private static function poisson(float $lambda): int
    {
        $limit = exp(-$lambda);
        $k = 0;
        $p = 1.0;
        do {
            $k++;
            $p *= mt_rand() / mt_getrandmax();
        } while ($p > $limit);

        return $k - 1;
    }

    private static function binomial(int $n, float $p): int
    {
        $x = 0;
        for ($i = 0; $i < $n; $i++) {
            if (mt_rand() / mt_getrandmax() < $p) {
                $x++;
            }
        }

        return $x;
    }

    /**
     * @param callable(int): float $shareAt the share carrying the id in hour t
     * @return array{0: list<int>, 1: list<int>}
     */
    private static function traffic(int $hours, callable $shareAt): array
    {
        $n = [];
        $x = [];
        for ($t = 0; $t < $hours; $t++) {
            $n[$t] = self::poisson(self::volume($t % 24));
            $x[$t] = self::binomial($n[$t], $shareAt($t));
        }

        return [$n, $x];
    }

    /**
     * Runs the decision at the end of each hour from $from to $to, as the
     * alert run does: an alert is sent when its key differs from the last
     * one sent.
     *
     * @param list<int> $n
     * @param list<int> $x
     * @return list<array{hour: int, key: int}> the alerts sent, by the hour run
     */
    private static function hourly(array $n, array $x, int $from, int $to): array
    {
        $open = [];
        $stored = null;
        $sent = [];
        for ($t = $from; $t < $to; $t++) {
            $recent = [];
            for ($ago = 0; $ago < ClickIdShare::RECENT_HOURS; $ago++) {
                $recent[1][$ago] = ['clicks' => $n[$t - $ago], 'google' => $x[$t - $ago]];
            }
            $baseline = [];
            for ($day = 1; $day <= ClickIdShare::BASELINE_DAYS; $day++) {
                $c = 0;
                $w = 0;
                for ($ago = 0; $ago < ClickIdShare::RECENT_HOURS; $ago++) {
                    $i = $t - 24 * $day - $ago;
                    if ($i >= 0) {
                        $c += $n[$i];
                        $w += $x[$i];
                    }
                }
                $baseline[1][$day] = ['clicks' => $c, 'google' => $w];
            }
            $decision = ClickIdShare::decide($recent, $baseline, $open, $stored, $t + 1, ['google']);
            $open = $decision['open'];
            if ($decision['key'] !== null && $decision['key'] !== $stored) {
                $stored = $decision['key'];
                $sent[] = ['hour' => $t + 1, 'key' => $decision['key']];
            }
        }

        return $sent;
    }

    public function testAnOutageIsToldOnceWithinHoursWhateverHourItStarts(): void
    {
        mt_srand(20261204);
        $delays = [];
        foreach ([0, 3, 6, 9, 12, 15, 18, 21] as $startHour) {
            $start = 24 * 10 + $startHour;
            $end = $start + 12;
            [$n, $x] = self::traffic(24 * self::DAYS, static fn (int $t): float
                => $t >= $start && $t < $end ? 0.0 : self::SHARE);
            $sent = self::hourly($n, $x, 24 * 8, 24 * self::DAYS);
            self::assertCount(1, $sent, "an outage from $startHour:00 is told once, not again while it lasts");
            $delay = $sent[0]['hour'] - $start;
            self::assertGreaterThanOrEqual(1, $delay, 'not before the outage');
            // The night's 3 clicks an hour need about five hours to show zero
            // ids beyond chance; the day's 10 or more need one or two.
            self::assertLessThanOrEqual(self::volume($startHour) >= 10 ? 2 : 6, $delay, "from $startHour:00");
            $delays[$startHour] = $delay;
        }
        // The old rule (24 hours before the last 3): never before 2 hours in,
        // and 4 to 10 hours for an outage that starts between midnight and 06:00.
        self::assertSame(1, min($delays), 'an afternoon outage is told after its first hour');
    }

    public function testARecoveryAndASecondOutageTheSameDayAreToldAgain(): void
    {
        mt_srand(4242);
        $first = [24 * 10 + 9, 24 * 10 + 13];
        $second = [24 * 10 + 17, 24 * 10 + 22];
        [$n, $x] = self::traffic(24 * self::DAYS, static fn (int $t): float
            => ($t >= $first[0] && $t < $first[1]) || ($t >= $second[0] && $t < $second[1]) ? 0.0 : self::SHARE);
        $sent = self::hourly($n, $x, 24 * 8, 24 * self::DAYS);
        self::assertCount(2, $sent, 'each outage once, both on the same UTC day');
        self::assertNotSame($sent[0]['key'], $sent[1]['key']);
        self::assertGreaterThanOrEqual($second[0], $sent[1]['hour']);
    }

    public function testAnOutageLastingTwoDaysIsToldOnce(): void
    {
        mt_srand(99);
        $start = 24 * 9 + 14;
        [$n, $x] = self::traffic(24 * self::DAYS, static fn (int $t): float
            => $t >= $start && $t < $start + 48 ? 0.0 : self::SHARE);
        self::assertCount(1, self::hourly($n, $x, 24 * 8, 24 * self::DAYS));
    }

    public function testNormalTrafficRaisesNothing(): void
    {
        mt_srand(1);
        $alerts = 0;
        for ($source = 0; $source < 10; $source++) {
            [$n, $x] = self::traffic(24 * 30, static fn (int $t): float => self::SHARE);
            $alerts += count(self::hourly($n, $x, 24 * 8, 24 * 30));
        }
        self::assertSame(0, $alerts, '10 sources over 22 days, 5,280 hourly runs');
    }

    public function testASourceAtExactlyHalfItsUsualShareIsCalledDroppedInFewerThanAlphaOfRuns(): void
    {
        mt_srand(7);
        $usual = self::SHARE;
        $runs = 10000;
        $dropped = 0;
        for ($r = 0; $r < $runs; $r++) {
            $hours = [];
            for ($h = 0; $h < ClickIdShare::RECENT_HOURS; $h++) {
                $c = self::poisson(self::volume(($r + $h) % 24));
                $hours[] = [$c, self::binomial($c, ClickIdShare::DROP_FACTOR * $usual)];
            }
            if (ClickIdShare::classify($hours, $usual)['state'] === 'dropped') {
                $dropped++;
            }
        }
        self::assertLessThanOrEqual(ClickIdShare::ALPHA * $runs, $dropped, "$dropped of $runs");
    }

    public function testAnIncidentLeftOpenLongerThanTheBaselineDoesNotHideANewDrop(): void
    {
        $day = ['clicks' => 60, 'google' => 57];
        $baseline = [5 => array_fill(1, ClickIdShare::BASELINE_DAYS, $day)];
        $recent = [5 => array_fill(0, ClickIdShare::RECENT_HOURS, ['clicks' => 20, 'google' => 0])];
        $hour = 500000;
        $stale = $hour - 24 * ClickIdShare::BASELINE_DAYS;
        $decision = ClickIdShare::decide($recent, $baseline, ['5:google' => $stale], $stale, $hour, ['google']);
        self::assertSame($hour, $decision['key'], 'a new incident, told');
        self::assertSame(['5:google' => $hour], $decision['open']);
        $recentOpen = $hour - 3;
        $decision = ClickIdShare::decide($recent, $baseline, ['5:google' => $recentOpen], $recentOpen, $hour, ['google']);
        self::assertSame($recentOpen, $decision['key'], 'the incident still open, not told again');
    }

    public function testTheTailsAreExact(): void
    {
        // Binomial(10, 0.5): P(X ≤ 2) = 56/1024, P(X ≥ 8) the same.
        self::assertEqualsWithDelta(56 / 1024, ClickIdShare::binomialCdf(2, 10, 0.5), 1e-12);
        self::assertEqualsWithDelta(56 / 1024, ClickIdShare::binomialSf(8, 10, 0.5), 1e-12);
        self::assertEqualsWithDelta(0.55 ** 20, ClickIdShare::binomialCdf(0, 20, 0.45), 1e-15);
        // Far in the tail of 20,000 clicks, without underflowing to a wrong answer.
        $p = ClickIdShare::binomialCdf(8000, 20000, 0.45);
        self::assertGreaterThan(0.0, $p);
        self::assertLessThan(1e-40, $p);
        self::assertSame(1.0, ClickIdShare::binomialCdf(20, 20, 0.3));
        self::assertSame(1.0, ClickIdShare::binomialSf(0, 20, 0.3));
    }

    public function testTheUsualShareIgnoresAnOutageOnFewerThanHalfTheDays(): void
    {
        $day = [100, 95];
        $out = [100, 0];
        self::assertSame(0.95, ClickIdShare::baseline([$day, $out, $day, $out, $day, $out, $day]));
        self::assertSame(0.95, ClickIdShare::baseline([$out, $day]), 'two days: the upper one');
        self::assertNull(ClickIdShare::baseline([$day]), 'one day is too few');
        self::assertNull(ClickIdShare::baseline([[9, 9], [9, 9], [9, 9], [9, 9], [9, 9], [9, 9], [9, 9]]), 'thin days');
    }
}
