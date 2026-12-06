<?php

declare(strict_types=1);

namespace Prosper202\Report\ChannelMix;

/**
 * The channel mix model's random numbers: a xorshift32 stream in JavaScript's
 * 32-bit integer arithmetic, so a seed draws the same numbers on every
 * server and the same answer comes back for the same weeks. Its middle step
 * shifts the signed 32-bit value, filling from the left with its sign bit.
 */
final class MixRandom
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
}
