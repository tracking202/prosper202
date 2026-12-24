<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;

/**
 * The 1.9.5 step rebuilds 202_dataengine and partitions it by week, on every
 * server that can: on MySQL 8 it read the missing partition plugin as "cannot"
 * and left the table in one piece. The whole ladder runs, from 1.9.5 up.
 *
 * @group integration
 */
final class OldReleasePartitionsUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    public static function setUpBeforeClass(): void
    {
        if (self::connectScratch()) {
            self::reinstall();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::reinstall();
            self::$db->close();
            self::$db = null;
        }
    }

    public function testAnUpgradeFrom195PartitionsTheReportTable(): void
    {
        self::requireScratch();
        self::assertSame(0, self::partitions('202_dataengine'), 'in one piece before');
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => '1.9.5']);

        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/ladder-runner.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($proc);
        $out = trim((string) stream_get_contents($pipes[1]));
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), $err);
        self::assertSame('RETURNED true', $out, $err);
        self::assertStringNotContainsString('Prosper202 upgrade', $err);

        // This step cuts one week more than the installer.
        self::assertSame(159, self::partitions('202_dataengine'));
        self::assertSame(
            0,
            self::partitions('202_clicks'),
            'the tables the release already had are not copied unasked'
        );
    }

    private static function partitions(string $table): int
    {
        $found = self::$db->query('SELECT COUNT(PARTITION_NAME) FROM INFORMATION_SCHEMA.PARTITIONS'
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'");
        self::assertInstanceOf(\mysqli_result::class, $found);

        return (int) $found->fetch_row()[0];
    }

    /** The schema as SchemaInstaller makes it: the ladder's old steps change tables this release already has. */
    private static function reinstall(): void
    {
        $found = self::$db->query('SHOW TABLES');
        self::assertInstanceOf(\mysqli_result::class, $found);
        self::q('SET SESSION foreign_key_checks = 0');
        foreach (array_column($found->fetch_all(MYSQLI_NUM), 0) as $table) {
            self::q("DROP TABLE `$table`");
        }
        self::q('SET SESSION foreign_key_checks = 1');
        self::q("SET SESSION sql_mode=''");
        (new \Prosper202\Database\SchemaInstaller(self::$db))->install();
        self::q(self::$strict);
    }
}
