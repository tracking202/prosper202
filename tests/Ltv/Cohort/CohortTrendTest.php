<?php

declare(strict_types=1);

namespace Tests\Ltv\Cohort;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\Cohort\CohortCurves;

/**
 * "Newer cohorts stay longer" or "leave sooner" is a claim a marketer acts
 * on, so between cohorts that do not differ it has to be rare. The verdict
 * read |t| >= 2 as significant on as few as two degrees of freedom and tried
 * other months after a flat answer, which called identical cohorts different
 * about one time in four. It now makes one comparison, chosen before its
 * result is seen, and tests it against Student's t on cohorts - 2 degrees of
 * freedom with a standard error never below binomial chance
 * (CohortCurves::trend()).
 *
 * The simulations are seeded, so they give the same counts every run.
 */
final class CohortTrendTest extends TestCase
{
    /**
     * Monthly cohorts of $minSize to $maxSize customers, each observed one
     * month less than the one before; 40% leave at 50% a month, the rest at
     * $loyal(cohort index) a month, the same for every cohort unless
     * $loyal says otherwise. $noise moves each cohort's chances together by
     * a random factor, as a season would: cohorts that differ by chance
     * beyond who joined, and not in any direction.
     *
     * @param callable(int): float $loyal
     * @return list<array{key: int, counts: list<int>}>
     */
    private static function cohorts(int $count, int $minSize, int $maxSize, callable $loyal, float $noise = 0.0): array
    {
        $u = static fn (): float => (mt_rand() + 0.5) / (mt_getrandmax() + 1);
        $cohorts = [];
        for ($i = 0; $i < $count; $i++) {
            $n = mt_rand($minSize, $maxSize);
            $months = $count - 1 - $i;
            $counts = array_fill(0, $months + 1, 0);
            $factor = exp($noise * sqrt(-2 * log($u())) * cos(2 * M_PI * $u()));
            $fickle = 0;
            for ($c = 0; $c < $n; $c++) {
                $fickle += $u() < 0.4 ? 1 : 0;
            }
            foreach ([[$fickle, 0.5], [$n - $fickle, $loyal($i)]] as [$alive, $leave]) {
                $leave = min(0.95, $leave * $factor);
                for ($t = 0; $t <= $months; $t++) {
                    $counts[$t] += $alive;
                    $next = 0;
                    for ($c = 0; $c < $alive; $c++) {
                        $next += $u() >= $leave ? 1 : 0;
                    }
                    $alive = $next;
                }
            }
            $cohorts[] = ['key' => 24300 + $i, 'counts' => $counts];
        }

        return $cohorts;
    }

    /**
     * How often the verdict says better or worse over $runs simulated accounts.
     *
     * @param callable(int): float $loyal
     */
    private static function calledRate(
        int $seed,
        int $runs,
        int $count,
        int $minSize,
        int $maxSize,
        callable $loyal,
        float $noise = 0.0
    ): float {
        mt_srand($seed, MT_RAND_MT19937);
        $called = 0;
        $read = 0;
        for ($r = 0; $r < $runs; $r++) {
            $verdict = CohortCurves::comparison(self::cohorts($count, $minSize, $maxSize, $loyal, $noise), 30)['verdict'];
            if ($verdict !== null) {
                $read++;
                $called += $verdict['dir'] === 'flat' ? 0 : 1;
            }
        }
        self::assertGreaterThan(0.9 * $runs, $read, 'the simulated accounts were compared');

        return $called / $read;
    }

    /** @return iterable<string, array{int, int, int, int, float}> */
    public static function identicalCohorts(): iterable
    {
        // Seed, cohorts, smallest and largest cohort, spread beyond chance.
        yield 'a year of cohorts' => [1, 12, 30, 400, 0.0];
        // Five cohorts: month 1 on three degrees of freedom, where |t| >= 2
        // was most often wrong.
        yield 'five small cohorts' => [2, 5, 30, 60, 0.0];
        yield 'large cohorts' => [3, 8, 300, 3000, 0.0];
        yield 'cohorts that differ by season' => [4, 12, 30, 400, 0.3];
        yield 'few cohorts that differ by season' => [5, 6, 100, 1000, 0.5];
    }

    /**
     * @dataProvider identicalCohorts
     */
    public function testIdenticalCohortsAreRarelyCalledDifferent(
        int $seed,
        int $count,
        int $minSize,
        int $maxSize,
        float $noise
    ): void {
        $rate = self::calledRate($seed, 300, $count, $minSize, $maxSize, static fn (int $i): float => 0.08, $noise);
        self::assertLessThanOrEqual(CohortCurves::VERDICT_ALPHA, $rate);
    }

    public function testARealChangeIsFound(): void
    {
        // The loyal customers' monthly leaving falls from 8% to none over the
        // year: month-3 retention from 54% to 65%, found more often than not
        // (the price of never calling identical cohorts different more than
        // one time in twenty, with as few as five cohorts).
        $rate = self::calledRate(6, 200, 12, 30, 400, static fn (int $i): float => max(0.0, 0.08 - 0.008 * $i));
        self::assertGreaterThan(0.5, $rate);
    }

    public function testTheTestIsStudentsTOnCohortsLessTwo(): void
    {
        // Known two-sided tail areas.
        self::assertEqualsWithDelta(0.05, CohortCurves::tTwoSided(12.706, 1), 1e-4);
        self::assertEqualsWithDelta(0.05, CohortCurves::tTwoSided(-3.182, 3), 1e-4);
        self::assertEqualsWithDelta(0.1393, CohortCurves::tTwoSided(2.0, 3), 1e-4);
        self::assertEqualsWithDelta(0.05, CohortCurves::tTwoSided(2.228, 10), 1e-4);
        self::assertSame(1.0, CohortCurves::tTwoSided(0.0, 4));

        // Shares that do not move say nothing; nor do shares of 0 or 1.
        $flat = CohortCurves::slopeTest([1.0, 2.0, 3.0, 4.0], [0.5, 0.5, 0.5, 0.5], [100.0, 100.0, 100.0, 100.0]);
        self::assertSame(0.0, $flat['slope']);
        self::assertSame(1.0, $flat['p']);
        self::assertSame(1.0, CohortCurves::slopeTest([1.0, 2.0, 3.0], [1.0, 1.0, 1.0], [50.0, 60.0, 70.0])['p']);

        // A line within binomial chance is not a trend, however straight:
        // 0.80, 0.78, 0.75, 0.71 on cohorts of 70 to 100.
        $line = CohortCurves::slopeTest([1.0, 2.0, 3.0, 4.0], [0.8, 0.7778, 0.75, 0.7143], [100.0, 90.0, 80.0, 70.0]);
        self::assertLessThan(0.0, $line['slope']);
        self::assertGreaterThan(0.05, $line['p']);
    }

    public function testTheVerdictIsOneMonthChosenBeforeItsResult(): void
    {
        // Month 3 is flat; month 1 differs clearly. The verdict reads month 3
        // and does not go looking at month 1.
        $cohorts = [];
        foreach (range(0, 7) as $i) {
            $n = 1000;
            $counts = [$n, (int) round($n * (0.6 + 0.04 * $i)), 500, 450];
            $cohorts[] = ['key' => 24300 + $i, 'counts' => array_slice($counts, 0, min(4, 8 - $i))];
        }
        $comparison = CohortCurves::comparison($cohorts);
        $months = array_column($comparison['trend'], 'p', 'k');
        self::assertLessThan(0.05, $months[1], 'month 1 differs');
        self::assertSame(3, $comparison['verdict']['k']);
        self::assertSame('flat', $comparison['verdict']['dir']);
    }
}
