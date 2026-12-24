<?php

declare(strict_types=1);

namespace Tests\Stats;

use PHPUnit\Framework\TestCase;
use Prosper202\Stats\SeededRandom;
use Prosper202\Stats\SteadySplit;

/** Whether visitors arrived as the weights say on every day counted. */
final class SteadySplitTest extends TestCase
{
    /**
     * Days of visitors drawn by the weights of each phase.
     *
     * @param list<array{array<array-key, int>, int, int}> $phases weights, days, visitors a day
     * @return array<string, array<array-key, int>>
     */
    private static function days(array $phases, int $seed): array
    {
        $rng = new SeededRandom($seed);
        $out = [];
        foreach ($phases as [$weights, $days, $perDay]) {
            for ($d = 0; $d < $days; $d++) {
                $counts = array_fill_keys(array_keys($weights), 0);
                for ($n = 0; $n < $perDay; $n++) {
                    $at = $rng->uniform() * array_sum($weights);
                    foreach ($weights as $key => $weight) {
                        if (($at -= $weight) < 0) {
                            break;
                        }
                    }
                    $counts[$key]++;
                }
                $out[self::day(count($out))] = $counts;
            }
        }

        return $out;
    }

    private static function day(int $n): string
    {
        return gmdate('Y-m-d', 1767225600 + $n * 86400);
    }

    /** @return iterable<string, array{list<array{array<array-key, int>, int, int}>, array<array-key, int>, int, int}> phases, weights now, the days the first steady one is between */
    public static function changes(): iterable
    {
        $even = [1 => 50, 2 => 50];
        yield 'none' => [[[$even, 20, 200]], $even, 0, 0];
        yield 'two that add up to the weights now' => [[[[1 => 70, 2 => 30], 10, 500], [[1 => 30, 2 => 70], 10, 500], [$even, 5, 500]], $even, 20, 20];
        yield 'a few points, for many days' => [[[[1 => 55, 2 => 45], 30, 300], [[1 => 45, 2 => 55], 30, 300], [$even, 5, 300]], $even, 45, 60];
        yield 'few visitors a day' => [[[[1 => 80, 2 => 20], 30, 4], [[1 => 20, 2 => 80], 30, 4], [$even, 20, 4]], $even, 40, 62];
        yield 'one that took a destination\'s visitors away' => [[[[1 => 50, 2 => 45, 3 => 5], 10, 200], [$even, 5, 200]], $even, 10, 10];
        yield 'the last day' => [[[$even, 10, 400], [[1 => 95, 2 => 5], 1, 400]], $even, -1, -1];
    }

    /**
     * @dataProvider changes
     * @param list<array{array<array-key, int>, int, int}> $phases
     * @param array<array-key, int> $weights
     */
    public function testADayTheWeightsWereOthersIsNotSteady(array $phases, array $weights, int $first, int $last): void
    {
        for ($seed = 1; $seed <= 10; $seed++) {
            $days = self::days($phases, $seed);
            $since = SteadySplit::since($days, $weights);
            if ($first < 0) {
                self::assertNull($since, "seed $seed");
                continue;
            }
            self::assertGreaterThanOrEqual(self::day($first), $since, "seed $seed");
            self::assertLessThanOrEqual(self::day($last), $since, "seed $seed");
            $from = array_filter($days, static fn (string $day): bool => $day >= $since, ARRAY_FILTER_USE_KEY);
            self::assertSame($since, SteadySplit::since($from, $weights), 'counted from that day, every day fits');
        }
    }

    /** A steady split is refused less than once in 1,000 readings; Pearson's chi-square refused uneven weights far more often. */
    public function testASteadySplitIsRarelyRefused(): void
    {
        $rng = new SeededRandom(7);
        $poisson = static function (float $mean) use ($rng): int {
            for ($k = 0, $p = $rng->uniform(), $limit = exp(-$mean); $p > $limit; $k++) {
                $p *= $rng->uniform();
            }

            return $k;
        };
        $refused = 0;
        foreach ([[1 => 50, 2 => 50], [1 => 95, 2 => 5], [1 => 60, 2 => 20, 3 => 10, 4 => 10]] as $weights) {
            for ($run = 0; $run < 1000; $run++) {
                $days = [];
                for ($d = 0; $d < 30; $d++) {
                    $days[self::day($d)] = array_map(static fn (int $w): int => $poisson($w * 0.6), $weights);
                }
                $refused += SteadySplit::since($days, $weights) === self::day(0) ? 0 : 1;
            }
        }
        self::assertLessThanOrEqual(4, $refused, 'of 3000');
    }

    /** The weights send nobody there, so one visitor who went there was split by others. */
    public function testAVisitorOnAVersionNobodyIsSentToIsOfAnotherSplit(): void
    {
        $days = array_fill_keys(array_map(self::day(...), range(0, 9)), [1 => 100, 2 => 100, 3 => 0]);
        self::assertSame(self::day(0), SteadySplit::since($days, [1 => 50, 2 => 50]));
        $days[self::day(4)][3] = 1;
        self::assertSame(self::day(5), SteadySplit::since($days, [1 => 50, 2 => 50]));
        $days[self::day(9)][3] = 1;
        self::assertNull(SteadySplit::since($days, [1 => 50, 2 => 50]));
    }

    public function testTheLastDaysFewVisitorsAreJudgedWithThoseBeforeThem(): void
    {
        $days = [self::day(0) => [1 => 990, 2 => 10], self::day(1) => [1 => 990, 2 => 10], self::day(2) => [1 => 0, 2 => 2]];
        self::assertSame(self::day(0), SteadySplit::since($days, [1 => 99, 2 => 1]));
    }

    public function testNothingToCompareIsNoChange(): void
    {
        self::assertNull(SteadySplit::since([], [1 => 50, 2 => 50]));
        self::assertSame('2026-01-01', SteadySplit::since(['2026-01-01' => [1 => 2]], [1 => 50, 2 => 50]), 'too few to say');
        self::assertSame('2026-01-01', SteadySplit::since(['2026-01-01' => [1 => 900]], [1 => 50]), 'one version takes everyone');
    }
}
