<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks\Rule;

use Prosper202\Benchmarks\ValueRefused;

/** A list of exactly $count values, each through $each. */
final class Series implements Rule
{
    public function __construct(public readonly int $count, public readonly Rule $each)
    {
    }

    public function bucket(mixed $figure, string $path): mixed
    {
        if (!is_array($figure) || !array_is_list($figure) || count($figure) !== $this->count) {
            throw new ValueRefused($path, 'must be a list of ' . $this->count . ' values');
        }
        $out = [];
        foreach ($figure as $i => $value) {
            $out[] = $this->each->bucket($value, $path . '.' . $i);
        }

        return $out;
    }

    public function leaves(): array
    {
        return $this->each->leaves();
    }
}
