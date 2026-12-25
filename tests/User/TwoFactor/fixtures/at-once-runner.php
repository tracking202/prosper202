<?php

declare(strict_types=1);

// One of several processes that act on one user's two-factor sign-in at the
// same moment: php at-once-runner.php <when> <check|enable|move|codes> <user> <code> <secret hex>

use Prosper202\Database\Connection;
use Prosper202\User\TwoFactor\TwoFactorRefused;
use Prosper202\User\TwoFactor\TwoFactorStore;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 4) . '/vendor/autoload.php';

[, $when, $act, $user, $code, $secret] = $argv;
$db = new mysqli(
    (string) getenv('P202_TEST_DB_HOST'),
    (string) getenv('P202_TEST_DB_USER'),
    (string) getenv('P202_TEST_DB_PASS'),
    (string) getenv('P202_TEST_DB_NAME'),
    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
);
$store = new TwoFactorStore(new Connection($db));
usleep((int) max(0, ((float) $when - microtime(true)) * 1_000_000));
if ($act === 'check') {
    echo $store->check((int) $user, $code, time())->name;
} else {
    try {
        match ($act) {
            'enable', 'move' => $store->enable((int) $user, (string) hex2bin($secret), $code, $act === 'move', (int) $user, time()),
            'codes' => $store->newRecoveryCodes((int) $user, time()),
        };
        echo 'done';
    } catch (TwoFactorRefused) {
        echo 'refused';
    } catch (Throwable $e) {
        echo 'failed: ', $e->getMessage();
    }
}
