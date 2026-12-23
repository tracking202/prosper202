<?php

declare(strict_types=1);

namespace Prosper202\Install;

/** Connections and statements that answer with the server's errno instead of a mode-dependent false or throw. */
final class DatabaseLogin
{
    public const int ACCESS_DENIED = 1045;
    public const int DATABASE_DENIED = 1044;
    public const int NO_DATABASE = 1049;
    public const int NO_TABLE = 1146;

    /** @throws InstallProblem whose errno is the server's */
    public static function open(
        string $step,
        string $host,
        string $user,
        #[\SensitiveParameter] string $pass,
        ?string $database = null
    ): \mysqli {
        if (!extension_loaded('mysqli')) {
            throw new InstallProblem($step, 'PHP has no mysqli extension.', 'Install it, then run this again.');
        }
        $link = mysqli_init();
        if ($link === false) {
            throw new InstallProblem($step, 'PHP could not prepare a database connection.');
        }
        $link->options(MYSQLI_OPT_CONNECT_TIMEOUT, 10);
        $errno = 0;
        $error = '';
        try {
            $connected = @$link->real_connect($host, $user, $pass, $database);
            if (!$connected) {
                $errno = (int) mysqli_connect_errno();
                $error = (string) mysqli_connect_error();
            }
        } catch (\mysqli_sql_exception $e) {
            $connected = false;
            $errno = (int) $e->getCode();
            $error = $e->getMessage();
        }
        if (!$connected) {
            throw new InstallProblem($step, $error !== '' ? $error : 'The database did not answer.', '', $errno);
        }
        if (!$link->set_charset('utf8mb4')) {
            throw new InstallProblem($step, 'The database refused utf8mb4: ' . $link->error, '', $link->errno);
        }

        return $link;
    }

    /**
     * Run one statement. $what stands for the statement in the message, which
     * never holds the statement itself: CREATE USER carries a password.
     *
     * @throws InstallProblem whose errno is the server's
     */
    public static function run(\mysqli $link, string $step, string $sql, string $what): \mysqli_result|true
    {
        try {
            $result = $link->query($sql);
        } catch (\mysqli_sql_exception $e) {
            throw new InstallProblem($step, "{$what} failed: " . $e->getMessage(), '', (int) $e->getCode());
        }
        if ($result === false) {
            throw new InstallProblem($step, "{$what} failed: " . $link->error, '', $link->errno);
        }

        return $result;
    }
}
