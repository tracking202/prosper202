<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use PHPUnit\Framework\TestCase;

/**
 * POST /text-ads/check-copy through api/v3/index.php itself, served by
 * `php -S` (at the usual 128M memory limit) over the scratch database: a key scoped to text-ads:read runs it
 * (it changes nothing), the role needs Setup, and a key for another area is
 * refused before the check runs.
 *
 * @group integration
 */
final class TextAdCopyCheckServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const SETUP_USER = 990571;
    private const PLAIN_USER = 990572;
    private const ROLE = 990571;

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $log = '';
    private static string $state = '';
    /** @var array<string, string> */
    private static array $keys = [];
    private static int $savedAd = 0;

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
        self::cleanUp();
        self::user(self::SETUP_USER);
        self::user(self::PLAIN_USER);
        self::q('INSERT INTO 202_roles SET role_id = ' . self::ROLE . ", role_name = 'ad copy check test'");
        $found = self::$db->query('SELECT permission_id FROM 202_permissions'
            . " WHERE permission_description = 'access_to_setup_section'");
        $permission = $found instanceof \mysqli_result ? ($found->fetch_row()[0] ?? null) : null;
        if ($permission === null) {
            (new \Prosper202\Database\DataSeeder(self::$db))->seedPermissions();
        }
        self::q('INSERT INTO 202_role_permission (role_id, permission_id) SELECT ' . self::ROLE . ', permission_id'
            . " FROM 202_permissions WHERE permission_description = 'access_to_setup_section'");
        self::q('INSERT INTO 202_user_role (user_id, role_id) VALUES (' . self::SETUP_USER . ', ' . self::ROLE . ')');
        foreach (['read' => [self::SETUP_USER, 'text-ads:read'], 'other_area' => [self::SETUP_USER, 'campaigns:read'],
            'no_setup' => [self::PLAIN_USER, 'text-ads:read']] as $name => [$user, $scope]) {
            $key = bin2hex(random_bytes(32));
            self::q('INSERT INTO 202_api_keys (user_id, api_key, scope, created_at) VALUES (' . $user . ', '
                . self::str($key) . ', ' . self::str($scope) . ', ' . time() . ')');
            self::$keys[$name] = $key;
        }
        self::$savedAd = self::insert('INSERT INTO 202_text_ads SET user_id = ' . self::SETUP_USER
            . ", aff_campaign_id = 0, landing_page_id = 0, text_ad_name = 'Boots',"
            . " text_ad_headline = 'Waterproof Hiking Boots For Every Trail', text_ad_description = 'Dry feet!!',"
            . " text_ad_display_url = 'example.com/boots', text_ad_time = 0");

        self::$state = sys_get_temp_dir() . '/p202-ad-copy-served-' . bin2hex(random_bytes(6));
        mkdir(self::$state, 0700);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
        $env = getenv();
        $env['P202_SERVER_STATE_DIR'] = self::$state;
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log,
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
        foreach ([self::SETUP_USER, self::PLAIN_USER] as $user) {
            foreach (['202_text_ads', '202_api_keys', '202_user_role', '202_users'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = " . $user);
            }
        }
        self::q('DELETE FROM 202_role_permission WHERE role_id = ' . self::ROLE);
        self::q('DELETE FROM 202_roles WHERE role_id = ' . self::ROLE);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{0: int, 1: array<string, mixed>, 2: string} status, decoded body, context
     */
    private static function post(string $key, array $body, string $query = ''): array
    {
        $ch = curl_init(self::$base . '/api/v3/text-ads/check-copy' . $query);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR), CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $key]]);
        $raw = (string) curl_exec($ch);
        $decoded = json_decode($raw, true);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return [$status, is_array($decoded) ? $decoded : [], $raw . "\nserver log:\n" . (string) @file_get_contents(self::$log)];
    }

    public function testAReadKeyChecksPastedCopyAndTheAccountsSavedAds(): void
    {
        self::requireScratch();
        [$status, $body, $raw] = self::post(self::$keys['read'], ['copy' => "H1: Trail Running Shoes For Every Season Now\nD1: Grip!!", 'platforms' => ['google']]);
        self::assertSame(200, $status, $raw);
        self::assertSame('lines', $body['data']['format'] ?? null, $raw);
        self::assertSame(2, $body['data']['summary']['lines_to_fix'] ?? null, $raw);
        self::assertSame('Grip!', $body['data']['ads'][0]['lines'][1]['suggested'] ?? null, $raw);

        [$status, $body, $raw] = self::post(self::$keys['read'], ['text_ad_ids' => [self::$savedAd]]);
        self::assertSame(200, $status, $raw);
        self::assertSame('text_ads', $body['data']['format'] ?? null, $raw);
        self::assertSame(self::$savedAd, $body['data']['ads'][0]['text_ad_id'] ?? null, $raw);
        self::assertSame('Boots', $body['data']['ads'][0]['label'] ?? null, $raw);
        $headline = $body['data']['ads'][0]['lines'][0] ?? [];
        self::assertSame(['headline', 'fix'], [$headline['role'] ?? null, $headline['status'] ?? null], $raw);

        [$status, $body, $raw] = self::post(self::$keys['read'], ['all_text_ads' => true]);
        self::assertSame([200, 1, 0], [$status, $body['data']['summary']['ads'] ?? null, $body['data']['ads_not_checked'] ?? null], $raw);

        self::assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM 202_text_ads WHERE user_id = '
            . self::SETUP_USER . ' AND text_ad_id <> ' . self::$savedAd)->fetch_row()[0], 'nothing was written');
    }

    public function testTheLargestPasteIsAnsweredUnderTheUsualMemoryLimit(): void
    {
        self::requireScratch();
        $copy = '';
        while (strlen($copy) < \Prosper202\AdCopy\AdCopyCheck::MAX_COPY_BYTES - 3000) {
            $copy .= "---\n";
            for ($i = 0; $i < \Prosper202\AdCopy\AdCopyCheck::MAX_LINES_PER_AD; $i++) {
                $copy .= "H: Boot sale $i now ok\n";
            }
        }
        [$status, $body, $raw] = self::post(self::$keys['read'], ['copy' => $copy]);
        self::assertSame(200, $status, substr($raw, 0, 2000));
        self::assertSame(\Prosper202\AdCopy\AdCopyCheck::MAX_LINES, $body['data']['summary']['lines'] ?? null);
        self::assertGreaterThan(0, $body['data']['ads_not_checked'] ?? 0);
    }

    public function testTheLargestTableOfSmallCellsIsAnsweredUnderTheUsualMemoryLimit(): void
    {
        self::requireScratch();
        // As many rows as the 1 MiB request body holds once JSON writes each newline as \n.
        $rows = intdiv(1_048_576 - 200, 5);
        $copy = "Headline,Description\n" . str_repeat("a,b\n", $rows);
        [$status, $body, $raw] = self::post(self::$keys['read'], ['copy' => $copy, 'platforms' => ['google']]);
        self::assertSame(200, $status, substr($raw, 0, 2000));
        self::assertSame('table', $body['data']['format'] ?? null);
        self::assertSame(\Prosper202\AdCopy\AdCopyCheck::MAX_ADS, $body['data']['summary']['ads'] ?? null);
        self::assertSame($rows - \Prosper202\AdCopy\AdCopyCheck::MAX_ADS, $body['data']['ads_not_checked'] ?? null);
    }

    public function testRefusalsAreAnsweredBeforeTheCheck(): void
    {
        self::requireScratch();
        [$status, $body, $raw] = self::post(self::$keys['read'], ['copy' => 'H1: x', 'tone' => 'friendly']);
        self::assertSame(422, $status, $raw);
        self::assertArrayHasKey('tone', $body['field_errors'] ?? [], $raw);

        [$status, $body, $raw] = self::post(self::$keys['read'], ['text_ad_ids' => [self::$savedAd + 1000000]]);
        self::assertSame(422, $status, $raw);
        self::assertStringContainsString('is not one of yours', $body['field_errors']['text_ad_ids'] ?? '', $raw);

        // Nothing to stage or preview: either flag is refused, not ignored (CLAUDE.md #14).
        [$status, $body, $raw] = self::post(self::$keys['read'], ['copy' => 'H1: x'], '?staged=1');
        self::assertSame(422, $status, $raw);
        self::assertArrayHasKey('staged', $body['field_errors'] ?? [], $raw);
        [$status, , $raw] = self::post(self::$keys['read'], ['copy' => 'H1: x'], '?dry_run=1');
        self::assertSame(422, $status, $raw);

        [$status, , $raw] = self::post(self::$keys['other_area'], ['copy' => 'H1: x']);
        self::assertSame(403, $status, 'a key for another area: ' . $raw);

        [$status, , $raw] = self::post(self::$keys['no_setup'], ['copy' => 'H1: x']);
        self::assertSame(403, $status, 'a role without Setup: ' . $raw);
    }
}
