<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Alerts\MysqlAlertStore;
use Prosper202\Database\Connection;

/**
 * The 1.9.83 -> 1.9.84 rung makes the link check's tables and its switches,
 * the Telegram switch, and the weekly brief's and Home's offers' tables, as
 * the installer does: the check on for an account that kept its alert
 * settings, and nothing that opens an offer or switches a rule.
 *
 * @group integration
 */
final class LinkChecksUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 991301;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public function testTheRungMakesTheTablesAndSwitchesAndKeepsWhatIsThere(): void
    {
        self::requireScratch();
        $versions = self::rows('SELECT version FROM 202_version');
        $tables = ['202_alert_settings', '202_link_checks', '202_link_rule_switches', '202_weekly_briefs',
            '202_home_offers', '202_home_offer_answers'];
        $installed = array_map(self::shape(...), $tables);
        self::assertSame([13, 18, 4, 8, 5, 5], array_map(count(...), $installed));
        self::q('DROP TABLE 202_link_checks, 202_link_rule_switches, 202_weekly_briefs,'
            . ' 202_home_offers, 202_home_offer_answers');
        self::q('ALTER TABLE 202_alert_settings DROP check_links, DROP open_offer_links, DROP switch_off_dead_rules,'
            . ' DROP notify_telegram');
        self::q('INSERT INTO 202_alert_settings SET user_id = ' . self::USER . ', gap_multiple = 7, updated_at = 1');
        $store = new MysqlAlertStore(new Connection(self::$db));
        $before = $store->settings(self::USER);
        self::assertSame(
            [7, true, false, false],
            [$before->gapMultiple, $before->checkLinks, $before->openOfferLinks, $before->switchOffDeadRules]
        );
        try {
            foreach ([0, 1] as $rerun) {
                self::q('DELETE FROM 202_version');
                self::row('202_version', ['version' => '1.9.83']);
                [$out, $err] = self::upgrade();
                self::assertSame('RETURNED true', $out, $err);
                self::assertStringNotContainsString('Prosper202 upgrade', $err);
                self::assertSame($installed, array_map(self::shape(...), $tables));
                self::assertSame([['version' => '1.9.84']], self::rows('SELECT version FROM 202_version'));
                $kept = $store->settings(self::USER);
                self::assertSame(
                    [7, true, $rerun === 1, false],
                    [$kept->gapMultiple, $kept->checkLinks, $kept->openOfferLinks, $kept->switchOffDeadRules]
                );
                self::q('UPDATE 202_alert_settings SET open_offer_links = 1 WHERE user_id = ' . self::USER);
            }
        } finally {
            self::q('DELETE FROM 202_alert_settings WHERE user_id = ' . self::USER);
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
