<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Support\AiConnect;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\DataSeeder;
use Tests\Support\ScratchDir;

/**
 * The client kind api/v3/index.php records for a request (ApiUsage) comes from
 * the key's row as it authenticated, not from a second read of it: through
 * `php -S` over the scratch database, a connection's key is recorded as the AI
 * connector whatever its User-Agent says, any other label is not one, and a
 * user who never opted in is recorded nowhere.
 *
 * @group integration
 */
final class ApiUsageServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const OPTED_IN = 3971;
    private const UNASKED = 3972;

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $log = '';
    private static string $state = '';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $root = dirname(__DIR__, 3);
        if (!is_file($root . '/202-config.php')) {
            self::$db = null; // no config for the served tree: skipped, as without a database

            return;
        }
        self::cleanUp();
        $seeder = new DataSeeder(self::requireScratch());
        $seeder->seedRoles();
        $seeder->seedPermissions();
        $seeder->seedRolePermissions();
        foreach ([self::OPTED_IN => 'granted', self::UNASKED => 'unset'] as $user => $consent) {
            self::user($user);
            self::q("INSERT INTO 202_users_pref SET user_id = $user, analytics_consent = '$consent'");
            self::q("INSERT INTO 202_user_role (user_id, role_id) VALUES ($user, 1)");
        }

        self::$state = sys_get_temp_dir() . '/p202-served-state-' . bin2hex(random_bytes(6));
        mkdir(self::$state, 0700);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        self::$base = 'http://' . $name;
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log,
                '-S', $name, '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['P202_SERVER_STATE_DIR' => self::$state] + getenv()
        );
        for ($i = 0; $i < 50 && !is_resource($socket = @stream_socket_client('tcp://' . $name)); $i++) {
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
        if (self::$state !== '') {
            ScratchDir::remove(self::$state);
        }
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    private static function cleanUp(): void
    {
        foreach (['202_messaging_events', '202_api_keys', '202_user_role', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::OPTED_IN . ', ' . self::UNASKED . ')');
        }
    }

    /** One request with a new key of $user's labelled $label; what its answer's status was. */
    private static function request(int $user, ?string $label, string $userAgent): int
    {
        $key = bin2hex(random_bytes(32));
        self::row('202_api_keys', ['user_id' => $user, 'api_key' => $key, 'label' => $label, 'created_at' => time()]);
        $ch = curl_init(self::$base . '/api/v3/campaigns?limit=1');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => $userAgent,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key]]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return $status;
    }

    /** @return list<string> the clients recorded for $user, in the order they were */
    private static function clients(int $user): array
    {
        $found = self::$db->query("SELECT metadata FROM 202_messaging_events WHERE user_id = $user"
            . " AND event_name = 'api_used' ORDER BY id");
        self::assertInstanceOf(\mysqli_result::class, $found, self::$db->error);

        return array_map(
            static fn (array $row): string => (string) (json_decode((string) $row[0], true)['client'] ?? ''),
            $found->fetch_all()
        );
    }

    public function testTheKeysOwnRowSaysWhichClientUsedIt(): void
    {
        self::requireScratch();
        $connection = AiConnect::label('Claude');
        $log = static fn (): string => (string) @file_get_contents(self::$log);

        self::assertSame(200, self::request(self::OPTED_IN, 'CI deploy', 'curl/8.4'), $log());
        self::assertSame(['api'], self::clients(self::OPTED_IN), $log());
        self::assertSame(200, self::request(self::OPTED_IN, null, 'p202-cli/2.0 (Go)'), $log());
        self::assertSame(['api', 'cli'], self::clients(self::OPTED_IN), $log());
        self::assertSame(200, self::request(self::OPTED_IN, $connection, 'p202-cli/2.0 (Go)'), $log());
        self::assertSame(['api', 'cli', 'ai_connector'], self::clients(self::OPTED_IN), $log());
        self::assertSame(200, self::request(self::OPTED_IN, $connection, 'curl/8.4'), $log());
        self::assertSame(['api', 'cli', 'ai_connector'], self::clients(self::OPTED_IN), 'once a day for each client');

        self::assertSame(200, self::request(self::UNASKED, $connection, 'curl/8.4'), $log());
        self::assertSame([], self::clients(self::UNASKED));
    }
}
