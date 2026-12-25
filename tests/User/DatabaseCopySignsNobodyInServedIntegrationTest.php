<?php

declare(strict_types=1);

namespace Tests\User;

use PHPUnit\Framework\TestCase;
use Prosper202\User\PasswordResetLink;
use Prosper202\User\RememberMeKeys;
use Tests\Report\ScratchReportDatabase;
use Tests\Support\ServedInstall;

/**
 * Whoever holds a copy of the database (a backup, an injected SELECT) signs
 * in with none of it. The keys of remembered browsers and of reset links were
 * stored as the cookie and the email carry them, which walked past a user's
 * two-factor sign-in and their password. The pages are served, and every
 * stored value is read, so a key kept in a log or another table is found too.
 *
 * @group integration
 */
final class DatabaseCopySignsNobodyInServedIntegrationTest extends TestCase
{
    use ScratchReportDatabase;
    use ServedInstall;

    private const USER = 990971;
    private const NEW_PASSWORD = 'Another-Horse-9';

    public static function setUpBeforeClass(): void
    {
        self::$keepsMail = true;
        self::serve();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::forget(self::USER);
        }
        self::stopServing();
    }

    protected function setUp(): void
    {
        self::requireServed();
        self::served(self::USER, 2);
    }

    public function testARememberedBrowsersKeyIsInItsCookieAlone(): void
    {
        $jar = self::$dir . '/jar-remember';
        self::submit('/202-login.php', $jar, [
            'user_name' => 'served' . self::USER,
            'user_pass' => self::$password,
            'remember_me' => 'on',
        ]);
        self::assertSame(1, preg_match('/\tremember_me\t(\S+)/', (string) file_get_contents($jar), $m), 'the browser is remembered');
        [, $key] = explode('-', $m[1]);

        self::assertContains('202_users.user_name', self::placesHolding('served' . self::USER), 'the scan reads the tables');
        self::assertSame([], self::placesHolding($key));
        self::assertTrue(self::remembered($m[1]), 'the cookie signs in');

        $stored = self::one('SELECT auth_key FROM 202_auth_keys WHERE user_id = ' . self::USER);
        self::assertSame(RememberMeKeys::stored($key), $stored);
        foreach ([$stored, substr($stored, 0, 48), substr($stored, 16)] as $guess) {
            self::assertFalse(self::remembered(self::signed($guess)), 'a cookie made of what is stored signs nobody in');
        }
    }

    public function testAKeyStoredReadableIsNotTaken(): void
    {
        $key = str_repeat('r', 48);
        self::row('202_auth_keys', ['user_id' => self::USER, 'auth_key' => $key, 'expires' => time() + 86400]);
        self::assertFalse(self::remembered(self::signed($key)));
        self::row('202_auth_keys', ['user_id' => self::USER, 'auth_key' => RememberMeKeys::stored($key), 'expires' => time() + 86400]);
        self::assertTrue(self::remembered(self::signed($key)), 'the cookie itself was a good one');
    }

    public function testAResetLinksKeyIsInItsEmailAlone(): void
    {
        $asked = self::submit('/202-lost-pass.php', self::$dir . '/jar-ask', [
            'user_name' => 'served' . self::USER,
            'user_email' => 'served' . self::USER . '@example.com',
        ]);
        self::assertStringContainsString('Check your email', $asked, self::serverLog());
        $mail = (string) file_get_contents(self::$dir . '/mail');
        self::assertSame(1, preg_match('/202-pass-reset\.php\?key=([0-9a-f]{64})/', $mail, $m), $mail);

        self::assertSame([], self::placesHolding($m[1]));
        $stored = self::one('SELECT user_pass_key FROM 202_users WHERE user_id = ' . self::USER);
        self::assertSame(PasswordResetLink::stored($m[1]), $stored);
        foreach ([$stored, strtoupper($m[1])] as $guess) {
            $page = self::call('GET', '/202-pass-reset.php?key=' . $guess)[2];
            self::assertStringContainsString('No key was found like that', $page);
        }

        $path = '/202-pass-reset.php?key=' . $m[1];
        $fields = ['user_pass' => self::NEW_PASSWORD, 'verify_user_pass' => self::NEW_PASSWORD];
        self::assertStringContainsString('Your password has been reset.', self::submit($path, self::$dir . '/jar-reset', $fields));
        self::assertStringContainsString('No key was found like that', self::call('GET', $path)[2], 'the link is used up');
        $hash = self::one('SELECT user_pass FROM 202_users WHERE user_id = ' . self::USER);
        self::assertTrue(password_verify(self::NEW_PASSWORD, $hash));
    }

    /** The page's form, with its token. @param array<string, string> $fields */
    private static function submit(string $path, string $jar, array $fields): string
    {
        $page = self::call('GET', $path, $jar)[2];
        self::assertSame(1, preg_match('/name="token" value="([^"]+)"/', $page, $m), strip_tags($page) . self::serverLog());

        return self::call('POST', $path, $jar, [], null, $fields + ['token' => $m[1]])[2];
    }

    /** Whether a browser holding this cookie and no session is sent on into the app. */
    private static function remembered(string $cookie): bool
    {
        $status = self::call('GET', '/202-login.php', '', ['Cookie: remember_me=' . $cookie])[0];
        self::assertContains($status, [200, 302], self::serverLog());

        return $status === 302;
    }

    /** A cookie naming $key, signed with the user's secret as the database holds it. */
    private static function signed(string $key): string
    {
        $named = self::USER . '-' . $key;

        return $named . '-' . hash_hmac('sha256', $named, self::one('SELECT secret_key FROM 202_users WHERE user_id = ' . self::USER));
    }

    private static function one(string $sql): string
    {
        $value = self::requireScratch()->query($sql)->fetch_row()[0] ?? null;
        self::assertIsString($value, $sql);

        return $value;
    }

    /** @return list<string> the table.column of every stored value that contains $needle */
    private static function placesHolding(string $needle): array
    {
        $db = self::requireScratch();
        $places = [];
        foreach (array_column($db->query('SHOW TABLES')->fetch_all(), 0) as $table) {
            $rows = $db->query("SELECT * FROM `$table`", MYSQLI_USE_RESULT);
            while ($row = $rows->fetch_assoc()) {
                foreach ($row as $column => $value) {
                    if (is_string($value) && stripos($value, $needle) !== false) {
                        $places["$table.$column"] = true;
                    }
                }
            }
            $rows->free();
        }

        return array_keys($places);
    }
}
