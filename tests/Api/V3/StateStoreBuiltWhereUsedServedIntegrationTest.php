<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use PHPUnit\Framework\TestCase;
use Tests\Support\ScratchDir;

/**
 * The API state store is built by the routes that use it, not before
 * routing. Building one reads the install's id from 202_deployment_secrets
 * (InstallId), so api/v3/index.php made that read on every authenticated
 * request, and a failure of it answered 500 for routes that keep no state.
 *
 * Served by `php -S` over the scratch database the served tree's
 * 202-config.php names, with the stored id made unreadable: a read of it
 * throws, so a 200 is a request that made none.
 *
 * @group integration
 */
final class StateStoreBuiltWhereUsedServedIntegrationTest extends TestCase
{
    /** tests/live/guard.sh's P202_SCRATCH_RE: a name that reads as disposable. */
    private const SCRATCH_RE
        = '/(^|[_-])(test|tests|scratch|tmp|temp|ci|eval|evals|fixture|sandbox|w[0-9]+|probe|check)([_-]|$)/';

    private static ?\mysqli $server = null;
    private static string $name = '';
    /** @var resource|null */
    private static $php = null;
    private static string $base = '';
    private static string $tmp = '';
    private static string $key = '';

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        $root = dirname(__DIR__, 3);
        if ($host === false || $host === '' || !is_file($root . '/202-config.php')) {
            return;
        }
        self::$name = (string) (getenv('P202_TEST_DB_NAME') ?: 'p202_integration_test');
        if (preg_match(self::SCRATCH_RE, self::$name) !== 1) {
            return;
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        self::$server = new \mysqli(
            $host,
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            '',
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::$server->query('DROP DATABASE IF EXISTS `' . self::$name . '`');
        self::$server->query('CREATE DATABASE `' . self::$name . '`');
        self::$key = self::install();

        self::$tmp = sys_get_temp_dir() . '/p202-store-where-used-' . bin2hex(random_bytes(6));
        mkdir(self::$tmp, 0700);
        $env = getenv();
        unset($env['P202_SERVER_STATE_DIR']);
        $env['TMPDIR'] = self::$tmp;
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $socket = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($socket, strrpos($socket, ':') + 1);
        fclose($probe);
        self::$php = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$tmp . '/server.log',
                '-S', "127.0.0.1:$port", '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $env
        );
        for ($i = 0; $i < 50; $i++) {
            $up = @fsockopen('127.0.0.1', $port);
            if ($up !== false) {
                fclose($up);
                break;
            }
            usleep(100000);
        }
        self::$base = "http://127.0.0.1:$port";
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$php)) {
            proc_terminate(self::$php);
            proc_close(self::$php);
        }
        self::$php = null;
        ScratchDir::remove(self::$tmp);
        self::$server?->close();
        self::$server = null;
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            self::markTestSkipped('No scratch test database and served config (P202_TEST_DB_HOST, 202-config.php).');
        }
    }

    /** Install into the scratch database: the API key of its first account. */
    private static function install(): string
    {
        $proc = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/install-runner.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            getenv()
        );
        self::assertIsResource($proc);
        $key = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), "the install failed: $err");

        return $key;
    }

    /** The status of $method $path, with an Idempotency-Key when one is given. */
    private static function statusOf(string $method, string $path, ?string $body = null, ?string $idempotencyKey = null): int
    {
        $ch = curl_init(self::$base . '/api/v3' . $path);
        $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . self::$key];
        if ($idempotencyKey !== null) {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*', CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return $status;
    }

    private static function setInstallId(string $value): void
    {
        $stmt = self::$server->prepare('UPDATE `' . self::$name . '`.`202_deployment_secrets`'
            . " SET secret_value = ? WHERE secret_name = 'install_id'");
        $stmt->bind_param('s', $value);
        $stmt->execute();
        self::assertSame(1, $stmt->affected_rows, 'the installer stored an install id');
        $stmt->close();
    }

    public function testARouteThatKeepsNoStateMakesNoReadOfTheInstallId(): void
    {
        $id = (string) self::$server->query('SELECT secret_value FROM `' . self::$name . '`.`202_deployment_secrets`'
            . " WHERE secret_name = 'install_id'")->fetch_row()[0];
        self::assertSame(200, self::statusOf('GET', '/campaigns'), 'served, with the id as installed');

        // Not 64 hex characters: InstallId throws on reading it.
        self::setInstallId('unreadable');
        try {
            $log = static fn (): string => "\nserver log:\n" . (string) @file_get_contents(self::$tmp . '/server.log');
            self::assertSame(200, self::statusOf('GET', '/campaigns'), 'a plain GET reads no install id' . $log());
            self::assertSame(200, self::statusOf('GET', '/aff-networks'), 'nor another' . $log());

            // The routes that use the store still build it, and refuse.
            self::assertSame(500, self::statusOf('POST', '/aff-networks', '{"aff_network_name":"Key sent"}', 'where-used-1'), 'a create with an Idempotency-Key');
            self::assertSame(500, self::statusOf('GET', '/staged-changes'), 'the staged changes');
            self::assertSame(500, self::statusOf('GET', '/sync/jobs/0123456789abcdef0123456789abcdef'), 'a rate-limited route');
        } finally {
            self::setInstallId($id);
        }
        self::assertSame(200, self::statusOf('GET', '/staged-changes'), 'and answer once the id reads again');
    }
}
