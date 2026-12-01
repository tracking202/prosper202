<?php

declare(strict_types=1);

namespace Tests\Database;

use PHPUnit\Framework\TestCase;

/**
 * A column that stores unix seconds holds every time() the code can hand
 * it: INT UNSIGNED (to 2106) or BIGINT (documentation/invariants/time.md,
 * TIME-15). A signed INT ends at 2038-01-19 03:14:07 UTC; from the next
 * second a strict server refuses the row and any other stores that second
 * for ever. The nine that were signed are BIGINT from 1.9.81 (the rung's
 * _upgrade_unix_time_columns_wide(), UnixTimeColumnsUpgradeIntegrationTest);
 * none is left, and a new table cannot add one.
 *
 * A TIMESTAMP column ends at the same second (TIME-21). The ones in
 * TIMESTAMPS are that today, a decision for the owner; the list only shrinks.
 *
 * Reads the table definitions' text: a column is a unix time by its name
 * (`…_time`, `…_at`, `…_until`, `…_since`, `expires`, and the few in NAMED).
 * A time stored under another name is not seen; every signed integer column
 * in the schema was read by hand when this list was emptied.
 */
final class UnixTimeColumnsOutlast2038Test extends TestCase
{
    private const NAMED = ['expires', 'range_start', 'range_end', 'current_period_start', 'current_period_end', 'time_stamp'];

    /** table.column of every TIMESTAMP in the schema */
    private const TIMESTAMPS = [
        '202_messaging_attributes.updated_at',
        '202_messaging_events.occurred_at',
        '202_messaging_sync.last_success',
        '202_messaging_sync.last_sync',
    ];

    /** @return iterable<array{string, string}> table name and each line of its definition */
    private static function lines(): iterable
    {
        $files = glob(dirname(__DIR__, 2) . '/202-config/Database/Tables/*.php');
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            /** @var class-string $class */
            $class = 'Prosper202\\Database\\Tables\\' . basename((string) $file, '.php');
            foreach ($class::getDefinitions() as $definition) {
                foreach (explode("\n", $definition->createStatement) as $line) {
                    yield [$definition->tableName, $line];
                }
            }
        }
    }

    public function testEveryUnixTimeColumnIsUnsignedOrWide(): void
    {
        $signed = [];
        $times = 0;
        foreach (self::lines() as [$table, $line]) {
            if (preg_match('/^\s*`?(\w+)`?\s+(tinyint|smallint|mediumint|int|bigint)\b(?:\(\d+\))?(\s+unsigned)?/i', $line, $m) !== 1) {
                continue;
            }
            $column = strtolower($m[1]);
            if (preg_match('/_(time|at|until|since)$/D', $column) !== 1 && !in_array($column, self::NAMED, true)) {
                continue;
            }
            $times++;
            $type = strtolower($m[2]);
            if ($type === 'bigint' || ($type === 'int' && isset($m[3]))) {
                continue;
            }
            $signed[] = $table . '.' . $column;
        }
        sort($signed);
        self::assertGreaterThan(200, $times, 'the table definitions were read');
        self::assertSame([], $signed, 'A unix time is INT UNSIGNED or BIGINT.');
    }

    public function testTheTimestampColumnsAreTheOnesListed(): void
    {
        $found = [];
        foreach (self::lines() as [$table, $line]) {
            if (preg_match('/^\s*`?(\w+)`?\s+timestamp\b/i', $line, $m) === 1) {
                $found[] = $table . '.' . strtolower($m[1]);
            }
        }
        sort($found);
        self::assertSame(self::TIMESTAMPS, $found, 'A TIMESTAMP ends at 2038-01-19 03:14:07 UTC (TIME-21); the list only shrinks.');
    }
}
