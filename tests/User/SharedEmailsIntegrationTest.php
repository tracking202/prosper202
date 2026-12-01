<?php

declare(strict_types=1);

namespace Tests\User;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\User\EmailClaim;
use Prosper202\User\EmailTaken;
use Prosper202\User\SharedEmails;

/**
 * SEQC-U02: emails a database already holds on more than one account are
 * counted, as the column compares them, and changed by nothing; and a claim
 * refuses an email another account holds in any case the column folds, while
 * the account's own row is not "another".
 *
 * @group integration
 */
final class SharedEmailsIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USERS = [874301 => 'Shared@Example.com', 874302 => 'shared@example.com', 874303 => 'own@example.com', 874304 => '', 874305 => ''];

    public static function setUpBeforeClass(): void
    {
        if (self::connectScratch()) {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
        foreach (self::USERS as $id => $email) {
            self::user($id);
            self::q("UPDATE 202_users SET user_email = " . self::str($email) . " WHERE user_id = $id");
        }
    }

    protected function tearDown(): void
    {
        self::cleanUp();
    }

    private static function cleanUp(): void
    {
        self::q('DELETE FROM 202_users WHERE user_id IN (' . implode(',', array_keys(self::USERS)) . ')');
    }

    /** @return array<int, string> */
    private static function emails(): array
    {
        $out = [];
        foreach (self::$db->query('SELECT user_id, user_email FROM 202_users WHERE user_id IN (' . implode(',', array_keys(self::USERS)) . ') ORDER BY user_id')->fetch_all() as [$id, $email]) {
            $out[(int) $id] = (string) $email;
        }

        return $out;
    }

    public function testSharedEmailsAreCountedAsTheColumnComparesThemAndLeftAsTheyAre(): void
    {
        $conn = new Connection(self::$db);
        self::assertSame(['emails' => 1, 'accounts' => 2], SharedEmails::count($conn), 'two cases of one email are one email; empty is no email');
        self::assertStringStartsWith('1 email address(es) are each held by more than one account (2 accounts in all).', (string) SharedEmails::report($conn));
        self::assertSame(self::USERS, self::emails(), 'nothing was changed');
    }

    public function testAClaimRefusesAnEmailAnotherAccountHoldsInAnyCase(): void
    {
        $conn = new Connection(self::$db);
        $ran = false;
        foreach (['OWN@example.com', 'own@EXAMPLE.com', 'own@example.com '] as $email) {
            try {
                EmailClaim::run($conn, $email, 874301, static function () use (&$ran): void {
                    $ran = true;
                });
                self::fail("$email was claimed while account 874303 holds it");
            } catch (EmailTaken) {
            }
        }
        self::assertFalse($ran, 'the write did not run');
        self::assertSame('ok', EmailClaim::run($conn, 'OWN@example.com', 874303, static fn (): string => 'ok'), 'an account\'s own email is not another\'s');
        self::assertSame('ok', EmailClaim::run($conn, 'new@example.com', null, static fn (): string => 'ok'));
        self::assertNull(self::$db->query("SELECT IS_USED_LOCK('" . EmailClaim::lockName($conn, 'own@example.com') . "')")->fetch_row()[0], 'the lock is let go');
        self::assertSame(EmailClaim::lockName($conn, 'Own@Example.com'), EmailClaim::lockName($conn, 'own@example.com '), 'one lock for one email as the column compares it');
        self::assertNotSame(EmailClaim::lockName($conn, 'own@example.com'), EmailClaim::lockName($conn, 'own2@example.com'));
    }

    public function testAClaimInsideATransactionIsRefused(): void
    {
        $conn = new Connection(self::$db);
        $this->expectException(\LogicException::class);
        $conn->transaction(static fn () => EmailClaim::run($conn, 'x@example.com', null, static fn () => null));
    }
}
