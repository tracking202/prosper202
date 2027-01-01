<?php

declare(strict_types=1);

namespace Tests\GeoIp;

use PHPUnit\Framework\TestCase;
use Prosper202\GeoIp\GeoIpRefresh;
use Prosper202\GeoIp\RefreshFailed;
use Prosper202\Lock\FileLock;
use Tests\Lock\LockRunners;
use Tests\Support\SourceScan;

/**
 * One refresh at a time, and the cron job's time around it: a lock another
 * run holds is "busy", a lock that cannot be taken at all is a failure (read
 * as busy, every run would be skipped with nothing recorded), the lock is a
 * FileLock (a process the refresh starts does not keep it, and its file is
 * 0644), and the cron
 * job records its hour before the refresh, whose download may outlast the
 * ten minutes after which the next run reads the cron lock as stale.
 */
final class RefreshLockTest extends TestCase
{
    use LockRunners;

    private string $dir = '';

    private ?string $errorLog = null;

    protected function setUp(): void
    {
        $this->dir = GeoIpFixture::tempDir();
    }

    protected function tearDown(): void
    {
        if ($this->errorLog !== null) {
            ini_set('error_log', $this->errorLog);
        }
        $this->stopRunners();
        GeoIpFixture::remove($this->dir);
    }

    private function lockPath(): string
    {
        return $this->dir . '/.GeoLite2-City.mmdb.lock';
    }

    public function testALockAnotherRunHoldsIsBusy(): void
    {
        $first = GeoIpRefresh::takeLock($this->lockPath());
        self::assertInstanceOf(FileLock::class, $first);
        self::assertNull(GeoIpRefresh::takeLock($this->lockPath()));
        self::assertSame('busy', self::said($this->startRunner('geoip', $this->lockPath())), 'another process');
        $first->release();
        self::assertInstanceOf(FileLock::class, GeoIpRefresh::takeLock($this->lockPath()), 'free once it is released');
    }

    public function testAProcessTheRefreshStartsDoesNotKeepTheLock(): void
    {
        $runner = $this->startRunner('geoip', $this->lockPath(), 'spawn');
        self::assertSame('ran', self::said($runner));
        self::assertSame('spawned', self::said($runner));
        self::stopRunner($runner);
        self::assertFalse(FileLock::isHeld($this->lockPath()), 'the lock ended with the run, not with what it started');
        self::assertSame('ran', self::said($this->startRunner('geoip', $this->lockPath())));
    }

    public function testALockFileTheRefreshMadeCanBeLockedByEveryUser(): void
    {
        $umask = umask(0077);
        try {
            $lock = GeoIpRefresh::takeLock($this->lockPath());
        } finally {
            umask($umask);
        }
        self::assertInstanceOf(FileLock::class, $lock);
        clearstatcache();
        self::assertSame('0644', sprintf('%04o', fileperms($this->lockPath()) & 0777), 'made under umask 077');
    }

    public function testALockFileThatCannotBeMadeIsAFailureNotBusy(): void
    {
        $this->expectException(RefreshFailed::class);
        $this->expectExceptionMessage('The refresh could not make its lock file ' . $this->dir . '/none/.lock. ');
        GeoIpRefresh::takeLock($this->dir . '/none/.lock');
    }

    /** php://memory is made by 'x' and refused a chmod, which is logged: here, to the test's directory. */
    private function quietly(): void
    {
        $log = ini_set('error_log', $this->dir . '/php.log');
        self::assertNotFalse($log);
        $this->errorLog = $log;
    }

    public function testALockThatCannotBeTakenIsAFailureNotBusy(): void
    {
        $this->quietly();
        $this->expectException(RefreshFailed::class);
        $this->expectExceptionMessage('could not lock its lock file');
        GeoIpRefresh::takeLock('php://memory');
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
            $this->expectException(RefreshFailed::class);
            $this->expectExceptionMessage('could not lock its lock file');
            GeoIpRefresh::takeLock('php://memory');
        } finally {
            pclose($pipe);
        }
    }

    public function testTheCronJobRecordsItsHourBeforeTheRefresh(): void
    {
        $source = (string) file_get_contents(SourceScan::repoRoot() . '/202-cronjobs/index.php');
        self::assertSame(1, preg_match('/^function RunHourlyCronJob\(\).*?^\}\n/ms', $source, $m));
        $recorded = strpos($m[0], "cronQuery(\$db, \$insert_sql, 'the hourly tier\\'s record of this hour\\'s run');");
        $refresh = strpos($m[0], 'RefreshGeoIpDatabase();');
        self::assertNotFalse($recorded, 'the hourly tier records its hour');
        self::assertNotFalse($refresh, 'the hourly tier refreshes the GeoIP database');
        self::assertSame(1, substr_count($m[0], 'RefreshGeoIpDatabase();'));
        self::assertGreaterThan($recorded, $refresh);
    }
}
