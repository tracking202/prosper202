<?php

declare(strict_types=1);

namespace Prosper202\Backup;

/** Where a backup is written: put() in order, then finish(), or abort() on any failure. */
interface Destination
{
    public const LOCAL = 'local';
    public const S3 = 's3';

    public function kind(): string;

    /** Everything that can be checked before the database is read. */
    public function begin(string $name): void;

    public function put(string $bytes): void;

    /**
     * Completes the backup and checks that it is there, whole.
     *
     * @return string where it is, as the operator finds it
     */
    public function finish(BackupKey $key): string;

    /** Removes what an unfinished backup left. It never throws: the failure being handled is the one to report. */
    public function abort(): void;

    /** Whether $location is one of this destination's backups, which remove() may delete. */
    public function holds(string $location): bool;

    /** @throws BackupFailed when it is still there */
    public function remove(string $location): void;
}
