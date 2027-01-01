<?php

declare(strict_types=1);

namespace Tests\Edge;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickId;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\ClickRetention;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Click\RequestHeaderFlags;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Database\Connection;
use Prosper202\Database\Schema\PartitionStrategy;
use Prosper202\Identity\ClickIdentity;
use Tests\Report\ScratchReportDatabase;

/**
 * What an edge's batch keeps from being written while it holds its clicks'
 * locks, on 202_clicks partitioned by week: InnoDB locks the gap a click id
 * would be in, in every partition the locking read looks in, so one that
 * names no time holds back the clicks of every other week.
 *
 * @group integration
 */
final class FinishingClicksLocksIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 990151;
    private const OWN = 99015101;
    private const EDGE = ClickId::EDGE_FIRST + 990151000;
    private const WEEK = 604800;

    private static bool $wasPartitioned = false;
    /** The middle of this week's partition. */
    private static int $now = 0;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        self::$wasPartitioned = self::$db->query("SELECT 1 FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = '202_clicks' AND PARTITION_NAME IS NOT NULL LIMIT 1")->num_rows === 1;
        // As the installer cuts them, from an install three and a half weeks old: today's would put both weeks in one.
        self::$now = time();
        self::q(PartitionStrategy::byTime('202_clicks', 'click_time', self::$now - intdiv(7 * self::WEEK, 2)));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::q(self::$wasPartitioned
                ? PartitionStrategy::byTime('202_clicks', 'click_time', time())
                : 'ALTER TABLE 202_clicks REMOVE PARTITIONING');
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
        foreach ([self::$now - self::WEEK, self::$now] as $n => $time) {
            self::click(self::$db, self::OWN + $n, $time);
        }
    }

    private static function cleanUp(): void
    {
        foreach (ClickRetention::TABLES as $table) {
            self::q("DELETE FROM $table WHERE click_id BETWEEN " . self::OWN . ' AND ' . (self::OWN + 99)
                . ' OR click_id BETWEEN ' . self::EDGE . ' AND ' . (self::EDGE + 99));
        }
        foreach (['202_identity_visitors', '202_identity_signals'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    private static function click(\mysqli $db, int $id, int $time): void
    {
        if ($db->query("INSERT INTO 202_clicks SET click_id = $id, user_id = " . self::USER . ", click_time = $time,"
            . ' ppc_account_id = 0, click_cpc = 0') === false) {
            throw new \RuntimeException($db->error, $db->errno);
        }
    }

    /** @return iterable<string, array{int, int, int}> the batch's week, the other click's id and week, in weeks from now */
    public static function others(): iterable
    {
        yield 'a late edge click of last week, beside a batch of this week' => [0, self::EDGE + 50, -1];
        yield 'the install\'s own next click, beside a late batch of last week' => [-1, self::OWN + 50, 0];
    }

    /** @dataProvider others */
    public function testAClickOfAnotherWeekIsWrittenWhileTheBatchIsFinished(int $batch, int $other, int $week): void
    {
        $records = [];
        foreach ([0, 1] as $n) {
            self::click(self::$db, self::EDGE + $n, self::$now + $batch * self::WEEK);
            $records[] = new ClickRecord(
                self::EDGE + $n,
                self::USER,
                self::$now + $batch * self::WEEK,
                identity: ClickIdentity::trustedCustomer("lock-test-$n"),
                publisherUserId: self::USER + 1,
                requestFlags: RequestHeaderFlags::forRequest(1)
            );
        }
        $second = self::connection();
        self::assertTrue($second->query('SET SESSION innodb_lock_wait_timeout = 1'));
        $seen = [];
        $db = self::afterEachLock(static function () use ($second, $other, $week, &$seen): void {
            $seen[] = [
                'the batch\'s click' => self::errno($second, static fn (): bool
                    => $second->query('UPDATE 202_clicks SET click_bot = 1 WHERE click_id = ' . self::EDGE
                        . ' AND click_time >= ' . (self::$now - 2 * self::WEEK))),
                'the other week\'s click' => self::errno($second, static fn ()
                    => self::click($second, $other, self::$now + $week * self::WEEK)),
            ];
        });
        try {
            (new MysqlClickRepository(new Connection($db)))->finishClicks($records);
        } finally {
            $db->close();
            $second->close();
        }

        // The publishers, the request flags and the visitors, each under the clicks' locks.
        self::assertSame(array_fill(0, 3, ['the batch\'s click' => 1205, 'the other week\'s click' => 0]), $seen);
        foreach (['202_clicks_publisher', '202_click_request_flags', '202_clicks_visitor'] as $table) {
            self::assertSame(2, self::$db->query("SELECT 1 FROM $table WHERE click_id IN (" . self::EDGE . ', '
                . (self::EDGE + 1) . ')')->num_rows, $table);
        }
    }

    /** A plain read before the locks answers from before what they waited for (CLAUDE.md #36). */
    public function testTheLocksAreRefusedOnceTheTransactionHasRead(): void
    {
        $conn = new Connection(self::$db);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('asked for after their transaction read');
        $conn->transaction(static function () use ($conn): void {
            $conn->fetchOne($conn->prepareWrite('SELECT click_id FROM 202_clicks WHERE click_id = ' . self::OWN));
            (new MysqlConversionLedger($conn))->lockStoredVisits([new ClickRecord(self::OWN, self::USER, self::$now)]);
        });
    }

    /** What $write failed with, 0 when it went in; undone either way. */
    private static function errno(\mysqli $db, \Closure $write): int
    {
        $db->begin_transaction();
        try {
            $write();

            return $db->errno;
        } catch (\RuntimeException $e) {
            return (int) $e->getCode();
        } finally {
            $db->rollback();
        }
    }

    /** A connection that runs $then at the first statement after each lock of a batch's clicks. */
    private static function afterEachLock(\Closure $then): \mysqli
    {
        $db = new class (...self::server()) extends \mysqli {
            public ?\Closure $then = null;
            private bool $locked = false;

            public function prepare(string $query): \mysqli_stmt|false
            {
                if ($this->locked && $this->then !== null) {
                    $this->locked = false;
                    ($this->then)();
                }
                $this->locked = str_contains($query, 'FROM 202_clicks FORCE INDEX (click_id)') && str_contains($query, 'FOR UPDATE');

                return parent::prepare($query);
            }
        };
        self::assertTrue($db->query("SET SESSION sql_mode = ''"));
        $db->then = $then;

        return $db;
    }

    private static function connection(): \mysqli
    {
        $db = new \mysqli(...self::server());
        self::assertTrue($db->query("SET SESSION sql_mode = ''"));

        return $db;
    }

    /** @return array{string, string, string, string, int} */
    private static function server(): array
    {
        return [
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306),
        ];
    }
}
