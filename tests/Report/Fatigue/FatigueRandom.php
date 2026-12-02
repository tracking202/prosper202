<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue;

/** A seeded generator (Park and Miller's minimal standard), the same on every PHP. */
final class FatigueRandom
{
    private int $state;

    public function __construct(int $seed)
    {
        $this->state = $seed % 2147483647 ?: 1;
    }

    /** A number in [0, 1). */
    public function next(): float
    {
        $this->state = ($this->state * 48271) % 2147483647;

        return ($this->state - 1) / 2147483646;
    }
}
