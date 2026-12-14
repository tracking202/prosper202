<?php

declare(strict_types=1);

namespace Tests\Ltv\Cohort;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\Cohort\CohortReport;

/**
 * Customers who buy every few months, with no subscription, are active until
 * their last payment, and the last payment seen so far is not their last:
 * one who paid two months ago and pays every three has not left. Counted as
 * gone, every recent month read as churn. This simulates such customers
 * (seeded), with a known answer, and holds the report to it: the months
 * still maturing are held back (CohortReport::maturingMonths()), so months
 * active and lifetime value come out near the truth, where counting every
 * month had them a third short and called identical cohorts worse.
 *
 * Each customer has a monthly chance p of leaving (a mix of three, so the
 * loyal ones stay and the curve flattens) and buys in the month they arrive
 * and in each month after with chance Q while they stay. A customer with
 * chance p is still active (has a payment at or after) month t >= 1 with
 * chance (1 - p)^t * Q / (1 - (1 - p)(1 - Q)), which is the truth here.
 */
final class CohortReportMaturingTest extends TestCase
{
    private const float Q = 0.3;
    private const float PRICE = 20.0;

    /** Monthly chance of leaving => share of customers. */
    private const array CHURN = ['0.02' => 0.45, '0.12' => 0.35, '0.45' => 0.20];

    private const int LAST_KEY = 2026 * 12 + 10;
    private const int MONTHS = 24;
    private const int PER_COHORT = 200;

    /** @return array{0: float, 1: float} months active and revenue per customer over $h months, undiscounted */
    private static function truth(int $h): array
    {
        $months = 1.0;
        $revenue = self::PRICE;
        foreach (self::CHURN as $p => $share) {
            $p = (float) $p;
            $stays = self::Q / (1 - (1 - $p) * (1 - self::Q));
            for ($t = 1; $t < $h; $t++) {
                $months += $share * (1 - $p) ** $t * $stays;
                $revenue += $share * (1 - $p) ** $t * self::Q * self::PRICE;
            }
        }

        return [$months, $revenue];
    }

    /**
     * Customer and revenue rows as CohortMeasures reads them, observed through
     * LAST_KEY, and the gaps between their payments as paymentGaps() counts.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: array<int, int>}
     */
    private static function simulate(int $seed): array
    {
        mt_srand($seed, MT_RAND_MT19937);
        $u = static fn (): float => (mt_rand() + 0.5) / (mt_getrandmax() + 1);
        $customers = [];
        $revenue = [];
        $gaps = [];
        for ($key = self::LAST_KEY - self::MONTHS + 1; $key <= self::LAST_KEY; $key++) {
            for ($i = 0; $i < self::PER_COHORT; $i++) {
                $draw = $u();
                $p = 0.0;
                foreach (self::CHURN as $chance => $share) {
                    $p = (float) $chance;
                    $draw -= $share;
                    if ($draw <= 0) {
                        break;
                    }
                }
                $bought = [$key];
                for ($month = $key + 1; $month <= self::LAST_KEY && $u() > $p; $month++) {
                    if ($u() < self::Q) {
                        $bought[] = $month;
                    }
                }
                $customers[] = ['cohort' => $key, 'last' => $bought[count($bought) - 1], 'customers' => 1];
                foreach ($bought as $j => $month) {
                    $revenue[] = ['cohort' => $key, 'month' => $month, 'revenue' => self::PRICE, 'other_currency' => 0];
                    if ($j > 0) {
                        $gap = $month - $bought[$j - 1];
                        $gaps[$gap] = ($gaps[$gap] ?? 0) + 1;
                    }
                }
            }
        }

        return [$customers, $revenue, $gaps];
    }

    /** @return array<string, mixed> the report's total */
    private static function total(int $seed, ?int $maturing = null): array
    {
        [$customers, $revenue, $gaps] = self::simulate($seed);
        $built = CohortReport::cohorts($customers, $revenue, self::LAST_KEY - self::MONTHS + 1, self::LAST_KEY);

        return CohortReport::account(
            $built['cohorts'],
            self::LAST_KEY,
            0,
            ['gross_margin' => null, 'discount_rate' => 0.0],
            $maturing ?? CohortReport::maturingMonths($gaps),
            $maturing ?? CohortReport::maturingMonths($gaps, 1.0, CohortReport::ACTIVE_MATURING_MISS)
        )['total'];
    }

    public function testMonthsActiveAndLifetimeValueComeOutNearTheTruth(): void
    {
        foreach ([11, 12] as $seed) {
            $total = self::total($seed);
            self::assertGreaterThan(0, $total['maturing_months'], "seed $seed: recent months are maturing");
            foreach ([12, 24, 36] as $i => $h) {
                [$months, $revenue] = self::truth($h);
                $active = $total['months_active'][$i]['expected'];
                $value = $total['ltv'][$i]['expected'];
                self::assertEqualsWithDelta($months, $active, 0.10 * $months, "seed $seed: months active over $h");
                // The value this replaced read 110.55 for 103.76 at 36 months
                // on seed 11, with a range of 108.42 to 112.71.
                self::assertEqualsWithDelta($revenue, $value, 0.04 * $revenue, "seed $seed: revenue over $h");
                self::assertLessThanOrEqual($revenue, $total['ltv'][$i]['low'], "seed $seed: the range over $h holds it");
                self::assertGreaterThanOrEqual($revenue, $total['ltv'][$i]['high'], "seed $seed: the range over $h holds it");
            }
            self::assertNotSame('worse', $total['trend']['direction'] ?? null, "seed $seed: identical cohorts");
        }
    }

    public function testCountingEveryMonthAsSettledReadsRecentMonthsAsChurn(): void
    {
        // What the report did before months were held back: months active a
        // third short. Lifetime value is read from revenue by month of age,
        // which a month that is over has in full, so it is not.
        $total = self::total(11, 0);
        [$months, $revenue] = self::truth(36);
        self::assertLessThan(0.75 * $months, $total['months_active'][2]['expected']);
        self::assertEqualsWithDelta($revenue, $total['ltv'][2]['expected'], 0.10 * $revenue);
    }

    public function testMaturingMonthsWeighGapsByTheMonthsTheyCover(): void
    {
        self::assertSame(0, CohortReport::maturingMonths([]));
        self::assertSame(0, CohortReport::maturingMonths([1 => 500]), 'paying every month leaves nothing maturing');
        // Every three months: a customer between payments is missed for two.
        self::assertSame(2, CohortReport::maturingMonths([3 => 10]));
        // One long gap among many short ones covers more months than its count says.
        self::assertSame(0, CohortReport::maturingMonths([1 => 1000, 12 => 3]));
        self::assertSame(11, CohortReport::maturingMonths([1 => 100, 12 => 30]));
        // A few repeat buyers among many subscribers hold back less.
        self::assertSame(2, CohortReport::maturingMonths([3 => 10], 1.0));
        self::assertSame(0, CohortReport::maturingMonths([3 => 10], 0.02));
        // Months active hold back more: a settled month may miss 1%, not 5%.
        self::assertSame(1, CohortReport::maturingMonths([1 => 1000, 3 => 30]));
        self::assertSame(2, CohortReport::maturingMonths([1 => 1000, 3 => 30], 1.0, CohortReport::ACTIVE_MATURING_MISS));
        try {
            CohortReport::maturingMonths([3 => 10], 1.0, 0.0);
            self::fail('a settled month that may miss nothing is refused');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        CohortReport::maturingMonths([3 => 10], 1.5);
    }

    public function testRetentionStopsAtTheLastSettledMonthAndRevenueDoesNot(): void
    {
        $cohorts = [['key' => self::LAST_KEY - 3, 'counts' => [10, 8, 6, 4], 'revenue' => [100.0, 80.0, 60.0, 40.0]],
            ['key' => self::LAST_KEY, 'counts' => [5], 'revenue' => [50.0]]];
        $answer = CohortReport::account($cohorts, self::LAST_KEY, 0, ['gross_margin' => null, 'discount_rate' => 0.0], 2);

        self::assertSame([10, 8], $answer['rows'][0]['active']);
        self::assertSame([100.0, 80.0, 60.0, 40.0], $answer['rows'][0]['revenue']);
        self::assertSame(3, $answer['rows'][0]['months_observed']);
        self::assertSame(2, $answer['rows'][0]['months_maturing']);
        self::assertSame([5], $answer['rows'][1]['active']);
        self::assertSame(0, $answer['rows'][1]['months_maturing']);
        self::assertSame(2, $answer['total']['maturing_months']);
        self::assertSame(CohortReport::label(self::LAST_KEY - 2), $answer['total']['settled_through']);
        // Revenue per month after the first is read over settled months only:
        // 80 over the 8 customers counted in the one settled later month.
        self::assertSame(10.0, $answer['total']['revenue_per_active_month']);
        self::assertSame(10.0, $answer['total']['revenue_first_month']);
    }
}
