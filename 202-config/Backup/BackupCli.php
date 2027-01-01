<?php

declare(strict_types=1);

namespace Prosper202\Backup;

/**
 * bin/p202-backup. The restore commands use no part of the application and
 * no database but the one named, since they are for when the install is gone.
 */
final class BackupCli
{
    public const RESTORE_PASSWORD = 'P202_RESTORE_DB_PASS';

    private const FLAGS = [
        'run' => [],
        'status' => [],
        'key' => ['key-file'],
        'verify' => ['key-file'],
        'restore' => ['key-file', 'db-name', 'db-host', 'db-user'],
        'decrypt' => ['key-file', 'out'],
    ];

    /** The commands connect.php has to be loaded for, by the caller: its settings are globals. */
    public const NEED_APP = ['run', 'status'];

    public function __construct(private readonly string $installDir)
    {
    }

    /**
     * @param list<string> $arguments without the program's name
     * @return int 0 done, 1 failed, 2 the command line is wrong
     */
    public function run(array $arguments): int
    {
        try {
            [$command, $files, $flags] = self::parse($arguments);
        } catch (\InvalidArgumentException $e) {
            fwrite(STDERR, 'p202-backup: ' . $e->getMessage() . "\n\n" . self::usage());

            return 2;
        }
        if ($command === 'help') {
            fwrite(STDOUT, self::usage());

            return 0;
        }
        try {
            fwrite(STDOUT, $this->answer($command, $files[0] ?? '', $flags) . "\n");
        } catch (BackupFailed $e) {
            fwrite(STDERR, 'p202-backup: ' . $e->getMessage() . "\n");

            return 1;
        }

        return 0;
    }

    /** @param array<string, string> $flags */
    private function answer(string $command, string $file, array $flags): string
    {
        if ($command === 'run') {
            return BackupRunner::forInstall()->run(BackupStore::MANUAL)->line();
        }
        if ($command === 'status') {
            return $this->status();
        }
        $key = isset($flags['key-file'])
            ? BackupKey::fromFile($flags['key-file']) : BackupKey::find($this->installDir);
        if ($key === null) {
            throw new BackupFailed('There is no backup key here. Give the copy you kept with --key-file, or in '
                . BackupKey::ENV_KEY . '.');
        }
        if ($command === 'key') {
            return 'Backup key ' . $key->id() . ', from ' . $key->source . '. Keep a copy of it away from this server'
                . ' and from the backups: without it no backup opens.';
        }
        $restore = new DatabaseRestore($key);
        if ($command === 'verify') {
            $rows = $restore->verify($file);

            return $file . ' is whole and opens with the key ' . $key->id() . ': ' . count($rows) . ' tables, '
                . array_sum($rows) . ' rows.';
        }
        if ($command === 'decrypt') {
            return 'Wrote ' . $restore->decrypt($file, $flags['out']) . ' bytes of SQL to ' . $flags['out']
                . '. It is the whole database unencrypted: delete it when you are done.';
        }
        $rows = $restore->restore($file, $this->target($flags));

        return 'Restored ' . count($rows) . ' tables and ' . array_sum($rows) . ' rows into ' . $flags['db-name']
            . ', every table counted. Point $dbname in 202-config.php at it, then sign in.';
    }

    private function status(): string
    {
        $store = new BackupStore(\Prosper202\Database\ConnectionFactory::create());
        $problem = BackupStatus::read($store, time());
        if ($problem !== null) {
            throw new BackupFailed($problem);
        }
        $settings = $store->settings();
        $lastOk = $store->lastStarted(null, BackupStore::OK);

        return ($settings->enabled ? 'A backup is made every day at ' . sprintf('%02d:00', $settings->hour) . ' UTC.'
            : 'No daily backup is set (Account > Settings > Backups).') . ' '
            . ($lastOk === null ? 'None has been made yet.' : 'The last one was made '
                . gmdate('Y-m-d H:i', $lastOk) . ' UTC.');
    }

    /** @param array<string, string> $flags */
    private function target(array $flags): \mysqli
    {
        $dbhost = 'localhost';
        $dbuser = $dbpass = '';
        if (is_file($this->installDir . '/202-config.php')) {
            require $this->installDir . '/202-config.php';
        }
        $password = getenv(self::RESTORE_PASSWORD);
        try {
            $db = @new \mysqli(
                $flags['db-host'] ?? (string) $dbhost,
                $flags['db-user'] ?? (string) $dbuser,
                $password !== false ? $password : (string) $dbpass,
                $flags['db-name']
            );
            $errno = $db->connect_errno;
        } catch (\mysqli_sql_exception $e) {
            $errno = $e->getCode();
            $db = null;
        }
        if ($db === null || $errno !== 0) {
            throw new BackupFailed('Could not connect to the'
                . ' database ' . $flags['db-name'] . ' [errno ' . $errno . ']. Give'
                . ' --db-host and --db-user, and the password in ' . self::RESTORE_PASSWORD . '. The database has to'
                . ' exist and be empty.');
        }

        return $db;
    }

    /**
     * @param list<string> $arguments
     * @return array{0: string, 1: list<string>, 2: array<string, string>}
     */
    private static function parse(array $arguments): array
    {
        $command = array_shift($arguments) ?? 'help';
        if (in_array($command, ['help', '--help', '-h'], true)) {
            return ['help', [], []];
        }
        if (!isset(self::FLAGS[$command])) {
            throw new \InvalidArgumentException('there is no command "' . $command . '".');
        }
        $files = $flags = [];
        while ($arguments !== []) {
            $argument = array_shift($arguments);
            if (!str_starts_with($argument, '--')) {
                $files[] = $argument;
                continue;
            }
            [$name, $value] = explode('=', substr($argument, 2), 2) + [1 => null];
            if (!in_array($name, self::FLAGS[$command], true)) {
                throw new \InvalidArgumentException($command . ' has no flag --' . $name . '.');
            }
            $value ??= array_shift($arguments);
            if ($value === null || $value === '') {
                throw new \InvalidArgumentException('--' . $name . ' needs a value.');
            }
            $flags[$name] = $value;
        }
        $wanted = in_array($command, ['verify', 'restore', 'decrypt'], true) ? 1 : 0;
        if (count($files) !== $wanted) {
            throw new \InvalidArgumentException($command . ($wanted === 1 ? ' needs one backup file.' : ' takes no'
                . ' file.'));
        }
        foreach (['restore' => 'db-name', 'decrypt' => 'out'] as $for => $flag) {
            if ($command === $for && !isset($flags[$flag])) {
                throw new \InvalidArgumentException($command . ' needs --' . $flag . '.');
            }
        }

        return [$command, $files, $flags];
    }

    private static function usage(): string
    {
        return <<<'TEXT'
            Usage: php bin/p202-backup <command>

              run                              back up this install's database now
              status                           whether backups are being made; exit 1 when they are not
              key                              where the backup key is, and its id
              verify <file>                    read a whole backup and change nothing
              restore <file> --db-name NAME    put a backup into an empty database
                  [--db-host HOST] [--db-user USER], password in P202_RESTORE_DB_PASS;
                  what is not given comes from 202-config.php
              decrypt <file> --out FILE.sql    write a backup out as plain SQL

            verify, restore and decrypt take --key-file FILE for a key kept elsewhere.
            Download a backup kept in S3-compatible storage first, with the storage's own
            tools. Exit status: 0 done, 1 failed, 2 wrong command line.

            TEXT;
    }
}
