<?php

declare(strict_types=1);

namespace Tests\Backup;

use PHPUnit\Framework\TestCase;
use Prosper202\Backup\BackupFailed;
use Prosper202\Backup\BackupKey;
use Prosper202\Backup\BackupRunner;
use Prosper202\Backup\BackupSettings;
use Prosper202\Backup\BackupStatus;
use Prosper202\Backup\BackupStore;
use Prosper202\Backup\DatabaseRestore;
use Prosper202\Backup\Destination;
use Prosper202\Backup\LocalDestination;
use Prosper202\Backup\S3Client;
use Prosper202\Backup\S3Destination;
use Prosper202\Backup\UpgradeBackup;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Tests\Support\ScratchDir;
use Tests\Support\SourceScan;

/**
 * A whole install backed up and restored into an empty database, every table
 * compared: through a directory, and through a stand-in for S3 on 127.0.0.1.
 * And every way a backup fails, which must leave nothing behind and be
 * recorded as failed.
 *
 * @group integration
 */
final class BackupAndRestoreIntegrationTest extends TestCase
{
    /** In the database, and so in the backup; found on a disk in the clear, it was leaked. */
    private const MARKER = 'visitor-marker-7f3a@example.test';

    private static ?\mysqli $db = null;
    private static ?FakeS3 $s3 = null;
    private static string $name = '';
    private static string $s3Dir = '';
    private string $dir = '';

    public static function setUpBeforeClass(): void
    {
        if ((string) getenv('P202_TEST_DB_HOST') === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) {'
                . ' return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        self::$name = (string) (getenv('P202_TEST_DB_NAME') ?: 'p202_integration_test');
        $db = self::connect(self::$name);
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        self::fill($db);
        self::$db = $db;
        self::$s3Dir = sys_get_temp_dir() . '/p202-fake-s3-' . bin2hex(random_bytes(6));
        mkdir(self::$s3Dir, 0700);
        self::$s3 = FakeS3::start(self::$s3Dir);
    }

    public static function tearDownAfterClass(): void
    {
        self::$s3?->stop();
        self::$s3 = null;
        ScratchDir::remove(self::$s3Dir);
        if (self::$db !== null) {
            self::$db->query('DROP TABLE IF EXISTS `backup ``kinds`');
            self::$db->query('DROP VIEW IF EXISTS backup_view');
            self::$db->query('DROP DATABASE IF EXISTS `' . self::$name . '_restored`');
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::assertNotNull(self::$s3, 'python3 and openssl run the stand-in for S3');
        $this->dir = sys_get_temp_dir() . '/p202-backup-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        mkdir($this->dir . '/install', 0700);
        self::$db->query('DELETE FROM 202_backup_runs');
        self::$db->query('DELETE FROM 202_backup_settings');
    }

    protected function tearDown(): void
    {
        ScratchDir::remove($this->dir);
        putenv(BackupKey::ENV_KEY);
        putenv(BackupKey::ENV_FILE);
    }

    private static function connect(string $database): \mysqli
    {
        return new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            $database,
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
    }

    /** Rows whose values a dump gets wrong when it is careless. */
    private static function fill(\mysqli $db): void
    {
        $db->query('DROP TABLE IF EXISTS `backup ``kinds`');
        $db->query("CREATE TABLE `backup ``kinds` (
            `id` int unsigned NOT NULL AUTO_INCREMENT, `big` bigint unsigned, `money` decimal(20,5), `f` float,
            `d` double,
            `one` bit(1), `bits` bit(12), `raw` varbinary(300), `fixed` binary(4), `blob data` blob,
            `text` mediumtext, `latin` varchar(50) CHARACTER SET latin1, `json` json,
            `kind` enum('a','b;'), `tags` set('x','y'),
            `made` timestamp NULL, `day` date, `at` datetime(3), `y` year,
            `twice` bigint unsigned GENERATED ALWAYS AS (`big` DIV 2) STORED, `from`` me` int,
            PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='ends;\\nlike a statement'");
        $db->query("SET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO'");
        $db->query("INSERT INTO `backup ``kinds` (id, big, money, f, d, one, bits, raw, fixed, `blob data`, text, latin,
                json, kind, tags, made, day, at, y, `from`` me`) VALUES
            (0, 18446744073709551615, -123456789012345.67891, 16777217, 0.1, b'1', b'101010101010', X'00FF275C0A3B0A',
             X'01000000', X'',
             'it''s \\\\ \"q\";\n-- p202-tables: {}\r\n\\0 \\Z 日本語 🎯', 'café', '{\"a\": [1, null, \"x\"]}', 'b;', 'x,y',
             '2026-03-29 01:30:00', '0000-00-00', '2026-10-25 02:30:00.123', 2026, 7),
            (5, 0, 0, 1.17549e-38, 1.7976931348623157e308, b'0', 0, X'', X'00000000', NULL, '', '', NULL, NULL, '',
             NULL, NULL, NULL, NULL, NULL),
            (6, NULL, NULL, 3.14159274, -0.0, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'null', 'a', NULL, NULL,
             NULL, NULL, 0, -1)");
        $db->query("SET SESSION sql_mode=''");
        $db->query('CREATE OR REPLACE VIEW backup_view AS SELECT id FROM `backup ``kinds`');
        $db->query("DELETE FROM 202_customers WHERE user_id = 4242");
        $rows = [];
        for ($i = 1; $i <= 6000; $i++) {
            $rows[] = "(4242, 'c$i', '" . self::MARKER . "', '" . bin2hex(random_bytes(60)) . "', $i, $i, $i, $i)";
        }
        // Enough rows for several statements and several encrypted chunks.
        $db->query('INSERT INTO 202_customers (user_id, primary_ref, email, company, first_seen_time,
            last_activity_time, created_at, updated_at) VALUES ' . implode(',', $rows));
    }

    private function runner(?Destination $destination = null, bool $filesAreKept = true): BackupRunner
    {
        return new BackupRunner(
            static fn (): \mysqli => self::connect(self::$name),
            'test',
            $filesAreKept,
            $destination === null ? null : static fn (): Destination => $destination,
            $this->dir . '/install'
        );
    }

    private function store(): BackupStore
    {
        self::assertNotNull(self::$db);

        return new BackupStore(new Connection(self::$db));
    }

    private function local(): LocalDestination
    {
        return new LocalDestination($this->dir . '/backups');
    }

    private function s3(
        int $part = 100000,
        string $secret = FakeS3::SECRET,
        string $bucket = FakeS3::BUCKET
    ): S3Destination {
        self::assertNotNull(self::$s3);

        return new S3Destination(
            new S3Client(
                self::$s3->endpoint,
                FakeS3::REGION,
                $bucket,
                FakeS3::ACCESS,
                $secret,
                '127.0.0.0/8',
                self::$s3->caFile
            ),
            'p202/',
            $part
        );
    }

    /** @return array<string, array{0: string, 1: int, 2: string}> each table's definition, rows and their digest */
    private static function contents(\mysqli $db): array
    {
        $db->query("SET SESSION time_zone = '+00:00'");
        $contents = [];
        $tables = $db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_TYPE = 'BASE TABLE' ORDER BY 1")->fetch_all();
        foreach ($tables as [$table]) {
            $name = '`' . str_replace('`', '``', (string) $table) . '`';
            $columns = array_map(
                static function (array $c): string {
                    $column = '`' . str_replace('`', '``', (string) $c[0]) . '`';

                    // A float's own text is rounded, and HEX() of any number rounds it to an integer.
                    return $c[1] === 'float' ? $column . ' + 0e0' : 'HEX(CAST(' . $column . ' AS BINARY))';
                },
                $db->query("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '"
                    . $db->real_escape_string((string) $table) . "' ORDER BY ORDINAL_POSITION")->fetch_all()
            );
            $rows = array_map(
                static fn (array $row): string => hash('sha256', serialize($row)),
                $db->query('SELECT ' . implode(', ', $columns) . ' FROM ' . $name)->fetch_all()
            );
            sort($rows);
            $definition = (string) $db->query('SHOW CREATE TABLE ' . $name)->fetch_row()[1];
            // MySQL 8.0 names a column's character set beside its collation, which already says it, once
            // the table was made from its own SHOW CREATE TABLE.
            $definition = (string) preg_replace('/ CHARACTER SET \w+(?= COLLATE )/', '', $definition);
            if ($table === '202_backup_runs') {
                // The backup's own record takes the next id while it is made.
                $definition = (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition);
            }
            $contents[(string) $table] = [
                $definition, count($rows), hash('sha256', implode('', $rows)),
            ];
        }

        return $contents;
    }

    /** @return array<string, array{0: string, 1: int, 2: string}> what the backup at $path restores to */
    private function restored(string $path): array
    {
        self::assertNotNull(self::$db);
        $into = self::$name . '_restored';
        self::$db->query("DROP DATABASE IF EXISTS `$into`");
        // Another character set and mode than the source's: neither may change what is restored.
        self::$db->query("CREATE DATABASE `$into` CHARACTER SET latin1");
        $key = BackupKey::find($this->dir . '/install');
        self::assertNotNull($key);
        $target = self::connect($into);
        $target->query("SET SESSION sql_mode='ANSI_QUOTES,NO_BACKSLASH_ESCAPES,STRICT_ALL_TABLES'");
        (new DatabaseRestore($key))->restore($path, $target);
        $contents = self::contents($target);
        $target->close();

        return $contents;
    }

    private function assertNothingInTheClear(): void
    {
        foreach (new \RecursiveIteratorIterator(SourceScan::tree($this->dir)) as $file) {
            $path = $file->getPathname();
            self::assertStringNotContainsString(self::MARKER, (string) file_get_contents($path), $path);
        }
    }

    /** @return list<string> */
    private function files(): array
    {
        return array_values(array_filter(
            (array) @scandir($this->dir . '/backups'),
            static fn (mixed $name): bool => is_string($name) && str_starts_with($name, 'prosper202-')
        ));
    }

    public function testABackupInADirectoryRestoresEveryTable(): void
    {
        self::assertNotNull(self::$db);
        $before = self::contents(self::$db);
        self::assertGreaterThan(200, count($before), 'the whole install is compared');
        self::assertGreaterThanOrEqual(6000, $before['202_customers'][1]);

        $result = $this->runner($this->local())->run(BackupStore::MANUAL);

        self::assertSame([basename($result->location)], $this->files());
        self::assertSame(0600, fileperms($result->location) & 0777);
        self::assertSame(count($before), $result->tables);
        self::assertStringContainsString('view backup_view', implode(' ', $result->notes));
        $this->assertNothingInTheClear();
        self::assertSame($before, $this->restored($result->location));

        $run = $this->store()->runs(1)[0];
        self::assertSame(['ok', $result->location], [$run['status'], $run['location']]);
        self::assertSame(filesize($result->location), (int) $run['bytes']);
        // The command that writes plain SQL writes SQL the same content comes from.
        $key = BackupKey::find($this->dir . '/install');
        self::assertNotNull($key);
        (new DatabaseRestore($key))->decrypt($result->location, $this->dir . '/plain.sql');
        self::assertSame(0600, fileperms($this->dir . '/plain.sql') & 0777);
        self::assertStringContainsString(self::MARKER, (string) file_get_contents($this->dir . '/plain.sql'));
    }

    public function testABackupInABucketRestoresEveryTableAndTouchesNoDisk(): void
    {
        self::assertNotNull(self::$db);
        self::assertNotNull(self::$s3);
        $before = self::contents(self::$db);
        $result = $this->runner($this->s3())->run(BackupStore::MANUAL);
        $key = substr($result->location, strlen('s3://' . FakeS3::BUCKET . '/'));
        $state = self::$s3->state();
        self::assertSame($result->bytes, $state['objects'][$key] ?? null);
        self::assertSame(0, $state['uploads']);
        self::assertGreaterThan(3, count(preg_grep('/partNumber=/', $state['requests']) ?: []), 'it went up in parts');
        self::assertSame([], $this->files());
        $object = self::$s3->object($key);
        self::assertStringNotContainsString(self::MARKER, $object);
        file_put_contents($this->dir . '/fetched', $object);
        self::assertSame($before, $this->restored($this->dir . '/fetched'));

        // One smaller than a part is one request.
        $small = $this->runner($this->s3(50000000))->run(BackupStore::MANUAL);
        $key = substr($small->location, strlen('s3://' . FakeS3::BUCKET . '/'));
        self::assertSame($small->bytes, self::$s3->state()['objects'][$key]);
    }

    public function testAStorageThatFailsForAMomentIsTriedAgain(): void
    {
        self::assertNotNull(self::$s3);
        self::$s3->fail(['match' => 'partNumber=2', 'status' => 503]);
        $result = $this->runner($this->s3())->run(BackupStore::MANUAL);
        self::assertSame('ok', $this->store()->runs(1)[0]['status'], $result->location);

        // The upload was completed and only the answer was lost: the next try finds the upload gone.
        $before = count(self::$s3->state()['objects']);
        self::$s3->fail(['match' => 'backup?uploadId=', 'status' => 500, 'after' => true]);
        $this->runner($this->s3())->run(BackupStore::MANUAL);
        self::assertSame('ok', $this->store()->runs(1)[0]['status']);
        self::assertSame($before + 1, count(self::$s3->state()['objects']));
    }

    public function testAnUploadThatCannotFinishIsFailedAndLeavesNoParts(): void
    {
        self::assertNotNull(self::$s3);
        $objects = self::$s3->state()['objects'];
        self::$s3->fail(['match' => 'partNumber=3', 'status' => 500, 'times' => 3]);
        $this->assertFails($this->s3(), 'Uploading part 3 on 127.0.0.1 failed: it answered 500 InternalError');
        self::$s3->fail(['match' => 'backup?uploadId=', 'error200' => true]);
        $this->assertFails($this->s3(), 'the answer was an error');
        $this->assertFails($this->s3(100000, 'wrong'), 'answered 403 SignatureDoesNotMatch: check the access key');
        $this->assertFails($this->s3(100000, FakeS3::SECRET, 'no-such-bucket'), 'answered 404 NoSuchBucket');
        $state = self::$s3->state();
        self::assertSame(0, $state['uploads']);
        unset($objects['p202/prosper202-write-check'], $state['objects']['p202/prosper202-write-check']);
        self::assertSame($objects, $state['objects']);
        foreach ($this->store()->runs(10) as $run) {
            self::assertStringNotContainsString(FakeS3::ACCESS, (string) $run['error']);
        }
    }

    private function assertFails(Destination $destination, string $why, ?BackupRunner $runner = null): void
    {
        try {
            ($runner ?? $this->runner($destination))->run(BackupStore::MANUAL);
            self::fail('A backup that could not be made was reported as made.');
        } catch (BackupFailed $e) {
            self::assertStringContainsString($why, $e->getMessage());
        }
        $run = $this->store()->runs(1)[0];
        self::assertSame('failed', $run['status']);
        self::assertStringContainsString($why, (string) $run['error']);
        self::assertNotNull($run['finished_at']);
    }

    public function testADirectoryThatFailsLeavesNoFile(): void
    {
        // More kept free than any disk has.
        $this->assertFails(new LocalDestination($this->dir . '/backups', PHP_INT_MAX), 'MB free');
        file_put_contents($this->dir . '/a-file', '');
        $this->assertFails(new LocalDestination($this->dir . '/a-file/backups'), 'could not be made');
        self::assertSame([], $this->files());

        // The write fails half-way, as on a disk that fills.
        $failing = new class ($this->local()) implements Destination {
            private int $puts = 0;

            public function __construct(private readonly LocalDestination $real)
            {
            }

            public function kind(): string
            {
                return $this->real->kind();
            }

            public function begin(string $name): void
            {
                $this->real->begin($name);
            }

            public function put(string $bytes): void
            {
                if (++$this->puts > 3) {
                    throw new BackupFailed('is the disk full?');
                }
                $this->real->put($bytes);
            }

            public function finish(BackupKey $key): string
            {
                return $this->real->finish($key);
            }

            public function abort(): void
            {
                $this->real->abort();
            }

            public function holds(string $location): bool
            {
                return $this->real->holds($location);
            }

            public function remove(string $location): void
            {
                $this->real->remove($location);
            }
        };
        $this->assertFails($failing, 'is the disk full?');
        self::assertSame([], $this->files());
        $this->assertNothingInTheClear();
    }

    public function testARunThatWasKilledIsFailedAndClearedByTheNext(): void
    {
        self::assertNotNull(self::$db);
        mkdir($this->dir . '/backups', 0700);
        $left = $this->dir . '/backups/prosper202-20260101T000000Z-' . str_repeat('a', 32) . '.p202backup.partial';
        file_put_contents($left, 'x');
        self::$db->query("INSERT INTO 202_backup_runs (kind, status, started_at, destination) VALUES ('scheduled',"
            . " 'running', 5, 'local')");
        $this->runner($this->local())->run(BackupStore::MANUAL);
        self::assertFileDoesNotExist($left);
        [$new, $old] = $this->store()->runs(2);
        self::assertSame(['ok', 'failed'], [$new['status'], $old['status']]);
        self::assertStringContainsString('stopped before it finished', (string) $old['error']);
    }

    public function testOneBackupAtATime(): void
    {
        $other = self::connect(self::$name);
        self::assertTrue((new BackupStore(new Connection($other)))->takeLock());
        self::assertTrue($this->store()->isRunning());
        try {
            $this->runner($this->local())->run(BackupStore::MANUAL);
            self::fail('A second backup ran beside the first.');
        } catch (BackupFailed $e) {
            self::assertStringContainsString('Another backup of this install is running', $e->getMessage());
        }
        self::assertSame([], $this->store()->runs(), 'the running one\'s record is not touched');
        $other->close();
        $this->runner($this->local())->run(BackupStore::MANUAL);
        self::assertFalse($this->store()->isRunning());
    }

    public function testOldBackupsAreDeletedByKindAndOnlyAfterANewOne(): void
    {
        self::assertNotNull(self::$db);
        $this->store()->save(new BackupSettings(directory: $this->dir . '/backups', keep: 2), null, null, 1, 100);
        $upgrade = $this->runner()->run(BackupStore::UPGRADE)->location;
        $made = [];
        for ($i = 0; $i < 3; $i++) {
            $made[] = $this->runner()->run(BackupStore::MANUAL)->location;
        }
        file_put_contents($this->dir . '/backups/prosper202-notes.txt', 'the operator\'s own');
        $this->assertFails($this->local(), 'more than one place', $this->runnerWithTwoKeys());
        self::assertFileDoesNotExist($made[0]);
        self::assertFileExists($made[1]);
        self::assertFileExists($made[2]);
        self::assertFileExists($upgrade);
        self::assertCount(4, $this->files());
    }

    private function runnerWithTwoKeys(): BackupRunner
    {
        putenv(BackupKey::ENV_KEY . '=' . str_repeat('ab', 32));
        putenv(BackupKey::ENV_FILE . '=/nowhere');

        return new BackupRunner(
            static fn (): \mysqli => self::connect(self::$name),
            'test',
            true,
            null,
            $this->dir . '/install'
        );
    }

    public function testTheScheduleRunsOnceAndARequestIsAnsweredOnce(): void
    {
        self::assertNull($this->runner()->runIfDue(time()), 'nothing is set');
        $daily = new BackupSettings(true, (int) gmdate('G'), directory: $this->dir . '/backups');
        $this->store()->save($daily, null, null, 1, time());
        self::assertNotNull($this->runner()->runIfDue(time()));
        self::assertNull($this->runner()->runIfDue(time()));
        $this->store()->requestRun(time());
        self::assertNotNull($this->runner()->runIfDue(time()));
        self::assertNull($this->runner()->runIfDue(time()));
        self::assertSame(['manual', 'scheduled'], array_column($this->store()->runs(), 'kind'));
    }

    public function testTheUpgradeGoesOnOnlyWithABackupOrOnPurpose(): void
    {
        self::assertNotNull(self::$db);
        $this->store()->save(new BackupSettings(directory: $this->dir . '/a-file/backups'), null, null, 1, 100);
        file_put_contents($this->dir . '/a-file', '');
        $failed = UpgradeBackup::take(self::$db, false, $this->runner());
        self::assertFalse($failed->goOn);
        self::assertStringContainsString('so nothing was changed. The backup directory', $failed->log);
        $run = $this->store()->runs(1)[0];
        self::assertSame(['upgrade', 'failed'], [$run['kind'], $run['status']]);

        $without = UpgradeBackup::take(self::$db, true, $this->runner());
        self::assertTrue($without->goOn);
        self::assertNull($without->made);
        self::assertStringContainsString('No backup was made', $without->log);

        $this->store()->save(new BackupSettings(directory: $this->dir . '/backups'), null, null, 1, 100);
        $made = UpgradeBackup::take(self::$db, false, $this->runner());
        self::assertTrue($made->goOn);
        self::assertNotNull($made->made);
        self::assertFileExists($made->made->location);
        self::assertStringContainsString($made->made->location, $made->log);
        self::assertSame('1', (string) self::$db->query('SELECT 1')->fetch_row()[0], 'the upgrade\'s connection is'
            . ' still open');
    }

    public function testAContainersOwnDiskIsNotAPlaceForBackups(): void
    {
        $this->assertFails($this->local(), 'runs in a container', $this->runner(null, false));
    }

    public function testTheStoragesKeysAreSealedAndABadStoreStopsTheBackup(): void
    {
        self::assertNotNull(self::$db);
        self::$db->query("DELETE FROM 202_integration_secrets WHERE secret_name LIKE 'backup\\_%'");
        $settings = new BackupSettings(false, 3, Destination::S3, '', 'https://storage.example', 'r', 'bucket');
        $this->store()->save($settings, null, null, 1, 100);
        $this->assertFails($this->local(), 'are not both stored', $this->runner());
        $this->store()->save($settings, 'ACCESS-IN-THE-CLEAR', 'SECRET-IN-THE-CLEAR', 1, 100);
        self::assertSame(['ACCESS-IN-THE-CLEAR', 'SECRET-IN-THE-CLEAR'], $this->store()->storageKeys(time()));
        foreach (['202_integration_secrets', '202_integration_secret_events', '202_backup_settings'] as $table) {
            $rows = serialize(self::$db->query("SELECT * FROM $table")->fetch_all());
            self::assertStringNotContainsString('IN-THE-CLEAR', $rows, $table);
        }
        self::$db->query("UPDATE 202_integration_secrets SET sealed = REVERSE(sealed) WHERE secret_name ="
            . " 'backup_s3_secret_key'");
        $this->assertFails($this->local(), 'cannot be opened, so nothing was sent', $this->runner());
        self::$db->query("DELETE FROM 202_integration_secrets WHERE secret_name LIKE 'backup\\_%'");
    }

    public function testThePanelSaysHowEachBackupWentAndNeverShowsAKey(): void
    {
        self::assertNotNull(self::$db);
        $root = dirname(__DIR__, 2);
        foreach (['functions-ui', 'functions-account-ui', 'functions-backups-ui'] as $file) {
            require_once $root . '/202-config/' . $file . '.php';
        }
        $settings = new BackupSettings(true, 3, Destination::S3, '', 'https://one.example', 'r', 'bucket');
        $this->store()->save($settings, 'ACCESS-IN-THE-CLEAR', 'SECRET-IN-THE-CLEAR', 1, time());
        $made = $this->runner($this->local())->run(BackupStore::MANUAL);
        $this->assertFails(new LocalDestination($this->dir . '/backups', PHP_INT_MAX), 'MB free');
        ob_start();
        try {
            p202_backups_panel(self::$db, [], [], 'administration.php');
        } finally {
            $html = (string) ob_get_clean();
        }
        self::assertStringContainsString('>Kept<', $html);
        self::assertStringContainsString(htmlspecialchars($made->location), $html);
        self::assertStringContainsString('>Failed<', $html);
        self::assertStringContainsString('MB free', $html);
        self::assertSame(2, substr_count($html, '>Stored<'));
        self::assertStringNotContainsString('IN-THE-CLEAR', $html);
        self::assertStringContainsString('MB free', (string) BackupStatus::read($this->store(), time()));
        self::$db->query("DELETE FROM 202_integration_secrets WHERE secret_name LIKE 'backup\\_%'");
    }

    public function testAStoredKeyIsNotKeptForAnotherEndpoint(): void
    {
        self::assertNotNull(self::$db);
        require_once dirname(__DIR__, 2) . '/202-config/functions-backups-ui.php';
        $settings = new BackupSettings(false, 3, Destination::S3, '', 'https://one.example', 'r', 'bucket');
        $this->store()->save($settings, 'ACCESS', 'SECRET', 1, 100);
        $post = [
            'backup_action' => 'save', 'backup_hour' => '3', 'backup_keep' => '7', 'backup_destination' => 's3',
            'backup_directory' => '', 'backup_s3_endpoint' => 'https://two.example', 'backup_s3_region' => 'r',
            'backup_s3_bucket' => 'bucket', 'backup_s3_prefix' => '',
            'backup_s3_access_key' => '', 'backup_s3_secret_key' => '',
        ];
        $asShown = static function (): void {
        };
        $errors = p202_backups_posted(self::$db, 1, $post, $asShown);
        self::assertSame(['backup_s3_access_key', 'backup_s3_secret_key'], array_keys($errors));
        self::assertStringContainsString('is for https://one.example', $errors['backup_s3_secret_key']);
        self::assertSame('https://one.example', $this->store()->settings()->endpoint, 'nothing was saved');

        $errors = p202_backups_posted(self::$db, 1, ['backup_hour' => '3x', 'backup_keep' => ''] + $post, $asShown);
        self::assertArrayHasKey('backup_hour', $errors);
        self::assertArrayHasKey('backup_keep', $errors);
        self::$db->query("DELETE FROM 202_integration_secrets WHERE secret_name LIKE 'backup\\_%'");
    }

    public function testARestoreRefusesADatabaseThatIsNotEmptyAndADamagedFile(): void
    {
        self::assertNotNull(self::$db);
        $path = $this->runner($this->local())->run(BackupStore::MANUAL)->location;
        $key = BackupKey::find($this->dir . '/install');
        self::assertNotNull($key);
        $before = self::contents(self::$db);
        $target = self::connect(self::$name);
        foreach ([[$path, 'only into an empty database'], [$path, 'damaged or incomplete']] as $i => [$file, $why]) {
            if ($i === 1) {
                file_put_contents($path, substr((string) file_get_contents($path), 0, -40));
                self::$db->query('DROP DATABASE IF EXISTS `' . self::$name . '_restored`');
                self::$db->query('CREATE DATABASE `' . self::$name . '_restored`');
                $target = self::connect(self::$name . '_restored');
            }
            try {
                (new DatabaseRestore($key))->restore($file, $target);
                self::fail('It was restored.');
            } catch (BackupFailed $e) {
                self::assertStringContainsString($why, $e->getMessage());
            }
        }
        self::assertSame([], self::contents($target), 'no statement of a damaged backup ran');
        self::assertSame($before, self::contents(self::$db));
    }
}
