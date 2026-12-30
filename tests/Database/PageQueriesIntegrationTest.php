<?php

declare(strict_types=1);

namespace Tests\Database;

use mysqli;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Database\PageQueries;

/**
 * PageQueries against a real server: a bound read answers what the same
 * statement through query() answers, since the pages compare a column with
 * '1' and hand it to htmlentities() under strict_types.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*); it writes
 * only its own table.
 *
 * @group integration
 */
final class PageQueriesIntegrationTest extends TestCase
{
    private const TABLE = 'p202_page_queries_probe';

    private static ?mysqli $db = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        // The pages' error mode (connect.php): a failed statement answers false.
        mysqli_report(MYSQLI_REPORT_STRICT);
        self::$db = new mysqli(
            $host,
            (string) getenv('P202_TEST_DB_USER'),
            (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::$db->set_charset('utf8mb4');
        self::sql('DROP TABLE IF EXISTS ' . self::TABLE);
        self::sql('CREATE TABLE ' . self::TABLE . ' (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, flag TINYINT(1) NOT NULL,'
            . ' big BIGINT UNSIGNED NOT NULL, money DECIMAL(10,5) NOT NULL, day DATE NULL, at DATETIME NULL, name VARCHAR(50) NOT NULL,'
            . " kind ENUM('a','b') NOT NULL, note TEXT NULL) ENGINE=InnoDB");
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::sql('DROP TABLE IF EXISTS ' . self::TABLE);
            self::$db->close();
        }
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No scratch database configured (P202_TEST_DB_HOST).');
        }
        self::sql('DELETE FROM ' . self::TABLE);
    }

    public function testABoundReadAnswersWhatQueryAnswered(): void
    {
        self::sql('INSERT INTO ' . self::TABLE . ' (id, flag, big, money, day, at, name, kind, note) VALUES'
            . " (1, 1, 18446744073709551615, 1.5, '2026-12-27', '2026-12-27 01:02:03', 'O''Hara \\\\ 100% \"é\"', 'b', NULL),"
            . " (2, 0, 0, -0.00001, NULL, NULL, '', 'a', '0')");
        $sql = 'SELECT *, COUNT(*) OVER () AS n, id / 3 AS third, NULL AS none FROM ' . self::TABLE . ' WHERE id >= ? ORDER BY id';

        $result = self::sql(str_replace('?', '1', $sql));
        self::assertInstanceOf(\mysqli_result::class, $result);
        $plain = $result->fetch_all(MYSQLI_ASSOC);
        self::assertSame('1', $plain[0]['flag']);

        $queries = new PageQueries(self::$db);
        self::assertSame($plain, $queries->rows($sql, 'i', [1]));
        self::assertSame($plain[0], $queries->row($sql, 'i', [1]));
        self::assertSame([$plain[1]], $queries->rows('SELECT * , 2 AS n, id / 3 AS third, NULL AS none FROM ' . self::TABLE . ' WHERE flag = 0'));
    }

    public function testNoRowIsNullAndNoRowsIsAnEmptyList(): void
    {
        $queries = new PageQueries(self::$db);
        self::assertNull($queries->row('SELECT id FROM ' . self::TABLE . ' WHERE id = ?', 'i', [9]));
        self::assertSame([], $queries->rows('SELECT id FROM ' . self::TABLE . ' WHERE id = ?', 'i', [9]));
    }

    public function testAWriteAnswersItsRowsAndAnInsertItsId(): void
    {
        $queries = new PageQueries(self::$db);
        $insert = 'INSERT INTO ' . self::TABLE . ' (flag, big, money, name, kind, note) VALUES (?, 0, 0, ?, "a", ?)';
        $quoted = "x' OR '1'='1";
        $first = $queries->insert($insert, 'iss', [1, $quoted, null]);
        $second = $queries->insert($insert, 'iss', [1, 'b', 'n']);
        self::assertSame($first + 1, $second);
        self::assertSame(['name' => $quoted, 'note' => null], $queries->row('SELECT name, note FROM ' . self::TABLE . ' WHERE id = ?', 'i', [$first]));

        $update = 'UPDATE ' . self::TABLE . ' SET flag = 0 WHERE flag = ?';
        self::assertSame(2, $queries->write($update, 'i', [1]));
        self::assertSame(0, $queries->write($update, 'i', [1]));
    }

    public function testAFailureIsThrownNotAnEmptyAnswer(): void
    {
        $queries = new PageQueries(self::$db);
        foreach (['rows', 'row', 'write', 'insert'] as $method) {
            $thrown = null;
            try {
                $queries->$method('SELECT nothing_named_this FROM ' . self::TABLE);
            } catch (QueryException $thrown) {
            }
            self::assertInstanceOf(QueryException::class, $thrown, $method);
            self::assertStringContainsString('nothing_named_this', $thrown->getMessage());
        }
        // One that prepares and fails as it runs.
        $this->expectException(QueryException::class);
        $queries->write('INSERT INTO ' . self::TABLE . ' (id, flag, big, money, name, kind) VALUES (?, 0, 0, 0, "a", "a"), (?, 0, 0, 0, "b", "a")', 'ii', [5, 5]);
    }

    private static function sql(string $sql): \mysqli_result|bool
    {
        $result = self::$db->query($sql);
        self::assertNotFalse($result, self::$db->error);

        return $result;
    }
}
