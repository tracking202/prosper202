<?php

declare(strict_types=1);

// PHPUnit's bootstrap (phpunit.xml, phpunit.ci.xml).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../vendor/autoload.php';

// First: it starts PHPUnit again, under the environment the run needs.
require_once __DIR__ . '/Support/OfflineRun.php';
Tests\Support\OfflineRun::begin();
// An extension of both configurations; an install without dev packages does not autoload it.
require_once __DIR__ . '/Support/KeptMemory.php';

// A state store built without a database name refuses (0Q1C), and most tests
// connect without one: unless the run names a directory, this process has
// its own, removed when it ends.
if (getenv('P202_SERVER_STATE_DIR') === false) {
    $p202TestStateDir = sys_get_temp_dir() . '/p202-phpunit-state-' . getmypid() . '-' . bin2hex(random_bytes(4));
    putenv('P202_SERVER_STATE_DIR=' . $p202TestStateDir);
    register_shutdown_function(static fn () => \Tests\Support\ScratchDir::remove($p202TestStateDir));
}
