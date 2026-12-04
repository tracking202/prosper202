<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks\Rule;

/** null stays null (too little data to say); anything else goes through $inner. */
final class Nullable implements Rule
{
    public function __construct(public readonly Rule $inner)
    {
    }

    public function bucket(mixed $figure, string $path): mixed
    {
        return $figure === null ? null : $this->inner->bucket($figure, $path);
    }

    public function leaves(): array
    {
        return [['null', null], ...$this->inner->leaves()];
    }
}
