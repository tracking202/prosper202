<?php

/**
 * Runs AUTH's remember-me key reads against a real database with the real
 * _mysqli_query() (lifted from functions-shared.php), in a process of
 * its own, with one statement made to fail the way a lost or locked
 * connection fails it.
 *
 * argv: <scenario>
 *   read_fails      the SELECT of the stored secret key fails
 *   write_fails     no key is stored yet, and the UPDATE storing one fails
 *   fetch_fails     the SELECT answers, and fetching its row answers false
 *   cookie_check    remember_me_on_logged_out() with a cookie for the user,
 *                   the SELECT of the secret key failing
 *   cookie_no_account, cookie_no_key
 *                   the same cookie check with nothing failing
 *   cookie          remember_me_on_logged_out() with the cookie in
 *                   P202_RMK_COOKIE, and P202_RMK_FAIL naming the statement
 *                   that fails: secret_read (the secret key's SELECT),
 *                   key_read (the 202_auth_keys SELECT), key_fetch (that
 *                   SELECT answers, and its row cannot be fetched), or none
 * env:  P202_TEST_DB_HOST/PORT/USER/PASS/NAME, P202_RMK_USER (the user id)
 *
 * Prints what the call answered (KEY <key>, THREW <message>, ANSWERED <x>),
 * and for the cookie scenarios whether the cookie is still the request's
 * (COOKIE kept, COOKIE cleared).
 */

declare(strict_types=1);

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

[$script, $scenario] = $argv + [null, 'read_fails'];

require_once __DIR__ . '/../../../vendor/autoload.php';
require_once __DIR__ . '/../../Config/fixtures/lift-function.php';
require_once __DIR__ . '/../../../202-config/functions-auth.php';

$functions = __DIR__ . '/../../../202-config/functions-shared.php';
$real = lift_function($functions, '_mysqli_query');
eval(str_replace('function _mysqli_query(', 'function p202_real_mysqli_query(', $real));
eval(lift_function($functions, 'p202LogFailedQuery'));
eval(lift_function($functions, 'p202Mysqli'));
require_once __DIR__ . '/../../../202-config/mysql-error-args.php';

// The real _mysqli_query(), with the statement this scenario fails replaced
// by one the server refuses; and the DB singleton connect.php's config
// declares. Evaluated, as the integration suites declare theirs.
eval(<<<'PHP'
    function _mysqli_query($dbOrSql, $sql = null)
    {
        $statement = (string) ($sql ?? $dbOrSql);
        $fails = $GLOBALS['fails'];
        if ($fails !== '' && preg_match($fails, $statement) === 1) {
            if ($GLOBALS['fetchFails']) {
                return new FetchFailsResult();
            }
            $statement = 'SELECT nothing FROM p202_no_such_table_for_remember_me';
        }

        return $sql === null ? p202_real_mysqli_query($statement) : p202_real_mysqli_query($dbOrSql, $statement);
    }

    // A result whose row cannot be fetched: fetch_assoc() answers false.
    final class FetchFailsResult extends \mysqli_result
    {
        public function __construct()
        {
        }
        public function fetch_assoc(): array|null|false
        {
            return false;
        }
    }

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

mysqli_report(MYSQLI_REPORT_STRICT);
$db = new mysqli(
    (string) getenv('P202_TEST_DB_HOST'),
    (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
    (string) (getenv('P202_TEST_DB_PASS') ?: ''),
    (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
);
$GLOBALS['db'] = $db;
$userId = (int) getenv('P202_RMK_USER');

$fail = $scenario === 'cookie' ? (string) getenv('P202_RMK_FAIL') : '';
$GLOBALS['fails'] = match (true) {
    in_array($scenario, ['read_fails', 'cookie_check', 'fetch_fails'], true), $fail === 'secret_read'
        => '/^\s*SELECT\s+secret_key\b/i',
    $scenario === 'write_fails' => '/^\s*UPDATE\s+202_users\s+SET\s+secret_key\b/i',
    $fail === 'key_read', $fail === 'key_fetch' => '/\b202_auth_keys\s+2a\b/i',
    default => '',
};
$GLOBALS['fetchFails'] = $scenario === 'fetch_fails' || $fail === 'key_fetch';

if (in_array($scenario, ['cookie_check', 'cookie_no_account', 'cookie_no_key', 'cookie'], true)) {
    $_SESSION = [];
    $_COOKIE['remember_me'] = $scenario === 'cookie'
        ? (string) getenv('P202_RMK_COOKIE')
        : $userId . '-' . str_repeat('k', 48) . '-' . str_repeat('0', 64);
    try {
        $answer = AUTH::remember_me_on_logged_out();
        echo 'ANSWERED ', var_export($answer, true), "\n";
    } catch (\Throwable $e) {
        echo 'THREW ', get_class($e), ': ', $e->getMessage(), "\n";
    }
    if ($scenario === 'cookie') {
        echo 'COOKIE ', isset($_COOKIE['remember_me']) ? 'kept' : 'cleared', "\n";
    }
    exit(0);
}

try {
    $key = AUTH::get_user_secret_key($userId);
    echo $key === null ? "NO ACCOUNT\n" : 'KEY ' . $key . "\n";
} catch (\RuntimeException $e) {
    echo 'THREW ', $e->getMessage(), "\n";
}
