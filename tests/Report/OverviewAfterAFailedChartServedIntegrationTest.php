<?php

declare(strict_types=1);

namespace Tests\Report;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\DataSeeder;
use Prosper202\Spend\SpendLedger;
use Tests\Support\ScratchDir;

/**
 * Overview › Account Overview over HTTP, its chart's query killed on the
 * server while the page runs (as a time limit kills it): the tables below
 * still cost their clicks from the spend ledger, as their note says.
 *
 * @group integration
 */
final class OverviewAfterAFailedChartServedIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const int USER = 990894;
    private const int NETWORK = 990894;
    private const int CAMPAIGN = 990894;
    private const string AGENT = 'p202-session-user-runner';

    private static string $dir = '';
    private static string $base = '';

    /** @var resource|null */
    private static $server = null;

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php')) {
            self::markTestSkipped('No 202-config.php: connect.php would exit before any page ran.'
                . ' tests/run-integration-suites.sh writes one.');
        }
        if (!self::connectScratch()) {
            return;
        }
        require_once $root . '/202-config/version.php';
        self::$versions = array_column(self::$db->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC), 'version');
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => PROSPER202_VERSION]);
        (new DataSeeder(self::$db))->seed();
        self::$dir = sys_get_temp_dir() . '/p202-failed-chart-' . bin2hex(random_bytes(6));
        if (!mkdir(self::$dir, 0700)) {
            throw new \RuntimeException('could not create ' . self::$dir);
        }
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        self::$base = 'http://' . $name;
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$dir . '/log',
                '-d', 'session.save_path=' . self::$dir, '-S', $name, '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 100 && ($socket = @stream_socket_client('tcp://' . $name)) === false; $i++) {
            usleep(50000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
        if (self::$db !== null) {
            self::cleanUp();
            if (self::$versions !== null) {
                self::q('DELETE FROM 202_version');
                foreach (self::$versions as $version) {
                    self::row('202_version', ['version' => $version]);
                }
            }
        }
        ScratchDir::remove(self::$dir);
    }

    private static function cleanUp(): void
    {
        foreach (['202_user_role', '202_users_pref', '202_users', '202_charts', '202_dataengine', '202_aff_campaigns', '202_spend_ledger', '202_ppc_networks'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
        self::q('DELETE FROM 202_ppc_network_variables WHERE ppc_network_id = ' . self::NETWORK);
        self::q('DELETE FROM 202_custom_variables WHERE custom_variable_id = ' . self::NETWORK);
        self::q('DELETE FROM 202_variable_sets2 WHERE variable_set_id = ' . self::NETWORK);
        self::q("DELETE FROM 202_licence_answers WHERE key_sha256 = SHA2('failed-chart-runner', 256)");
    }

    /** Two clicks of one ad at a CPC of 0.10 in an hour that cost 5.00. */
    private static function seed(): void
    {
        self::cleanUp();
        self::q("SET SESSION sql_mode=''");
        $u = self::USER;
        $n = self::NETWORK;
        self::row('202_users', ['user_id' => $u, 'user_name' => 'failed-chart', 'user_email' => 'failed-chart@example.com', 'user_dash_email' => '',
            'user_pass' => 'x', 'user_timezone' => 'UTC', 'user_time_register' => 0, 'install_hash' => '', 'user_hash' => '', 'p202_customer_api_key' => 'failed-chart-runner']);
        self::row('202_users_pref', ['user_id' => $u, 'user_account_currency' => 'USD', 'user_pref_show' => 'all', 'user_pref_time_predefined' => 'last7',
            'user_cpc_or_cpv' => 'cpc', 'user_pref_limit' => 50]);
        self::row('202_user_role', ['user_id' => $u, 'role_id' => 1]);
        self::q("INSERT INTO 202_licence_answers (key_sha256, valid_yes, valid_at) VALUES (SHA2('failed-chart-runner', 256), 1, UNIX_TIMESTAMP() - 3600)");
        self::row('202_aff_campaigns', ['aff_campaign_id' => self::CAMPAIGN, 'user_id' => $u, 'aff_network_id' => 0, 'aff_campaign_name' => 'Spring sale',
            'aff_campaign_url' => 'https://shop.example/', 'aff_campaign_payout' => 0, 'aff_campaign_time' => 1, 'aff_campaign_foreign_payout' => 0]);
        self::row('202_charts', ['user_id' => $u, 'data' => serialize([['campaign_id' => (string) self::CAMPAIGN, 'value_type' => 'cost']]), 'chart_time_range' => 'days']);
        self::row('202_ppc_networks', ['ppc_network_id' => $n, 'user_id' => $u, 'ppc_network_name' => 'ChatGPT Ads', 'ppc_network_platform' => 'chatgpt_ads', 'ppc_network_time' => 0]);
        self::row('202_ppc_network_variables', ['ppc_variable_id' => $n, 'ppc_network_id' => $n, 'name' => 'ad_id', 'parameter' => 'ad_id', 'placeholder' => '{ad_id}']);
        self::row('202_custom_variables', ['custom_variable_id' => $n, 'ppc_variable_id' => $n, 'variable' => 'ad_A']);
        self::row('202_variable_sets2', ['variable_set_id' => $n, 'variables' => (string) $n]);
        $hour = intdiv(time(), 3600) * 3600 - 2 * 86400;
        foreach ([1, 2] as $i) {
            self::row('202_dataengine', ['user_id' => $u, 'click_id' => 99089400 + $i, 'click_time' => $hour + $i, 'ppc_network_id' => $n, 'aff_campaign_id' => self::CAMPAIGN,
                'variable_set_id' => (string) $n, 'clicks' => 1, 'click_out' => 1, 'leads' => 0, 'click_lead' => 0, 'click_filtered' => 0, 'click_bot' => 0,
                'payout' => 0, 'income' => 0, 'cost' => 0.1]);
        }
        $ledger = new SpendLedger(new Connection(self::$db));
        [$rows, $errors] = $ledger->parse($u, [['platform' => 'openai_ads', 'account_ref' => 'adacct_demo', 'campaign_ref' => 'cmp_1', 'ad_group_ref' => null,
            'ad_ref' => 'ad_A', 'hour_start' => $hour, 'impressions' => 1000, 'clicks' => 2, 'spend' => '5.00', 'currency' => 'USD']]);
        self::assertSame([], $errors);
        $ledger->write($u, $rows);
    }

    /** A signed-in browser's session, as the runner leaves it for the next request. */
    private static function signIn(): string
    {
        $proc = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Auth/fixtures/session-user-runner.php', 'call:booted'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['P202_SU_USER' => (string) self::USER, 'P202_SU_SESSION_DIR' => self::$dir] + getenv()
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        proc_close($proc);
        self::assertSame(1, preg_match('/"signed_in_as":"([^"]+)"/', $out, $m), $out . $err);

        return $m[1];
    }

    private static function other(): \mysqli
    {
        return mysqli_connect((string) getenv('P202_TEST_DB_HOST'), (string) getenv('P202_TEST_DB_USER'), (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
    }

    /** The id of the thread that waits for a table lock in a statement holding $text. */
    private static function waiting(string $text): int
    {
        for ($i = 0; $i < 400; $i++) {
            foreach (self::$db->query('SHOW FULL PROCESSLIST')->fetch_all(MYSQLI_ASSOC) as $thread) {
                if ($thread['db'] === getenv('P202_TEST_DB_NAME') && str_contains((string) $thread['State'], 'metadata lock') && str_contains((string) $thread['Info'], $text)) {
                    return (int) $thread['Id'];
                }
            }
            usleep(25000);
        }
        self::fail("no statement holding `$text` waited; the server's log:\n" . (string) @file_get_contents(self::$dir . '/log'));
    }

    public function testTheTablesKeepTheirSpendWhenTheServerKillsTheChart(): void
    {
        self::requireScratch();
        self::seed();
        $curl = curl_init(self::$base . '/tracking202/ajax/account_overview.php');
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIE => 'PHPSESSID=' . self::signIn(),
            CURLOPT_USERAGENT => self::AGENT, CURLOPT_HTTPHEADER => ['X-Requested-With: XMLHttpRequest'], CURLOPT_PROXY => '']);
        $whole = (string) curl_exec($curl);
        self::assertSame(200, curl_getinfo($curl, CURLINFO_HTTP_CODE), $whole);
        self::assertStringContainsString('id="overview-chart"', $whole);

        // The page stops in the chart's spend read, then in the chart's own query, which names its campaign.
        $networks = self::other();
        $networks->query('LOCK TABLES 202_ppc_networks WRITE');
        $campaigns = self::other();
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $curl);
        try {
            for ($i = 0; $i < 10; $i++) {
                curl_multi_exec($multi, $running);
                usleep(10000);
            }
            self::waiting('202_ppc_networks');
            $campaigns->query('LOCK TABLES 202_aff_campaigns WRITE');
            $networks->query('UNLOCK TABLES');
            self::$db->query('KILL QUERY ' . self::waiting('date_range'));
        } finally {
            $networks->close();
            $campaigns->close();
        }
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.1);
        } while ($running > 0);
        $page = (string) curl_multi_getcontent($curl);
        self::assertSame(200, curl_getinfo($curl, CURLINFO_HTTP_CODE), $page);
        self::assertStringContainsString('The chart could not be read', $page);
        self::assertStringContainsString('Spend data reaches', $page);
        $tables = static fn (string $html): string => substr($html, (int) strpos($html, 'Direct links and landing pages'));
        self::assertStringContainsString('$5.00', $tables($page));
        self::assertSame($tables($whole), $tables($page), 'the tables are those of the page whose chart was drawn');
    }
}
