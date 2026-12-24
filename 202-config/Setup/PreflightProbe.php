<?php

declare(strict_types=1);

namespace Prosper202\Setup;

use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookRefused;
use Prosper202\Http\CurlOptionRefused;
use Prosper202\Http\CurlOptions;
use Prosper202\Http\DnsLookupFailed;
use Prosper202\Http\EgressProxy;
use Prosper202\Notifications\PostbackSender;

/**
 * What Preflight asks this server. null is "could not tell", which the
 * report says; it is never turned into an answer here.
 *
 * On a web request the address checked is the request's own Host header, which
 * anyone may write before setup is finished. So only public addresses are
 * fetched and named there, for one file with a random name, and what came back
 * is not repeated. On the command line the operator names the address, and
 * their own network is allowed too.
 */
class PreflightProbe
{
    private const int FETCH_SECONDS = 5;
    private const int BODY_BYTES = 256;
    /** An operator's own networks; link-local and metadata addresses stay refused. */
    private const string OWN_NETWORKS = '127.0.0.0/8,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,100.64.0.0/10,'
        . '::1/128,fc00::/7';
    /** curl's errors for a certificate or handshake that is wrong at the other end. */
    private const array TLS_ERRORS = [35, 51, 58, 59, 60, 83];

    private readonly WebhookGuard $guard;

    /**
     * @param string $root the install directory
     * @param \mysqli|array{host: string, user: string, pass: string, name: string}|null $database
     */
    public function __construct(
        private readonly string $root,
        private readonly \mysqli|array|null $database,
        private readonly bool $operator = PHP_SAPI === 'cli',
    ) {
        $this->guard = new WebhookGuard(null, $operator ? self::OWN_NETWORKS : null);
    }

    public function now(): int
    {
        return time();
    }

    public function sapi(): string
    {
        return PHP_SAPI;
    }

    public function phpVersion(): string
    {
        return PHP_VERSION;
    }

    public function hasExtension(string $name): bool
    {
        return extension_loaded($name);
    }

    /** Bytes, negative for no limit. */
    public function memoryLimit(): ?int
    {
        $set = ini_get('memory_limit');

        return $set === false || $set === '' ? null : ini_parse_quantity($set);
    }

    public function isRoot(): ?bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return false;
        }

        return function_exists('posix_geteuid') ? posix_geteuid() === 0 : null;
    }

    public function user(): ?string
    {
        if (!function_exists('posix_geteuid') || !function_exists('posix_getpwuid')) {
            return null;
        }
        $entry = posix_getpwuid(posix_geteuid());

        return is_array($entry) ? $entry['name'] : (string) posix_geteuid();
    }

    /** @return array{info: ?string, error: ?string, partitioning: ?bool}|null null when no database is named */
    public function database(): ?array
    {
        if ($this->database === null) {
            return null;
        }
        $failed = static fn (string $why): array => ['info' => null, 'error' => $why, 'partitioning' => null];
        $db = $this->database;
        if (is_array($db)) {
            if (!function_exists('mysqli_connect')) {
                return $failed('PHP has no mysqli extension');
            }
            mysqli_report(MYSQLI_REPORT_OFF);
            $connection = mysqli_init();
            if ($connection === false) {
                return $failed('mysqli could not be started');
            }
            $connection->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
            // No database is selected: setup creates one that does not exist yet.
            if (!@$connection->real_connect($db['host'], $db['user'], $db['pass'])) {
                return $failed((string) mysqli_connect_error());
            }
            $db = $connection;
        }
        $info = (string) $db->server_info;

        return ['info' => $info, 'error' => null, 'partitioning' => $this->partitions($db, $info)];
    }

    /** MySQL 8 always partitions InnoDB tables; MariaDB does it in a plugin that can be switched off. */
    private function partitions(\mysqli $db, string $info): ?bool
    {
        if (stripos($info, 'mariadb') === false) {
            return true;
        }
        try {
            $result = $db->query("SELECT PLUGIN_STATUS FROM information_schema.PLUGINS
                WHERE PLUGIN_NAME = 'partition'");
        } catch (\mysqli_sql_exception) {
            return null;
        }
        if (!$result instanceof \mysqli_result) {
            return null;
        }
        $row = $result->fetch_row();
        $result->free();

        return is_array($row) && $row[0] === 'ACTIVE';
    }

    public function isConfigured(): bool
    {
        return is_file($this->root . '/202-config.php');
    }

    public function hasDependencies(): bool
    {
        return is_file($this->root . '/vendor/autoload.php');
    }

    public function isWritable(string $path): bool
    {
        return is_dir($this->root . '/' . $path) && is_writable($this->root . '/' . $path);
    }

    public function freeDisk(): ?int
    {
        $free = function_exists('disk_free_space') ? @disk_free_space($this->root) : false;

        return $free === false ? null : (int) $free;
    }

    /** What this process may use: a container's limit where there is one, else the machine's memory. */
    public function serverMemory(): ?int
    {
        $info = @file_get_contents('/proc/meminfo');
        if (!is_string($info) || preg_match('/^MemTotal:\s+(\d+) kB/m', $info, $m) !== 1) {
            return null;
        }
        $total = (int) $m[1] * 1024;
        foreach (['/sys/fs/cgroup/memory.max', '/sys/fs/cgroup/memory/memory.limit_in_bytes'] as $file) {
            $limit = trim((string) @file_get_contents($file));
            if (ctype_digit($limit)) {
                $total = min($total, (int) $limit);
            }
        }

        return $total;
    }

    /** @return array{addresses: list<string>, error: ?string} error when the lookup did not finish */
    public function addresses(string $host): array
    {
        try {
            $found = WebhookGuard::systemResolve($host, (float) self::FETCH_SECONDS);
        } catch (DnsLookupFailed $e) {
            return ['addresses' => [], 'error' => 'The lookup did not finish: ' . $e->getMessage()];
        }
        if (!$this->operator) {
            $found = array_map(
                fn (string $a): string => $this->guard->refusal($a) === null ? $a : 'an address that is not public',
                $found
            );
        }

        return ['addresses' => array_values(array_unique($found)), 'error' => null];
    }

    /**
     * Write a file here and ask $url for it.
     *
     * @return array{served: ?bool, message: string, tls_error: ?string, certificate_expires: ?int} served is null
     *     when the question could not be asked
     */
    public function fetchProof(string $url): array
    {
        $unasked = static fn (string $why, ?string $tls = null): array
            => ['served' => null, 'message' => $why, 'tls_error' => $tls, 'certificate_expires' => null];
        if (!function_exists('curl_init')) {
            return $unasked('PHP has no curl extension.');
        }
        $name = 'p202-preflight-' . bin2hex(random_bytes(16)) . '.txt';
        $proof = bin2hex(random_bytes(16));
        $file = null;
        foreach (['.well-known/', ''] as $directory) {
            // 'x': a file somebody else put there is never written over.
            $handle = @fopen($this->root . '/' . $directory . $name, 'x');
            if ($handle === false) {
                continue;
            }
            $file = $directory . $name;
            // The web server reads it as another user, whatever this one's umask.
            $written = fwrite($handle, $proof) === strlen($proof) && chmod($this->root . '/' . $file, 0644);
            if (!fclose($handle) || !$written) {
                @unlink($this->root . '/' . $file);

                return $unasked('The file to ask for could not be written.');
            }
            break;
        }

        try {
            // With no file to find, the request still reads the certificate.
            $target = rtrim($url, '/') . '/' . ($file ?? '.well-known/' . $name);
            $proxy = EgressProxy::configured();
            $checked = $this->guard->checkPostback($target, microtime(true) + self::FETCH_SECONDS);
            $answer = self::get(PostbackSender::curlOptions($checked, self::FETCH_SECONDS, $proxy));
        } catch (WebhookRefused | CurlOptionRefused | \UnexpectedValueException $e) {
            return $unasked('The address was not asked: '
                . str_replace(' Postbacks are only sent to public addresses.', '', $e->getMessage()));
        } finally {
            if ($file !== null) {
                @unlink($this->root . '/' . $file);
            }
        }

        if ($answer['errno'] !== 0) {
            $tls = in_array($answer['errno'], self::TLS_ERRORS, true);

            return $unasked(
                $tls ? 'The HTTPS connection was refused, so the file was not asked for.'
                    : 'This server could not reach the address (' . $answer['error'] . '). Some networks do not let a'
                        . ' server reach its own public address; open it in a browser to see whether it answers.',
                $tls ? 'The certificate or HTTPS setup is wrong: ' . $answer['error'] : null
            );
        }
        if ($file === null) {
            return ['certificate_expires' => $answer['expires']]
                + $unasked('The file to ask for could not be written: ' . ($this->user() ?? 'this user')
                    . ' may not write to the install directory or its .well-known directory.');
        }
        $served = $answer['status'] === 200 && trim($answer['body']) === $proof;

        return [
            'served' => $served,
            'message' => $served ? '' : 'The address answered HTTP ' . $answer['status'] . ' for a file written in this'
                . ' directory. It points at another server or another directory, redirects, or the web server'
                . ' refuses the file.',
            'tls_error' => null,
            'certificate_expires' => $answer['expires'],
        ];
    }

    /**
     * @param array<int, mixed> $options PostbackSender's; none of them is replaced here but the user agent
     * @return array{errno: int, error: string, status: int, body: string, expires: ?int}
     */
    private static function get(array $options): array
    {
        $body = '';
        $ch = curl_init();
        if ($ch === false) {
            throw new \UnexpectedValueException('curl could not be started');
        }
        $options[CURLOPT_USERAGENT] = 'Prosper202 preflight';
        $options[CURLOPT_CERTINFO] = true;
        $options[CURLOPT_WRITEFUNCTION] = static function (\CurlHandle $handle, string $chunk) use (&$body): int {
            $body .= substr($chunk, 0, max(0, self::BODY_BYTES - strlen($body)));

            return strlen($body) >= self::BODY_BYTES ? 0 : strlen($chunk);
        };
        CurlOptions::set($ch, $options);
        curl_exec($ch);
        $errno = curl_errno($ch);
        $certificates = curl_getinfo($ch, CURLINFO_CERTINFO);
        $expires = is_array($certificates) ? strtotime((string) ($certificates[0]['Expire date'] ?? '')) : false;

        return [
            // A body longer than the file stops the transfer; the answer is still an answer.
            'errno' => $errno === CURLE_WRITE_ERROR ? 0 : $errno,
            'error' => curl_error($ch),
            'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'body' => $body,
            'expires' => $expires === false ? null : $expires,
        ];
    }

    /** @return array{allowed: ?bool, message: string} */
    public function crontab(): array
    {
        $line = 'Add the line setup shows at the end, or use your host\'s cron panel.';
        if (!$this->operator) {
            return ['allowed' => null, 'message' => 'A web page cannot see the server\'s cron. ' . $line];
        }
        if (!function_exists('proc_open')) {
            $why = 'PHP may not start programs here (proc_open is disabled). ';
            return ['allowed' => null, 'message' => $why . $line];
        }
        $process = @proc_open(['crontab', '-l'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return ['allowed' => null, 'message' => 'There is no crontab command here. Use your host\'s cron panel,'
                . ' a systemd timer or AutoCron.'];
        }
        // The jobs already there are not read into the report.
        stream_get_contents($pipes[1]);
        $error = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        // "no crontab for <user>" is an empty one, which may be written.
        $allowed = $status === 0 || str_starts_with($error, 'no crontab for');

        return ['allowed' => $allowed, 'message' => $allowed
            ? 'Whether the cron service is running was not checked.'
            : 'crontab said: ' . $error . '. Ask your host to allow it, or use AutoCron.'];
    }
}
