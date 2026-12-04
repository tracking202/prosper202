<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks\Rule;

/** null becomes the label $none (a band meaning "not measured"); anything else goes through $inner. */
final class NullAs implements Rule
{
    public function __construct(public readonly string $none, public readonly Rule $inner)
    {
    }

    public function bucket(mixed $figure, string $path): mixed
    {
        return $figure === null ? $this->none : $this->inner->bucket($figure, $path);
    }

    public function leaves(): array
    {
        return [['choice', [$this->none]], ...$this->inner->leaves()];
    }
}
