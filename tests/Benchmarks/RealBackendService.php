<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

final class RealBackendService
{
    private $process = null;
    private string $directory;
    private int $port;
    private string $php;
    private string $root;
    private array $environment;

    private function __construct()
    {
    }

    public static function start(): self
    {
        $service = new self();
        $root = realpath((string) getenv('P202_BENCHMARKS_BACKEND_ROOT'));
        $php = (string) getenv('P202_BENCHMARKS_BACKEND_PHP');
        if ($root === false || !is_file($root . '/vendor/autoload.php')) {
            throw new \RuntimeException(
                'P202_BENCHMARKS_BACKEND_ROOT must contain the backend checkout and Composer dependencies.'
            );
        }
        if ($php === '' || !is_executable($php)) {
            throw new \RuntimeException('P202_BENCHMARKS_BACKEND_PHP must name an executable PHP 5.6 or 7.0 binary.');
        }
        $service->root = $root;
        $service->php = $php;
        $service->directory = sys_get_temp_dir() . '/p202-benchmarks-backend-' . bin2hex(random_bytes(6));
        if (!mkdir($service->directory, 0700)) {
            throw new \RuntimeException('Could not create the backend fixture directory.');
        }
        try {
            $service->environment = [
                'P202_BENCHMARKS_BACKEND_ROOT' => $root,
                'P202_BENCHMARKS_FIXTURE_DIR' => $service->directory,
            ] + getenv();
            $fixture = dirname(__DIR__) . '/fixtures/benchmarks-real-backend';
            $service->write(
                'command.php',
                "<?php\nrequire " . var_export($fixture . '/bootstrap.php', true)
                    . ";\n\\Tests\\Benchmarks\\RealBackendFixture\\realBackendFixtureCommand(\$argv);\n"
            );
            $service->write(
                'server.php',
                "<?php\nrequire " . var_export($fixture . '/router.php', true)
                    . ";\n\\Tests\\Benchmarks\\RealBackendFixture\\realBackendServeRequest();\n"
            );
            $service->command('init');
            $service->port = self::freePort();
            $process = proc_open(
                [$service->php, '-S', '127.0.0.1:' . $service->port, $service->directory . '/server.php'],
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['file', '/dev/null', 'w'],
                    2 => ['file', $service->directory . '/server.log', 'a'],
                ],
                $pipes,
                $service->directory,
                $service->environment
            );
            if (!is_resource($process)) {
                throw new \RuntimeException('Could not start the real backend fixture.');
            }
            $service->process = $process;
            $until = microtime(true) + 5;
            while (microtime(true) < $until) {
                $socket = @fsockopen('127.0.0.1', $service->port, $errno, $error, 0.2);
                if (is_resource($socket)) {
                    fclose($socket);

                    return $service;
                }
                if (!proc_get_status($process)['running']) {
                    break;
                }
                usleep(50000);
            }
            throw new \RuntimeException('The backend fixture did not start: ' . $service->serverLog());
        } catch (\Throwable $error) {
            $service->stop();
            throw $error;
        }
    }

    public function url(): string
    {
        return 'http://127.0.0.1:' . $this->port . '/v3/benchmarks';
    }

    public function database(): \PDO
    {
        $database = new \PDO(
            'sqlite:' . $this->directory . '/backend.sqlite',
            null,
            null,
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );
        $database->exec('PRAGMA busy_timeout = 5000');

        return $database;
    }

    public function publish(string $wireBody): array
    {
        return $this->command('publish', $wireBody);
    }

    public function discardReplies(string $endpoint, int $count): void
    {
        if (!in_array($endpoint, ['contribute', 'delete'], true) || $count < 0) {
            throw new \InvalidArgumentException('Only contribution and deletion replies can be discarded.');
        }
        $this->write('discard-' . $endpoint, (string) $count);
    }

    public function requests(string $endpoint): array
    {
        $file = $this->directory . '/requests.jsonl';
        if (!is_file($file)) {
            return [];
        }
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            throw new \RuntimeException('Could not read the backend request log.');
        }
        $requests = [];
        foreach ($lines as $line) {
            $entry = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            if ($entry['path'] === '/v3/benchmarks/' . $endpoint) {
                $requests[] = $entry;
            }
        }

        return $requests;
    }

    public function serverLog(): string
    {
        $file = $this->directory . '/server.log';
        if (!is_file($file)) {
            return '';
        }
        $contents = file_get_contents($file);
        if ($contents === false) {
            throw new \RuntimeException('Could not read the backend server log.');
        }

        return $contents;
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->process = null;
        if (isset($this->directory) && is_dir($this->directory)) {
            foreach (glob($this->directory . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->directory);
        }
    }

    private function command(string ...$arguments): array
    {
        $process = proc_open(
            [$this->php, $this->directory . '/command.php', ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            $this->environment
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start a backend fixture command.');
        }
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        if ($output === false || $error === false) {
            throw new \RuntimeException('Could not read the backend fixture command output.');
        }
        if ($status !== 0) {
            throw new \RuntimeException('Backend fixture command failed (' . $status . '): ' . $error . $output);
        }
        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \RuntimeException('The backend fixture command did not return an object.');
        }

        return $decoded;
    }

    private function write(string $name, string $contents): void
    {
        if (file_put_contents($this->directory . '/' . $name, $contents, LOCK_EX) === false) {
            throw new \RuntimeException('Could not write the backend fixture file ' . $name . '.');
        }
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new \RuntimeException('Could not reserve a loopback port: ' . $error);
        }
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        if ($name === false) {
            throw new \RuntimeException('Could not read the reserved loopback address.');
        }

        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
