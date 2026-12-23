<?php

declare(strict_types=1);

namespace Tests\Redirect;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Database\Connection;

/**
 * The click cookies after a refusal, on an account whose privacy setting
 * holds nobody back, through the real redirects served by `php -S` over the
 * integration job's 202-config.php. A refusal reaches a redirect two ways:
 * the request carries it (p202_consent, Global Privacy Control), or an
 * earlier request of the click stored it (a landing page's click-out names
 * the click and nothing else).
 *
 * @group integration
 */
final class RefusalSetsNoClickCookieServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const OWNER = 7651;
    private const CAMPAIGN = 7661;
    private const LINK = 7671;
    private const ROTATOR_LINK = 7672;
    private const ROTATOR = 7681;
    private const SIMPLE_PAGE = 7691;
    private const ADVANCED_PAGE = 7692;
    /** A redirector whose default is a URL of no campaign, and its link. */
    private const URL_ROTATOR = 7682;
    private const URL_ROTATOR_LINK = 7673;
    /** An account whose privacy setting holds every visitor back, and its campaign and link. */
    private const PRIVATE_OWNER = 7652;
    private const PRIVATE_CAMPAIGN = 7662;
    private const PRIVATE_LINK = 7674;
    private const PUBLIC = 100000;
    private const CLICK = 7651001;
    private const REFUSED_CLICK = 7651002;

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
            $pipes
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
        $owners = self::OWNER . ', ' . self::PRIVATE_OWNER;
        $clicks = "SELECT click_id FROM 202_clicks WHERE user_id IN ($owners)";
        foreach (['202_click_consent_refusals', '202_conversion_logs', '202_clicks_record', '202_clicks_site', '202_clicks_advance',
            '202_clicks_tracking', '202_clicks_variable', '202_clicks_rotator', '202_google',
            '202_click_latest_visits', '202_clicks_visitor'] as $table) {
            self::q("DELETE FROM $table WHERE click_id IN ($clicks)");
        }
        self::q('DELETE FROM 202_rotators WHERE id IN (' . self::ROTATOR . ', ' . self::URL_ROTATOR . ')');
        foreach (['202_clicks_spy', '202_clicks', '202_trackers', '202_landing_pages', '202_aff_campaigns', '202_last_ips',
            '202_users_pref', '202_postback_auth', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN ($owners)");
        }
    }

    private static function seed(): void
    {
        self::cleanUp();
        \Api\V3\Apps\Android\InstallTokenKey::ensure(self::$db);
        $accounts = [[self::OWNER, self::CAMPAIGN, 'disabled'], [self::PRIVATE_OWNER, self::PRIVATE_CAMPAIGN, 'all']];
        foreach ($accounts as [$owner, $campaign, $privacy]) {
            self::user($owner);
            self::row('202_users_pref', [
                'user_id' => $owner, 'user_pref_privacy' => $privacy, 'user_keyword_searched_or_bidded' => 'bidded',
            ]);
            self::row('202_aff_campaigns', [
                'aff_campaign_id' => $campaign, 'aff_campaign_id_public' => $campaign + self::PUBLIC,
                'user_id' => $owner, 'aff_network_id' => 0, 'aff_campaign_name' => 'refusals',
                'aff_campaign_url' => 'https://shop.example/', 'aff_campaign_cloaking' => 0,
                'aff_campaign_payout' => 5, 'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => time(),
            ]);
        }
        foreach ([self::SIMPLE_PAGE => 0, self::ADVANCED_PAGE => 1] as $page => $type) {
            self::row('202_landing_pages', [
                'landing_page_id' => $page, 'user_id' => self::OWNER, 'landing_page_id_public' => $page + self::PUBLIC,
                'aff_campaign_id' => $type === 0 ? self::CAMPAIGN : 0, 'landing_page_nickname' => "page $page",
                'landing_page_url' => "https://shop.example/$page", 'landing_page_type' => $type,
                'landing_page_time' => time(),
            ]);
        }
        self::postbackAuthOff(self::OWNER);
        self::row('202_rotators', [
            'id' => self::ROTATOR, 'public_id' => self::ROTATOR + self::PUBLIC, 'user_id' => self::OWNER,
            'name' => 'refusals', 'default_url' => null, 'default_campaign' => self::CAMPAIGN, 'default_lp' => null,
        ]);
        self::row('202_rotators', [
            'id' => self::URL_ROTATOR, 'public_id' => self::URL_ROTATOR + self::PUBLIC, 'user_id' => self::OWNER,
            'name' => 'a URL', 'default_url' => 'https://shop.example/url', 'default_campaign' => null, 'default_lp' => null,
        ]);
        foreach ([[self::LINK, self::OWNER, self::CAMPAIGN, 0], [self::ROTATOR_LINK, self::OWNER, 0, self::ROTATOR],
            [self::URL_ROTATOR_LINK, self::OWNER, 0, self::URL_ROTATOR],
            [self::PRIVATE_LINK, self::PRIVATE_OWNER, self::PRIVATE_CAMPAIGN, 0]] as [$tracker, $owner, $campaign, $rotator]) {
            self::row('202_trackers', [
                'tracker_id' => $tracker, 'user_id' => $owner, 'tracker_id_public' => $tracker + self::PUBLIC,
                'aff_campaign_id' => $campaign, 'text_ad_id' => 0, 'ppc_account_id' => 0,
                'landing_page_id' => 0, 'rotator_id' => $rotator, 'click_cloaking' => 0, 'tracker_time' => time(),
            ]);
        }
        $repo = new MysqlClickRepository(new Connection(self::$db));
        foreach ([self::CLICK, self::REFUSED_CLICK] as $click) {
            $repo->recordClick(new ClickRecord(
                clickId: $click,
                userId: self::OWNER,
                clickTime: time() - 60,
                affCampaignId: self::CAMPAIGN,
                clickCpc: '0',
                clickPayout: '5',
                clickIdPublic: (string) $click,
                clickRedirectSiteUrlId: self::insert(
                    "INSERT INTO 202_site_urls SET site_domain_id = 0, site_url_address = 'https://shop.example/$click'"
                ),
            ));
        }
        self::row('202_click_consent_refusals', ['click_id' => self::REFUSED_CLICK, 'refused_at' => time() - 30]);
    }

    protected function setUp(): void
    {
        self::requireScratch();
        if (self::$base === '') {
            self::fail('the click scripts could not be served');
        }
    }

    /**
     * The cookies the redirect at $path sets, by name.
     *
     * @param list<string> $headers
     * @return list<string>
     */
    private function cookies(string $path, array $headers = []): array
    {
        return array_keys($this->cookieValues($path, $headers));
    }

    /**
     * @param list<string> $headers
     * @return array<string, ?string> each cookie the redirect at $path sets, null for one it removes
     */
    private function cookieValues(string $path, array $headers = []): array
    {
        $pageview = str_starts_with($path, 'record.php');
        [$head, $status, $body] = $this->fetch(($pageview ? 'static/' : 'redirect/') . $path, $headers);
        $seen = $path . "\n" . $head . $body . "\nserver log:\n" . (string) @file_get_contents(self::$log);
        self::assertSame($pageview ? 200 : 302, $status, $seen);
        // The visitor still reaches the offer, whatever they answered.
        self::assertSame($pageview ? 0 : 1, preg_match('~^Location:\s*https://shop\.example/~mi', $head), $seen);

        return self::cookiesOf($head);
    }

    /**
     * @param list<string> $headers
     * @return array{string, int, string} the answer's head, status and body
     */
    private function fetch(string $path, array $headers = []): array
    {
        $ch = curl_init(self::$base . '/tracking202/' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0 Safari/537.36',
            CURLOPT_HTTPHEADER => $headers]);
        $out = (string) curl_exec($ch);
        $head = substr($out, 0, (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE));

        return [$head, (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), substr($out, strlen($head))];
    }

    /** @return array<string, ?string> each cookie an answer's head sets, null for one it removes */
    private static function cookiesOf(string $head): array
    {
        preg_match_all('~^Set-Cookie:\s*([^=\s]+)=([^;\r\n]*)([^\r\n]*)~mi', $head, $m, PREG_SET_ORDER);
        $cookies = [];
        foreach ($m as [, $name, $value, $attributes]) {
            $cookies[$name] = stripos($attributes, 'max-age=0') !== false ? null : urldecode($value);
        }

        return $cookies;
    }

    /** @param list<string> $cookies @return list<string> */
    private static function clickCookies(array $cookies): array
    {
        return array_values(preg_grep('/^tracking202(subid|itok)/', $cookies));
    }

    /** @return iterable<string, array{string}> */
    public static function links(): iterable
    {
        yield 'a tracking link' => ['dl.php?t202id=' . (self::LINK + self::PUBLIC)];
        yield 'a redirector link' => ['rtr.php?t202id=' . (self::ROTATOR_LINK + self::PUBLIC)];
        foreach (self::clickOuts(self::CLICK) as $name => $path) {
            yield $name => [$path];
        }
    }

    /** @return iterable<string, array{string, int}> each page's recorder, and the campaign its cookies name */
    public static function pageviews(): iterable
    {
        yield 'a simple page' => ['record.php?lpip=' . (self::SIMPLE_PAGE + self::PUBLIC), self::CAMPAIGN];
        yield 'an advanced page' => ['record.php?lpip=' . (self::ADVANCED_PAGE + self::PUBLIC), 0];
    }

    /** @return array<string, string> the links that name a recorded click */
    private static function clickOuts(int $click): array
    {
        $offer = self::CAMPAIGN + self::PUBLIC;

        return [
            'a cloaked link' => 'pci.php?pci=' . $click,
            'an advanced page\'s link' => 'off.php?acip=' . $offer . '&pci=' . $click,
            'a 202v link' => 'go.php?acip=' . $offer . '&202v='
                . rawurlencode(base64_encode($click . ' ' . $click . ' ' . self::CAMPAIGN)),
        ];
    }

    /** @dataProvider links */
    public function testAVisitorWhoDidNotRefuseIsSetTheClickCookies(string $path): void
    {
        $cookies = $this->cookies($path);
        foreach (['tracking202subid', 'tracking202subid_a_' . self::CAMPAIGN, 'tracking202subid-legacy'] as $name) {
            self::assertContains($name, $cookies);
        }
    }

    /** @dataProvider links */
    public function testARequestThatRefusesIsSetNone(string $path): void
    {
        self::assertSame([], self::clickCookies($this->cookies($path . '&p202_consent=0')), 'on the URL');
        self::assertSame([], self::clickCookies($this->cookies($path, ['Sec-GPC: 1'])), 'by Global Privacy Control');
        self::assertSame(
            [],
            self::clickCookies($this->cookies($path . '&p202_consent=1', ['Sec-GPC: 1'])),
            'a yes on the URL does not override Global Privacy Control'
        );
        self::assertNotSame([], self::clickCookies($this->cookies($path . '&p202_consent=1')), 'a yes');
    }

    /**
     * The click cookies an earlier visit left name another click: a pixel that
     * carries no subid would credit it with what this visitor does next.
     *
     * @dataProvider links
     * @dataProvider pageviews
     */
    public function testARefusalRemovesTheCookiesOfAnEarlierClick(
        string $path,
        int $campaign = self::CAMPAIGN
    ): void {
        $older = [];
        foreach (['tracking202subid', 'tracking202itok'] as $name) {
            $older[$name] = $older[$name . '_a_' . $campaign] = '7650999';
        }
        $older['tracking202subid-legacy'] = $older['tracking202subid_a_' . $campaign . '-legacy'] = '7650999';
        // Another campaign's: its pixel would find that click by it.
        foreach (['tracking202subid_a_99', 'tracking202subid_a_99-legacy', 'tracking202itok_a_99'] as $name) {
            $older[$name] = '7650998';
        }
        $held = 'Cookie: other=1; tracking202subid_a_x=1; ' . http_build_query($older, '', '; ');
        $removed = array_fill_keys(array_keys($older), null);
        ksort($removed);

        foreach ([[$path . '&p202_consent=0', [$held]], [$path, [$held, 'Sec-GPC: 1']]] as [$link, $headers]) {
            $set = array_intersect_key($this->cookieValues($link, $headers), $removed + ['tracking202subid_a_x' => 0, 'other' => 0]);
            ksort($set);
            self::assertSame($removed, $set, $link . ': every click cookie, and no other');
        }
        $kept = $this->cookieValues($path, [$held]);
        self::assertNotSame('7650999', $kept['tracking202subid'] ?? '', 'without a refusal the new click replaces it');
        self::assertNotNull($kept['tracking202subid'] ?? null);
        self::assertArrayNotHasKey('tracking202subid_a_99', $kept, 'without a refusal another campaign\'s stays');
    }

    /**
     * The harm of a cookie left behind: a redirector to a URL of no campaign
     * refused, and the pixel of a campaign clicked earlier.
     */
    public function testACampaignsPixelFindsNoEarlierClickAfterARefusedRedirector(): void
    {
        $held = ['tracking202subid' => (string) self::CLICK, 'tracking202subid_a_' . self::CAMPAIGN => (string) self::CLICK];
        $header = static fn (array $cookies): string => 'Cookie: ' . http_build_query($cookies, '', '; ');
        $seen = $this->cookieValues('rtr.php?t202id=' . (self::URL_ROTATOR_LINK + self::PUBLIC) . '&p202_consent=0', [$header($held)]);
        $left = array_diff_key($held, array_filter($seen, 'is_null'));
        // The pixel records after its image; the server takes one request at a time.
        $credited = function (array $cookies) use ($header): int {
            $this->fetch('static/gpx.php?amount=5&cid=' . self::CAMPAIGN, [$header($cookies + ['other' => '1'])]);
            $this->fetch('static/ipx.php');

            return (int) self::$db->query('SELECT COUNT(*) FROM 202_conversion_logs WHERE click_id = ' . self::CLICK)->fetch_row()[0];
        };

        self::assertSame(0, $credited($left), 'the earlier click is credited with nothing');
        self::assertSame(1, $credited($held), 'by the cookies a visitor who did not refuse keeps, it is');
    }

    /** @return iterable<string, array{string, string}> visitor 1's entry, and their conversion pixel */
    public static function entriesAndPixels(): iterable
    {
        $entries = [
            'a tracking link' => 'dl.php?t202id=' . (self::LINK + self::PUBLIC),
            'a redirector link' => 'rtr.php?t202id=' . (self::ROTATOR_LINK + self::PUBLIC),
            'a simple page' => 'record.php?lpip=' . (self::SIMPLE_PAGE + self::PUBLIC),
        ];
        $pixels = [
            'gpx' => 'static/gpx.php?amount=5&cid=' . self::CAMPAIGN,
            'upx' => 'static/upx.php?amount=5&cid=' . self::CAMPAIGN,
            'px' => 'static/px.php?acip=' . (self::CAMPAIGN + self::PUBLIC),
        ];
        foreach ($entries as $from => $entry) {
            foreach ($pixels as $name => $pixel) {
                yield "$from, $name" => [$entry, $pixel];
            }
        }
    }

    /**
     * On an account with the same-IP fallback on, two visitors share an
     * address. The refusal took visitor 1's click cookie, and their pixel
     * says nothing of it: a guess would give visitor 2 their sale.
     *
     * @dataProvider entriesAndPixels
     */
    public function testARefusedVisitorsPixelIsGuessedNoClickByAddress(string $entry, string $pixel): void
    {
        $visit = function (string $path): array {
            $cookies = array_filter($this->cookieValues($path), 'is_string');
            // The click just made; the seeded ids are above the counter's.
            $click = self::$db->query('SELECT MAX(click_id) FROM 202_clicks WHERE user_id = ' . self::OWNER
                . ' AND click_id < ' . self::CLICK)->fetch_row()[0];

            return [(int) $click, $cookies];
        };
        $credited = function (array $cookies) use ($pixel): array {
            $last = (int) self::$db->query('SELECT COALESCE(MAX(conv_id), 0) FROM 202_conversion_logs')->fetch_row()[0];
            $this->fetch($pixel, ['Cookie: ' . http_build_query($cookies + ['other' => '1'], '', '; ')]);
            $this->fetch('static/ipx.php');
            $rows = self::$db->query("SELECT click_id, match_method FROM 202_conversion_logs WHERE conv_id > $last");

            return array_map(static fn (array $row): array => [(int) $row[0], $row[1]], $rows->fetch_all());
        };
        $other = 'dl.php?t202id=' . (self::LINK + self::PUBLIC);
        // Every case is served from one address: the earlier ones' clicks are moved off it.
        $alone = static fn () => self::q('UPDATE 202_clicks_advance SET ip_id = 0 WHERE click_id IN'
            . ' (SELECT click_id FROM 202_clicks WHERE user_id = ' . self::OWNER . ')');
        $fallback = static fn (int $on) => self::q("UPDATE 202_users_pref SET user_pref_same_ip_fallback = $on"
            . ' WHERE user_id = ' . self::OWNER);

        $fallback(1);
        try {
            $alone();
            [, $left] = $visit($entry . '&p202_consent=0');
            self::assertSame([], self::clickCookies(array_keys($left)));
            self::assertSame([], $credited($left), 'not by address to the click that was refused');
            $visit($other);
            self::assertSame([], $credited($left), 'nor to the visitor who came after');

            $alone();
            [$first, $kept] = $visit($entry);
            [$second] = $visit($other);
            self::assertSame([[$first, 'cookie']], $credited($kept), 'who did not refuse keeps their click');
            self::assertSame([[$second, 'same_ip']], $credited([]), 'where nobody refused, the latest is guessed');
        } finally {
            $fallback(0);
        }
    }

    /**
     * The answer's head must fit a web server's buffer for it (nginx's
     * default is 4 KB), or the visitor gets a 502 in place of the offer.
     */
    public function testAVisitorWithManyClickCookiesStillReachesTheOffer(): void
    {
        $held = ['tracking202subid' => '7650999', 'tracking202itok' => 'x'];
        for ($campaign = 1; $campaign <= 60; $campaign++) {
            $held['tracking202subid_a_' . $campaign] = '7650999';
        }
        $held['tracking202subid_a_' . self::CAMPAIGN] = '7650999';
        $path = 'redirect/dl.php?t202id=' . (self::LINK + self::PUBLIC) . '&p202_consent=0';
        [$head, $status] = $this->fetch($path, ['Host: go.www.track.example', 'Cookie: ' . http_build_query($held, '', '; ')]);

        self::assertSame(302, $status, $head);
        self::assertLessThan(3400, strlen($head));
        foreach (['tracking202subid', 'tracking202itok', 'tracking202subid_a_' . self::CAMPAIGN] as $first) {
            self::assertArrayHasKey($first, self::cookiesOf($head), 'the general ones and this campaign\'s go first');
        }
        $above = '~^Set-Cookie: tracking202subid_a_' . self::CAMPAIGN . '=deleted;[^\r\n]*domain=www\.track\.example;~mi';
        self::assertMatchesRegularExpression($above, $head, 'on the hosts above too, before another campaign\'s');
        // As a browser that holds each on the bare host only: every answer leaves fewer, to none.
        for ($answers = 1; $held !== [] && $answers <= 60; $answers++) {
            [$head] = $this->fetch($path, ['Host: www.track.example', 'Cookie: ' . http_build_query($held, '', '; ')]);
            preg_match_all('~^Set-Cookie: ([^=]+)=deleted;[^\r\n]*domain=track\.example;~mi', $head . "\n", $m);
            $held = array_diff_key($held, array_flip($m[1]));
        }
        self::assertSame([], $held);
    }

    /** What a visitor of two campaigns holds: one answer removes every click id, by either Domain. */
    public function testOneAnswerRemovesTheClickIdsOfTwoCampaigns(): void
    {
        $ids = $proofs = [];
        foreach (['', '_a_' . self::CAMPAIGN, '_a_99'] as $of) {
            $ids['tracking202subid' . $of] = $ids['tracking202subid' . $of . '-legacy'] = '7650999';
            $proofs['tracking202itok' . $of] = 'x';
        }
        $path = 'redirect/dl.php?t202id=' . (self::LINK + self::PUBLIC) . '&p202_consent=0';
        [$head] = $this->fetch($path, ['Host: www.track.example', 'Cookie: ' . http_build_query($proofs + $ids, '', '; ')]);
        foreach (['track.example', 'www.track.example'] as $domain) {
            preg_match_all('~^Set-Cookie: ([^=]+)=deleted;[^\r\n]*domain=' . preg_quote($domain) . '[;\r]~mi', $head, $m);
            self::assertSame([], array_diff(array_keys($ids), $m[1]), $domain);
        }
    }

    /**
     * A browser removes a cookie only by its own Domain: one set on the bare
     * host is sent to www too, and the page's script on the tracker's own host
     * sets one with no Domain.
     */
    public function testACookieOfTheHostAboveAndOneWithNoDomainAreRemovedToo(): void
    {
        $path = 'redirect/dl.php?t202id=' . (self::LINK + self::PUBLIC) . '&p202_consent=0';
        [$head] = $this->fetch($path, ['Host: www.track.example', 'Cookie: tracking202subid=7650999; tracking202subid-legacy=7650999']);
        preg_match_all('~^Set-Cookie: ([^=]+)=deleted;(?:(?!domain=).)*?(?:domain=([^;\r]+).*?)?\r?$~mi', $head, $m, PREG_SET_ORDER);
        $domains = [];
        foreach ($m as $cookie) {
            $domains[$cookie[1]][] = $cookie[2] ?? '';
        }
        array_walk($domains, static function (array &$of): void {
            sort($of);
        });
        self::assertSame(
            ['tracking202subid' => ['', 'track.example', 'www.track.example'], 'tracking202subid-legacy' => ['track.example', 'www.track.example']],
            $domains,
            $head
        );
    }

    /**
     * A simple page's go.php link answers with its outbound cookie, the URL of
     * pci.php with an earlier view's click: a link that refuses goes to the
     * page's offer by itself.
     */
    public function testARefusedLinkDoesNotFollowASimplePagesOutboundCookie(): void
    {
        // The cookie names the page that set it (ClickCookie::outboundOf()).
        $page = 'lpip=' . (self::SIMPLE_PAGE + self::PUBLIC);
        $go = 'redirect/go.php?' . $page;
        $hop = self::$base . '/tracking202/redirect/pci.php?pci=' . self::CLICK . '&' . $page;
        $held = 'Cookie: tracking202subid=7650999; tracking202outbound=' . rawurlencode($hop);
        $follow = function (string $link, string $cookies): array {
            [$head] = $this->fetch($link, [$cookies]);
            self::assertSame(1, preg_match('~^Location:\s*\S+/tracking202/redirect/(pci\.php\S+)~mi', $head, $m), $head);

            return $this->cookieValues($m[1], [$cookies]);
        };

        foreach (['&p202_consent=0', '&p202_consent[]=1'] as $refusal) {
            [$head] = $this->fetch($go . $refusal, [$held]);
            self::assertMatchesRegularExpression('~^Location:\s*https://shop\.example/\s~mi', $head, $refusal);
            self::assertSame(['tracking202subid' => null], self::cookiesOf($head), $refusal);
        }
        foreach (['', '&p202_consent=1'] as $noRefusal) {
            self::assertSame((string) self::CLICK, $follow($go . $noRefusal, $held)['tracking202subid'] ?? null, $noRefusal);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function clickOutsOfTheRefusedClick(): iterable
    {
        foreach (self::clickOuts(self::REFUSED_CLICK) as $name => $path) {
            yield $name => [$path];
            yield $name . ' that says yes' => [$path . '&p202_consent=1'];
        }
    }

    /** @dataProvider clickOutsOfTheRefusedClick */
    public function testAClickAnEarlierRequestRefusedIsSetNone(string $path): void
    {
        self::assertSame([], self::clickCookies($this->cookies($path)));
        $held = $this->cookieValues($path, ['Cookie: tracking202subid=7650999']);
        self::assertSame([null], array_values(array_intersect_key($held, ['tracking202subid' => 0])), 'an earlier click\'s is removed');
    }

    /** @return iterable<string, array{string, int}> links that set no click cookie, and the campaign theirs name */
    public static function linksThatSetNone(): iterable
    {
        yield 'a simple page\'s link' => ['lp.php?lpip=' . (self::SIMPLE_PAGE + self::PUBLIC), self::CAMPAIGN];
        yield 'an advanced page\'s link that names no click' => ['off.php?acip=' . (self::CAMPAIGN + self::PUBLIC), self::CAMPAIGN];
        yield 'a redirector to a URL of no campaign' => ['rtr.php?t202id=' . (self::URL_ROTATOR_LINK + self::PUBLIC), 0];
        yield 'an advanced page\'s redirector link' => ['go.php?rpi=' . (self::ROTATOR + self::PUBLIC), self::CAMPAIGN];
        yield 'a link the privacy setting sets none on' => ['dl.php?t202id=' . (self::PRIVATE_LINK + self::PUBLIC), self::PRIVATE_CAMPAIGN];
    }

    /** @dataProvider linksThatSetNone */
    public function testALinkThatSetsNoneRemovesThemAfterARefusalAndOnlyThen(string $path, int $campaign): void
    {
        $names = ['tracking202subid', 'tracking202subid_a_' . $campaign];
        $held = 'Cookie: ' . $names[0] . '=' . self::CLICK . '; ' . $names[1] . '=' . self::CLICK;
        $removed = array_fill_keys($names, null);
        $seen = fn (string $link, array $headers): array => array_intersect_key($this->cookieValues($link, $headers), $removed);

        self::assertSame([], $seen($path, [$held]), 'no refusal');
        self::assertSame($removed, $seen($path . '&p202_consent=0', [$held]), 'on the URL');
        self::assertSame($removed, $seen($path, [$held, 'Sec-GPC: 1']), 'by Global Privacy Control');
    }

    /** lp.php's cloaked hop reads the cookie after it, so the hop removes it. */
    public function testTheCloakedHopOfASimplePagesLinkRemovesThem(): void
    {
        self::q('UPDATE 202_aff_campaigns SET aff_campaign_cloaking = 1 WHERE aff_campaign_id = ' . self::CAMPAIGN);
        try {
            $held = 'Cookie: tracking202subid=7650999; tracking202subid_a_' . self::CAMPAIGN . '=7650999';
            [$head] = $this->fetch('redirect/lp.php?lpip=' . (self::SIMPLE_PAGE + self::PUBLIC) . '&p202_consent=0', [$held]);
            self::assertSame(1, preg_match('~^Location:.*/tracking202/(redirect/lpc\.php\S+)~mi', $head, $m), $head);
            self::assertStringNotContainsString('Set-Cookie', $head);
            [$head, $status] = $this->fetch($m[1], [$held]);
            self::assertSame(200, $status, $head);
            self::assertSame(
                ['tracking202subid' => null, 'tracking202subid_a_' . self::CAMPAIGN => null],
                self::cookiesOf($head)
            );
        } finally {
            self::q('UPDATE 202_aff_campaigns SET aff_campaign_cloaking = 0 WHERE aff_campaign_id = ' . self::CAMPAIGN);
        }
    }

    /**
     * An advanced page's redirector link names its click by cookie alone, and a
     * visitor who refused has no click cookie: the pci cookie names it on a
     * link that says nothing, and a link that refuses needs none.
     */
    public function testARefusedVisitorsRedirectorLinkStillLeadsToTheOffer(): void
    {
        $refused = ['Sec-GPC: 1'];
        $given = array_filter($this->cookieValues('record.php?lpip=' . (self::ADVANCED_PAGE + self::PUBLIC), $refused));
        self::assertSame([], self::clickCookies(array_keys($given)));
        self::assertArrayHasKey('tracking202pci', $given);
        $path = 'go.php?rpi=' . (self::ROTATOR + self::PUBLIC);

        $left = static fn (): array => array_map('intval', self::$db->query('SELECT c.rotator_id, c.aff_campaign_id FROM 202_clicks AS c'
            . ' JOIN 202_clicks_record AS r USING (click_id) WHERE r.click_id_public = ' . (int) $given['tracking202pci'])->fetch_row());
        $cookie = 'Cookie: tracking202pci=' . $given['tracking202pci'];
        self::assertSame([], self::clickCookies($this->cookies($path, [...$refused, $cookie])));
        self::assertSame([0, 0], $left(), 'a link that refuses is no click\'s');
        self::assertSame([], self::clickCookies($this->cookies($path, [$cookie])));
        self::assertSame([self::ROTATOR, self::CAMPAIGN], $left(), 'the page\'s own click left through it');

        [$head, $status] = $this->fetch('redirect/' . $path, ['Cookie: tracking202pci=9999999']);
        self::assertSame(200, $status, 'a pci that names no click goes nowhere');
        self::assertStringNotContainsStringIgnoringCase('location:', $head);
    }

    /** @dataProvider pageviews */
    public function testAPageViewOfAClickItsOtherHitRefusedAnswersNoClickCookie(string $path): void
    {
        $path = 'static/' . $path . '&gclid=refused-' . md5($path);
        $this->fetch($path, ['Sec-GPC: 1']);
        $clicks = fn (): int => (int) self::$db->query('SELECT COUNT(*) FROM 202_clicks WHERE user_id = ' . self::OWNER)->fetch_row()[0];
        $before = $clicks();
        [$head, $status, $script] = $this->fetch($path, ['Cookie: tracking202subid=7650999']);
        self::assertSame(200, $status, $script);
        self::assertSame($before, $clicks(), 'the page view takes the refused click');
        $cookies = self::cookiesOf($head);
        self::assertSame(['tracking202subid' => null], array_intersect_key($cookies, ['tracking202subid' => 0]), $head);
        self::assertStringContainsString('createCookie("tracking202ctx","",-1)', $script);
        self::assertStringNotContainsString('createCookie("tracking202subid"', $script);
    }

    public function testARefusalThatCannotBeReadSetsNoneAndAMissingTableIsNoRefusal(): void
    {
        $path = 'pci.php?pci=' . self::CLICK;
        self::q('RENAME TABLE 202_click_consent_refusals TO p202_test_refusals_aside');
        try {
            self::assertNotSame([], self::clickCookies($this->cookies($path)), 'before the upgrade makes the table');
            self::q('CREATE TABLE 202_click_consent_refusals (another_column INT)');
            self::assertSame([], self::clickCookies($this->cookies($path)), 'the read fails');
            self::assertStringContainsString(
                'whether click ' . self::CLICK . ' was refused could not be read',
                (string) file_get_contents(self::$log)
            );
        } finally {
            self::q('DROP TABLE IF EXISTS 202_click_consent_refusals');
            self::q('RENAME TABLE p202_test_refusals_aside TO 202_click_consent_refusals');
        }
    }
}
