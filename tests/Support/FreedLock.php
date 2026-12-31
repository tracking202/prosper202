<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * close() does not wait for the server to end the session, so a named lock the
 * session held can still be taken for some milliseconds after it.
 */
final class FreedLock
{
    private function __construct()
    {
    }

    /** Wait until no session holds the lock; fails the test after five seconds. */
    public static function await(\mysqli $db, string $name): void
    {
        $sql = "SELECT IS_FREE_LOCK('" . $db->real_escape_string($name) . "')";
        for ($deadline = microtime(true) + 5; microtime(true) < $deadline; usleep(2000)) {
            $answer = $db->query($sql);
            if ($answer instanceof \mysqli_result && (string) ($answer->fetch_row()[0] ?? '') === '1') {
                return;
            }
        }
        \PHPUnit\Framework\Assert::fail("the lock $name was still held five seconds after its session closed");
    }
}
