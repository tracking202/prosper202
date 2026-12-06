<?php

declare(strict_types=1);

/*
 * Run by TrackingLinkLintTest at PHP's default memory limit: reads an 8 MB
 * paste of one-character lines as Analyze › Check Links does, and prints how
 * many links it kept, whether it said the paste was cut, and the peak memory.
 */

use Prosper202\Links\TrackingLinkLint;

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$paste = str_repeat("x\n", 4 * 1024 * 1024);
$read = TrackingLinkLint::linesOf($paste);

echo json_encode([
    'links' => count($read['links']),
    'cut' => $read['cut'],
    'peak_bytes' => memory_get_peak_usage(true),
], JSON_THROW_ON_ERROR);
