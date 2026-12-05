<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\AffNetworksController;
use Api\V3\Controllers\CampaignsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\DataSeeder;

/**
 * The category names through api/v3/index.php itself, served by `php -S`
 * over the scratch database: `/categories` answers as `/aff-networks` does,
 * with the same permission, account scope and dry run, and `category_id`
 * and `category_name` reach the stored fields.
 *
 * @group integration
 */
final class CategoryAliasesServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const MANAGER = 6301;
    private const VIEWER = 6302;
    private const OTHER = 6303;

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $log = '';
    private static string $state = '';
    /** @var array<int, string> */
    private static array $keys = [];
    /** @var array<string, int> */
    private static array $ids = [];

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $root = dirname(__DIR__, 3);
        if (!is_file($root . '/202-config.php')) {
            self::$db = null;

            return;
        }
        self::seed();

        self::$state = sys_get_temp_dir() . '/p202-category-aliases-' . bin2hex(random_bytes(6));
        mkdir(self::$state, 0700);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
        $env = getenv();
        $env['P202_SERVER_STATE_DIR'] = self::$state;
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log,
                '-S', "127.0.0.1:$port", '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $env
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
        if (self::$state !== '') {
            exec('rm -rf ' . escapeshellarg(self::$state));
        }
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    private static function cleanUp(): void
    {
        $tables = [
            '202_aff_campaigns', '202_aff_networks', '202_api_keys', '202_user_role', '202_users_pref', '202_users',
        ];
        foreach ([self::MANAGER, self::VIEWER, self::OTHER] as $user) {
            foreach ($tables as $table) {
                self::q("DELETE FROM $table WHERE user_id = $user");
            }
        }
    }

    private static function seed(): void
    {
        self::cleanUp();
        $seeder = new DataSeeder(self::requireScratch());
        $seeder->seedRoles();
        $seeder->seedPermissions();
        $seeder->seedRolePermissions();
        foreach ([self::MANAGER => 2, self::VIEWER => 5, self::OTHER => 2] as $user => $role) {
            self::user($user);
            self::q("INSERT INTO 202_user_role (user_id, role_id) VALUES ($user, $role)");
            $key = bin2hex(random_bytes(32));
            self::q("INSERT INTO 202_api_keys (user_id, api_key, scope, label, created_at) VALUES ($user, "
                . self::str($key) . ', NULL, NULL, ' . time() . ')');
            self::$keys[$user] = $key;
        }
        foreach (['first' => self::MANAGER, 'second' => self::MANAGER, 'theirs' => self::OTHER] as $name => $user) {
            self::$ids[$name] = (int) (new AffNetworksController(self::requireScratch(), $user))
                ->create(['aff_network_name' => $name])['data']['aff_network_id'];
        }
        self::$ids['offer'] = (int) (new CampaignsController(self::requireScratch(), self::MANAGER))->create([
            'aff_campaign_name' => 'in first',
            'aff_campaign_url' => 'https://o.example',
            'aff_campaign_payout' => 1.0,
            'aff_network_id' => self::$ids['first'],
        ])['data']['aff_campaign_id'];
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array{0: int, 1: array<string, mixed>, 2: string}
     */
    private static function call(string $method, string $path, int $user, ?array $body = null): array
    {
        $ch = curl_init(self::$base . '/api/v3' . $path);
        $headers = ['Authorization: Bearer ' . self::$keys[$user]];
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = (string) json_encode($body);
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $options);
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $decoded = json_decode($raw, true);

        $log = (string) @file_get_contents(self::$log);

        return [$status, is_array($decoded) ? $decoded : [], $raw . "\nserver log:\n" . $log];
    }

    public function testCategoriesAnswersAsAffNetworksDoes(): void
    {
        self::requireScratch();
        [$status, $alias, $raw] = self::call('GET', '/categories', self::MANAGER);
        self::assertSame(200, $status, $raw);
        [$status, $stored, $raw] = self::call('GET', '/aff-networks', self::MANAGER);
        self::assertSame(200, $status, $raw);
        self::assertSame($stored['data'], $alias['data'], 'one list under both names');
        $names = array_column($alias['data'], 'aff_network_name');
        self::assertContains('first', $names, $raw);
        self::assertContains('second', $names, $raw);
        self::assertNotContains('theirs', $names, 'another account\'s category: ' . $raw);

        [$status, $body, $raw] = self::call('GET', '/categories/' . self::$ids['first'], self::MANAGER);
        self::assertSame(200, $status, $raw);
        self::assertSame('first', $body['data']['aff_network_name'], $raw);
    }

    public function testCategoryNamesAreWrittenToTheStoredFields(): void
    {
        self::requireScratch();
        [$status, $body, $raw] = self::call('POST', '/categories', self::MANAGER, ['category_name' => 'Partner B']);
        self::assertSame(201, $status, $raw);
        self::assertSame('Partner B', $body['data']['aff_network_name'], $raw);
        $id = (int) $body['data']['aff_network_id'];

        [$status, $body, $raw] = self::call('PUT', "/categories/$id", self::MANAGER, ['category_name' => 'Partner C']);
        self::assertSame(200, $status, $raw);
        self::assertSame('Partner C', $body['data']['aff_network_name'], $raw);

        [$status, $body, $raw] = self::call('POST', '/campaigns', self::MANAGER, [
            'aff_campaign_name' => 'in C', 'aff_campaign_url' => 'https://c.example', 'aff_campaign_payout' => 2,
            'category_id' => $id,
        ]);
        self::assertSame(201, $status, $raw);
        self::assertSame($id, (int) $body['data']['aff_network_id'], $raw);

        $first = self::$ids['first'];
        [$status, $body, $raw] = self::call('GET', "/campaigns?filter[category_id]=$first", self::MANAGER);
        self::assertSame(200, $status, $raw);
        self::assertSame(['in first'], array_column($body['data'], 'aff_campaign_name'), $raw);
    }

    public function testBothNamesWithDifferentValuesAreRefused(): void
    {
        self::requireScratch();
        $both = ['category_name' => 'a', 'aff_network_name' => 'b'];
        [$status, $body, $raw] = self::call('POST', '/categories', self::MANAGER, $both);
        self::assertSame(422, $status, $raw);
        self::assertArrayHasKey('category_name', $body['field_errors'] ?? [], $raw);
        self::assertStringContainsString('different values', $raw);

        [$status, $body, $raw] = self::call('GET', '/campaigns?category_id=1&aff_network_id=2', self::MANAGER);
        self::assertSame(422, $status, $raw);
        self::assertArrayHasKey('category_id', $body['field_errors'] ?? [], $raw);
    }

    public function testTheAliasKeepsThePermissionTheScopeAndTheDryRun(): void
    {
        self::requireScratch();
        [$status, , $raw] = self::call('GET', '/aff-networks', self::VIEWER);
        $stored = $status;
        [$status, , $raw] = self::call('GET', '/categories', self::VIEWER);
        self::assertSame($stored, $status, 'a role answered as on /aff-networks: ' . $raw);
        [$status, , $raw] = self::call('POST', '/categories', self::VIEWER, ['category_name' => 'x']);
        self::assertSame(403, $status, 'a role without Setup: ' . $raw);

        [$status, , $raw] = self::call('GET', '/categories/' . self::$ids['theirs'], self::MANAGER);
        self::assertSame(404, $status, 'another account\'s category: ' . $raw);

        $second = self::$ids['second'];
        [$status, $body, $raw] = self::call('DELETE', "/categories/$second?dry_run=1", self::MANAGER);
        self::assertSame(200, $status, $raw);
        self::assertTrue($body['data']['dry_run'] ?? false, $raw);
        [$status, , $raw] = self::call('GET', "/categories/$second", self::MANAGER);
        self::assertSame(200, $status, 'the preview deleted nothing: ' . $raw);
    }
}
