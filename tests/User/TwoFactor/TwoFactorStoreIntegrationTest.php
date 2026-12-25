<?php

declare(strict_types=1);

namespace Tests\User\TwoFactor;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\User\TwoFactor\CodeVerdict;
use Prosper202\User\TwoFactor\SecondStep;
use Prosper202\User\TwoFactor\Totp;
use Prosper202\User\TwoFactor\TwoFactorPolicy;
use Prosper202\User\TwoFactor\TwoFactorRefused;
use Prosper202\User\TwoFactor\TwoFactorStore;
use Tests\Report\ScratchReportDatabase;

/** @group integration */
final class TwoFactorStoreIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 990971;
    private const OTHER = 990972;
    /** USER and the ids after it. */
    private const CROWD = 8;
    private const NOW = 1_800_000_000;

    private Connection $conn;
    private TwoFactorStore $store;
    private string $secret;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
        }
    }

    private static function cleanUp(): void
    {
        self::q('DELETE FROM 202_two_factor_policy');
        foreach (range(self::USER, self::USER + self::CROWD - 1) as $user) {
            foreach (['202_user_two_factor', '202_user_recovery_codes', '202_integration_secrets', '202_integration_secret_events', '202_auth_keys', '202_users'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = $user");
            }
        }
    }

    protected function setUp(): void
    {
        $this->conn = new Connection(self::requireScratch());
        self::cleanUp();
        foreach (range(self::USER, self::USER + self::CROWD - 1) as $user) {
            self::q("INSERT INTO 202_users SET user_id = $user, user_name = 'tf$user', user_email = 'tf$user@example.com', user_dash_email = '',"
                . " user_pass = 'x', user_timezone = 'UTC', user_time_register = 0, install_hash = '', user_hash = ''");
        }
        $this->store = new TwoFactorStore($this->conn);
        $this->secret = Totp::newSecret();
    }

    private function code(int $at): string
    {
        return Totp::codeAt($this->secret, intdiv($at, 30));
    }

    private function wrong(int $at): string
    {
        $near = array_map(fn (int $off): string => $this->code($at + 30 * $off), [-1, 0, 1]);
        for ($i = 0; in_array(sprintf('%06d', $i), $near, true); $i++) {
        }

        return sprintf('%06d', $i);
    }

    /** @return list<string> */
    private function on(int $user = self::USER): array
    {
        return $this->store->enable($user, $this->secret, $this->code(self::NOW - 90), false, $user, self::NOW - 90)['codes'];
    }

    private static function one(string $sql): mixed
    {
        return self::requireScratch()->query($sql)->fetch_row()[0] ?? null;
    }

    public function testTurningItOnNeedsTheAppsCodeAndEndsEveryOtherSignIn(): void
    {
        self::q('INSERT INTO 202_auth_keys (user_id, auth_key, expires) VALUES (' . self::USER . ", 'k', UNIX_TIMESTAMP() + 99)");
        foreach ([$this->wrong(self::NOW), '', 'abcdef', '12345'] as $code) {
            try {
                $this->store->enable(self::USER, $this->secret, $code, false, self::USER, self::NOW);
                self::fail('turned on with ' . $code);
            } catch (TwoFactorRefused) {
                self::assertNull($this->store->status(self::USER, self::NOW));
            }
        }
        self::assertSame('1', (string) self::one('SELECT COUNT(*) FROM 202_auth_keys WHERE user_id = ' . self::USER));
        $made = $this->store->enable(self::USER, $this->secret, $this->code(self::NOW), false, self::USER, self::NOW);
        self::assertSame($made['generation'], (int) self::one('SELECT user_session_generation FROM 202_users WHERE user_id = ' . self::USER));
        self::assertSame(1, $made['generation']);
        self::assertSame('0', (string) self::one('SELECT COUNT(*) FROM 202_auth_keys WHERE user_id = ' . self::USER));
        self::assertSame(10, $this->store->status(self::USER, self::NOW)?->recoveryCodesLeft);
        self::assertSame(CodeVerdict::AlreadyUsed, $this->store->check(self::USER, $this->code(self::NOW), self::NOW), 'the code that turned it on');
        $this->expectException(TwoFactorRefused::class);
        $this->store->enable(self::USER, $this->secret, $this->code(self::NOW), false, self::USER, self::NOW);
    }

    public function testNothingIsStoredInTheClear(): void
    {
        $codes = $this->on();
        $dump = '';
        foreach (['202_user_two_factor', '202_user_recovery_codes', '202_integration_secrets', '202_integration_secret_events'] as $table) {
            $dump .= json_encode(self::requireScratch()->query("SELECT * FROM $table")->fetch_all(), JSON_THROW_ON_ERROR);
        }
        self::assertStringNotContainsString(\Prosper202\User\TwoFactor\Base32::encode($this->secret), $dump);
        foreach ($codes as $code) {
            self::assertStringNotContainsString($code, $dump);
            self::assertStringNotContainsString(str_replace('-', '', $code), $dump);
        }
    }

    public function testACodeOfTheStepBeforeAUsedOneIsUsedToo(): void
    {
        $this->on();
        self::assertSame(CodeVerdict::Accepted, $this->store->check(self::USER, ' ' . substr_replace($this->code(self::NOW), ' ', 3, 0), self::NOW));
        self::assertSame(CodeVerdict::AlreadyUsed, $this->store->check(self::USER, $this->code(self::NOW - 30), self::NOW));
        self::assertSame(CodeVerdict::Accepted, $this->store->check(self::USER, $this->code(self::NOW + 30), self::NOW));
    }

    public function testWrongCodesLockItForLongerEachTimeAndARightOneStartsOver(): void
    {
        $codes = $this->on();
        $now = self::NOW;
        $locks = [];
        for ($i = 1; $i <= 14; $i++) {
            self::assertSame(CodeVerdict::Wrong, $this->store->check(self::USER, $this->wrong($now), $now), "wrong code $i");
            $until = $this->store->status(self::USER, $now)?->lockedUntil;
            $locks[] = $until === null ? 0 : $until - $now;
            if ($until !== null) {
                self::assertSame(CodeVerdict::Locked, $this->store->check(self::USER, $this->code($until - 1), $until - 1), 'a right code');
                $now = $until;
            }
        }
        self::assertSame([0, 0, 0, 0, 900, 1800, 3600, 7200, 14400, 28800, 57600, 86400, 86400, 86400], $locks);
        self::assertSame(CodeVerdict::Accepted, $this->store->check(self::USER, $this->code($now), $now));
        self::assertSame(CodeVerdict::Wrong, $this->store->check(self::USER, $this->wrong($now), $now));
        self::assertNull($this->store->status(self::USER, $now)?->lockedUntil);
        self::assertCount(10, $codes);
    }

    public function testWhatIsNotACodeIsNotCounted(): void
    {
        $this->on();
        foreach (['', '12345', '1234567', 'hello', "123456\0", '١٢٣٤٥٦', 'ABCD-EFGH-IJKL-MNO1'] as $typed) {
            self::assertSame(CodeVerdict::NotACode, $this->store->check(self::USER, $typed, self::NOW), $typed);
        }
        self::assertSame('0', (string) self::one('SELECT failed_codes FROM 202_user_two_factor WHERE user_id = ' . self::USER));
    }

    public function testARecoveryCodeIsItsOwnersAndGoodOnce(): void
    {
        $codes = $this->on();
        $this->on(self::OTHER);
        self::assertSame(CodeVerdict::Wrong, $this->store->check(self::OTHER, $codes[0], self::NOW));
        self::assertSame(CodeVerdict::RecoveryCodeAccepted, $this->store->check(self::USER, $codes[0], self::NOW));
        self::assertSame(CodeVerdict::AlreadyUsed, $this->store->check(self::USER, $codes[0], self::NOW));
        $new = $this->store->newRecoveryCodes(self::USER, self::NOW);
        self::assertSame(CodeVerdict::Wrong, $this->store->check(self::USER, $codes[1], self::NOW), 'an old set');
        self::assertSame(CodeVerdict::RecoveryCodeAccepted, $this->store->check(self::USER, $new[1], self::NOW));
        self::assertSame(9, $this->store->status(self::USER, self::NOW)?->recoveryCodesLeft);
    }

    public function testASecretThatCannotBeOpenedCountsNoGuessAndLeavesTheRecoveryCodes(): void
    {
        $codes = $this->on();
        self::q("UPDATE 202_integration_secrets SET sealed = 'x' WHERE user_id = " . self::USER);
        $log = (string) ini_set('error_log', '/dev/null');
        try {
            self::assertSame(CodeVerdict::Unreadable, $this->store->check(self::USER, $this->code(self::NOW), self::NOW));
            self::q('DELETE FROM 202_integration_secrets WHERE user_id = ' . self::USER);
            self::assertSame(CodeVerdict::Unreadable, $this->store->check(self::USER, $this->code(self::NOW), self::NOW));
        } finally {
            ini_set('error_log', $log);
        }
        self::assertSame('0', (string) self::one('SELECT failed_codes FROM 202_user_two_factor WHERE user_id = ' . self::USER));
        self::assertSame(CodeVerdict::RecoveryCodeAccepted, $this->store->check(self::USER, $codes[0], self::NOW));
    }

    public function testTheInstallMayRequireItAndTheLastWordIsTheAdmins(): void
    {
        $policy = new TwoFactorPolicy($this->conn);
        $before = $policy->usersWithout();
        try {
            $policy->require(self::USER, self::NOW);
            self::fail('required by an admin without it');
        } catch (TwoFactorRefused) {
            self::assertFalse($policy->required());
        }
        $this->on();
        self::q('INSERT INTO 202_auth_keys (user_id, auth_key, expires) VALUES (' . self::OTHER . ", 'k', UNIX_TIMESTAMP() + 99)");
        self::assertSame(SecondStep::None, TwoFactorStore::secondStep($this->conn, self::OTHER));
        self::assertSame($before - 1, $policy->require(self::USER, self::NOW));
        self::assertSame(SecondStep::SetUp, TwoFactorStore::secondStep($this->conn, self::OTHER));
        self::assertSame(SecondStep::Code, TwoFactorStore::secondStep($this->conn, self::USER));
        self::assertSame('1', (string) self::one('SELECT user_session_generation FROM 202_users WHERE user_id = ' . self::OTHER));
        self::assertSame('1', (string) self::one('SELECT user_session_generation FROM 202_users WHERE user_id = ' . self::USER), 'whoever has it stays signed in');
        self::assertSame('0', (string) self::one('SELECT COUNT(*) FROM 202_auth_keys WHERE user_id = ' . self::OTHER));
        try {
            $this->store->turnOffOwn(self::USER, self::NOW);
            self::fail('turned off while required');
        } catch (TwoFactorRefused) {
            self::assertNotNull($this->store->status(self::USER, self::NOW));
        }
        self::assertTrue($this->store->turnOffFor(self::USER, self::OTHER, self::NOW), 'an admin may, for a lost phone');
        self::assertFalse($this->store->turnOffFor(self::USER, self::OTHER, self::NOW));
        $policy->makeOptional(self::USER, self::NOW);
        self::assertSame(SecondStep::None, TwoFactorStore::secondStep($this->conn, self::USER));
    }

    /**
     * @param list<int> $users one process each
     * @return list<string> what each said, all acting at one moment
     */
    private function atOnce(array $users, string $act, string $code): array
    {
        $when = microtime(true) + 0.6;
        $running = [];
        foreach ($users as $user) {
            $pipes = [];
            $proc = proc_open(
                [PHP_BINARY, __DIR__ . '/fixtures/at-once-runner.php', (string) $when, $act, (string) $user, $code, bin2hex($this->secret)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                getenv()
            );
            self::assertIsResource($proc);
            $running[] = [$proc, $pipes];
        }
        $said = [];
        foreach ($running as [$proc, $pipes]) {
            $said[] = trim(stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));
            proc_close($proc);
        }
        sort($said);

        return $said;
    }

    private static function clearOfTheStepsEnd(): int
    {
        if (time() % 30 > 24) {
            sleep(30 - time() % 30);
        }

        return time();
    }

    public function testOneCodeSentByManyAtOnceLetsOneIn(): void
    {
        $codes = $this->on();
        $now = self::clearOfTheStepsEnd();
        self::q('UPDATE 202_user_two_factor SET last_step = 0 WHERE user_id = ' . self::USER);
        self::assertSame(['Accepted', ...array_fill(0, 7, 'AlreadyUsed')], $this->atOnce(array_fill(0, 8, self::USER), 'check', $this->code($now)));
        self::assertSame([...array_fill(0, 7, 'AlreadyUsed'), 'RecoveryCodeAccepted'], $this->atOnce(array_fill(0, 8, self::USER), 'check', $codes[4]));
    }

    public function testTurnedOnByManyAtOnceItIsOnOnce(): void
    {
        $now = self::clearOfTheStepsEnd();
        self::assertSame(['done', ...array_fill(0, 5, 'refused')], $this->atOnce(array_fill(0, 6, self::USER), 'enable', $this->code($now)));
        self::assertSame('10', (string) self::one('SELECT COUNT(*) FROM 202_user_recovery_codes WHERE user_id = ' . self::USER));
    }

    /** Neighbouring ids, whose rows go in one gap of each table's key. */
    public function testManyUsersAtOnceDoNotStopEachOther(): void
    {
        $users = range(self::USER, self::USER + self::CROWD - 1);
        $done = array_fill(0, self::CROWD, 'done');
        foreach (['enable', 'move', 'codes'] as $act) {
            $now = self::clearOfTheStepsEnd();
            self::assertSame($done, $this->atOnce($users, $act, $this->code($now)), $act);
        }
        self::assertSame((string) (10 * self::CROWD), (string) self::one('SELECT COUNT(*) FROM 202_user_recovery_codes'));
    }
}
