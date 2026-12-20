<?php

declare(strict_types=1);

namespace Tests\Apps;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Tracking202\Apps\AppIcons;

/**
 * A registration's icon written by AppIcons::store() stamps its updated_at
 * when the icon changes, byte for byte (base64 differing only in case is a
 * different image), and leaves it when the same icon is stored again.
 *
 * @group integration
 */
final class AppIconStampsUpdatedAtIntegrationTest extends TestCase
{
    private const USER = 990941;
    private const ICON = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk';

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
        $db->query("SET SESSION sql_mode='STRICT_TRANS_TABLES'");
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->query('DELETE FROM 202_app_registrations WHERE user_id = ' . self::USER);
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::$db->query('DELETE FROM 202_app_registrations WHERE user_id = ' . self::USER);
    }

    /** @return array{0: ?string, 1: int} the icon and updated_at */
    private static function row(int $id): array
    {
        self::assertNotNull(self::$db);
        $result = self::$db->query(
            'SELECT app_icon, updated_at FROM 202_app_registrations WHERE registration_id = ' . $id
        );
        self::assertInstanceOf(\mysqli_result::class, $result);
        $row = $result->fetch_row();
        self::assertIsArray($row);

        return [$row[0] === null ? null : (string) $row[0], (int) $row[1]];
    }

    private static function unstamp(int $id): void
    {
        self::assertNotNull(self::$db);
        self::assertTrue(
            self::$db->query('UPDATE 202_app_registrations SET updated_at = 1 WHERE registration_id = ' . $id)
        );
    }

    public function testAChangedIconStampsTheRegistrationAndTheSameIconDoesNot(): void
    {
        self::assertNotNull(self::$db);
        self::assertTrue(self::$db->query('INSERT INTO 202_app_registrations SET user_id = ' . self::USER
            . ", platform = 'ios', app_key = 'com.example.icon-" . uniqid() . "', app_name = 'Example',"
            . " app_token = '" . bin2hex(random_bytes(16)) . "', created_at = 1, updated_at = 1"));
        $id = (int) self::$db->insert_id;
        $icons = new AppIcons(new Connection(self::$db));

        $icons->store(self::USER, $id, self::ICON);
        [$icon, $updatedAt] = self::row($id);
        self::assertSame(self::ICON, $icon, 'a first icon is stored');
        self::assertGreaterThan(1, $updatedAt);

        self::unstamp($id);
        $icons->store(self::USER, $id, self::ICON);
        self::assertSame([self::ICON, 1], self::row($id), 'the same icon again changes nothing');

        $recased = substr(self::ICON, 0, -4) . strtoupper(substr(self::ICON, -4));
        $icons->store(self::USER, $id, $recased);
        [$icon, $updatedAt] = self::row($id);
        self::assertSame($recased, $icon, 'base64 differing only in case is another icon');
        self::assertGreaterThan(1, $updatedAt);

        self::unstamp($id);
        $icons->store(self::USER + 1, $id, self::ICON);
        self::assertSame([$recased, 1], self::row($id), 'another account writes nothing');
    }
}
