<?php

declare(strict_types=1);

namespace Tests\User;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\DataSeeder;
use Prosper202\User\ShownSettings;

/**
 * The sign-in page's ad (W3ZX), run as the web server runs the pages
 * (tests/Auth/fixtures/session-user-runner.php): 202-login.php hides it only
 * when an admin turned it off on Account › Settings AND the install's
 * licence was last said to be paid within the grace period; a free licence,
 * an unknown one and a setting that cannot be read all show it. Settings
 * offers the switch only to a paid install, and its save refuses otherwise.
 *
 * Needs a 202-config.php (connect.php exits without one) and P202_TEST_DB_*.
 *
 * @group integration
 */
final class SignInPageAdIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const ADMIN_USER = 990894;
    private const ADMIN_ROLE = 2;
    private const INSTALL_HASH = 'w3zx-sign-in-ad-install';
    private const KEY = 'w3zx-sign-in-ad-key';
    private const SLOT = 'div-gpt-ad-1398648278789-0';
    private const TAG = 'gpt.js';

    private static string $sessions = '';

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    /** @var array<string, mixed>|null user 1 as this class found it; null when it made it */
    private static ?array $userOne = null;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php')) {
            self::markTestSkipped('No 202-config.php: connect.php would exit before any page ran.'
                . ' tests/run-integration-suites.sh writes one.');
        }
        if (!self::connectScratch()) {
            return;
        }
        require_once $root . '/202-config/version.php';
        $found = self::$db->query('SELECT version FROM 202_version');
        $rows = $found instanceof \mysqli_result ? $found->fetch_all(MYSQLI_ASSOC) : [];
        self::$versions = array_column($rows, 'version');
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => PROSPER202_VERSION]);
        (new DataSeeder(self::$db))->seed();
        $one = self::$db->query('SELECT install_hash, p202_customer_api_key FROM 202_users WHERE user_id = 1');
        self::assertInstanceOf(\mysqli_result::class, $one);
        self::$userOne = $one->fetch_assoc();
        self::$sessions = sys_get_temp_dir() . '/p202-session-signinad-' . getmypid();
        if (!is_dir(self::$sessions) && !mkdir(self::$sessions, 0700)) {
            throw new \RuntimeException('could not create ' . self::$sessions);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            if (self::$userOne === null) {
                self::q('DELETE FROM 202_users WHERE user_id = 1');
            } else {
                self::q('UPDATE 202_users SET install_hash = ' . self::str((string) self::$userOne['install_hash'])
                    . ', p202_customer_api_key = ' . self::str((string) self::$userOne['p202_customer_api_key'])
                    . ' WHERE user_id = 1');
            }
            if (self::$versions !== null) {
                self::q('DELETE FROM 202_version');
                foreach (self::$versions as $version) {
                    self::row('202_version', ['version' => $version]);
                }
            }
        }
        if (self::$sessions !== '' && is_dir(self::$sessions)) {
            array_map('unlink', glob(self::$sessions . '/sess_*') ?: []);
            rmdir(self::$sessions);
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
        // The install's key is the owner's: user 1's install, its lowest user holding one.
        if (self::$userOne === null) {
            self::q('DELETE FROM 202_users WHERE user_id = 1');
            self::q('INSERT INTO 202_users SET user_id = 1, user_name = ' . self::str('w3zx-owner')
                . ", user_email = 'owner@example.com', user_dash_email = '', user_pass = 'x', user_timezone = 'UTC',"
                . ' user_time_register = 0, install_hash = ' . self::str(self::INSTALL_HASH)
                . ", user_hash = '', p202_customer_api_key = " . self::str(self::KEY));
        } else {
            self::q('UPDATE 202_users SET install_hash = ' . self::str(self::INSTALL_HASH)
                . ', p202_customer_api_key = ' . self::str(self::KEY) . ', user_active = 1, user_deleted = 0 WHERE user_id = 1');
        }
        self::q('INSERT INTO 202_users SET user_id = ' . self::ADMIN_USER . ", user_name = 'w3zx-admin',"
            . " user_email = 'admin@example.com', user_dash_email = '', user_pass = 'x', user_timezone = 'UTC',"
            . ' user_time_register = 0, install_hash = ' . self::str(self::INSTALL_HASH) . ", user_hash = '',"
            // A key of the admin's own, which signs them in; the owner's (user 1's) is the install's.
            . " p202_customer_api_key = 'w3zx-admin-own-key'");
        self::row('202_user_role', ['user_id' => self::ADMIN_USER, 'role_id' => self::ADMIN_ROLE]);
    }

    private static function cleanUp(): void
    {
        foreach (['202_user_role', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::ADMIN_USER);
        }
        self::q('DELETE FROM 202_licence_answers WHERE key_sha256 = SHA2(' . self::str(self::KEY) . ', 256)');
        self::q('DELETE FROM 202_sign_in_page');
    }

    private static function hideSetting(bool $hide): void
    {
        self::q('INSERT INTO 202_sign_in_page (page_id, hide_ad) VALUES (1, ' . ($hide ? 1 : 0) . ')'
            . ' ON DUPLICATE KEY UPDATE hide_ad = VALUES(hide_ad)');
    }

    /** The licence service's last word on the install's key: paid or not, $ago seconds ago. */
    private static function licence(bool $paid, int $ago = 3600): void
    {
        self::q('INSERT INTO 202_licence_answers (key_sha256, valid_yes, valid_at, paid_yes, paid_at)'
            . ' VALUES (SHA2(' . self::str(self::KEY) . ', 256), 1, UNIX_TIMESTAMP() - ' . $ago . ', '
            . ($paid ? 1 : 0) . ', UNIX_TIMESTAMP() - ' . $ago . ')');
    }

    private static function stored(): ?int
    {
        $found = self::$db->query('SELECT hide_ad FROM 202_sign_in_page WHERE page_id = 1');
        self::assertInstanceOf(\mysqli_result::class, $found);
        $row = $found->fetch_row();

        return $row === null ? null : (int) $row[0];
    }

    /**
     * @param array<string, string> $env
     * @return array{output: string, result: array<string, mixed>}
     */
    private static function request(string $page, array $env = []): array
    {
        $env += ['P202_SU_USER' => (string) self::ADMIN_USER, 'P202_SU_SESSION_DIR' => self::$sessions,
            'P202_SU_SHOWN_SECRET' => str_repeat('5b', 32)];
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1',
                dirname(__DIR__) . '/Auth/fixtures/session-user-runner.php', $page],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env + getenv()
        );
        self::assertIsResource($proc);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertNotSame(2, proc_close($proc), "the runner could not start the request:\n$stdout$stderr");
        $at = strrpos($stdout, "\n@@RESULT ");
        self::assertNotFalse($at, "the request left no result line:\n$stdout$stderr");
        $request = [
            'output' => substr($stdout, 0, $at) . $stderr,
            'result' => json_decode(substr($stdout, $at + strlen("\n@@RESULT ")), true, 8, JSON_THROW_ON_ERROR),
        ];
        self::assertNull($request['result']['uncaught'], $request['output']);
        self::assertDoesNotMatchRegularExpression(
            '/(?:PHP )?(?:Warning|Notice|Deprecated|Fatal error):/',
            $request['output'],
            'the page raised a PHP diagnostic'
        );

        return $request;
    }

    /** The sign-in page as a visitor with no session opens it. */
    private static function signInPage(): string
    {
        $page = self::request('202-login.php', ['P202_SU_SESSION' => 'none']);
        self::assertStringContainsString('id="login-form"', $page['output'], 'the sign-in page rendered');

        return $page['output'];
    }

    private static function assertAdShown(string $page, string $why): void
    {
        self::assertStringContainsString(self::SLOT, $page, $why . ': the slot is on the page');
        self::assertStringContainsString(self::TAG, $page, $why . ': and the tag that fills it');
    }

    public function testAPaidInstallThatHidItShowsNoAd(): void
    {
        self::hideSetting(true);
        self::licence(true);
        $page = self::signInPage();
        self::assertStringNotContainsString(self::SLOT, $page, 'no slot');
        self::assertStringNotContainsString(self::TAG, $page, 'and no Google tag loaded for it');
    }

    /** @return iterable<string, array{?bool, int}> */
    public static function adShownLicences(): iterable
    {
        yield 'free licence' => [false, 3600];
        yield 'paid, said 31 days ago (too old: unknown)' => [true, 31 * 86400];
        yield 'nothing recorded (unknown)' => [null, 0];
    }

    /** @dataProvider adShownLicences */
    public function testTheSettingIsIgnoredUnlessTheLicenceIsKnownToBePaid(?bool $paid, int $ago): void
    {
        self::hideSetting(true);
        if ($paid !== null) {
            self::licence($paid, $ago);
        }
        self::assertAdShown(self::signInPage(), 'hidden on a licence not known to be paid');
    }

    /** User 1 with no install_hash: its own key is the install's, as the sign-in reads it. */
    public function testWithoutAnInstallHashUserOnesOwnKeyDecides(): void
    {
        self::q("UPDATE 202_users SET install_hash = '' WHERE user_id = 1");
        self::hideSetting(true);
        self::licence(true);
        self::assertStringNotContainsString(self::SLOT, self::signInPage(), 'paid on user 1\'s own key');
        self::q('DELETE FROM 202_licence_answers WHERE key_sha256 = SHA2(' . self::str(self::KEY) . ', 256)');
        self::licence(false);
        self::assertAdShown(self::signInPage(), 'free on user 1\'s own key');
    }

    public function testAPaidInstallShowsTheAdUntilAnAdminHidesIt(): void
    {
        self::licence(true);
        self::assertAdShown(self::signInPage(), 'no setting saved');
        self::hideSetting(false);
        self::assertAdShown(self::signInPage(), 'set to shown');
    }

    /** A database the 1.9.81 upgrade has not reached has no table: the page still renders, with its ad. */
    public function testWithoutTheTableThePageRendersWithItsAd(): void
    {
        self::licence(true);
        self::q('RENAME TABLE 202_sign_in_page TO 202_sign_in_page_away');
        try {
            self::assertAdShown(self::signInPage(), 'no table');
        } finally {
            self::q('RENAME TABLE 202_sign_in_page_away TO 202_sign_in_page');
        }
    }

    /** The version Settings shows for the sign-in ad form, as a browser posts it back. */
    private static function shown(): array
    {
        $page = self::request('202-account/administration.php');
        self::assertSame(1, preg_match(
            '/name="' . preg_quote(ShownSettings::FIELD . '[sign_in_ad]', '/') . '" value="([^"]+)"/',
            $page['output'],
            $found
        ), 'Settings shows the sign-in ad form\'s version');

        return ['sign_in_ad' => $found[1]];
    }

    private static function save(string $choice): void
    {
        self::request('202-account/administration.php', ['P202_SU_POST' => json_encode([
            ShownSettings::FIELD => self::shown(), 'token' => 'SESSION', 'sign_in_ad' => $choice,
        ], JSON_THROW_ON_ERROR)]);
    }

    public function testAPaidInstallsAdminHidesItOnSettings(): void
    {
        self::licence(true);
        $settings = self::request('202-account/administration.php')['output'];
        self::assertMatchesRegularExpression('/id="sign-in-ad".*?<fieldset>/s', $settings, 'the switch is enabled');
        self::assertStringContainsString('Paid licences only.', $settings);
        self::save('hide');
        self::assertSame(1, self::stored(), 'the admin\'s choice is stored for the install');
        self::assertStringNotContainsString(self::SLOT, self::signInPage());
        self::save('show');
        self::assertSame(0, self::stored());
        self::assertAdShown(self::signInPage(), 'shown again');
    }

    /** @return iterable<string, array{?bool, string}> */
    public static function notPaid(): iterable
    {
        yield 'free' => [false, 'licence is free, so the ad always shows'];
        yield 'unknown' => [null, 'not confirmed yet'];
    }

    /** @dataProvider notPaid */
    public function testSettingsOffersItDisabledAndRefusesItUnlessPaid(?bool $paid, string $note): void
    {
        if ($paid !== null) {
            self::licence($paid);
        }
        $settings = self::request('202-account/administration.php')['output'];
        self::assertMatchesRegularExpression('/id="sign-in-ad".*?<fieldset disabled>/s', $settings, 'the switch is disabled');
        self::assertStringContainsString($note, $settings);
        self::save('hide');
        self::assertNull(self::stored(), 'a posted hide is refused');
    }
}
