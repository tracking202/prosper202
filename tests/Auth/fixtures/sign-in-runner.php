<?php

/**
 * Runs one password sign-in with "Keep me signed in" as 202-login.php runs
 * it, against a real database, in a process of its own:
 * AUTH::authenticate(), AUTH::begin_user_session(), AUTH::remember_me_on_auth().
 *
 * env:  P202_TEST_DB_HOST/PORT/USER/PASS/NAME, P202_SIR_NAME, P202_SIR_PASS,
 *       P202_SIR_BETWEEN: what another request commits after this sign-in
 *       has read the user and before it stores its key:
 *         none
 *         password   a new password (PasswordChange::store())
 *       P202_SIR_STARTED: a file this process creates once it is connected,
 *       so a parent holding a lock knows the sign-in is under way
 *
 * Prints one line, "@@RESULT " and a JSON object: whether the password was
 * accepted, the generation the session holds, and any uncaught throwable.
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

eval(<<<'PHP'
    class DB
    {
        public static function getInstance(): self
        {
            return new self();
        }
        public function getConnection()
        {
            return $GLOBALS['db'];
        }
    }
    PHP);

$connect = static function (): mysqli {
    mysqli_report(MYSQLI_REPORT_STRICT);

    return new mysqli(
        (string) getenv('P202_TEST_DB_HOST'),
        (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
        (string) (getenv('P202_TEST_DB_PASS') ?: ''),
        (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
        (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
    );
};
$db = $connect();
$GLOBALS['db'] = $db;
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'p202-sign-in-runner';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SESSION = [];
$_COOKIE = [];

$started = (string) getenv('P202_SIR_STARTED');
if ($started !== '') {
    file_put_contents($started, '1');
}

$out = ['accepted' => false, 'generation' => null, 'uncaught' => null];
ob_start();
try {
    $result = AUTH::authenticate((string) getenv('P202_SIR_NAME'), (string) getenv('P202_SIR_PASS'), $db);
    $out['accepted'] = $result['success'] === true;
    if ($out['accepted']) {
        if (getenv('P202_SIR_BETWEEN') === 'password') {
            \Prosper202\User\PasswordChange::store(
                new \Prosper202\Database\Connection($connect()),
                (int) $result['user']['user_id'],
                hash_user_pass('a new password, set elsewhere')
            );
        }
        AUTH::begin_user_session($result['user'], static fn (): ?bool => null);
        $out['generation'] = $_SESSION['user_session_generation'] ?? null;
        AUTH::remember_me_on_auth();
    }
} catch (\Throwable $e) {
    $out['uncaught'] = get_class($e) . ': ' . $e->getMessage();
}
ob_end_clean();
echo '@@RESULT ', json_encode($out), "\n";
