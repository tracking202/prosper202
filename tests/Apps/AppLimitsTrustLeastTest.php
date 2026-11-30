<?php

declare(strict_types=1);

namespace Tests\Apps;

use Api\V3\Apps\Android\ClickToInstallTime;
use Api\V3\Apps\AppLimits;
use PHPUnit\Framework\TestCase;
use Tests\Support\Property;

/**
 * A registration's limits, read from every row a grid of stored values makes
 * (documentation/invariants/schema.md, SCHEMA-14): a row reads whole or it
 * names what it could not read, and what it could not read never passes an
 * install as `ok` nor admits a request on a guessed cap.
 */
final class AppLimitsTrustLeastTest extends TestCase
{
    private const MISSING = "\0missing";

    /** @return \Generator<int, array<string, mixed>> */
    private static function rows(): \Generator
    {
        $values = [];
        foreach (AppLimits::RANGES as $column => [$min, $max]) {
            $values[$column] = [$min, $max, (string) $min, (string) $max, $min - 1, $max + 1, (string) ($max + 1), null, self::MISSING,
                '', ' ' . $min, $min . ' ', '0' . $max, (float) $min, true, '1e2'];
        }
        // Readable CTIT pairs that do not order.
        $values['ctit_min_seconds'][] = 3600;
        $values['ctit_max_seconds'][] = 60;
        $values['ctit_max_seconds'][] = 3600;
        foreach ($values['ctit_min_seconds'] as $a) {
            foreach ($values['ctit_max_seconds'] as $b) {
                foreach ($values['install_cap_per_minute'] as $c) {
                    foreach ($values['event_cap_per_minute'] as $d) {
                        $row = [];
                        foreach (['ctit_min_seconds' => $a, 'ctit_max_seconds' => $b, 'install_cap_per_minute' => $c, 'event_cap_per_minute' => $d] as $k => $v) {
                            if ($v !== self::MISSING) {
                                $row[$k] = $v;
                            }
                        }
                        yield $row;
                    }
                }
            }
        }
    }

    public function testARowReadsWholeOrNamesWhatItCouldNotRead(): void
    {
        $seconds = [PHP_INT_MIN, -121, -1, 0, 1, 59, 60, 61, 3599, 3600, 3601, 86400, 31_536_000, 31_536_001, PHP_INT_MAX];
        $whole = 0;
        $checked = Property::exhaust(
            'limits are in range and ordered when readable; an unreadable CTIT bound flags every install, an unreadable cap is null',
            self::rows(),
            static function (array $row) use ($seconds, &$whole): void {
                $limits = AppLimits::fromRow($row);
                $canonical = static function (string $column) use ($row): ?int {
                    $v = $row[$column] ?? null;
                    if (is_string($v) && (string) (int) $v === $v) {
                        $v = (int) $v;
                    }
                    [$min, $max] = AppLimits::RANGES[$column];

                    return is_int($v) && $v >= $min && $v <= $max ? $v : null;
                };
                $min = $canonical('ctit_min_seconds');
                $max = $canonical('ctit_max_seconds');
                $ctitReadable = $min !== null && $max !== null && $min < $max;
                foreach (['install_cap_per_minute' => $limits->installCapPerMinute, 'event_cap_per_minute' => $limits->eventCapPerMinute] as $column => $got) {
                    self::assertSame($canonical($column), $got);
                    self::assertSame($got === null, in_array($column, $limits->unreadable, true));
                }
                if ($ctitReadable) {
                    self::assertSame([$min, $max], [$limits->ctitMinSeconds, $limits->ctitMaxSeconds]);
                    self::assertNotContains('ctit_min_seconds', $limits->unreadable);
                    self::assertNotContains('ctit_max_seconds', $limits->unreadable);
                } else {
                    self::assertNotSame([], array_intersect(['ctit_min_seconds', 'ctit_max_seconds'], $limits->unreadable));
                }
                foreach ($seconds as $s) {
                    $flag = ClickToInstallTime::flag($s, $limits);
                    $expected = $s < $limits->ctitMinSeconds ? 'short' : ($s > $limits->ctitMaxSeconds ? 'long' : 'ok');
                    self::assertSame($expected, $flag);
                    if (!$ctitReadable && ($min === null || $max === null)) {
                        // An absent bound is the one that flags; the other, when readable, still reads.
                        self::assertTrue($min !== null || $s >= 3600 || $flag === 'short', 'an unreadable short bound flags all it can');
                        self::assertTrue($max !== null || $s <= 60 || $flag !== 'ok', 'an unreadable long bound passes nothing past its floor');
                    }
                    if ($min === null && $max === null || ($min !== null && $max !== null && $min >= $max)) {
                        self::assertNotSame('ok', $flag, 'neither bound readable: no install is ok');
                    }
                }
                $whole += (int) ($limits->unreadable === []);
            }
        );
        self::assertSame(17 * 18 * 16 * 16, $checked);
        self::assertGreaterThan(0, $whole);
    }
}
