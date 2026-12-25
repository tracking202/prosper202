<?php

declare(strict_types=1);

namespace Prosper202\Install;

/** How far a database has got. A read that fails is thrown, never answered as "empty". */
enum InstallState: string
{
    /** No Prosper202 tables. */
    case Empty = 'empty';
    /** The tables, and no account: the owner has not claimed it. */
    case Unclaimed = 'unclaimed';
    case Installed = 'installed';

    /** @param string $database read this one rather than the connection's own */
    public static function of(\mysqli $db, string $database = ''): self
    {
        $table = ($database === '' ? '' : AdminProvisioner::identifier($database) . '.') . '`202_users`';
        try {
            $result = DatabaseLogin::run($db, 'database', "SELECT 1 FROM {$table} LIMIT 1", 'Reading the accounts');
        } catch (InstallProblem $e) {
            if (in_array($e->errno, [DatabaseLogin::NO_TABLE, DatabaseLogin::NO_DATABASE], true)) {
                return self::Empty;
            }
            throw $e;
        }
        if (!$result instanceof \mysqli_result) {
            throw new InstallProblem('database', 'Reading the accounts answered no rows at all.');
        }
        $claimed = $result->num_rows > 0;
        $result->free();

        return $claimed ? self::Installed : self::Unclaimed;
    }
}
