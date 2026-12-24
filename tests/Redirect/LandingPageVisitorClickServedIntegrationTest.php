<?php

declare(strict_types=1);

namespace Tests\Redirect;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Database\Connection;
use Prosper202\Identity\ClickIdentity;

/**
 * A simple landing page's visitor reaching the offer with no click cookie,
 * through the real go.php, lp.php and lpc.php on a scratch database served
 * by `php -S` over the integration job's 202-config.php: the page's visitor
 * id (p202lpid), linked to the click by the visitor's yes, names the click
 * the offer is handed (LandingPageVisitorClick).
 *
 * Under privacy 'eu' a visitor who may be in Europe (198.51.100.61 is in no
 * GeoIP database) is set no click cookie, before or after a yes, so every
 * such visitor reached the offer with an empty subid.
 *
 * @group integration
 */
final class LandingPageVisitorClickServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const OWNER = 7601;
    /** Another account on the install. */
    private const OTHER = 7602;
    /** An account whose setting holds no visitor back. */
    private const OPEN = 7603;
    private const CAMPAIGN = 7611;
    private const CLOAKED = 7612;
    private const OTHER_CAMPAIGN = 7613;
    private const OPEN_CAMPAIGN = 7614;
    private const PAGE = 7621;
    private const CLOAKED_PAGE = 7622;
    private const OTHER_PAGE = 7623;
    private const OPEN_PAGE = 7624;
    private const PUBLIC = 100000;

    private const ACCEPTED_CLICK = 7601001;
    private const COOKIE_CLICK = 7601002;
    private const REFUSED_CLICK = 7601003;
    private const OLDER_CLICK = 7601004;
    private const NEWER_REFUSED_CLICK = 7601005;
    private const OTHER_CLICK = 7601006;
    private const CLOAKED_CLICK = 7601007;
    private const OPEN_CLICK = 7601008;

    private const ACCEPTED_ID = 'a0000000000000000000000000000001';
    private const REFUSED_ID = 'a0000000000000000000000000000002';
    private const REFUSED_LATER_ID = 'a0000000000000000000000000000003';
    private const OTHER_ID = 'a0000000000000000000000000000004';
    private const CLOAKED_ID = 'a0000000000000000000000000000005';
    private const OPEN_ID = 'a0000000000000000000000000000006';
    private const UNKNOWN_ID = 'a00000000000000000000000000000ff';

    private const PLACE = 'http://shop.example/go';
    private const CAMPAIGN_URL = self::PLACE . '?sid=[[subid]]';
    private const VISITOR = '198.51.100.61';

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $log = '';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php')) {
            self::$db = null;

            return;
        }
        self::seed();

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log,
                '-S', "127.0.0.1:$port", '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            // Visitors stand in through X-Forwarded-For from this machine (TrustedProxies).
            ['P202_TRUSTED_PROXIES' => '127.0.0.1'] + getenv()
        );
        self::$base = "http://127.0.0.1:$port";
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', $port);
            if ($socket !== false) {
                fclose($socket);
                break;
            }
            usleep(100000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        if (self::$log !== '') {
            @unlink(self::$log);
        }
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    private static function cleanUp(): void
    {
        $range = 'BETWEEN ' . self::ACCEPTED_CLICK . ' AND ' . self::OPEN_CLICK;
        $tables = [
            '202_clicks', '202_clicks_spy', '202_clicks_advance', '202_clicks_tracking', '202_clicks_variable',
            '202_google', '202_clicks_rotator', '202_clicks_record', '202_clicks_site',
            '202_attribution_rollup_dirty_clicks', '202_identity_observations', '202_identity_merges',
            '202_click_consent_refusals', '202_click_latest_visits', '202_clicks_visitor',
        ];
        foreach ($tables as $table) {
            self::q("DELETE FROM $table WHERE click_id $range");
        }
        $users = self::OWNER . ', ' . self::OTHER . ', ' . self::OPEN;
        self::q("DELETE FROM 202_clicks WHERE user_id IN ($users)");
        foreach (['202_identity_signals', '202_identity_visitors', '202_identity_merges', '202_identity_keys',
            '202_landing_pages', '202_aff_campaigns', '202_last_ips', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN ($users)");
        }
    }

    private static function seed(): void
    {
        self::cleanUp();
        $accounts = [
            self::OWNER => ['eu', [self::CAMPAIGN => [self::PAGE, 0], self::CLOAKED => [self::CLOAKED_PAGE, 1]]],
            self::OTHER => ['eu', [self::OTHER_CAMPAIGN => [self::OTHER_PAGE, 0]]],
            self::OPEN => ['disabled', [self::OPEN_CAMPAIGN => [self::OPEN_PAGE, 0]]],
        ];
        foreach ($accounts as $user => [$privacy, $campaigns]) {
            self::user($user);
            self::row('202_users_pref', [
                'user_id' => $user, 'user_pref_privacy' => $privacy, 'user_keyword_searched_or_bidded' => 'bidded',
            ]);
            foreach ($campaigns as $campaign => [$page, $cloaking]) {
                self::row('202_aff_campaigns', [
                    'aff_campaign_id' => $campaign, 'aff_campaign_id_public' => $campaign + self::PUBLIC,
                    'user_id' => $user, 'aff_network_id' => 0, 'aff_campaign_name' => 'campaign ' . $campaign,
                    'aff_campaign_url' => self::CAMPAIGN_URL, 'aff_campaign_cloaking' => $cloaking,
                    'aff_campaign_payout' => 5, 'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => time(),
                ]);
                self::row('202_landing_pages', [
                    'landing_page_id' => $page, 'user_id' => $user, 'landing_page_id_public' => $page + self::PUBLIC,
                    'aff_campaign_id' => $campaign, 'landing_page_nickname' => 'page ' . $page,
                    'landing_page_url' => 'https://lp.example/' . $page, 'landing_page_type' => 0,
                    'landing_page_time' => time(),
                ]);
            }
        }

        $conn = new Connection(self::$db);
        $repo = new MysqlClickRepository($conn);
        // click => [account, campaign, page, visitor id linked by a yes or null, seconds ago]
        $clicks = [
            self::ACCEPTED_CLICK => [self::OWNER, self::CAMPAIGN, self::PAGE, self::ACCEPTED_ID, 60],
            self::COOKIE_CLICK => [self::OWNER, self::CAMPAIGN, self::PAGE, null, 60],
            self::REFUSED_CLICK => [self::OWNER, self::CAMPAIGN, self::PAGE, self::REFUSED_ID, 60],
            self::OLDER_CLICK => [self::OWNER, self::CAMPAIGN, self::PAGE, self::REFUSED_LATER_ID, 600],
            self::NEWER_REFUSED_CLICK => [self::OWNER, self::CAMPAIGN, self::PAGE, self::REFUSED_LATER_ID, 60],
            self::OTHER_CLICK => [self::OTHER, self::OTHER_CAMPAIGN, self::OTHER_PAGE, self::OTHER_ID, 60],
            self::CLOAKED_CLICK => [self::OWNER, self::CLOAKED, self::CLOAKED_PAGE, self::CLOAKED_ID, 60],
            self::OPEN_CLICK => [self::OPEN, self::OPEN_CAMPAIGN, self::OPEN_PAGE, self::OPEN_ID, 60],
        ];
        foreach ($clicks as $click => [$user, $campaign, $page, $visitorId, $ago]) {
            $time = time() - $ago;
            $repo->recordClick(new ClickRecord(
                clickId: $click,
                userId: $user,
                clickTime: $time,
                affCampaignId: $campaign,
                landingPageId: $page,
                clickCpc: '0',
                clickPayout: '5',
            ));
            if ($visitorId !== null) {
                // As the visitor's yes links it (ConsentIntake): the page's id, asked first.
                ClickIdentity::fromRequest(['p202lpid' => $visitorId, 'p202_consent' => '1'], [], true, false, true)
                    ->attach($conn, $user, $click, $time);
                $linked = self::$db->query('SELECT COUNT(*) FROM 202_identity_observations WHERE click_id = ' . $click);
                if ($linked === false || (int) $linked->fetch_row()[0] !== 1) {
                    throw new \RuntimeException('click ' . $click . ' was not linked to its visitor id');
                }
            }
        }
        foreach ([self::REFUSED_CLICK, self::NEWER_REFUSED_CLICK] as $refused) {
            self::row('202_click_consent_refusals', ['click_id' => $refused, 'refused_at' => time() - 30]);
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        if (self::$base === '') {
            self::fail('the click scripts could not be served');
        }
    }

    /**
     * The status, headers and body of a GET from the visitor.
     *
     * @param list<string> $headers
     * @return array{int, string, string}
     */
    private function get(string $path, string $cookie = '', array $headers = []): array
    {
        $ch = curl_init(self::$base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_COOKIE => $cookie, CURLOPT_REFERER => 'https://lp.example/page',
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0 Safari/537.36',
            CURLOPT_HTTPHEADER => ['X-Forwarded-For: ' . self::VISITOR, ...$headers]]);
        $out = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);

        return [$status, substr($out, 0, $size), substr($out, $size)];
    }

    /** Where go.php sends the visitor leaving $page. */
    private function offerFrom(int $page, string $query, string $cookie = '', array $headers = []): string
    {
        [$status, $head] = $this->get(
            '/tracking202/redirect/go.php?lpip=' . ($page + self::PUBLIC) . $query,
            $cookie,
            $headers
        );
        $log = "\nserver log:\n" . (string) @file_get_contents(self::$log);
        self::assertSame(302, $status, $head . $log);
        self::assertSame(1, preg_match('~^Location:\s*(\S+)\s*$~mi', $head, $m), $head . $log);

        return $m[1];
    }

    private static function clickedOut(int $click): int
    {
        $row = self::$db->query('SELECT click_out FROM 202_clicks_record WHERE click_id = ' . $click);

        return $row === false ? -1 : (int) ($row->fetch_row()[0] ?? -1);
    }

    public function testAVisitorWhoAcceptedReachesTheOfferWithTheirClick(): void
    {
        self::assertSame(
            self::PLACE . '?sid=' . self::ACCEPTED_CLICK,
            $this->offerFrom(self::PAGE, '&p202_consent=1&p202lpid=' . self::ACCEPTED_ID)
        );
        self::assertSame(1, self::clickedOut(self::ACCEPTED_CLICK), 'the click is marked as leaving for the offer');
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function requestsThatDoNotSayYes(): iterable
    {
        yield 'no answer on the link' => ['&p202lpid=' . self::ACCEPTED_ID, []];
        yield 'a refusal on the link' => ['&p202_consent=0&p202lpid=' . self::ACCEPTED_ID, []];
        yield 'a yes in a list' => ['&p202_consent[]=1&p202lpid=' . self::ACCEPTED_ID, []];
        yield 'Global Privacy Control' => ['&p202_consent=1&p202lpid=' . self::ACCEPTED_ID, ['Sec-GPC: 1']];
        yield 'an id in capitals' => ['&p202_consent=1&p202lpid=' . strtoupper(self::ACCEPTED_ID), []];
        yield 'an id no yes linked' => ['&p202_consent=1&p202lpid=' . self::UNKNOWN_ID, []];
    }

    /**
     * @dataProvider requestsThatDoNotSayYes
     * @param list<string> $headers
     */
    public function testAVisitorHeldBackWhoseRequestDoesNotSayYesIsHandedNoClick(string $query, array $headers): void
    {
        self::assertSame(self::PLACE . '?sid=', $this->offerFrom(self::PAGE, $query, '', $headers));
    }

    public function testAClickARequestRefusedIsNotHandedOn(): void
    {
        self::assertSame(
            self::PLACE . '?sid=',
            $this->offerFrom(self::PAGE, '&p202_consent=1&p202lpid=' . self::REFUSED_ID)
        );
        self::assertSame(0, self::clickedOut(self::REFUSED_CLICK));
    }

    public function testAnOlderClickIsNotHandedOnInPlaceOfANewerOneThatWasRefused(): void
    {
        self::assertSame(
            self::PLACE . '?sid=',
            $this->offerFrom(self::PAGE, '&p202_consent=1&p202lpid=' . self::REFUSED_LATER_ID)
        );
        self::assertSame(0, self::clickedOut(self::OLDER_CLICK));
    }

    public function testAnotherAccountsVisitorIdNamesNoClickOnThisAccountsPage(): void
    {
        self::assertSame(
            self::PLACE . '?sid=',
            $this->offerFrom(self::PAGE, '&p202_consent=1&p202lpid=' . self::OTHER_ID)
        );
        self::assertSame(
            self::PLACE . '?sid=' . self::OTHER_CLICK,
            $this->offerFrom(self::OTHER_PAGE, '&p202_consent=1&p202lpid=' . self::OTHER_ID),
            'the id names its own account\'s click'
        );
    }

    public function testTheClickCookieStillComesFirst(): void
    {
        self::assertSame(
            self::PLACE . '?sid=' . self::COOKIE_CLICK,
            $this->offerFrom(
                self::PAGE,
                '&p202_consent=1&p202lpid=' . self::ACCEPTED_ID,
                'tracking202subid_a_' . self::CAMPAIGN . '=' . self::COOKIE_CLICK
            )
        );
    }

    public function testAVisitorTheSettingDoesNotHoldBackNeedsNoYesOnTheLink(): void
    {
        self::assertSame(
            self::PLACE . '?sid=' . self::OPEN_CLICK,
            $this->offerFrom(self::OPEN_PAGE, '&p202lpid=' . self::OPEN_ID)
        );
        self::assertSame(
            self::PLACE . '?sid=',
            $this->offerFrom(self::OPEN_PAGE, '&p202_consent=0&p202lpid=' . self::OPEN_ID),
            'a refusal still names no click'
        );
    }

    public function testACloakedPagesSecondHopIsHandedTheVisitorIdAndFindsTheClick(): void
    {
        $hop = $this->offerFrom(self::CLOAKED_PAGE, '&p202_consent=1&p202lpid=' . self::CLOAKED_ID);
        $parts = parse_url($hop);
        self::assertSame('/tracking202/redirect/lpc.php', $parts['path'] ?? null, $hop);
        parse_str((string) ($parts['query'] ?? ''), $query);
        self::assertSame(self::CLOAKED_ID, $query['p202lpid'] ?? null, $hop);
        self::assertSame('1', $query['p202_consent'] ?? null, $hop);
        self::assertStringNotContainsString((string) self::CLOAKED_CLICK, $hop, 'the hop is never handed the click id');

        [$status, , $body] = $this->get((string) $parts['path'] . '?' . $parts['query']);
        self::assertSame(200, $status, $body);
        self::assertStringContainsString(
            'url=' . htmlspecialchars(self::PLACE . '?sid=' . self::CLOAKED_CLICK, ENT_QUOTES, 'UTF-8') . '"',
            $body
        );
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function refusalsOnTheCloakedFirstHop(): iterable
    {
        yield 'an explicit refusal' => ['&p202_consent=0', []];
        yield 'Global Privacy Control overrides a yes' => ['&p202_consent=1', ['Sec-GPC: 1']];
        yield 'Global Privacy Control without an answer on the link' => ['', ['Sec-GPC: 1']];
    }

    /**
     * @dataProvider refusalsOnTheCloakedFirstHop
     * @param list<string> $headers
     */
    public function testACloakedFirstHopRefusalKeepsVisitorContextOffTheContinuation(
        string $consent,
        array $headers
    ): void {
        $hop = $this->offerFrom(self::CLOAKED_PAGE, '&p202lpid=' . self::CLOAKED_ID . $consent, '', $headers);
        $parts = parse_url($hop);
        self::assertSame('/tracking202/redirect/lpc.php', $parts['path'] ?? null, $hop);
        parse_str((string) ($parts['query'] ?? ''), $query);
        self::assertSame((string) (self::CLOAKED_PAGE + self::PUBLIC), $query['lpip'] ?? null, $hop);
        self::assertArrayNotHasKey('p202lpid', $query, $hop);
        self::assertSame('0', $query['p202_consent'] ?? null, 'the hop is told the refusal, never a yes: ' . $hop);
    }

    public function testACloakedPagesSecondHopFindsNoClickWithoutTheYes(): void
    {
        $hop = $this->offerFrom(self::CLOAKED_PAGE, '&p202lpid=' . self::CLOAKED_ID);
        $parts = parse_url($hop);
        parse_str((string) ($parts['query'] ?? ''), $query);
        self::assertArrayNotHasKey('p202_consent', $query, $hop);
        self::assertStringNotContainsString((string) self::CLOAKED_CLICK, $hop, 'the hop is never handed the click id');

        [$status, , $body] = $this->get((string) $parts['path'] . '?' . $parts['query']);
        self::assertSame(200, $status, $body);
        self::assertStringContainsString(
            'url=' . htmlspecialchars(self::PLACE . '?sid=', ENT_QUOTES, 'UTF-8') . '"',
            $body,
            'a held-back visitor\'s id without their yes names no click'
        );
        [, , $gpc] = $this->get((string) $parts['path'] . '?' . $parts['query'] . '&p202_consent=1', '', ['Sec-GPC: 1']);
        self::assertStringContainsString(
            'url=' . htmlspecialchars(self::PLACE . '?sid=', ENT_QUOTES, 'UTF-8') . '"',
            $gpc,
            'nor with it under Global Privacy Control'
        );
    }

    /** @return iterable<string, array{string, string}> the click cookies, the click id the offer is handed */
    public static function cloakedCookies(): iterable
    {
        $own = 'tracking202subid_a_' . self::CLOAKED . '=' . self::CLOAKED_CLICK;
        yield 'the page\'s click, then a click on another campaign' => [
            $own . '; tracking202subid=' . self::COOKIE_CLICK, (string) self::CLOAKED_CLICK,
        ];
        yield 'the legacy cookie of the page\'s campaign' => [
            'tracking202subid_a_' . self::CLOAKED . '-legacy=' . self::CLOAKED_CLICK
                . '; tracking202subid=' . self::COOKIE_CLICK, (string) self::CLOAKED_CLICK,
        ];
        yield 'the last click alone, on this campaign' => [
            'tracking202subid=' . self::CLOAKED_CLICK, (string) self::CLOAKED_CLICK,
        ];
        yield 'the last click alone, on another campaign' => ['tracking202subid=' . self::COOKIE_CLICK, ''];
        yield 'the last click alone, of another account' => ['tracking202subid=' . self::OTHER_CLICK, ''];
    }

    /**
     * A visitor who saw two pages has a last click and one per campaign: a
     * cloaked page hands its offer the click on its own campaign, as
     * lp.php's marks it.
     *
     * @dataProvider cloakedCookies
     */
    public function testACloakedPagesSecondHopHandsOnItsOwnCampaignsClick(string $cookies, string $expected): void
    {
        [$status, , $body] = $this->get(
            '/tracking202/redirect/lpc.php?lpip=' . (self::CLOAKED_PAGE + self::PUBLIC),
            $cookies
        );
        self::assertSame(200, $status, $body);
        self::assertStringContainsString(
            'url=' . htmlspecialchars(self::PLACE . '?sid=' . $expected, ENT_QUOTES, 'UTF-8') . '"',
            $body
        );
    }

    /**
     * go.php follows the outbound cookie for the page that set it, and
     * resolves another page's link on its own.
     */
    public function testAnOutboundLinkFollowsThePageItNames(): void
    {
        [$status, $head] = $this->get('/tracking202/static/record_simple.php?lpip=' . (self::OPEN_PAGE + self::PUBLIC));
        self::assertSame(200, $status, $head . (string) @file_get_contents(self::$log));
        self::assertSame(1, preg_match('~^Set-Cookie: (tracking202outbound=[^;]+)~mi', $head, $m), $head);
        $cookie = $m[1];
        self::assertSame(1, preg_match('~pci=(\d+)~', urldecode($cookie), $m), $cookie);

        $own = $this->offerFrom(self::OPEN_PAGE, '', $cookie);
        self::assertStringContainsString('/tracking202/redirect/pci.php?pci=' . $m[1], $own, 'the click\'s own link');
        [, $offer] = $this->get((string) parse_url($own, PHP_URL_PATH) . '?' . parse_url($own, PHP_URL_QUERY));
        self::assertStringContainsString('ocation: ' . self::PLACE . '?sid=', $offer, 'which leads to the offer');

        self::assertSame(
            self::PLACE . '?sid=' . self::COOKIE_CLICK,
            $this->offerFrom(self::PAGE, '', $cookie . '; tracking202subid_a_' . self::CAMPAIGN . '=' . self::COOKIE_CLICK),
            'another page\'s link'
        );
        self::assertSame(
            self::PLACE . '?sid=',
            $this->offerFrom(self::PAGE, '', 'tracking202outbound=' . rawurlencode(self::$base . '/tracking202/redirect/pci.php?pci=' . $m[1])),
            'a cookie that names no page, set before an update'
        );
    }
}
