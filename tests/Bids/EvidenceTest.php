<?php

declare(strict_types=1);

namespace Tests\Bids;

use PHPUnit\Framework\TestCase;
use Prosper202\Bids\Evidence;

/**
 * The bids' posteriors: quantiles against closed forms, and the prior's
 * strength from sibling campaigns.
 */
final class EvidenceTest extends TestCase
{
    public function testQuantilesMatchTheirClosedForms(): void
    {
        foreach ([0.05, 0.2, 0.5, 0.8, 0.95] as $q) {
            // Beta(1/2, 1/2) is the arcsine distribution.
            self::assertEqualsWithDelta(sin(M_PI * $q / 2) ** 2, Evidence::betaQuantile(0.5, 0.5, $q), 1e-9);
            foreach ([1.0, 3.0, 250.0] as $b) {
                self::assertEqualsWithDelta(1 - (1 - $q) ** (1 / $b), Evidence::betaQuantile(1.0, $b, $q), 1e-9);
            }
            // Gamma(1, rate) is exponential; Gamma(2, 1)'s cdf is 1 - (1 + x)e^-x.
            self::assertEqualsWithDelta(-log(1 - $q) / 4, Evidence::gammaQuantile(1.0, 4.0, $q), 1e-9);
            $x = Evidence::gammaQuantile(2.0, 1.0, $q);
            self::assertEqualsWithDelta($q, 1 - (1 + $x) * exp(-$x), 1e-9);
        }
        self::assertEqualsWithDelta(log(24.0), Evidence::lnGamma(5.0), 1e-10);
        self::assertEqualsWithDelta(0.5 * log(M_PI), Evidence::lnGamma(0.5), 1e-10);
    }

    public function testTheRateABidTakesIsThePosteriorsTwentiethPercentile(): void
    {
        $r = Evidence::conversionRate(20, 1000, null, null);
        self::assertSame(0.02, $r['observed']);
        self::assertNull($r['prior_mean'], 'no broader rate: Jeffreys');
        self::assertEqualsWithDelta(Evidence::betaQuantile(20.5, 980.5, 0.2), $r['lower'], 1e-12);
        self::assertEqualsWithDelta(20.5 / 1001, $r['mean'], 1e-12);

        $r = Evidence::conversionRate(1, 10, 0.02, 500.0);
        self::assertEqualsWithDelta(Evidence::betaQuantile(11.0, 499.0, 0.2), $r['lower'], 1e-12);
        self::assertEqualsWithDelta(11 / 510, $r['mean'], 1e-12, 'one sale in ten clicks reads near the 2% beside it');

        $default = Evidence::conversionRate(0, 0, 0.04, null);
        self::assertEqualsWithDelta(Evidence::PRIOR_SALES_DEFAULT / 0.04, $default['prior_clicks'], 1e-9);
        self::assertNull($default['observed']);
    }

    public function testThePriorsStrengthComesFromHowFarTheSiblingsSpread(): void
    {
        self::assertNull(Evidence::priorClicks([[10, 500], [12, 500]]), 'two siblings say nothing of a spread');
        self::assertNull(Evidence::priorClicks([[0, 500], [0, 500], [0, 500]]), 'no sales');
        self::assertNull(
            Evidence::priorClicks([[1, 20], [1, 20], [1, 20], [10, 500]]),
            'siblings under 30 clicks do not count'
        );

        $same = Evidence::priorClicks([[10, 500], [10, 500], [10, 500], [10, 500]]);
        self::assertEqualsWithDelta(Evidence::PRIOR_SALES_MAX / 0.02, $same, 1e-9, 'no spread at all: the strongest');

        $wide = Evidence::priorClicks([[1, 500], [40, 500], [3, 500], [30, 500], [6, 500]]);
        self::assertNotNull($wide);
        self::assertLessThan(10 / 0.032, $wide, 'rates from 0.2% to 8% are a weak prior');
        self::assertGreaterThanOrEqual(Evidence::PRIOR_SALES_MIN / 0.032 - 1e-9, $wide);

        // Read at the spread's upper bound: weaker than the plain moment estimate.
        $units = [[5, 500], [15, 500], [8, 500], [20, 500], [3, 500], [12, 500]];
        $mu = 63 / 3000;
        $rates = array_map(static fn (array $u): float => $u[0] / $u[1], $units);
        $mean = array_sum($rates) / count($rates);
        $s2 = array_sum(array_map(static fn (float $p): float => ($p - $mean) ** 2, $rates)) / (count($rates) - 1);
        $moment = $mu * (1 - $mu) / ($s2 - $mu * (1 - $mu) / 500) - 1;
        self::assertGreaterThan(0, $moment);
        $strength = Evidence::priorClicks($units);
        self::assertLessThan($moment * 0.8, $strength);
        self::assertGreaterThan(Evidence::PRIOR_SALES_MIN / $mu, $strength);
    }

    public function testChurnIsAnExposureHazardWithAnUpperBound(): void
    {
        $c = Evidence::churn(6, 120.0, 0.05);
        self::assertEqualsWithDelta(1 - exp(-0.05), $c['observed'], 1e-12, '6 cancellations in 120 subscriber-months');
        $shape = -log(0.95) * Evidence::CHURN_PRIOR_MONTHS + 6;
        $rate = Evidence::CHURN_PRIOR_MONTHS + 120;
        self::assertEqualsWithDelta(1 - exp(-Evidence::gammaQuantile($shape, $rate, 0.8)), $c['upper'], 1e-12);
        self::assertGreaterThan($c['mean'], $c['upper']);

        $none = Evidence::churn(0, 60.0, 0.05);
        self::assertSame(0.0, $none['observed']);
        self::assertGreaterThan(0.01, $none['upper'], 'no cancellation yet is not no churn');

        $this->expectException(\InvalidArgumentException::class);
        Evidence::churn(1, 10.0, 0.0);
    }
}
