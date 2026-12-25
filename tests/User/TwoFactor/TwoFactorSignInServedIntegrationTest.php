<?php

declare(strict_types=1);

namespace Tests\User\TwoFactor;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\User\TwoFactor\Totp;
use Prosper202\User\TwoFactor\TwoFactorPolicy;
use Prosper202\User\TwoFactor\TwoFactorStore;
use Tests\Report\ScratchReportDatabase;
use Tests\Support\ServedInstall;

/**
 * Two-factor sign-in as a browser meets it, on the served pages.
 *
 * @group integration
 */
final class TwoFactorSignInServedIntegrationTest extends TestCase
{
    use ScratchReportDatabase;
    use ServedInstall;

    private const USER = 990961;
    private const OTHER = 990962;
    private const LIMITED = 990963;

    public static function setUpBeforeClass(): void
    {
        self::serve();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::q('DELETE FROM 202_two_factor_policy');
            foreach ([self::USER, self::OTHER, self::LIMITED] as $user) {
                self::forget($user);
            }
        }
        self::stopServing();
    }

    protected function setUp(): void
    {
        self::requireServed();
        self::q('DELETE FROM 202_two_factor_policy');
        self::served(self::USER, 2);
        self::served(self::OTHER, 5);
        self::served(self::LIMITED, 3);
    }

    private static function store(): TwoFactorStore
    {
        return new TwoFactorStore(new Connection(self::requireScratch()));
    }

    /** Turn it on with a code from ten minutes ago, so the current one is unused. @return array{string, list<string>} secret, recovery codes */
    private static function turnedOn(int $userId): array
    {
        $secret = Totp::newSecret();
        $then = time() - 600;
        $made = self::store()->enable($userId, $secret, Totp::codeAt($secret, intdiv($then, 30)), false, $userId, $then);

        return [$secret, $made['codes']];
    }

    private static function codeNow(string $secret, int $steps = 0): string
    {
        // Not in a step's last seconds: the server would check it in the next one.
        if (time() % 30 > 24) {
            sleep(30 - time() % 30);
        }

        return Totp::codeAt($secret, intdiv(time(), 30) + $steps);
    }

    private static function wrongCode(string $secret): string
    {
        $near = [self::codeNow($secret, -2), self::codeNow($secret, -1), self::codeNow($secret), self::codeNow($secret, 1), self::codeNow($secret, 2)];
        for ($i = 0; in_array(sprintf('%06d', $i), $near, true); $i++) {
        }

        return sprintf('%06d', $i);
    }

    private static function token(string $page): string
    {
        self::assertSame(1, preg_match('/name="token" value="([^"]+)"/', $page, $m), 'the form carries a token: ' . strip_tags($page));

        return $m[1];
    }

    /** Type the password. @return array{string, string} the jar, and where it was sent */
    private static function password(int $userId, string $query = '', bool $remember = false): array
    {
        $jar = self::$dir . '/jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::call('GET', '/202-login.php' . $query, $jar);
        $fields = ['token' => self::token($page), 'user_name' => 'served' . $userId, 'user_pass' => self::$password];
        [$status, , $body, $to] = self::call('POST', '/202-login.php' . $query, $jar, [], null, $fields + ($remember ? ['remember_me' => 'on'] : []));
        self::assertContains($status, [302, 303], strip_tags($body) . self::serverLog());

        return [$jar, $to];
    }

    /** @param array<string, string> $fields @return array{0: int, 1: mixed, 2: string, 3: string} */
    private static function post(string $path, string $jar, array $fields): array
    {
        [, , $page] = self::call('GET', $path, $jar);

        return self::call('POST', $path, $jar, [], null, $fields + ['token' => self::token($page)]);
    }

    private static function signedIn(string $jar): bool
    {
        return self::call('GET', '/202-account/two-factor.php', $jar)[0] === 200;
    }

    private static function counted(string $sql): int
    {
        return (int) self::requireScratch()->query($sql)->fetch_row()[0];
    }

    /** @return list<int> */
    private static function outcomes(int $userId): array
    {
        return array_map(intval(...), array_column(self::requireScratch()->query(
            "SELECT login_success FROM 202_users_log WHERE user_name = 'served$userId' ORDER BY login_id"
        )->fetch_all(MYSQLI_ASSOC), 'login_success'));
    }

    public function testThePasswordAloneSignsNobodyIn(): void
    {
        [$secret] = self::turnedOn(self::USER);
        [$jar, $to] = self::password(self::USER, '?redirect=%2Ftracking202%2Fsetup%2F');
        self::assertStringEndsWith('/202-two-factor.php?redirect=%2Ftracking202%2Fsetup%2F', $to);
        self::assertFalse(self::signedIn($jar));
        self::assertSame(401, self::call('GET', '/api/v3/me', $jar)[0]);
        self::assertSame([2], self::outcomes(self::USER));

        [$status, , $page] = self::post('/202-two-factor.php', $jar, ['code' => self::wrongCode($secret)]);
        self::assertSame(200, $status);
        self::assertStringContainsString('That code is not right.', $page);
        self::assertFalse(self::signedIn($jar));
        self::assertSame([2, 0], self::outcomes(self::USER));

        [$status, , $page, $to] = self::post('/202-two-factor.php?redirect=%2Ftracking202%2Fsetup%2F', $jar, ['code' => self::codeNow($secret)]);
        self::assertSame(302, $status, strip_tags($page) . self::serverLog());
        self::assertStringEndsWith('/tracking202/setup/', $to);
        self::licenceConfirmed($jar);
        self::assertTrue(self::signedIn($jar));
        self::assertSame([1, 0], self::outcomes(self::USER), 'the attempt that waited has passed');
    }

    public function testACodeIsGoodOnce(): void
    {
        [$secret, $recovery] = self::turnedOn(self::USER);
        $code = self::codeNow($secret);
        [$first] = self::password(self::USER);
        [$second] = self::password(self::USER);
        self::assertSame(302, self::post('/202-two-factor.php', $first, ['code' => $code])[0]);
        [$status, , $page] = self::post('/202-two-factor.php', $second, ['code' => $code]);
        self::assertSame(200, $status);
        self::assertStringContainsString('That code was already used.', $page);

        [$status, , , $to] = self::post('/202-two-factor.php', $second, ['code' => strtolower($recovery[3])]);
        self::assertSame(303, $status);
        self::assertStringEndsWith('/202-account/two-factor.php', $to);
        self::licenceConfirmed($second);
        $page = self::call('GET', '/202-account/two-factor.php', $second)[2];
        self::assertStringContainsString('You signed in with a recovery code', $page);
        self::assertStringContainsString('id="codes-left">9<', $page);

        [$third] = self::password(self::USER);
        self::assertStringContainsString('already used', self::post('/202-two-factor.php', $third, ['code' => $recovery[3]])[2]);
        self::assertFalse(self::signedIn($third));
    }

    public function testFiveWrongCodesLockTheAppAndNotARecoveryCode(): void
    {
        [$secret, $recovery] = self::turnedOn(self::USER);
        [$jar] = self::password(self::USER);
        for ($i = 0; $i < 5; $i++) {
            self::assertStringContainsString('not right', self::post('/202-two-factor.php', $jar, ['code' => self::wrongCode($secret)])[2]);
        }
        self::assertStringContainsString('Too many wrong codes.', self::post('/202-two-factor.php', $jar, ['code' => self::codeNow($secret)])[2]);
        self::assertFalse(self::signedIn($jar));
        self::assertSame(303, self::post('/202-two-factor.php', $jar, ['code' => $recovery[0]])[0]);
    }

    public function testTheSignInThrottleCountsWrongCodes(): void
    {
        [$secret, $recovery] = self::turnedOn(self::USER);
        [$jar] = self::password(self::USER);
        $page = self::call('GET', '/202-two-factor.php', $jar)[2];
        for ($i = 0; $i < 10; $i++) {
            self::q("INSERT INTO 202_users_log SET user_name = 'served" . self::USER . "', user_pass = '', ip_address = '192.0.2.1',"
                . " login_time = UNIX_TIMESTAMP(), login_success = 0, login_error = '', login_server = '', login_session = ''");
        }
        $answer = self::call('POST', '/202-two-factor.php', $jar, [], null, ['token' => self::token($page), 'code' => self::codeNow($secret)]);
        self::assertSame(200, $answer[0]);
        self::assertStringContainsString('Too many failed login attempts.', $answer[2]);
        self::assertFalse(self::signedIn($jar));
        self::assertSame(10, self::store()->status(self::USER, time())?->recoveryCodesLeft);
        self::assertCount(10, $recovery);
    }

    public function testThePostNeedsItsTokenAndASignInInProgress(): void
    {
        [$secret] = self::turnedOn(self::USER);
        [$jar] = self::password(self::USER);
        [$status, , $page] = self::call('POST', '/202-two-factor.php', $jar, [], null, ['code' => self::codeNow($secret), 'token' => 'x']);
        self::assertSame(200, $status);
        self::assertStringContainsString('Your session has expired.', $page);
        self::assertFalse(self::signedIn($jar));

        [$status, , , $to] = self::call('GET', '/202-two-factor.php?redirect=%2F202-account%2F', self::$dir . '/jar-none');
        self::assertSame(303, $status);
        self::assertStringEndsWith('/202-login.php?again=1&redirect=%2F202-account%2F', $to);
        self::assertStringContainsString('not finished in time', self::call('GET', '/202-login.php?again=1')[2]);
    }

    public static function whatEndsASignInInProgress(): iterable
    {
        yield 'the user switched off' => ['UPDATE 202_users SET user_active = 0 WHERE user_id = ' . self::USER];
        yield 'the user removed' => ['UPDATE 202_users SET user_deleted = 1 WHERE user_id = ' . self::USER];
        yield 'the password changed' => ['UPDATE 202_users SET user_session_generation = user_session_generation + 1 WHERE user_id = ' . self::USER];
    }

    /** @dataProvider whatEndsASignInInProgress */
    public function testASignInInProgressEndsWith(string $change): void
    {
        [$secret] = self::turnedOn(self::USER);
        [$jar] = self::password(self::USER);
        $page = self::call('GET', '/202-two-factor.php', $jar)[2];
        self::q($change);
        [$status, , , $to] = self::call('POST', '/202-two-factor.php', $jar, [], null, ['token' => self::token($page), 'code' => self::codeNow($secret)]);
        self::assertSame(303, $status);
        self::assertStringContainsString('/202-login.php?again=1', $to);
        self::assertFalse(self::signedIn($jar));
    }

    public function testAnotherBrowserCannotFinishIt(): void
    {
        [$secret] = self::turnedOn(self::USER);
        [$jar] = self::password(self::USER);
        $page = self::call('GET', '/202-two-factor.php', $jar)[2];
        $agent = self::$agent;
        self::$agent = 'another browser';
        try {
            $answer = self::call('POST', '/202-two-factor.php', $jar, [], null, ['token' => self::token($page), 'code' => self::codeNow($secret)]);
        } finally {
            self::$agent = $agent;
        }
        self::assertSame(303, $answer[0]);
        self::assertFalse(self::signedIn($jar));
    }

    public function testARememberedBrowserStaysRememberedAndTurningItOnForgetsOlderOnes(): void
    {
        [$old] = self::password(self::OTHER, '', true);
        self::assertSame(1, self::counted('SELECT COUNT(*) FROM 202_auth_keys WHERE user_id = ' . self::OTHER));
        [$secret] = self::turnedOn(self::OTHER);
        self::assertSame(0, self::counted('SELECT COUNT(*) FROM 202_auth_keys WHERE user_id = ' . self::OTHER));
        self::licenceConfirmed($old);
        self::assertFalse(self::signedIn($old), 'the session that began with the password alone is over');

        [$jar] = self::password(self::OTHER, '', true);
        self::assertSame(0, self::counted('SELECT COUNT(*) FROM 202_auth_keys WHERE user_id = ' . self::OTHER), 'no key before the code');
        self::assertSame(302, self::post('/202-two-factor.php', $jar, ['code' => self::codeNow($secret)])[0]);
        self::assertSame(1, self::counted('SELECT COUNT(*) FROM 202_auth_keys WHERE user_id = ' . self::OTHER));
        self::forgetSession($jar);
        self::assertSame(302, self::call('GET', '/202-login.php', $jar)[0], 'the remembered browser is signed in again');
        self::licenceConfirmed($jar);
        self::assertTrue(self::signedIn($jar));
    }

    private static function forgetSession(string $jar): void
    {
        $lines = array_filter(file($jar) ?: [], static fn (string $line): bool => !str_contains($line, "\tPHPSESSID\t"));
        self::assertNotFalse(file_put_contents($jar, implode('', $lines)));
        self::assertStringContainsString('remember_me', implode('', $lines));
    }

    public function testARequiredSetupComesBeforeTheSession(): void
    {
        [$remembered] = self::password(self::OTHER, '', true);
        self::turnedOn(self::USER);
        self::assertSame(2, (new TwoFactorPolicy(new Connection(self::requireScratch())))->require(self::USER, time()));
        self::forgetSession($remembered);
        self::assertSame(200, self::call('GET', '/202-login.php', $remembered)[0], 'its key is gone');

        [$jar] = self::password(self::OTHER, '?redirect=%2F202-account%2Faccount.php');
        $path = '/202-two-factor.php?redirect=%2F202-account%2Faccount.php';
        $page = self::call('GET', $path, $jar)[2];
        self::assertStringContainsString('<svg', $page);
        self::assertSame(1, preg_match('/data-p202-copy="([A-Z2-7]{32})"/', $page, $m), 'the page shows the key');
        self::assertStringContainsString($m[1], str_replace(' ', '', self::call('GET', $path, $jar)[2]), 'a reload keeps the key');
        $secret = self::bytes($m[1]);
        self::assertStringContainsString('clock reads', self::post($path, $jar, ['code' => self::wrongCode($secret)])[2]);
        self::assertNull(self::store()->status(self::OTHER, time()));
        self::assertFalse(self::signedIn($jar));

        [$status, , $body, $to] = self::post($path, $jar, ['code' => self::codeNow($secret)]);
        self::assertSame(303, $status, strip_tags($body) . self::serverLog());
        self::assertStringEndsWith('/202-account/two-factor.php?redirect=%2F202-account%2Faccount.php', $to);
        self::licenceConfirmed($jar);
        $account = '/202-account/two-factor.php?redirect=%2F202-account%2Faccount.php';
        $page = self::call('GET', $account, $jar)[2];
        self::assertSame(1, preg_match('#id="recovery-codes">([A-Z2-7\n-]+)</pre>#', $page, $m), strip_tags($page));
        self::assertCount(10, explode("\n", $m[1]));
        [$status, , , $to] = self::post($account, $jar, ['action' => 'saved']);
        self::assertStringEndsWith('/202-account/account.php', $to);
        self::assertStringNotContainsString('id="recovery-codes"', self::call('GET', $account, $jar)[2]);
        self::assertStringContainsString('it stays on', self::call('GET', $account, $jar)[2]);
        self::assertSame([1, 1], self::outcomes(self::OTHER));
    }

    private static function bytes(string $base32): string
    {
        $bits = '';
        foreach (str_split($base32) as $letter) {
            $bits .= str_pad(decbin((int) strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $letter)), 5, '0', STR_PAD_LEFT);
        }

        return implode('', array_map(static fn (string $byte): string => chr((int) bindec($byte)), str_split($bits, 8)));
    }

    /** Kiritimati is 14 hours ahead: 11:30 UTC on the 1st is 01:30 there on the 2nd. */
    public function testTheAccountPageTellsTimesInTheAccountsZone(): void
    {
        [, $recovery] = self::turnedOn(self::USER);
        $lockedUntil = time() + 3600;
        self::q("UPDATE 202_users SET user_timezone = 'Pacific/Kiritimati' WHERE user_id = " . self::USER);
        self::q('UPDATE 202_user_two_factor SET enabled_at = ' . gmmktime(11, 30, 0, 3, 1, 2026)
            . ", locked_until = $lockedUntil WHERE user_id = " . self::USER);
        [$jar] = self::password(self::USER);
        self::post('/202-two-factor.php', $jar, ['code' => $recovery[0]]);
        self::licenceConfirmed($jar);
        $page = self::call('GET', '/202-account/two-factor.php', $jar)[2];
        self::assertStringContainsString('>2 Mar 2026<', $page);
        $there = (new \DateTimeImmutable('@' . $lockedUntil))->setTimezone(new \DateTimeZone('Pacific/Kiritimati'));
        self::assertStringContainsString('refused until ' . $there->format('H:i T') . '.', $page);
    }

    public function testTheAccountPageTurnsItOnMovesItAndTurnsItOff(): void
    {
        $page = '/202-account/two-factor.php';
        [$jar] = self::password(self::OTHER);
        self::licenceConfirmed($jar);
        self::assertStringContainsString('That password is not right.', self::post($page, $jar, ['action' => 'setup', 'password' => 'x'])[2]);
        self::assertStringContainsString('That setup had expired', self::call('GET', (string) parse_url(self::post($page, $jar, ['action' => 'confirm', 'code' => '000000'])[3], PHP_URL_PATH), $jar)[2]);
        self::assertSame(303, self::post($page, $jar, ['action' => 'setup', 'password' => self::$password])[0]);
        preg_match('/data-p202-copy="([A-Z2-7]{32})"/', self::call('GET', $page, $jar)[2], $m);
        $first = self::bytes($m[1]);
        self::assertSame(303, self::post($page, $jar, ['action' => 'confirm', 'code' => self::codeNow($first, -1)])[0]);
        self::assertTrue(self::signedIn($jar), 'the browser that turned it on stays signed in');
        self::assertStringContainsString('Save your recovery codes', self::call('GET', $page, $jar)[2]);
        self::post($page, $jar, ['action' => 'saved']);

        self::assertStringContainsString('That code is not right.', self::post($page, $jar, ['action' => 'off', 'password' => self::$password, 'code' => self::wrongCode($first)])[2]);
        self::assertSame(303, self::post($page, $jar, ['action' => 'move', 'password' => self::$password, 'code' => self::codeNow($first)])[0]);
        preg_match('/data-p202-copy="([A-Z2-7]{32})"/', self::call('GET', $page, $jar)[2], $m);
        $second = self::bytes($m[1]);
        self::assertNotSame($first, $second);
        self::assertSame(303, self::post($page, $jar, ['action' => 'confirm', 'code' => self::codeNow($second, -1)])[0]);
        self::post($page, $jar, ['action' => 'saved']);
        self::assertStringContainsString('That code is not right.', self::post($page, $jar, ['action' => 'off', 'password' => self::$password, 'code' => self::codeNow($first, 1)])[2]);

        self::assertSame(303, self::post($page, $jar, ['action' => 'off', 'password' => self::$password, 'code' => self::codeNow($second)])[0]);
        self::assertNull(self::store()->status(self::OTHER, time()));
        self::assertSame(0, self::counted('SELECT COUNT(*) FROM 202_user_recovery_codes WHERE user_id = ' . self::OTHER));
        self::assertSame(0, self::counted("SELECT COUNT(*) FROM 202_integration_secrets WHERE secret_name = 'two_factor_secret' AND user_id = " . self::OTHER));
        [, $to] = self::password(self::OTHER);
        self::assertStringEndsWith('/202-account', $to);
    }

    public function testAnAdminTurnsItOffForAUserAndRequiresItOnlyWithTheirOwn(): void
    {
        self::turnedOn(self::OTHER);
        [$jar] = self::password(self::USER);
        self::licenceConfirmed($jar);
        $edit = '/202-account/user-management.php?edit_user_id=' . self::OTHER;
        self::assertStringContainsString('p202-pill--good">two-factor<', self::call('GET', $edit, $jar)[2]);
        self::post($edit, $jar, ['two_factor_off_user_id' => (string) self::OTHER, 'admin_password' => 'wrong']);
        self::assertStringContainsString('That is not your password', self::call('GET', $edit, $jar)[2]);
        self::post($edit, $jar, ['two_factor_off_user_id' => (string) self::LIMITED, 'admin_password' => self::$password]);
        self::assertNotNull(self::store()->status(self::OTHER, time()));
        // An admin beside another role, whom this admin may not change.
        self::row('202_user_role', ['user_id' => self::OTHER, 'role_id' => 2]);
        $token = self::token(self::call('GET', '/202-account/user-management.php', $jar)[2]);
        self::call('POST', $edit, $jar, form: ['token' => $token, 'two_factor_off_user_id' => (string) self::OTHER, 'admin_password' => self::$password]);
        self::assertStringContainsString('You are not authorized to modify this account.', self::call('GET', '/202-account/user-management.php', $jar)[2]);
        self::assertNotNull(self::store()->status(self::OTHER, time()));
        self::q('DELETE FROM 202_user_role WHERE role_id = 2 AND user_id = ' . self::OTHER);
        self::post($edit, $jar, ['two_factor_off_user_id' => (string) self::OTHER, 'admin_password' => self::$password]);
        self::assertStringContainsString('Two-factor sign-in is off for served' . self::OTHER, self::call('GET', $edit, $jar)[2]);
        self::assertNull(self::store()->status(self::OTHER, time()));

        self::assertStringContainsString('for yourself first', self::require($jar, 'required'));
        self::assertSame(0, self::counted('SELECT COALESCE(MAX(required), 0) FROM 202_two_factor_policy'));
        [$secret] = self::turnedOn(self::USER);
        [$jar] = self::password(self::USER);
        self::post('/202-two-factor.php', $jar, ['code' => self::codeNow($secret)]);
        self::licenceConfirmed($jar);
        self::assertStringContainsString('users without it were signed out', self::require($jar, 'required'));
        self::assertSame(1, self::counted('SELECT required FROM 202_two_factor_policy'));
        self::assertStringContainsString('neither, so nothing was changed', self::require($jar, 'maybe'));
        self::assertStringContainsString('Each user chooses', self::require($jar, 'optional'));
        self::assertSame(0, self::counted('SELECT required FROM 202_two_factor_policy'));
    }

    /** Post Settings' two-factor form as the page draws it. @return string the page it lands on */
    private static function require(string $jar, string $value): string
    {
        $settings = '/202-account/administration.php';
        $page = self::call('GET', $settings, $jar)[2];
        self::assertSame(1, preg_match('#<form method="post" action="[^"]*\#two-factor">.*?</form>#s', $page, $form), strip_tags($page) . self::serverLog());
        preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $form[0], $hidden);
        self::call('POST', $settings, $jar, [], null, array_combine($hidden[1], $hidden[2]) + ['two_factor' => $value]);

        return self::call('GET', $settings, $jar)[2];
    }

    public function testTheApiSaysWhoHasItAndRefusesToSetIt(): void
    {
        self::turnedOn(self::OTHER);
        $key = self::key(self::USER, null, null);
        $on = self::api('GET', '/users/' . self::OTHER, $key);
        self::assertSame(200, $on[0], $on[2] . self::serverLog());
        self::assertSame(1, $on[1]['data']['two_factor']);
        self::assertSame(0, self::api('GET', '/users/' . self::USER, $key)[1]['data']['two_factor']);
        self::assertSame(422, self::api('PUT', '/users/' . self::OTHER, $key, ['two_factor' => 0])[0]);
        self::assertNotNull(self::store()->status(self::OTHER, time()));
    }

    /** A database the upgrade has not reached signs in with the password, so an admin can run the upgrade. */
    public function testBeforeTheUpgradeMadeItsTablesAPasswordSignsIn(): void
    {
        $tables = ['202_user_two_factor', '202_user_recovery_codes', '202_two_factor_policy'];
        foreach ($tables as $table) {
            self::q("RENAME TABLE $table TO {$table}_away");
        }
        try {
            [, $to] = self::password(self::USER);
            self::assertStringEndsWith('/202-account', $to);
        } finally {
            foreach ($tables as $table) {
                self::q("RENAME TABLE {$table}_away TO $table");
            }
        }
    }

    /** Any other failure to read it signs nobody in. */
    public function testASecondStepThatCannotBeReadSignsNobodyIn(): void
    {
        self::turnedOn(self::USER);
        self::q('ALTER TABLE 202_two_factor_policy CHANGE required required_away TINYINT NOT NULL');
        try {
            $jar = self::$dir . '/jar-' . bin2hex(random_bytes(4));
            $page = self::call('GET', '/202-login.php', $jar)[2];
            $answer = self::call('POST', '/202-login.php', $jar, [], null, ['token' => self::token($page), 'user_name' => 'served' . self::USER, 'user_pass' => self::$password]);
            self::assertSame(200, $answer[0]);
            self::assertStringContainsString('could not be completed', $answer[2]);
            self::assertFalse(self::signedIn($jar));
        } finally {
            self::q('ALTER TABLE 202_two_factor_policy CHANGE required_away required TINYINT NOT NULL');
        }
    }
}
