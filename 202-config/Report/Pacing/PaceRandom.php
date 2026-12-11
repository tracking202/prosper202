<?php

declare(strict_types=1);

namespace Prosper202\Report\Pacing;

/**
 * The pacing forecast's random numbers: a xorshift32 stream, in JavaScript's 32-bit
 * integer arithmetic, so the same seed draws the same numbers here as in the
 * JavaScript reference engine. Its middle step is JavaScript's `>>`, which shifts the
 * signed 32-bit value and so fills from the left with its sign bit.
 */
final class PaceRandom
{
    private const int MASK = 0xFFFFFFFF;

    private int $x;

    public function __construct(int $seed)
    {
        $seed &= self::MASK;
        $this->x = $seed === 0 ? 1 : $seed;
    }

    /** A number in (0, 1). */
    public function next(): float
    {
        $x = $this->x;
        $x ^= ($x << 13) & self::MASK;
        $signed = $x >= 0x80000000 ? $x - 0x100000000 : $x;
        $x = ($signed ^ ($signed >> 17)) & self::MASK;
        $x ^= ($x << 5) & self::MASK;
        $this->x = $x;

        return ($x + 0.5) / 4294967296;
    }

    /** JavaScript's Math.round: halves go up, toward positive infinity. */
    public static function round(float $value): float
    {
        $floor = floor($value);

        return $value - $floor >= 0.5 ? $floor + 1 : $floor;
    }

    /** A whole number as JavaScript's bitwise operators read it: modulo 2^32. */
    public static function uint32(float $value): int
    {
        if (!is_finite($value)) {
            return 0;
        }
        $m = fmod($value, 4294967296.0);
        if ($m < 0) {
            $m += 4294967296.0;
        }

        return (int) $m;
    }
}
