<?php

declare(strict_types=1);

namespace Tests\Report;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\AttributionRollup;
use Prosper202\DataEngine\ReportAggregation;
use Prosper202\Report\LocalTime;
use Tests\Support\Property;
use Tests\Support\ZoneDatabase;

/**
 * LocalTime's list of a zone's offsets is the offset PHP gives, in every
 * zone an account can hold, from 1970 to the horizon the list reaches; and
 * the two shortcuts built on the list (the rollup's hours that cross a
 * date, the report engine's UTC-hour grouping) are right wherever they are
 * taken (documentation/invariants/time.md, TIME-01, TIME-03, TIME-04).
 *
 * LocalTimeEveryZoneIntegrationTest runs the SQL itself on a server.
 */
final class LocalTimeInEveryZoneTest extends TestCase
{
    /** The offset the list holds at $t: the newest entry at or before it. */
    private static function listed(array $offsets, int $t): int
    {
        $offset = $offsets[0][1];
        foreach ($offsets as [$from, $value]) {
            if ($from > $t) {
                break;
            }
            $offset = $value;
        }

        return $offset;
    }

    public function testTheListIsPhpsOffsetOnEachSideOfEveryChangeAndBetween(): void
    {
        $instants = 0;
        $zones = Property::exhaust(
            'LocalTime::offsets() holds the offset DateTimeZone::getOffset() gives',
            ZoneDatabase::zones(),
            static function (string $name) use (&$instants): void {
                $zone = new \DateTimeZone($name);
                $offsets = LocalTime::offsets($name, ZoneDatabase::NOW);
                self::assertSame(0, $offsets[0][0] <=> 0, 'the first entry holds from the start');
                $moments = [0, 1, ZoneDatabase::NOW, ZoneDatabase::HORIZON];
                foreach (ZoneDatabase::changes($zone) as $ts) {
                    array_push($moments, $ts - 1, $ts, $ts + 1);
                }
                // Between the changes PHP lists: a change PHP applies and
                // does not list would show on this grid (unless undone
                // within 3 days and an hour).
                for ($t = 0; $t <= ZoneDatabase::HORIZON; $t += 3 * 86400 + 3600) {
                    $moments[] = $t;
                }
                $previous = null;
                foreach ($offsets as [$from, $offset]) {
                    self::assertNotSame($previous, $offset, 'a change that keeps the offset is merged');
                    $previous = $offset;
                }
                foreach ($moments as $t) {
                    $instants++;
                    $php = $zone->getOffset(new \DateTimeImmutable('@' . $t));
                    if (self::listed($offsets, $t) !== $php) {
                        self::fail("$name at $t: the list says " . self::listed($offsets, $t) . ", PHP says $php");
                    }
                }
            }
        );
        self::assertGreaterThan(400, $zones);
        self::assertGreaterThan(3_000_000, $instants);
    }

    /**
     * An hour the rollup serves a day from holds one date; an hour it
     * rebuilds from the rows holds two, or a change of offset inside it.
     */
    public function testTheHoursAcrossLocalDatesAreExactlyThoseThatAre(): void
    {
        $hours = 0;
        Property::exhaust(
            'AttributionRollup::hoursAcrossLocalDates() lists every hour that is on two dates',
            ZoneDatabase::zones(),
            static function (string $name) use (&$hours): void {
                $zone = new \DateTimeZone($name);
                $changes = ZoneDatabase::changes($zone);
                $ranges = [[intdiv(ZoneDatabase::NOW, 3600) - 72, intdiv(ZoneDatabase::NOW, 3600)], [0, 48]];
                foreach ($changes as $ts) {
                    $ranges[] = [max(0, intdiv($ts, 3600) - 30), intdiv($ts, 3600) + 30];
                }
                foreach ($ranges as [$first, $last]) {
                    $listed = array_flip(AttributionRollup::hoursAcrossLocalDates($name, $first, $last, ZoneDatabase::NOW));
                    foreach (array_keys($listed) as $hour) {
                        self::assertGreaterThanOrEqual($first, $hour);
                        self::assertLessThanOrEqual($last, $hour);
                    }
                    for ($hour = $first; $hour <= $last; $hour++) {
                        $hours++;
                        $lo = $hour * 3600;
                        $at = [$lo, $lo + 3599];
                        $changeInside = false;
                        foreach ($changes as $ts) {
                            if ($ts > $lo && $ts <= $lo + 3599) {
                                array_push($at, $ts - 1, $ts);
                                $changeInside = true;
                            }
                        }
                        $dates = array_unique(array_map(static fn (int $t): string => ZoneDatabase::date($t, $zone), $at));
                        if (!isset($listed[$hour])) {
                            self::assertCount(1, $dates, "$name: hour $hour is served as one date and holds " . implode(' and ', $dates));
                        } elseif (count($dates) === 1) {
                            self::assertTrue($changeInside, "$name: hour $hour is on one date with one offset and is listed");
                        }
                    }
                }
            }
        );
        self::assertGreaterThan(1_000_000, $hours);
    }

    /**
     * Where the report engine groups rows by UTC hour before reading their
     * local hour, every second of a UTC hour is in one local hour.
     */
    public function testAUtcHourIsOneLocalHourWhereverTheEngineGroupsByIt(): void
    {
        $grouped = 0;
        $kept = 0;
        Property::exhaust(
            'ReportAggregation::byHour() groups by UTC hour only where that is one local hour',
            ZoneDatabase::zones(),
            static function (string $name) use (&$grouped, &$kept): void {
                $zone = new \DateTimeZone($name);
                $sql = ReportAggregation::byHour('WHERE 1', $name);
                if (!str_contains($sql, 'click_time DIV 3600')) {
                    $kept++;
                    self::assertStringNotContainsString('GROUP BY', $sql, 'rows are read ungrouped');

                    return;
                }
                $grouped++;
                $hourOf = static fn (int $t): string => (new \DateTimeImmutable('@' . $t))->setTimezone($zone)->format('Y-m-d H');
                $check = [intdiv(ZoneDatabase::NOW, 3600), 0];
                foreach (ZoneDatabase::changes($zone) as $ts) {
                    array_push($check, intdiv($ts, 3600) - 1, intdiv($ts, 3600), intdiv($ts, 3600) + 1);
                    self::assertSame(0, $ts % 3600, "$name changes at $ts, inside a UTC hour");
                }
                foreach ($check as $hour) {
                    self::assertSame($hourOf($hour * 3600), $hourOf($hour * 3600 + 3599), "$name, UTC hour $hour");
                    self::assertSame(0, $zone->getOffset(new \DateTimeImmutable('@' . ($hour * 3600))) % 3600, "$name, UTC hour $hour");
                }
            }
        );
        self::assertGreaterThan(100, $grouped, 'zones on whole hours are grouped');
        self::assertGreaterThan(20, $kept, 'zones off the hour are not');
    }

    /**
     * Past the horizon the list holds its last offset: the limit the class
     * states. A row dated later than two years from now in a zone with
     * daylight saving is read at the wrong offset for half of each year.
     */
    public function testTheListEndsTwoYearsOut(): void
    {
        $offsets = LocalTime::offsets('America/New_York', ZoneDatabase::NOW);
        $last = $offsets[count($offsets) - 1];
        self::assertLessThanOrEqual(ZoneDatabase::HORIZON, $last[0]);
        self::assertGreaterThan(ZoneDatabase::HORIZON - 366 * 86400, $last[0], 'changes are listed up to the horizon');
    }
}
