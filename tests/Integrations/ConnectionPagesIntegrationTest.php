<?php

declare(strict_types=1);

namespace Tests\Integrations;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Integrations\AccountSecret;
use Prosper202\Integrations\Registry;
use Tests\Report\ScratchReportDatabase;
use Tests\Support\ScratchDir;

/**
 * Account › API integrations' list of connections, and a connection's own
 * page, run as each kind of user: an account with nothing connected, one with
 * a receiver that fails, a role that may open only some of it, and one that
 * may open none. Disconnecting asks for the token and for the version the
 * page showed. No secret is on either page, and opening one runs no test.
 *
 * @group integration
 */
final class ConnectionPagesIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 990830;
    private const OTHER = 990831;
    private const ROLE = 990830;
    private const API_PAGE = '202-account/api-integrations.php';
    private const PAGE = '202-account/integration.php';
    private const TABLES = ['202_ltv_webhooks', '202_outbox', '202_inbound_log', '202_integration_secrets', '202_integration_secret_events',
        '202_postback_auth', '202_user_role', '202_users_pref', '202_users'];
    private const ALL = ['access_to_api_integrations', 'access_to_setup_section', 'access_to_campaign_data'];

    private static string $sessions = '';

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    /** @var list<int> the permission rows this class added */
    private static array $addedPermissions = [];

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
        self::$sessions = sys_get_temp_dir() . '/p202-connection-pages-' . bin2hex(random_bytes(6));
        if (!mkdir(self::$sessions, 0700)) {
            throw new \RuntimeException('could not create ' . self::$sessions);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::clear();
            foreach (self::$addedPermissions as $permission) {
                self::q('DELETE FROM 202_permissions WHERE permission_id = ' . $permission);
            }
            self::q('DELETE FROM 202_version');
            foreach (self::$versions ?? [] as $version) {
                self::row('202_version', ['version' => $version]);
            }
        }
        ScratchDir::remove(self::$sessions);
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::clear();
        foreach ([self::USER, self::OTHER] as $user) {
            self::user($user);
            self::row('202_users_pref', ['user_id' => $user]);
        }
        self::q("UPDATE 202_users SET p202_customer_api_key = 'page-runner' WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        self::may(self::ALL);
    }

    private static function clear(): void
    {
        foreach (self::TABLES as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        }
        self::q('DELETE FROM 202_role_permission WHERE role_id = ' . self::ROLE);
        self::q('DELETE FROM 202_roles WHERE role_id = ' . self::ROLE);
    }

    /** @param list<string> $permissions what USER's role has, and nothing else */
    private static function may(array $permissions): void
    {
        self::q('DELETE FROM 202_user_role WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_role_permission WHERE role_id = ' . self::ROLE);
        self::q('DELETE FROM 202_roles WHERE role_id = ' . self::ROLE);
        self::row('202_roles', ['role_id' => self::ROLE, 'role_name' => 'connections test']);
        self::row('202_user_role', ['user_id' => self::USER, 'role_id' => self::ROLE]);
        foreach ($permissions as $name) {
            $id = self::$db->query('SELECT permission_id FROM 202_permissions WHERE permission_description = ' . self::str($name))->fetch_row()[0] ?? null;
            if ($id === null) {
                $id = self::insert('INSERT INTO 202_permissions SET permission_description = ' . self::str($name));
                self::$addedPermissions[] = $id;
            }
            self::row('202_role_permission', ['role_id' => self::ROLE, 'permission_id' => (int) $id]);
        }
    }

    /**
     * What a page printed as USER, with every address outside unreachable.
     *
     * @param array<string, string> $get
     * @param array<string, mixed> $post
     */
    private static function page(string $page, array $get = [], array $post = [], bool $openFirst = true): string
    {
        $closed = 'http://127.0.0.1:9';
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=E_ALL & ~E_DEPRECATED', dirname(__DIR__) . '/Setup/fixtures/page-runner.php', $page],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            [
                'P202_TEST_REPORT_USER' => (string) self::USER,
                'P202_TEST_SESSION_DIR' => self::$sessions,
                'P202_TEST_GET' => (string) json_encode((object) $get),
                'P202_TEST_POST' => (string) json_encode((object) $post),
                'P202_TEST_OPEN_FIRST' => $post === [] || !$openFirst ? '' : (string) json_encode((object) $get),
                'https_proxy' => $closed, 'HTTPS_PROXY' => $closed, 'http_proxy' => $closed, 'HTTP_PROXY' => $closed,
                'all_proxy' => '', 'ALL_PROXY' => '', 'no_proxy' => '', 'NO_PROXY' => '',
            ] + getenv()
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        self::assertNotSame(2, proc_close($proc), "the runner could not set up: $err");
        self::assertDoesNotMatchRegularExpression('/Fatal error|Warning:|Notice:/', $out . $err, "$page: $err");
        self::assertStringNotContainsString('SECRETVALUE', $out, "$page shows a secret");

        return $out;
    }

    /** @return array<string, string> each listed connection's row, by key, in the page's order */
    private static function rows(string $out): array
    {
        preg_match_all('/<tr data-connection="([^"]+)">(.*?)<\/tr>/s', $out, $m, PREG_SET_ORDER);

        return array_map(static fn (string $row): string => trim((string) preg_replace('/\s+/', ' ', strip_tags(str_replace('<', ' <', $row)))), array_column($m, 2, 1));
    }

    private static function save(int $user, string $id, string $secret): void
    {
        $manifest = Registry::get($id)->secret;
        (new AccountSecret(new Connection(self::requireScratch()), $user, $manifest))->save($manifest->parse($secret), $user, 'api');
    }

    private static function stored(int $user, string $id): bool
    {
        $conn = new Connection(self::requireScratch());
        $prefs = self::$db->query('SELECT * FROM 202_users_pref WHERE user_id = ' . $user)->fetch_assoc();

        return (new AccountSecret($conn, $user, Registry::get($id)->secret))->usable((array) $prefs);
    }

    /** @param list<string> $statuses each delivery's, oldest first */
    private static function webhook(string $host, array $statuses): int
    {
        $id = self::insert("INSERT INTO 202_ltv_webhooks SET user_id = " . self::USER . ", webhook_url = 'https://$host/x?key=SECRETVALUE',"
            . " webhook_secret = 'whsec_SECRETVALUE', subscribed_events = '', status = 'active', created_at = 1, updated_at = 1");
        foreach ($statuses as $i => $status) {
            $at = 1790000000 + $i;
            self::row('202_outbox', ['channel' => 'webhook', 'endpoint_id' => $id, 'user_id' => self::USER, 'event_name' => 'customer.updated',
                'message_id' => bin2hex(random_bytes(12)), 'payload' => '{}', 'status' => $status, 'attempts' => 1, 'next_attempt_at' => $at, 'created_at' => $at, 'updated_at' => $at,
                'last_response_body' => $status === 'failed' ? '<b>down</b> for repairs' : 'ok', 'last_status_code' => $status === 'failed' ? 503 : 200]);
        }

        return $id;
    }

    public function testAnAccountWithNothingConnectedIsToldSo(): void
    {
        $out = self::page(self::API_PAGE);
        self::assertStringContainsString('Nothing is connected yet', $out);
        self::assertSame(['postbacks'], array_keys(self::rows($out)), 'the account\'s own postback URLs are always there');
        self::assertStringNotContainsString('needs a look', $out);
        foreach (['postback-auth', 'dni', 'lpo', 'jvzoo', 'paykickstart', ...array_keys(Registry::all())] as $card) {
            self::assertStringContainsString('id="' . $card . '"', $out, 'the page keeps its ' . $card . ' card');
        }

        $one = self::page(self::PAGE, ['connection' => 'clickbank']);
        self::assertStringContainsString('Not set up', $one);
        self::assertStringContainsString('INS URL', $one, 'the URL to give the provider is there before the key is');
        self::assertStringNotContainsString('name="connection_action"', $one, 'there is nothing to test or to disconnect');
    }

    public function testOneFailingReceiverIsFirstAndSaysWhy(): void
    {
        $good = self::webhook('good.example', ['delivered', 'delivered']);
        $bad = self::webhook('bad.example', ['delivered', 'failed', 'failed', 'failed']);
        $out = self::page(self::API_PAGE);
        self::assertSame(["webhook-$bad", 'postbacks', "webhook-$good"], array_keys(self::rows($out)));
        self::assertStringContainsString('1 needs a look', $out);
        self::assertStringNotContainsString('Nothing is connected yet', $out);
        $row = self::rows($out)["webhook-$bad"];
        self::assertStringContainsString('Failing', $row);
        self::assertStringContainsString('3 of 4 failed (75%)', $row);
        self::assertStringContainsString('Working', self::rows($out)["webhook-$good"]);

        $one = self::page(self::PAGE, ['connection' => "webhook-$bad"]);
        self::assertStringContainsString('&lt;b&gt;down&lt;/b&gt; for repairs', $one, 'the receiver\'s own words, escaped');
        self::assertStringNotContainsString('<b>down', $one);
        self::assertSame(4, preg_match_all('/customer\.updated/', $one), 'its newest events');
        self::assertStringContainsString("outbound_log.php?channel=webhook&amp;endpoint_id=$bad", $one);
        self::assertStringContainsString('Sends one test event to its address. Nothing is recorded here.', $one);
        self::assertStringNotContainsString('value="disconnect"', $one, 'a webhook is deleted on its own page');

        $log = self::page('tracking202/setup/outbound_log.php', ['channel' => 'webhook', 'endpoint_id' => (string) $good]);
        self::assertStringContainsString('good.example', $log);
        self::assertStringNotContainsString('bad.example', $log, 'the link shows that receiver\'s deliveries alone');
        self::assertStringContainsString('Only what was sent to one webhook', $log);
    }

    public function testARoleSeesOnlyWhatItMayOpen(): void
    {
        $webhook = self::webhook('good.example', ['delivered']);
        self::may(['access_to_setup_section', 'access_to_campaign_data']);
        self::assertStringNotContainsString('Your connections', self::page(self::API_PAGE), 'the settings page is not this role\'s');
        $out = self::page(self::PAGE);
        self::assertStringContainsString('Your connections', $out);
        self::assertSame([], self::rows($out));
        self::assertStringContainsString('Nothing is connected yet', $out);
        self::assertStringContainsString('Integration Status', $out, 'and the page is in its menu');
        self::assertStringNotContainsString('3rd Party API Integrations', $out);
        $hidden = self::page(self::PAGE, ['connection' => "webhook-$webhook"]);
        self::assertStringContainsString('not one of your connections, or your role may not see it', $hidden);
        self::assertStringNotContainsString('good.example', $hidden);

        // A role with neither section is sent home, and may neither test nor disconnect.
        self::save(self::USER, 'zaxaa', 'ZXSECRETVALUE1');
        self::may(['access_to_campaign_data']);
        self::assertSame('', trim(self::page(self::PAGE, ['connection' => 'zaxaa'])));
        self::assertSame('', trim(self::page(self::PAGE, ['connection' => 'zaxaa'], ['token' => 'SESSION', 'connection_action' => 'disconnect'], false)));
        self::assertTrue(self::stored(self::USER, 'zaxaa'));
    }

    public function testAnotherAccountsConnectionIsNotShown(): void
    {
        self::q("INSERT INTO 202_ltv_webhooks SET user_id = " . self::OTHER . ", webhook_url = 'https://theirs.example/', webhook_secret = 'whsec_SECRETVALUE',"
            . " subscribed_events = '', status = 'active', created_at = 1, updated_at = 1");
        $theirs = (int) self::$db->insert_id;
        self::assertStringNotContainsString('theirs.example', self::page(self::API_PAGE));
        self::assertStringContainsString('not one of your connections', self::page(self::PAGE, ['connection' => "webhook-$theirs"]));
    }

    public function testDisconnectingAsksForTheTokenAndForWhatThePageShowed(): void
    {
        $disconnect = ['token' => 'SESSION', 'connection_action' => 'disconnect'];
        // One kept in a column and one sealed.
        foreach (['zaxaa' => 'ZXSECRETVALUE1', 'shopify' => 'shpss_SECRETVALUE1234', 'jvzoo' => 'JVSECRETVALUE1'] as $id => $secret) {
            self::save(self::USER, $id, $secret);
            self::save(self::OTHER, $id, $secret . '9');
            self::assertStringContainsString('value="disconnect"', self::page(self::PAGE, ['connection' => $id]));

            self::page(self::PAGE, ['connection' => $id], ['token' => 'wrong'] + $disconnect);
            self::assertTrue(self::stored(self::USER, $id), $id . ': a wrong token disconnected it');
            self::page(self::PAGE, ['connection' => $id], $disconnect, false);
            self::assertTrue(self::stored(self::USER, $id), $id . ': a page that showed no version disconnected it');
            self::page(self::PAGE, ['connection' => $id], ['p202_shown' => [Registry::get($id)->secret->name => str_repeat('a', 64)]] + $disconnect);
            self::assertTrue(self::stored(self::USER, $id), $id . ': a secret changed since the page opened was removed');

            self::page(self::PAGE, ['connection' => $id], $disconnect);
            self::assertFalse(self::stored(self::USER, $id), $id . ' is still connected');
            self::assertTrue(self::stored(self::OTHER, $id), 'another account\'s ' . $id . ' was disconnected');
        }
    }

    public function testATestNeedsTheToken(): void
    {
        self::save(self::USER, 'zaxaa', 'ZXSECRETVALUE1');
        $ran = static fn (): bool => str_contains(implode('', array_map(
            static fn (string $file): string => (string) file_get_contents($file),
            glob(self::$sessions . '/sess_*') ?: []
        )), 'p202_connection_test');
        self::page(self::PAGE, ['connection' => 'zaxaa']);
        self::assertFalse($ran(), 'opening the page ran the test');
        self::page(self::PAGE, ['connection' => 'zaxaa'], ['token' => 'wrong', 'connection_action' => 'test']);
        self::assertFalse($ran(), 'a wrong token ran the test');
        self::page(self::PAGE, ['connection' => 'zaxaa'], ['token' => 'SESSION', 'connection_action' => 'test']);
        self::assertTrue($ran(), 'the button did not run it');
    }
}
