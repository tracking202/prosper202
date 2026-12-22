<?php

declare(strict_types=1);

namespace Tests\Edge;

use Prosper202\Database\Connection;
use Prosper202\Edge\EdgeKeys;

/**
 * This tree served by `php -S` on the scratch database, with an edge key: the
 * click scripts and the API as a visitor and an edge reach them, over HTTP.
 * Each class owns the ids its rows are seeded under.
 */
trait EdgeServed
{
    use \Tests\Report\ScratchReportDatabase;

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $log = '';
    private static string $key = '';

    /** What user 1's setting, which every account answers to (PrivacySetting), was before the suite. */
    private static ?string $installPrivacy = null;

    /** @param list<string> $php options for the server's PHP */
    private static function serve(array $php = []): bool
    {
        $root = dirname(__DIR__, 2);
        if (!function_exists('_mysqli_query')) {
            // The real one: the trait below makes a stand-in where there is none.
            require_once $root . '/202-config/mysql-error-args.php';
            require_once $root . '/202-config/functions-shared.php';
        }
        if (!self::connectScratch()) {
            return false;
        }
        if (!is_file($root . '/202-config.php')) {
            self::$db = null; // no config for the served tree: skipped, as without a database

            return false;
        }
        self::$installPrivacy = self::one('SELECT user_pref_privacy FROM 202_users_pref WHERE user_id = 1');
        self::q("UPDATE 202_users_pref SET user_pref_privacy = 'disabled' WHERE user_id = 1");
        self::$key = (new EdgeKeys(new Connection(self::$db)))->issue(1, time())['key'];
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log, ...$php,
                '-S', "127.0.0.1:$port", '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            array_merge(getenv(), ['P202_TRUSTED_PROXIES' => '127.0.0.1/32'])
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

        return true;
    }

    private static function stopServing(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        if (self::$log !== '') {
            @unlink(self::$log);
        }
        if (self::$db !== null) {
            if (self::$installPrivacy !== null) {
                self::q("UPDATE 202_users_pref SET user_pref_privacy = '"
                    . self::$db->real_escape_string(self::$installPrivacy) . "' WHERE user_id = 1");
            }
            foreach (['202_edge_keys', '202_edge_clicks', '202_edge_state', '202_edge_refusals', '202_edge_config', '202_edge_config_changes'] as $table) {
                self::q("DELETE FROM $table");
            }
            self::q("DELETE FROM 202_deployment_secrets WHERE secret_name = 'edge_install_token'");
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 2) . '/202-config.php')) {
            self::markTestSkipped('No 202-config.php for the served tree (tests/run-integration-suites.sh writes one).');
        }
        self::requireScratch();
        if (self::$base === '') {
            self::fail('the click scripts could not be served');
        }
    }

    /**
     * @param list<string> $headers
     * @return array{int, string, string} status, headers, body
     */
    private static function request(string $method, string $path, array $headers = [], ?string $body = null): array
    {
        $ch = curl_init(self::$base . $path);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => [...$headers, 'Expect:'],
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $options);
        $out = (string) curl_exec($ch);
        $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), substr($out, 0, $size), substr($out, $size)];
    }

    /**
     * A batch as the edge sends it.
     *
     * @param list<mixed> $clicks
     * @return array{int, array<string, mixed>} status, body
     */
    private static function send(array $clicks, bool $gzip = true, ?string $key = null): array
    {
        $body = json_encode(['clicks' => $clicks], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [$status, , $answer] = self::request('POST', '/api/v3/edge/clicks', [
            'Authorization: Bearer ' . ($key ?? self::$key), 'Content-Type: application/json',
            ...($gzip ? ['Content-Encoding: gzip'] : []),
        ], $gzip ? (string) gzencode($body) : $body);

        return [$status, (array) json_decode($answer, true)];
    }

    /**
     * @param list<mixed> $clicks
     * @return list<string> each click's status
     */
    private static function statuses(array $clicks): array
    {
        [$status, $body] = self::send($clicks);
        self::assertArrayHasKey('data', $body, "HTTP $status " . json_encode($body) . self::serverLog());

        return array_column($body['data']['clicks'], 'status');
    }

    private static function serverLog(): string
    {
        return "\nthe end of the server log:\n" . substr((string) @file_get_contents(self::$log), -1500);
    }

    private static function one(string $sql): ?string
    {
        $row = self::requireScratch()->query($sql)->fetch_row();

        return $row === null || $row[0] === null ? null : (string) $row[0];
    }
}
