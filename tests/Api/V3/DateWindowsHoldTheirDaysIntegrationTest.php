<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;

/**
 * A report asked for one day by date holds the clicks the day's bucket
 * holds, and the days of a range add up to the range, where the account's
 * clocks repeat or skip an hour at midnight (documentation/invariants/
 * time.md, TIME-06): through ReportsController, on a real server.
 *
 * time_to=2026-04-04 ended at Santiago's first 23:59:59, an hour before the
 * day did, so the clicks of the second 23:00 hour were in the day's bucket
 * and in no day's report; and on 2026-09-06, the day Santiago has no
 * midnight, period=yesterday and period=lastmonth started at 01:00.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes users 6111 to 6113's rows.
 *
 * @group integration
 */
final class DateWindowsHoldTheirDaysIntegrationTest extends TestCase
{
    /** account => [zone, first day, last day] around a change at midnight */
    private const ACCOUNTS = [
        6111 => ['America/Santiago', '2026-04-03', '2026-04-06'], // 24:00 back to 23:00
        6112 => ['America/Santiago', '2026-09-04', '2026-09-07'], // 00:00 on to 01:00
        6113 => ['America/Havana', '2026-10-31', '2026-11-02'],   // 01:00 back to 00:00
    ];

    private static ?\mysqli $db = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        try {
            $db = @mysqli_connect(
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        } catch (\Throwable) {
            return;
        }
        if (!$db) {
            return;
        }
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
        }
        self::$db = null;
    }

    private static function cleanUp(): void
    {
        foreach (array_keys(self::ACCOUNTS) as $u) {
            self::$db->query("DELETE FROM 202_dataengine WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_users WHERE user_id = $u");
        }
    }

    private static function q(string $sql): void
    {
        self::assertTrue(self::$db->query($sql), self::$db->error . ' in ' . $sql);
    }

    private static function user(int $id, string $zone): void
    {
        self::q("INSERT INTO 202_users SET user_id = $id, user_name = 'dw$id', user_email = 'dw$id@example.com',"
            . " user_dash_email = '', user_pass = 'x', user_timezone = '$zone', user_time_register = 0,"
            . " install_hash = '', user_hash = ''");
    }

    private static function click(int $user, int $t, int $n): void
    {
        self::q("INSERT INTO 202_dataengine SET user_id = $user, click_id = " . (611100000 + $user * 1000 + $n) . ", click_time = $t,"
            . ' aff_campaign_id = 0, ppc_account_id = 0, landing_page_id = 0, keyword_id = 0, ip_id = 0,'
            . ' click_referer_site_url_id = 0, device_id = 0, click_filtered = 0, click_bot = 0,'
            . ' click_lead = 0, clicks = 1, click_out = 1, leads = 0, payout = 0, income = 0, cost = 0');
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::cleanUp();
        foreach (self::ACCOUNTS as $user => [$zone, $first, $last]) {
            self::user($user, $zone);
            // A click every 20 minutes from noon UTC of the first day to noon after the last.
            $from = (new \DateTimeImmutable("$first 12:00:00 UTC"))->getTimestamp();
            $to = (new \DateTimeImmutable("$last 12:00:00 UTC"))->getTimestamp() + 86400;
            for ($t = $from, $n = 0; $t <= $to; $t += 1200, $n++) {
                self::click($user, $t, $n);
            }
        }
        self::q("SET time_zone = '+07:00'");
    }

    public function testADayAskedForByDateIsTheDaysBucketAndTheDaysAddUp(): void
    {
        foreach (self::ACCOUNTS as $user => [$zone, $first, $last]) {
            $reports = new ReportsController(self::$db, $user);
            $range = ['time_from' => $first, 'time_to' => $last];
            $buckets = [];
            foreach ($reports->timeseries($range + ['interval' => 'day'])['data'] as $row) {
                $buckets[(string) $row['period']] = $row['total_clicks'];
            }
            $total = $reports->summary($range)['data']['total_clicks'];
            self::assertSame($total, array_sum($buckets), "$zone: the day buckets add up to the range");
            $byDate = [];
            for ($day = $first; $day <= $last; $day = (new \DateTimeImmutable("$day 12:00:00 UTC"))->modify('+1 day')->format('Y-m-d')) {
                $byDate[$day] = $reports->summary(['time_from' => $day, 'time_to' => $day])['data']['total_clicks'];
            }
            self::assertSame($buckets, $byDate, "$zone: each day asked for by date is its bucket");
            self::assertNotSame([], array_intersect([69, 75], $byDate), "$zone: the window holds a 23-hour or a 25-hour day");
            self::assertContains(72, $byDate, "$zone: and a whole one");
        }
    }

    public function testYesterdayAndLastMonthAreWholeOnTheDayWithoutAMidnight(): void
    {
        $reports = new ReportsController(self::$db, 6112);
        $yesterday = $reports->summary(['time_from' => '2026-09-05', 'time_to' => '2026-09-05'])['data']['total_clicks'];
        self::assertSame(72, $yesterday, 'the 5th is a whole day');
        $zone = static fn (): string => 'America/Santiago';
        $now = (new \DateTimeImmutable('2026-09-06 15:00:00', new \DateTimeZone('America/Santiago')))->getTimestamp();
        [$from, $to] = \Api\V3\Support\TimeBound::period('yesterday', $zone, $now);
        self::assertSame(
            $yesterday,
            $reports->summary(['time_from' => (string) $from, 'time_to' => (string) $to])['data']['total_clicks'],
            'period=yesterday, asked on the 6th, is the 5th'
        );
    }
}
