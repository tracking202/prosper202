<?php

declare(strict_types=1);

namespace Prosper202\Backup;

/**
 * Backups as files in a directory of this server. One is written under a
 * .partial name and renamed once it is whole and has been read back.
 */
final class LocalDestination implements Destination
{
    /** Left free on the disk, which the database may share: filling it stops MySQL. */
    public const KEEP_FREE = 268435456;
    private const CHECK_EVERY = 67108864;

    /** @var resource|null */
    private $file = null;
    private string $partial = '';
    private string $path = '';
    private int $sinceCheck = 0;

    public function __construct(private readonly string $directory, private readonly int $keepFree = self::KEEP_FREE)
    {
    }

    public static function defaultDirectory(): string
    {
        // 202-config/temp is what the README's Nginx and Apache examples and
        // the images refuse to serve; the files are encrypted besides.
        return dirname(__DIR__) . '/temp/backups';
    }

    #[\Override]
    public function kind(): string
    {
        return self::LOCAL;
    }

    #[\Override]
    public function begin(string $name): void
    {
        if (!str_starts_with($this->directory, '/')) {
            throw new BackupFailed('The backup directory has to be an absolute path.');
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new BackupFailed('The backup directory ' . $this->directory . ' is not there and could not be made.'
                . ' Make it, writable by the users the web server and the cron job run as.');
        }
        foreach (['.htaccess' => "Require all denied\n", 'index.html' => ''] as $file => $content) {
            $path = $this->directory . '/' . $file;
            if (!is_file($path) && @file_put_contents($path, $content) === false) {
                throw new BackupFailed('The backup directory ' . $this->directory . ' cannot be written to. Give it'
                    . ' to the users the web server and the cron job run as.');
            }
        }
        // The caller holds the one lock backups are made under, so an unfinished file is a killed run's.
        foreach (glob($this->directory . '/prosper202-*.p202backup.partial') ?: [] as $left) {
            if (!@unlink($left)) {
                error_log('Backups: the unfinished ' . $left . ' could not be removed.');
            }
        }
        $this->path = $this->directory . '/' . $name;
        $this->partial = $this->path . '.partial';
        $this->checkSpace();
        $mask = umask(0077);
        $file = @fopen($this->partial, 'xb');
        umask($mask);
        if ($file === false) {
            throw new BackupFailed('A backup could not be started in ' . $this->directory . '.');
        }
        $this->file = $file;
    }

    #[\Override]
    public function put(string $bytes): void
    {
        $this->sinceCheck += strlen($bytes);
        if ($this->sinceCheck >= self::CHECK_EVERY) {
            $this->sinceCheck = 0;
            $this->checkSpace();
        }
        if ($this->file === null || @fwrite($this->file, $bytes) !== strlen($bytes)) {
            throw new BackupFailed('The backup could not be written to ' . $this->directory . ' (is the disk full?).');
        }
    }

    #[\Override]
    public function finish(BackupKey $key): string
    {
        $file = $this->file;
        $this->file = null;
        $flushed = $file !== null && fflush($file) && fsync($file);
        if ($file === null || !fclose($file) || !$flushed) {
            throw new BackupFailed('The backup could not be written to ' . $this->directory . ' (is the disk full?).');
        }
        (new DatabaseRestore($key))->verify($this->partial);
        if (!@rename($this->partial, $this->path)) {
            throw new BackupFailed('The finished backup could not be put in place in ' . $this->directory . '.');
        }
        $this->partial = '';

        return $this->path;
    }

    #[\Override]
    public function abort(): void
    {
        if ($this->file !== null) {
            fclose($this->file);
            $this->file = null;
        }
        if ($this->partial !== '' && is_file($this->partial) && !@unlink($this->partial)) {
            error_log('Backups: the unfinished ' . $this->partial . ' could not be removed.');
        }
        $this->partial = '';
    }

    #[\Override]
    public function holds(string $location): bool
    {
        return dirname($location) === $this->directory && BackupName::is(basename($location));
    }

    #[\Override]
    public function remove(string $location): void
    {
        if (!$this->holds($location)) {
            throw new BackupFailed('That is not a backup in ' . $this->directory . '.');
        }
        if (is_file($location) && !@unlink($location)) {
            throw new BackupFailed('The old backup ' . $location . ' could not be deleted.');
        }
    }

    private function checkSpace(): void
    {
        $free = @disk_free_space($this->directory);
        // A free space that cannot be read stops nothing: a full disk still fails the write.
        if ($free !== false && $free < $this->keepFree) {
            throw new BackupFailed('The disk ' . $this->directory . ' is on has ' . (int) ($free / 1048576)
                . ' MB free. A backup stops at ' . (int) ($this->keepFree / 1048576) . ' MB, since a full disk stops'
                . ' the database too.');
        }
    }
}
