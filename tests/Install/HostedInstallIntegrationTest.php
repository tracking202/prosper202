<?php

declare(strict_types=1);

namespace Tests\Install;

use PHPUnit\Framework\TestCase;
use Prosper202\Install\DatabaseLogin;
use Tests\License\Entitlement\Vectors;
use Tests\Support\OfflineRun;
use Tests\Support\ScratchDir;

/**
 * What a hosting company's agent asks of an install, on a copy of the files
 * and a database made here: a tenant's ids, the recording check, the first
 * licence, a pause (served by `php -S`) and the cron line.
 *
 * @group integration
 */
final class HostedInstallIntegrationTest extends TestCase
{
    private const array COPIED = [
        '202-config', '202-cronjobs', '202-config-sample.php', '202-login.php', '202-account', '202-css', '202-js',
        'bin', 'vendor',
        'api', 'tracking202', 'index.php',
    ];
    private const string KEY = 'hosted-install-0123456789abcdef';

    private static ?\mysqli $db = null;
    private static string $name = '';
    private static string $directory = '';
    private static string $tenant = '';
    private static string $deployment = '';
    /** @var array<string, string> */
    private static array $env = [];

    public static function setUpBeforeClass(): void
    {
        $host = (string) getenv('P202_TEST_DB_HOST');
        $pass = (string) getenv('P202_TEST_DB_PASS');
        if ($host === '' || $pass === '') {
            return;
        }
        $host = ($host === 'localhost' ? '127.0.0.1' : $host) . ':' . (getenv('P202_TEST_DB_PORT') ?: '3306');
        $user = (string) (getenv('P202_TEST_DB_USER') ?: 'root');
        self::$name = 'p202_install_test_' . bin2hex(random_bytes(3));
        self::$directory = sys_get_temp_dir() . '/p202-hosted-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir(self::$directory));
        foreach (self::COPIED as $path) {
            $from = escapeshellarg(dirname(__DIR__, 2) . '/' . $path);
            exec("cp -R {$from} " . escapeshellarg(self::$directory . '/' . $path), $out, $status);
            self::assertSame(0, $status, "copying {$path}");
        }
        // The vectors' root in place of the release's placeholder.
        $roots = self::$directory . '/202-config/License/Entitlement/RootKeys.php';
        $source = str_replace(
            'PLACEHOLDER: set the licence root public key',
            Vectors::b64(current(Vectors::roots())),
            (string) file_get_contents($roots),
            $replaced
        );
        self::assertSame(1, $replaced);
        file_put_contents($roots, $source);

        [self::$tenant, self::$deployment] = [Vectors::tenant()->subject, (string) Vectors::tenant()->deploymentId];
        self::$env = ['P202_DB_PASS' => $pass, 'PATH' => (string) getenv('PATH')];
        $made = self::cli(['install', "--db-host={$host}", '--db-name=' . self::$name, "--db-user={$user}",
            '--url=https://' . Vectors::tenant()->trackingDomain . '/p202', ...self::ids()]);
        self::assertSame(0, $made['exit'], $made['raw']);
        self::$db = DatabaseLogin::open('test', $host, $user, $pass);
        self::assertTrue(self::$db->select_db(self::$name));
        self::assertTrue(self::$db->query("SET SESSION sql_mode = ''"));
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->query('DROP DATABASE IF EXISTS `' . self::$name . '`');
        self::$db?->close();
        self::$db = null;
        ScratchDir::remove(self::$directory);
        self::$directory = '';
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST and P202_TEST_DB_PASS).');
        }
    }

    public function testTheTenantsIdsAreInTheConfigurationAndNoOthersAreTaken(): void
    {
        $config = (string) file_get_contents(self::$directory . '/202-config.php');
        self::assertStringContainsString("define('P202_TENANT_ID', '" . self::$tenant . "');", $config);
        self::assertStringContainsString("define('P202_DEPLOYMENT_ID', '" . self::$deployment . "');", $config);
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg(self::$directory . '/202-config.php'), $out, $status);
        self::assertSame(0, $status);

        self::assertSame(0, self::cli(['install', ...self::ids()])['exit'], 'the same ids again');
        $other = self::cli(['install', '--tenant-id=' . self::$tenant, '--deployment-id=dep_' . str_repeat('0', 32)]);
        self::assertSame(1, $other['exit']);
        self::assertStringContainsString('for another deployment', $other['json']['error']['message']);
        self::assertSame($config, file_get_contents(self::$directory . '/202-config.php'));
        $deployment = '--deployment-id=' . self::$deployment;
        foreach ([['--tenant-id=' . self::$tenant], ['--tenant-id=x', $deployment]] as $wrong) {
            $refused = self::cli(['install', ...$wrong]);
            self::assertStringContainsString('go together', $refused['json']['error']['message']);
        }
    }

    public function testTheRecordingCheckLeavesNothing(): void
    {
        foreach (['before there is an owner', 'and after'] as $when) {
            $before = self::counts();
            $check = self::cli(['verify', '--recording', '--cron-wait=0'])['json'];
            $steps = array_column($check['steps'], 'status', 'step');
            self::assertSame('done', $steps['recording'], json_encode($check) ?: '');
            self::assertMatchesRegularExpression('/\A[1-9][0-9]*\z/', $check['synthetic_click_id']);
            self::assertMatchesRegularExpression('/\A[1-9][0-9]*\z/', $check['synthetic_conversion_id']);
            self::assertSame($before, self::counts(), $when);
            self::assertNull($check['first_click_at'], 'a test click is no first click');
            self::claim();
        }
        $plain = self::cli(['verify', '--cron-wait=0'])['json'];
        self::assertArrayNotHasKey('synthetic_click_id', $plain, 'only when asked for');
    }

    /** @depends testTheRecordingCheckLeavesNothing */
    public function testATableWithoutTransactionsIsNamedAndNothingIsWritten(): void
    {
        self::q('CREATE TABLE 202_zz_old (id INT) ENGINE=MyISAM');
        $before = self::counts();
        $refused = self::cli(['verify', '--recording', '--cron-wait=0']);
        self::q('DROP TABLE 202_zz_old');
        self::assertSame(1, $refused['exit']);
        self::assertStringContainsString('could not be undone in 202_zz_old', $refused['json']['error']['message']);
        unset($before['202_zz_old']);
        self::assertSame($before, self::counts());
    }

    public function testALicenceIsTakenOnceThereIsAnOwnerAndAnotherTenantsIsNot(): void
    {
        $file = static fn (string $token): string => (string) json_encode([
            'p202_licence' => 1, 'entitlement' => $token,
            'key_document' => Vectors::lastingDocument(), 'revocations' => null,
        ]);
        $now = time();
        $good = $file(Vectors::tenantLicence($now - 60));
        self::q('DELETE FROM 202_users');
        $early = self::cli(['licence'], $good);
        self::assertSame(3, $early['exit'], $early['raw']);
        self::assertSame(0, self::counts()['202_licence_entitlement']);

        self::claim();
        $taken = self::cli(['licence'], $good);
        self::assertSame(0, $taken['exit'], $taken['raw']);
        self::assertSame('done', $taken['json']['steps'][0]['status']);
        self::assertSame('already', self::cli(['licence'], $good)['json']['steps'][0]['status']);

        $elsewhere = Vectors::tenantLicence($now, ['deployment_id' => 'dep_' . str_repeat('0', 32)]);
        $other = self::cli(['licence'], $file($elsewhere));
        self::assertSame(1, $other['exit'], $other['raw']);
        foreach (['', 'nonsense', '{"p202_licence":1}'] as $wrong) {
            $refused = self::cli(['licence'], $wrong);
            self::assertSame(1, $refused['exit']);
            self::assertSame('licence', $refused['json']['error']['step']);
        }
        $again = self::cli(['licence'], $good)['json'];
        self::assertSame('already', $again['steps'][0]['status'], 'the good one is still held');
    }

    public function testTheHostsAddressIsTheTrackingDomainOfAnOwnerWhoSavedNone(): void
    {
        self::claim();
        self::q("UPDATE 202_users_pref SET user_tracking_domain = ''");
        self::q('DELETE FROM 202_licence_entitlement');
        $file = (string) json_encode([
            'p202_licence' => 1, 'entitlement' => Vectors::tenantLicence(time() - 60),
            'key_document' => Vectors::lastingDocument(), 'revocations' => null,
        ]);
        $without = self::cli(['licence'], $file);
        self::assertSame(1, $without['exit'], $without['raw']);
        self::assertStringContainsString('No tracking domain is saved', $without['json']['error']['message']);

        $address = 'https://' . Vectors::tenant()->trackingDomain;
        $taken = self::cli(['licence', "--url={$address}/ads"], $file);
        self::assertSame(['tracking-domain', 'licence'], array_column($taken['json']['steps'], 'step'), $taken['raw']);
        self::assertSame($address, self::trackingDomain());

        self::q("UPDATE 202_users_pref SET user_tracking_domain = 'other.example.com'");
        $refused = self::cli(['licence', "--url={$address}"], $file);
        self::assertSame(1, $refused['exit'], 'it is not licensed for the one the owner chose');
        self::assertSame('other.example.com', self::trackingDomain());
        self::assertSame(1, self::cli(['licence', '--url=https://a.example.com/?x'], $file)['exit']);
    }

    private static function trackingDomain(): ?string
    {
        self::assertNotNull(self::$db);
        $result = self::$db->query('SELECT user_tracking_domain FROM 202_users_pref WHERE user_id = 1');
        self::assertInstanceOf(\mysqli_result::class, $result);

        return $result->fetch_row()[0] ?? null;
    }

    public function testAPauseStopsThePagesAndEveryApiAndNoTracking(): void
    {
        self::claim();
        self::q("REPLACE INTO 202_api_keys SET user_id = 1, api_key = '" . self::KEY . "', created_at = " . time());
        self::q("REPLACE INTO 202_postback_auth SET user_id = 1, auth_mode = 'off', updated_at = " . time());
        self::q("REPLACE INTO 202_aff_campaigns SET aff_campaign_id = 71, aff_campaign_id_public = 100071, user_id = 1,"
            . " aff_network_id = 0, aff_campaign_name = 'p', aff_campaign_payout = 2,"
            . " aff_campaign_url = 'https://offer.example/x?s=[[subid]]',"
            . ' aff_campaign_foreign_payout = 0, aff_campaign_time = ' . time());
        self::q('REPLACE INTO 202_trackers SET tracker_id = 72, user_id = 1, tracker_id_public = 100072,'
            . ' aff_campaign_id = 71, text_ad_id = 0, ppc_account_id = 0, landing_page_id = 0, rotator_id = 0,'
            . ' click_cpc = 0.25, click_cloaking = 0, tracker_time = ' . time());
        [$server, $base] = self::serve();
        try {
            $asks = [
                'page' => '/202-login.php', 'home' => '/index.php', 'v3' => '/api/v3/system/info',
                'v1' => '/api/v1/reports/?apikey=' . self::KEY . '&type=keywords',
                'v1 setup' => '/api/v1/campaigns/?apikey=' . self::KEY,
                'v2' => '/api/v2/reports/?apikey=' . self::KEY . '&type=keywords',
            ];
            foreach ($asks as $what => $path) {
                self::assertStringNotContainsString('is paused', self::get($base . $path)[1], "{$what}, before");
            }
            self::assertSame('done', self::cli(['pause'])['json']['steps'][0]['status']);
            self::assertSame('already', self::cli(['pause'])['json']['steps'][0]['status']);
            foreach ($asks as $what => $path) {
                [$status, $body] = self::get($base . $path);
                self::assertSame(in_array($what, ['page', 'home'], true) ? 503 : 403, $status, $what);
                self::assertStringContainsString('is paused by the company that hosts it', $body, $what);
            }
            self::assertSame('install_paused', json_decode(self::get($base . $asks['v3'])[1], true)['code'] ?? null);
            self::assertSame(200, self::get($base . '/api/v3/system/health')[0]);

            $clicks = self::counts()['202_clicks'];
            [$status, , $headers] = self::get($base . '/tracking202/redirect/dl.php?t202id=100072');
            self::assertSame(302, $status);
            self::assertSame(1, preg_match('~^Location: https://offer\.example/x\?s=(\d+)~mi', $headers, $m), $headers);
            self::assertSame($clicks + 1, self::counts()['202_clicks']);
            $sales = self::counts()['202_conversion_logs'];
            self::assertSame(200, self::get($base . '/tracking202/static/gpb.php?amount=3&subid=' . $m[1])[0]);
            self::assertSame($sales + 1, self::counts()['202_conversion_logs']);
            // This one loads connect.php, as the pages do.
            self::assertStringNotContainsString('is paused', self::get($base . '/tracking202/static/zpn.php')[1]);

            self::assertSame('done', self::cli(['resume'])['json']['steps'][0]['status']);
            self::assertSame('already', self::cli(['resume'])['json']['steps'][0]['status']);
            foreach ($asks as $what => $path) {
                self::assertStringNotContainsString('is paused', self::get($base . $path)[1], "{$what}, after");
            }
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    public function testTheCronLineIsTakenOutAndTheOthersStay(): void
    {
        $bin = self::$directory . '/fakebin';
        self::assertTrue(mkdir($bin));
        file_put_contents($bin . '/crontab', "#!/bin/sh\nT={$bin}/tab\n"
            . "[ \"\$1\" = -l ] && { [ -f \$T ] && exec cat \$T; echo 'no crontab for x' >&2; exit 1; }\n"
            . "exec cat > \$T\n");
        chmod($bin . '/crontab', 0755);
        file_put_contents($bin . '/tab', "5 4 * * * /usr/bin/true # mine\n");
        $env = ['PATH' => $bin . ':' . getenv('PATH')];
        self::assertSame(3, self::cli(['cron', '--cron-wait=0'], '', $env)['exit']);
        self::assertStringContainsString('prosper202 cron', (string) file_get_contents($bin . '/tab'));
        self::assertSame('done', self::cli(['cron', '--remove'], '', $env)['json']['steps'][0]['status']);
        self::assertSame("5 4 * * * /usr/bin/true # mine\n", file_get_contents($bin . '/tab'));
        self::assertSame('already', self::cli(['cron', '--remove'], '', $env)['json']['steps'][0]['status']);
    }

    /** @return list<string> */
    private static function ids(): array
    {
        return ['--tenant-id=' . self::$tenant, '--deployment-id=' . self::$deployment];
    }

    private static function claim(): void
    {
        self::q("REPLACE INTO 202_users SET user_id = 1, user_name = 'o', user_pass = 'x', user_active = 1,"
            . " user_email = 'o@example.com',"
            . " user_deleted = 0, user_timezone = 'UTC'");
        self::q("REPLACE INTO 202_users_pref SET user_id = 1, user_pref_privacy = 'disabled', user_tracking_domain = '"
            . Vectors::tenant()->trackingDomain . "'");
    }

    private static function q(string $sql): void
    {
        self::assertNotNull(self::$db);
        self::assertNotFalse(self::$db->query($sql), self::$db->error . ' in ' . $sql);
    }

    /** @return array<string, int> every table's rows, but the click ids handed out */
    private static function counts(): array
    {
        self::assertNotNull(self::$db);
        $counts = [];
        $tables = self::$db->query('SHOW TABLES');
        self::assertInstanceOf(\mysqli_result::class, $tables);
        foreach (array_column($tables->fetch_all(), 0) as $table) {
            if ($table === '202_clicks_counter') {
                continue;
            }
            $rows = self::$db->query("SELECT COUNT(*) FROM `{$table}`");
            self::assertInstanceOf(\mysqli_result::class, $rows);
            $counts[(string) $table] = (int) ($rows->fetch_row()[0] ?? -1);
        }

        return $counts;
    }

    /** @return array{resource, string} */
    private static function serve(): array
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        mkdir(self::$directory . '/sessions');
        $server = proc_open(
            [
                PHP_BINARY, '-d', 'display_errors=0', '-d', 'session.save_path=' . self::$directory . '/sessions',
                '-S', $address, '-t', self::$directory,
            ],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            self::$directory,
            ['PATH' => (string) getenv('PATH')] + OfflineRun::variables()
        );
        self::assertIsResource($server);
        for ($i = 0; $i < 50 && ($socket = @stream_socket_client('tcp://' . $address)) === false; $i++) {
            usleep(100000);
        }
        self::assertIsResource($socket ?? null);
        fclose($socket);

        return [$server, 'http://' . $address];
    }

    /** @return array{int, string, string} status, body, headers */
    private static function get(string $url): array
    {
        $ch = curl_init($url);
        self::assertNotFalse($ch);
        self::assertTrue(curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . self::KEY],
        ]));
        $answer = curl_exec($ch);
        self::assertIsString($answer, curl_error($ch));
        $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), substr($answer, $size), substr($answer, 0, $size)];
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     * @return array{exit: int, raw: string, json: array<string, mixed>}
     */
    private static function cli(array $arguments, string $input = '', array $env = []): array
    {
        $process = proc_open(
            [PHP_BINARY, self::$directory . '/bin/p202-install', ...$arguments, '--json'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', self::$directory . '/errors.log', 'a']],
            $pipes,
            self::$directory,
            $env + self::$env + OfflineRun::variables()
        );
        self::assertIsResource($process);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $raw = (string) stream_get_contents($pipes[1]);
        $exit = proc_close($process);
        $json = json_decode($raw, true);
        $log = (string) file_get_contents(self::$directory . '/errors.log');
        self::assertIsArray($json, "one JSON answer on stdout: {$raw} {$log}");

        return ['exit' => $exit, 'raw' => $raw, 'json' => $json];
    }
}
