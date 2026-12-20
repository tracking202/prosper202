<?php

declare(strict_types=1);

namespace Tests\Lock;

/**
 * Holders of a lock in child processes (fixtures/lock-runner.php), as the
 * cron's runs and a Settings click are. The using test calls
 * stopRunners() from its tearDown().
 */
trait LockRunners
{
    /** @var list<array{0: resource, 1: array<int, resource>}> */
    private array $runners = [];

    /**
     * A runner started now; its stdin stays open, which keeps a holding one holding.
     *
     * @param 'file'|'geoip' $kind
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function startRunner(string $kind, string $path, string $then = 'hold', ?string $go = null): array
    {
        $cmd = [PHP_BINARY, __DIR__ . '/fixtures/lock-runner.php', $kind, $path, $then];
        if ($go !== null) {
            $cmd[] = $go;
        }
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        $child = [$proc, $pipes];
        $this->runners[] = $child;

        return $child;
    }

    /**
     * The runner's next line, within ten seconds: a runner that waits for the
     * lock instead of being turned away says nothing, and fails here.
     *
     * @param array{0: resource, 1: array<int, resource>} $child
     */
    private static function said(array $child): string
    {
        $read = [$child[1][1]];
        $none = [];
        $ready = stream_select($read, $none, $none, 10);
        self::assertSame(1, $ready, 'the runner answers at once, without waiting for the lock');
        $line = fgets($child[1][1]);

        return $line === false ? 'nothing (' . stream_get_contents($child[1][2]) . ')' : rtrim($line);
    }

    /** @param array{0: resource, 1: array<int, resource>} $child */
    private static function stopRunner(array $child): void
    {
        fclose($child[1][0]);
        $deadline = microtime(true) + 10;
        while (proc_get_status($child[0])['running']) {
            self::assertLessThan($deadline, microtime(true), 'the runner ends once its stdin closes');
            usleep(10000);
        }
    }

    private function stopRunners(): void
    {
        foreach ($this->runners as [$proc, $pipes]) {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_terminate($proc, 9);
            proc_close($proc);
        }
        $this->runners = [];
    }
}
