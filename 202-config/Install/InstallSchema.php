<?php

declare(strict_types=1);

namespace Prosper202\Install;

use Prosper202\Database\Connection;
use Prosper202\User\InstallAccount;

/**
 * The tables and the first account, for every entry point. The caller has
 * loaded functions-install.php and connected through 202-config.php's DB
 * class, which INSTALL reads.
 */
final class InstallSchema
{
    private const int LOCK_SECONDS = 20;

    /** Make the tables and seed them; every statement is safe to repeat. */
    public static function create(\mysqli $db): void
    {
        self::exclusively($db, static function () use ($db): void {
            if (InstallState::of($db) !== InstallState::Installed) {
                (new \INSTALL())->install_databases();
            }
        });
    }

    /** Partitions the large tables; an install without them works, so the caller decides what a failure is. */
    public static function partition(): void
    {
        (new \INSTALL())->install_database_partitions();
    }

    /**
     * The first account, made once: a second claim waits for the first and is
     * refused. The invitation goes with it.
     *
     * @param array{email: string, name: string, pass_hash: string, timezone: string, registered: int,
     *              install_hash: string, user_hash: string, customer_key: string} $account
     * @return int the account's id
     * @throws InstallProblem when an account is there already
     */
    public static function createOwner(\mysqli $db, string $root, array $account): int
    {
        return self::exclusively($db, static function () use ($db, $root, $account): int {
            if (InstallState::of($db) === InstallState::Installed) {
                throw new InstallProblem('account', 'This install already has its first account.', 'Sign in.');
            }
            (new \INSTALL())->install_databases();
            $userId = InstallAccount::create(new Connection($db), $account);
            (new OwnerInvitation($root))->discard();

            return $userId;
        });
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private static function exclusively(\mysqli $db, callable $work): mixed
    {
        $name = "CONCAT('p202_install_', LEFT(SHA2(DATABASE(), 256), 40))";
        $result = DatabaseLogin::run(
            $db,
            'schema',
            "SELECT GET_LOCK({$name}, " . self::LOCK_SECONDS . ') AS held',
            'Taking the install lock'
        );
        $row = $result instanceof \mysqli_result ? $result->fetch_assoc() : null;
        if (!is_array($row) || (string) $row['held'] !== '1') {
            throw new InstallProblem(
                'schema',
                'Another install is running on this database.',
                'Try again in a minute.'
            );
        }
        try {
            return $work();
        } finally {
            try {
                DatabaseLogin::run($db, 'schema', "SELECT RELEASE_LOCK({$name})", 'Releasing the install lock');
            } catch (InstallProblem $e) {
                // The connection's end releases it.
                error_log('Prosper202 install: ' . $e->getMessage());
            }
        }
    }
}
