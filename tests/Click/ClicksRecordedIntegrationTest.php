<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClicksRecorded;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;

/**
 * The install's own clicks in the total. EdgeIngestIntegrationTest has the
 * edge's part and the page's and the API's.
 *
 * @group integration
 */
final class ClicksRecordedIntegrationTest extends TestCase
{
    private static ?\mysqli $db = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        $db = new \mysqli(
            $host,
            (string) getenv('P202_TEST_DB_USER'),
            (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $db->query("SET SESSION sql_mode=''");
        require_once dirname(__DIR__, 2) . '/202-config/functions-shared.php';
        (new SchemaInstaller($db))->install();
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (set P202_TEST_DB_HOST).');
        }
        // Made again, not emptied: MySQL 8 then has no statistics of it.
        $make = self::$db->query('SHOW CREATE TABLE 202_clicks_counter')->fetch_row()[1];
        self::q('DROP TABLE 202_clicks_counter');
        self::q((string) preg_replace('/ AUTO_INCREMENT=\d+/', '', $make));
        self::q('DELETE FROM 202_edge_state');
    }

    private static function q(string $sql): void
    {
        self::assertTrue(self::$db->query($sql), self::$db->error . ' in ' . $sql);
    }

    /**
     * GET /system/info asks for the database's size first. On MySQL 8 that
     * keeps the statistics of a table nobody has opened yet, the counter in
     * them NULL, for a day.
     */
    public function testTheFirstClicksAreCountedAfterTheTotalWasReadWithNone(): void
    {
        $conn = new Connection(self::$db);
        self::$db->query('SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = DATABASE()')->fetch_row();
        self::assertSame(0, ClicksRecorded::total($conn));
        self::q('INSERT INTO 202_clicks_counter VALUES (), (), ()');
        self::assertSame(3, ClicksRecorded::total($conn));
        self::q('INSERT INTO 202_edge_state SET state_id = 1, clicks_stored = 4');
        self::assertSame(7, ClicksRecorded::total($conn));
    }
}
