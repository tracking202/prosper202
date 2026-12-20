<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Ltv\MysqlCustomerCrmRepository;
use Prosper202\Ltv\MysqlCustomerFieldRepository;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Ltv\RecordNotFoundException;

/**
 * A customer's answer (GET /ltv/customers/{id}) lists its aliases and custom
 * fields, so a write that changes either stamps the customer's updated_at,
 * and one that changes nothing leaves it: adding and deleting an alias, a
 * save carrying only aliases or only custom fields, and a field's deletion.
 * Each customer starts at updated_at 1, so a stamp is any later time.
 * CustomerWritesStampUpdatedAtTest holds the statements by reading them.
 *
 * @group integration
 */
final class CustomerAnswerWritesStampUpdatedAtIntegrationTest extends TestCase
{
    private const USER = 990931;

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
        $db->query("SET SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,"
            . "NO_ENGINE_SUBSTITUTION'");
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::clean();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::clean();
    }

    private static function clean(): void
    {
        $tables = ['202_customer_field_values', '202_customer_fields', '202_customer_aliases', '202_customers'];
        foreach ($tables as $table) {
            self::q('DELETE FROM ' . $table . ' WHERE user_id = ' . self::USER);
        }
    }

    private static function q(string $sql): \mysqli_result|bool
    {
        self::assertNotNull(self::$db);
        $result = self::$db->query($sql);
        self::assertNotFalse($result, $sql);

        return $result;
    }

    private static function conn(): Connection
    {
        self::assertNotNull(self::$db);

        return new Connection(self::$db);
    }

    private static function customer(): int
    {
        self::q('INSERT INTO 202_customers SET user_id = ' . self::USER . ", primary_ref = 'ref-" . uniqid('', true)
            . "', first_seen_time = 1, last_activity_time = 1, created_at = 1, updated_at = 1");

        return (int) self::$db?->insert_id;
    }

    private static function updatedAt(int $customerId): int
    {
        $result = self::q('SELECT updated_at FROM 202_customers WHERE customer_id = ' . $customerId);
        self::assertInstanceOf(\mysqli_result::class, $result);

        return (int) $result->fetch_row()[0];
    }

    private static function unstamp(int ...$customerIds): void
    {
        self::q('UPDATE 202_customers SET updated_at = 1 WHERE customer_id IN (' . implode(', ', $customerIds) . ')');
    }

    private static function crm(Connection $conn): MysqlCustomerCrmRepository
    {
        return new MysqlCustomerCrmRepository(
            $conn,
            new MysqlCustomerRepository($conn),
            new MysqlCustomerFieldRepository($conn)
        );
    }

    private static function addAlias(int $customerId, string $value): int
    {
        $conn = self::conn();

        return $conn->transaction(static fn (): int => (new MysqlCustomerRepository($conn))
            ->addAlias(self::USER, $customerId, 'custom', $value, time()));
    }

    public function testANewAliasStampsTheCustomerAndOneAlreadyHeldDoesNot(): void
    {
        $a = self::customer();
        $b = self::customer();

        self::assertSame($a, self::addAlias($a, 'ana-1001'));
        self::assertGreaterThan(1, self::updatedAt($a), 'a new alias is a change to the customer');
        self::assertSame(1, self::updatedAt($b));

        self::unstamp($a);
        self::assertSame($a, self::addAlias($a, 'ana-1001'));
        self::assertSame(1, self::updatedAt($a), 'the alias it had already changes nothing');

        self::assertSame($a, self::addAlias($b, 'ana-1001'), 'the first owner keeps it');
        self::assertSame([1, 1], [self::updatedAt($a), self::updatedAt($b)]);
    }

    public function testDeletingAnAliasStampsTheCustomer(): void
    {
        $a = self::customer();
        $b = self::customer();
        self::addAlias($a, 'ana-1001');
        $result = self::q('SELECT alias_id FROM 202_customer_aliases WHERE customer_id = ' . $a);
        self::assertInstanceOf(\mysqli_result::class, $result);
        $aliasId = (int) $result->fetch_row()[0];
        self::unstamp($a);

        try {
            (new MysqlCustomerRepository(self::conn()))->deleteAlias(self::USER, $b, $aliasId);
            self::fail('another customer\'s alias is not deleted');
        } catch (RecordNotFoundException) {
        }
        self::assertSame([1, 1], [self::updatedAt($a), self::updatedAt($b)]);

        (new MysqlCustomerRepository(self::conn()))->deleteAlias(self::USER, $a, $aliasId);
        self::assertGreaterThan(1, self::updatedAt($a));
        self::assertSame(1, self::updatedAt($b));
    }

    public function testASaveOfOnlyAliasesOrCustomFieldsStampsTheCustomerWhenItChangesThem(): void
    {
        $conn = self::conn();
        $a = self::customer();
        $fields = new MysqlCustomerFieldRepository($conn);
        $fields->create(self::USER, ['field_key' => 'plan', 'field_type' => 'text']);
        $fields->create(self::USER, ['field_key' => 'seats', 'field_type' => 'number']);
        $save = static fn (array $body): int => self::crm($conn)->upsert(self::USER, ['customer_id' => $a] + $body);

        $steps = [
            'a new alias' => [['aliases' => [['type' => 'custom', 'value' => 'ana-1001']]], true],
            'the same alias' => [['aliases' => [['type' => 'custom', 'value' => 'ana-1001']]], false],
            'a new value' => [['custom_fields' => ['plan' => 'pro', 'seats' => 1.1]], true],
            'the same values' => [['custom_fields' => ['plan' => 'pro', 'seats' => 1.1]], false],
            'one value changed' => [['custom_fields' => ['seats' => 12]], true],
            'a value cleared' => [['custom_fields' => ['plan' => null]], true],
            'a value cleared again' => [['custom_fields' => ['plan' => null]], false],
        ];
        foreach ($steps as $step => [$body, $stamped]) {
            self::unstamp($a);
            self::assertSame($a, $save($body));
            if ($stamped) {
                self::assertGreaterThan(1, self::updatedAt($a), $step);
            } else {
                self::assertSame(1, self::updatedAt($a), $step);
            }
        }
    }

    public function testDeletingAFieldStampsTheCustomersThatHeldAValue(): void
    {
        $conn = self::conn();
        $holder = self::customer();
        $other = self::customer();
        $fields = new MysqlCustomerFieldRepository($conn);
        $fieldId = $fields->create(self::USER, ['field_key' => 'plan', 'field_type' => 'text']);
        self::crm($conn)->upsert(self::USER, ['customer_id' => $holder, 'custom_fields' => ['plan' => 'pro']]);
        self::unstamp($holder, $other);

        $fields->delete(self::USER, $fieldId);

        self::assertGreaterThan(1, self::updatedAt($holder));
        self::assertSame(1, self::updatedAt($other));
    }
}
