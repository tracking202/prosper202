<?php

declare(strict_types=1);

namespace Tests\Database;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Schema\PartitionStrategy;
use Tests\Support\Property;
use Tests\Support\ZoneDatabase;

/**
 * Every click_time is in exactly one partition of 202_clicks and
 * 202_dataengine (documentation/invariants/time.md, TIME-14).
 *
 * MySQL's RANGE partitions hold [previous bound, bound), the first holds
 * everything below its bound and a MAXVALUE one everything from the last
 * bound up, so the claim is that the bounds PartitionStrategy::byTime()
 * writes rise strictly (MySQL refuses the statement otherwise, and the
 * installer logs that and leaves the table unpartitioned) and end in
 * MAXVALUE. The bounds are stepped with strtotime('+1 week') in PHP's zone,
 * so the step is a week give or take the zone's change; run here in every
 * zone, from 24 install times across four days, over the three years of
 * weekly bounds each writes.
 */
final class TimePartitionsCoverEveryInstantTest extends TestCase
{
    private string $zone;

    protected function setUp(): void
    {
        $this->zone = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zone);
    }

    public function testTheBoundsRiseStrictlyAndEndInMaxvalueInEveryZone(): void
    {
        $statements = 0;
        Property::exhaust(
            'byTime() partitions the whole of time',
            ZoneDatabase::zones(),
            static function (string $name) use (&$statements): void {
                date_default_timezone_set($name);
                // Installs at every hour of the day on two weekdays, so a
                // weekly step lands on each hour a zone's clocks change at.
                $starts = [];
                for ($hour = 0; $hour < 48; $hour += 4) {
                    $starts[] = ZoneDatabase::NOW + $hour * 3600 + 1;
                    $starts[] = ZoneDatabase::NOW + ($hour + 90) * 3600;
                }
                foreach ($starts as $start) {
                    $statements++;
                    $sql = PartitionStrategy::byTime('202_clicks', 'click_time', $start);
                    self::assertSame(1, preg_match('/^\/\*!50100 ALTER TABLE `202_clicks` PARTITION BY RANGE \(click_time\) \((.*)\) \*\/$/D', $sql, $m), $sql);
                    $parts = explode(',', $m[1]);
                    $last = array_pop($parts);
                    self::assertSame('PARTITION p' . count($parts) . ' VALUES LESS THAN MAXVALUE ENGINE = InnoDB', $last);
                    self::assertGreaterThanOrEqual(156, count($parts), 'three years of weeks');
                    $previous = null;
                    foreach ($parts as $i => $part) {
                        if (preg_match('/^PARTITION p' . $i . ' VALUES LESS THAN \((\d+)\) ENGINE = InnoDB$/D', $part, $b) !== 1) {
                            self::fail("$name from $start: partition $i reads $part");
                        }
                        $bound = (int) $b[1];
                        $step = $previous === null ? 1 : $bound - $previous;
                        if ($previous === null && $bound !== $start) {
                            self::fail("$name from $start: the first partition ends at $bound, not at the install");
                        }
                        if ($step <= 0 || $step > 8 * 86400 || $bound > 4_294_967_295) {
                            self::fail("$name from $start: bound $i is $bound after $previous");
                        }
                        $previous = $bound;
                    }
                }
            }
        );
        self::assertGreaterThan(9_000, $statements);
    }
}
