<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks\Rule;

use Prosper202\Benchmarks\ValueRefused;

/**
 * How one provider figure becomes one payload value. Every rule either
 * answers a value from a closed set (a band label, a choice), a number on a
 * grid inside a range, or null where the rule allows it, or throws
 * ValueRefused naming $path.
 */
interface Rule
{
    /** @throws ValueRefused */
    public function bucket(mixed $figure, string $path): mixed;

    /**
     * What a value of this rule can be, for the never-sent test and the page:
     * a list of [kind, detail] leaves, kind one of choice|band|grid|null.
     *
     * @return list<array{0: string, 1: mixed}>
     */
    public function leaves(): array;
}
