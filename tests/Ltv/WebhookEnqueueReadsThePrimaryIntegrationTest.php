<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Ltv\MysqlWebhookRepository;

/**
 * enqueue() and enqueueEach() read the account's webhooks on the connection
 * their caller's transaction holds, not the read replica: a second session
 * to the same database stands in for the replica, which sees only what was
 * committed. A webhook created in the transaction receives the event, and
 * one deleted in it receives none.
 *
 * @group integration
 */
final class WebhookEnqueueReadsThePrimaryIntegrationTest extends TestCase
{
    private const USER = 990871;
    private const URL = 'https://hooks.example.com/ltv';

    private static ?\mysqli $db = null;
    private static ?\mysqli $replica = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) {'
                . ' return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        $db = self::connect();
        if ($db === null) {
            return;
        }
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        $db->query("SET SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,"
            . "NO_ENGINE_SUBSTITUTION'");
        self::$db = $db;
        self::$replica = self::connect();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::clean();
            self::$db->close();
            self::$db = null;
        }
        self::$replica?->close();
        self::$replica = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null || self::$replica === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::clean();
    }

    private static function connect(): ?\mysqli
    {
        try {
            $db = @mysqli_connect(
                (string) getenv('P202_TEST_DB_HOST'),
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        } catch (\Throwable) {
            return null;
        }

        return $db ?: null;
    }

    private static function clean(): void
    {
        self::assertNotNull(self::$db);
        self::$db->query('DELETE FROM 202_ltv_webhook_deliveries WHERE user_id = ' . self::USER);
        self::$db->query('DELETE FROM 202_ltv_webhooks WHERE user_id = ' . self::USER);
    }

    private static function conn(): Connection
    {
        self::assertNotNull(self::$db);
        self::assertNotNull(self::$replica);

        return new Connection(self::$db, self::$replica);
    }

    private static function queued(): int
    {
        self::assertNotNull(self::$db);
        $result = self::$db->query('SELECT COUNT(*) FROM 202_ltv_webhook_deliveries WHERE user_id = ' . self::USER);
        self::assertInstanceOf(\mysqli_result::class, $result);

        return (int) $result->fetch_row()[0];
    }

    public function testAWebhookCreatedInTheTransactionReceivesItsEvents(): void
    {
        $conn = self::conn();
        $queued = $conn->transaction(static function () use ($conn): array {
            $webhooks = new MysqlWebhookRepository($conn);
            $webhooks->create(self::USER, self::URL, ['customer.updated']);

            return [
                $webhooks->enqueue(self::USER, 'customer.updated', ['customer_id' => 1]),
                $webhooks->enqueueEach(self::USER, 'customer.updated', [['customer_id' => 2], ['customer_id' => 3]]),
            ];
        });

        self::assertSame([1, 2], $queued, 'the webhook the transaction created is read where it was written');
        self::assertSame(3, self::queued());
    }

    public function testAWebhookDeletedInTheTransactionReceivesNone(): void
    {
        $webhookId = (new MysqlWebhookRepository(self::conn()))->create(self::USER, self::URL, ['*'])['webhookId'];

        $conn = self::conn();
        $queued = $conn->transaction(static function () use ($conn, $webhookId): array {
            $webhooks = new MysqlWebhookRepository($conn);
            $webhooks->delete(self::USER, $webhookId);

            return [
                $webhooks->enqueue(self::USER, 'customer.updated', ['customer_id' => 1]),
                $webhooks->enqueueEach(self::USER, 'customer.updated', [['customer_id' => 2]]),
            ];
        });

        self::assertSame([0, 0], $queued);
        self::assertSame(0, self::queued(), 'no delivery is queued for a webhook that is gone');
    }
}
