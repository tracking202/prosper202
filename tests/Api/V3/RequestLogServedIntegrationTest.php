<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\DataSeeder;

/**
 * Through api/v3/index.php itself, served by `php -S` over the scratch
 * database: every answer carries its request's id, and a request that sent
 * one leaves one line in the server's log under it, wherever the dispatcher
 * answered it.
 *
 * @group integration
 */
final class RequestLogServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 3971;
    private const LINE = '/^\[[^\]]+\] (p202 api request .*)$/m';

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $log = '';
    private static string $state = '';
    private static string $key = '';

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
        self::user(self::USER);
        self::q('INSERT INTO 202_user_role (user_id, role_id) VALUES (' . self::USER . ', 1)');
        self::q('INSERT INTO 202_users_pref SET user_id = ' . self::USER);
        self::$key = bin2hex(random_bytes(32));
        self::q('INSERT INTO 202_api_keys (user_id, api_key, scope, created_at) VALUES (' . self::USER . ", '" . self::$key . "', 'read', " . time() . ')');

        self::$state = sys_get_temp_dir() . '/p202-served-state-' . bin2hex(random_bytes(6));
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
        foreach (['202_api_keys', '202_user_role', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    /**
     * One request: [status, the answer's id, the log lines it left].
     *
     * @param list<string> $headers
     * @return array{int, string, list<string>}
     */
    private function ask(string $method, string $path, array $headers, string $body = ''): array
    {
        self::requireScratch();
        file_put_contents(self::$log, '');
        $http_response_header = [];
        $answer = @file_get_contents(self::$base . $path, false, stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $body,
            'ignore_errors' => true,
            'timeout' => 30,
        ]]));
        self::assertNotFalse($answer, "$method $path was not answered\n" . (string) file_get_contents(self::$log));
        self::assertSame(1, preg_match('/^HTTP\/\S+ (\d{3})/', $http_response_header[0] ?? '', $m));
        $ids = [];
        foreach ($http_response_header as $header) {
            if (stripos($header, 'X-P202-Request-Id:') === 0) {
                $ids[] = trim(substr($header, strlen('X-P202-Request-Id:')));
            }
        }
        self::assertCount(1, $ids, "$method $path answers one id");
        // The line is written after the answer is sent.
        for ($i = 0; $i < 20; $i++) {
            usleep(25000);
            if (preg_match_all(self::LINE, (string) file_get_contents(self::$log), $lines) > 0) {
                break;
            }
        }

        return [(int) $m[1], $ids[0], $lines[1] ?? []];
    }

    /** @dataProvider answers */
    public function testTheAnswerAndOneLogLineCarryTheIdThatWasSent(string $method, string $path, bool $withKey, string $body, int $status, string $route): void
    {
        $headers = ['X-P202-Request-Id: agent-run.42', 'Content-Type: application/json'];
        if ($withKey) {
            $headers[] = 'Authorization: Bearer ' . self::$key;
        }
        [$answered, $id, $lines] = $this->ask($method, $path, $headers, $body);
        self::assertSame($status, $answered);
        self::assertSame('agent-run.42', $id);
        self::assertCount(1, $lines, implode("\n", $lines));
        $user = $withKey ? self::USER : 0;
        self::assertMatchesRegularExpression(
            '~^p202 api request id=agent-run\.42 method=' . $method . ' route=' . preg_quote($route, '~')
            . " status=$status user=" . $user . ' key=' . ($user > 0 ? 'apikey:[0-9a-f]+' : '-') . ' ms=\d+$~',
            $lines[0]
        );
        self::assertStringNotContainsString(self::$key, (string) file_get_contents(self::$log));
    }

    /** @return iterable<string, array{string, string, bool, string, int, string}> */
    public static function answers(): iterable
    {
        yield 'a read' => ['GET', '/api/v3/campaigns?limit=5&note=not-logged', true, '', 200, '/campaigns'];
        yield 'a record that is not there' => ['GET', '/api/v3/campaigns/987654', true, '', 404, '/campaigns/987654'];
        yield 'a write the key may not make' => ['POST', '/api/v3/campaigns', true, '{}', 403, '/campaigns'];
        yield 'no such route' => ['GET', '/api/v3/nothing-here', true, '', 404, '-'];
        yield 'no key' => ['GET', '/api/v3/clicks/12', false, '', 401, '/clicks/...'];
        yield 'before authentication' => ['GET', '/api/v3/system/health', false, '', 200, '/system/...'];
        yield 'a credential in the path' => ['GET', '/api/v3/offline-conversions/5f5e100abc', false, '', 404, '/offline-conversions/...'];
        yield 'a preflight' => ['OPTIONS', '/api/v3/campaigns', false, '', 204, '-'];
    }

    public function testAnUnusableIdIsReplacedInBoth(): void
    {
        [$status, $id, $lines] = $this->ask('GET', '/api/v3/campaigns', [
            'X-P202-Request-Id: agent-run status=200 user=1', 'Authorization: Bearer ' . self::$key,
        ]);
        self::assertSame(200, $status);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $id);
        self::assertCount(1, $lines);
        self::assertStringStartsWith("p202 api request id=$id method=GET ", $lines[0]);
    }

    public function testARequestThatSentNoneIsAnsweredWithOneAndNotLogged(): void
    {
        [$status, $id, $lines] = $this->ask('GET', '/api/v3/campaigns', ['Authorization: Bearer ' . self::$key]);
        self::assertSame(200, $status);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $id);
        self::assertSame([], $lines);
    }

    public function testAServerFailureIsLoggedUnderTheIdItAnswered(): void
    {
        self::requireScratch();
        self::q('RENAME TABLE 202_text_ads TO 202_text_ads_away');
        try {
            // No id was sent: the one made is all the caller has to quote.
            [$status, $id] = $this->ask('GET', '/api/v3/text-ads', ['Authorization: Bearer ' . self::$key]);
        } finally {
            self::q('RENAME TABLE 202_text_ads_away TO 202_text_ads');
        }
        self::assertGreaterThanOrEqual(500, $status);
        self::assertStringContainsString("API v3 answered 500 (request $id): ", (string) file_get_contents(self::$log));
    }
}
