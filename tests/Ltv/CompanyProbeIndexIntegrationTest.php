<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Tables\LtvTables;
use Prosper202\Ltv\LtvMaintenance;

/**
 * The company-linking probe (LtvMaintenance::COMPANY_PROBE) asks each
 * account whether a customer has a company string and no company. With
 * nothing to link it read every customer of the account (MySQL 8) or every
 * account's unmerged customers (MariaDB's index merge); on the
 * user_company_string index it reads only the account's detached customers
 * (company ''). Measured by the handler reads of one probe on a table
 * holding three accounts, with the index added by the reconcile the upgrade
 * runs. It still finds a customer to link when there is one.
 *
 * @group integration
 */
final class CompanyProbeIndexIntegrationTest extends TestCase
{
    private const USERS = [990951 => 6000, 990952 => 6000, 990953 => 300];

    private static ?\mysqli $db = null;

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
            self::q('DELETE FROM 202_customers WHERE user_id IN (' . implode(', ', array_keys(self::USERS)) . ')');
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
    }

    private static function q(string $sql): \mysqli_result|bool
    {
        self::assertNotNull(self::$db);
        $result = self::$db->query($sql);
        self::assertNotFalse($result, $sql);

        return $result;
    }

    /** @return array{0: bool, 1: int} whether the probe found a customer, and its handler reads */
    private static function probe(int $userId): array
    {
        self::assertNotNull(self::$db);
        self::q('FLUSH STATUS');
        $stmt = self::$db->prepare(LtvMaintenance::COMPANY_PROBE);
        self::assertNotFalse($stmt);
        $stmt->bind_param('i', $userId);
        self::assertTrue($stmt->execute());
        $result = $stmt->get_result();
        self::assertInstanceOf(\mysqli_result::class, $result);
        $found = $result->fetch_row() !== null;
        $stmt->close();
        $reads = 0;
        $status = self::q("SHOW SESSION STATUS LIKE 'Handler_read%'");
        self::assertInstanceOf(\mysqli_result::class, $status);
        foreach ($status as $row) {
            $reads += (int) $row['Value'];
        }

        return [$found, $reads];
    }

    public function testAnAccountWithNothingToLinkReadsOnlyItsDetachedCustomers(): void
    {
        $reconciler = new SchemaReconciler(static fn (string $sql) => self::$db?->query($sql));
        self::assertTrue($reconciler->reconcile(LtvTables::customers()), implode('; ', $reconciler->getErrors()));
        $digits = '(SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4'
            . ' UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
        self::q('DELETE FROM 202_customers WHERE user_id IN (' . implode(', ', array_keys(self::USERS)) . ')');
        foreach (self::USERS as $userId => $customers) {
            // Of each 50: 1 merged carrying a string, 5 detached (''), 2 linked, the rest without a company.
            self::q("INSERT INTO 202_customers (user_id, merged_into_customer_id, primary_ref, company, company_id,
                    first_seen_time, last_activity_time, created_at, updated_at)
                SELECT $userId, IF(k % 50 = 1, 1, NULL), CONCAT('probe-', k),
                       CASE WHEN k % 50 = 1 THEN 'Old Co' WHEN k % 10 = 2 THEN ''
                            WHEN k % 25 IN (3, 4) THEN CONCAT('Co ', k % 7) ELSE NULL END,
                       IF(k % 50 <> 1 AND k % 25 IN (3, 4), k % 7 + 1, NULL), 1, 1, 1, 1
                FROM (SELECT a.n + b.n * 10 + c.n * 100 + d.n * 1000 AS k
                      FROM $digits a, $digits b, $digits c, $digits d) x
                WHERE k < $customers");
        }
        self::q('ANALYZE TABLE 202_customers');
        $userId = array_key_first(self::USERS);
        $detached = (int) self::q("SELECT COUNT(*) FROM 202_customers WHERE user_id = $userId AND company = ''")
            ->fetch_row()[0];

        [$found, $reads] = self::probe($userId);

        self::assertFalse($found, 'nothing to link');
        self::assertSame(600, $detached);
        self::assertLessThanOrEqual($detached + 2, $reads, 'the probe reads the detached customers and no more,'
            . ' not the account\'s ' . self::USERS[$userId] . ' customers');

        self::q("UPDATE 202_customers SET company = 'Acme' WHERE user_id = $userId AND primary_ref = 'probe-5999'");
        self::assertTrue(self::probe($userId)[0], 'a customer to link is found');
        self::assertFalse(self::probe(array_key_last(self::USERS))[0]);
    }
}
