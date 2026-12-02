<?php

declare(strict_types=1);

namespace Tests\Report\LateSales;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\LateSales\NegativeBinomial;

final class NegativeBinomialTest extends TestCase
{
    public function testQuantilesWalkTheDistribution(): void
    {
        // r = 1 is geometric: P(U <= u) = 1 - (1 - p)^(u + 1).
        // With p = 0.5: 0.5, 0.75, 0.875, 0.9375 at u = 0..3.
        self::assertSame([0, 1, 3], NegativeBinomial::quantiles(1.0, 0.5, [0.5, 0.75, 0.9]));
        // Asked out of order, answered in the order asked.
        self::assertSame([3, 0], NegativeBinomial::quantiles(1.0, 0.5, [0.9, 0.1]));
    }

    public function testACountTooLargeToWalkUsesTheGammaWithItsMoments(): void
    {
        // p^r underflows: mean 30000, sd ~245. A shape this large (15000)
        // leaves the gamma the normal.
        [$lo, $hi] = NegativeBinomial::quantiles(30000.0, 0.5, [0.1, 0.9]);
        $sd = sqrt(30000 * 0.5) / 0.5;
        self::assertEqualsWithDelta(30000 - 1.2816 * $sd, $lo, 1.0);
        self::assertEqualsWithDelta(30000 + 1.2816 * $sd, $hi, 1.0);
    }

    public function testAQuantileBeyondTheWalkIsNotWhereTheWalkStopped(): void
    {
        // r = 3, p = 1e-5: p^r does not underflow, but by 200000 terms the
        // CDF is only ~0.32, so the 90th percentile lies past the walk.
        [$lo, $hi] = NegativeBinomial::quantiles(3.0, 1e-5, [0.1, 0.9]);
        [$exactLo, $exactHi] = self::walked(3.0, 1e-5, [0.1, 0.9]);
        self::assertSame($exactLo, $lo, 'the 10th percentile is within the walk');
        self::assertGreaterThan(200000, $hi);
        self::assertEqualsWithDelta($exactHi, $hi, 0.01 * $exactHi);
    }

    /**
     * The quantiles by an unbounded walk.
     *
     * @param list<float> $quantiles ascending
     * @return list<int>
     */
    private static function walked(float $r, float $p, array $quantiles): array
    {
        $prob = $p ** $r;
        $cdf = $prob;
        $u = 0;
        $found = [];
        foreach ($quantiles as $q) {
            while ($cdf < $q) {
                $prob *= ($u + $r) / ($u + 1) * (1 - $p);
                $u++;
                $cdf += $prob;
            }
            $found[] = $u;
        }

        return $found;
    }

    public function testRangeWithNoSpreadBeyondAPoissonIsTheNormal(): void
    {
        self::assertSame([87, 113], NegativeBinomial::range(100.0, 100.0, 0.1, 0.9));
        self::assertSame([0, 0], NegativeBinomial::range(0.0, 0.0, 0.1, 0.9));
    }

    public function testNormalQuantile(): void
    {
        self::assertEqualsWithDelta(1.2815516, NegativeBinomial::normalQuantile(0.9), 1e-6);
        self::assertEqualsWithDelta(-2.3263479, NegativeBinomial::normalQuantile(0.01), 1e-6);
        self::assertEqualsWithDelta(0.0, NegativeBinomial::normalQuantile(0.5), 1e-12);
    }

    public function testNoDistributionIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        NegativeBinomial::quantiles(0.0, 0.5, [0.5]);
    }
}
