<?php

declare(strict_types=1);

namespace Tests\Http;

use Prosper202\Database\Connection;
use Tests\Apps\Apple\CapturingMysqli;
use Tests\TestCase;

/**
 * Which privacy setting the click path applies to a visitor: the stricter of
 * the install's (connect2.php's bootstrap, $_SESSION['privacy']) and the
 * setting of the account whose link was clicked (p202ApplyOwnerPrivacy()),
 * and — until an endpoint has said whose click it is — none at all: the
 * visitor is held back.
 *
 * The click path applied the install's alone. Measured live, an account set
 * to 'all' under an install set to 'disabled' had its visitor's address
 * stored as it arrived and was set every click cookie. This runs connect2.php's
 * own functions, extracted from its source (which a test cannot include),
 * against a database double holding the two accounts' rows.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class OwnerPrivacyTest extends TestCase
{
    use CapturingMysqli;

    private const FUNCTIONS = [
        'p202StoredVisitorIp', 'p202ApplyOwnerPrivacy', 'p202PrivacyInForce', 'trackingEnabled',
        'p202MayRecogniseVisitor', 'p202ClickIdentity', 'p202ClickCookieJs', 'p202VisitorMayBeInEu',
        'p202DcsClickJs', 'p202InstallPrivacy', 'p202PrivacySwitches', 'p202AddressMasked', 'p202CookiesAllowed',
        'p202WithConsentCookies', 'p202VisitorWithdrew', 'p202MayGuessClickByAddress', 'p202QueryAsSent',
    ];

    private const VISITOR = '203.0.113.77';
    /** The account's identity keys, which the withdrawn-visitor read hashes the cookie with. */
    private const KEYS = ['FROM 202_identity_keys' => [['hash_key' => 'abababababababababababababababababababababababababababababababab',
        'link_key' => 'cdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcd']]];

    private string $log = '';

    protected function setUp(): void
    {
        parent::setUp();
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/202-config/connect2.php');
        foreach (self::FUNCTIONS as $name) {
            self::assertSame(1, preg_match('/^function ' . $name . '\(.*?^\}\n/ms', $source, $m), $name);
            eval($m[0]);
        }
        // The visitor behind a listed proxy (TrustedProxies).
        putenv('P202_TRUSTED_PROXIES=10.0.0.1');
        $_SERVER = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => self::VISITOR, 'SCRIPT_NAME' => '/x.php'];
        $_COOKIE = ['p202vid' => str_repeat('a', 32)];
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202-owner-privacy-');
        ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        @unlink($this->log);
        putenv('P202_TRUSTED_PROXIES');
        parent::tearDown();
    }

    /** @param array<int, string|null> $settings user id => user_pref_privacy */
    private function conn(array $settings): Connection
    {
        $rows = [];
        foreach ($settings as $user => $setting) {
            $rows[] = ['user_id' => $user, 'user_pref_privacy' => $setting];
        }

        return new Connection($this->capturingDb(self::KEYS + ['FROM 202_users_pref' => $rows]));
    }

    /** @return array{bool, string, string, ?string} in full, stored address, cookie script, p202vid */
    private static function visitor(): array
    {
        return [
            trackingEnabled(),
            p202StoredVisitorIp(),
            p202ClickCookieJs(['tracking202subid' => '41']),
            p202ClickIdentity([], true)->cookieValue,
        ];
    }

    public function testBeforeAnEndpointNamesTheOwnerTheVisitorIsHeldBack(): void
    {
        $_SESSION = ['privacy' => 'disabled'];
        self::assertSame([false, '203.0.113.0', '', null], self::visitor());
        self::assertStringContainsString(
            'asked before the request named whose click this is (/x.php); holding back',
            (string) file_get_contents($this->log)
        );
    }

    /** @return iterable<string, array{string, array<int, string|null>, int, bool}> */
    public static function settings(): iterable
    {
        yield 'the install tracks, the owner holds back' => ['disabled', [1 => 'disabled', 2 => 'all'], 2, false];
        yield 'the install holds back, the owner tracks' => ['all', [1 => 'all', 2 => 'disabled'], 2, false];
        yield 'both track' => ['disabled', [1 => 'disabled', 2 => 'disabled'], 2, true];
        yield 'the first account is the install' => ['disabled', [1 => 'disabled'], 1, true];
        // The bootstrap's read and the owner's are two reads: a stricter
        // install setting from the first still holds.
        yield 'a stricter install setting from the bootstrap' => ['all', [1 => 'disabled', 2 => 'disabled'], 2, false];
        // PrivacySetting holds back for a stored value that is not a setting.
        yield 'the owner\'s value is not a setting' => ['disabled', [1 => 'disabled', 2 => 'EU'], 2, false];
        // No preferences row for the owner: the column's default, 'disabled'.
        yield 'the owner has no preferences row' => ['disabled', [1 => 'disabled'], 2, true];
    }

    /**
     * @dataProvider settings
     * @param array<int, string|null> $rows
     */
    public function testTheStricterOfTheInstallsAndTheOwnersGoverns(
        string $bootstrap,
        array $rows,
        int $owner,
        bool $inFull
    ): void {
        $_SESSION = ['privacy' => $bootstrap];
        p202ApplyOwnerPrivacy((string) $owner, $this->conn($rows));
        if ($inFull) {
            $script = "createCookie(\"tracking202subid\",\"41\",0);\n";
            self::assertSame([true, self::VISITOR, $script, str_repeat('a', 32)], self::visitor());
        } else {
            self::assertSame([false, '203.0.113.0', '', null], self::visitor(), 'held back: masked, no cookie');
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function noOwner(): iterable
    {
        yield 'NULL (no row)' => [null];
        yield 'zero' => ['0'];
        yield 'not a number' => ['2abc'];
        yield 'negative' => [-2];
    }

    /** @dataProvider noOwner */
    public function testARowThatNamesNoAccountHoldsBack(mixed $owner): void
    {
        $_SESSION = ['privacy' => 'disabled'];
        p202ApplyOwnerPrivacy($owner, $this->conn([1 => 'disabled']));
        self::assertSame([false, '203.0.113.0', '', null], self::visitor());
        self::assertStringContainsString('the click names no account', (string) file_get_contents($this->log));
    }

    public function testASettingThatCannotBeReadHoldsBack(): void
    {
        $_SESSION = ['privacy' => 'disabled'];
        $db = $this->getMockBuilder(\mysqli::class)->disableOriginalConstructor()->getMock();
        $db->method('prepare')->willThrowException(new \mysqli_sql_exception('gone away'));
        p202ApplyOwnerPrivacy('2', new Connection($db));
        self::assertSame([false, '203.0.113.0', '', null], self::visitor());
    }

    /**
     * The landing page's t202Subid segment follows the click cookies' rule and
     * the visitor's consent; its update proof is PageUpdateTest's.
     */
    public function testTheSubidSegmentFollowsTheCookieRuleAndConsent(): void
    {
        $noKey = $this->getMockBuilder(\mysqli::class)->disableOriginalConstructor()->getMock();
        $noKey->method('prepare')->willThrowException(new \mysqli_sql_exception('gone away'));
        $_SESSION = ['privacy' => 'disabled'];
        p202ApplyOwnerPrivacy(2, $this->conn([1 => 'disabled', 2 => 'disabled']));
        self::assertSame(
            'try { if (typeof window.p202DcsClick === "function") window.p202DcsClick({"t202Subid":"41","t202SourceId":""}); } catch (e) {}' . "\n",
            p202DcsClickJs([], 41, 12, 2, $noKey)
        );
        self::assertSame('', p202DcsClickJs(['p202_consent' => '0'], 41, 12, 2, $noKey), 'refused');
        self::assertSame('', p202DcsClickJs([], 0, 12, 2, $noKey), 'no click');

        p202ApplyOwnerPrivacy(2, $this->conn([1 => 'disabled', 2 => 'all']));
        self::assertSame('', p202DcsClickJs([], 41, 12, 2, $noKey), 'held back by the owner\'s setting');
    }

    public function testALaterOwnerReplacesAnEarlierOne(): void
    {
        // off.php: a lookup among the first account's clicks, then the
        // cookie for the click it found, another account's.
        $_SESSION = ['privacy' => 'disabled'];
        p202ApplyOwnerPrivacy(2, $this->conn([1 => 'disabled', 2 => 'all']));
        self::assertFalse(trackingEnabled());
        p202ApplyOwnerPrivacy(1, $this->conn([1 => 'disabled']));
        self::assertTrue(trackingEnabled());
    }

    private const TCF_YES = 'CQvrpYAQvrpYAAfAAAENAAFgAMIAAAAAAAAAF5wAwABAAGAXmAAAAAAA.IAAA.YAAAAAAAAAAA';

    /** Account 2 asks first and sets cookies after a yes; the visitor cannot be placed. */
    private function connAsking(array $columns = []): Connection
    {
        return new Connection($this->capturingDb(self::KEYS + ['FROM 202_users_pref' => [
            ['user_id' => 1, 'user_pref_privacy' => 'disabled'],
            $columns + ['user_id' => 2, 'user_pref_privacy' => 'eu', 'user_pref_privacy_masking' => 'disabled',
                'user_pref_privacy_cookies' => 'disabled', 'user_pref_privacy_consent' => 'eu'],
        ]]));
    }

    public function testAConsentCookieAnswersForAVisitorWhoIsAskedFirst(): void
    {
        $_SESSION = ['privacy' => 'disabled'];
        $_GET = ['t202id' => '7'];
        p202ApplyOwnerPrivacy(2, $this->connAsking());
        self::assertNull(p202ClickIdentity($_GET, true)->cookieValue, 'no answer: not linked');

        $_COOKIE['euconsent-v2'] = self::TCF_YES;
        p202ApplyOwnerPrivacy(2, $this->connAsking());
        self::assertSame(['t202id' => '7', 'p202_consent' => '1'], $_GET);
        self::assertSame(str_repeat('a', 32), p202ClickIdentity($_GET, true)->cookieValue);

        p202ApplyOwnerPrivacy(2, $this->connAsking(['user_pref_consent_signals' => 'off']));
        self::assertSame(['t202id' => '7'], $_GET, 'the answer an earlier owner\'s rules gave is taken back');

        $_COOKIE['euconsent-v2'] = strtr(self::TCF_YES, ['AMIAAA' => 'AAAAAA']);
        p202ApplyOwnerPrivacy(2, $this->connAsking());
        self::assertSame('0', $_GET['p202_consent']);
        self::assertTrue(p202ClickIdentity($_GET, true)->refused);

        // An account that asks no one: restricted reads nothing for them, all does.
        p202ApplyOwnerPrivacy(2, $this->conn([1 => 'disabled', 2 => 'disabled']));
        self::assertSame(['t202id' => '7'], $_GET);
        $all = ['user_pref_privacy' => 'disabled', 'user_pref_privacy_consent' => 'disabled', 'user_pref_consent_signals' => 'all'];
        p202ApplyOwnerPrivacy(2, $this->connAsking($all));
        self::assertSame('0', $_GET['p202_consent']);
    }

    public function testReadingCookiesForEveryoneAsksWhoeverMayBeInEurope(): void
    {
        $_SESSION = ['privacy' => 'disabled'];
        $_GET = [];
        $all = ['user_pref_privacy' => 'disabled', 'user_pref_privacy_consent' => 'disabled', 'user_pref_consent_signals' => 'all'];
        p202ApplyOwnerPrivacy(2, $this->connAsking($all));
        self::assertNull(p202ClickIdentity($_GET, true)->cookieValue, 'an address nobody can place, no cookie: asked first');
        $_COOKIE['euconsent-v2'] = self::TCF_YES;
        p202ApplyOwnerPrivacy(2, $this->connAsking($all));
        self::assertNotNull(p202ClickIdentity($_GET, true)->cookieValue);
        $_SERVER['HTTP_SEC_GPC'] = '1';
        self::assertNull(p202ClickIdentity($_GET, true)->cookieValue, 'Global Privacy Control wins over a yes');
    }

    public function testTheRequestsOwnRefusalStandsOverACookiesYes(): void
    {
        $_SESSION = ['privacy' => 'disabled'];
        $_GET = ['p202_consent' => '0'];
        $_COOKIE['euconsent-v2'] = self::TCF_YES;
        p202ApplyOwnerPrivacy(2, $this->connAsking());
        self::assertSame('0', $_GET['p202_consent']);
    }

    public function testTheShorterCookieLifetimeApplies(): void
    {
        $_SESSION = ['privacy' => 'disabled'];
        $lifetime = function (mixed $install, mixed $owner): int {
            p202ApplyOwnerPrivacy(2, new Connection($this->capturingDb(self::KEYS + ['FROM 202_users_pref' => [
                ['user_id' => 1, 'user_pref_privacy' => 'disabled', 'user_pref_visitor_cookie_days' => $install],
                ['user_id' => 2, 'user_pref_privacy' => 'disabled', 'user_pref_visitor_cookie_days' => $owner],
            ]])));
            $identity = p202ClickIdentity([], true);

            return (new \ReflectionProperty($identity, 'cookieDays'))->getValue($identity);
        };
        self::assertSame(30, $lifetime(90, '30'));
        self::assertSame(90, $lifetime('90', 395));
        self::assertSame(395, $lifetime(395, 395));
        self::assertSame(180, $lifetime(395, 396), 'longer than 13 months is no setting');
        self::assertSame(180, $lifetime(395, 0));
        self::assertSame(180, $lifetime(null, null), 'before the upgrade the row has no such column');
    }

    public function testAVisitorWhoWithdrewIsNotRecognisedUntilTheySayYes(): void
    {
        $_SESSION = ['privacy' => 'disabled'];
        $prefs = [['user_id' => 1, 'user_pref_privacy' => 'disabled'], ['user_id' => 2, 'user_pref_privacy' => 'disabled']];
        $with = fn (array $signals): Connection => new Connection($this->capturingDb(
            self::KEYS + ['FROM 202_users_pref' => $prefs, 'FROM 202_identity_signals' => $signals]
        ));
        p202ApplyOwnerPrivacy(2, $with([['withdrawn_at' => null]]));
        self::assertSame(str_repeat('a', 32), p202ClickIdentity([], true)->cookieValue);

        p202ApplyOwnerPrivacy(2, $with([['withdrawn_at' => 1700000000]]));
        $identity = p202ClickIdentity([], true);
        self::assertNull($identity->cookieValue, 'neither the old id nor a new one');
        self::assertSame([], $identity->signals);
        $yes = p202ClickIdentity(['p202_consent' => '1'], true)->cookieValue;
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $yes);
        self::assertNotSame(str_repeat('a', 32), $yes, 'a yes starts a new id');
    }

    public function testAWithdrawalThatCannotBeReadLeavesTheCookieUnread(): void
    {
        $_SESSION = ['privacy' => 'disabled'];
        p202ApplyOwnerPrivacy(2, new Connection($this->capturingDb(['FROM 202_users_pref' => [
            ['user_id' => 1, 'user_pref_privacy' => 'disabled'], ['user_id' => 2, 'user_pref_privacy' => 'disabled'],
        ]])));
        $identity = p202ClickIdentity([], true);
        self::assertNull($identity->cookieValue);
        self::assertNull(
            (new \ReflectionProperty($identity, 'lostCookie'))->getValue($identity),
            'one failed read must not expire the browser\'s id'
        );
        self::assertStringContainsString('whether a visitor withdrew could not be read', (string) file_get_contents($this->log));
    }

    /** @return iterable<string, array{string, array<string, string>, array<string, string>, bool}> */
    public static function guesses(): iterable
    {
        yield 'tracked in full' => ['disabled', [], [], true];
        yield 'Global Privacy Control' => ['disabled', [], ['HTTP_SEC_GPC' => '1'], false];
        yield 'a no on the link' => ['disabled', ['p202_consent' => '0'], [], false];
        yield 'held back, by a masked address' => ['all', [], [], true];
        yield 'held back and refusing' => ['all', ['p202_consent' => '0'], [], false];
        yield 'no click cookie, and the address in full' => [
            '{"user_pref_privacy": "all", "' . \Prosper202\Http\PrivacyPurpose::Masking->column() . '": "disabled"}', [], [], false,
        ];
    }

    /**
     * @dataProvider guesses
     * @param array<string, string> $get
     * @param array<string, string> $server
     */
    public function testWhoseLastClickMayBeGuessedFromTheirAddress(string $setting, array $get, array $server, bool $may): void
    {
        $_SESSION = ['privacy' => 'disabled'];
        $_SERVER += $server;
        if ($setting[0] === '{') {
            $GLOBALS['p202PrivacyInForce'] = \Prosper202\Http\PrivacySwitches::fromRow(json_decode($setting, true));
        } else {
            p202ApplyOwnerPrivacy(2, $this->conn([1 => 'disabled', 2 => $setting]));
        }
        self::assertSame($may, p202MayGuessClickByAddress($get));
    }

    public function testTheQueryIsPassedOnWithTheConsentTheLinkSent(): void
    {
        $param = 'p202_consent';
        $GLOBALS['p202ConsentAsSent'] = [];
        $_GET = ['a' => '1', $param => '0', 'b' => '2']; // a consent cookie's answer
        self::assertSame(['a' => '1', 'b' => '2'], p202QueryAsSent());
        $GLOBALS['p202ConsentAsSent'] = [$param => '1'];
        self::assertSame(['a' => '1', $param => '1', 'b' => '2'], p202QueryAsSent());
        unset($GLOBALS['p202ConsentAsSent']);
        self::assertSame($_GET, p202QueryAsSent(), 'no rules were applied');
    }
}
