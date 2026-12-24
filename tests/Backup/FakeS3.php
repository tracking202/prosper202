<?php

declare(strict_types=1);

namespace Tests\Backup;

/** Runs tests/fixtures/backup/fake_s3.py, a stand-in for S3 on 127.0.0.1. */
final class FakeS3
{
    public const BUCKET = 'test-backups';
    public const ACCESS = 'TESTACCESSKEY';
    public const SECRET = 'test/secret+key';
    public const REGION = 'test-1';

    /** @param resource $process */
    private function __construct(private $process, public readonly string $endpoint, public readonly string $caFile)
    {
    }

    /** Null when this machine cannot run it. */
    public static function start(string $dir): ?self
    {
        $script = dirname(__DIR__) . '/fixtures/backup/fake_s3.py';
        $process = proc_open(
            ['python3', '-I', $script, '--tls-dir', $dir, '--bucket', self::BUCKET, '--access', self::ACCESS,
                '--secret', self::SECRET, '--region', self::REGION],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $dir . '/s3.log', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            return null;
        }
        $line = fgets($pipes[1]);
        if ($line === false || preg_match('/^READY (\d+)$/', trim($line), $m) !== 1) {
            proc_close($process);

            return null;
        }

        return new self($process, 'https://127.0.0.1:' . $m[1], $dir . '/cert.pem');
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
    }

    /** @return array{objects: array<string, int>, uploads: int, requests: list<string>} */
    public function state(): array
    {
        return json_decode($this->call('GET', '/control/state'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function object(string $key): string
    {
        return $this->call('GET', '/control/object?key=' . rawurlencode($key));
    }

    /** @param array<string, mixed> $failure as the script's header says */
    public function fail(array $failure): void
    {
        $this->call('POST', '/control/fail', json_encode($failure + ['times' => 1], JSON_THROW_ON_ERROR));
    }

    private function call(string $method, string $path, string $body = ''): string
    {
        $answer = file_get_contents($this->endpoint . $path, false, stream_context_create([
            'http' => [
                'method' => $method,
                'header' => 'Content-Type: application/json',
                'content' => $body,
                'timeout' => 10,
            ],
            'ssl' => ['cafile' => $this->caFile],
        ]));
        if ($answer === false) {
            throw new \RuntimeException('The stand-in for S3 did not answer.');
        }

        return $answer;
    }
}
