<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * A seeded generator for the ranges' simulation draws, so the same data
 * always gives the same range: xorshift32 (Marsaglia 2003), uniform in
 * (0, 1), normals by Box-Muller, Gammas by Marsaglia and Tsang. Kept apart
 * from mt_rand(), whose state is the whole request's.
 */
final class Rng
{
    private int $state;
    private ?float $spare = null;

    public function __construct(int $seed)
    {
        $this->state = ($seed & 0xFFFFFFFF) ?: 0x9E3779B9;
    }

    public function uniform(): float
    {
        $x = $this->state;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xFFFFFFFF;
        $this->state = $x & 0xFFFFFFFF;

        return ($this->state + 0.5) / 4294967296.0;
    }

    public function normal(): float
    {
        if ($this->spare !== null) {
            $z = $this->spare;
            $this->spare = null;

            return $z;
        }
        $u = $this->uniform();
        $v = $this->uniform();
        $r = sqrt(-2 * log($u));
        $this->spare = $r * sin(2 * M_PI * $v);

        return $r * cos(2 * M_PI * $v);
    }

    /** Gamma(shape, 1). */
    public function gamma(float $shape): float
    {
        if (!($shape > 0)) {
            throw new \InvalidArgumentException('A Gamma draw needs a shape above 0');
        }
        if ($shape < 1) {
            return $this->gamma($shape + 1) * $this->uniform() ** (1 / $shape);
        }
        $d = $shape - 1 / 3;
        $c = 1 / sqrt(9 * $d);
        while (true) {
            do {
                $x = $this->normal();
                $v = 1 + $c * $x;
            } while ($v <= 0);
            $v = $v * $v * $v;
            $u = $this->uniform();
            if (log($u) < 0.5 * $x * $x + $d - $d * $v + $d * log($v)) {
                return $d * $v;
            }
        }
    }

    public function beta(float $a, float $b): float
    {
        $x = $this->gamma($a);

        return $x / ($x + $this->gamma($b));
    }

    public function poisson(float $mean): int
    {
        if ($mean > 50) {
            return max(0, (int) round($mean + sqrt($mean) * $this->normal()));
        }
        $l = exp(-$mean);
        $k = 0;
        $p = 1.0;
        do {
            $k++;
            $p *= $this->uniform();
        } while ($p > $l);

        return $k - 1;
    }
}
