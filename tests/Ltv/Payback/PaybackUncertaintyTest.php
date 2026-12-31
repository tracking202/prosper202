<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\Payback\PaybackUncertainty;

final class PaybackUncertaintyTest extends TestCase
{
    /**
     * Gamma(a, 1) quantiles from chi-square tables (a chi-square of 2a
     * degrees of freedom, halved) and, for a = 1, the exponential's closed
     * form: -ln 0.9 and ln 10.
     *
     * @return list<array{float, float, float}> shape, 10th percentile, 90th percentile
     */
    public static function exact(): array
    {
        return [
            [0.5, 0.0078954, 1.3527717],
            [1.0, 0.1053605, 2.3025851],
            [2.0, 0.5318116, 3.8897202],
            [5.0, 2.4325905, 7.9935895],
            [50.0, 41.179068, 59.249002],
        ];
    }

    public function testQuantilesMatchTheTables(): void
    {
        foreach (self::exact() as [$alpha, $low, $high]) {
            $got = [
                PaybackUncertainty::gammaQuantile($alpha, 1.0, 0.1),
                PaybackUncertainty::gammaQuantile($alpha, 1.0, 0.9),
            ];
            self::assertEqualsWithDelta($low, $got[0], $low * 1e-5, "shape $alpha, 10th");
            self::assertEqualsWithDelta($high, $got[1], $high * 1e-6, "shape $alpha, 90th");
        }
        $scaled = PaybackUncertainty::gammaQuantile(1.0, 4.0, 0.1);
        self::assertEqualsWithDelta(0.1053605 / 4, $scaled, 1e-7, 'a rate scales');
    }

    public function testAQuantileIsWhereItsProbabilityIs(): void
    {
        // Round trip through the exponential, whose distribution is closed.
        foreach ([0.01, 0.1, 0.5, 0.9, 0.99] as $p) {
            $x = PaybackUncertainty::gammaQuantile(1.0, 1.0, $p);
            self::assertEqualsWithDelta($p, 1 - exp(-$x), 1e-10, "p=$p");
        }
    }

    public function testNoEventsStillHasARangeAndMoreEventsNarrowIt(): void
    {
        self::assertSame(PaybackUncertainty::rateFactors(0.0), PaybackUncertainty::rateFactors(0.5));
        $previous = INF;
        foreach ([0.5, 2.0, 10.0, 100.0, 1000.0] as $events) {
            [$low, $high] = PaybackUncertainty::rateFactors($events);
            self::assertLessThan(1.0, $low);
            self::assertGreaterThan(1.0, $high);
            self::assertLessThan($previous, $high / $low, "$events events");
            $previous = $high / $low;
        }
    }

    public function testARangeAroundAPointIsTheGammaPercentilesOfItsCounts(): void
    {
        // No cancellation in 6 months, shown as a sixth of one: the range is
        // the Jeffreys posterior's, Gamma(0.5, 6), not the point times the
        // factors of half an event, which put the 90th percentile at a third.
        $point = (1 / 6) / 6;
        [$low, $high] = PaybackUncertainty::rangeAround($point, 0.5, 6.0);
        self::assertEqualsWithDelta(0.0078954 / 6, $low * $point, 1e-7);
        self::assertEqualsWithDelta(1.3527717 / 6, $high * $point, 1e-7);
        self::assertGreaterThan(2.5 * PaybackUncertainty::rateFactors(0.5)[1], $high);

        // Where the point is the count over the exposure, the two agree.
        [$low, $high] = PaybackUncertainty::rangeAround(5.0 / 40, 5.0, 40.0);
        [$factorLow, $factorHigh] = PaybackUncertainty::rateFactors(5.0);
        self::assertEqualsWithDelta($factorLow, $low, 1e-9);
        self::assertEqualsWithDelta($factorHigh, $high, 1e-9);

        // Each end stays on its side of a point the counts do not centre on.
        [$low, $high] = PaybackUncertainty::rangeAround(1.0, 50.0, 10.0);
        self::assertSame(1.0, $low);
        self::assertGreaterThan(1.0, $high);
    }

    public function testMovesAreAddedInQuadratureAndANeverStaysNever(): void
    {
        [$low, $high] = PaybackUncertainty::combined(10.0, [5.0, 10.0], [20.0, 10.0]);
        self::assertEqualsWithDelta(5.0, $low, 1e-12, 'one move alone is that move');
        self::assertEqualsWithDelta(20.0, $high, 1e-12);

        [$low, $high] = PaybackUncertainty::combined(10.0, [5.0, 5.0], [20.0, 20.0]);
        self::assertEqualsWithDelta(10.0 * 2 ** -sqrt(2), $low, 1e-9, 'not 2.5: the two rarely go wrong together');
        self::assertEqualsWithDelta(10.0 * 2 ** sqrt(2), $high, 1e-9);

        [$low, $high] = PaybackUncertainty::combined(10.0, [5.0, 8.0], [null, 12.0]);
        self::assertEqualsWithDelta(10.0 * exp(-sqrt(log(2) ** 2 + log(1.25) ** 2)), $low, 1e-9);
        self::assertNull($high, 'a payback that one move puts out of reach has no high end');
        self::assertSame([7.0, null], PaybackUncertainty::combined(null, [9.0, 7.0], [null, null]));
        self::assertSame([null, null], PaybackUncertainty::combined(null, [null, null], [null, null]));
    }

    public function testAQuantileOutsideZeroToOneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PaybackUncertainty::gammaQuantile(1.0, 1.0, 1.0);
    }
}
