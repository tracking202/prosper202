<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Tests\Support\ScratchDir;

/**
 * What a click's visitor waits for, through the real scripts on a real
 * database, served by `php -S` with a stand-in for PHP-FPM's
 * fastcgi_finish_request(): it sends the answer as it stands and notes what
 * the script's own connection reads at that moment.
 *
 * A direct link's redirect waits for its tracker and its click id, and for
 * none of the lookups only the click's rows need. Every other redirect and
 * recorder waits for the click's rows and not for the click's report row.
 *
 * @group integration
 */
final class VisitorIsAnsweredFirstServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const OWNER = 4471;
    private const OFFER = 4471;
    private const CLOAKED = 4472;
    private const REDIRECTED = 4473;
    private const SIMPLE_PAGE = 4471;
    private const ADVANCED_PAGE = 4472;
    private const ROTATOR = 4471;
    private const SOURCE = 4471;
    private const DIRECT = 4471;
    private const DIRECT_CLOAKED = 4472;
    private const REDIRECTOR = 4473;
    private const SIMPLE = 4474;
    private const ADVANCED = 4475;

    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko)'
        . ' Chrome/128.0.0.0 Safari/537.36';
    private const GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

    private const STAND_IN = <<<'PHP'
        <?php
        function fastcgi_finish_request(): bool
        {
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            flush();
            $notes = (string) getenv('P202_RELEASE_NOTES');
            $ask = json_decode((string) file_get_contents($notes . '.ask'), true, 8, JSON_THROW_ON_ERROR);
            $answers = [];
            foreach ($ask as $name => $sql) {
                $answers[$name] = $GLOBALS['db']->query($sql)->fetch_row()[0] ?? null;
            }
            file_put_contents($notes, json_encode($answers, JSON_THROW_ON_ERROR));

            return true;
        }
        PHP;

    /** @var resource|null */
    private static $server = null;
    private static int $port = 0;
    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php')) {
            self::$db = null; // no config for the served tree: skipped, as without a database

            return;
        }
        self::seed();

        self::$dir = sys_get_temp_dir() . '/p202answered' . bin2hex(random_bytes(6));
        mkdir(self::$dir, 0700);
        file_put_contents(self::$dir . '/stand-in.php', self::STAND_IN);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        self::$port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$dir . '/log',
                '-d', 'auto_prepend_file=' . self::$dir . '/stand-in.php',
                '-S', '127.0.0.1:' . self::$port, '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['P202_RELEASE_NOTES' => self::$dir . '/notes', 'P202_TRUSTED_PROXIES' => '127.0.0.1'] + getenv()
        );
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', self::$port);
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
        ScratchDir::remove(self::$dir);
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::forgetClicks();
    }

    public function testADirectLinksRedirectWaitsForNoneOfTheClicksLookups(): void
    {
        $tag = 'released first ' . bin2hex(random_bytes(4));
        $values = ['t202kw' => "$tag kw", 'c1' => "$tag c1", 'c4' => "$tag c4", 'utm_term' => "$tag term",
            'placement' => "$tag placement"];
        $lookups = [
            'clicks' => 'SELECT COUNT(*) FROM 202_clicks WHERE user_id = ' . self::OWNER,
            'keyword' => 'SELECT COUNT(*) FROM 202_keywords WHERE keyword = ' . self::str($values['t202kw']),
            'c1' => 'SELECT COUNT(*) FROM 202_tracking_c1 WHERE c1 = ' . self::str($values['c1']),
            'c4' => 'SELECT COUNT(*) FROM 202_tracking_c4 WHERE c4 = ' . self::str($values['c4']),
            'utm_term' => 'SELECT COUNT(*) FROM 202_utm_term WHERE utm_term = ' . self::str($values['utm_term']),
            'placement' => 'SELECT COUNT(*) FROM 202_custom_variables WHERE variable = '
                . self::str($values['placement']),
            'visits today' => 'SELECT COUNT(*) FROM 202_last_ips WHERE user_id = ' . self::OWNER,
        ];
        $answer = $this->visit($this->direct(self::DIRECT) . '&' . http_build_query($values), $lookups);

        self::assertSame(array_fill_keys(array_keys($lookups), '0'), $answer['at release'], $answer['log']);
        $click = self::newestClick();
        self::assertSame(302, $answer['status'], $answer['log']);
        // The URL's tokens come from the values in hand, before any is stored.
        self::assertStringStartsWith(
            'https://offer.example/?s=' . $click['click_id'] . '&kw=' . rawurlencode($values['t202kw'])
                . '&c1=' . rawurlencode($values['c1']) . '&term=' . rawurlencode($values['utm_term']),
            $answer['location']
        );
        self::assertSame(
            ['keyword' => $values['t202kw'], 'c1' => $values['c1'], 'c4' => $values['c4'],
                'utm_term' => $values['utm_term'], 'variable' => $values['placement'], 'ip_address' => '198.51.100.71',
                'click_bot' => '0', 'click_filtered' => '0', 'reported' => $click['click_id']],
            array_diff_key($click, ['click_id' => true])
        );
    }

    public function testADirectLinksBotIsStillFlaggedAndFiltered(): void
    {
        $this->visit($this->direct(self::DIRECT) . '&c1=bot', [], agent: self::GOOGLEBOT);
        $click = self::newestClick();
        self::assertSame(['1', '1'], [$click['click_bot'], $click['click_filtered']]);

        // The second visit of an address within the day is a repeat, whichever side of the answer it is judged on.
        $this->visit($this->direct(self::DIRECT) . '&c1=first', []);
        self::assertSame('0', self::newestClick()['click_filtered']);
        $this->visit($this->direct(self::DIRECT) . '&c1=second', []);
        self::assertSame('1', self::newestClick()['click_filtered']);
    }

    /** cl.php reads the click a cloaked link redirects to, so its rows stand before the answer. */
    public function testACloakedLinksRowsAreStoredBeforeItsAnswer(): void
    {
        $answer = $this->visit($this->direct(self::DIRECT_CLOAKED) . '&c1=cloaked', [
            'clicks' => 'SELECT COUNT(*) FROM 202_clicks WHERE user_id = ' . self::OWNER,
        ]);

        self::assertStringContainsString('/tracking202/redirect/cl.php?pci=', $answer['location']);
        self::assertSame(['clicks' => '1'], $answer['at release'], $answer['log']);
    }

    /** The visitor goes on when a lookup only the rows need cannot be made: the click is lost and logged. */
    public function testAFailedLookupLosesTheClickAndNotTheVisitor(): void
    {
        self::q('RENAME TABLE 202_utm_term TO 202_utm_term_away');
        try {
            $answer = $this->visit($this->direct(self::DIRECT) . '&utm_term=gone', []);
        } finally {
            self::q('RENAME TABLE 202_utm_term_away TO 202_utm_term');
        }

        self::assertSame(302, $answer['status'], $answer['log']);
        self::assertStringStartsWith('https://offer.example/?s=', $answer['location']);
        self::assertStringEndsWith('&term=gone', $answer['location']);
        self::assertNull(self::newestClick());
        self::assertStringContainsString('202_utm_term', $answer['log']);
    }

    /** @return iterable<string, array{string, bool}> the request, and whether it needs a click of the simple page */
    public static function rollups(): iterable
    {
        $redirect = '/tracking202/redirect/';
        $public = static fn (int $id): int => $id + 100000;
        yield 'a redirector link' => [$redirect . 'rtr.php?t202id=' . $public(self::REDIRECTOR), false];
        yield 'a simple page' => ['/tracking202/static/record.php?lpip=' . $public(self::SIMPLE_PAGE)
            . '&t202id=' . $public(self::SIMPLE), false];
        yield 'an advanced page' => ['/tracking202/static/record.php?lpip=' . $public(self::ADVANCED_PAGE)
            . '&t202id=' . $public(self::ADVANCED), false];
        yield 'the tracking template' => [$redirect . 'pt.php?gclid=answered-first&t202id='
            . $public(self::SIMPLE), false];
        yield 'lp.php' => [$redirect . 'lp.php?lpip=' . $public(self::SIMPLE_PAGE), true];
        yield 'lpc.php' => [$redirect . 'lpc.php?lpip=' . $public(self::SIMPLE_PAGE), true];
        yield 'off.php' => [$redirect . 'off.php?acip=' . $public(self::OFFER) . '&pci={public}', true];
        yield 'offrtr.php' => [$redirect . 'offrtr.php?rpi=' . $public(self::ROTATOR), true];
        yield 'pci.php' => [$redirect . 'pci.php?pci={public}', true];
    }

    /**
     * @dataProvider rollups
     */
    public function testTheReportRowIsWrittenAfterTheAnswer(string $path, bool $onAClick): void
    {
        [$path, $cookies] = $this->onAClick($path, $onAClick);
        $answer = $this->visit($path, [
            'click' => 'SELECT COUNT(*) FROM 202_clicks AS c JOIN 202_clicks_record AS r USING (click_id)'
                . ' WHERE c.user_id = ' . self::OWNER,
            'report row' => 'SELECT COUNT(*) FROM 202_dataengine WHERE user_id = ' . self::OWNER,
        ], $cookies);

        self::assertSame(['click' => '1', 'report row' => '0'], $answer['at release'], $answer['log']);
        self::assertSame(
            self::$db->query('SELECT c.click_id, c.aff_campaign_id, r.click_out, c.rotator_id FROM 202_clicks AS c'
                . ' JOIN 202_clicks_record AS r USING (click_id) WHERE c.user_id = ' . self::OWNER)
                ->fetch_all(MYSQLI_ASSOC),
            self::$db->query('SELECT click_id, IFNULL(aff_campaign_id, 0) AS aff_campaign_id, click_out,'
                . ' IFNULL(rotator_id, 0) AS rotator_id FROM 202_dataengine WHERE user_id = ' . self::OWNER)
                ->fetch_all(MYSQLI_ASSOC)
        );
    }

    /** A re-click's rollup removes the row its first visit left; a new click's has none to remove. */
    public function testAReClickKeepsOneReportRowAtItsLatestVisit(): void
    {
        $link = '/tracking202/redirect/rtr.php?t202id=' . (self::REDIRECTOR + 100000);
        $this->visit($link, []);
        foreach (['202_clicks', '202_dataengine'] as $table) {
            self::q("UPDATE $table SET click_time = click_time - 3600 WHERE user_id = " . self::OWNER);
        }
        $answer = $this->visit($link . '&lpr=1', []);

        $visits = self::$db->query('SELECT click_id, click_time FROM 202_clicks WHERE user_id = ' . self::OWNER
            . ' ORDER BY click_time DESC')->fetch_all(MYSQLI_ASSOC);
        self::assertCount(2, $visits, $answer['log']);
        self::assertSame($visits[0]['click_id'], $visits[1]['click_id'], 'the second visit took the first click');
        self::assertSame(
            [$visits[0]],
            self::$db->query('SELECT click_id, click_time FROM 202_dataengine WHERE user_id = ' . self::OWNER)
                ->fetch_all(MYSQLI_ASSOC)
        );
    }

    /** Filled from the rows its visit has just written; a re-click's, from whichever visit is the click's latest. */
    public function testARedirectorsTokensAreItsClicksLatestVisits(): void
    {
        $link = '/tracking202/redirect/rtr.php?t202id=' . (self::REDIRECTOR + 100000);
        $answer = $this->visit($link . '&t202kw=first&c1=one', []);
        $url = 'https://offer.example/?s=' . (self::newestClick()['click_id'] ?? 'no click') . '&kw=first&c1=';
        self::assertStringStartsWith($url . 'one&p=1.5', $answer['location'], $answer['log']);

        // The clock of the web server that took the first visit runs ahead of this one's.
        self::q('UPDATE 202_clicks SET click_time = click_time + 60, click_payout = 7.5'
            . ' WHERE user_id = ' . self::OWNER);
        $answer = $this->visit($link . '&lpr=1&c1=two', []);
        self::assertStringStartsWith($url . 'two&p=7.5', $answer['location'], $answer['log']);
    }

    private function direct(int $tracker): string
    {
        return '/tracking202/redirect/dl.php?t202id=' . ($tracker + 100000);
    }

    /** @return array{string, string} the path and the cookies, on a click the simple page recorded when it needs one */
    private function onAClick(string $path, bool $needsOne): array
    {
        if (!$needsOne) {
            return [$path, ''];
        }
        $this->visit('/tracking202/static/record.php?lpip=' . (self::SIMPLE_PAGE + 100000) . '&t202id='
            . (self::SIMPLE + 100000), []);
        $click = self::$db->query('SELECT c.click_id, r.click_id_public FROM 202_clicks AS c'
            . ' JOIN 202_clicks_record AS r USING (click_id) WHERE c.user_id = ' . self::OWNER)->fetch_assoc();
        self::assertIsArray($click, 'the page recorded its click');
        self::q('DELETE FROM 202_dataengine WHERE user_id = ' . self::OWNER);

        return [
            str_replace('{public}', (string) $click['click_id_public'], $path),
            'tracking202subid=' . $click['click_id'] . '; tracking202subid_a_' . self::OFFER . '=' . $click['click_id'],
        ];
    }

    /**
     * One request, read to the end of the connection: the script's last work is after the answer.
     *
     * @param array<string, string> $ask what the script's connection is asked as it lets the visitor go
     * @return array{status: int, location: string, 'at release': ?array<string, ?string>, log: string}
     */
    private function visit(
        string $path,
        array $ask,
        string $cookies = '',
        string $agent = self::CHROME
    ): array {
        $throw = JSON_THROW_ON_ERROR;
        file_put_contents(self::$dir . '/notes.ask', json_encode($ask, $throw));
        file_put_contents(self::$dir . '/notes', 'null');
        file_put_contents(self::$dir . '/log', '');
        $socket = fsockopen('127.0.0.1', self::$port, $errno, $error, 5);
        self::assertNotFalse($socket, "the click scripts could not be served: $error");
        stream_set_timeout($socket, 30);
        fwrite($socket, "GET $path HTTP/1.0\r\nHost: track.example\r\nUser-Agent: $agent\r\n"
            . "X-Forwarded-For: 198.51.100.71\r\nReferer: https://page.example/\r\n"
            . ($cookies === '' ? '' : "Cookie: $cookies\r\n") . "\r\n");
        $head = '';
        while (($line = fgets($socket)) !== false && rtrim($line) !== '') {
            $head .= $line;
        }
        stream_get_contents($socket);
        fclose($socket);

        return [
            'status' => preg_match('~^HTTP/\S+ (\d+)~', $head, $m) === 1 ? (int) $m[1] : 0,
            'location' => preg_match('~^location: (.*?)\r?$~mi', $head, $m) === 1 ? $m[1] : '',
            'at release' => json_decode((string) file_get_contents(self::$dir . '/notes'), true, 8, $throw),
            'log' => "server log:\n" . file_get_contents(self::$dir . '/log'),
        ];
    }

    /** @return ?array<string, ?string> */
    private static function newestClick(): ?array
    {
        return self::$db->query('SELECT c.click_id, k.keyword, c1.c1, c4.c4, ut.utm_term, v.variable, ip.ip_address,'
            . ' c.click_bot, c.click_filtered, d.click_id AS reported'
            . ' FROM 202_clicks AS c JOIN 202_clicks_advance AS a ON a.click_id = c.click_id'
            . ' JOIN 202_clicks_tracking AS t ON t.click_id = c.click_id'
            . ' LEFT JOIN 202_google AS g ON g.click_id = c.click_id'
            . ' LEFT JOIN 202_clicks_variable AS cv ON cv.click_id = c.click_id'
            . ' LEFT JOIN 202_variable_sets AS vs ON vs.variable_set_id = cv.variable_set_id'
            . ' LEFT JOIN 202_custom_variables AS v ON v.custom_variable_id = vs.variables'
            . ' LEFT JOIN 202_keywords AS k ON k.keyword_id = a.keyword_id'
            . ' LEFT JOIN 202_ips AS ip ON ip.ip_id = a.ip_id'
            . ' LEFT JOIN 202_tracking_c1 AS c1 ON c1.c1_id = t.c1_id'
            . ' LEFT JOIN 202_tracking_c4 AS c4 ON c4.c4_id = t.c4_id'
            . ' LEFT JOIN 202_utm_term AS ut ON ut.utm_term_id = g.utm_term_id'
            . ' LEFT JOIN 202_dataengine AS d ON d.click_id = c.click_id'
            . ' WHERE c.user_id = ' . self::OWNER . ' ORDER BY c.click_id DESC LIMIT 1')->fetch_assoc();
    }

    private static function forgetClicks(): void
    {
        foreach (['202_clicks', '202_clicks_spy', '202_dataengine', '202_last_ips'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::OWNER);
        }
    }

    private static function cleanUp(): void
    {
        self::forgetClicks();
        $seeded = ['202_trackers' => 'tracker_id', '202_rotators' => 'id', '202_landing_pages' => 'landing_page_id',
            '202_aff_campaigns' => 'aff_campaign_id', '202_ppc_accounts' => 'ppc_account_id',
            '202_ppc_networks' => 'ppc_network_id', '202_ppc_network_variables' => 'ppc_network_id'];
        foreach ($seeded as $table => $id) {
            self::q("DELETE FROM $table WHERE $id BETWEEN 4471 AND 4479");
        }
        self::q('DELETE FROM 202_users_pref WHERE user_id = ' . self::OWNER);
        self::q('DELETE FROM 202_users WHERE user_id = ' . self::OWNER);
    }

    private static function seed(): void
    {
        self::cleanUp();
        self::user(self::OWNER);
        self::q('INSERT INTO 202_users_pref SET user_id = ' . self::OWNER . ", user_pref_privacy = 'disabled'");
        self::row('202_ppc_networks', ['ppc_network_id' => self::SOURCE, 'user_id' => self::OWNER,
            'ppc_network_name' => 'source', 'ppc_network_time' => time()]);
        self::row('202_ppc_accounts', ['ppc_account_id' => self::SOURCE, 'user_id' => self::OWNER,
            'ppc_network_id' => self::SOURCE, 'ppc_account_name' => 'account', 'ppc_account_time' => time()]);
        self::row('202_ppc_network_variables', ['ppc_network_id' => self::SOURCE, 'name' => 'Placement',
            'parameter' => 'placement', 'placeholder' => '{placement}']);
        $url = 'https://offer.example/?s=[[subid]]&kw=[[t202kw]]&c1=[[c1]]';
        $campaigns = [self::OFFER => [0, '&term=[[utm_term]]'], self::CLOAKED => [1, '&term=[[utm_term]]'],
            self::REDIRECTED => [0, '&p=[[payout]]']];
        foreach ($campaigns as $id => [$cloaked, $token]) {
            self::row('202_aff_campaigns', ['aff_campaign_id' => $id, 'aff_campaign_id_public' => $id + 100000,
                'user_id' => self::OWNER, 'aff_network_id' => 0, 'aff_campaign_name' => "campaign $id",
                'aff_campaign_url' => $url . $token, 'aff_campaign_payout' => 1.5,
                'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => time(),
                'aff_campaign_cloaking' => $cloaked]);
        }
        foreach ([self::SIMPLE_PAGE => 0, self::ADVANCED_PAGE => 1] as $id => $type) {
            self::row('202_landing_pages', ['landing_page_id' => $id, 'user_id' => self::OWNER,
                'landing_page_id_public' => $id + 100000, 'aff_campaign_id' => $type === 0 ? self::OFFER : 0,
                'landing_page_nickname' => "page $id", 'landing_page_url' => 'https://page.example/',
                'landing_page_type' => $type, 'landing_page_time' => time()]);
        }
        self::row('202_rotators', ['id' => self::ROTATOR, 'public_id' => self::ROTATOR + 100000,
            'user_id' => self::OWNER, 'name' => 'rotator', 'default_campaign' => self::REDIRECTED]);
        $trackers = [self::DIRECT => [self::OFFER, 0, 0], self::DIRECT_CLOAKED => [self::CLOAKED, 0, 0],
            self::REDIRECTOR => [0, 0, self::ROTATOR], self::SIMPLE => [self::OFFER, self::SIMPLE_PAGE, 0],
            self::ADVANCED => [0, self::ADVANCED_PAGE, 0]];
        foreach ($trackers as $id => [$campaign, $page, $rotator]) {
            self::row('202_trackers', ['tracker_id' => $id, 'user_id' => self::OWNER,
                'tracker_id_public' => $id + 100000, 'aff_campaign_id' => $campaign, 'text_ad_id' => 0,
                'ppc_account_id' => self::SOURCE, 'landing_page_id' => $page, 'rotator_id' => $rotator,
                'click_cloaking' => -1, 'tracker_time' => time()]);
        }
    }
}
