<?php

declare(strict_types=1);

namespace Tests\Support;

use InvalidArgumentException;

/**
 * Partitions PHPUnit's own selection without replacing discovery or splitting
 * a class. A namespace belongs to the first matching shard, everything else
 * (including new top-level namespaces) to the last one.
 */
final class UnitShards
{
    // Balanced by elapsed time in ten JUnit reports. Waste alone runs two
    // large simulations, so separate it from the rest of Report.
    private const PREFIXES = [
        ['Report\\Waste', 'Ltv', 'Click', 'Apps'],
        ['Report', 'Setup', 'User'],
        ['Api', 'Stats', 'Http', 'Attribution'],
    ];

    /** Return a PHPUnit --filter pattern for a zero-based worker. */
    public static function filter(int $index): string
    {
        if ($index < 0 || $index > count(self::PREFIXES)) {
            throw new InvalidArgumentException('Unknown PHPUnit shard');
        }

        $pattern = '~^';
        foreach (self::PREFIXES as $worker => $prefixes) {
            $names = array_map(
                static fn (string $prefix): string => preg_quote('Tests\\' . $prefix . '\\', '~'),
                $prefixes
            );
            $alternatives = implode('|', $names);
            if ($index === $worker) {
                return $pattern . '(?:' . $alternatives . ')~';
            }
            $pattern .= '(?!' . $alternatives . ')';
        }

        return $pattern . '~';
    }
}
