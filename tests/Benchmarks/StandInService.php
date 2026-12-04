<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

/**
 * tests/fixtures/benchmarks-service/router.php under `php -S` on a free
 * loopback port, with its own SQLite file and request log.
 */
final class StandInService
{
    /** @var resource|null */
    private $process = null;
    private string $dir;
    private int $port;

    /** @param array<string, string> $env */
    public static function start(array $env = []): self
    {
        $service = new self();
        $service->dir = sys_get_temp_dir() . '/p202-benchmarks-standin-' . bin2hex(random_bytes(6));
        if (!mkdir($service->dir, 0700)) {
            throw new \RuntimeException('could not make ' . $service->dir);
        }
        $service->port = self::freePort();
        $service->launch($env);

        return $service;
    }

    /**
     * The same stand-in, with the rows it holds, its request log and its
     * port, started again under $env.
     *
     * @param array<string, string> $env
     */
    public function restart(array $env): void
    {
        $this->terminate();
        $this->launch($env);
    }

    /** @param array<string, string> $env */
    private function launch(array $env): void
    {
        $router = dirname(__DIR__) . '/fixtures/benchmarks-service/router.php';
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, $router],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $this->dir . '/server.log', 'a']],
            $pipes,
            null,
            ['BENCHMARKS_STANDIN_DB' => $this->dir . '/rows.sqlite', 'BENCHMARKS_STANDIN_LOG' => $this->dir . '/requests.log'] + $env + getenv()
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('could not start the stand-in');
        }
        $this->process = $process;
        $until = microtime(true) + 5;
        while (microtime(true) < $until) {
            $socket = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.2);
            if (is_resource($socket)) {
                fclose($socket);

                return;
            }
            usleep(50000);
        }
        throw new \RuntimeException('the stand-in did not start: ' . (string) @file_get_contents($this->dir . '/server.log'));
    }

    private function terminate(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->process = null;
    }

    public function url(): string
    {
        return 'http://127.0.0.1:' . $this->port . '/api/v3/benchmarks';
    }

    /** @return list<array{path: string, body: string}> */
    public function requests(): array
    {
        $file = $this->dir . '/requests.log';
        if (!is_file($file)) {
            return [];
        }
        $out = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $out[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        }

        return $out;
    }

    public function sqlite(): \PDO
    {
        return new \PDO('sqlite:' . $this->dir . '/rows.sqlite');
    }

    public function stop(): void
    {
        $this->terminate();
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    /** A loopback port nothing listens on. */
    public static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            throw new \RuntimeException('no free port: ' . $errstr);
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
