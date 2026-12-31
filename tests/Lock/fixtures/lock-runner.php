<?php

/**
 * A holder of a FileLock, for FileLockTest and RefreshLockTest:
 * `php lock-runner.php <file|geoip> <lock path> <hold|spawn> [<go file>]`.
 *
 * `file` takes FileLock::take(), `geoip` GeoIpRefresh::takeLock(). Waits for
 * the go file when one is named (so several runners take the lock in the same
 * instant), takes the lock and prints `ran`, `busy` or `failed: <message>`.
 * Holding it, `hold` keeps it until its stdin closes; `spawn` starts a process
 * that outlives it and is killed at once, so no destructor releases the lock:
 * only close-on-exec keeps the process it started from holding it.
 */

declare(strict_types=1);

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Prosper202\GeoIp\GeoIpRefresh;
use Prosper202\Lock\FileLock;

$kind = (string) ($argv[1] ?? 'file');
$path = (string) ($argv[2] ?? '');
$then = (string) ($argv[3] ?? 'hold');
$go = $argv[4] ?? null;

if ($go !== null) {
    $deadline = microtime(true) + 10;
    while (!file_exists($go)) {
        if (microtime(true) > $deadline) {
            echo "no go\n";
            exit(4);
        }
        usleep(500);
    }
}

try {
    $lock = $kind === 'geoip' ? GeoIpRefresh::takeLock($path) : FileLock::take($path);
} catch (\RuntimeException $e) {
    echo 'failed: ', $e->getMessage(), "\n";
    exit(3);
}
if ($lock === null) {
    echo "busy\n";
    exit(0);
}
echo "ran\n";

if ($then === 'spawn') {
    $child = proc_open(['sleep', '10'], [], $pipes);
    if ($child === false) {
        echo "could not spawn\n";
        exit(5);
    }
    echo "spawned\n";
    posix_kill(getmypid(), 9); // SIGKILL, defined only with pcntl
    exit(6);
}
stream_get_contents(STDIN);
