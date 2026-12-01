<?php

declare(strict_types=1);

namespace Tests\Report;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Report\OverviewChart;

/**
 * An account has one Overview chart row (documentation/invariants/schema.md,
 * SCHEMA-27). 202_charts has no key on user_id, and a write asks whether the
 * row exists before inserting it; the readers take LIMIT 1. So the ask and
 * the insert run holding the account's 202_users row: a second write waits
 * for the first to commit, then finds its row.
 *
 * Run step by step on two connections: the first write's transaction is
 * open, with its row inserted, when the second asks.
 *
 * @group integration
 */
final class OverviewChartOneRowIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 990271;

    private static ?\mysqli $other = null;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        self::$other = new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::$other->query('SET SESSION innodb_lock_wait_timeout = 1');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::clear();
            self::$db->close();
            self::$db = null;
        }
        self::$other?->close();
        self::$other = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::clear();
        self::user(self::USER);
    }

    private static function clear(): void
    {
        self::q('DELETE FROM 202_charts WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_users WHERE user_id = ' . self::USER);
    }

    private static function rows(): int
    {
        return (int) self::$db->query('SELECT COUNT(*) FROM 202_charts WHERE user_id = ' . self::USER)->fetch_row()[0];
    }

    public function testASecondFirstWriteWaitsAndThenUpdatesTheOneRow(): void
    {
        $mine = new Connection(self::$db);
        $theirs = new Connection(self::$other);
        $mine->transaction(function () use ($mine, $theirs): void {
            OverviewChart::saveLines($mine, self::USER, [['campaign_id' => '0', 'value_type' => 'roi']]);
            try {
                OverviewChart::saveRange($theirs, self::USER, 'hours');
                $this->fail('the second write found no row while the first had one uncommitted');
            } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
                throw $failed;
            } catch (\Throwable $e) {
                $this->assertTrue(Connection::isMysqlError($e, 1205, 'Lock wait timeout'), get_class($e) . ': ' . $e->getMessage());
            }
        });
        OverviewChart::saveRange($theirs, self::USER, 'hours');

        $this->assertSame(1, self::rows());
        $row = self::$db->query('SELECT data, chart_time_range FROM 202_charts WHERE user_id = ' . self::USER)->fetch_assoc();
        $this->assertSame('hours', $row['chart_time_range']);
        $this->assertSame(serialize([['campaign_id' => '0', 'value_type' => 'roi']]), $row['data'], 'the first write\'s lines are kept');
    }
}
