<?php

declare(strict_types=1);

namespace Tests\Auth;

use PHPUnit\Framework\TestCase;
use Prosper202\User\SignInLog;
use Prosper202\User\SignInOutcome;
use Tests\Support\Property;

/**
 * The per-account sign-in throttle counts a failed attempt under every
 * spelling the sign-in finds the account by (documentation/invariants/auth.md,
 * AUTH-11; CLAUDE.md #30).
 *
 * The sign-in finds the account with `202_users.user_name = ?` and the
 * throttle counts with `202_users_log.user_name = ?`: two columns, each
 * compared under its own collation. Were the log's the stricter one (a
 * binary column, say), a guesser would get ten tries for each of `admin`,
 * `Admin`, `ADMIN`, `ádmin`. For an account name and every spelling of it by
 * case and accent (128 of them), the real statements run on a real server:
 * whichever spellings the sign-in's lookup finds the account by, ten failures
 * logged under one of them stop an attempt under any other.
 *
 * @group integration
 */
final class SignInThrottleCountsEveryNameIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 995031;
    private const NAME = 'invai';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        require_once dirname(__DIR__, 2) . '/202-config/functions-auth.php';
        self::cleanUp();
        self::row('202_users', [
            'user_id' => self::USER, 'user_name' => self::NAME, 'user_pass' => 'x',
            'user_email' => 'invai@example.com', 'user_dash_email' => '', 'user_time_register' => 0,
            'install_hash' => '', 'user_hash' => '',
        ]);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
        }
    }

    private static function cleanUp(): void
    {
        self::q('DELETE FROM 202_users WHERE user_id = ' . self::USER);
        self::q("DELETE FROM 202_users_log WHERE user_name LIKE 'inv%' OR user_name LIKE '_nv%'");
    }

    /** @return list<string> every spelling of NAME by case, and by an accent on its vowels */
    private static function spellings(): array
    {
        $choices = [
            ['i', 'I', 'í', 'Í'],
            ['n', 'N'],
            ['v', 'V'],
            ['a', 'A', 'á', 'Ä'],
            ['i', 'I'],
        ];
        $spellings = [''];
        foreach ($choices as $letters) {
            $next = [];
            foreach ($spellings as $prefix) {
                foreach ($letters as $letter) {
                    $next[] = $prefix . $letter;
                }
            }
            $spellings = $next;
        }

        return $spellings;
    }

    /** Whether the sign-in's lookup finds the account by $name: its comparison, on its column. */
    private static function findsTheAccount(string $name): bool
    {
        $stmt = self::$db->prepare('SELECT 1 FROM 202_users u WHERE u.user_name = ? AND u.user_id = ' . self::USER);
        self::assertNotFalse($stmt);
        $stmt->bind_param('s', $name);
        self::assertTrue($stmt->execute());
        $found = $stmt->get_result()->num_rows === 1;
        $stmt->close();

        return $found;
    }

    public function testTenFailuresUnderOneSpellingStopEverySpellingTheSignInAccepts(): void
    {
        $db = self::requireScratch();
        $spellings = self::spellings();
        self::assertCount(128, $spellings);
        $accepted = array_values(array_filter($spellings, self::findsTheAccount(...)));
        // The account's own name, and at least its other cases.
        self::assertContains(self::NAME, $accepted);
        self::assertGreaterThanOrEqual(32, count($accepted));

        $log = SignInLog::on($db);
        $checked = 0;
        Property::exhaust(
            'ten failures logged under a spelling the sign-in accepts throttle every other such spelling',
            $accepted,
            static function (string $guessedAs) use ($db, $log, $accepted, &$checked): void {
                self::q("DELETE FROM 202_users_log WHERE user_name LIKE 'inv%' OR user_name LIKE '_nv%'");
                self::assertFalse(\AUTH::is_rate_limited($db, $guessedAs, ''), "'$guessedAs' before any failure");
                for ($i = 0; $i < \AUTH::RATE_LIMIT_MAX_PER_USER; $i++) {
                    $log->append($guessedAs, '192.0.2.' . $i, SignInOutcome::Failed, [], '');
                }
                foreach ($accepted as $other) {
                    $checked++;
                    self::assertTrue(
                        \AUTH::is_rate_limited($db, $other, ''),
                        "ten failures as '$guessedAs' leave '$other' unthrottled"
                    );
                }
                // Whitespace at the ends is not part of the name.
                self::assertTrue(\AUTH::is_rate_limited($db, " $guessedAs\t", ''));
            }
        );
        self::assertSame(count($accepted) ** 2, $checked);
    }

    /** Nine failures, or ten that passed or were not completed, stop nobody. */
    public function testOnlyTenFailuresThrottle(): void
    {
        $db = self::requireScratch();
        $log = SignInLog::on($db);
        self::q("DELETE FROM 202_users_log WHERE user_name LIKE 'inv%' OR user_name LIKE '_nv%'");
        for ($i = 0; $i < \AUTH::RATE_LIMIT_MAX_PER_USER - 1; $i++) {
            $log->append(self::NAME, '192.0.2.1', SignInOutcome::Failed, [], '');
            $log->append(self::NAME, '192.0.2.1', SignInOutcome::Passed, [], '');
            $log->append(self::NAME, '192.0.2.1', SignInOutcome::NotCompleted, [], '');
        }
        self::assertFalse(\AUTH::is_rate_limited($db, self::NAME, ''));
        $log->append(self::NAME, '192.0.2.1', SignInOutcome::Failed, [], '');
        self::assertTrue(\AUTH::is_rate_limited($db, self::NAME, ''));
    }
}
