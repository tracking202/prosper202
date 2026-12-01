<?php

/**
 * One sign-in attempt as 202-login.php makes it, in a process of its own,
 * against a real database: AUTH::begin_sign_in_attempt(), and when it lets
 * the attempt through, the password check (AUTH::authenticate()) and the
 * log row (SignInLog::append()), then AUTH::end_sign_in_attempt().
 *
 * env:  P202_TEST_DB_HOST/PORT/USER/PASS/NAME, P202_TBR_NAME, P202_TBR_PASS,
 *       P202_TBR_ADDRESS: the client's address (one per process when unset),
 *       P202_TBR_READY: a file this process creates once it is connected,
 *       P202_TBR_GO: a file it waits for before the attempt, so a parent
 *       starts every attempt at once
 *
 * Prints one line, "@@RESULT " and a JSON object: whether the password was
 * checked, whether it was right, and any uncaught throwable.
 */

declare(strict_types=1);

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../../vendor/autoload.php';
require_once __DIR__ . '/../../Config/fixtures/lift-function.php';
require_once __DIR__ . '/../../../202-config/functions-auth.php';

$functions = __DIR__ . '/../../../202-config/functions-shared.php';
eval(lift_function($functions, '_mysqli_query'));
eval(lift_function($functions, 'p202LogFailedQuery'));
eval(lift_function($functions, 'p202Mysqli'));
require_once __DIR__ . '/../../../202-config/mysql-error-args.php';

mysqli_report(MYSQLI_REPORT_STRICT);
$db = new mysqli(
    (string) getenv('P202_TEST_DB_HOST'),
    (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
    (string) (getenv('P202_TEST_DB_PASS') ?: ''),
    (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
);
$GLOBALS['db'] = $db;
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'p202-throttle-burst-runner';
$_SESSION = [];

file_put_contents((string) getenv('P202_TBR_READY'), '1');
$go = (string) getenv('P202_TBR_GO');
for ($i = 0; $i < 3000 && !is_file($go); $i++) {
    usleep(5000);
}

$out = ['checked' => false, 'accepted' => false, 'uncaught' => null];
try {
    $name = (string) getenv('P202_TBR_NAME');
    $address = (string) (getenv('P202_TBR_ADDRESS') ?: '198.51.100.' . getmypid() % 250);
    $begun = AUTH::begin_sign_in_attempt($db, $name, $address);
    if ($begun['refused']) {
        throw new RuntimeException($begun['failure'] ?? 'refused: waited for the lock');
    }
    // 202-login.php's order: the count, the check, the log row, then the lock let go.
    if (!$begun['throttled']) {
        $out['checked'] = true;
        $result = AUTH::authenticate($name, (string) getenv('P202_TBR_PASS'), $db);
        $out['accepted'] = $result['success'] === true;
        $outcome = $out['accepted'] ? \Prosper202\User\SignInOutcome::Passed : \Prosper202\User\SignInOutcome::Failed;
        \Prosper202\User\SignInLog::on($db)->append($name, $address, $outcome, [], '');
    }
    AUTH::end_sign_in_attempt($db, $begun);
} catch (\Throwable $e) {
    $out['uncaught'] = get_class($e) . ': ' . $e->getMessage();
}
echo '@@RESULT ', json_encode($out), "\n";
