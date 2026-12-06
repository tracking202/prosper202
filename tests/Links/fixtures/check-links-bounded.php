<?php

declare(strict_types=1);

/*
 * Run by the bounded-answer tests at PHP's default memory limit: checks
 * 300 links of one shape as POST /trackers/check-links does, and prints the
 * answer's size, the peak memory and the time, with the first link's answer.
 *
 * argv: <shape> [<user id>]. With a user id the check runs through
 * TrackersController::checkLinks() on the database in P202_TEST_DB_*;
 * without, TrackingLinkLint::checkAll() alone.
 */

use Api\V3\Controllers\TrackersController;
use Prosper202\Links\TrackingLinkLint;

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$shape = $argv[1] ?? '';
$userId = isset($argv[2]) ? (int) $argv[2] : null;

/** Repeats $unit after $head while the link stays within $bytes. */
$fill = static function (string $head, string $unit, int $bytes): string {
    return $head . str_repeat($unit, intdiv($bytes - strlen($head), strlen($unit)));
};
$numbered = static function (string $head, string $format, int $bytes): string {
    $link = $head;
    for ($j = 1; strlen($link) + strlen(sprintf($format, $j)) + 1 <= $bytes; $j++) {
        $link .= ($link === $head ? '' : '&') . sprintf($format, $j);
    }

    return $link;
};

$links = [];
for ($i = 0; $i < TrackingLinkLint::MAX_LINKS; $i++) {
    $links[] = match ($shape) {
        // One parameter repeated to the longest link read.
        'repeated' => $fill('https://t.example/tracking202/redirect/dl.php?t202id=1', '&k=1', 8190),
        // utm_campaign values of 1,000 characters, differing only in case.
        'split' => 'https://lp.example/?utm_source=google&utm_medium=cpc&utm_campaign='
            . implode('', array_map(
                static fn (int $b): string => ($i >> $b) & 1 ? 'A' : 'a',
                range(0, 8)
            )) . str_repeat('a', 991),
        // A different parameter in every place, each with a bare %.
        'distinct' => $numbered('https://lp.example/?', 'a%d=%%', 8190),
        // A different macro in every place.
        'macros' => $fill('https://lp.example/?a=', '{x}', 8190),
        'tokens' => 'https://lp.example/?a=' . substr(implode('', array_map(
            static fn (int $j): string => '{a' . $j . '}',
            range(1, 1600)
        )), 0, 8160),
        default => throw new InvalidArgumentException('Unknown shape: ' . $shape),
    };
}

$started = microtime(true);
if ($userId === null) {
    $answer = ['data' => TrackingLinkLint::checkAll($links)];
} else {
    mysqli_report(MYSQLI_REPORT_STRICT);
    $db = mysqli_connect(
        (string) getenv('P202_TEST_DB_HOST'),
        (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
        (string) (getenv('P202_TEST_DB_PASS') ?: ''),
        (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
        (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
    );
    $answer = (new TrackersController($db, $userId))->checkLinks(['links' => $links]);
}
$json = json_encode($answer, JSON_THROW_ON_ERROR);
$seconds = microtime(true) - $started;

echo json_encode([
    'request_bytes' => strlen((string) json_encode(['links' => $links], JSON_THROW_ON_ERROR)),
    'answer_bytes' => strlen($json),
    'peak_bytes' => memory_get_peak_usage(),
    'seconds' => $seconds,
    'first' => $answer['data']['links'][0],
], JSON_THROW_ON_ERROR);
