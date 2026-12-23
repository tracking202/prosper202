<?php

declare(strict_types=1);

namespace Prosper202\Install;

/**
 * Makes the database and a user that may act on that database alone, with an
 * administrator's connection used for nothing else. A user that is already
 * there keeps its password, unless the caller owns the name ($resetPassword:
 * the container, whose user is named for it).
 */
final class AdminProvisioner implements DatabaseProvisioner
{
    /**
     * What the install, its upgrades and its cron jobs use, and LOCK TABLES
     * for the mysqldump an upgrade asks for. No GRANT OPTION, nothing global,
     * no FILE, PROCESS, SUPER, EVENT, TRIGGER or routines.
     */
    public const array PRIVILEGES = [
        'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'DROP', 'ALTER', 'INDEX', 'REFERENCES',
        'LOCK TABLES', 'CREATE TEMPORARY TABLES',
    ];

    private const int USER_EXISTS = 1396;
    private const int UNKNOWN_VARIABLE = 1193;

    public function __construct(
        private readonly \mysqli $admin,
        private readonly string $userHost,
        private readonly bool $resetPassword = false
    ) {
        if (preg_match('/\A(?:%|[A-Za-z0-9][A-Za-z0-9._%-]{0,254})\z/', $userHost) !== 1) {
            throw new InstallProblem('database', 'The host the database user connects from is not valid.');
        }
    }

    /** The account host for a client of $databaseHost: this machine, or anywhere. */
    public static function userHostFor(string $databaseHost): string
    {
        $host = explode(':', $databaseHost)[0];

        return in_array($host, ['localhost', '127.0.0.1'], true) ? 'localhost' : '%';
    }

    public function check(DatabaseTarget $target): void
    {
        $target->checked();
        if (strcasecmp($target->user, 'root') === 0) {
            throw new InstallProblem(
                'database',
                'Prosper202 is not given the root database user.',
                'Name a user of its own with --db-user; it is created.'
            );
        }
    }

    public function apply(DatabaseTarget $target): bool
    {
        $this->check($target);
        if (self::opens($target, $target->name)) {
            return false;
        }
        // The user first: it is what may be refused, and then nothing was made.
        if (!self::opens($target, null)) {
            $this->createUser($target);
        }
        $this->run(
            'CREATE DATABASE IF NOT EXISTS ' . self::identifier($target->name)
                . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
            'Creating the database'
        );
        $this->run(
            'GRANT ' . implode(', ', self::PRIVILEGES) . ' ON ' . $this->grantScope($target->name) . '.* TO '
                . $this->account($target),
            'Granting the database to its user'
        );
        try {
            DatabaseLogin::open('database', $target->host, $target->user, $target->pass, $target->name)->close();
        } catch (InstallProblem $e) {
            throw new InstallProblem(
                'database',
                "The user {$target->user}@{$this->userHost} was made, but cannot open the database from here: "
                    . $e->getMessage(),
                'The server may see this machine under another host: pass it with --db-user-host.',
                $e->errno,
                $e
            );
        }

        return true;
    }

    public static function identifier(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    private function createUser(DatabaseTarget $target): void
    {
        $by = " IDENTIFIED BY '" . $this->admin->real_escape_string($target->pass) . "'";
        try {
            $this->run('CREATE USER ' . $this->account($target) . $by, 'Creating the database user');
        } catch (InstallProblem $e) {
            if ($e->errno !== self::USER_EXISTS) {
                throw $e;
            }
            if (!$this->resetPassword) {
                throw new InstallProblem(
                    'database',
                    "The database user {$target->user}@{$this->userHost} already exists with another password,"
                        . ' so it was left alone.',
                    'Pass its password in P202_DB_PASS, or name another user with --db-user.',
                    $e->errno,
                    $e
                );
            }
            $this->run('ALTER USER ' . $this->account($target) . $by, "Setting the database user's password");
        }
    }

    /**
     * _ and % in the database part of a GRANT are wildcards, so p202_a would
     * also cover p202xa, unless they are escaped; with partial_revokes on
     * (MySQL) they are literal and an escape would be too.
     */
    private function grantScope(string $database): string
    {
        $literal = false;
        try {
            $result = $this->run('SELECT @@GLOBAL.partial_revokes AS literal_names', 'Reading partial_revokes');
            $row = $result instanceof \mysqli_result ? $result->fetch_assoc() : null;
            $literal = is_array($row) && (string) $row['literal_names'] === '1';
        } catch (InstallProblem $e) {
            if ($e->errno !== self::UNKNOWN_VARIABLE) {
                throw $e;
            }
        }

        return self::identifier($literal ? $database : addcslashes($database, '_%'));
    }

    private function account(DatabaseTarget $target): string
    {
        return "'" . $this->admin->real_escape_string($target->user) . "'@'"
            . $this->admin->real_escape_string($this->userHost) . "'";
    }

    private function run(string $sql, string $what): \mysqli_result|true
    {
        return DatabaseLogin::run($this->admin, 'database', $sql, $what);
    }

    /** Whether the target signs in; false only when the server refused it, and any other failure is thrown. */
    private static function opens(DatabaseTarget $target, ?string $database): bool
    {
        try {
            DatabaseLogin::open('database', $target->host, $target->user, $target->pass, $database)->close();

            return true;
        } catch (InstallProblem $e) {
            $refusals = [DatabaseLogin::ACCESS_DENIED, DatabaseLogin::DATABASE_DENIED, DatabaseLogin::NO_DATABASE];
            if (in_array($e->errno, $refusals, true)) {
                return false;
            }
            throw $e;
        }
    }
}
