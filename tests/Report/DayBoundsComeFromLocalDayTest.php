<?php

declare(strict_types=1);

namespace Tests\Report;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * No source computes where a day starts or ends from the wall clock: that
 * is Prosper202\Report\LocalDay's (documentation/invariants/time.md,
 * TIME-05). 00:00:00 does not happen on the day a zone's clocks go forward
 * at midnight and happens twice where they go back to it, 23:59:59 happens
 * twice where they go back across it, and mktime() and DateTime do not pick
 * the same one.
 *
 * Refused, in every PHP source but the tests:
 *
 * - mktime() whose hour, minute and second are the literals 0, 0, 0 or
 *   23, 59, 59 (gmmktime() has no zone and passes);
 * - ->setTime() whose hour is the literal 0;
 * - strtotime(), ->modify(), date_create*() and new DateTime*() given a
 *   literal naming a day's edge (midnight, today, yesterday, tomorrow);
 * - a string holding 23:59:59, or 00:00:00 after a date or a space.
 *
 * What this cannot see: an hour passed in a variable, a format string
 * assembled from parts, and day arithmetic in seconds (a day is not 86400
 * seconds; `- 86400` from a day's start is not the day before's).
 */
final class DayBoundsComeFromLocalDayTest extends TestCase
{
    /** file => why its wall-clock literal is not a day's bound */
    private const ALLOWED = [
        '202-config/Report/LocalTime.php' => "the DATETIME the SQL counts seconds from, read in no zone",
        '202-config/Messaging/ApiUsage.class.php' => "a DATETIME string compared with a stored one, in PHP's zone on both sides; once a day, nothing is counted from it",
        '202-account/administration.php' => 'a formatted time compared with 00:00:00 to choose a label',
    ];

    public function testNoSourceReadsADaysEdgeOffTheWallClock(): void
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $file => $source) {
            foreach (self::edges($source) as $line => $what) {
                $found[$file][] = "$file:$line $what";
            }
        }
        foreach (self::ALLOWED as $file => $why) {
            self::assertArrayHasKey($file, $found, "$file is listed ($why) and reads no day's edge: drop it from the list");
            unset($found[$file]);
        }
        self::assertSame([], array_merge(...array_values($found)), "Ask Prosper202\\Report\\LocalDay where a day starts and ends.");
    }

    public function testTheScanSeesEachShape(): void
    {
        $shapes = [
            '$a = mktime(0, 0, 0, $m, $d, $y);' => 1,
            '$a = \mktime( 23 , 59 , 59 , $m, $d, $y);' => 1,
            '$a = MKTIME(0,0,0);' => 1,
            '$a = $t->setTime(0, 0);' => 1,
            '$a = $t?->setTime(0, 0, 0);' => 1,
            '$a = strtotime("today");' => 1,
            "\$a = strtotime('yesterday midnight', \$now);" => 1,
            "\$a = \$t->modify('midnight');" => 1,
            "\$a = new \\DateTimeImmutable('tomorrow', \$tz);" => 1,
            "\$a = date_create('today');" => 1,
            "\$a = new DateTime(\"\$day 23:59:59\", \$tz);" => 1,
            "\$a = \$day . ' 00:00:00';" => 1,
            "\$a = date('Y-m-d 00:00:00');" => 1,
            // Not a day's edge.
            '$a = mktime(12, 0, 0, $m, $d, $y);' => 0,
            '$a = gmmktime(0, 0, 0, $m, $d, $y);' => 0,
            '$a = $t->setTime($hour, 0);' => 0,
            '$a = $t->setTime(12, 0);' => 0,
            "\$a = \$t->modify('-1 day');" => 0,
            "\$a = strtotime('+1 week', \$t);" => 0,
            "\$a = \$t->format('H:i:s');" => 0,
            "\$a = 'today';" => 0,
            '$a = $this->mktime(0, 0, 0);' => 0,
            '$a = "10:00:00";' => 0,
        ];
        foreach ($shapes as $code => $expected) {
            self::assertCount($expected, self::edges("<?php\n$code\n"), $code);
        }
    }

    /** @return array<int, string> line => what was found */
    private static function edges(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $text = static fn (int $i): string => isset($tokens[$i]) ? (is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i]) : '';
        $found = [];
        $line = 1;
        foreach ($tokens as $i => $token) {
            if (!is_array($token)) {
                continue;
            }
            [$id, $value, $line] = $token;
            if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) {
                if (preg_match('/23:59:59|(?:^[\'"]?|[ dTt-])00:00:00/', $value) === 1) {
                    $found[$line] = 'a wall-clock day edge in a string: ' . trim($value);
                }
            }
            $name = strtolower(ltrim($value, '\\'));
            $called = in_array($id, [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED], true) && $text($i + 1) === '(';
            if (!$called) {
                continue;
            }
            $before = $text($i - 1);
            $method = in_array($before, ['->', '?->', '::'], true);
            $literals = [$text($i + 2), $text($i + 4), $text($i + 6)];
            if ($name === 'mktime' && !$method && $before !== 'function'
                && in_array($literals, [['0', '0', '0'], ['23', '59', '59']], true)) {
                $found[$line] = 'mktime(' . implode(', ', $literals) . ', ...)';
            }
            if ($name === 'settime' && $method && $text($i + 2) === '0') {
                $found[$line] = '->setTime(0, ...)';
            }
            $takesWords = (!$method && in_array($name, ['strtotime', 'date_create', 'date_create_immutable'], true))
                || ($method && $name === 'modify')
                || ($before === 'new' && in_array($name, ['datetime', 'datetimeimmutable'], true));
            if ($takesWords && preg_match('/^[\'"][^\'"$]*\b(midnight|today|yesterday|tomorrow)\b/i', $text($i + 2)) === 1) {
                $found[$line] = "$name(" . $text($i + 2) . ')';
            }
        }

        return $found;
    }
}
