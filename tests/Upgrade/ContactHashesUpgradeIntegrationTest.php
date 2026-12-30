<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;

/**
 * The 1.9.83 -> 1.9.84 rung makes the table of hashes sent with a sale as the
 * installer does, and a rerun keeps what is in it.
 *
 * @group integration
 */
final class ContactHashesUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public function testTheRungMakesTheTableAndKeepsItsRows(): void
    {
        self::requireScratch();
        $versions = self::rows('SELECT version FROM 202_version');
        $installed = self::shape('202_conversion_contact_hashes');
        self::assertCount(6, $installed);
        self::q('DROP TABLE 202_conversion_contact_hashes');
        try {
            foreach ([0, 1] as $kept) {
                self::q('DELETE FROM 202_version');
                self::row('202_version', ['version' => '1.9.83']);
                [$out, $err] = self::upgrade();
                self::assertSame('RETURNED true', $out, $err);
                self::assertStringNotContainsString('Prosper202 upgrade', $err);
                self::assertSame($installed, self::shape('202_conversion_contact_hashes'));
                self::assertCount($kept, self::rows('SELECT 1 FROM 202_conversion_contact_hashes'));
                self::assertSame([['version' => '1.9.84']], self::rows('SELECT version FROM 202_version'));
                if ($kept === 0) {
                    self::q("INSERT INTO 202_conversion_contact_hashes SET conv_id = 1, kind = 'email',"
                        . " digest = REPEAT('a', 32),"
                        . ' position = 0, user_id = 1, stored_at = 1');
                }
            }
        } finally {
            self::q('DELETE FROM 202_conversion_contact_hashes');
            self::q('DELETE FROM 202_version');
            foreach ($versions as $version) {
                self::row('202_version', $version);
            }
        }
    }

    /** @return list<array<string, string|null>> */
    private static function rows(string $sql): array
    {
        $result = self::$db->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $result, (string) self::$db->error);

        return $result->fetch_all(MYSQLI_ASSOC);
    }

    /** @return list<array<string, string|null>> */
    private static function shape(string $table): array
    {
        return self::rows('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME,'
            . ' COLUMN_KEY FROM information_schema.COLUMNS'
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' ORDER BY COLUMN_NAME");
    }

    /** @return array{string, string} what the runner printed, and what was logged */
    private static function upgrade(): array
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/ladder-runner.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            getenv()
        );
        self::assertIsResource($proc);
        $said = [trim((string) stream_get_contents($pipes[1])), (string) stream_get_contents($pipes[2])];
        self::assertNotSame(2, proc_close($proc), $said[1]);

        return $said;
    }
}
