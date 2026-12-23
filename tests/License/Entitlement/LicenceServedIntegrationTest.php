<?php

declare(strict_types=1);

namespace Tests\License\Entitlement;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\DataSeeder;
use Prosper202\Database\InstallId;
use Prosper202\License\Entitlement\Bundle;
use Prosper202\License\Entitlement\CurlLicencePortal;
use Prosper202\License\Entitlement\Identity;
use Prosper202\License\Entitlement\MysqlEntitlementStore;
use Prosper202\License\InstallLicence;
use Tests\Support\ScratchDir;

/**
 * The signed licence through the real files, served by `php -S` over the
 * scratch database with the vectors' root in place of the release's:
 *
 *  - a click, a pixel and a postback are recorded whatever the licence says,
 *    and never load what reads it;
 *  - an install with no licence is locked out of the pages and the Go CLI,
 *    takes a licence file on Account › Licence and over the API, and is in;
 *  - a licence that ran out or was withdrawn locks it again, and the answer
 *    the licence service gave before that does not open it.
 *
 * The licence service is behind a proxy that refuses, so it never answers.
 * Needs a 202-config.php naming the scratch database and P202_TEST_DB_*.
 *
 * @group integration
 */
final class LicenceServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const int USER = 1;
    private const string NAME = 'licence1';
    private const string PASSWORD = 'licence-served-pw-1';
    private const int CAMPAIGN = 4311;
    private const int TRACKER = 4312;
    private const int PUBLIC = 100000;
    private const string BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0 Safari/537.36';
    private const string GO_CLI = 'p202-cli/1.9.83 (Go)';

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $dir = '';
    private static string $key = '';
    private static ?FakePortal $portal = null;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 3);
        if (!is_file($root . '/202-config.php') || !self::connectScratch()) {
            self::$db = null;

            return;
        }
        require_once $root . '/202-config/version.php';
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => PROSPER202_VERSION]);
        (new DataSeeder(self::requireScratch()))->seed();
        self::$dir = sys_get_temp_dir() . '/p202-licence-served-' . bin2hex(random_bytes(6));
        foreach ([self::$dir, self::$dir . '/sessions', self::$dir . '/state'] as $made) {
            if (!mkdir($made, 0700)) {
                throw new \RuntimeException('could not create ' . $made);
            }
        }
        self::$portal = FakePortal::start();
        self::seed();

        // The root replaced before anything loads: nothing in the product can.
        // Each request also writes down which licence files it loaded.
        $roots = Vectors::roots();
        file_put_contents(self::$dir . '/prepend.php', '<?php namespace Prosper202\License\Entitlement;'
            . ' final class RootKeys { public static function usable(): array { return ["' . array_key_first($roots)
            . '" => hex2bin("' . bin2hex(current($roots)) . '")]; } }'
            . ' register_shutdown_function(static function (): void { file_put_contents(' . var_export(self::$dir . '/loaded', true)
            . ', implode("\n", preg_grep("~/License/~", get_included_files()))); });');
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$dir . '/server.log',
                '-d', 'session.save_path=' . self::$dir . '/sessions', '-d', 'auto_prepend_file=' . self::$dir . '/prepend.php',
                '-S', "127.0.0.1:$port", '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            [
                'P202_SERVER_STATE_DIR' => self::$dir . '/state',
                'HTTPS_PROXY' => 'http://127.0.0.1:9', 'https_proxy' => 'http://127.0.0.1:9', 'NO_PROXY' => '', 'no_proxy' => '',
                CurlLicencePortal::ENV_ORIGIN => self::$portal->origin ?? 'https://127.0.0.1:9',
                CurlLicencePortal::ENV_CA_FILE => self::$portal->caFile ?? '',
            ] + getenv()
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
        self::$portal?->stop();
        self::$portal = null;
        if (self::$dir !== '') {
            foreach (['/sessions', '/state', ''] as $made) {
                ScratchDir::remove(self::$dir . $made);
            }
        }
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::q('DELETE FROM 202_licence_entitlement');
        self::q('DELETE FROM 202_licence_revocations');
        self::q('DELETE FROM 202_licence_answers');
        self::q("UPDATE 202_users SET p202_customer_api_key = '" . FakePortal::KEY . "' WHERE user_id = 1");
        self::$portal?->override(null);
    }

    private static function seed(): void
    {
        self::q('DELETE FROM 202_users WHERE user_id = 1');
        self::q('DELETE FROM 202_users_pref WHERE user_id = 1');
        self::q("INSERT INTO 202_users SET user_id = 1, user_name = '" . self::NAME . "', user_email = 'l1@example.com',"
            . " user_dash_email = '', user_pass = " . self::str(password_hash(self::PASSWORD, PASSWORD_DEFAULT))
            . ", user_timezone = 'UTC', user_time_register = 0, install_hash = 'licence-served', user_hash = ''");
        self::row('202_users_pref', [
            'user_id' => 1, 'user_pref_privacy' => 'disabled', 'user_keyword_searched_or_bidded' => 'bidded',
            'user_tracking_domain' => Vectors::DOMAIN,
        ]);
        self::q('DELETE FROM 202_user_role WHERE user_id = 1');
        self::row('202_user_role', ['user_id' => 1, 'role_id' => 1]);
        self::postbackAuthOff(1);
        self::row('202_aff_campaigns', [
            'aff_campaign_id' => self::CAMPAIGN, 'aff_campaign_id_public' => self::CAMPAIGN + self::PUBLIC, 'user_id' => 1,
            'aff_network_id' => 0, 'aff_campaign_name' => 'licence', 'aff_campaign_url' => 'https://offer.example/x?s=[[subid]]',
            'aff_campaign_payout' => 2, 'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => time(),
        ]);
        self::row('202_trackers', [
            'tracker_id' => self::TRACKER, 'user_id' => 1, 'tracker_id_public' => self::TRACKER + self::PUBLIC,
            'aff_campaign_id' => self::CAMPAIGN, 'text_ad_id' => 0, 'ppc_account_id' => 0, 'landing_page_id' => 0,
            'rotator_id' => 0, 'click_cpc' => 0.25, 'click_cloaking' => 0, 'tracker_time' => time(),
        ]);
        self::$key = 'licence-served-' . bin2hex(random_bytes(12));
        self::row('202_api_keys', ['user_id' => 1, 'api_key' => self::$key, 'created_at' => time()]);
    }

    /** @return iterable<string, array{string}> */
    public static function states(): iterable
    {
        foreach (['licensed', 'none', 'expired', 'revoked', 'refused', 'unreadable'] as $state) {
            yield $state => [$state];
        }
    }

    /** @dataProvider states */
    public function testClicksPixelsAndPostbacksAreRecordedInEveryState(string $state): void
    {
        $this->put($state);
        try {
            [, $answer] = self::api('GET', '/system/licence');
            self::assertSame($state, $answer['data']['state'] ?? null, 'the state the requests below are made in');
            self::assertContains('MysqlEntitlementStore.php', self::loaded(), 'reading the state loads what reads it');

            $clicks = self::rowsOf('202_clicks');
            [$status, , , $headers] = self::call('GET', '/tracking202/redirect/dl.php?t202id=' . (self::TRACKER + self::PUBLIC));
            self::assertSame(302, $status);
            self::assertSame(1, preg_match('~^Location: https://offer\.example/x\?s=(\d+)~mi', $headers, $m), $headers);
            self::assertSame([], self::loaded(), 'the redirect reads no licence');
            self::assertSame($clicks + 1, self::rowsOf('202_clicks'));

            $conversions = self::rowsOf('202_conversion_logs');
            [$status] = self::call('GET', '/tracking202/static/gpb.php?amount=3&subid=' . $m[1]);
            self::assertSame(200, $status);
            self::assertSame([], self::loaded(), 'the postback reads no licence');
            self::assertSame($conversions + 1, self::rowsOf('202_conversion_logs'));

            [, , , $headers] = self::call('GET', '/tracking202/redirect/dl.php?t202id=' . (self::TRACKER + self::PUBLIC));
            self::assertSame(1, preg_match('~\?s=(\d+)~', $headers, $m));
            [$status] = self::call('GET', '/tracking202/static/gpx.php?amount=4&subid=' . $m[1]);
            self::assertSame(200, $status);
            self::assertSame([], self::loaded(), 'the pixel reads no licence');
            self::assertSame($conversions + 2, self::rowsOf('202_conversion_logs'));
        } finally {
            $this->restoreTables();
        }
    }

    public function testAnInstallWithNoLicenceIsGivenOneOnThePage(): void
    {
        $jar = $this->signIn();
        [$status, , , $headers] = self::call('GET', '/202-account/administration.php', $jar);
        self::assertSame(302, $status);
        self::assertStringContainsString('api-key-required.php', $headers);
        [, , $page] = self::call('GET', '/api-key-required.php?licence=unconfirmed', $jar);
        self::assertStringContainsString('202-account/licence.php', $page);

        [$status, , $page] = self::call('GET', '/202-account/licence.php', $jar);
        self::assertSame(200, $status);
        self::assertStringContainsString('No signed licence is installed.', $page);

        $token = $this->token(time());
        $file = json_encode(['p202_licence' => 1, 'entitlement' => $token, 'key_document' => Vectors::lastingDocument(), 'revocations' => null]);
        [$status] = self::call('POST', '/202-account/licence.php', $jar, form: ['licence_action' => 'install', 'licence_file' => $file, 'token' => 'forged']);
        self::assertSame(303, $status);
        self::assertSame(0, self::rowsOf('202_licence_entitlement'), 'a forged form installs nothing');

        $form = ['licence_action' => 'install', 'token' => self::formToken($page)];
        self::call('POST', '/202-account/licence.php', $jar, form: $form + ['licence_file' => substr((string) $file, 5)]);
        [, , $page] = self::call('GET', '/202-account/licence.php', $jar);
        self::assertStringContainsString('That is not a licence file', $page);

        self::call('POST', '/202-account/licence.php', $jar, form: $form + ['licence_file' => $file]);
        [, , $page] = self::call('GET', '/202-account/licence.php', $jar);
        self::assertStringContainsString('The licence is installed.', $page);
        self::assertStringContainsString('ClickServer Pro, licensed until ' . gmdate('j F Y', time() + 35 * 86400), $page);
        self::assertStringNotContainsString(explode('.', $token)[2], $page);

        [$status, , $page] = self::call('GET', '/202-account/administration.php', $jar);
        self::assertSame(200, $status, 'the pages open');
        self::assertStringContainsString('ClickServer Pro, licensed until', $page);
        self::assertStringNotContainsString(explode('.', $token)[2], (string) file_get_contents(self::$dir . '/server.log'));
    }

    public function testTheGoCliIsLetInByTheLicenceAlone(): void
    {
        self::assertSame(402, self::api('GET', '/campaigns')[0]);
        self::assertSame(200, self::api('GET', '/system/licence')[0], 'the licence itself is outside the gate');
        self::assertSame(402, self::api('GET', '/system/cron')[0]);

        $file = ['p202_licence' => 1, 'entitlement' => $this->token(time()), 'key_document' => Vectors::lastingDocument(), 'revocations' => null];
        [$status, $answer] = self::api('POST', '/system/licence', ['entitlement' => 'x.y.z'] + $file);
        self::assertSame(422, $status);
        self::assertArrayHasKey('entitlement', $answer['field_errors']);
        self::assertSame(422, self::api('POST', '/system/licence', $file + ['key' => 'x'])[0]);
        [$status, $answer, $raw] = self::api('POST', '/system/licence', $file);
        self::assertSame(200, $status, $raw);
        self::assertTrue($answer['data']['pro']);
        self::assertStringNotContainsString(explode('.', $file['entitlement'])[2], $raw);
        self::assertSame(200, self::api('GET', '/campaigns')[0]);

        [$status, $answer] = self::api('POST', '/system/licence', ['entitlement' => $this->token(time() - 60)] + $file);
        self::assertSame(422, $status);
        self::assertStringContainsString('newer licence is already installed', $answer['message']);
    }

    /** The licence service said yes yesterday, and the licence ended an hour ago. */
    public function testAnAnswerFromBeforeTheEndDoesNotOpenIt(): void
    {
        foreach (['expired', 'revoked'] as $state) {
            $this->setUp();
            $this->put($state);
            $this->answered(time() - 86400 * 25);
            self::assertSame(402, self::api('GET', '/campaigns')[0], "$state, and the answer is from before that");
            $page = self::call('GET', '/202-account/administration.php', $this->signIn());
            self::assertStringContainsString('api-key-required.php', $page[3], "$state: the pages too");
            $this->answered(time() - 60);
            self::assertSame(200, self::api('GET', '/campaigns')[0], "$state, and the service has said yes since");
            self::assertSame(200, self::call('GET', '/202-account/administration.php', $this->signIn())[0]);
        }
        $this->setUp();
        $this->answered(time() - 86400 * 25);
        self::assertSame(200, self::api('GET', '/campaigns')[0], 'with no signed licence the grace period is as before');
        $this->put('unreadable');
        try {
            self::assertSame(200, self::api('GET', '/campaigns')[0], 'and with one that cannot be read');
        } finally {
            $this->restoreTables();
        }
    }

    /** An upgraded customer who never saved a tracking domain: nothing to be licensed for, and nothing lost. */
    public function testAPayingCustomerWithNoTrackingDomainKeepsWhatTheyHad(): void
    {
        self::q("UPDATE 202_users_pref SET user_tracking_domain = '' WHERE user_id = 1");
        try {
            $this->answered(time() - 86400 * 25);
            self::assertSame(200, self::api('GET', '/campaigns')[0]);
            $jar = $this->signIn();
            self::assertSame(200, self::call('GET', '/202-account/administration.php', $jar)[0]);
            [, , $page] = self::call('GET', '/202-account/licence.php', $jar);
            self::assertStringContainsString('No tracking domain is saved', $page);
            $asked = count(self::$portal?->requests() ?? []);
            [$status, $answer] = self::api('POST', '/system/licence/renew', []);
            self::assertSame(409, $status);
            self::assertStringContainsString('No tracking domain is saved', $answer['message']);
            self::assertCount($asked, self::$portal?->requests() ?? [], 'and the portal is not asked');
        } finally {
            self::q("UPDATE 202_users_pref SET user_tracking_domain = '" . Vectors::DOMAIN . "' WHERE user_id = 1");
        }
    }

    public function testAskingThePortalOverTheApi(): void
    {
        if (self::$portal === null) {
            self::markTestSkipped('python3 and openssl run the stand-in portal');
        }
        self::$portal->issues($token = $this->token(time()));
        [$status, $answer, $raw] = self::api('POST', '/system/licence/renew', []);
        self::assertSame(200, $status, $raw);
        self::assertSame('licensed', $answer['data']['state']);

        self::$portal->override(500, 'x');
        [$status, $answer] = self::api('POST', '/system/licence/renew', []);
        self::assertSame(503, $status);
        self::assertStringContainsString('stays as it is', $answer['message']);
        self::$portal->override(null);
        self::q("UPDATE 202_users SET p202_customer_api_key = 'not-the-key' WHERE user_id = 1");
        [$status, $answer] = self::api('POST', '/system/licence/renew', []);
        self::assertSame(409, $status);
        self::assertStringContainsString('Key not found', $answer['message']);
        self::assertSame($token, $this->store()->read()->entitlement);
    }

    private function put(string $state): void
    {
        $now = time();
        $licence = new InstallLicence(self::requireScratch(), $this->store(), Vectors::roots());
        if ($state === 'none') {
            return;
        }
        $token = $this->token($now - 20 * 86400, $state === 'expired' ? ['exp' => $now - 3600, 'grace_until' => $now - 3600] : []);
        // Taken on the day it was issued: an ended one is not taken today.
        $issued = new InstallLicence(self::requireScratch(), $this->store(), Vectors::roots(), null, static fn (): int => $now - 20 * 86400);
        self::assertFalse($issued->take(new Bundle($token, Vectors::lastingDocument(), null))->refused());
        if ($state === 'revoked') {
            $licence->take(new Bundle(null, null, Vectors::revocationsAt($now - 3600, [Vectors::claims($token)['jti']])));
        } elseif ($state === 'refused') {
            self::q("UPDATE 202_licence_entitlement SET entitlement = 'x.y.z'");
        } elseif ($state === 'unreadable') {
            self::q('RENAME TABLE 202_licence_entitlement TO 202_licence_entitlement_gone');
        }
    }

    private function restoreTables(): void
    {
        $gone = self::requireScratch()->query("SHOW TABLES LIKE '202_licence_entitlement_gone'");
        if ($gone instanceof \mysqli_result && $gone->num_rows === 1) {
            self::q('RENAME TABLE 202_licence_entitlement_gone TO 202_licence_entitlement');
        }
    }

    private function answered(int $at): void
    {
        self::q('REPLACE INTO 202_licence_answers (key_sha256, valid_yes, valid_at, paid_yes, paid_at)'
            . " VALUES (SHA2('" . FakePortal::KEY . "', 256), 1, $at, 1, $at)");
    }

    /** @param array<string, mixed> $with */
    private function token(int $iat, array $with = []): string
    {
        return Vectors::licence($iat, ['sub' => Identity::installSubject(InstallId::of(self::requireScratch()))] + $with);
    }

    private function store(): MysqlEntitlementStore
    {
        return new MysqlEntitlementStore(new Connection(self::requireScratch()));
    }

    /**
     * The files the last request loaded that a read of the licence needs, once
     * it has written them down. functions-auth.php, on every request, requires
     * the classes it names and reads nothing.
     *
     * @return list<string>
     */
    private static function loaded(): array
    {
        usleep(50000);
        $files = array_map(basename(...), array_filter(explode("\n", (string) file_get_contents(self::$dir . '/loaded'))));
        self::assertContains('InstallLicence.php', $files, 'the request wrote down what it loaded');
        file_put_contents(self::$dir . '/loaded', '');

        return array_values(array_diff($files, [
            'ClickServerKeyValidator.php', 'ShellAccessCache.php', 'LicenceAnswerStore.php', 'MysqlLicenceAnswerStore.php',
            'InstallLicence.php', 'LicenceState.php',
        ]));
    }

    private static function rowsOf(string $table): int
    {
        return (int) self::requireScratch()->query("SELECT COUNT(*) FROM $table")->fetch_row()[0];
    }

    private static function formToken(string $page): string
    {
        self::assertSame(1, preg_match('/name="token" value="([^"]+)"/', $page, $m), 'the form carries a token');

        return $m[1];
    }

    private function signIn(): string
    {
        $jar = self::$dir . '/jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::call('GET', '/202-login.php', $jar);
        [$status] = self::call('POST', '/202-login.php', $jar, form: ['token' => self::formToken($page), 'user_name' => self::NAME, 'user_pass' => self::PASSWORD]);
        self::assertSame(302, $status, 'signed in');

        return $jar;
    }

    /**
     * As the Go CLI asks.
     *
     * @param array<string, mixed>|null $body
     * @return array{0: int, 1: array<string, mixed>|null, 2: string, 3: string}
     */
    private static function api(string $method, string $path, ?array $body = null): array
    {
        return self::call(
            $method,
            '/api/v3' . $path,
            '',
            ['Authorization: Bearer ' . self::$key, 'Content-Type: application/json'],
            $body === null ? null : ($body === [] ? '{}' : json_encode($body, JSON_THROW_ON_ERROR)),
            null,
            self::GO_CLI
        );
    }

    /**
     * @param list<string> $headers
     * @param array<string, mixed>|null $form
     * @return array{0: int, 1: array<string, mixed>|null, 2: string, 3: string} status, decoded body, body, headers
     */
    private static function call(
        string $method,
        string $path,
        string $jar = '',
        array $headers = [],
        ?string $body = null,
        ?array $form = null,
        string $agent = self::BROWSER,
    ): array {
        $ch = curl_init(self::$base . $path);
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 40, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_USERAGENT => $agent, CURLOPT_HTTPHEADER => $headers, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*'];
        if ($jar !== '') {
            $options += [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar];
        }
        if ($form !== null || $body !== null) {
            $options[CURLOPT_POSTFIELDS] = $form !== null ? http_build_query($form) : $body;
        }
        curl_setopt_array($ch, $options);
        $raw = curl_exec($ch);
        self::assertIsString($raw, 'the server answered nothing: ' . curl_error($ch));
        $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $text = substr($raw, $size);
        $decoded = json_decode($text, true);

        return [$status, is_array($decoded) ? $decoded : null, $text, substr($raw, 0, $size)];
    }
}
