<?php

declare(strict_types=1);

namespace Tests\Lock;

use PHPUnit\Framework\TestCase;
use Prosper202\Lock\FileLock;
use Prosper202\Lock\FileLockFailed;
use Tests\Support\ScratchDir;

/**
 * The lock the cron's runs and the GeoIP refresh share: one holder at a time,
 * for as long as it holds, with nothing left behind by a holder that dies or
 * by a process it starts. Each case runs the holders in child processes.
 */
final class FileLockTest extends TestCase
{
    use LockRunners;

    private string $dir = '';

    private ?string $errorLog = null;

    protected function setUp(): void
    {
        $dir = sys_get_temp_dir() . '/p202-file-lock-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700));
        $this->dir = $dir;
    }

    protected function tearDown(): void
    {
        if ($this->errorLog !== null) {
            ini_set('error_log', $this->errorLog);
        }
        $this->stopRunners();
        ScratchDir::remove($this->dir);
    }

    private function lockPath(): string
    {
        return $this->dir . '/x.lock';
    }

    /** @return array{0: resource, 1: array<int, resource>} */
    private function start(string $then = 'hold', ?string $go = null): array
    {
        return $this->startRunner('file', $this->lockPath(), $then, $go);
    }

    public function testOfHoldersStartedTogetherExactlyOneHolds(): void
    {
        $go = $this->dir . '/go';
        $runners = [];
        for ($i = 0; $i < 4; $i++) {
            $runners[] = $this->start('hold', $go);
        }
        usleep(300000);
        self::assertTrue(touch($go));
        $said = array_map(self::said(...), $runners);
        sort($said);
        self::assertSame(['busy', 'busy', 'busy', 'ran'], $said, 'four holders taking the lock in one instant');
    }

    public function testAKilledHoldersLockIsFreeAtOnce(): void
    {
        $first = $this->start();
        self::assertSame('ran', self::said($first));
        self::assertTrue(proc_terminate($first[0], 9));
        $deadline = microtime(true) + 10;
        while (proc_get_status($first[0])['running']) {
            self::assertLessThan($deadline, microtime(true), 'the killed runner is gone');
            usleep(10000);
        }
        self::assertFileExists($this->lockPath(), 'the file stays; only the lock went');
        self::assertFalse(FileLock::isHeld($this->lockPath()));
        self::assertSame('ran', self::said($this->start()), 'the holder right after the killed one');
    }

    public function testAProcessTheHolderStartsDoesNotKeepTheLock(): void
    {
        $started = microtime(true);
        $runner = $this->start('spawn');
        self::assertSame('ran', self::said($runner));
        self::assertSame('spawned', self::said($runner));
        self::stopRunner($runner);
        self::assertLessThan(5.0, microtime(true) - $started, 'killed while what it started (sleep 10) runs');
        self::assertFalse(FileLock::isHeld($this->lockPath()), 'the lock ended with the holder, not what it started');
        self::assertSame('ran', self::said($this->start()));
    }

    public function testTheLockIsHeldUntilReleasedOrTheObjectGoes(): void
    {
        self::assertFalse(FileLock::isHeld($this->lockPath()), 'no file: nobody holds it');
        $lock = FileLock::take($this->lockPath());
        self::assertInstanceOf(FileLock::class, $lock);
        self::assertTrue(FileLock::isHeld($this->lockPath()), 'another handle in this process sees it held');
        self::assertNull(FileLock::take($this->lockPath()), 'a second take in this process');
        self::assertSame('busy', self::said($this->start()), 'a second holder');
        $lock->release();
        self::assertFalse(FileLock::isHeld($this->lockPath()));
        $lock->release();
        $again = FileLock::take($this->lockPath());
        self::assertInstanceOf(FileLock::class, $again);
        unset($again);
        self::assertFalse(FileLock::isHeld($this->lockPath()), 'free once the object goes');
    }

    public function testAFileTheLockMadeCanBeLockedByEveryUser(): void
    {
        $umask = umask(0077);
        try {
            $lock = FileLock::take($this->lockPath());
        } finally {
            umask($umask);
        }
        self::assertInstanceOf(FileLock::class, $lock);
        clearstatcache();
        self::assertSame('0644', sprintf('%04o', fileperms($this->lockPath()) & 0777), 'made under umask 077');
    }

    public function testAFileAnEarlierVersionMadeUnreadableIsRepairedByItsOwner(): void
    {
        self::assertTrue(touch($this->lockPath()));
        self::assertTrue(chmod($this->lockPath(), 0600));
        $lock = FileLock::take($this->lockPath());
        self::assertInstanceOf(FileLock::class, $lock);
        clearstatcache();
        self::assertSame('0644', sprintf('%04o', fileperms($this->lockPath()) & 0777), 'a 0600 file from an upgrade');
        self::assertSame('busy', self::said($this->start()), 'repaired in place, so the held lock still holds');
    }

    public function testAFileThisUserMayNotWriteIsLockedReadOnly(): void
    {
        self::assertTrue(touch($this->lockPath()));
        self::assertTrue(chmod($this->lockPath(), 0444));
        $lock = FileLock::take($this->lockPath());
        self::assertInstanceOf(FileLock::class, $lock);
        self::assertSame('busy', self::said($this->start()));
        unset($lock);
        self::assertSame('ran', self::said($this->start()));
    }

    public function testALockFileThatCannotBeMadeIsAFailureNotBusy(): void
    {
        try {
            FileLock::take($this->dir . '/none/x.lock');
            self::fail('a lock file in a missing directory was taken');
        } catch (FileLockFailed $e) {
            self::assertSame([FileLockFailed::MAKE, $this->dir . '/none/x.lock'], [$e->step, $e->path]);
        }
    }

    public function testAFileThisUserCanNeitherWriteNorReadIsAFailureNotBusy(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root reads every file');
        }
        self::assertTrue(touch($this->lockPath()));
        self::assertTrue(chmod($this->lockPath(), 0000));
        self::assertNull(FileLock::isHeld($this->lockPath()), 'cannot tell, and says so');
        $this->expectExceptionObject(new FileLockFailed(FileLockFailed::OPEN, $this->lockPath()));
        FileLock::take($this->lockPath());
    }

    /** A stream that is not a file is made by 'x' and refused a chmod, which is logged: here, to the test's directory. */
    private function quietly(): void
    {
        $log = ini_set('error_log', $this->dir . '/php.log');
        self::assertNotFalse($log);
        $this->errorLog = $log;
    }

    public function testALockThatCannotBeTakenIsAFailureNotBusy(): void
    {
        $this->quietly();
        $this->expectExceptionObject(new FileLockFailed(FileLockFailed::LOCK, 'php://memory'));
        FileLock::take('php://memory');
    }

    /** flock() on a stream that cannot lock reports the errno an earlier call left behind. */
    public function testALockThatCannotBeTakenIsAFailureAfterAStaleEagain(): void
    {
        $this->quietly();
        $pipe = popen('sleep 1', 'r');
        self::assertIsResource($pipe);
        try {
            stream_set_blocking($pipe, false);
            self::assertSame('', fread($pipe, 1), 'an empty non-blocking read leaves errno at EAGAIN');
            $this->expectExceptionObject(new FileLockFailed(FileLockFailed::LOCK, 'php://memory'));
            FileLock::take('php://memory');
        } finally {
            pclose($pipe);
        }
    }
}
