<?php

declare(strict_types=1);

namespace Tests\Database;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickId;
use Prosper202\Database\Connection;
use Prosper202\Database\PartitionInstaller;
use Prosper202\Database\PartitionMaintenance;
use Prosper202\Database\Schema\PartitionStrategy;
use Tests\Support\FreedLock;

/**
 * PartitionMaintenance on a real server, on tables partitioned as installs
 * made before 1.9.80 are: 100 by id, or 3 years of weeks. Each test makes its
 * own layout on the emptied tables; the last leaves them whole.
 *
 * @group integration
 */
final class PartitionMaintenanceIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const NOW = 1_790_000_000;
    private const WEEK = 604800;
    private const BY_ID = '202_tracking_c1';
    private const BY_WEEK = '202_dataengine';
    private const BY_CLICK = '202_clicks_site';
    private const TABLES = [self::BY_ID, self::BY_WEEK, '202_clicks', self::BY_CLICK];

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::whole();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::whole();
        }
    }

    private static function whole(): void
    {
        foreach (self::TABLES as $table) {
            self::q("TRUNCATE TABLE `$table`");
            if (self::layout($table) !== []) {
                self::q("ALTER TABLE `$table` REMOVE PARTITIONING");
            }
        }
        self::q("DELETE FROM 202_alert_state WHERE user_id = 0 AND alert_kind LIKE 'partitions%'");
    }

    /** @return array<string, string> the partitions in order: name => upper bound */
    private static function layout(string $table): array
    {
        $result = self::$db->query('SELECT PARTITION_NAME, PARTITION_DESCRIPTION'
            . ' FROM INFORMATION_SCHEMA.PARTITIONS'
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND PARTITION_NAME IS NOT NULL"
            . ' ORDER BY PARTITION_ORDINAL_POSITION');
        self::assertInstanceOf(\mysqli_result::class, $result);

        return array_column($result->fetch_all(), 1, 0);
    }

    /** @param array<string, int|string> $bounds */
    private static function partition(string $table, string $column, array $bounds): void
    {
        $parts = [];
        foreach ($bounds as $name => $below) {
            $parts[] = "PARTITION `$name` VALUES LESS THAN " . ($below === 'MAXVALUE' ? $below : "($below)");
        }
        self::q("ALTER TABLE `$table` PARTITION BY RANGE (`$column`) (" . implode(', ', $parts) . ')');
    }

    private static function byId(string $table = self::BY_ID, string $column = 'c1_id'): void
    {
        $bounds = [];
        for ($i = 1; $i <= 100; $i++) {
            $bounds["p$i"] = $i * 500000;
        }
        self::partition($table, $column, $bounds + ['p101' => 'MAXVALUE']);
    }

    private static function site(int ...$clickIds): void
    {
        foreach ($clickIds as $id) {
            self::q('INSERT INTO ' . self::BY_CLICK . ' (click_id, click_referer_site_url_id,'
                . ' click_landing_site_url_id, click_outbound_site_url_id, click_cloaking_site_url_id,'
                . " click_redirect_site_url_id) VALUES ($id, 0, 0, 0, 0, 0)");
        }
    }

    /** @param int $from the first bound, in weeks from NOW */
    private static function byWeek(string $table, int $from, int $to): void
    {
        $bounds = [];
        for ($i = $from; $i <= $to; $i++) {
            $bounds['p' . ($i - $from)] = self::NOW + $i * self::WEEK;
        }
        self::partition($table, 'click_time', $bounds + ['last' => 'MAXVALUE']);
    }

    private static function ids(int ...$ids): void
    {
        foreach ($ids as $id) {
            self::q('INSERT INTO `' . self::BY_ID . "` (c1_id, c1) VALUES ($id, 'v$id')");
        }
    }

    private static function clicks(int $count, int $time): void
    {
        self::row('202_clicks', [
            'click_id' => 1, 'user_id' => 1, 'aff_campaign_id' => 0, 'ppc_account_id' => 0, 'landing_page_id' => 0,
            'click_cpc' => 0, 'click_payout' => 0, 'click_time' => $time,
        ]);
        for ($have = 1; $have < $count; $have *= 2) {
            self::q("INSERT INTO 202_clicks (click_id, user_id, aff_campaign_id, ppc_account_id, landing_page_id,"
                . " click_cpc, click_payout, click_time)"
                . " SELECT click_id + $have, 1, 0, 0, 0, 0, 0, click_time FROM 202_clicks"
                . ' LIMIT ' . min($have, $count - $have));
        }
        self::assertSame($count, self::rowsIn('202_clicks'));
    }

    private static function rowsIn(string $table, string $partition = ''): int
    {
        return (int) self::$db->query("SELECT COUNT(*) FROM `$table`$partition")->fetch_row()[0];
    }

    /** @return array{changed: array<string, array{int, int}>, stopped: ?string, failed: array<string, string>} */
    private static function keep(int $now = self::NOW, float $seconds = 60, float $slow = INF): array
    {
        $report = (new PartitionMaintenance(new Connection(self::$db), $now, $slow))
            ->runExclusive(microtime(true) + $seconds);
        self::assertNotNull($report);

        return $report;
    }

    /** What $run writes to the server's log. */
    private static function logged(callable $run): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'p202log');
        $saved = ini_set('error_log', $file);
        try {
            $run();

            return (string) file_get_contents($file);
        } finally {
            ini_set('error_log', (string) $saved);
            unlink($file);
        }
    }

    public function testATableByIdKeepsTheRowsPartitionsAndOneMore(): void
    {
        self::byId();
        self::ids(1, 700000, 1200000);

        self::assertSame(
            ['changed' => [self::BY_ID => [101, 4]], 'stopped' => null, 'failed' => []],
            self::keep()
        );
        self::assertSame(
            ['p1' => '500000', 'p2' => '1000000', 'p3' => '1500000', 'p101' => 'MAXVALUE'],
            self::layout(self::BY_ID)
        );
        self::assertSame(3, self::rowsIn(self::BY_ID));
        self::ids(1500000, 60000000);
        self::assertSame(2, self::rowsIn(self::BY_ID, ' PARTITION (p101)'));

        self::assertSame([], self::keep()['changed'], 'a second run finds nothing to do');
    }

    public function testAnEmptyTableByIdKeepsOnePartition(): void
    {
        self::byId();
        self::assertSame([self::BY_ID => [101, 1]], self::keep()['changed']);
        self::assertSame(['p101' => 'MAXVALUE'], self::layout(self::BY_ID));
        self::assertSame([], self::keep()['changed']);
    }

    public function testTheEmptyPartitionsBeforeOneWithRowsBecomeOne(): void
    {
        self::byId();
        self::ids(49000000);
        self::assertSame([self::BY_ID => [101, 4]], self::keep()['changed'], 'the longest run first');
        self::assertSame([self::BY_ID => [4, 3]], self::keep()['changed']);
        self::assertSame(['p98' => '49000000', 'p99' => '49500000', 'p101' => 'MAXVALUE'], self::layout(self::BY_ID));
        self::assertSame(1, self::rowsIn(self::BY_ID, ' PARTITION (p99)'));
        self::assertSame([], self::keep()['changed']);
    }

    /** An edge that sent clicks before the first run: its ids are in the last partition, and 98 empty ones before it. */
    public function testAnEdgesClicksDoNotKeepTheEmptyPartitionsBeforeThem(): void
    {
        self::byId(self::BY_CLICK, 'click_id');
        self::site(1, 700000, ClickId::EDGE_FIRST, ClickId::EDGE_FALLBACK_FIRST);

        self::assertSame([self::BY_CLICK => [101, 4]], self::keep()['changed']);
        self::assertSame(
            ['p1' => '500000', 'p2' => '1000000', 'p100' => '50000000', 'p101' => 'MAXVALUE'],
            self::layout(self::BY_CLICK)
        );
        self::site(1000000, ClickId::EDGE_FIRST + 1);
        self::assertSame(1, self::rowsIn(self::BY_CLICK, ' PARTITION (p100)'));
        self::assertSame(3, self::rowsIn(self::BY_CLICK, ' PARTITION (p101)'));
        self::assertSame(6, self::rowsIn(self::BY_CLICK));
        self::assertSame([], self::keep()['changed']);
    }

    /** As an unreleased build of 1.9.80 cut the click tables: p101 to the edge's first id, then 22 of the edge's. */
    public function testTheEdgesOwnPartitionsAreFoldedToo(): void
    {
        $edge = ['p101' => 10_000_000_000];
        for ($i = 1; $i <= 20; $i++) {
            $edge["e$i"] = 10_000_000_000 + $i * 2_500_000;
        }
        $edge += ['e21' => 90_000_000_000, 'emax' => 'MAXVALUE'];
        $bounds = [];
        for ($i = 1; $i <= 100; $i++) {
            $bounds["p$i"] = $i * 500000;
        }
        self::partition(self::BY_CLICK, 'click_id', $bounds + $edge);
        self::site(1, ClickId::EDGE_FIRST + 7);

        self::assertSame([self::BY_CLICK => [123, 24]], self::keep()['changed']);
        self::assertSame([self::BY_CLICK => [24, 4]], self::keep()['changed']);
        self::assertSame(
            ['p1' => '500000', 'p101' => '10000000000', 'e1' => '10002500000', 'emax' => 'MAXVALUE'],
            self::layout(self::BY_CLICK)
        );
        self::site(500000, ClickId::EDGE_FALLBACK_FIRST);
        self::assertSame(1, self::rowsIn(self::BY_CLICK, ' PARTITION (p101)'));
        self::assertSame(1, self::rowsIn(self::BY_CLICK, ' PARTITION (e1)'));
        self::assertSame(1, self::rowsIn(self::BY_CLICK, ' PARTITION (emax)'));
        self::assertSame(4, self::rowsIn(self::BY_CLICK));
        self::assertSame([], self::keep()['changed']);

        // No edge: nothing in them.
        self::q('DELETE FROM ' . self::BY_CLICK);
        self::q('ALTER TABLE ' . self::BY_CLICK . ' REMOVE PARTITIONING');
        self::partition(self::BY_CLICK, 'click_id', $bounds + $edge);
        self::assertSame([self::BY_CLICK => [123, 1]], self::keep()['changed']);
        self::assertSame(['emax' => 'MAXVALUE'], self::layout(self::BY_CLICK));
    }

    public function testThreeYearsOfWeeksBecomeEight(): void
    {
        self::byWeek(self::BY_WEEK, -2, 150);
        self::byWeek('202_clicks', -2, 150);
        self::clicks(5, self::NOW - 10);

        self::assertSame(['202_clicks' => [154, 12], self::BY_WEEK => [154, 12]], self::keep()['changed']);
        foreach (['202_clicks', self::BY_WEEK] as $table) {
            $layout = self::layout($table);
            self::assertSame('MAXVALUE', $layout['last']);
            self::assertSame((string) (self::NOW + 8 * self::WEEK), array_values($layout)[10]);
        }
        self::assertSame(5, self::rowsIn('202_clicks', ' PARTITION (p2)'));
        self::assertSame([], self::keep()['changed']);
        self::assertSame([], self::keep(self::NOW + 4 * self::WEEK)['changed'], 'four weeks are still left');
    }

    public function testWeeksAreAddedBeforeTheyRunOut(): void
    {
        self::byWeek('202_clicks', 0, 8);
        $later = self::NOW + 5 * self::WEEK;

        self::assertSame(['202_clicks' => [10, 15]], self::keep($later)['changed']);
        $bounds = array_values(self::layout('202_clicks'));
        self::assertSame((string) (self::NOW + 9 * self::WEEK), $bounds[9]);
        self::assertSame((string) (self::NOW + 13 * self::WEEK), $bounds[13]);
        self::assertSame('MAXVALUE', $bounds[14]);
        self::assertSame([], self::keep($later)['changed']);
    }

    /** @return iterable<string, array{string}> */
    public static function oldWeeks(): iterable
    {
        yield 'one week' => ['p0'];
        yield 'several weeks' => ['p0, p1, p2'];
    }

    /** @dataProvider oldWeeks */
    public function testWeeksContinueAfterTheOldestAreDropped(string $dropped): void
    {
        self::q(PartitionStrategy::byTime('202_clicks', 'click_time', self::NOW));
        self::q("ALTER TABLE 202_clicks DROP PARTITION $dropped");
        $before = self::layout('202_clicks');
        $end = (int) $before['p8'];
        $now = $end - 2 * self::WEEK;
        self::clicks(2, $now);

        self::assertSame(['202_clicks' => [count($before), count($before) + 6]], self::keep($now)['changed']);
        $after = self::layout('202_clicks');
        self::assertSame($before, array_intersect_key($after, $before));
        self::assertSame((string) ($now + 8 * self::WEEK), array_values($after)[count($after) - 2]);
        self::assertSame([], self::keep($now)['changed']);

        self::row('202_clicks', [
            'click_id' => 3, 'user_id' => 1, 'aff_campaign_id' => 0, 'ppc_account_id' => 0, 'landing_page_id' => 0,
            'click_cpc' => 0, 'click_payout' => 0, 'click_time' => $end,
        ]);
        $week = 'w' . gmdate('Ymd', $end + self::WEEK);
        self::assertSame(1, self::rowsIn('202_clicks', " PARTITION ($week)"));
        self::assertSame(0, self::rowsIn('202_clicks', ' PARTITION (p9)'));
        self::assertSame(['202_clicks'], array_keys(self::keep($now + 5 * self::WEEK)['changed']));
        self::assertSame(3, self::rowsIn('202_clicks'));
    }

    /** The old three-year install ends at p157. Eventually only weeks made by cron remain. */
    public function testTheLastInstallerWeeksCanGiveWayToCronWeeks(): void
    {
        self::partition(self::BY_WEEK, 'click_time', [
            'p156' => self::NOW - self::WEEK,
            'p157' => self::NOW,
            'p158' => 'MAXVALUE',
        ]);
        self::assertSame([self::BY_WEEK => [3, 11]], self::keep()['changed']);
        self::q('ALTER TABLE 202_dataengine DROP PARTITION p156, p157');
        self::assertSame([self::BY_WEEK => [9, 14]], self::keep(self::NOW + 5 * self::WEEK)['changed']);
        self::assertSame('MAXVALUE', self::layout(self::BY_WEEK)['p158']);
    }

    /** The cron did not run for months: the clicks since are in the last partition, and one is enough to leave it. */
    public function testALastPartitionHoldingClicksIsLeftAndTheOwnerIsToldOnce(): void
    {
        self::byWeek('202_clicks', 0, 8);
        self::byId();
        $later = self::NOW + 20 * self::WEEK;
        self::clicks(1, $later - 60);
        $before = self::layout('202_clicks');

        $log = self::logged(static function () use ($later): void {
            self::assertSame([self::BY_ID => [101, 1]], self::keep($later)['changed'], 'the other tables go on');
        });
        self::assertSame($before, self::layout('202_clicks'));
        self::assertSame(1, self::rowsIn('202_clicks', ' PARTITION (last)'));
        self::assertSame(1, substr_count($log, 'Prosper202: 202_clicks needs more weekly partitions'), $log);
        self::assertStringContainsString('innodb_alter_copy_bulk = OFF', $log);

        self::assertSame('', self::logged(static function () use ($later): void {
            self::keep($later);
            self::keep($later + 3600);
        }), 'said once, not every hour');

        // The statement it names, run as it is, and the cron goes on from there.
        self::assertSame(1, preg_match('/ALTER TABLE `202_clicks` REORGANIZE [^;]+/', $log, $split));
        self::q($split[0]);
        self::assertSame(1, self::rowsIn('202_clicks'));
        self::assertSame(0, self::rowsIn('202_clicks', ' PARTITION (last)'));
        self::assertSame((string) (self::NOW + 21 * self::WEEK), array_values(self::layout('202_clicks'))[9]);
        self::assertSame('', self::logged(static function () use ($later): void {
            self::assertSame([], self::keep($later)['changed']);
            self::assertSame(['202_clicks' => [18, 23]], self::keep($later + 5 * self::WEEK)['changed']);
        }));
        self::q('UPDATE 202_clicks SET click_time = ' . ($later + 30 * self::WEEK));
        self::assertStringContainsString('202_clicks needs more', self::logged(static function () use ($later): void {
            self::keep($later + 30 * self::WEEK);
        }), 'run out again later, said again');
    }

    /** @return iterable<string, array{string}> */
    public static function changesAboutToBeMade(): iterable
    {
        yield 'weeks split off the last partition' => ['202_clicks'];
        yield 'empty partitions folded' => [self::BY_ID];
    }

    /**
     * A row stored after the first look and before the change: its insert is
     * still open when the run looks, and done when the run gets the table.
     *
     * @dataProvider changesAboutToBeMade
     */
    public function testARowThatArrivesBeforeTheChangeLeavesTheTableAsItIs(string $table): void
    {
        $later = self::NOW + 20 * self::WEEK;
        if ($table === self::BY_ID) {
            self::byId();
            $row = "INSERT INTO `$table` (c1_id, c1) SELECT 60000000, 'late'";
        } else {
            self::byWeek($table, 0, 8);
            $row = "INSERT INTO $table (click_id, user_id, aff_campaign_id, ppc_account_id, landing_page_id, click_cpc,"
                . " click_payout, click_time) SELECT 7, 1, 0, 0, 0, 0, 0, $later";
        }
        $before = self::layout($table);
        $writer = self::another();
        self::assertNotFalse($writer->query($row . ' FROM (SELECT SLEEP(0.6)) AS wait', MYSQLI_ASYNC));
        usleep(200000);

        self::assertSame(['changed' => [], 'stopped' => null, 'failed' => []], self::keep($later));
        self::assertNotFalse($writer->reap_async_query(), $writer->error);
        self::assertSame($before, self::layout($table));
        self::assertSame(1, self::rowsIn($table, ' PARTITION (`' . array_key_last($before) . '`)'));
        // The table is free again.
        self::assertTrue($writer->query('SET SESSION lock_wait_timeout = 1'));
        self::assertInstanceOf(\mysqli_result::class, $writer->query("SELECT COUNT(*) FROM `$table`"), $writer->error);
        $writer->close();
    }

    /** As on a server set to utf8_unicode_ci, whose collation MySQL 8 does not compare with its own words'. */
    public function testAServerSetToAnotherCollationIsMaintainedToo(): void
    {
        self::byId();
        self::byWeek('202_clicks', -2, 150);
        $collation = (string) self::$db->query('SELECT @@collation_connection')->fetch_row()[0];
        self::q("SET collation_connection = 'utf8_unicode_ci'");
        try {
            self::assertSame(
                ['changed' => ['202_clicks' => [154, 12], self::BY_ID => [101, 1]], 'stopped' => null, 'failed' => []],
                self::keep()
            );
        } finally {
            self::q("SET collation_connection = '$collation'");
        }
    }

    public function testABusyTableEndsTheRunAndTheNextOneChangesIt(): void
    {
        self::byId();
        $reader = self::another();
        self::assertTrue($reader->query('START TRANSACTION'));
        self::assertInstanceOf(\mysqli_result::class, $reader->query('SELECT COUNT(*) FROM `' . self::BY_ID . '`'));

        $started = microtime(true);
        $report = self::keep();
        self::assertLessThan(5, microtime(true) - $started);
        self::assertSame(['changed' => [], 'stopped' => self::BY_ID . ' was busy', 'failed' => []], $report);
        self::assertCount(101, self::layout(self::BY_ID));

        self::assertTrue($reader->query('COMMIT'));
        self::assertSame([self::BY_ID => [101, 1]], self::keep()['changed']);
        $reader->close();
    }

    /**
     * After the change a transaction with an older snapshot is answered in
     * full, or refused with an error the writers run a transaction again for:
     * MySQL 8.0 answers, and MariaDB refuses until its cache drops the table.
     */
    public function testATransactionTheChangeInterruptsIsAnsweredOrRunAgain(): void
    {
        self::ids(7);
        self::byId();
        self::q('ANALYZE TABLE `' . self::BY_ID . '`');
        $conn = new Connection(self::another());
        $runs = 0;
        $work = static function () use ($conn, &$runs): ?array {
            $conn->fetchAll($conn->prepareWrite('SELECT click_id FROM 202_clicks LIMIT 1'));
            if (++$runs === 1) {
                self::assertArrayHasKey(self::BY_ID, self::keep()['changed']);
            }

            return $conn->fetchOne($conn->prepareWrite('SELECT c1 FROM `' . self::BY_ID . "` WHERE c1 = 'v7'"));
        };

        try {
            self::assertSame(['c1' => 'v7'], $conn->transaction($work));
        } catch (\Prosper202\Database\Exceptions\QueryException $e) {
            self::assertStringEndsWith(' [errno 1412]', $e->getMessage());
            self::assertTrue(Connection::isRunAgainError($e));
            self::assertTrue(Connection::isRetryableLockError($e));
        }
        self::assertSame(['c1' => 'v7'], $conn->transaction($work));
    }

    public function testATableThatIsAlwaysBusyDoesNotKeepTheRestWaiting(): void
    {
        self::byWeek('202_clicks', -2, 150);
        self::byId();
        $reader = self::another();
        self::assertTrue($reader->query('START TRANSACTION'));
        self::assertInstanceOf(\mysqli_result::class, $reader->query('SELECT COUNT(*) FROM 202_clicks'));

        $busy = '202_clicks was busy';
        self::assertSame(['changed' => [], 'stopped' => $busy, 'failed' => []], self::keep());
        self::assertSame(
            ['changed' => [self::BY_ID => [101, 1]], 'stopped' => $busy, 'failed' => []],
            self::keep(self::NOW + 3600)
        );
        self::assertTrue($reader->query('COMMIT'));
        $reader->close();
    }

    public function testABoundBelowZeroIsReadAndTheOthersAreDone(): void
    {
        self::byId();
        self::q('ALTER TABLE 202_clicks MODIFY click_time INT NOT NULL');
        try {
            self::partition('202_clicks', 'click_time', [
                'p0' => -1 - self::WEEK,
                'p1' => -1,
                'p2' => 'MAXVALUE',
            ]);
            $report = self::keep();
            self::assertSame([], $report['failed']);
            self::assertSame(['202_clicks', self::BY_ID], array_keys($report['changed']));
        } finally {
            self::q('ALTER TABLE 202_clicks REMOVE PARTITIONING');
            self::q('ALTER TABLE 202_clicks MODIFY click_time INT UNSIGNED NOT NULL');
        }
    }

    /** A custom pre-epoch cutoff is valid, but it does not identify a weekly layout. */
    public function testACustomNegativeBoundIsKeptWhileTheOtherTableIsFolded(): void
    {
        self::byId();
        self::q('ALTER TABLE 202_clicks MODIFY click_time INT NOT NULL');
        try {
            self::partition('202_clicks', 'click_time', ['old' => -1, 'last' => 'MAXVALUE']);
            self::clicks(2, self::NOW);
            self::assertSame(
                ['changed' => [self::BY_ID => [101, 1]], 'stopped' => null, 'failed' => []],
                self::keep()
            );
            self::assertSame(['old' => '-1', 'last' => 'MAXVALUE'], self::layout('202_clicks'));
            self::assertSame(2, self::rowsIn('202_clicks', ' PARTITION (last)'));
        } finally {
            self::q('ALTER TABLE 202_clicks REMOVE PARTITIONING');
            self::q('ALTER TABLE 202_clicks MODIFY click_time INT UNSIGNED NOT NULL');
        }
    }

    public function testARunPastItsTimeChangesNothingAndSaysSo(): void
    {
        self::byId();
        self::assertSame(['changed' => [], 'stopped' => 'out of time', 'failed' => []], self::keep(self::NOW, -1));
        self::assertCount(101, self::layout(self::BY_ID));
    }

    public function testASlowChangeEndsTheRunAndTheNextOneGoesOn(): void
    {
        self::byWeek('202_clicks', -2, 150);
        self::byId();

        $report = self::keep(slow: 0.0);
        self::assertSame(['202_clicks'], array_keys($report['changed']));
        self::assertStringStartsWith('202_clicks took ', (string) $report['stopped']);
        self::assertCount(101, self::layout(self::BY_ID));

        self::assertSame([self::BY_ID], array_keys(self::keep(slow: 0.0)['changed']));
    }

    public function testATableTheServerRefusesDoesNotStopTheOthers(): void
    {
        self::byId();
        // The last partition keeps its name, which here collides with the first new week's.
        $taken = 'w' . gmdate('Ymd', self::NOW + self::WEEK);
        self::partition('202_clicks', 'click_time', [
            'p0' => self::NOW - self::WEEK,
            'p1' => self::NOW,
            $taken => 'MAXVALUE',
        ]);

        $report = self::keep();
        self::assertSame(['202_clicks'], array_keys($report['failed']));
        self::assertStringContainsString('[errno 1517]', $report['failed']['202_clicks']);
        self::assertSame([self::BY_ID => [101, 1]], $report['changed']);
        self::assertCount(3, self::layout('202_clicks'));
    }

    public function testTheSessionIsPutBackAndASecondRunIsKeptOut(): void
    {
        self::q('SET SESSION lock_wait_timeout = 77');
        self::keep();
        self::assertSame('77', (string) self::$db->query('SELECT @@SESSION.lock_wait_timeout')->fetch_row()[0]);

        $lock = 'p202_partitions_' . sha1((string) self::$db->query('SELECT DATABASE()')->fetch_row()[0]);
        $other = self::another();
        self::assertSame('1', (string) $other->query("SELECT GET_LOCK('$lock', 0)")->fetch_row()[0], 'the run let go');
        self::assertNull((new PartitionMaintenance(new Connection(self::$db), self::NOW))
            ->runExclusive(microtime(true) + 5));
        $other->close();
        FreedLock::await(self::$db, $lock);
    }

    public function testALayoutTheInstallerDidNotMakeIsLeft(): void
    {
        self::q('ALTER TABLE `' . self::BY_ID . '` PARTITION BY HASH (c1_id) PARTITIONS 4');
        self::partition('202_clicks', 'click_id', ['a' => 10, 'b' => 20, 'c' => 'MAXVALUE']);
        self::assertSame(['changed' => [], 'stopped' => null, 'failed' => []], self::keep());
        self::assertCount(4, self::layout(self::BY_ID));
        self::assertCount(3, self::layout('202_clicks'));
    }

    /** An operator can use the same RANGE column with different boundaries or named partitions. */
    public function testCustomRangesOnTheSameColumnsSurviveTheHourlyCheck(): void
    {
        self::partition(self::BY_ID, 'c1_id', ['p1' => 1_000_000, 'p2' => 2_000_000, 'p101' => 'MAXVALUE']);
        self::ids(42);
        self::partition('202_clicks', 'click_time', [
            'p0' => self::NOW - 30 * 86400,
            'p1' => self::NOW,
            'p2' => 'MAXVALUE',
        ]);
        self::clicks(3, self::NOW - 1);
        self::partition(self::BY_WEEK, 'click_time', [
            'archive' => self::NOW - self::WEEK,
            'current_week' => self::NOW,
            'future' => 'MAXVALUE',
        ]);
        // An installer's name with a bound of the operator's.
        self::partition(self::BY_CLICK, 'click_id', ['p1' => 500_000, 'p101' => 9_000_000_000, 'emax' => 'MAXVALUE']);
        $before = array_map(self::layout(...), self::TABLES);
        self::assertSame(['changed' => [], 'stopped' => null, 'failed' => []], self::keep());
        self::assertSame($before, array_map(self::layout(...), self::TABLES));
        self::ids(1_200_000);
        self::assertSame(1, self::rowsIn(self::BY_ID, ' PARTITION (p2)'));
        self::assertSame(3, self::rowsIn('202_clicks', ' PARTITION (p1)'));
    }

    /** @return iterable<string, array{array<string, int>}> */
    public static function otherRanges(): iterable
    {
        $week = self::NOW - self::WEEK;
        yield 'missing installer number' => [['p3' => $week, 'p5' => self::NOW]];
        yield 'nonstandard number' => [['p03' => $week, 'p4' => self::NOW]];
        yield 'negative numbers' => [['p-2' => $week, 'p-1' => self::NOW]];
        yield 'outside the three-year layout' => [['p200' => $week, 'p201' => self::NOW]];
        yield 'monthly' => [['p3' => self::NOW - 30 * 86400, 'p4' => self::NOW]];
        yield 'two weeks under an installer name' => [['p3' => $week - self::WEEK, 'p4' => self::NOW]];
        yield 'wrong cron date' => [['p3' => $week, 'w20000101' => self::NOW]];
        yield 'installer after cron' => [[
            'p3' => $week - self::WEEK, 'w' . gmdate('Ymd', $week) => $week, 'p5' => self::NOW,
        ]];
    }

    /**
     * @dataProvider otherRanges
     * @param array<string, int> $bounds
     */
    public function testOnlyDroppingAWeeklyPrefixIsRecognised(array $bounds): void
    {
        self::partition('202_clicks', 'click_time', $bounds + ['p9' => 'MAXVALUE']);
        self::clicks(1, self::NOW);
        $before = self::layout('202_clicks');
        self::assertSame(['changed' => [], 'stopped' => null, 'failed' => []], self::keep());
        self::assertSame($before, self::layout('202_clicks'));
        self::assertSame(1, self::rowsIn('202_clicks', ' PARTITION (p9)'));
    }

    /** A single date boundary gives no evidence that the operator wanted weekly partitions. */
    public function testASingleCutoffIsLeftWhileAnotherTableGetsMoreWeeks(): void
    {
        self::partition('202_clicks', 'click_time', ['p0' => self::NOW, 'p1' => 'MAXVALUE']);
        self::clicks(1, self::NOW);
        self::byWeek(self::BY_WEEK, 0, 8);
        self::assertSame([self::BY_WEEK => [10, 15]], self::keep(self::NOW + 5 * self::WEEK)['changed']);
        self::assertSame(['p0' => (string) self::NOW, 'p1' => 'MAXVALUE'], self::layout('202_clicks'));
        self::assertSame(1, self::rowsIn('202_clicks', ' PARTITION (p1)'));
    }

    /** Installer weeks can cross a clock change. A later gap may cover several missed weeks. */
    public function testWeeklyChecksContinueAfterDaylightSavingAndAMissedSeason(): void
    {
        self::partition('202_clicks', 'click_time', [
            'p0' => self::NOW - self::WEEK + 3600,
            'p1' => self::NOW,
            'p2' => 'MAXVALUE',
        ]);
        $later = self::NOW + 20 * self::WEEK;
        self::clicks(3, self::NOW - 1);
        self::assertSame(['202_clicks' => [3, 11]], self::keep($later)['changed']);
        self::assertSame([], self::keep($later)['changed']);
        self::assertSame(['202_clicks' => [11, 16]], self::keep($later + 5 * self::WEEK)['changed']);
        self::assertSame(3, self::rowsIn('202_clicks'));
    }

    public function testANewInstallPartitionsByWeekOnlyAndNeedsNothing(): void
    {
        $installer = new PartitionInstaller(self::$db);
        $installer->install();
        self::q(self::$strict);
        if (!$installer->isPartitioningSupported()) {
            self::assertSame([], self::layout('202_clicks'));

            return;
        }
        self::assertCount(PartitionStrategy::WEEKS_AHEAD + 2, self::layout('202_clicks'));
        self::assertCount(PartitionStrategy::WEEKS_AHEAD + 2, self::layout(self::BY_WEEK));
        foreach (PartitionStrategy::formerIdPartitionTables() as ['table' => $table]) {
            self::assertSame([], self::layout($table), $table);
        }
        self::assertSame([], self::keep(time())['changed']);
    }

    private static function another(): \mysqli
    {
        $db = mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::assertInstanceOf(\mysqli::class, $db);

        return $db;
    }
}
