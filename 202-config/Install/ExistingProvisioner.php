<?php

declare(strict_types=1);

namespace Prosper202\Install;

/**
 * The credentials already exist (a hosting panel made them, or the web
 * wizard was given them). The database is made only when it is missing and
 * the user may make it.
 */
final class ExistingProvisioner implements DatabaseProvisioner
{
    public const string CONNECT = 'connect';
    public const string CREATE = 'create';

    public function check(DatabaseTarget $target): void
    {
        DatabaseLogin::open(self::CONNECT, $target->host, $target->user, $target->pass)->close();
    }

    public function apply(DatabaseTarget $target): bool
    {
        // Without a database first, so a missing one is not read as bad credentials.
        $link = DatabaseLogin::open(self::CONNECT, $target->host, $target->user, $target->pass);
        try {
            if (self::selects($link, $target->name)) {
                return false;
            }
            DatabaseLogin::run(
                $link,
                self::CREATE,
                'CREATE DATABASE IF NOT EXISTS ' . AdminProvisioner::identifier($target->name)
                    . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
                'Creating the database'
            );
            if (!self::selects($link, $target->name)) {
                throw new InstallProblem(
                    self::CREATE,
                    'The database was created but could not be opened: ' . $link->error,
                    '',
                    $link->errno
                );
            }

            return true;
        } finally {
            $link->close();
        }
    }

    private static function selects(\mysqli $link, string $name): bool
    {
        try {
            return $link->select_db($name);
        } catch (\mysqli_sql_exception) {
            return false;
        }
    }
}
