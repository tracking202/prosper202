<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks\Rule;

use Prosper202\Benchmarks\ValueRefused;

/**
 * A ratio rounded to the nearest point of a grid (step) inside a closed
 * range. A figure that rounds outside the range is refused, never clamped:
 * a value out of range means the figure is not what the definition says it
 * is.
 */
final class Grid implements Rule
{
    private readonly int $decimals;

    public function __construct(public readonly float $step, public readonly float $min, public readonly float $max)
    {
        if (!($step > 0) || !($max > $min)) {
            throw new \LogicException('A grid needs a positive step and a range.');
        }
        $decimals = 0;
        while ($decimals < 6 && abs(round($step, $decimals) - $step) > 1e-12) {
            $decimals++;
        }
        $this->decimals = $decimals;
    }

    public function bucket(mixed $figure, string $path): mixed
    {
        if (!is_int($figure) && !is_float($figure)) {
            throw new ValueRefused($path, 'must be a number (got ' . get_debug_type($figure) . ')');
        }
        $figure = (float) $figure;
        if (!is_finite($figure)) {
            throw new ValueRefused($path, 'must be a finite number');
        }
        $rounded = round(round($figure / $this->step) * $this->step, $this->decimals);
        if ($rounded == 0.0) {
            $rounded = 0.0; // never -0.0, which encodes as "-0.0"
        }
        if ($rounded < $this->min || $rounded > $this->max) {
            throw new ValueRefused($path, 'is ' . $figure . ', outside ' . $this->min . ' to ' . $this->max);
        }

        return $rounded;
    }

    /** True when $value is a point of this grid inside its range. */
    public function holds(float $value): bool
    {
        if ($value < $this->min || $value > $this->max) {
            return false;
        }
        $steps = $value / $this->step;

        return abs($steps - round($steps)) < 1e-6;
    }

    public function leaves(): array
    {
        return [['grid', ['step' => $this->step, 'min' => $this->min, 'max' => $this->max]]];
    }
}
