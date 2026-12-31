<?php

declare(strict_types=1);

namespace Tests\Preflight;

use PHPUnit\Framework\TestCase;
use Tests\Support\ScratchDir;

/**
 * 202-config/preflight.php and the installer's server check, served by a real
 * web server from a copy of the code, before setup, after setup and once an
 * account exists.
 *
 * @group integration
 */
final class PreflightServedIntegrationTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private string $dir = '';
    private string $database = '';
    private ?\mysqli $db = null;
    /** @var resource|null */
    private $server = null;
    private string $base = '';

    protected function setUp(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            self::markTestSkipped('No test database configured (set P202_TEST_DB_HOST).');
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $this->db = new \mysqli(
            $host,
            (string) getenv('P202_TEST_DB_USER'),
            (string) getenv('P202_TEST_DB_PASS'),
            '',
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $this->database = 'p202_it_preflight_' . bin2hex(random_bytes(4));
        $this->db->query("CREATE DATABASE `{$this->database}`");

        $dir = sys_get_temp_dir() . '/p202-preflight-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir . '/202-config/temp', 0755, true) && mkdir($dir . '/vendor'));
        $this->dir = $dir;
        foreach (new \DirectoryIterator(self::ROOT . '/202-config') as $entry) {
            if ($entry->isDot() || in_array($entry->getFilename(), ['geo', 'temp'], true)) {
                continue;
            }
            $copy = 'cp -R ' . escapeshellarg($entry->getPathname()) . ' ' . escapeshellarg($dir . '/202-config/');
            exec($copy, $out, $status);
            self::assertSame(0, $status);
        }
        // The classes are the copy's, so nothing here reads the checkout's configuration.
        $autoload = "<?php require_once __DIR__ . '/../202-config/Setup/preflight-autoload.php';\n";
        file_put_contents($dir . '/vendor/autoload.php', $autoload);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $null = ['file', '/dev/null', 'w'];
        $command = [PHP_BINARY, '-d', 'opcache.enable=0', '-S', $address, '-t', $dir];
        $this->server = proc_open($command, [['file', '/dev/null', 'r'], $null, $null], $pipes) ?: null;
        for ($i = 0; $i < 50 && !($up = @stream_socket_client('tcp://' . $address)); $i++) {
            usleep(100000);
        }
        self::assertNotFalse($up ?? false, 'the server started');
        $this->base = 'http://' . $address . '/202-config/';
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if ($this->db !== null && $this->database !== '') {
            $this->db->query("DROP DATABASE IF EXISTS `{$this->database}`");
        }
        ScratchDir::remove($this->dir);
    }

    private function configure(string $password): void
    {
        $sample = (string) file_get_contents(self::ROOT . '/202-config-sample.php');
        $host = getenv('P202_TEST_DB_HOST') . ':' . (getenv('P202_TEST_DB_PORT') ?: 3306);
        // requirements.php asks the vendor for the hosting partners; a proxy nobody runs keeps that off the network.
        $strict = 'declare(strict_types=1);';
        $proxy = "define('P202_EGRESS_PROXY', 'http://127.0.0.1:1');";
        $sample = str_replace($strict, $strict . "\n" . $proxy, $sample, $defined);
        self::assertSame(1, $defined);
        file_put_contents($this->dir . '/202-config.php', strtr($sample, [
            'putyourdbnamehere' => $this->database,
            'usernamehere' => (string) getenv('P202_TEST_DB_USER'),
            'yourpasswordhere' => $password,
            'localhosthere' => $host,
            'localhostreplica' => $host,
            'localhostmemcache' => '127.0.0.1',
        ]));
    }

    /** @return array{int, string} */
    private function get(string $page): array
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 60]]);
        $body = file_get_contents($this->base . $page, false, $context);
        self::assertIsString($body);
        self::assertSame(1, preg_match('~^HTTP/\S+ (\d+)~', $http_response_header[0], $m));

        return [(int) $m[1], $body];
    }

    public function testTheReportIsServedUntilAnAccountExists(): void
    {
        [$status, $body] = $this->get('preflight.php');
        $report = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(503, $status, 'a report that is not ready is not a 200');
        self::assertSame('incomplete', $report['verdict']);
        self::assertSame('not_run', array_column($report['checks'], 'status', 'id')['database_version']);

        $this->configure((string) getenv('P202_TEST_DB_PASS'));
        [$status, $body] = $this->get('preflight.php');
        $report = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(503, $status);
        $statuses = array_column($report['checks'], 'status', 'id');
        self::assertContains($statuses['database_version'], ['pass', 'warn']);
        self::assertSame('pass', $statuses['writable_directories']);
        self::assertSame('not_run', $statuses['domain_ownership'], 'the page asks no private address');
        self::assertStringNotContainsString((string) getenv('P202_TEST_DB_PASS'), str_replace($this->dir, '', $body));

        [$status, $page] = $this->get('requirements.php');
        self::assertSame(200, $status);
        self::assertStringContainsString('id="202_lb_install_btn"', $page, 'nothing that failed stops the install');
        self::assertStringNotContainsString('Your server is ready', $page, 'a check it needs did not run');
        self::assertStringContainsString('a check this install needs could not run', $page);
        self::assertStringContainsString('Visit Official Hosting Partners', $page, 'the vendor was not asked');
        foreach ($report['checks'] as $check) {
            $label = htmlspecialchars($check['label'], ENT_QUOTES);
            self::assertStringContainsString('<td>' . $label, $page, $check['id']);
        }

        self::assertNotNull($this->db);
        $this->db->select_db($this->database);
        $this->db->query('CREATE TABLE `202_users` (`user_id` int NOT NULL, `user_name` varchar(50) NOT NULL)');
        $this->db->query("INSERT INTO `202_users` VALUES (1, 'admin')");
        [$status, $body] = $this->get('preflight.php');
        self::assertSame(403, $status);
        self::assertSame(['error'], array_keys(json_decode($body, true, 16, JSON_THROW_ON_ERROR)));
    }

    public function testADatabaseThatRefusesIsNotAskedForMore(): void
    {
        $this->configure('not-the-password');
        [$status, $body] = $this->get('preflight.php');
        self::assertSame(403, $status);
        self::assertStringNotContainsString('not-the-password', $body);
    }
}
