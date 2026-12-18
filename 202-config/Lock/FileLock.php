<?php

declare(strict_types=1);

namespace Prosper202\Lock;

/**
 * One holder at a time: a non-blocking flock() on a file beside what it
 * guards, held until release() or until this object goes (at the latest when
 * the request or the process ends), and released by the kernel when the
 * process dies. Nothing removes the file and no age makes the lock stale: a
 * holder that removed it while another held it would let a third lock a new
 * file beside it.
 *
 * The file is opened close-on-exec ('e'): without it, a process the holder
 * starts inherits the descriptor and keeps the lock after the holder exits.
 * Holders can be different users (a crontab's `php` as root, the web
 * server), so the one that makes the file leaves it readable by every user
 * (0644, whatever the umask), one that can write a file not readable by
 * every user adds the read bits, and one that may not write it locks it
 * read-only, which flock() allows.
 *
 * Every flock() in the served tree is here, or listed with why it is not
 * (FlockOnlyThroughFileLockTest).
 */
final class FileLock
{
    /** @var resource|null */
    private $handle;

    /** @param resource $handle */
    private function __construct($handle)
    {
        $this->handle = $handle;
    }

    public function __destruct()
    {
        $this->release();
    }

    public function release(): void
    {
        if ($this->handle !== null) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }

    /**
     * The lock, or null while another holder has it.
     *
     * @throws FileLockFailed when the file cannot be made, opened or locked:
     *         read as "another holder has it", every caller would skip with
     *         nothing recorded.
     */
    public static function take(string $path): ?self
    {
        $handle = self::open($path);
        $wouldBlock = 0;
        // A stream that cannot lock is refused before flock(), which on one
        // reports $wouldBlock from whatever errno an earlier call left.
        if (stream_supports_lock($handle) && flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
            return new self($handle);
        }
        fclose($handle);
        if ($wouldBlock === 1) {
            return null;
        }
        throw new FileLockFailed(FileLockFailed::LOCK, $path);
    }

    /**
     * Whether a holder has the lock now, or null when that cannot be read. It
     * takes a shared lock for an instant: a holder starting in that instant
     * finds the lock taken.
     */
    public static function isHeld(string $path): ?bool
    {
        if (!file_exists($path)) {
            return false;
        }
        $handle = @fopen($path, 're');
        if ($handle === false) {
            return null;
        }
        try {
            $wouldBlock = 0;
            if (stream_supports_lock($handle) && flock($handle, LOCK_SH | LOCK_NB, $wouldBlock)) {
                flock($handle, LOCK_UN);

                return false;
            }

            return $wouldBlock === 1 ? true : null;
        } finally {
            fclose($handle);
        }
    }

    private static function chmod(string $path, int $mode): void
    {
        if (!@chmod($path, $mode)) {
            error_log('Prosper202: the lock file ' . $path . ' could not be made readable by every user; a holder'
                . ' running as another user may not be able to lock it: '
                . (error_get_last()['message'] ?? 'chmod failed'));
        }
    }

    /**
     * @return resource
     * @throws FileLockFailed
     */
    private static function open(string $path)
    {
        $handle = @fopen($path, 'xe');
        if ($handle !== false) {
            self::chmod($path, 0644);

            return $handle;
        }
        $handle = @fopen($path, 'ce');
        if ($handle !== false) {
            // A file an earlier version made under a tight umask (0600) is
            // repaired in place: replacing it would split a held lock.
            $mode = fstat($handle)['mode'] ?? null;
            if (is_int($mode) && ($mode & 0044) !== 0044) {
                self::chmod($path, ($mode & 0777) | 0044);
            }

            return $handle;
        }
        if (!is_file($path)) {
            throw new FileLockFailed(FileLockFailed::MAKE, $path);
        }
        $handle = @fopen($path, 're');
        if ($handle === false) {
            throw new FileLockFailed(FileLockFailed::OPEN, $path);
        }

        return $handle;
    }
}
