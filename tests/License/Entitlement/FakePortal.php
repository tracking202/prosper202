<?php

declare(strict_types=1);

namespace Tests\License\Entitlement;

use Tests\Support\ScratchDir;

/**
 * tests/fixtures/licence/fake_portal.py, my.tracking202.com's licence
 * endpoints and a hosting partner's, over real TLS on 127.0.0.1, answering what the test signs. Null
 * when python3 or the openssl CLI is missing.
 */
final class FakePortal
{
    public const string KEY = 'fake-portal-key-0123456789abcdef';

    public string $origin = '';
    public string $caFile = '';

    /** @param resource|null $process */
    private function __construct(private readonly string $dir, private $process = null)
    {
    }

    public static function start(): ?self
    {
        foreach (['python3', 'openssl'] as $bin) {
            if (trim((string) shell_exec('command -v ' . $bin . ' 2>/dev/null')) === '') {
                return null;
            }
        }
        $dir = sys_get_temp_dir() . '/p202-licence-portal-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0700) || !mkdir($dir . '/tls', 0700)) {
            throw new \RuntimeException('could not create ' . $dir);
        }
        $portal = new self($dir);
        $process = proc_open(
            ['python3', dirname(__DIR__, 2) . '/fixtures/licence/fake_portal.py', '--tls-dir', $dir . '/tls',
                '--serve-dir', $dir, '--key', self::KEY],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $dir . '/stderr.log', 'w']],
            $pipes
        );
        $line = is_resource($process) ? (string) fgets($pipes[1]) : '';
        if (!is_resource($process) || !str_starts_with($line, 'READY ')) {
            throw new \RuntimeException('the fake portal did not start: ' . $line . @file_get_contents($dir . '/stderr.log'));
        }
        $portal->process = $process;
        // PHPUnit skips tearDownAfterClass() when setUpBeforeClass() threw.
        register_shutdown_function($portal->stop(...));
        $portal->origin = 'https://127.0.0.1:' . (int) substr($line, 6);
        $portal->caFile = $dir . '/tls/cert.pem';

        return $portal;
    }

    public function stop(): void
    {
        if (!is_resource($this->process)) {
            return;
        }
        proc_terminate($this->process);
        proc_close($this->process);
        ScratchDir::remove($this->dir . '/tls');
        ScratchDir::remove($this->dir);
    }

    /** The licence the portal answers a good request with, and the documents it gives anyone. */
    public function issues(string $licence, ?string $revocations = null, ?int $renewAfter = null, string $as = 'issue'): void
    {
        $documents = ['key_document' => Vectors::lastingDocument(), 'revocations' => $revocations];
        $this->write($as, ['code' => 200, 'msg' => 'Entitlement issued', 'entitlement' => $licence] + $documents
            + ['renew_after' => $renewAfter ?? Vectors::claims($licence)['iat'] + 17 * Vectors::DAY]);
        $this->write('documents', ['code' => 200] + $documents);
    }

    /** As a hosting partner's service: the licence it gives for $held, and its list. */
    public function partnerIssues(string $licence, string $held, ?string $revocations = null): void
    {
        $documents = ['key_document' => Vectors::lastingDocument(), 'revocations' => $revocations];
        file_put_contents($this->dir . '/held.txt', $held);
        $this->write('renew', ['code' => 200, 'msg' => 'Entitlement issued', 'entitlement' => $licence] + $documents
            + ['renew_after' => Vectors::claims($licence)['iat'] + 18 * Vectors::DAY]);
        $this->write('partner-documents', ['code' => 200] + $documents);
    }

    /** The licence it mints when asked for one with reissue=1, at most once in 24 hours. */
    public function wouldReissue(string $licence): void
    {
        $this->issues($licence, as: 'reissue');
    }

    /** Every request answered $status with $body; null undoes it. */
    public function override(?int $status, string $body = ''): void
    {
        if ($status === null) {
            @unlink($this->dir . '/override.json');

            return;
        }
        $this->write('override', ['status' => $status, 'body' => $body]);
    }

    /** @return list<array{method: string, path: string, query: string, body: string, headers: string}> */
    public function requests(): array
    {
        $ch = curl_init($this->origin . '/control/requests');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CAINFO => $this->caFile, CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 10]);

        return json_decode((string) curl_exec($ch), true, 32, JSON_THROW_ON_ERROR)['requests'];
    }

    /** @param array<string, mixed> $answer */
    private function write(string $name, array $answer): void
    {
        file_put_contents($this->dir . '/' . $name . '.json', json_encode($answer, JSON_THROW_ON_ERROR));
    }
}
