<?php

declare(strict_types=1);

namespace Tests\Conversion;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\LastClickOfVisitor;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Identity\IdentityGraph;
use Prosper202\Identity\IdentityKeys;
use Prosper202\Identity\IdentitySignal;
use Prosper202\Identity\SignalType;

/**
 * The visitor cookie's match (p202VisitorCookieClick(), LastClickOfVisitor)
 * on a real server, with the graph written by IdentityGraph itself, and that
 * no inferred match queues a traffic source postback.
 *
 * Skips unless P202_TEST_DB_HOST (and friends) name a scratch database.
 *
 * @group integration
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class VisitorCookieMatchIntegrationTest extends TestCase
{
    private const OWNER = 1;
    private const OTHER = 2;
    private const VID = '0123456789abcdef0123456789abcdef';
    private const PHONE = 'fedcba9876543210fedcba9876543210';
    private const DAY = 86400;

    private \mysqli $db;
    private Connection $conn;
    private int $now;

    protected function setUp(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            self::markTestSkipped('No test database configured (set P202_TEST_DB_HOST).');
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        if (!class_exists('DataEngine', false)) {
            eval('class DataEngine { public function setDirtyHour($id) {} public function getSummary($s,$e,$p,$u=1,$up=false,$n=false){ return ""; } }');
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        $db = mysqli_connect(
            $host,
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::assertInstanceOf(\mysqli::class, $db);
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        foreach (
            ['202_clicks', '202_clicks_spy', '202_clicks_visitor', '202_click_latest_visits', '202_conversion_logs',
            '202_identity_keys', '202_identity_signals', '202_identity_visitors', '202_identity_observations',
            '202_identity_merges', '202_aff_campaigns', '202_ppc_account_pixels', '202_notification_pending',
            '202_users_pref'] as $table
        ) {
            $db->query('TRUNCATE TABLE ' . $table);
        }
        $this->db = $db;
        $this->conn = new Connection($db);
        $this->now = time();
        $this->q("INSERT INTO 202_users_pref (user_id, user_pref_privacy) VALUES (1, 'disabled'), (2, 'disabled')");
        ini_set('error_log', '/dev/null');
    }

    private function q(string $sql): void
    {
        self::assertTrue($this->db->query($sql), $this->db->error . ' in ' . $sql);
    }

    private function click(int $id, int $ago, int $user = self::OWNER): void
    {
        foreach (['202_clicks', '202_clicks_spy'] as $table) {
            $this->q(sprintf('INSERT INTO %s SET click_id = %d, user_id = %d, aff_campaign_id = 5, ppc_account_id = 7,'
                . ' click_payout = 3, click_time = %d', $table, $id, $user, $this->now - $ago));
        }
    }

    private function seen(int $click, int $ago, string $vid = self::VID, int $user = self::OWNER, ?string $customer = null): void
    {
        $signals = [new IdentitySignal(SignalType::VISITOR_COOKIE, $vid)];
        if ($customer !== null) {
            $signals[] = new IdentitySignal(SignalType::CUSTOMER, $customer);
        }
        $this->conn->transaction(fn (): ?int => (new IdentityGraph($this->conn))->attachClick($user, $click, $this->now - $ago, $signals));
    }

    private function find(string $vid = self::VID, int $user = self::OWNER): ?int
    {
        return LastClickOfVisitor::find($this->conn, $vid, $user, $this->now - LastClickOfVisitor::LOOKBACK);
    }

    public function testItIsTheVisitorsLatestClickNotTheHighestId(): void
    {
        $this->click(200, 2 * self::DAY);
        $this->click(100, self::DAY);
        $this->click(300, 60);
        $this->seen(200, 2 * self::DAY);
        $this->seen(100, self::DAY);
        $this->seen(300, 60, self::PHONE);

        self::assertSame(100, $this->find(), 'the latest by time, and not another visitor\'s later click');
    }

    public function testAClickThirtyDaysBackMatchesAndOneOlderDoesNot(): void
    {
        $this->click(100, 31 * self::DAY);
        $this->seen(100, 31 * self::DAY);
        self::assertNull($this->find());

        $this->click(101, 29 * self::DAY);
        $this->seen(101, 29 * self::DAY);
        self::assertSame(101, $this->find());
    }

    /** One person on two devices, joined by a signed customer id. */
    public function testTheGraphJoinsThePersonsOtherDevice(): void
    {
        $this->click(100, 2 * self::DAY);
        $this->click(101, self::DAY);
        $this->seen(100, 2 * self::DAY, self::VID, self::OWNER, 'cust-1');
        $this->seen(101, self::DAY, self::PHONE, self::OWNER, 'cust-1');

        self::assertSame(101, $this->find());
        self::assertSame(101, $this->find(self::PHONE));
    }

    public function testAnotherAccountsClicksAreNeverMatched(): void
    {
        $this->click(100, 60, self::OTHER);
        $this->seen(100, 60, self::VID, self::OTHER);

        self::assertNull($this->find(), 'the same browser, on another account');
        self::assertSame(100, $this->find(self::VID, self::OTHER));
        // A graph row of this account naming a click that is another's.
        $this->click(101, 120);
        $this->seen(101, 120);
        $this->q('UPDATE 202_clicks SET user_id = ' . self::OTHER . ' WHERE click_id = 101');
        self::assertNull($this->find());
    }

    public function testAnUnknownCookieMintsNoKeys(): void
    {
        self::assertNull($this->find());
        self::assertSame('0', $this->db->query('SELECT COUNT(*) FROM 202_identity_keys')->fetch_row()[0]);
    }

    public function testACookieLastSeenUnderTheReplacedKeyStillMatches(): void
    {
        $this->click(100, self::DAY);
        $this->seen(100, self::DAY);
        self::assertTrue((new IdentityKeys($this->conn))->rotateHashKey(self::OWNER, $this->now));

        self::assertSame(100, $this->find());
        $this->click(101, 60);
        $this->seen(101, 60);
        self::assertSame(101, $this->find(), 'and once it came back under the new one');
    }

    /** The mark comes first; the rows of a long history go in batches after it. */
    public function testAWithdrawnCookieMatchesNothingWhileItsRowsAreStillThere(): void
    {
        $this->click(100, 60);
        $this->seen(100, 60);
        $this->q('UPDATE 202_identity_signals SET withdrawn_at = ' . $this->now);
        self::assertNull($this->find());

        self::assertTrue((new IdentityKeys($this->conn))->rotateHashKey(self::OWNER, $this->now));
        self::assertNull($this->find(), 'under the replaced key as well');
    }

    public function testAQuarantinedCookieMatchesNothing(): void
    {
        $this->click(100, 60);
        $this->seen(100, 60);
        $this->q('UPDATE 202_identity_signals SET quarantined_at = 1');
        self::assertNull($this->find());
    }

    public function testAClickThatWithdrewConsentIsNotMatched(): void
    {
        $this->click(100, 120);
        $this->click(101, 60);
        $this->seen(100, 120);
        $this->seen(101, 60);
        IdentityGraph::withdrawBrowserSignals($this->conn, 101);
        self::assertSame(100, $this->find());
    }

    /** A pixel that names a campaign paid the visitor's later click of another campaign, at that one's payout. */
    public function testAPixelThatNamesACampaignCreditsOnlyItsClicks(): void
    {
        $this->click(100, 120);
        $this->click(101, 60);
        $this->q('UPDATE 202_clicks SET aff_campaign_id = 6 WHERE click_id = 101');
        $this->seen(100, 120);
        $this->seen(101, 60);
        $this->loadTheEndpointHelpers();
        $_SERVER['REMOTE_ADDR'] = '8.8.8.8';
        $find = fn (?int $campaign): ?int => p202VisitorCookieClick(
            $this->db,
            ['user_id' => self::OWNER, 'campaign_allows' => true],
            [],
            ['p202vid' => self::VID],
            $campaign
        );
        self::assertSame([101, 101, 100, null], [$find(null), $find(6), $find(5), $find(7)]);
    }

    private function loadTheEndpointHelpers(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/202-config/connect2.php');
        foreach (
            ['p202StoredVisitorIp', 'p202InstallPrivacy', 'p202ApplyOwnerPrivacy', 'p202PrivacyInForce', 'trackingEnabled',
            'p202MayRecogniseVisitor', 'p202VisitorMayBeInEu', 'p202WithConsentCookies', 'p202PrivacySwitches',
            'p202AddressMasked', 'p202CookiesAllowed'] as $name
        ) {
            self::assertSame(1, preg_match('/^function ' . $name . '\(.*?^\}\n/ms', $source, $m), $name);
            eval($m[0]);
        }
        require_once dirname(__DIR__, 2) . '/202-config/static-endpoint-helpers.php';
        $GLOBALS['db'] = $this->db;
        $_SESSION = ['privacy' => 'disabled'];
        $_SERVER = ['REMOTE_ADDR' => '203.0.113.9', 'SCRIPT_NAME' => '/tracking202/static/gpx.php'];
    }

    public function testAVisitorWhoMayNotBeRecognisedIsNotMatched(): void
    {
        $this->click(100, 60);
        $this->seen(100, 60);
        $this->loadTheEndpointHelpers();
        $_SERVER['REMOTE_ADDR'] = '8.8.8.8'; // outside Europe: tracked until a no
        $pixel = ['user_id' => self::OWNER, 'campaign_allows' => true];
        $cookies = ['p202vid' => self::VID];

        self::assertSame(100, p202VisitorCookieClick($this->db, $pixel, [], $cookies, null));
        self::assertNull(p202VisitorCookieClick($this->db, $pixel, ['p202_consent' => '0'], $cookies, null), 'consent withheld');
        self::assertNull(p202VisitorCookieClick($this->db, ['campaign_allows' => false] + $pixel, [], $cookies, null), 'capture off');
        self::assertNull(p202VisitorCookieClick($this->db, null, [], $cookies, null), 'nobody\'s pixel');
        self::assertNull(p202VisitorCookieClick($this->db, $pixel, [], ['p202vid' => strtoupper(self::VID)], null), 'not an id we minted');
        $_SERVER['HTTP_SEC_GPC'] = '1';
        self::assertNull(p202VisitorCookieClick($this->db, $pixel, [], $cookies, null), 'Global Privacy Control');
        unset($_SERVER['HTTP_SEC_GPC']);
        $this->q("UPDATE 202_users_pref SET user_pref_consent_signals = 'all' WHERE user_id = " . self::OWNER);
        $_COOKIE['euconsent-v2'] = 'CQvrpYAQvrpYAAfAAAENAAFgAAAAAAAAAAAAF5wAwABAAGAXmAAAAAAA.IAAA.YAAAAAAAAAAA';
        self::assertNull(p202VisitorCookieClick($this->db, $pixel, [], $cookies, null), 'a consent cookie\'s no');
        unset($_COOKIE['euconsent-v2']);
        self::assertSame(100, p202VisitorCookieClick($this->db, $pixel, [], $cookies, null), 'nothing left over');
        $this->q("UPDATE 202_users_pref SET user_pref_privacy = 'all' WHERE user_id = " . self::OWNER);
        self::assertNull(p202VisitorCookieClick($this->db, $pixel, [], $cookies, null), 'the account holds every visitor back');
    }

    /** @return iterable<string, array{MatchMethod, int}> */
    public static function methods(): iterable
    {
        foreach (MatchMethod::cases() as $method) {
            $inferred = in_array($method, [MatchMethod::VISITOR_COOKIE, MatchMethod::SAME_IP], true);
            yield $method->value => [$method, $inferred ? 0 : 1];
        }
    }

    /** @dataProvider methods */
    public function testAnInferredMatchQueuesNoTrafficSourcePostback(MatchMethod $method, int $queued): void
    {
        $this->click(100, 60);
        $this->q("INSERT INTO 202_ppc_account_pixels SET ppc_account_id = 7, pixel_type_id = 4, pixel_code = 'https://ts.example/pb?c=[[subid]]'");
        $this->q('INSERT IGNORE INTO 202_ppc_accounts SET ppc_account_id = 7, user_id = 1, ppc_network_id = 1, ppc_account_name = \'a\', ppc_account_time = 1');
        $this->q("INSERT INTO 202_aff_campaigns SET aff_campaign_id = 5, user_id = 1, aff_network_id = 1, aff_campaign_name = 'c',"
            . " aff_campaign_url = 'http://x', aff_campaign_payout = 3, aff_campaign_time = 1");

        $recorded = (new MysqlConversionRepository($this->conn))->record(self::OWNER, [
            'click_id' => 100, 'payout' => '3', 'transaction_id' => 'T-1', 'source' => 'universal_pixel', 'notify_traffic_source' => true,
        ], $method);

        self::assertFalse($recorded['duplicate']);
        $rows = $this->db->query('SELECT COUNT(*) FROM 202_notification_pending WHERE conv_id = ' . (int) $recorded['convId'])->fetch_row()[0];
        self::assertSame($queued, (int) $rows, $method->value);
    }
}
