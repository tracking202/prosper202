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
        $clicks = 'SELECT click_id FROM 202_clicks WHERE user_id = ' . self::OWNER;
        foreach (['202_click_consent_refusals', '202_clicks_record', '202_clicks_site', '202_clicks_advance',
            '202_clicks_tracking', '202_clicks_variable', '202_clicks_rotator', '202_google',
            '202_click_latest_visits', '202_clicks_visitor'] as $table) {
            self::q("DELETE FROM $table WHERE click_id IN ($clicks)");
        }
        self::q('DELETE FROM 202_rotators WHERE id = ' . self::ROTATOR);
        foreach (['202_clicks_spy', '202_clicks', '202_trackers', '202_aff_campaigns', '202_last_ips',
            '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::OWNER);
        }
    }

    private static function seed(): void
    {
        self::cleanUp();
        self::user(self::OWNER);
        self::row('202_users_pref', [
            'user_id' => self::OWNER, 'user_pref_privacy' => 'disabled', 'user_keyword_searched_or_bidded' => 'bidded',
        ]);
        self::row('202_aff_campaigns', [
            'aff_campaign_id' => self::CAMPAIGN, 'aff_campaign_id_public' => self::CAMPAIGN + self::PUBLIC,
            'user_id' => self::OWNER, 'aff_network_id' => 0, 'aff_campaign_name' => 'refusals',
            'aff_campaign_url' => 'https://shop.example/', 'aff_campaign_cloaking' => 0,
            'aff_campaign_payout' => 5, 'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => time(),
        ]);
        self::row('202_rotators', [
            'id' => self::ROTATOR, 'public_id' => self::ROTATOR + self::PUBLIC, 'user_id' => self::OWNER,
            'name' => 'refusals', 'default_url' => null, 'default_campaign' => self::CAMPAIGN, 'default_lp' => null,
        ]);
        foreach ([self::LINK => 0, self::ROTATOR_LINK => self::ROTATOR] as $tracker => $rotator) {
            self::row('202_trackers', [
                'tracker_id' => $tracker, 'user_id' => self::OWNER, 'tracker_id_public' => $tracker + self::PUBLIC,
                'aff_campaign_id' => $rotator === 0 ? self::CAMPAIGN : 0, 'text_ad_id' => 0, 'ppc_account_id' => 0,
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
        $ch = curl_init(self::$base . '/tracking202/redirect/' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0 Safari/537.36',
            CURLOPT_HTTPHEADER => $headers]);
        $out = (string) curl_exec($ch);
        $seen = $path . "\n" . $out . "\nserver log:\n" . (string) @file_get_contents(self::$log);
        self::assertSame(302, (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $seen);
        // The visitor still reaches the offer, whatever they answered.
        self::assertSame(1, preg_match('~^Location:\s*https://shop\.example/~mi', $out), $seen);
        preg_match_all('~^Set-Cookie:\s*([^=\s]+)=~mi', $out, $m);

        return $m[1];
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
