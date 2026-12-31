<?php

declare(strict_types=1);

namespace Tests\User;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;
use Tests\Support\SqlJoinScan;

/**
 * A removed user's row stays, with its email: a read of 202_users by email, or
 * by a reset key mailed to one, passes removed users over. Three of the four
 * "is this email taken" checks did not, so the address could never be given to
 * another user, and "Lost password" mailed a link for a user who was removed.
 *
 * Reads the SQL written in the source; a condition built at runtime is not seen.
 */
final class EmailLookupsSkipRemovedUsersTest extends TestCase
{
    /** file => reads found, so a scan that stops seeing them fails */
    private const READS = [
        '202-account/account.php' => 2,
        '202-account/user-management.php' => 1,
        '202-lost-pass.php' => 1,
        '202-pass-reset.php' => 1,
        'api/v3/Controllers/UsersController.php' => 1,
    ];

    /** @return array{int, list<int>} the reads, and the lines of those that take a removed user */
    private static function scan(string $source): array
    {
        $reads = 0;
        $open = [];
        foreach (SqlJoinScan::chains($source) as $chain) {
            $sql = str_replace('`', '', $chain['text']);
            if (
                preg_match('/\bSELECT\b.*\bFROM\s+202_users\b/is', $sql) !== 1
                || preg_match('/\b(?:user_email|user_pass_key)\s*(?:=|<=>|\bIN\b|\bLIKE\b)/i', $sql) !== 1
            ) {
                continue;
            }
            $reads++;
            if (preg_match('/\bAND\s+(?:\w+\.)?user_deleted\s*(?:!=\s*1|<>\s*1|=\s*0)\b/i', $sql) !== 1) {
                $open[] = $chain['line'];
            }
        }

        return [$reads, $open];
    }

    public function testEveryReadByEmailOrResetKeyPassesRemovedUsersOver(): void
    {
        $reads = [];
        $open = [];
        foreach (SourceScan::phpFiles() as $file => $source) {
            if (!str_contains($source, '202_users')) {
                continue;
            }
            [$found, $lines] = self::scan($source);
            if ($found > 0) {
                $reads[$file] = $found;
            }
            foreach ($lines as $line) {
                $open[] = "$file:$line";
            }
        }
        ksort($reads);

        self::assertSame([], $open, 'reads a user by email or reset key without `AND user_deleted != 1`');
        self::assertSame(self::READS, $reads);
    }

    /** @dataProvider shapes */
    public function testTheScanSeesTheRead(string $sql, bool $open): void
    {
        self::assertSame([1, $open ? [2] : []], self::scan("<?php\n\$sql = $sql;"));
    }

    /** @return array<string, array{string, bool}> */
    public static function shapes(): array
    {
        return [
            'one literal' => ["'SELECT user_id FROM 202_users WHERE user_email = ?'", true],
            'joined' => ["'SELECT user_id FROM 202_users' . ' WHERE user_email = ?'", true],
            'interpolated' => ['"SELECT user_id FROM `202_users` WHERE `user_email`=\'$email\'"', true],
            'a reset key' => ["\"SELECT * FROM 202_users WHERE user_pass_key='\" . \$key . \"'\"", true],
            'selected, not asked' => ["'SELECT user_deleted FROM 202_users WHERE user_email = ?'", true],
            'asks for the removed' => ["'SELECT user_id FROM 202_users WHERE user_email = ? AND user_deleted = 1'", true],
            'asks' => ["'SELECT user_id FROM 202_users u WHERE u.user_email = ? AND u.user_deleted <> 1'", false],
            'asks for 0' => ["'SELECT user_id FROM 202_users WHERE user_email = ? AND user_deleted = 0 LIMIT 1'", false],
        ];
    }
}
