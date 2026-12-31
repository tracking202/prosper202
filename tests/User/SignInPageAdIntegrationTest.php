<?php

declare(strict_types=1);

namespace Tests\User;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\DataSeeder;
use Prosper202\User\ShownSettings;
use Tests\Support\ScratchDir;

/**
 * The sign-in page's ad (W3ZX), run as the web server runs the pages
 * (tests/Auth/fixtures/session-user-runner.php): 202-login.php hides it only
 * when an admin turned it off on Account › Settings AND the install's
 * licence was last said to be paid within the grace period; a free licence,
 * an unknown one and a setting that cannot be read all show it. Settings
 * offers the switch only to a paid install, and its save refuses otherwise.
 *
 * The page shows without them; its script's request for the wallpaper and
 * banner (202-account/ajax/wallpaper.php) is answered by
 * fixtures/wallpaper-service.php, over the page's own TLS connection.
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
    private const SLOT = 'class="p202-standalone__ad"';
    /** Where the page's script puts the ad; hidden until then. */
    private const PLACE = '<div data-p202-sign-in-ad hidden></div>';
    private const LINK = 'https://sponsors.tracking202.com/c/7';
    private const WALLPAPER = ['wallpaperImg' => 'https://sponsors.tracking202.com/i/1', 'wallpaperUrl' => 'https://sponsors.tracking202.com/c/1'];
    private const BANNER = ['img' => 'https://sponsors.tracking202.com/i/7-0123456789abcdef.png', 'url' => self::LINK, 'alt' => 'Host "with" <us>'];

    private static string $service = '';

    /** @var resource|null */
    private static $serviceProcess = null;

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
        self::startService();
    }

    private static function startService(): void
    {
        self::$service = sys_get_temp_dir() . '/p202-wallpaper-service-' . getmypid();
        if (!is_dir(self::$service) && !mkdir(self::$service, 0700)) {
            throw new \RuntimeException('could not create ' . self::$service);
        }
        $process = proc_open([PHP_BINARY, __DIR__ . '/fixtures/wallpaper-service.php', self::$service],
            [1 => ['file', self::$service . '/log', 'a'], 2 => ['file', self::$service . '/log', 'a']], $pipes);
        self::assertIsResource($process);
        self::$serviceProcess = $process;
        for ($i = 0; $i < 200 && !is_file(self::$service . '/port'); $i++) {
            usleep(50_000);
        }
        self::assertFileExists(self::$service . '/port', 'the wallpaper service started: ' . (string) file_get_contents(self::$service . '/log'));
    }

    /** What the service answers from here on; null is a failure. */
    private static function answer(?string $body): void
    {
        $file = self::$service . '/answer';
        if ($body !== null) {
            self::assertNotFalse(file_put_contents($file, $body));
        } elseif (is_file($file)) {
            unlink($file);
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
        if (self::$serviceProcess !== null) {
            proc_terminate(self::$serviceProcess);
            proc_close(self::$serviceProcess);
            self::$serviceProcess = null;
        }
        ScratchDir::remove(self::$service);
        ScratchDir::remove(self::$sessions);
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
        self::answer(json_encode(self::WALLPAPER + ['banner' => self::BANNER], JSON_THROW_ON_ERROR));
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
        $env += self::proxy();
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1',
                '-d', 'curl.cainfo=' . self::$service . '/ca.pem',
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

    /** The sign-in page as a visitor with no session sees it, once its script has asked for what another host puts on it. */
    private static function signInPage(): string
    {
        $page = self::request('202-login.php', ['P202_SU_SESSION' => 'none'])['output'];
        self::assertStringContainsString('id="login-form"', $page, 'the sign-in page rendered');
        self::assertStringNotContainsString('sponsors.tracking202.com', $page, 'and waited for no other host');
        $answer = json_decode(self::outputOf(dirname(__DIR__, 2) . '/202-account/ajax/wallpaper.php'), true, 4, JSON_THROW_ON_ERROR);

        return str_replace(self::PLACE, $answer['ad'], $page) . ($answer['wallpaper']['img'] ?? '');
    }

    /** What an endpoint that opens no session answers. */
    private static function outputOf(string $file): string
    {
        $proc = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'curl.cainfo=' . self::$service . '/ca.pem', $file],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, self::proxy() + getenv());
        self::assertIsResource($proc);
        $answer = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame([0, ''], [proc_close($proc), $errors], $answer);

        return $answer;
    }

    /** @return array<string, string> the environment that sends a request to the wallpaper service */
    private static function proxy(): array
    {
        $proxy = 'http://127.0.0.1:' . trim((string) file_get_contents(self::$service . '/port'));

        return ['https_proxy' => $proxy, 'HTTPS_PROXY' => $proxy, 'no_proxy' => '', 'NO_PROXY' => ''];
    }

    private static function assertAdShown(string $page, string $why): void
    {
        self::assertStringContainsString(self::SLOT, $page, $why . ': the ad is on the page');
        self::assertStringContainsString('<a href="' . self::LINK . '"', $page, $why . ': with its link');
    }

    public function testAPaidInstallThatHidItShowsNoAd(): void
    {
        self::hideSetting(true);
        self::licence(true);
        $page = self::signInPage();
        self::assertStringNotContainsString(self::SLOT, $page, 'no ad');
        self::assertStringNotContainsString(self::LINK, $page, 'and no link of it');
        self::assertStringContainsString(self::WALLPAPER['wallpaperImg'], $page, 'the wallpaper stays');
    }

    public function testTheAdIsAMarkedImageInALinkFromTheOneRequestThePageMakes(): void
    {
        $log = self::$service . '/requests';
        self::assertNotFalse(file_put_contents($log, ''));
        $page = self::signInPage();
        self::assertStringContainsString('<div class="p202-standalone__ad"><span class="p202-standalone__ad-label">Ad</span>'
            . '<a href="' . self::LINK . '" target="_blank" rel="noopener noreferrer sponsored" referrerpolicy="no-referrer">'
            . '<img src="' . self::BANNER['img'] . '" alt="Host &quot;with&quot; &lt;us&gt;" width="288" height="200"', $page);
        self::assertStringContainsString('<meta name="referrer" content="same-origin">', $page);
        self::assertSame("CONNECT my.prosper202.com:443 HTTP/1.1 | POST /api/ads/wallpapers/extern HTTP/1.1\n", file_get_contents($log));
    }

    /** @return iterable<string, array{?string, bool}> the answer, and whether its wallpaper shows */
    public static function answersWithNoAd(): iterable
    {
        yield 'the service from before banners' => ['{"wallpaperImg":"https:\/\/dp5k1x6z3k332.cloudfront.net\/wallpaper202.jpg",'
            . '"wallpaperUrl":"http:\/\/prosper202.com\/apps\/?utm_source=p202pro"}', true];
        yield 'no banner live' => [json_encode(self::WALLPAPER, JSON_THROW_ON_ERROR), true];
        yield 'a banner from another host' => [json_encode(self::WALLPAPER + ['banner' => ['url' => 'https://evil.example/'] + self::BANNER], JSON_THROW_ON_ERROR), true];
        yield 'an error page' => ['<html>502 Bad Gateway</html>', true];
        yield 'a failure' => [null, true];
        yield 'a wallpaper from another host' => ['{"wallpaperImg":"https://evil.example/x.jpg","wallpaperUrl":"https://evil.example/"}', false];
    }

    /** @dataProvider answersWithNoAd */
    public function testWithNoAdToShowThePageHasNoGapForIt(?string $answer, bool $wallpaper): void
    {
        self::answer($answer);
        $page = self::signInPage();
        self::assertStringNotContainsString('p202-standalone__ad', $page);
        self::assertStringNotContainsString('evil.example', $page);
        self::assertSame($wallpaper, preg_match('~\.jpg$|sponsors\.tracking202\.com/i/1$~', $page) === 1);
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

    /** A database the 1.9.80 upgrade has not reached has no table: the page still renders, with its ad. */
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
