<?php

declare(strict_types=1);

namespace Tests\Auth;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\User\PasswordChange;

/**
 * No remember-me key outlives a change that ends the user's sign-ins, also
 * when the sign-in that stores it was under way while the change committed
 * (documentation/invariants/auth.md, AUTH-07).
 *
 * 202-login.php reads the user (AUTH::authenticate()), asks the survey
 * service, and only then stores the key (AUTH::remember_me_on_auth()). A new
 * password committed in between deleted the user's keys before this one
 * existed, so the old password's sign-in left a key, and its cookie signed
 * in after the password was changed to lock that sign-in out.
 *
 * The sign-in runs as 202-login.php runs it, in a process of its own
 * (fixtures/sign-in-runner.php), in each order against the change: the
 * change between its read and its key, the change while the sign-in waits on
 * the change's locks (both sides of the delete), and the change after it.
 * tests/proofs/auth/remember_me_race.py explores every order of the steps.
 *
 * @group integration
 */
final class SignInAcrossAChangeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 995001;
    private const NAME = 'inv995001';
    private const PASS = 'the old password';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        require_once dirname(__DIR__, 2) . '/202-config/functions-auth.php';
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::q('DELETE FROM 202_users WHERE user_id = ' . self::USER);
            self::q('DELETE FROM 202_auth_keys WHERE user_id = ' . self::USER);
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::q('DELETE FROM 202_users WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_auth_keys WHERE user_id = ' . self::USER);
        self::row('202_users', [
            'user_id' => self::USER, 'user_name' => self::NAME, 'user_pass' => hash_user_pass(self::PASS),
            'user_email' => 'inv995001@example.com', 'user_dash_email' => '', 'user_time_register' => 0,
            'install_hash' => '', 'user_hash' => '', 'secret_key' => str_repeat('k', 48),
        ]);
    }

    private static function keys(): int
    {
        $result = self::$db->query('SELECT COUNT(*) FROM 202_auth_keys WHERE user_id = ' . self::USER);
        self::assertInstanceOf(\mysqli_result::class, $result);

        return (int) $result->fetch_row()[0];
    }

    private static function generation(): int
    {
        $result = self::$db->query('SELECT user_session_generation FROM 202_users WHERE user_id = ' . self::USER);
        self::assertInstanceOf(\mysqli_result::class, $result);

        return (int) $result->fetch_row()[0];
    }

    /**
     * Starts the sign-in; the process, its pipes and the file it creates once it is connected.
     *
     * @return array{resource, array<int, resource>, string}
     */
    private static function startSignIn(string $between): array
    {
        $started = tempnam(sys_get_temp_dir(), 'p202-sir-');
        self::assertIsString($started);
        unlink($started);
        $env = getenv();
        $env['P202_SIR_NAME'] = self::NAME;
        $env['P202_SIR_PASS'] = self::PASS;
        $env['P202_SIR_BETWEEN'] = $between;
        $env['P202_SIR_STARTED'] = $started;
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', __DIR__ . '/fixtures/sign-in-runner.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env
        );
        self::assertIsResource($proc);

        return [$proc, $pipes, $started];
    }

    /**
     * @param array{resource, array<int, resource>, string} $signIn
     * @return array{accepted: bool, generation: ?int, uncaught: ?string}
     */
    private static function finishSignIn(array $signIn): array
    {
        [$proc, $pipes, $started] = $signIn;
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), $stdout . $stderr);
        if (is_file($started)) {
            unlink($started);
        }
        self::assertSame(1, preg_match('/^@@RESULT (.*)$/m', $stdout, $m), $stdout . $stderr);
        $result = json_decode($m[1], true);
        self::assertIsArray($result);
        self::assertNull($result['uncaught'], $stderr);

        return $result;
    }

    private static function waitUntilStarted(string $started): void
    {
        for ($i = 0; $i < 200 && !is_file($started); $i++) {
            usleep(50000);
        }
        self::assertFileExists($started, 'the sign-in did not start');
    }

    /** A second connection holding the change open, as another request's transaction does. */
    private static function other(): \mysqli
    {
        mysqli_report(MYSQLI_REPORT_STRICT);

        return new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
    }

    public function testASignInKeepsItsKeyWhenNothingChanges(): void
    {
        $result = self::finishSignIn(self::startSignIn('none'));

        self::assertTrue($result['accepted']);
        self::assertSame(0, $result['generation']);
        self::assertSame(1, self::keys());
    }

    public function testANewPasswordBetweenTheReadAndTheKeyLeavesNoKey(): void
    {
        $result = self::finishSignIn(self::startSignIn('password'));

        self::assertTrue($result['accepted'], 'the old password was right when it was read');
        self::assertSame(0, $result['generation'], 'the session began at the generation it read');
        self::assertSame(1, self::generation(), 'the change committed');
        self::assertSame(0, self::keys(), 'a key of the old password\'s sign-in is stored after the new password');
    }

    /**
     * The change has deleted the keys and not committed: the sign-in's key
     * waits on the delete's gap lock, is stored after the commit, and is
     * taken back by the read of the generation.
     */
    public function testAKeyStoredAfterTheChangesDeleteIsTakenBack(): void
    {
        $change = self::other();
        $change->begin_transaction();
        $change->query("UPDATE 202_users SET user_pass = 'changed' WHERE user_id = " . self::USER);
        $change->query(\str_replace('?', (string) self::USER, \Prosper202\User\RememberMeKeys::REVOKE_ALL));
        $signIn = self::startSignIn('none');
        self::waitUntilStarted($signIn[2]);
        usleep(700000);
        $change->query(\str_replace('?', (string) self::USER, \Prosper202\User\SessionGeneration::BUMP));
        $change->commit();
        $result = self::finishSignIn($signIn);

        self::assertTrue($result['accepted']);
        self::assertSame(0, $result['generation']);
        self::assertSame(1, self::generation());
        self::assertSame(0, self::keys());
    }

    /**
     * The change holds the user's row and has not deleted the keys yet: the
     * sign-in stores its key and waits on the row; the change's delete
     * removes the key, and the sign-in then reads the new generation.
     */
    public function testASignInWaitingOnAnOpenChangeLeavesNoKey(): void
    {
        $change = self::other();
        $change->begin_transaction();
        $change->query("UPDATE 202_users SET user_pass = 'changed' WHERE user_id = " . self::USER);
        $signIn = self::startSignIn('none');
        self::waitUntilStarted($signIn[2]);
        usleep(1200000);
        $change->query(\str_replace('?', (string) self::USER, \Prosper202\User\RememberMeKeys::REVOKE_ALL));
        $change->query(\str_replace('?', (string) self::USER, \Prosper202\User\SessionGeneration::BUMP));
        $change->commit();
        $result = self::finishSignIn($signIn);

        self::assertTrue($result['accepted']);
        self::assertSame(0, self::keys());
    }

    public function testAChangeAfterTheSignInDeletesItsKey(): void
    {
        self::finishSignIn(self::startSignIn('none'));
        self::assertSame(1, self::keys());

        PasswordChange::store(new Connection(self::$db), self::USER, hash_user_pass('another'));

        self::assertSame(0, self::keys());
    }
}
