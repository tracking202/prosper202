<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks\Rule;

use Prosper202\Benchmarks\ValueRefused;

/** A value that is one of a closed list of words, passed through unchanged. */
final class Choice implements Rule
{
    /** @param list<string> $allowed */
    public function __construct(public readonly array $allowed)
    {
        if ($allowed === []) {
            throw new \LogicException('A choice needs at least one allowed value.');
        }
    }

    public function bucket(mixed $figure, string $path): mixed
    {
        if (!is_string($figure) || !in_array($figure, $this->allowed, true)) {
            throw new ValueRefused($path, 'must be one of ' . implode(', ', $this->allowed)
                . (is_string($figure) ? '' : ' (got ' . get_debug_type($figure) . ')'));
        }

        return $figure;
    }

    public function leaves(): array
    {
        return [['choice', $this->allowed]];
    }
}
