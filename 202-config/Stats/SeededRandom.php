<?php

declare(strict_types=1);

namespace Prosper202\Stats;

/**
 * A seeded random stream (xorshift32), and the normal, gamma and beta draws
 * a Monte Carlo needs: the same seed gives the same draws, so the same
 * numbers always give the same answer, on every request and on the advent
 * calendar's door 2, whose stream and samplers these are, step for step.
 */
final class SeededRandom
{
    private int $state;

    public function __construct(int $seed)
    {
        $seed &= 0xFFFFFFFF;
        $this->state = $seed === 0 ? 1 : $seed;
    }

    /**
     * A 32-bit seed from a list of whole numbers: FNV's offset basis, then
     * h * 31 + value for each, kept to 32 bits.
     *
     * @param list<int> $values
     */
    public static function seedFrom(array $values): int
    {
        $h = 2166136261;
        foreach ($values as $value) {
            $h = ($h * 31 + $value) & 0xFFFFFFFF;
        }

        return $h;
    }

    /** A uniform draw in [0, 1). */
    public function uniform(): float
    {
        $s = $this->state;
        $s = ($s ^ ($s << 13)) & 0xFFFFFFFF;
        $s ^= $s >> 17;
        $s = ($s ^ ($s << 5)) & 0xFFFFFFFF;
        $this->state = $s;

        return $s / 4294967296;
    }

    /** A standard normal draw (Box-Muller, one value per pair). */
    public function normal(): float
    {
        do {
            $a = $this->uniform();
        } while ($a <= 1e-12);
        $b = $this->uniform();

        return sqrt(-2 * log($a)) * cos(2 * M_PI * $b);
    }

    /** A Gamma(k, 1) draw (Marsaglia-Tsang). */
    public function gamma(float $k): float
    {
        if ($k < 1) {
            return $this->gamma($k + 1) * pow($this->uniform(), 1 / $k);
        }
        $d = $k - 1 / 3;
        $c = 1 / sqrt(9 * $d);
        for (;;) {
            do {
                $x = $this->normal();
                $v = 1 + $c * $x;
            } while ($v <= 0);
            $v = $v * $v * $v;
            $w = $this->uniform();
            if ($w < 1 - 0.0331 * $x * $x * $x * $x || log($w) < 0.5 * $x * $x + $d * (1 - $v + log($v))) {
                return $d * $v;
            }
        }
    }

    /** A Beta(a, b) draw; past 2,000 on both sides, its normal approximation. */
    public function beta(float $a, float $b): float
    {
        if ($a > 2000 && $b > 2000) {
            $m = $a / ($a + $b);
            $sd = sqrt($a * $b / (($a + $b) * ($a + $b) * ($a + $b + 1)));

            return $m + $sd * $this->normal();
        }
        $x = $this->gamma($a);
        $y = $this->gamma($b);

        return $x / ($x + $y);
    }
}
