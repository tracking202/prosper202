<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * Tanh-sinh (double exponential) quadrature on (0, 1): the substitution
 * x = (1 + tanh(π/2 sinh t)) / 2 crowds the nodes toward both ends so fast
 * that an integrand which is infinite there (a Beta density with a shape
 * below 1) is integrated to near machine precision with a few hundred
 * nodes. x and 1 - x are each worked out directly, so neither loses its
 * digits next to the other end.
 */
final class Quadrature
{
    private const float STEP = 1 / 32;
    private const float REACH = 4.5;

    /** @var ?list<array{0: float, 1: float, 2: float}> [ln x, ln (1 - x), ln weight] */
    private static ?array $nodes = null;

    /**
     * E[f(p)] for p ~ Beta(a, b).
     *
     * @param callable(float): float $f
     */
    public static function betaExpectation(callable $f, float $a, float $b): float
    {
        if (!($a > 0) || !($b > 0)) {
            throw new \InvalidArgumentException('A Beta distribution needs a > 0 and b > 0');
        }
        $lb = Special::logBeta($a, $b);
        $sum = 0.0;
        foreach (self::nodes() as [$lx, $l1x, $lw]) {
            $logDensity = ($a - 1) * $lx + ($b - 1) * $l1x - $lb + $lw;
            if ($logDensity < -700) {
                continue;
            }
            $sum += $f(exp($lx)) * exp($logDensity);
        }

        return $sum;
    }

    /** @return list<array{0: float, 1: float, 2: float}> */
    private static function nodes(): array
    {
        if (self::$nodes !== null) {
            return self::$nodes;
        }
        $nodes = [];
        $steps = (int) round(self::REACH / self::STEP);
        for ($i = -$steps; $i <= $steps; $i++) {
            $t = $i * self::STEP;
            $u = M_PI_2 * sinh($t);
            // x = 1 / (1 + e^(-2u)), 1 - x = 1 / (1 + e^(2u)), in logs.
            $lx = -self::log1pExp(-2 * $u);
            $l1x = -self::log1pExp(2 * $u);
            // dx/dt = (π/2) cosh t / (2 cosh² u) = (π/2) cosh t · x (1 - x) · 2.
            $lw = log(self::STEP) + log(M_PI_2 * cosh($t)) + log(2.0) + $lx + $l1x;
            $nodes[] = [$lx, $l1x, $lw];
        }

        return self::$nodes = $nodes;
    }

    private static function log1pExp(float $v): float
    {
        return $v > 30 ? $v : log1p(exp($v));
    }
}
