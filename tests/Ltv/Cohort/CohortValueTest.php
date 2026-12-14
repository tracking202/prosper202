<?php

declare(strict_types=1);

namespace Tests\Ltv\Cohort;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\Cohort\CohortCurves;
use Prosper202\Ltv\Cohort\CohortReport;
use Prosper202\Ltv\Cohort\CohortValue;

/**
 * Months active and lifetime value against worlds whose answer is known,
 * simulated with fixed seeds: each customer has a monthly chance p of
 * leaving (a mix, so the loyal ones are left and the curve flattens) and
 * pays the price in the month they arrive and in each month after with
 * chance Q while they stay, so they can go months between payments. With
 * chance p a customer is active (has a payment at or after) month t >= 1
 * with chance (1 - p)^t Q / (1 - (1 - p)(1 - Q)), and pays in it with
 * chance (1 - p)^t Q.
 *
 * Over two years of cohorts the value is held to within 2% of the truth on
 * average, and its range, said to hold the truth 9 times in 10, to holding
 * it at least that often. The value it replaced (months active from the
 * fitted curve times one revenue rate per active month) read 3.2% low at 12
 * months and 5.5% high at 36 in the first world and 12.5% high at 36 in the
 * second, and its range, said to hold the truth 8 times in 10, held it at 36
 * months 10 times in 100 in the first world and never in the second.
 */
final class CohortValueTest extends TestCase
{
    private const int LAST_KEY = 2026 * 12 + 10;
    private const int MONTHS = 24;
    private const int PER_COHORT = 200;
    private const int SEEDS = 30;

    /** @return iterable<string, array{0: array<string, float>, 1: float, 2: float}> */
    public static function worlds(): iterable
    {
        yield 'customers who come back every few months' => [['0.02' => 0.45, '0.12' => 0.35, '0.45' => 0.20], 0.3, 20.0];
        yield 'customers who leave faster' => [['0.06' => 0.4, '0.2' => 0.4, '0.6' => 0.2], 0.4, 30.0];
        yield 'customers who pay nearly every month' => [['0.03' => 0.5, '0.15' => 0.5], 0.9, 10.0];
    }

    /**
     * @param array<string, float> $churn monthly chance of leaving => share of customers
     * @dataProvider worlds
     */
    public function testTheValueIsWithinTwoPercentAndItsRangeHoldsItNineTimesInTen(array $churn, float $q, float $price): void
    {
        $bias = ['months' => [], 'revenue' => []];
        $held = ['months' => 0, 'revenue' => 0];
        $checked = 0;
        for ($seed = 100; $seed < 100 + self::SEEDS; $seed++) {
            $value = self::value($seed, $churn, $churn, 0, $q, $price);
            foreach (CohortCurves::HORIZONS as $i => $h) {
                $truth = self::truth($churn, $q, $price, $h);
                foreach (['months', 'revenue'] as $what) {
                    $r = $value[$what][$i];
                    $bias[$what][$h][] = $r['mid'] / $truth[$what] - 1;
                    $held[$what] += $r['lo'] <= $truth[$what] && $truth[$what] <= $r['hi'] ? 1 : 0;
                }
                $checked++;
            }
        }
        foreach ($bias as $what => $byHorizon) {
            foreach ($byHorizon as $h => $off) {
                $mean = array_sum($off) / count($off);
                self::assertEqualsWithDelta(0.0, $mean, 0.02, sprintf('%s over %d months is %+.1f%% off on average', $what, $h, 100 * $mean));
            }
            self::assertGreaterThanOrEqual(
                CohortValue::LEVEL,
                $held[$what] / $checked,
                "the $what range held the truth {$held[$what]} times in $checked"
            );
        }
    }

    /**
     * What the value cannot see: newer cohorts that will not go on as older
     * ones did. A third of the customers here (the newest eight cohorts)
     * leave faster, and their later months are taken from the older cohorts,
     * which they have not reached. The value reads high and the range misses;
     * the page and the API say so (the figure assumes newer cohorts go on as
     * older ones did), and this holds what they say to the measurement.
     */
    public function testNewerCohortsThatChangeAreNotCaughtUp(): void
    {
        $older = ['0.02' => 0.45, '0.12' => 0.35, '0.45' => 0.20];
        $newer = ['0.04' => 0.35, '0.15' => 0.35, '0.5' => 0.30];
        $off = [];
        for ($seed = 100; $seed < 100 + 10; $seed++) {
            $value = self::value($seed, $older, $newer, 8, 0.3, 20.0);
            foreach (CohortCurves::HORIZONS as $i => $h) {
                $a = self::truth($older, 0.3, 20.0, $h)['revenue'];
                $b = self::truth($newer, 0.3, 20.0, $h)['revenue'];
                $off[$h][] = $value['revenue'][$i]['mid'] / (($a * (self::MONTHS - 8) + $b * 8) / self::MONTHS) - 1;
            }
        }
        $mean = static fn (array $v): float => array_sum($v) / count($v);
        self::assertEqualsWithDelta(0.03, $mean($off[12]), 0.02, '12 months: about 3% high');
        self::assertEqualsWithDelta(0.11, $mean($off[36]), 0.04, '36 months: about 11% high');
    }

    public function testTheAccountReportGivesTheseFiguresAndItsMargin(): void
    {
        $churn = ['0.02' => 0.45, '0.12' => 0.35, '0.45' => 0.20];
        [$customers, $revenue, $gaps] = self::simulate(11, $churn, $churn, 0, 0.3, 20.0);
        $cohorts = CohortReport::cohorts($customers, $revenue, self::LAST_KEY - self::MONTHS + 1, self::LAST_KEY)['cohorts'];
        $maturing = CohortReport::maturingMonths($gaps);
        $active = CohortReport::maturingMonths($gaps, 1.0, CohortReport::ACTIVE_MATURING_MISS);
        self::assertGreaterThan($maturing, $active, 'months active are read through an earlier month');
        $total = CohortReport::account(
            $cohorts,
            self::LAST_KEY,
            0,
            ['gross_margin' => 0.4, 'discount_rate' => 0.1],
            $maturing,
            $active
        )['total'];
        $value = CohortValue::estimate($cohorts, self::LAST_KEY - $active, 0.1);
        foreach (CohortCurves::HORIZONS as $i => $h) {
            foreach (['expected' => 'mid', 'low' => 'lo', 'high' => 'hi'] as $shown => $at) {
                self::assertSame(round($value['months'][$i][$at], 2), $total['months_active'][$i][$shown], "months active $shown over $h");
                self::assertSame(round($value['revenue'][$i][$at] * 0.4, 2), $total['ltv'][$i][$shown], "lifetime value $shown over $h");
            }
        }
        self::assertSame(CohortReport::label(self::LAST_KEY - $active), $total['months_active_settled_through']);
        self::assertSame(CohortValue::LEVEL, $total['range_level']);
    }

    public function testNoMonthsActiveUntilACohortHasASettledMonthAfterItsFirst(): void
    {
        $cohorts = [['key' => self::LAST_KEY - 2, 'counts' => [50, 30, 20], 'revenue' => [500.0, 300.0, 200.0]]];
        $answer = CohortReport::account($cohorts, self::LAST_KEY, 0, ['gross_margin' => null, 'discount_rate' => 0.0], 1, 2);
        self::assertNull($answer['total']['months_active']);
        self::assertNull($answer['rows'][0]['months_active']);
        self::assertNotNull($answer['total']['ltv'], 'revenue that came in is still read');
        self::assertStringContainsString('3 months between payments', implode(' ', $answer['total']['problems']));
    }

    /**
     * CohortValue::estimate() for one seeded account.
     *
     * @param array<string, float> $older
     * @param array<string, float> $newer
     * @return array<string, mixed>
     */
    private static function value(int $seed, array $older, array $newer, int $newest, float $q, float $price): array
    {
        [$customers, $revenue, $gaps] = self::simulate($seed, $older, $newer, $newest, $q, $price);
        $cohorts = CohortReport::cohorts($customers, $revenue, self::LAST_KEY - self::MONTHS + 1, self::LAST_KEY)['cohorts'];
        $active = CohortReport::maturingMonths($gaps, 1.0, CohortReport::ACTIVE_MATURING_MISS);

        return CohortValue::estimate($cohorts, self::LAST_KEY - $active, 0.0);
    }

    /**
     * @param array<string, float> $churn
     * @return array{months: float, revenue: float} per starting customer over $h months
     */
    private static function truth(array $churn, float $q, float $price, int $h): array
    {
        $months = 1.0;
        $revenue = $price;
        foreach ($churn as $p => $share) {
            $p = (float) $p;
            $stays = $q / (1 - (1 - $p) * (1 - $q));
            for ($t = 1; $t < $h; $t++) {
                $months += $share * (1 - $p) ** $t * $stays;
                $revenue += $share * (1 - $p) ** $t * $q * $price;
            }
        }

        return ['months' => $months, 'revenue' => $revenue];
    }

    /**
     * Customer and revenue rows as CohortMeasures reads them, observed through
     * LAST_KEY, and the gaps between payments as paymentGaps() counts them;
     * the newest $newest cohorts are drawn from $newer.
     *
     * @param array<string, float> $older
     * @param array<string, float> $newer
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: array<int, int>}
     */
    private static function simulate(int $seed, array $older, array $newer, int $newest, float $q, float $price): array
    {
        mt_srand($seed, MT_RAND_MT19937);
        $u = static fn (): float => (mt_rand() + 0.5) / (mt_getrandmax() + 1);
        $customers = [];
        $revenue = [];
        $gaps = [];
        for ($key = self::LAST_KEY - self::MONTHS + 1; $key <= self::LAST_KEY; $key++) {
            $mix = $key > self::LAST_KEY - $newest ? $newer : $older;
            for ($i = 0; $i < self::PER_COHORT; $i++) {
                $draw = $u();
                $p = 0.0;
                foreach ($mix as $chance => $share) {
                    $p = (float) $chance;
                    $draw -= $share;
                    if ($draw <= 0) {
                        break;
                    }
                }
                $bought = [$key];
                for ($month = $key + 1; $month <= self::LAST_KEY && $u() > $p; $month++) {
                    if ($u() < $q) {
                        $bought[] = $month;
                    }
                }
                $customers[] = ['cohort' => $key, 'last' => $bought[count($bought) - 1], 'customers' => 1];
                foreach ($bought as $j => $month) {
                    $revenue[] = ['cohort' => $key, 'month' => $month, 'revenue' => $price, 'other_currency' => 0];
                    if ($j > 0) {
                        $gap = $month - $bought[$j - 1];
                        $gaps[$gap] = ($gaps[$gap] ?? 0) + 1;
                    }
                }
            }
        }

        return [$customers, $revenue, $gaps];
    }
}
