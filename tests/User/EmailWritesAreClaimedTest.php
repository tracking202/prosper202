<?php

declare(strict_types=1);

namespace Tests\User;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * SEQC-U02 (documentation/invariants/seq-c-attribution.md): 202_users has
 * no UNIQUE key on user_email, so no new duplicate is made only while every
 * write of the email runs under Prosper202\User\EmailClaim. Every file that
 * names user_email and writes 202_users is listed: one that writes the
 * email holds the claim, a helper names the callers that hold it for it,
 * and any other says why it writes no email. A new writer fails here until
 * it is decided.
 *
 * A floor: the claim is asked of the file's text (EmailClaim::run( before
 * each call of a helper), not of every path through it; the explorations in
 * UserNameTakenUnderTwoRequestsIntegrationTest execute the API's.
 */
final class EmailWritesAreClaimedTest extends TestCase
{
    /** file => why: the file writes an email and holds EmailClaim::run() itself */
    private const CLAIMS = [
        'api/v3/Controllers/UsersController.php' => 'POST /users and PUT /users/{id} (emailClaimed())',
        '202-account/account.php' => 'Personal settings, with and without the personal-settings permission',
        '202-config/User/MysqlUserRepository.php' => 'create() and update() with user_email',
    ];

    /** file => the helpers in it that write the email; every call of one in served code is inside EmailClaim::run() */
    private const HELPERS = [
        '202-config/functions-account-ui.php' => ['p202_account_save_user', 'p202_account_save_profile'],
    ];

    /** file => why it is not a claimed writer */
    private const NOT_CLAIMED = [
        '202-config/User/InstallAccount.php' => 'the install\'s first account, made while 202_users holds none; a concurrent install of the same account finishes it (INSERT IGNORE, read back by name)',
        '202-config/functions-tracking202.php' => 'writes user_public_publisher_id only',
        '202-lost-pass.php' => 'writes the reset key and its time; reads the account by user name and email, which the UNIQUE user name makes one account',
    ];

    /** @return list<string> files that name user_email and write 202_users */
    private static function writers(): array
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $file => $source) {
            if (str_starts_with($file, 'vendor/') || str_starts_with($file, 'go-cli/')) {
                continue;
            }
            if (str_contains($source, 'user_email')
                && preg_match('/(?:INSERT(?:\s+IGNORE)?\s+INTO|UPDATE|REPLACE\s+INTO)\s+`?202_users`?[\s(]/i', $source) === 1) {
                $found[] = $file;
            }
        }
        sort($found);

        return $found;
    }

    public function testEveryFileThatWritesUsersAndNamesTheEmailIsDecided(): void
    {
        $listed = [...array_keys(self::CLAIMS), ...array_keys(self::HELPERS), ...array_keys(self::NOT_CLAIMED)];
        sort($listed);
        self::assertSame($listed, self::writers(), 'A file writes 202_users and names user_email and is not listed (or a listed one no longer does). '
            . 'Run its email write under Prosper202\\User\\EmailClaim::run() and list it, or say why it writes no email.');
    }

    public function testEachClaimingFileHoldsTheClaim(): void
    {
        $root = SourceScan::repoRoot();
        foreach (array_keys(self::CLAIMS) as $file) {
            self::assertStringContainsString('EmailClaim::run(', (string) file_get_contents($root . '/' . $file), $file);
        }
    }

    public function testEveryServedCallOfAHelperIsInsideTheClaim(): void
    {
        $calls = 0;
        foreach (SourceScan::phpFiles() as $file => $source) {
            if (str_starts_with($file, 'vendor/') || isset(self::HELPERS[$file])) {
                continue;
            }
            foreach (array_merge(...array_values(self::HELPERS)) as $helper) {
                $offset = 0;
                while (($at = strpos($source, $helper . '(', $offset)) !== false) {
                    $offset = $at + 1;
                    $calls++;
                    // The statement the call is in, back to the previous `;` or `{`.
                    $start = max((int) strrpos(substr($source, 0, $at), ';'), (int) strrpos(substr($source, 0, $at), '{'));
                    self::assertStringContainsString('EmailClaim::run(', substr($source, $start, $at - $start), "$file calls $helper() outside EmailClaim::run()");
                }
            }
        }
        self::assertGreaterThanOrEqual(2, $calls, 'the scan finds the helpers\' calls');
    }
}
