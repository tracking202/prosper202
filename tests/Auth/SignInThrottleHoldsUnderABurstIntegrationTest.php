<?php

declare(strict_types=1);

namespace Tests\Auth;

use PHPUnit\Framework\TestCase;
use Prosper202\User\SignInLog;
use Prosper202\User\SignInOutcome;

/**
 * At most AUTH::RATE_LIMIT_MAX_PER_USER failed password checks are made for
 * one account in one window, whatever the concurrency
 * (documentation/invariants/auth.md, AUTH-19).
 *
 * The count, the password check and the log row are three steps; one
 * account's attempts now take them one at a time under the account's
 * sign-in lock (AUTH::begin_sign_in_attempt()). Each attempt here runs
 * as 202-login.php runs it, in a process of its own
 * (fixtures/throttle-burst-runner.php), and 40 of them are released at once
 * against a real server.
 *
 * @group integration
 */
final class SignInThrottleHoldsUnderABurstIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 995019;
    private const NAME = 'inv995019';
    private const PASS = 'the right password';
    private const BURST = 40;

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
            self::clean();
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::clean();
        self::row('202_users', [
            'user_id' => self::USER, 'user_name' => self::NAME, 'user_pass' => hash_user_pass(self::PASS),
            'user_email' => 'inv995019@example.com', 'user_dash_email' => '', 'user_time_register' => 0,
            'install_hash' => '', 'user_hash' => '', 'secret_key' => str_repeat('k', 48),
        ]);
    }

    private static function clean(): void
    {
        self::q('DELETE FROM 202_users WHERE user_id = ' . self::USER);
        self::q("DELETE FROM 202_users_log WHERE user_name = '" . self::NAME . "'");
    }

    private static function failures(): int
    {
        $result = self::$db->query("SELECT COUNT(*) FROM 202_users_log WHERE user_name = '" . self::NAME . "' AND "
            . SignInOutcome::Failed->sqlCondition() . ' AND login_time >= ' . (time() - \AUTH::RATE_LIMIT_WINDOW));

        return (int) $result->fetch_row()[0];
    }

    private static function logFailures(int $count): void
    {
        $log = SignInLog::on(self::$db);
        for ($i = 0; $i < $count; $i++) {
            $log->append(self::NAME, '192.0.2.' . $i, SignInOutcome::Failed, [], '');
        }
    }

    /**
     * Releases $count attempts with $password at once.
     *
     * @return list<array{checked: bool, accepted: bool, uncaught: ?string}>
     */
    private static function burst(int $count, string $password): array
    {
        $dir = sys_get_temp_dir() . '/p202-tbr-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700));
        $go = $dir . '/go';
        $env = getenv();
        $env['P202_TBR_NAME'] = self::NAME;
        $env['P202_TBR_PASS'] = $password;
        $env['P202_TBR_GO'] = $go;
        $running = [];
        for ($i = 0; $i < $count; $i++) {
            $env['P202_TBR_READY'] = "$dir/ready-$i";
            $proc = proc_open(
                [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', __DIR__ . '/fixtures/throttle-burst-runner.php'],
                [1 => ['file', "$dir/out-$i", 'w'], 2 => ['file', "$dir/err-$i", 'w']],
                $pipes,
                null,
                $env
            );
            self::assertIsResource($proc);
            $running[] = $proc;
        }
        for ($wait = 0; $wait < 600 && count(glob("$dir/ready-*") ?: []) < $count; $wait++) {
            usleep(50000);
        }
        self::assertCount($count, glob("$dir/ready-*") ?: [], 'every attempt is connected before the release');
        touch($go);
        $results = [];
        foreach ($running as $i => $proc) {
            self::assertSame(0, proc_close($proc), (string) @file_get_contents("$dir/err-$i"));
            $out = (string) file_get_contents("$dir/out-$i");
            self::assertSame(1, preg_match('/^@@RESULT (.*)$/m', $out, $m), $out . @file_get_contents("$dir/err-$i"));
            $result = json_decode($m[1], true);
            self::assertIsArray($result);
            self::assertNull($result['uncaught'], (string) $result['uncaught']);
            $results[] = $result;
        }
        array_map('unlink', glob("$dir/*") ?: []);
        rmdir($dir);

        return $results;
    }

    /** @param list<array{checked: bool}> $results */
    private static function checked(array $results): int
    {
        return count(array_filter($results, static fn (array $r): bool => $r['checked']));
    }

    public function testFortyAtOnceAfterNineFailuresGetOneCheck(): void
    {
        self::logFailures(9);
        $results = self::burst(self::BURST, 'a wrong guess');

        self::assertSame(1, self::checked($results), 'one check was left of the ten');
        self::assertSame(\AUTH::RATE_LIMIT_MAX_PER_USER, self::failures(), 'the refused attempts are not logged');
    }

    public function testFortyAtOnceFromNothingGetAtMostTenChecks(): void
    {
        $results = self::burst(self::BURST, 'a wrong guess');

        self::assertSame(\AUTH::RATE_LIMIT_MAX_PER_USER, self::checked($results), 'ten checks, one at a time');
        self::assertSame(\AUTH::RATE_LIMIT_MAX_PER_USER, self::failures(), 'every checked attempt is a failure in the window, and only those');
    }

    public function testARightPasswordStillSignsInAndIsNotCountedAsAFailure(): void
    {
        self::logFailures(9);
        [$right] = self::burst(1, self::PASS);
        self::assertTrue($right['checked'] && $right['accepted']);
        self::assertSame(9, self::failures(), 'the sign-in that passed is not a failure');

        [$tenth] = self::burst(1, 'a wrong guess');
        self::assertTrue($tenth['checked']);
        [$eleventh] = self::burst(1, 'a wrong guess');
        self::assertFalse($eleventh['checked'], 'the eleventh failure in the window is not checked');
        [$rightButLate] = self::burst(1, self::PASS);
        self::assertFalse($rightButLate['checked'], 'the lockout holds for the right password too, as before');
        self::assertSame(10, self::failures());
    }
}
