<?php

/**
 * Runs connect2.php's replaceTrackerPlaceholders() as shipped, lifted out
 * of the bootstrap, against a stand-in p202PreparedRow() that counts the
 * click reads and answers one row.
 *
 * argv: <url> <click id> [<the read's answer: row | none | fails>] [<owner id>]
 * stdout: {"url": the filled URL, "reads": statements run, "read": the last, "ids": its ids}, or
 *         {"error_page": the failure the error page was handed, "reads": …}
 */

declare(strict_types=1);

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

[, $url, $clickId, $answer, $owner] = $argv + [null, '', '0', 'row', '6'];

require __DIR__ . '/../../../vendor/autoload.php';
require __DIR__ . '/../../Config/fixtures/lift-function.php';

$connect2 = __DIR__ . '/../../../202-config/connect2.php';
foreach (['replaceTrackerPlaceholders', 'replaceClickPlaceholders', 'p202ClickUrlTokens', 'replaceTokens'] as $name) {
    eval(lift_function($connect2, $name));
}

$reads = 0;
// Evaluated, as the other runners declare their stand-ins.
$db = eval(<<<'PHP'
    function p202PreparedRow($db, string $sql, array $ids, ?int $minutes = null): ?array
    {
        $GLOBALS['reads']++;
        $GLOBALS['read'] = $sql;
        $GLOBALS['ids'] = $ids;

        return match ($GLOBALS['answer']) {
            'none' => null,
            'fails' => throw new \Prosper202\Database\Exceptions\QueryException('MySQL fetch failed'),
            default => ['c1' => 'from-the-row', 'click_cpc' => '0.37000', 'ppc_account_id' => '6'],
        };
    }

    function record_mysql_error($db, $sql = null, ?string $error = null): never
    {
        echo json_encode(['error_page' => $error, 'reads' => $GLOBALS['reads']], JSON_THROW_ON_ERROR);
        exit;
    }

    // The account's links carry no referral token (ReferralFlowIntegrationTest has one that does).
    function p202FillReferralToken($db, string $url, string $clickId, int $ownerId): string
    {
        return $url;
    }

    function p202ProvenInstallToken($clickId): string
    {
        return 'token-' . $clickId;
    }

    return new stdClass();
    PHP);

$read = '';
$ids = [];
$filled = replaceTrackerPlaceholders($db, $url, $clickId, (int) $owner);
echo json_encode(['url' => $filled, 'reads' => $reads, 'read' => $read, 'ids' => $ids], JSON_THROW_ON_ERROR);
