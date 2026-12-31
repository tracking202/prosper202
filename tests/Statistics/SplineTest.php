<?php

declare(strict_types=1);

namespace Tests\Statistics;

use PHPUnit\Framework\TestCase;
use Prosper202\Statistics\Dense;
use Prosper202\Statistics\Spline;

/** The spline basis and the dense algebra under RatePrior's fit. */
final class SplineTest extends TestCase
{
    public function testCholeskyFactorsAndSolves(): void
    {
        $a = [[4.0, 2.0, 0.6], [2.0, 5.0, 1.5], [0.6, 1.5, 3.0]];
        $l = Dense::cholesky($a);
        self::assertNotNull($l);
        foreach ($a as $i => $row) {
            foreach ($row as $j => $v) {
                $s = 0.0;
                for ($k = 0; $k < 3; $k++) {
                    $s += $l[$i][$k] * $l[$j][$k];
                }
                self::assertEqualsWithDelta($v, $s, 1e-12, "L Lᵀ at $i, $j");
            }
        }
        $b = [1.0, -2.0, 0.5];
        $x = Dense::solveUpper($l, Dense::solveLower($l, $b));
        foreach ($a as $i => $row) {
            self::assertEqualsWithDelta($b[$i], $row[0] * $x[0] + $row[1] * $x[1] + $row[2] * $x[2], 1e-12);
        }
        self::assertEqualsWithDelta(0.5 * log(4.0 * (5.0 * 3.0 - 2.25) - 2.0 * (6.0 - 0.9) + 0.6 * (3.0 - 3.0)), Dense::halfLogDet($l), 1e-12);
        self::assertNull(Dense::cholesky([[1.0, 2.0], [2.0, 1.0]]));
    }

    /** Cubic B-splines on equal knots sum to one and reproduce any quadratic exactly. */
    public function testTheBasisReproducesAQuadratic(): void
    {
        $grid = [];
        for ($k = 0; $k <= 50; $k++) {
            $grid[] = -8.6 + 0.15 * $k;
        }
        $basis = Spline::basis($grid, 30);
        self::assertSame(33, $basis->size);
        foreach ($basis->curve(array_fill(0, 33, 1.0)) as $v) {
            self::assertEqualsWithDelta(1.0, $v, 1e-12);
        }
        $f = array_map(static fn (float $t): float => -0.5 * (($t + 3.9) / 2.0) ** 2 + 0.3 * $t, $grid);
        foreach ($basis->curve($basis->fit($f)) as $k => $v) {
            self::assertEqualsWithDelta($f[$k], $v, 1e-7, "at {$grid[$k]}");
        }
    }

    /** The third-difference penalty costs nothing for a quadratic: a log-normal is free. */
    public function testTheThirdDifferencePenaltyLeavesQuadraticsFree(): void
    {
        $p = Spline::differencePenalty(12, 3);
        foreach ([static fn (int $j): float => 1.0, static fn (int $j): float => $j, static fn (int $j): float => $j * $j, static fn (int $j): float => $j ** 3] as $n => $f) {
            $c = array_map($f, range(0, 11));
            $q = 0.0;
            foreach ($p as $a => $row) {
                foreach ($row as $b => $v) {
                    $q += $c[$a] * $v * $c[$b];
                }
            }
            if ($n < 3) {
                self::assertEqualsWithDelta(0.0, $q, 1e-9);
            } else {
                self::assertEqualsWithDelta(9 * 36.0, $q, 1e-9, 'a cubic has third difference 6 at each of 9 places');
            }
        }
    }

    public function testTheLogDensityIsNormalized(): void
    {
        $grid = range(0.0, 5.0, 0.25);
        $basis = Spline::basis($grid, 5);
        $c = [0.3, -1.0, 2.0, 0.5, -0.2, 1.1, 0.0, 4.0];
        self::assertEqualsWithDelta(1.0, array_sum($basis->density($c)), 1e-12);
        $log = $basis->logDensity($c);
        $curve = $basis->curve($c);
        self::assertEqualsWithDelta($curve[3] - $curve[7], $log[3] - $log[7], 1e-12);
    }
}
