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
 * expired, so the loader cannot send a previous click's context.
 *
 * @group integration
 */
final class ClickContextCookieServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const PAIRED = 4601;
    private const UNPAIRED = 4602;
    private const CAMPAIGN = 4611;
    private const UNPAIRED_CAMPAIGN = 4612;
    private const SIMPLE_LP = 4621;
    private const ADVANCED_LP = 4622;
    private const UNPAIRED_LP = 4623;
    private const PUBLIC = 100000;
    private const KEY_HEX = '00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';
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
        foreach (['202_landing_pages' => 'landing_page_id', '202_aff_campaigns' => 'aff_campaign_id'] as $table => $id) {
            self::q("DELETE FROM $table WHERE $id BETWEEN 4600 AND 4699");
        }
        $users = self::PAIRED . ', ' . self::UNPAIRED;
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
        self::q("UPDATE 202_users_pref SET lpo_status = 'active', lpo_bridge_config = "
            . self::str((string) json_encode(['ctx_key' => self::KEY_HEX])) . ' WHERE user_id = ' . self::PAIRED);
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

    /** @dataProvider pages */
    public function testAVisitorWhoHasNotRefusedIsSetTheClicksContext(string $script, int $page): void
    {
        [$status, $body] = self::get("/tracking202/static/$script?lpip=" . ($page + self::PUBLIC));

        self::assertSame(200, $status, $body . $this->serverLog());
        self::assertStringContainsString('createCookie("tracking202subid"', $body, 'the click was recorded');
        self::assertMatchesRegularExpression(self::SET, $body, 'the positive control: a paired account sets it');
        self::assertStringNotContainsString(self::EXPIRE, $body);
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
        [$status, $body] = self::get("/tracking202/static/$script?lpip=" . ($page + self::PUBLIC) . $query, $headers);

        self::assertSame(200, $status, $body . $this->serverLog());
        self::assertStringContainsString('subid', $body, 'the script answered for a recorded click');
        self::assertDoesNotMatchRegularExpression(self::SET, $body);
        self::assertStringContainsString(self::EXPIRE, $body);
    }

    public function testAnAccountThatMintsNoTokenExpiresAnEarlierContext(): void
    {
        [$status, $body] = self::get('/tracking202/static/record_simple.php?lpip=' . (self::UNPAIRED_LP + self::PUBLIC));

        self::assertSame(200, $status, $body . $this->serverLog());
        self::assertStringContainsString('createCookie("tracking202subid"', $body, 'the click was recorded');
        self::assertDoesNotMatchRegularExpression(self::SET, $body);
        self::assertStringContainsString(self::EXPIRE, $body);
    }
}
