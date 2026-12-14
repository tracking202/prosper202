<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Support\VisitorEstimate;
use PHPUnit\Framework\TestCase;

/**
 * The summary's estimate of the people among clicks with no visitor key.
 */
final class SummaryVisitorEstimateTest extends TestCase
{
    public function testTheBoundaries(): void
    {
        self::assertSame(0, VisitorEstimate::people(0, 3, 5));
        self::assertSame(10, VisitorEstimate::people(10, 0, 0), 'no ratio to learn: each click a person');
        self::assertSame(1, VisitorEstimate::people(2, 3, 5), '2 x 3/5 = 1.2');
        self::assertSame(1, VisitorEstimate::people(1, 1, 10), 'any click is at least one person');
        self::assertSame(50, VisitorEstimate::people(100, 50, 100));
        self::assertSame(7, VisitorEstimate::people(7, 9, 9), 'never more people than clicks');
    }

    /**
     * 3,000 people make 1 + Poisson(1.5) clicks each, and 40% of them refuse
     * consent, so their clicks carry no key. The estimate of everyone is
     * within 3% of the truth in each of 20 seeded runs; counting every
     * unkeyed click as a person overstates it by more than 50%.
     */
    public function testItEstimatesThePeopleACaptureGapHides(): void
    {
        mt_srand(563);
        $poisson = static function (float $mu): int {
            $l = exp(-$mu);
            $k = 0;
            $p = 1.0;
            do {
                $k++;
                $p *= mt_rand() / mt_getrandmax();
            } while ($p > $l);

            return $k - 1;
        };
        for ($run = 0; $run < 20; $run++) {
            $people = 3000;
            $keyedPeople = $keyedClicks = $unkeyed = 0;
            for ($i = 0; $i < $people; $i++) {
                $clicks = 1 + $poisson(1.5);
                if (mt_rand() / mt_getrandmax() < 0.4) {
                    $unkeyed += $clicks;
                } else {
                    $keyedPeople++;
                    $keyedClicks += $clicks;
                }
            }
            $estimate = $keyedPeople + VisitorEstimate::people($unkeyed, $keyedPeople, $keyedClicks);
            self::assertEqualsWithDelta(1.0, $estimate / $people, 0.03, "run $run");
            self::assertGreaterThan(1.5, ($keyedPeople + $unkeyed) / $people, "run $run: the old count");
        }
    }
}
