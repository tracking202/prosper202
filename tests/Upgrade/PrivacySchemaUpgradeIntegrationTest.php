<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;

/**
 * What 1.9.83 adds for privacy, taken off an installed schema and put back by
 * the ladder: every table named here is then the installer's, column for
 * column and key for key.
 *
 * @group integration
 */
final class PrivacySchemaUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    /** table => what a 1.9.82 install lacks: its columns and keys, or null for the whole table */
    private const ADDED = [
        '202_click_consent_states' => null,
        '202_conversion_logs' => ['consent_state'],
        '202_identity_signals' => ['withdrawn_at', 'key_no', 'KEY withdrawn'],
        '202_identity_keys' => ['hash_key_no', 'old_hash_key', 'hash_rotated_at'],
        '202_click_consent_refusals' => ['KEY refused_at'],
        '202_ip_retention' => null,
        '202_privacy_requests' => null,
        '202_clicks_visitor' => ['KEY user_time'],
        '202_users_pref' => ['user_retention_clicks_days', 'user_retention_conversions_days', 'user_retention_ips_days',
            'user_retention_identity_days', 'user_retention_deliveries_days'],
    ];

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    /** @return array<string, array<string, string>> */
    private static function schema(): array
    {
        $in = "'" . implode("','", array_keys(self::ADDED)) . "'";
        $schema = [];
        $columns = self::requireScratch()->query("SELECT TABLE_NAME AS t, COLUMN_NAME AS n, CONCAT_WS('|', ORDINAL_POSITION, COLUMN_TYPE,
            IS_NULLABLE, IFNULL(COLUMN_DEFAULT, '-'), IFNULL(COLLATION_NAME, '-'), EXTRA) AS d
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($in) ORDER BY t, ORDINAL_POSITION");
        $keys = self::requireScratch()->query("SELECT TABLE_NAME AS t, CONCAT('KEY ', INDEX_NAME) AS n,
            CONCAT(MAX(NON_UNIQUE), '|', GROUP_CONCAT(COLUMN_NAME, IFNULL(SUB_PART, '') ORDER BY SEQ_IN_INDEX)) AS d
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($in) GROUP BY t, INDEX_NAME ORDER BY t, n");
        foreach ([...$columns->fetch_all(MYSQLI_ASSOC), ...$keys->fetch_all(MYSQLI_ASSOC)] as $row) {
            $schema[$row['t']][$row['n']] = $row['d'];
        }

        return $schema;
    }

    private static function takeOff(): void
    {
        foreach (self::ADDED as $table => $parts) {
            if ($parts === null) {
                self::q("DROP TABLE `$table`");
                continue;
            }
            // Keys first: dropping a column takes it out of its keys.
            usort($parts, static fn (string $a, string $b): int => str_starts_with($b, 'KEY ') <=> str_starts_with($a, 'KEY '));
            foreach ($parts as $part) {
                self::q("ALTER TABLE `$table` DROP " . (str_starts_with($part, 'KEY ') ? 'KEY `' . substr($part, 4) : "COLUMN `$part") . '`');
            }
        }
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => '1.9.82']);
    }

    private static function upgrade(): void
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/ladder-runner.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            getenv()
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertNotSame(2, proc_close($proc), "the runner could not set up: $err");
        self::assertSame('RETURNED true', trim($out), $err);
        self::assertStringNotContainsString('Prosper202 upgrade', $err, 'a rung that converged logs nothing');
    }

    public function testAnUpgradedInstallHasTheInstalledSchema(): void
    {
        $installed = self::schema();
        foreach (self::ADDED as $table => $parts) {
            foreach ($parts ?? [] as $part) {
                self::assertArrayHasKey($part, $installed[$table], "$table is installed with $part");
            }
            self::assertArrayHasKey($table, $installed);
        }
        self::takeOff();
        self::assertNotSame($installed, self::schema());
        self::upgrade();
        self::assertSame($installed, self::schema());
        self::q("UPDATE 202_version SET version = '1.9.82'");
        self::upgrade();
        self::assertSame($installed, self::schema(), 'a second run changes nothing');
    }
}
