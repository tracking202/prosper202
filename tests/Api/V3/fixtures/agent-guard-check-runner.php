<?php

/**
 * One POST /agent-guard/check on a connection of its own, started once the
 * barrier lock is free: AgentGuardIntegrationTest starts two of these
 * holding the barrier, lets it go, and reads both answers.
 *
 * argv: <user id> <now ms> <barrier lock name> <payload JSON>
 * Prints the answer's data as JSON, or `failed: ...`.
 *
 * env: P202_TEST_DB_HOST/PORT/USER/PASS/NAME
 */

declare(strict_types=1);

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

[, $userId, $nowMs, $barrier, $payload] = $argv + [null, '0', '0', '', '{}'];

require __DIR__ . '/../../../../vendor/autoload.php';

mysqli_report(MYSQLI_REPORT_STRICT);
$db = new mysqli(
    (string) getenv('P202_TEST_DB_HOST'),
    (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
    (string) (getenv('P202_TEST_DB_PASS') ?: ''),
    (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
);
$db->query("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");

try {
    $got = $db->query('SELECT GET_LOCK(' . "'" . $db->real_escape_string($barrier) . "'" . ', 20)')->fetch_row()[0];
    if ((string) $got !== '1') {
        throw new RuntimeException('the barrier was never let go');
    }
    $db->query('DO RELEASE_LOCK(' . "'" . $db->real_escape_string($barrier) . "'" . ')');
    $clock = static fn (): int => (int) $nowMs;
    $gate = new \Api\V3\Support\AgentGuardGate(
        $db,
        '',
        (int) $userId,
        true,
        static fn (int $account, string $currency, array $args): array => [null, 'not read here'],
        $clock,
        15,
    );
    $api = new \Api\V3\Controllers\AgentGuardController($db, (int) $userId, $gate, 'signed in as user ' . $userId, $clock);
    echo json_encode($api->check(json_decode($payload, true, 512, JSON_THROW_ON_ERROR))['data'], JSON_THROW_ON_ERROR), "\n";
} catch (\Throwable $e) {
    echo 'failed: ', $e::class, ': ', $e->getMessage(), "\n";
}
