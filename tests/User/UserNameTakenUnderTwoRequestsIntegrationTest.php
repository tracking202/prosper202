<?php

declare(strict_types=1);

namespace Tests\User;

use Api\V3\Controllers\UsersController;
use Api\V3\ErrorCode;
use Api\V3\Exception\ConflictException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Tests\Support\StatementSchedules;
use Tests\Support\SteppedActors;

/**
 * Two requests that ask for one sign-in name at once (POST /users twice, or
 * two PUT /users/{id} renames): under every order of their statements one
 * is answered and the other is the conflict a request after it gets, 409
 * name_taken, never a server failure. Both pass takenByAnother() before
 * either writes; the UNIQUE key on user_name decides, and the loser asks
 * the table who holds the name with a locking read.
 *
 * @group integration
 */
final class UserNameTakenUnderTwoRequestsIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;
    use SteppedActors;

    private const NAME = 'seqc-same-name';
    private const EMAIL = 'seqc.same@example.com';
    private const A = 874101;
    private const B = 874102;

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/202-config/functions-auth.php';
        if (self::connectScratch()) {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            self::openActors('A', 'B');
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::restActors();
            self::cleanUp();
        }
        self::closeActors();
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    private static function cleanUp(): void
    {
        $ids = self::$db->query("SELECT user_id FROM 202_users WHERE user_name IN ('" . self::NAME . "', 'seqc-a', 'seqc-b', 'seqc-mail-a', 'seqc-mail-b')"
            . " OR user_email = '" . self::EMAIL . "' OR user_id IN (" . self::A . ', ' . self::B . ')');
        $users = array_map(static fn (array $r): int => (int) $r[0], $ids->fetch_all());
        if ($users !== []) {
            $in = implode(',', $users);
            foreach (['202_attribution_models', '202_users_pref', '202_users'] as $table) {
                self::q("DELETE FROM $table WHERE user_id IN ($in)");
            }
        }
    }

    /** @return callable(): \ArrayObject<string, mixed> */
    private static function fresh(bool $twoUsers): callable
    {
        return static function () use ($twoUsers): \ArrayObject {
            self::restActors();
            self::cleanUp();
            if ($twoUsers) {
                foreach ([self::A => 'seqc-a', self::B => 'seqc-b'] as $id => $name) {
                    self::user($id);
                    self::q("UPDATE 202_users SET user_name = '$name', user_email = '$name@example.com' WHERE user_id = $id");
                }
            }

            return new \ArrayObject();
        };
    }

    /** For the name: its check and the writes of 202_users, and COMMIT. */
    private static function stops(string $statement): bool
    {
        return $statement === 'COMMIT' || (str_contains($statement, '202_users') && !Connection::isPlainRead($statement))
            || str_contains($statement, 'user_name = ?');
    }

    /** For the email: its checks, its lock, the writes of 202_users, and COMMIT. */
    private static function emailStops(string $statement): bool
    {
        return $statement === 'COMMIT' || str_contains($statement, 'user_email = ?') || str_contains($statement, 'GET_LOCK(')
            || str_contains($statement, 'RELEASE_LOCK(') || preg_match('/^\s*(INSERT INTO|UPDATE) 202_users\b/', $statement) === 1;
    }

    /** @param array<string, array{0: string, 1: mixed}> $ended */
    private static function assertOneAnsweredAndOneTaken(array $ended): void
    {
        $refused = array_filter($ended, static fn (array $e): bool => $e[0] === 'threw');
        self::assertCount(1, $refused, 'one of the two is answered: ' . json_encode(array_map(
            static fn (array $e): string => $e[0] === 'threw' ? $e[1]::class . ': ' . $e[1]->getMessage() : 'returned',
            $ended
        )));
        $e = array_values($refused)[0][1];
        self::assertInstanceOf(ConflictException::class, $e, $e::class . ': ' . $e->getMessage());
        self::assertSame(ErrorCode::NAME_TAKEN, $e->errorCode());
        self::assertSame(409, $e->getHttpStatus());
        self::assertSame('1', (string) self::$db->query("SELECT COUNT(*) FROM 202_users WHERE user_name = '" . self::NAME . "'")->fetch_row()[0]);
    }

    public function testTwoCreatesWithOneNameAreOneUserAndOneConflict(): void
    {
        $create = static fn (string $who): callable => static fn (\ArrayObject $w): array => (new UsersController(self::actor($who)))->create([
            'user_name' => self::NAME, 'user_email' => strtolower($who) . '@example.com', 'user_pass' => 'a long password',
        ]);
        $seen = StatementSchedules::explore(
            'two users created with one name are one user and one conflict',
            self::fresh(false),
            ['A' => $create('A'), 'B' => $create('B')],
            static function (\ArrayObject $w, array $ended): void {
                self::assertOneAnsweredAndOneTaken($ended);
            },
            null,
            self::stops(...)
        );
        self::assertGreaterThan(0, $seen['waits'], 'some schedule has the second insert meet the first one\'s key');
    }

    public function testTwoRenamesToOneNameAreOneRenameAndOneConflict(): void
    {
        $rename = static fn (string $who, int $id): callable => static fn (\ArrayObject $w): array => (new UsersController(self::actor($who)))->update($id, ['user_name' => self::NAME]);
        $seen = StatementSchedules::explore(
            'two users renamed to one name are one rename and one conflict',
            self::fresh(true),
            ['A' => $rename('A', self::A), 'B' => $rename('B', self::B)],
            static function (\ArrayObject $w, array $ended): void {
                self::assertOneAnsweredAndOneTaken($ended);
            },
            null,
            self::stops(...)
        );
        self::assertGreaterThan(0, $seen['waits']);
    }

    /**
     * SEQC-U02 (documentation/invariants/seq-c-attribution.md): one email
     * asked for by two accounts at once, as the column compares it (case
     * folded), is one account with it and one refusal (422 user_email), by
     * create and by update.
     *
     * @param array<string, array{0: string, 1: mixed}> $ended
     */
    private static function assertOneHasTheEmail(array $ended): void
    {
        $refused = array_filter($ended, static fn (array $e): bool => $e[0] === 'threw');
        self::assertCount(1, $refused, 'one of the two is answered: ' . json_encode(array_map(
            static fn (array $e): string => $e[0] === 'threw' ? $e[1]::class . ': ' . $e[1]->getMessage() : 'returned',
            $ended
        )));
        $e = array_values($refused)[0][1];
        self::assertInstanceOf(\Api\V3\Exception\ValidationException::class, $e, $e::class . ': ' . $e->getMessage());
        self::assertSame('Another account has this email', $e->getFieldErrors()['user_email'] ?? null);
        self::assertSame('1', (string) self::$db->query("SELECT COUNT(*) FROM 202_users WHERE user_email = '" . self::EMAIL . "'")->fetch_row()[0]);
    }

    public function testTwoCreatesWithOneEmailAreOneAccountWithItAndOneRefusal(): void
    {
        $create = static fn (string $who, string $email): callable => static fn (\ArrayObject $w): array => (new UsersController(self::actor($who)))->create([
            'user_name' => 'seqc-mail-' . strtolower($who), 'user_email' => $email, 'user_pass' => 'a long password',
        ]);
        $seen = StatementSchedules::explore(
            'two users created with one email (as the column compares it) are one with it and one refusal',
            self::fresh(false),
            ['A' => $create('A', self::EMAIL), 'B' => $create('B', strtoupper(self::EMAIL))],
            static function (\ArrayObject $w, array $ended): void {
                self::assertOneHasTheEmail($ended);
            },
            null,
            self::emailStops(...)
        );
        self::assertGreaterThan(5, $seen['schedules']);
    }

    public function testTwoUpdatesToOneEmailAreOneAccountWithItAndOneRefusal(): void
    {
        $update = static fn (string $who, int $id, string $email): callable => static fn (\ArrayObject $w): array => (new UsersController(self::actor($who)))->update($id, ['user_email' => $email]);
        $seen = StatementSchedules::explore(
            'two users given one email at once are one with it and one refusal',
            self::fresh(true),
            ['A' => $update('A', self::A, self::EMAIL), 'B' => $update('B', self::B, ucfirst(self::EMAIL))],
            static function (\ArrayObject $w, array $ended): void {
                self::assertOneHasTheEmail($ended);
            },
            null,
            self::emailStops(...)
        );
        self::assertGreaterThan(5, $seen['schedules']);
    }
}
