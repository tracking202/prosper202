<?php

declare(strict_types=1);

namespace Tests\Database;

use PHPUnit\Framework\TestCase;

/**
 * A column that stores unix seconds holds every time() the code can hand
 * it: INT UNSIGNED (to 2106) or BIGINT (documentation/invariants/time.md,
 * TIME-15). A signed INT ends at 2038-01-19 03:14:07 UTC; from the next
 * second a strict server refuses the row and any other stores that second
 * for ever.
 *
 * The columns in SIGNED are that today. Widening one is a schema change, so
 * it waits for an upgrade step in a version of its own (CLAUDE.md #33); the
 * list only shrinks, and a new table cannot add to it.
 *
 * Reads the table definitions' text: a column is a unix time by its name
 * (`…_time`, `…_at`, `…_until`, `…_since`, `expires`, and the few in NAMED).
 * A time stored under another name is not seen.
 */
final class UnixTimeColumnsOutlast2038Test extends TestCase
{
    private const NAMED = ['expires', 'range_start', 'range_end', 'current_period_start', 'current_period_end', 'time_stamp'];

    /** table.column of every signed 32-bit unix time in the schema */
    private const SIGNED = [
        '202_api_keys.created_at',
        '202_auth_keys.expires',
        '202_conversion_logs.click_time',
        '202_conversion_logs.conv_time',
        '202_cronjobs.cronjob_time',
        '202_dataengine.click_time',
        '202_forecast_events.created_at',
        '202_forecast_events.updated_at',
        '202_sessions.expires',
    ];

    public function testEveryUnixTimeColumnIsUnsignedOrWide(): void
    {
        $signed = [];
        $times = 0;
        $files = glob(dirname(__DIR__, 2) . '/202-config/Database/Tables/*.php');
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            /** @var class-string $class */
            $class = 'Prosper202\\Database\\Tables\\' . basename((string) $file, '.php');
            foreach ($class::getDefinitions() as $definition) {
                foreach (explode("\n", $definition->createStatement) as $line) {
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
                    $signed[] = $definition->tableName . '.' . $column;
                }
            }
        }
        sort($signed);
        self::assertGreaterThan(200, $times, 'the table definitions were read');
        self::assertSame(self::SIGNED, $signed, 'A unix time is INT UNSIGNED or BIGINT; a column widened by an upgrade leaves the list.');
    }
}
