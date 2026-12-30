<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Support\RedactedError;
use PHPUnit\Framework\TestCase;

final class RedactedErrorTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/202-config/mysql-error-args.php';
    }

    /** @return array<string, array{string, string}> */
    public static function statements(): array
    {
        return [
            'as recorded now' => [
                "SELECT * FROM 202_clicks WHERE click_id=? AND user_id = ?",
                'SELECT * FROM 202_clicks WHERE click_id=? AND user_id = ?',
            ],
            'as recorded before 1.9.79' => [
                "UPDATE 202_users_pref SET user_api_key = 'k3y' WHERE user_id = 7",
                'UPDATE 202_users_pref SET user_api_key = ? WHERE user_id = ?',
            ],
            'numbers in lists, negative, fractions, hex and exponents' => [
                'INSERT INTO `202_ips` VALUES (3232235777,-4, 1.50,0xC0A80101,1e9) LIMIT 10',
                'INSERT INTO `202_ips` VALUES (?,-?, ?,?,?) LIMIT ?',
            ],
            'names that hold digits' => [
                'SELECT c1.c4_id, 2up.x FROM 202_tracking_c1 c1, t.2b',
                'SELECT c1.c4_id, 2up.x FROM 202_tracking_c1 c1, t.2b',
            ],
        ];
    }

    /** @dataProvider statements */
    public function testAStatementKeepsItsNamesAndNoValue(string $stored, string $shown): void
    {
        self::assertSame($shown, RedactedError::statement($stored));
    }

    /** @return array<string, array{string, string}> */
    public static function messages(): array
    {
        return [
            'a missing table, without the database' => [
                "Table 'acme_p202.202_clicks' doesn't exist", "Table '202_clicks' doesn't exist",
            ],
            'with its errno' => [
                "Table 'acme_p202.202_clicks' doesn't exist [errno 1146]",
                "Table '202_clicks' doesn't exist [errno 1146]",
            ],
            'a key as recorded now' => ["Duplicate entry ? for key 'uk_name'", "Duplicate entry ? for key 'uk_name'"],
            'a key as recorded before 1.9.79' => [
                "Duplicate entry 'ann@example.com' for key 'uk_name'", "Duplicate entry ? for key 'uk_name'",
            ],
            'a column that takes no null' => ["Column 'user_id' cannot be null", "Column 'user_id' cannot be null"],
            'a value' => [
                "Incorrect integer value: '203.0.113.9' for column 'ip_id' at row 1",
                'Incorrect integer value: ? at row 1',
            ],
            'a syntax error' => [
                "You have an error in your SQL syntax; the right syntax to use near 'O'Brien' at line 1",
                'You have an error in your SQL syntax; the right syntax to use near ? at line 1',
            ],
            'a refused sign-in' => [
                "Access denied for user 'acme'@'10.0.0.4' (using password: YES)",
                'Access denied for user ? (using password: YES)',
            ],
            'a name sentence with more after it' => [
                "Column 'a' cannot be null and 'secret'", 'Column ?',
            ],
            'nothing quoted' => ['MySQL server has gone away', 'MySQL server has gone away'],
        ];
    }

    /** @dataProvider messages */
    public function testAMessageKeepsNamesAndNoValue(string $stored, string $shown): void
    {
        self::assertSame($shown, RedactedError::message($stored));
    }

    public function testWhatIsNotUtf8CanStillBeSentAsJson(): void
    {
        self::assertNotFalse(json_encode(RedactedError::statement("SELECT \xE9 FROM 202_clicks"), JSON_THROW_ON_ERROR));
        self::assertNotFalse(json_encode(RedactedError::message("gone \xE9 away"), JSON_THROW_ON_ERROR));
    }
}
