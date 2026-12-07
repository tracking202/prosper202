<?php

declare(strict_types=1);

namespace Tests\Lpo;

use PHPUnit\Framework\TestCase;

/**
 * The tracking202ctx cookie the landing page script (record_simple.php,
 * record_adv.php) answers with, through the real files on a real database
 * (served by `php -S`, as ParallelTrackingServedIntegrationTest is): set for
 * a visitor who has not refused, for an account paired with the Landing Page
 * Optimizer; and for a refusal (p202_consent other than 1, or Global Privacy
 * Control) or an account that mints no token, never set and an earlier one
 * expired, so the loader cannot send a previous click's context. rtr.php's
 * t202ctx on the landing page URL follows the same rule.
 *
 * @group integration
 */
final class ClickContextCookieServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const PAIRED = 4601;
    private const UNPAIRED = 4602;
    private const PRIVATE = 4603;
    private const CAMPAIGN = 4611;
    private const UNPAIRED_CAMPAIGN = 4612;
    private const SIMPLE_LP = 4621;
    private const ADVANCED_LP = 4622;
    private const UNPAIRED_LP = 4623;
    private const ROTATOR = 4631;
    private const ROTATOR_TRACKER = 4641;
    private const PRIVATE_LP = 4624;
    private const PRIVATE_ROTATOR = 4632;
    private const PRIVATE_TRACKER = 4642;
    private const PUBLIC = 100000;
    private const KEY_HEX = '00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';
    private const REQUEST = '0123456789abcdef0123456789abcdef';
    private const SET = '~createCookie\("tracking202ctx","([^"]+)",0\);~';
    private const EXPIRE = 'createCookie("tracking202ctx","",-1);';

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
            self::$db = null; // no config for the served tree: skipped, as without a database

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
            self::fail('the landing page scripts could not be served');
        }
    }

    private static function cleanUp(): void
    {
        $tables = ['202_landing_pages' => 'landing_page_id', '202_aff_campaigns' => 'aff_campaign_id',
            '202_rotators' => 'id', '202_trackers' => 'tracker_id'];
        foreach ($tables as $table => $id) {
            self::q("DELETE FROM $table WHERE $id BETWEEN 4600 AND 4699");
        }
        $users = self::PAIRED . ', ' . self::UNPAIRED . ', ' . self::PRIVATE;
        self::q("DELETE FROM 202_clicks WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_users_pref WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_users WHERE user_id IN ($users)");
    }

    private static function seed(): void
    {
        self::cleanUp();
        foreach ([self::PAIRED, self::UNPAIRED] as $user) {
            self::user($user);
            // Nobody held back by the privacy setting (a new account's 'eu' would hold back 127.0.0.1).
            self::row('202_users_pref', ['user_id' => $user, 'user_pref_privacy' => 'disabled']);
        }
        // Paired too, and held back by its privacy setting ('all') for every visitor.
        self::user(self::PRIVATE);
        self::row('202_users_pref', ['user_id' => self::PRIVATE, 'user_pref_privacy' => 'all']);
        self::q("UPDATE 202_users_pref SET lpo_status = 'active', lpo_bridge_config = "
            . self::str((string) json_encode(['ctx_key' => self::KEY_HEX]))
            . ' WHERE user_id IN (' . self::PAIRED . ', ' . self::PRIVATE . ')');
        foreach ([[self::CAMPAIGN, self::PAIRED], [self::UNPAIRED_CAMPAIGN, self::UNPAIRED]] as [$id, $user]) {
            self::row('202_aff_campaigns', [
                'aff_campaign_id' => $id, 'aff_campaign_id_public' => $id + self::PUBLIC,
                'user_id' => $user, 'aff_network_id' => 0, 'aff_campaign_name' => "campaign $id",
                'aff_campaign_url' => 'https://offer.example/?s=[[subid]]', 'aff_campaign_payout' => 2,
                'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => time(),
            ]);
        }
        $page = static fn (int $id, int $user, int $campaign, int $type) => self::row('202_landing_pages', [
            'landing_page_id' => $id, 'user_id' => $user, 'landing_page_id_public' => $id + self::PUBLIC,
            'aff_campaign_id' => $campaign, 'landing_page_nickname' => "page $id",
            'landing_page_url' => "https://shop.example/$id", 'landing_page_type' => $type,
            'landing_page_time' => time(),
        ]);
        $page(self::SIMPLE_LP, self::PAIRED, self::CAMPAIGN, 0);
        $page(self::ADVANCED_LP, self::PAIRED, 0, 1);
        $page(self::UNPAIRED_LP, self::UNPAIRED, self::UNPAIRED_CAMPAIGN, 0);
        $page(self::PRIVATE_LP, self::PRIVATE, 0, 0);
        // A redirector whose default is the account's own landing page: rtr.php mints t202ctx there.
        $rotator = static function (int $rotator, int $tracker, int $user, int $page): void {
            self::row('202_rotators', [
                'id' => $rotator, 'public_id' => $rotator + self::PUBLIC, 'user_id' => $user,
                'name' => "rotator $rotator", 'default_url' => null, 'default_campaign' => null, 'default_lp' => $page,
            ]);
            self::row('202_trackers', [
                'tracker_id' => $tracker, 'user_id' => $user, 'tracker_id_public' => $tracker + self::PUBLIC,
                'aff_campaign_id' => 0, 'text_ad_id' => 0, 'ppc_account_id' => 0, 'landing_page_id' => 0,
                'rotator_id' => $rotator, 'click_cloaking' => 0, 'tracker_time' => time(),
            ]);
        };
        $rotator(self::ROTATOR, self::ROTATOR_TRACKER, self::PAIRED, self::SIMPLE_LP);
        $rotator(self::PRIVATE_ROTATOR, self::PRIVATE_TRACKER, self::PRIVATE, self::PRIVATE_LP);
    }

    /**
     * @param list<string> $headers
     * @return array{int, string} status, body
     */
    private static function get(string $path, array $headers = []): array
    {
        $ch = curl_init(self::$base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0 Safari/537.36']);
        $body = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body];
    }

    /**
     * rtr.php's Location header.
     *
     * @param list<string> $headers
     * @return array{int, string} status, Location
     */
    private static function redirect(string $query, array $headers = [], int $tracker = self::ROTATOR_TRACKER): array
    {
        $ch = curl_init(self::$base . '/tracking202/redirect/rtr.php?t202id=' . ($tracker + self::PUBLIC) . $query);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0 Safari/537.36']);
        $out = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $head = substr($out, 0, (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE));

        return [$status, preg_match('~^Location: *(\S+)~mi', $head, $m) === 1 ? $m[1] : ''];
    }

    /** @return iterable<string, array{string, int}> */
    public static function pages(): iterable
    {
        yield 'simple' => ['record_simple.php', self::SIMPLE_LP];
        yield 'advanced' => ['record_adv.php', self::ADVANCED_LP];
    }

    private function serverLog(): string
    {
        return "\nserver log:\n" . (string) @file_get_contents(self::$log);
    }

    private static function contextFrom(string $body): array
    {
        self::assertSame(1, preg_match(
            '~window\.p202ClickContextReady\((\{[^}]*\}),"' . self::REQUEST . '"\);~',
            $body,
            $match
        ), $body);

        return json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    }

    /** @dataProvider pages */
    public function testAVisitorWhoHasNotRefusedIsSetTheClicksContext(string $script, int $page): void
    {
        [$status, $body] = self::get("/tracking202/static/$script?lpip=" . ($page + self::PUBLIC)
            . '&p202_context_request=' . self::REQUEST);

        self::assertSame(200, $status, $body . $this->serverLog());
        self::assertStringContainsString('createCookie("tracking202subid"', $body, 'the click was recorded');
        self::assertMatchesRegularExpression(self::SET, $body, 'the positive control: a paired account sets it');
        self::assertStringNotContainsString(self::EXPIRE, $body);
        $context = self::contextFrom($body);
        self::assertSame(1, preg_match(self::SET, $body, $cookie));
        self::assertSame($cookie[1], $context['t202ctx']);
        self::assertSame(1, preg_match('~var subid\s*=\s*("[^"]+"|[0-9]+);~', $body, $click));
        self::assertSame((string) json_decode($click[1], true, 512, JSON_THROW_ON_ERROR), $context['subid']);
        $encoded = explode('.', $context['t202ctx'])[0];
        $json = base64_decode(strtr($encoded, '-_', '+/'), true);
        self::assertIsString($json);
        $claims = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($context['subid'], $claims['sid']);
        self::assertLessThan(strpos($body, $cookie[0]), strpos($body, 'window.p202ClickContextReady('));
    }

    /** @return iterable<string, array{string, int, string, list<string>}> */
    public static function refusals(): iterable
    {
        foreach (self::pages() as $name => [$script, $page]) {
            yield "$name, p202_consent=0" => [$script, $page, '&p202_consent=0', []];
            yield "$name, Global Privacy Control" => [$script, $page, '', ['Sec-GPC: 1']];
        }
    }

    /**
     * @dataProvider refusals
     * @param list<string> $headers
     */
    public function testARefusalIsSetNoContextAndAnEarlierOneExpires(
        string $script,
        int $page,
        string $query,
        array $headers
    ): void {
        [$status, $body] = self::get("/tracking202/static/$script?lpip=" . ($page + self::PUBLIC)
            . '&p202_context_request=' . self::REQUEST . $query, $headers);

        self::assertSame(200, $status, $body . $this->serverLog());
        self::assertStringContainsString('subid', $body, 'the script answered for a recorded click');
        self::assertStringNotContainsString('createCookie("tracking202subid",', $body);
        self::assertDoesNotMatchRegularExpression(self::SET, $body);
        self::assertStringContainsString(self::EXPIRE, $body);
        self::assertSame(['subid' => '', 't202ctx' => ''], self::contextFrom($body));
    }

    public function testAnAccountThatMintsNoTokenExpiresAnEarlierContext(): void
    {
        [$status, $body] = self::get('/tracking202/static/record_simple.php?lpip=' . (self::UNPAIRED_LP + self::PUBLIC)
            . '&p202_context_request=' . self::REQUEST);

        self::assertSame(200, $status, $body . $this->serverLog());
        self::assertStringContainsString('createCookie("tracking202subid"', $body, 'the click was recorded');
        self::assertDoesNotMatchRegularExpression(self::SET, $body);
        self::assertStringContainsString(self::EXPIRE, $body);
        $context = self::contextFrom($body);
        self::assertMatchesRegularExpression('/^[1-9][0-9]*$/D', $context['subid']);
        self::assertSame('', $context['t202ctx']);
    }

    public function testARotatorSendsAVisitorWhoHasNotRefusedTheClicksContext(): void
    {
        [$status, $location] = self::redirect('&c1=consented');

        self::assertSame(302, $status, $this->serverLog());
        self::assertStringStartsWith('https://shop.example/' . self::SIMPLE_LP, $location, 'the default landing page');
        self::assertMatchesRegularExpression('~[?&]t202ctx=[^&#]+~', $location, 'the positive control: a paired account mints it');
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function rotatorRefusals(): iterable
    {
        yield 'p202_consent=0' => ['&p202_consent=0', []];
        yield 'Global Privacy Control' => ['', ['Sec-GPC: 1']];
        yield 'Global Privacy Control over p202_consent=1' => ['&p202_consent=1', ['Sec-GPC: 1']];
    }

    /**
     * @dataProvider rotatorRefusals
     * @param list<string> $headers
     */
    public function testARotatorSendsARefusalNoContext(string $query, array $headers): void
    {
        [$status, $location] = self::redirect('&c1=refused' . $query, $headers);

        self::assertSame(302, $status, $this->serverLog());
        self::assertStringStartsWith('https://shop.example/' . self::SIMPLE_LP, $location, 'the default landing page');
        self::assertStringNotContainsString('t202ctx', $location);
    }

    public function testARotatorSendsNoContextForAVisitorThePrivacySettingHoldsBack(): void
    {
        [$status, $location] = self::redirect('&p202_consent=1', [], self::PRIVATE_TRACKER);

        self::assertSame(302, $status, $this->serverLog());
        self::assertStringStartsWith('https://shop.example/' . self::PRIVATE_LP, $location, 'the default landing page');
        self::assertStringNotContainsString('t202ctx', $location);
    }
}
