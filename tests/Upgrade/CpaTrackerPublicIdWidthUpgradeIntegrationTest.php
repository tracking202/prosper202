<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Tables\TrackingTables;

/**
 * 202_cpa_trackers.tracker_id_public names the tracker a CPA click came
 * through, and the click path reads that tracker's click_cpa by it
 * (connect2.php, p202RecordLegacyConversion()). As int unsigned it stored a
 * public id of 2^32 or more as 4294967295 under the click path's empty
 * sql_mode, and the join then read the CPA of whichever tracker holds
 * 4294967295 (documentation/invariants/schema.md, SCHEMA-16). The 1.9.80 ->
 * 1.9.81 rung widens it to 202_trackers' own type
 * (_upgrade_cpa_tracker_public_id_width()); the rows already there keep
 * their value, and a second run changes nothing.
 *
 * @group integration
 */
final class CpaTrackerPublicIdWidthUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990981;
    private const CLICK = 990981777;
    private const KEPT_CLICK = 990981778;
    private const WIDE = 5000000000;
    private const CLAMPED = 4294967295;

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $found = self::$db->query('SELECT version FROM 202_version');
        $rows = $found instanceof \mysqli_result ? $found->fetch_all(MYSQLI_ASSOC) : [];
        self::$versions = array_column($rows, 'version');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        self::clear();
        self::q('ALTER TABLE 202_cpa_trackers MODIFY COLUMN ' . self::declared());
        self::q('DELETE FROM 202_version');
        foreach (self::$versions ?? [] as $version) {
            self::row('202_version', ['version' => $version]);
        }
        self::$db->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::clear();
        self::q('ALTER TABLE 202_cpa_trackers MODIFY COLUMN ' . self::declared());
    }

    private static function clear(): void
    {
        self::q('DELETE FROM 202_cpa_trackers WHERE click_id IN (' . self::CLICK . ', ' . self::KEPT_CLICK . ')');
        self::q('DELETE FROM 202_trackers WHERE user_id = ' . self::USER);
    }

    private static function declared(): string
    {
        return SchemaReconciler::requiredColumns(TrackingTables::cpaTrackers())['tracker_id_public'];
    }

    private static function shape(): string
    {
        return (string) self::$db->query('SHOW CREATE TABLE 202_cpa_trackers')->fetch_row()[1];
    }

    /** As the click path writes: the pages run under an empty sql_mode, and dl.php's statement. */
    private static function underTheClickPath(string $sql): void
    {
        self::q("SET SESSION sql_mode=''");
        try {
            self::q($sql);
        } finally {
            self::q("SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        }
    }

    private static function tracker(int $publicId, string $cpa): void
    {
        self::q('INSERT INTO 202_trackers SET user_id = ' . self::USER . ", tracker_id_public = $publicId,"
            . " aff_campaign_id = 0, text_ad_id = 0, ppc_account_id = 0, landing_page_id = 0, click_cpa = '$cpa',"
            . ' click_cloaking = 0, tracker_time = 1');
    }

    /** The CPA the click path reads for a click: p202RecordLegacyConversion()'s join. */
    private static function cpaOf(int $clickId): ?string
    {
        $row = self::$db->query('SELECT t.click_cpa FROM 202_cpa_trackers AS cp
            LEFT JOIN 202_trackers AS t ON t.tracker_id_public = cp.tracker_id_public AND t.user_id = ' . self::USER
            . ' WHERE cp.click_id = ' . $clickId)->fetch_row();

        return $row === null ? null : ($row[0] === null ? null : (string) $row[0]);
    }

    /** @return array{string, string} */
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
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertNotSame(2, proc_close($proc), "the runner could not set up: $err");

        return [trim($out), $err];
    }

    private static function stored(string $version): void
    {
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => $version]);
    }

    public function testACpaClickPastTwoToThe32ReadsItsOwnTrackersCost(): void
    {
        self::tracker(self::WIDE, '1.25');
        self::tracker(self::CLAMPED, '9.99');

        self::underTheClickPath('INSERT INTO 202_cpa_trackers SET click_id = ' . self::CLICK
            . ', tracker_id_public = ' . self::WIDE);

        $this->assertSame('1.25000', self::cpaOf(self::CLICK), 'the CPA of the tracker clicked, not of the one holding 4294967295');
    }

    public function testTheRungWidensTheColumnAsTheInstallerMakesIt(): void
    {
        $fresh = self::shape();

        self::q('ALTER TABLE 202_cpa_trackers MODIFY COLUMN `tracker_id_public` int(11) unsigned NOT NULL');
        self::tracker(self::CLAMPED, '9.99');
        self::q('INSERT INTO 202_cpa_trackers SET click_id = ' . self::KEPT_CLICK . ', tracker_id_public = ' . self::CLAMPED);
        self::assertNotSame($fresh, self::shape(), 'the table is the 1.9.80 one');
        self::stored('1.9.80');

        [$out, $err] = self::upgrade();

        self::assertSame('RETURNED true', $out, $err);
        self::assertStringNotContainsString('Prosper202 upgrade', $err, 'a rung that converged logs nothing');
        self::assertSame('1.9.81', (string) self::$db->query('SELECT version FROM 202_version')->fetch_row()[0]);
        self::assertSame($fresh, self::shape(), 'the upgraded table is the installed one');
        self::assertSame('9.99000', self::cpaOf(self::KEPT_CLICK), 'a row already there keeps the tracker it names');

        self::tracker(self::WIDE, '1.25');
        self::underTheClickPath('INSERT INTO 202_cpa_trackers SET click_id = ' . self::CLICK
            . ', tracker_id_public = ' . self::WIDE);
        self::assertSame('1.25000', self::cpaOf(self::CLICK));

        self::stored('1.9.80');
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertStringNotContainsString('Prosper202 upgrade', $err);
        self::assertSame($fresh, self::shape());
        self::assertSame('1.25000', self::cpaOf(self::CLICK));
        self::assertSame('9.99000', self::cpaOf(self::KEPT_CLICK));
    }
}
