<?php

declare(strict_types=1);

// Runs the PHP guard on cases read from stdin as JSON, in a process of its
// own so GuardEngineParityTest can run it with opcache's optimizer on, as a
// served install does, and prints what the test compares.

use Prosper202\AgentGuard\GuardEngine;

if (\PHP_SAPI !== 'cli') {
    \http_response_code(404);
    exit;
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$cases = json_decode((string) stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$out = [];
foreach ($cases as $case) {
    $state = $case['state'] ?? [];
    $res = GuardEngine::evaluate($case['policy'], $case['call'], $state);
    $out[] = [
        'result' => $res,
        'kill' => GuardEngine::killStatus($case['policy'], $state),
        'anomaly' => GuardEngine::anomaly($case['policy'], $state),
        'log' => GuardEngine::logEntry($case['policy'], $case['call'], $res, $case['executed'], $case['agent'], $state['now'] ?? (int) ($argv[1] ?? 0)),
        'errors' => GuardEngine::validatePolicy($case['policy']),
    ];
}
$status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
echo json_encode([
    'opcache' => is_array($status) && ($status['opcache_enabled'] ?? false) === true,
    'jit' => is_array($status) && ($status['jit']['on'] ?? false) === true,
    'cases' => $out,
], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
