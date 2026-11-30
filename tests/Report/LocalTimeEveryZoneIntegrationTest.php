<?php

declare(strict_types=1);

namespace Tests\Report;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\LocalTime;
use Tests\Support\ZoneDatabase;

/**
 * LocalTime's SQL, run on a server, gives the wall clock PHP gives in every
 * zone an account can hold: at the second before, the second of and the
 * second after every change of the zone's offset from 1970 to the horizon,
 * and so the report buckets built on it (hour, day, ISO week, month, hour of
 * day, day of week) are the account's (documentation/invariants/time.md,
 * TIME-02). LocalTimeIntegrationTest runs thirteen zones under three session
 * zones; this runs all of them under one the SQL must not read.
 *
 * Skips unless a database is reachable (P202_TEST_DB_HOST, P202_TEST_DB_PORT,
 * P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME); it creates and
 * drops a temporary table only.
 *
 * @group integration
 */
final class LocalTimeEveryZoneIntegrationTest extends TestCase
{
    private static ?\mysqli $db = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        try {
            self::$db = @mysqli_connect(
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            ) ?: null;
        } catch (\Throwable) {
            self::$db = null;
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
    }

    public function testTheSqlIsPhpsWallClockAroundEveryChangeOfEveryZone(): void
    {
        $db = self::$db;
        self::assertNotNull($db);
        self::assertTrue($db->query("SET time_zone = '-09:30'"), $db->error);
        self::assertTrue($db->query('CREATE TEMPORARY TABLE IF NOT EXISTS lt_every (t INT UNSIGNED NOT NULL)'), $db->error);
        $zones = ZoneDatabase::zones();
        $read = 0;
        foreach ($zones as $name) {
            $moments = [0, 86399, ZoneDatabase::NOW, ZoneDatabase::HORIZON];
            foreach (LocalTime::offsets($name, ZoneDatabase::NOW) as [$from]) {
                array_push($moments, $from - 1, $from, $from + 1, $from + 3599);
            }
            $moments = array_values(array_unique(array_filter($moments, static fn (int $t): bool => $t >= 0)));
            self::assertTrue($db->query('TRUNCATE TABLE lt_every'), $db->error);
            self::assertTrue($db->query('INSERT INTO lt_every (t) VALUES (' . implode('), (', $moments) . ')'), $db->error);

            $local = LocalTime::datetimeSql('m.t', $name, ZoneDatabase::NOW);
            $result = $db->query("SELECT m.t, DATE_FORMAT($local, '%Y-%m-%d %H:%i:%s') AS wall,"
                . " DATE_FORMAT($local, '%Y-%m-%d %H:00') AS hour_bucket, DATE_FORMAT($local, '%x-W%v') AS week_bucket,"
                . " DATE_FORMAT($local, '%Y-%m') AS month_bucket, HOUR($local) AS h, WEEKDAY($local) AS wd FROM lt_every m");
            self::assertNotFalse($result, "$name: " . $db->error);
            $rows = $result->fetch_all(MYSQLI_ASSOC);
            self::assertCount(count($moments), $rows, "$name: every moment read back");
            $tz = new \DateTimeZone($name);
            foreach ($rows as $row) {
                $read++;
                $php = (new \DateTimeImmutable('@' . $row['t']))->setTimezone($tz);
                $got = [$row['wall'], $row['hour_bucket'], $row['week_bucket'], $row['month_bucket'], (int) $row['h'], (int) $row['wd']];
                $want = [
                    $php->format('Y-m-d H:i:s'), $php->format('Y-m-d H:00'), $php->format('o-\WW'), $php->format('Y-m'),
                    (int) $php->format('G'), (int) $php->format('N') - 1,
                ];
                if ($got !== $want) {
                    self::fail("$name, t={$row['t']}: SQL " . json_encode($got) . ', PHP ' . json_encode($want));
                }
            }
        }
        $db->query("SET time_zone = 'SYSTEM'");
        self::assertGreaterThan(400, count($zones));
        self::assertGreaterThan(50_000, $read);
    }
}
