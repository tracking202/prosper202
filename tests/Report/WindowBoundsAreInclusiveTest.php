<?php

declare(strict_types=1);

namespace Tests\Report;

use PHPUnit\Framework\TestCase;

/**
 * time_from and time_to are both inclusive wherever a window reaches SQL
 * (documentation/invariants/time.md, TIME-19): TimeBound makes `time_to` a
 * day's last second and `time_from` the next day's first, so a strict
 * comparison at either end drops one second's rows from a report and from
 * the next one.
 *
 * The files below are every reader TimeBound's bounds are handed to in the
 * attribution and LTV reports (AttributionController and LtvController pass
 * them to AttributionReports and, through LtvQuery, MysqlLtvRepository) and
 * the report filter. Their SQL compares a column with a bound only through
 * a `?` placeholder, so the question is asked of every placeholder in the
 * file's text: none is compared with `<` or `>`. The rollup's served hours
 * are whole hours inside the window and the rest is read with BETWEEN
 * (AttributionReports::rollupPlan(); the catalogue's argument).
 */
final class WindowBoundsAreInclusiveTest extends TestCase
{
    /** file => the fewest `>= ?` and `<= ?` it holds, so a rewrite that moves the SQL elsewhere is noticed */
    private const FILES = [
        '202-config/Attribution/AttributionReports.php' => 9,
        '202-config/Ltv/MysqlLtvRepository.php' => 3,
        'api/v3/Support/ReportFilter.php' => 1,
    ];

    public function testNoPlaceholderIsComparedStrictly(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (self::FILES as $file => $floor) {
            $text = (string) file_get_contents($root . '/' . $file);
            self::assertNotSame('', $text, $file);
            $strict = preg_match_all('/(?<![<>=!])[<>](?![<>=])\s*\?(?!php)/', $text, $m, PREG_OFFSET_CAPTURE);
            $lines = array_map(static fn (array $hit): int => substr_count(substr($text, 0, $hit[1]), "\n") + 1, $m[0]);
            self::assertSame(0, $strict, "$file compares a bound strictly on line(s) " . implode(', ', $lines));
            self::assertGreaterThanOrEqual($floor, preg_match_all('/>=\s*\?/', $text), "$file: its lower bounds were read");
            self::assertGreaterThanOrEqual($floor, preg_match_all('/<=\s*\?/', $text), "$file: its upper bounds were read");
        }
    }
}
