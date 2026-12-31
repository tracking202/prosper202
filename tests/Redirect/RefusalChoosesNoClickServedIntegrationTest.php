<?php

declare(strict_types=1);

namespace Tests\Redirect;

use PHPUnit\Framework\TestCase;

/**
 * Which click a request with a refusal behind it is taken for, through the
 * real endpoints served by `php -S` over the integration job's
 * 202-config.php: no click guessed by an address one was refused from, none
 * from a cookie of a visitor who refuses, and a stored refusal only of a
 * click the visitor named. Every visitor here has one address, and is told
 * from the others by the cookies sent.
 *
 * @group integration
 */
final class RefusalChoosesNoClickServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const OWNER = 7751;
    /** Its offer is https://shop.example/a?s=[[subid]]; OTHER_CAMPAIGN's is /b. */
    private const CAMPAIGN = 7761;
    private const OTHER_CAMPAIGN = 7762;
    private const LINK = 7771;
    private const ROTATOR_LINK = 7772;
    private const URL_ROTATOR_LINK = 7773;
    /** Sends c1=b to OTHER_CAMPAIGN and everyone else to CAMPAIGN. */
    private const ROTATOR = 7781;
    /** Its default is https://shop.example/url?s=[[subid]], of no campaign. */
    private const URL_ROTATOR = 7782;
    private const SIMPLE_PAGE = 7791;
    private const ADVANCED_PAGE = 7792;
    private const PUBLIC = 100000;
    private const CLICK_TABLES = ['202_click_consent_refusals', '202_conversion_logs', '202_clicks_record', '202_clicks_site',
        '202_clicks_advance', '202_clicks_tracking', '202_clicks_variable', '202_clicks_rotator', '202_google',
        '202_click_latest_visits', '202_clicks_visitor', '202_click_request_flags', '202_clicks_filter_reason'];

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

    protected function setUp(): void
    {
        self::requireScratch();
        if (self::$base === '') {
            self::fail('the endpoints could not be served');
        }
        self::forgetClicks();
    }

    private static function forgetClicks(): void
    {
        foreach (self::CLICK_TABLES as $table) {
            self::q("DELETE FROM $table WHERE click_id IN (SELECT click_id FROM 202_clicks WHERE user_id = " . self::OWNER . ')');
        }
        foreach (['202_clicks_spy', '202_clicks', '202_last_ips'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::OWNER);
        }
    }

    private static function cleanUp(): void
    {
        self::forgetClicks();
        $rotators = self::ROTATOR . ', ' . self::URL_ROTATOR;
        foreach (['202_rotator_rules_criteria', '202_rotator_rules_redirects'] as $table) {
            self::q("DELETE FROM $table WHERE rule_id IN (SELECT id FROM 202_rotator_rules WHERE rotator_id IN ($rotators))");
        }
        self::q("DELETE FROM 202_rotator_rules WHERE rotator_id IN ($rotators)");
        self::q("DELETE FROM 202_rotators WHERE id IN ($rotators)");
        foreach (['202_trackers', '202_landing_pages', '202_aff_campaigns', '202_users_pref', '202_postback_auth', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::OWNER);
        }
    }

    private static function seed(): void
    {
        self::cleanUp();
        self::user(self::OWNER);
        self::postbackAuthOff(self::OWNER);
        self::row('202_users_pref', [
            'user_id' => self::OWNER, 'user_pref_privacy' => 'disabled', 'user_keyword_searched_or_bidded' => 'bidded',
            'user_pref_same_ip_fallback' => 1,
        ]);
        foreach ([self::CAMPAIGN => 'a', self::OTHER_CAMPAIGN => 'b'] as $campaign => $offer) {
            self::row('202_aff_campaigns', [
                'aff_campaign_id' => $campaign, 'aff_campaign_id_public' => $campaign + self::PUBLIC,
                'user_id' => self::OWNER, 'aff_network_id' => 0, 'aff_campaign_name' => $offer,
                'aff_campaign_url' => "https://shop.example/$offer?s=[[subid]]", 'aff_campaign_cloaking' => 0,
                'aff_campaign_payout' => 5, 'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => time(),
            ]);
        }
        foreach ([self::SIMPLE_PAGE => 0, self::ADVANCED_PAGE => 1] as $page => $type) {
            self::row('202_landing_pages', [
                'landing_page_id' => $page, 'user_id' => self::OWNER, 'landing_page_id_public' => $page + self::PUBLIC,
                'aff_campaign_id' => $type === 0 ? self::CAMPAIGN : 0, 'landing_page_nickname' => "page $page",
                'landing_page_url' => "https://pages.example/$page", 'landing_page_type' => $type,
                'landing_page_time' => time(),
            ]);
        }
        self::row('202_rotators', [
            'id' => self::ROTATOR, 'public_id' => self::ROTATOR + self::PUBLIC, 'user_id' => self::OWNER,
            'name' => 'by c1', 'default_url' => null, 'default_campaign' => self::CAMPAIGN, 'default_lp' => null,
        ]);
        self::row('202_rotators', [
            'id' => self::URL_ROTATOR, 'public_id' => self::URL_ROTATOR + self::PUBLIC, 'user_id' => self::OWNER,
            'name' => 'a URL', 'default_url' => 'https://shop.example/url?s=[[subid]]', 'default_campaign' => null, 'default_lp' => null,
        ]);
        $rule = self::insert('INSERT INTO 202_rotator_rules SET rotator_id = ' . self::ROTATOR . ", rule_name = 'c1', splittest = 0, status = 1");
        self::row('202_rotator_rules_criteria', [
            'rotator_id' => self::ROTATOR, 'rule_id' => $rule, 'type' => 'c1', 'statement' => 'is', 'value' => 'b',
        ]);
        self::row('202_rotator_rules_redirects', ['rule_id' => $rule, 'redirect_campaign' => self::OTHER_CAMPAIGN, 'weight' => '0', 'name' => 'b']);
        foreach ([self::LINK => [self::CAMPAIGN, 0], self::ROTATOR_LINK => [0, self::ROTATOR],
            self::URL_ROTATOR_LINK => [0, self::URL_ROTATOR]] as $tracker => [$campaign, $rotator]) {
            self::row('202_trackers', [
                'tracker_id' => $tracker, 'user_id' => self::OWNER, 'tracker_id_public' => $tracker + self::PUBLIC,
                'aff_campaign_id' => $campaign, 'text_ad_id' => 0, 'ppc_account_id' => 0,
                'landing_page_id' => 0, 'rotator_id' => $rotator, 'click_cloaking' => 0, 'tracker_time' => time(),
            ]);
        }
    }

    /**
     * @param array<string, int|string> $cookies the visitor's
     * @param list<string> $headers
     * @return array{status: int, to: string, set: array<string, ?string>, body: string} `to` is where the
     *         answer sends them, `set` each cookie it sets, null for one it removes
     */
    private function visit(string $path, array $cookies = [], array $headers = [], ?string $post = null): array
    {
        $ch = curl_init(self::$base . '/tracking202/' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0 Safari/537.36',
            CURLOPT_HTTPHEADER => $cookies === [] ? $headers : [...$headers, 'Cookie: ' . http_build_query($cookies, '', '; ')]]);
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        }
        $out = (string) curl_exec($ch);
        $head = substr($out, 0, (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE));
        preg_match_all('~^Set-Cookie:\s*([^=\s]+)=([^;\r\n]*)([^\r\n]*)~mi', $head, $m, PREG_SET_ORDER);
        $set = [];
        foreach ($m as [, $name, $value, $attributes]) {
            $set[$name] = stripos($attributes, 'max-age=0') !== false ? null : urldecode($value);
        }

        return [
            'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'to' => preg_match('~^Location:\s*(\S+)~mi', $head, $to) === 1 ? $to[1] : '',
            'set' => $set,
            'body' => substr($out, strlen($head)),
        ];
    }

    /**
     * A visitor's click through the campaign's link.
     *
     * @return array{int, array<string, string>} the click, and the cookies they hold after it
     */
    private function click(string $query = ''): array
    {
        $answer = $this->visit('redirect/dl.php?t202id=' . (self::LINK + self::PUBLIC) . $query);
        $click = self::latest();
        self::assertSame("https://shop.example/a?s=$click", $answer['to'], (string) file_get_contents(self::$log));

        return [$click, array_filter($answer['set'], 'is_string')];
    }

    /** The click a view of the advanced page records: one with a public id, which off.php needs. */
    private function pageview(string $query = ''): int
    {
        self::assertSame(200, $this->visit('static/record.php?lpip=' . (self::ADVANCED_PAGE + self::PUBLIC) . $query)['status']);

        return self::latest();
    }

    private static function latest(): int
    {
        return (int) self::$db->query('SELECT MAX(click_id) FROM 202_clicks WHERE user_id = ' . self::OWNER)->fetch_row()[0];
    }

    /** @return list<array{int, string, int}> each conversion's click, how it was found, and whether consent was withheld */
    private static function conversions(): array
    {
        return array_map(
            static fn (array $row): array => [(int) $row[0], (string) $row[1], (int) $row[2]],
            self::$db->query('SELECT click_id, match_method, consent_withheld FROM 202_conversion_logs WHERE user_id = '
                . self::OWNER . ' ORDER BY conv_id')->fetch_all()
        );
    }

    private function fire(string $pixel): void
    {
        $this->visit('static/' . $pixel);
        // The pixel records after its image; the server takes one request at a time.
        $this->visit('static/ipx.php');
    }

    public function testALaterYesDoesNotLiftTheRefusalAtTheAddress(): void
    {
        [$click] = $this->click('&p202_consent=0');
        $pixel = 'gpx.php?amount=5&cid=' . self::CAMPAIGN;
        $this->fire($pixel . '&p202_consent=1&subid=' . $click);
        self::assertSame([$click], array_column(self::conversions(), 0), 'the yes is on the refused click');

        $this->fire($pixel);
        self::assertCount(1, self::conversions());
    }

    /** A campaign that captures no identity stores the visitor's own refusal, and none for its setting. */
    public function testACampaignWithIdentityCaptureOffStopsTheGuessOnlyByARefusal(): void
    {
        $capture = static fn (int $on) => self::q("UPDATE 202_aff_campaigns SET identity_signals = $on WHERE aff_campaign_id = "
            . self::CAMPAIGN);
        // The pixel names no campaign, so only the click's refusal can stop its guess.
        $pixel = 'gpx.php?amount=5';
        $capture(0);
        try {
            [$click] = $this->click();
            $this->fire($pixel);
            self::assertSame([[$click, 'same_ip', 0]], self::conversions(), 'the setting is no refusal');

            $this->click('&p202_consent=0');
            $this->fire($pixel);
            self::assertCount(1, self::conversions(), 'the visitor\'s is one');
        } finally {
            $capture(1);
        }
    }

    /** @return iterable<string, array{string, bool}> each link that takes a click by the address, and whether it names a campaign */
    public static function linksThatGuess(): iterable
    {
        yield 'rtr.php to a campaign' => ['rtr.php?lpr=1&t202id=' . (self::ROTATOR_LINK + self::PUBLIC), true];
        yield 'rtr.php to a URL' => ['rtr.php?lpr=1&t202id=' . (self::URL_ROTATOR_LINK + self::PUBLIC), false];
        yield 'off.php' => ['off.php?acip=' . (self::CAMPAIGN + self::PUBLIC), true];
    }

    /** What a visitor of an earlier click holds; no general cookie, which would name their click to off.php. */
    private const HELD = ['tracking202subid_a_' . self::CAMPAIGN => '7750999', 'tracking202subid_a_99' => '7750998', 'tracking202itok' => 'x'];

    /** @dataProvider linksThatGuess */
    public function testAnotherVisitorsRefusalAtTheAddressLeavesThisOnesCookies(string $link): void
    {
        $refused = $this->pageview('&p202_consent=0');
        $answer = $this->visit('redirect/' . $link, self::HELD);

        self::assertSame(302, $answer['status']);
        self::assertStringNotContainsString("s=$refused", $answer['to']);
        self::assertNotContains(null, $answer['set'], 'none removed');
        self::assertNotContains((string) $refused, $answer['set']);
        self::assertSame(
            '1',
            self::$db->query("SELECT COUNT(*) FROM 202_clicks WHERE click_id = $refused")->fetch_row()[0],
            'the refused click is not re-clicked'
        );
    }

    /**
     * The refusal stored between the guess and the cookies: by a trigger, in the click's own write.
     *
     * @dataProvider linksThatGuess
     */
    public function testAGuessedClickRefusedSinceSetsAndRemovesNoCookie(string $link): void
    {
        $click = $this->pageview();
        foreach (['INSERT', 'UPDATE'] as $write) {
            self::q("CREATE TRIGGER p202_test_refused_since_$write AFTER $write ON 202_clicks FOR EACH ROW"
                . ' INSERT IGNORE INTO 202_click_consent_refusals (click_id, refused_at) VALUES (NEW.click_id, 1)');
        }
        try {
            $answer = $this->visit('redirect/' . $link, self::HELD);
        } finally {
            self::q('DROP TRIGGER p202_test_refused_since_INSERT');
            self::q('DROP TRIGGER p202_test_refused_since_UPDATE');
        }

        self::assertStringContainsString("s=$click", $answer['to'], 'the guess was made');
        self::assertSame(
            '1',
            self::$db->query("SELECT COUNT(*) FROM 202_click_consent_refusals WHERE click_id = $click")->fetch_row()[0]
        );
        self::assertSame([], $answer['set'], 'no click cookie, no p202vid, none removed');
    }

    /** @dataProvider linksThatGuess */
    public function testWithNoRefusalTheLatestClickFromTheAddressIsTaken(string $link, bool $campaign): void
    {
        $click = $this->pageview();
        $answer = $this->visit('redirect/' . $link, self::HELD);

        self::assertStringContainsString("s=$click", $answer['to']);
        self::assertSame($click, self::latest(), 'no other click');
        self::assertSame($campaign ? (string) $click : null, $answer['set']['tracking202subid'] ?? null);
        self::assertSame(str_starts_with($link, 'rtr'), isset($answer['set']['p202vid']));
    }

    /** @return iterable<string, array{string, string}> each link that reads a click cookie or an address, and its offer */
    public static function linksThatNameNoClick(): iterable
    {
        yield 'go.php of a simple page' => ['go.php?lpip=' . (self::SIMPLE_PAGE + self::PUBLIC), 'a'];
        yield 'lp.php' => ['lp.php?lpip=' . (self::SIMPLE_PAGE + self::PUBLIC), 'a'];
        yield 'lpc.php' => ['lpc.php?lpip=' . (self::SIMPLE_PAGE + self::PUBLIC), 'a'];
        yield 'off.php' => ['off.php?acip=' . (self::OTHER_CAMPAIGN + self::PUBLIC), 'b'];
        yield 'go.php of an offer' => ['go.php?acip=' . (self::OTHER_CAMPAIGN + self::PUBLIC), 'b'];
        yield 'offrtr.php' => ['go.php?rpi=' . (self::ROTATOR + self::PUBLIC), 'a'];
        yield 'offrtr.php to a URL' => ['go.php?rpi=' . (self::URL_ROTATOR + self::PUBLIC), 'url'];
    }

    /** What a view of each page leaves with a browser that keeps the tracker's cookies. */
    private function cookiesOfTheirVisits(): array
    {
        $held = [];
        foreach ([self::ADVANCED_PAGE, self::SIMPLE_PAGE] as $page) {
            $answer = $this->visit('static/record.php?lpip=' . ($page + self::PUBLIC));
            self::assertSame(200, $answer['status'], $answer['body']);
            $held = array_filter($answer['set'], 'is_string') + $held;
        }

        return $held;
    }

    /** @return list<array<string, ?string>> everything a link may change of the clicks there */
    private static function clickRows(): array
    {
        return self::$db->query('SELECT * FROM 202_clicks AS c LEFT JOIN 202_clicks_record AS r USING (click_id)'
            . ' LEFT JOIN 202_clicks_site AS s USING (click_id) LEFT JOIN 202_clicks_rotator AS ro USING (click_id) WHERE c.user_id = '
            . self::OWNER . ' ORDER BY c.click_id')->fetch_all(MYSQLI_ASSOC);
    }

    /** Where the answer sends them: by its Location, or by a cloaked page's own refresh. */
    private static function destination(array $answer): string
    {
        return $answer['to'] !== '' || preg_match('~content="[01]; url=([^"]*)"~', $answer['body'], $m) !== 1
            ? $answer['to'] : html_entity_decode($m[1]);
    }

    /** @dataProvider linksThatNameNoClick */
    public function testARequestThatRefusesReachesItsOfferWithNoEarlierClick(string $link, string $offer): void
    {
        $held = $this->cookiesOfTheirVisits();
        self::assertArrayHasKey('tracking202pci', $held);
        self::assertArrayHasKey('tracking202subid', $held);
        $clicks = self::clickRows();
        $earlier = array_filter($held, static fn (string $name): bool => str_starts_with($name, 'tracking202subid'), ARRAY_FILTER_USE_KEY);
        foreach ([
            'on the URL' => [$link . '&p202_consent=0', $held, []],
            'by Global Privacy Control' => [$link, $held, ['Sec-GPC: 1']],
            'with the pci cookie alone' => [$link . '&p202_consent=0', array_diff_key($held, $earlier), []],
            'with no cookie' => [$link . '&p202_consent=0', [], []],
        ] as $how => [$path, $cookies, $headers]) {
            $answer = $this->visit('redirect/' . $path, $cookies, $headers);
            self::assertSame("https://shop.example/$offer?s=", self::destination($answer), $how . $answer['body']);
            $names = array_keys(array_intersect_key($cookies, $earlier));
            self::assertSame([], array_diff($names, array_keys($answer['set'], null, true)), "$how: removed");
        }
        self::assertSame($clicks, self::clickRows(), 'no earlier click is recorded as leaving');
    }

    /** The same visitor saying nothing, whose cookie names the click. */
    public function testWithNoRefusalEachLinkTakesTheCookiesClick(): void
    {
        foreach (self::linksThatNameNoClick() as $name => [$link, $offer]) {
            self::forgetClicks();
            $held = $this->cookiesOfTheirVisits();
            $answer = $this->visit('redirect/' . $link, $held);
            if (str_contains($answer['to'], '/tracking202/')) {
                $answer = $this->visit(substr($answer['to'], strlen(self::$base . '/tracking202/')), $held);
            }
            $expected = str_starts_with($link, 'off') || str_starts_with($link, 'go.php?acip')
                ? self::clickOfPublicId($held['tracking202pci']) : (int) $held['tracking202subid'];
            self::assertSame("https://shop.example/$offer?s=$expected", self::destination($answer), $name);
            self::assertNotContains(null, $answer['set'], $name);
        }
        // Without a click offrtr.php goes nowhere, as before.
        self::assertSame('', $this->visit('redirect/go.php?rpi=' . (self::ROTATOR + self::PUBLIC))['to']);
    }

    /** A link's own pci that names no click is not made up for by a cookie. */
    public function testARefusingOfferLinkWhosePciNamesNoClickTakesNoCookiesClick(): void
    {
        $held = $this->cookiesOfTheirVisits();
        $link = 'redirect/off.php?pci=12abc&p202_consent=0&acip=' . (self::OTHER_CAMPAIGN + self::PUBLIC);
        self::assertSame('https://shop.example/b?s=', $this->visit($link, $held)['to']);
    }

    private static function clickOfPublicId(string $id): int
    {
        return (int) self::$db->query('SELECT click_id FROM 202_clicks_record WHERE click_id_public = ' . (int) $id)->fetch_row()[0];
    }

    /** The c1 the page was visited with picks the offer; a refusing click-out reaches the same one, told no id. */
    public function testTheClickOfTheCookieStillPicksARotatorsOffer(): void
    {
        $link = 'redirect/go.php?rpi=' . (self::ROTATOR + self::PUBLIC);
        $held = array_filter($this->visit('static/record.php?c1=b&lpip=' . (self::ADVANCED_PAGE + self::PUBLIC))['set'], 'is_string');
        $clicks = self::clickRows();

        self::assertSame('https://shop.example/b?s=', $this->visit($link . '&p202_consent=0', $held)['to']);
        self::assertSame($clicks, self::clickRows());
        self::assertSame('https://shop.example/b?s=' . self::latest(), $this->visit($link, $held)['to']);
        self::assertNotSame($clicks, self::clickRows());
    }

    /** A rule about the request itself chooses with no click too. */
    public function testARuleAboutTheVisitorsAddressChoosesTheOfferWithNoClick(): void
    {
        $rule = self::insert('INSERT INTO 202_rotator_rules SET rotator_id = ' . self::ROTATOR . ", rule_name = 'here', splittest = 0, status = 1");
        self::row('202_rotator_rules_criteria', [
            'rotator_id' => self::ROTATOR, 'rule_id' => $rule, 'type' => 'iprange', 'statement' => 'is', 'value' => '127.0.0.0/8',
        ]);
        self::row('202_rotator_rules_redirects', ['rule_id' => $rule, 'redirect_campaign' => self::OTHER_CAMPAIGN, 'weight' => '0', 'name' => 'b']);
        $link = 'redirect/go.php?p202_consent=0&rpi=' . (self::ROTATOR + self::PUBLIC);
        try {
            foreach (['no cookie' => [], 'a click of no account' => ['tracking202subid' => 7759999]] as $held => $cookies) {
                self::assertSame('https://shop.example/b?s=', $this->visit($link, $cookies)['to'], $held);
            }
        } finally {
            foreach (['202_rotator_rules_criteria' => 'rule_id', '202_rotator_rules_redirects' => 'rule_id', '202_rotator_rules' => 'id'] as $table => $key) {
                self::q("DELETE FROM $table WHERE $key = $rule");
            }
        }
    }

    /** A re-click link: the visitor who refuses is a new click, not the last one of the address. */
    public function testAReClickLinkThatRefusesRecordsANewClick(): void
    {
        foreach (['campaign' => self::ROTATOR_LINK, 'URL' => self::URL_ROTATOR_LINK] as $to => $tracker) {
            self::forgetClicks();
            [$earlier] = $this->click();
            $before = self::clickRows();
            $answer = $this->visit('redirect/rtr.php?lpr=1&p202_consent=0&t202id=' . ($tracker + self::PUBLIC));
            $new = self::latest();
            self::assertGreaterThan($earlier, $new, $to);
            self::assertStringContainsString("?s=$new&", $answer['to']);
            self::assertSame($before[0], self::clickRows()[0], $to);
            self::assertSame(
                [[(string) $new]],
                self::$db->query("SELECT click_id FROM 202_click_consent_refusals WHERE click_id IN ($earlier, $new)")->fetch_all()
            );
        }
    }

    /** The harm: a refused view's click-out handed the offer the click before it, and that one was credited. */
    public function testAnOffersPostbackAfterARefusedViewCreditsNoEarlierClick(): void
    {
        $page = 'lpip=' . (self::SIMPLE_PAGE + self::PUBLIC);
        $held = array_filter($this->visit('static/record.php?' . $page)['set'], 'is_string');
        // Without the visitor cookie the refusal reaches its own click and no earlier one.
        unset($held['p202vid']);
        // Its answer's cookies are a third party's, and not kept.
        $this->visit('static/record.php?' . $page . '&p202_consent=0', $held);
        $told = self::destination($this->visit('redirect/go.php?' . $page . '&p202_consent=0', $held));
        self::assertSame('https://shop.example/a?s=', $told);
        $this->fire('gpb.php?amount=5&subid=' . substr($told, strpos($told, '=') + 1));
        self::assertSame([], self::conversions());
    }

    /** With it the refusal withdraws the earlier click too: the visitor may leave on that one, its sale withheld. */
    public function testAnEarlierClickWithdrawnByTheRefusalTakesTheSaleWithheld(): void
    {
        $page = 'lpip=' . (self::SIMPLE_PAGE + self::PUBLIC);
        $held = array_filter($this->visit('static/record.php?' . $page)['set'], 'is_string');
        self::assertArrayHasKey('p202vid', $held);
        $earlier = self::latest();
        $this->visit('static/record.php?' . $page . '&p202_consent=0', $held);
        self::assertGreaterThan($earlier, self::latest());

        $told = $this->follow('redirect/go.php?' . $page . '&p202_consent=0', $held, []);
        self::assertSame("https://shop.example/a?s=$earlier", $told);
        $this->fire('gpb.php?amount=5&subid=' . $earlier);
        self::assertSame([[$earlier, true]], self::sales());
    }

    /** @return iterable<string, array{string, int, string, bool}> link, the page it is on, its offer, whether cloaked */
    public static function linksOfARefusedView(): iterable
    {
        foreach (self::linksThatNameNoClick() as $name => [$link, $offer]) {
            $page = str_contains($link, 'lpip=') ? self::SIMPLE_PAGE : self::ADVANCED_PAGE;
            yield $name => [$link, $page, $offer, false];
            if ($page === self::SIMPLE_PAGE) {
                yield $name . ', cloaked' => [$link, $page, $offer, true];
            }
        }
    }

    /** Follows the tracker's own redirects as the browser would, its cookies kept. */
    private function follow(string $link, array &$held, array $headers): string
    {
        for ($hop = 0, $to = $link; $hop < 5; $hop++) {
            $answer = $this->visit($to, $held, $headers);
            self::assertArrayNotHasKey('p202vid', array_filter($answer['set'], 'is_string'), $to);
            $held = array_filter($answer['set'] + $held, static fn ($value): bool => $value !== null);
            $next = self::destination($answer);
            if (!str_starts_with($next, self::$base . '/tracking202/')) {
                return $next;
            }
            $to = substr($next, strlen(self::$base . '/tracking202/'));
        }
        self::fail("$link never left the tracker");
    }

    /** Whether the click left: for an offer, or by a rotator, whose URL of no campaign is no click-out. */
    private static function left(int $click): bool
    {
        return self::$db->query("SELECT 1 FROM 202_clicks_record WHERE click_id = $click AND click_out = 1"
            . " UNION SELECT 1 FROM 202_clicks_rotator WHERE click_id = $click")->num_rows === 1;
    }

    /** @return list<array{int, bool}> each conversion's click, and whether every ad platform is told nothing of it */
    private static function sales(): array
    {
        return array_map(
            static fn (array $row): array => [(int) $row[0], (string) $row[1] === '1'],
            self::$db->query('SELECT cl.click_id, ' . \Prosper202\Conversion\Ledger\ConsentWithheld::refusedSql()
                . ' FROM 202_conversion_logs AS cl WHERE cl.user_id = ' . self::OWNER . ' ORDER BY cl.conv_id')->fetch_all()
        );
    }

    /**
     * A Global Privacy Control browser that keeps the tracker's cookies: the
     * view's own click, whose refusal is stored, leaves for the offer and is
     * credited with the sale, withheld. An earlier click that did not refuse
     * is not, though the click cookies still name it.
     *
     * @dataProvider linksOfARefusedView
     */
    public function testARefusedViewsSaleIsItsOwnClicksAndWithheld(string $link, int $page, string $offer, bool $cloaked): void
    {
        self::q('UPDATE 202_aff_campaigns SET aff_campaign_cloaking = ' . (int) $cloaked . ' WHERE aff_campaign_id = ' . self::CAMPAIGN);
        $view = 'static/record.php?lpip=' . ($page + self::PUBLIC);
        $gpc = ['Sec-GPC: 1'];
        try {
            foreach (['its first view' => false, 'after a view that did not refuse' => true] as $how => $before) {
                self::forgetClicks();
                $held = [];
                $earlier = 0;
                if ($before) {
                    $held = array_filter($this->visit($view)['set'], 'is_string');
                    $earlier = self::latest();
                    $held += ['tracking202subid' => $earlier, 'tracking202subid_a_' . self::CAMPAIGN => $earlier];
                }
                // The earlier click's cookies stay: a refusal's answer may be lost.
                $held = array_filter($this->visit($view, $held, $gpc)['set'], 'is_string') + $held;
                $refused = self::latest();
                self::assertGreaterThan($earlier, $refused, $how);

                $told = $this->follow('redirect/' . $link, $held, $gpc);
                self::assertSame("https://shop.example/$offer?s=$refused", $told, $how . file_get_contents(self::$log));
                // lpc.php alone is a hop: lp.php records the leaving.
                self::assertSame(!str_starts_with($link, 'lpc'), self::left($refused), "$how: it left");
                self::assertSame([], preg_grep('~^tracking202subid~', array_keys($held)), "$how: no click cookie is kept");
                if ($before) {
                    self::assertFalse(self::left($earlier), $how);
                }
                $this->fire('gpb.php?amount=5&subid=' . $refused);
                self::assertSame([[$refused, true]], self::sales(), $how);
            }
        } finally {
            self::q('UPDATE 202_aff_campaigns SET aff_campaign_cloaking = 0 WHERE aff_campaign_id = ' . self::CAMPAIGN);
        }
    }

    /**
     * A refusal that cannot be read is not one stored: the click is not used.
     *
     * @dataProvider linksOfARefusedView
     */
    public function testARefusalThatCannotBeReadLeavesTheClickUnused(string $link, int $page, string $offer): void
    {
        $held = array_filter(
            $this->visit('static/record.php?p202_consent=0&lpip=' . ($page + self::PUBLIC))['set'],
            'is_string'
        );
        $clicks = self::clickRows();
        self::q('ALTER TABLE 202_click_consent_refusals RENAME COLUMN click_id TO click_id_away');
        try {
            $told = $this->follow('redirect/' . $link . '&p202_consent=0', $held, []);
        } finally {
            self::q('ALTER TABLE 202_click_consent_refusals RENAME COLUMN click_id_away TO click_id');
        }
        self::assertSame("https://shop.example/$offer?s=", $told);
        self::assertSame($clicks, self::clickRows());
        self::assertStringContainsString('cookie names was refused could not be read', (string) file_get_contents(self::$log));
    }

    /** A page's link takes a refused click of the page's campaign only, whichever cookie names it. */
    public function testARefusedClickOfAnotherCampaignIsNotTakenByAPagesLink(): void
    {
        $click = $this->pageview('&p202_consent=0');
        $public = self::$db->query("SELECT click_id_public FROM 202_clicks_record WHERE click_id = $click")->fetch_row()[0];
        $cookies = ['tracking202subid' => $click, 'tracking202subid_a_' . self::CAMPAIGN => $click, 'tracking202pci' => $public];
        foreach ([self::OTHER_CAMPAIGN => '', self::CAMPAIGN => $click] as $campaign => $told) {
            self::q("UPDATE 202_clicks SET aff_campaign_id = $campaign WHERE click_id = $click");
            foreach ($cookies as $name => $value) {
                foreach (['go', 'lp', 'lpc'] as $script) {
                    $held = [$name => $value];
                    self::assertSame(
                        "https://shop.example/a?s=$told",
                        $this->follow("redirect/$script.php?p202_consent=0&lpip=" . (self::SIMPLE_PAGE + self::PUBLIC), $held, []),
                        "$script.php by $name"
                    );
                }
            }
        }
    }

    /** The page's campaign may change between the view and the link: its own click still leaves. */
    public function testThePagesOwnRefusedClickLeavesWhateverItsCampaignIsNow(): void
    {
        $page = 'lpip=' . (self::SIMPLE_PAGE + self::PUBLIC);
        $held = array_filter($this->visit("static/record.php?p202_consent=0&$page")['set'], 'is_string');
        $click = self::latest();
        self::q('UPDATE 202_clicks SET aff_campaign_id = ' . self::OTHER_CAMPAIGN . " WHERE click_id = $click");
        foreach (['go', 'lp'] as $script) {
            $cookies = $held;
            self::assertStringEndsWith("?s=$click", $this->follow("redirect/$script.php?$page&p202_consent=0", $cookies, []), $script);
        }
    }

    /** Another account's click, refused, is no click of this one's links. */
    public function testARefusedClickOfAnotherAccountIsNotTaken(): void
    {
        $held = $this->cookiesOfTheirVisits();
        self::q('INSERT IGNORE INTO 202_click_consent_refusals (click_id, refused_at) SELECT click_id, 1 FROM 202_clicks WHERE user_id = ' . self::OWNER);
        self::q('UPDATE 202_clicks SET user_id = 7752 WHERE user_id = ' . self::OWNER);
        try {
            foreach (self::linksThatNameNoClick() as $name => [$link, $offer]) {
                $cookies = $held;
                self::assertSame("https://shop.example/$offer?s=", $this->follow('redirect/' . $link . '&p202_consent=0', $cookies, []), $name);
            }
        } finally {
            self::q('UPDATE 202_clicks SET user_id = ' . self::OWNER . ' WHERE user_id = 7752');
        }
    }

    /**
     * Seen without a refusal, then p202.consent(false) on the page, then its
     * link: the choice stores the click's refusal, and the sale is withheld.
     * A link that outruns the choice names no click.
     */
    public function testAViewRefusedAfterwardsIsCreditedOnceItsRefusalIsStored(): void
    {
        \Api\V3\Apps\Android\InstallTokenKey::ensure(self::$db);
        $page = 'lpip=' . (self::SIMPLE_PAGE + self::PUBLIC);
        $view = $this->visit('static/record.php?' . $page);
        $click = self::latest();
        self::assertSame(1, preg_match('~p202ConsentProof\("([^"]+)"\)~', $view['body'], $proof), $view['body']);
        $held = $first = array_filter($view['set'], 'is_string');

        self::assertSame('https://shop.example/a?s=', $this->follow("redirect/go.php?$page&p202_consent=0", $first, []));
        self::assertFalse(self::left($click));

        self::assertSame(204, $this->visit('static/consent.php', [], [], http_build_query(
            ['proof' => $proof[1], 'choice' => 'refused', 'source' => 'page']
        ))['status']);
        self::assertSame("https://shop.example/a?s=$click", $this->follow("redirect/go.php?$page&p202_consent=0", $held, []));
        self::assertTrue(self::left($click));
        $this->fire('gpb.php?amount=5&subid=' . $click);
        self::assertSame([[$click, true]], self::sales());
        self::q('DELETE FROM 202_consent_records WHERE user_id = ' . self::OWNER);
    }

    /** p202.track()'s request, whose click is found by the page's own visitor id. */
    public function testAnEventOfARequestThatRefusesIsNotStored(): void
    {
        $visitor = str_repeat('7a', 16);
        $page = (string) (self::ADVANCED_PAGE + self::PUBLIC);
        $this->pageview('&p202lpid=' . $visitor);
        $send = function (string $id, string $query = '', array $headers = []) use ($visitor, $page): int {
            return $this->visit('static/event.php' . $query, [], $headers, http_build_query(
                ['lpip' => $page, 'p202lpid' => $visitor, 'event_id' => $id, 'name' => 'signup']
            ))['status'];
        };
        $events = static fn (): array => array_column(self::$db->query('SELECT event_id FROM 202_goal_events WHERE user_id = '
            . self::OWNER . ' ORDER BY event_id')->fetch_all(), 0);
        try {
            self::assertSame([204, 204], [$send('gpc', '', ['Sec-GPC: 1']), $send('url', '?p202_consent=0')]);
            self::assertSame([], $events());
            self::assertSame([202, 202], [$send('silent'), $send('yes', '?p202_consent=1')]);
            self::assertSame(['silent', 'yes'], $events());
        } finally {
            self::q('DELETE FROM 202_goal_events WHERE user_id = ' . self::OWNER);
        }
    }

    /** @return iterable<string, array{string, string}> each link that names its click by cookie alone, and its offer */
    public static function linksThatReadTheClickCookie(): iterable
    {
        foreach (self::linksThatNameNoClick() as $name => $link) {
            if ($name !== 'go.php of a simple page') { // lp.php, once its outbound cookie is gone
                yield $name => $link;
            }
        }
    }

    /**
     * A click its own cookie names was refused earlier, and the link says
     * nothing: the visitor's cookies go, and the offer is told as before.
     *
     * @dataProvider linksThatReadTheClickCookie
     */
    public function testAStoredRefusalOfTheCookiesClickRemovesTheCookies(string $link, string $offer): void
    {
        $click = $this->pageview();
        self::q('UPDATE 202_clicks SET aff_campaign_id = ' . self::CAMPAIGN . " WHERE click_id = $click");
        $held = ['tracking202subid' => $click, 'tracking202subid_a_' . self::CAMPAIGN => $click, 'tracking202itok' => 'x'];
        self::assertNotContains(null, $this->visit('redirect/' . $link, $held)['set'], 'before it');

        self::q("INSERT INTO 202_click_consent_refusals SET click_id = $click, refused_at = 1");
        $answer = $this->visit('redirect/' . $link, $held);
        self::assertSame("https://shop.example/$offer?s=$click", self::destination($answer));
        ksort($held);
        ksort($answer['set']);
        self::assertSame(array_fill_keys(array_keys($held), null), $answer['set']);
    }
}
