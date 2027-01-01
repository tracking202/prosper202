<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\Payback\Learning\BgNbd;
use Prosper202\Ltv\Payback\Learning\BuhlmannStraub;
use Prosper202\Ltv\Payback\Learning\GammaGamma;
use Prosper202\Ltv\Payback\Learning\LifeTable;
use Prosper202\Ltv\Payback\Learning\Optimizer;
use Prosper202\Ltv\Payback\Learning\PoissonRidge;
use Prosper202\Ltv\Payback\Learning\Quadrature;
use Prosper202\Ltv\Payback\Learning\Rng;
use Prosper202\Ltv\Payback\Learning\ShiftedBetaGeometric;
use Prosper202\Ltv\Payback\Learning\Special;

/**
 * The payback model's statistics, each against a value worked out apart
 * from the code: published fits, closed forms and hand-worked examples.
 */
final class StatisticsTest extends TestCase
{
    public function testSpecialFunctionsMatchTheirClosedForms(): void
    {
        self::assertEqualsWithDelta(0.5 * log(M_PI), Special::logGamma(0.5), 1e-12);
        self::assertEqualsWithDelta(log(362880.0), Special::logGamma(10.0), 1e-10);
        self::assertEqualsWithDelta(log(0.5), Special::logBeta(1.0, 2.0), 1e-12);
        self::assertEqualsWithDelta(-0.5772156649015329, Special::digamma(1.0), 1e-10);
        foreach ([0.1, 0.5, 0.9] as $z) {
            self::assertEqualsWithDelta(-log(1 - $z) / $z, Special::hyp2f1(1.0, 1.0, 2.0, $z), 1e-9);
        }
    }

    public function testShiftedBetaGeometricReproducesFaderAndHardie(): void
    {
        // Fader and Hardie (2007), "How to project customer retention": the
        // two cohorts' survivors after 0..7 renewals and their published fits.
        $cases = [
            'high end' => [[1000, 869, 743, 653, 593, 551, 517, 491], 0.668, 3.806],
            'regular' => [[1000, 631, 468, 382, 326, 289, 262, 241], 0.704, 1.182],
        ];
        foreach ($cases as $name => [$alive, $alpha, $beta]) {
            $t = new LifeTable();
            for ($i = 1; $i < 8; $i++) {
                $t->add($i, true, 0, $alive[$i - 1] - $alive[$i]);
            }
            $t->add(8, false, 0, $alive[7]);
            $m = ShiftedBetaGeometric::fit($t, ['mean' => [0.0, 0.0], 'sd' => [100.0, 100.0]]);
            self::assertEqualsWithDelta($alpha, $m->alpha, 0.001, $name);
            self::assertEqualsWithDelta($beta, $m->beta, 0.001, $name);
            // Leaving at renewal t + 1 having survived t: α / (α + β + t).
            self::assertEqualsWithDelta($m->alpha / ($m->alpha + $m->beta), $m->hazard(0), 1e-12, $name);
            self::assertEqualsWithDelta($m->alpha / ($m->alpha + $m->beta + 4), $m->hazard(4), 1e-12, $name);
        }
    }

    public function testLeftTruncatedLifetimesCountOnlyTheRenewalsSeen(): void
    {
        $t = new LifeTable();
        $t->add(5, true, 3);
        $t->add(4, false, 1);
        // Entered after 3 renewals, left at the 5th payment's renewal: 2 chances.
        // Entered after 1, still billing after 4 payments: 2 chances.
        self::assertSame(4.0, $t->opportunities());
        self::assertSame(1.0, $t->churned());
        $this->expectException(\InvalidArgumentException::class);
        $t->add(2, false, 2);
    }

    public function testBuhlmannStraubMatchesAHandWorkedExample(): void
    {
        // Two groups of three cells of weight 1: means 2 and 4, each cell 1
        // from its mean. s² = 4 / 4 = 1; a = (3 + 3 - 1) / (6 - 18 / 6) = 5/3;
        // k = 0.6; Z = 3 / 3.6.
        $est = BuhlmannStraub::estimate(['a' => [[1, 1], [2, 1], [3, 1]], 'b' => [[3, 1], [4, 1], [5, 1]]], null, 1);
        self::assertEqualsWithDelta(1.0, $est['process_variance'], 1e-12);
        self::assertEqualsWithDelta(5 / 3, $est['hypothetical_variance'], 1e-12);
        self::assertEqualsWithDelta(0.6, $est['k'], 1e-12);
        self::assertEqualsWithDelta(3 / 3.6, $est['groups']['a']['z'], 1e-12);
        self::assertEqualsWithDelta(3 + (3 / 3.6) * (2 - 3), $est['groups']['a']['credibility_mean'], 1e-12);
    }

    public function testBuhlmannStraubGivesNoCredibilityWhenGroupsDifferOnlyByNoise(): void
    {
        // Group means 2.0 and 2.1 with cells far apart: the spread between
        // them is less than the noise puts there, so a <= 0 and Z = 0.
        $est = BuhlmannStraub::estimate(['a' => [[0, 1], [2, 1], [4, 1]], 'b' => [[0.1, 1], [2.1, 1], [4.1, 1]]], null, 1);
        self::assertNull($est['k']);
        self::assertSame(0.0, $est['groups']['a']['z']);
        self::assertSame(0.0, BuhlmannStraub::z(50.0, null));
    }

    public function testBuhlmannStraubFallsBackToTheCountModelsVarianceWithFewCells(): void
    {
        $est = BuhlmannStraub::estimate(['a' => [[1.5, 10]], 'b' => [[0.5, 10]]], 1.0);
        self::assertSame(1.0, $est['process_variance']);
        self::assertNotSame('within', $est['process_variance_basis']);
    }

    public function testPoissonRidgeRecoversASignalAndShrinksItToNothingUnderAHeavyPenalty(): void
    {
        $rng = new Rng(11);
        $rows = [];
        for ($i = 0; $i < 4000; $i++) {
            $x = $rng->uniform() < 0.5 ? 1.0 : 0.0;
            $expected = 0.3;
            $rows[] = ['x' => [$x], 'actual' => (float) $rng->poisson($expected * exp(0.7 * $x)), 'expected' => $expected];
        }
        $free = PoissonRidge::fit($rows, 1e-6);
        self::assertEqualsWithDelta(exp(0.7), $free->multiplier([1.0]) / $free->multiplier([0.0]), 0.15);
        $shrunk = PoissonRidge::fit($rows, 1e9);
        self::assertEqualsWithDelta(1.0, $shrunk->multiplier([1.0]) / $shrunk->multiplier([0.0]), 1e-3);
    }

    public function testQuadratureIntegratesABetaWithInfiniteEnds(): void
    {
        self::assertEqualsWithDelta(0.3, Quadrature::betaExpectation(static fn (float $p): float => $p, 0.3, 0.7), 1e-9);
        self::assertEqualsWithDelta(1.0, Quadrature::betaExpectation(static fn (float $p): float => 1.0, 0.2, 0.5), 1e-9);
    }

    public function testBgNbdExpectedRepeatsMatchTheClosedForm(): void
    {
        // Fader, Hardie and Lee (2005) CDNOW fit, with a above 1 so the
        // closed form holds.
        $m = new BgNbd(0.243, 4.414, 1.5, 2.426, []);
        foreach ([1.0, 6.0, 39.0, 120.0] as $t) {
            self::assertEqualsWithDelta($m->expectedRepeatsClosedForm($t), $m->expectedRepeats($t), 1e-6 * max(1.0, $t));
        }
    }

    public function testBgNbdLikelihoodGroupsBuyersWithoutChangingTheSum(): void
    {
        $cells = [['x' => 0, 'tx' => 0.0, 't' => 10.0, 'count' => 3.0], ['x' => 2, 'tx' => 5.0, 't' => 10.0, 'count' => 1.0],
            ['x' => 2, 'tx' => 7.0, 't' => 12.0, 'count' => 2.0]];
        $split = [];
        foreach ($cells as $c) {
            for ($k = 0; $k < $c['count']; $k++) {
                $split[] = ['count' => 1.0] + $c;
            }
        }
        self::assertEqualsWithDelta(
            BgNbd::logLikelihood($split, 0.5, 3.0, 0.8, 2.5),
            BgNbd::logLikelihood($cells, 0.5, 3.0, 0.8, 2.5),
            1e-9
        );
        // A buyer with no repeat observed for t: B(a, b) / B(a, b) (α / (α + t))^r.
        $one = BgNbd::logLikelihood([['x' => 0, 'tx' => 0.0, 't' => 4.0, 'count' => 1.0]], 0.5, 3.0, 0.8, 2.5);
        self::assertEqualsWithDelta(0.5 * log(3.0 / 7.0), $one, 1e-12);
    }

    public function testGammaGammaFitsTheMeanSpend(): void
    {
        $rng = new Rng(5);
        $cells = [];
        for ($i = 0; $i < 3000; $i++) {
            $nu = $rng->gamma(4.0) / 4.0;
            $x = 1 + (int) floor($rng->uniform() * 4);
            $sum = 0.0;
            for ($k = 0; $k < $x; $k++) {
                $sum += $rng->gamma(6.0) / (6.0 * $nu) * 1.0;
            }
            $cells[] = ['x' => $x, 'mean' => $sum / $x, 'count' => 1.0];
        }
        $m = GammaGamma::fit($cells, ['mean' => [log(3.0), log(3.0), 0.0], 'sd' => [3.0, 3.0, 3.0]]);
        self::assertEqualsWithDelta($m->p * $m->gamma / ($m->q - 1), $m->expectedValue(), 1e-12);
        // E[spend] = E[1/ν] = 4/3 for ν ~ Gamma(4, 4).
        self::assertEqualsWithDelta(4 / 3, $m->expectedValue(), 0.12);
    }

    public function testOptimizerFindsTheRosenbrockMinimumAndCovarianceInverts(): void
    {
        $best = Optimizer::minimize(static fn (array $x): float => (1 - $x[0]) ** 2 + 100 * ($x[1] - $x[0] ** 2) ** 2, [-1.2, 1.0], 0.5, 8000);
        self::assertEqualsWithDelta(1.0, $best['x'][0], 1e-3);
        self::assertEqualsWithDelta(1.0, $best['x'][1], 2e-3);
        $inv = Optimizer::inverseSpd([[4.0, 2.0], [2.0, 3.0]]);
        self::assertNotNull($inv);
        self::assertEqualsWithDelta(3 / 8, $inv[0][0], 1e-12);
        self::assertEqualsWithDelta(-2 / 8, $inv[0][1], 1e-12);
        self::assertNull(Optimizer::inverseSpd([[1.0, 2.0], [2.0, 1.0]]));
        $h = Optimizer::hessian(static fn (array $x): float => 2 * $x[0] ** 2 + 3 * $x[0] * $x[1] + $x[1] ** 2, [0.3, -0.2]);
        self::assertEqualsWithDelta(4.0, $h[0][0], 1e-5);
        self::assertEqualsWithDelta(3.0, $h[0][1], 1e-5);
    }

    public function testRngIsSeededAndItsDrawsHaveTheirMeans(): void
    {
        $a = new Rng(42);
        $b = new Rng(42);
        self::assertSame($a->uniform(), $b->uniform());
        $rng = new Rng(3);
        $g = 0.0;
        $beta = 0.0;
        $n = 20000;
        for ($i = 0; $i < $n; $i++) {
            $g += $rng->gamma(2.5);
            $beta += $rng->beta(2.0, 6.0);
        }
        self::assertEqualsWithDelta(2.5, $g / $n, 0.05);
        self::assertEqualsWithDelta(0.25, $beta / $n, 0.01);
    }
}
