<?php

declare(strict_types=1);

namespace Tests\Ltv\Sequences;

use PHPUnit\Framework\Assert;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;

/**
 * A scratch database with the installer's LTV tables, emptied before every
 * test, under the strict mode production runs in. Skips unless
 * P202_TEST_DB_HOST (and friends) name a scratch database.
 */
trait LtvWorld
{
    private const STRICT = "'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'";

    private static ?\mysqli $db = null;
    private string $errorLog = '';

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
        $db->query('SET SESSION sql_mode=' . self::STRICT);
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
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::clean();
        // The dispatcher logs every delivery that failed; hundreds of them are not a test's output.
        $this->errorLog = (string) ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->errorLog);
    }

    private static function clean(): void
    {
        foreach (['202_ltv_webhooks', '202_ltv_webhook_deliveries', '202_subscriptions', '202_customers', '202_customer_aliases', '202_revenue_events'] as $table) {
            self::q('DELETE FROM ' . $table);
        }
    }

    private static function q(string $sql): void
    {
        Assert::assertNotNull(self::$db);
        Assert::assertTrue(self::$db->query($sql), self::$db->error . ' in ' . $sql);
    }

    /** A statement the strict mode refuses: a stored value no case names, planted as a broken row is. */
    private static function plant(string $sql): void
    {
        self::q("SET SESSION sql_mode=''");
        try {
            self::q($sql);
        } finally {
            self::q('SET SESSION sql_mode=' . self::STRICT);
        }
    }

    /** @return list<array<string, string|null>> */
    private static function rows(string $sql): array
    {
        $result = self::$db?->query($sql);
        Assert::assertInstanceOf(\mysqli_result::class, $result, $sql);

        return $result->fetch_all(MYSQLI_ASSOC);
    }

    private static function conn(?\mysqli $db = null): Connection
    {
        Assert::assertNotNull(self::$db);

        return new Connection($db ?? self::$db);
    }
}
