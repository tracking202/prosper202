<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks\Rule;

use Prosper202\Benchmarks\ValueRefused;

/**
 * An exact amount, count or ratio replaced by the label of the band it falls
 * in. Bands are given by their lower bounds, inclusive, in increasing order;
 * a band reaches up to the next one's lower bound (exclusive), the last one
 * up without end. A figure below the first lower bound is refused, as is
 * anything that is not a finite number; a count must be a whole number.
 */
final class Band implements Rule
{
    public const MONEY = 'money';
    public const COUNT = 'count';
    public const RATIO = 'ratio';

    /**
     * @param array<string, int|float> $lowerBounds label => inclusive lower bound
     * @param self::MONEY|self::COUNT|self::RATIO $kind what the figure is
     */
    public function __construct(public readonly array $lowerBounds, public readonly string $kind)
    {
        $previous = null;
        foreach ($lowerBounds as $bound) {
            if ($previous !== null && !($bound > $previous)) {
                throw new \LogicException('Band lower bounds must increase.');
            }
            $previous = $bound;
        }
        if (!in_array($kind, [self::MONEY, self::COUNT, self::RATIO], true) || $lowerBounds === []) {
            throw new \LogicException('A band needs a kind and at least one band.');
        }
    }

    public function bucket(mixed $figure, string $path): mixed
    {
        if ($this->kind === self::COUNT) {
            if (!is_int($figure)) {
                throw new ValueRefused($path, 'must be a whole number (got ' . get_debug_type($figure) . ')');
            }
        } elseif (!is_int($figure) && !is_float($figure)) {
            throw new ValueRefused($path, 'must be a number (got ' . get_debug_type($figure) . ')');
        }
        if (is_float($figure) && !is_finite($figure)) {
            throw new ValueRefused($path, 'must be a finite number');
        }
        $label = null;
        foreach ($this->lowerBounds as $candidate => $lower) {
            if ($figure >= $lower) {
                $label = (string) $candidate;
            }
        }
        if ($label === null) {
            throw new ValueRefused($path, 'is below the lowest band (' . array_key_first($this->lowerBounds) . ')');
        }

        return $label;
    }

    public function leaves(): array
    {
        return [['band', ['kind' => $this->kind, 'bounds' => $this->lowerBounds]]];
    }
}
