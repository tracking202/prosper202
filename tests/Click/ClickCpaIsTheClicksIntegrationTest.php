<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;

/**
 * A CPA click's conversion costs the CPA its tracker had when the click was
 * recorded, whatever becomes of the tracker (documentation/invariants/
 * schema.md, SCHEMA-27). dl.php stores it in the click's 202_cpa_trackers
 * row; the readers take it from there (ClickCpa) and fall back to the
 * tracker only for a row written before 1.9.81.
 *
 * The click is written with dl.php's own statement, read out of dl.php, and
 * read back with the pixel's read (p202PixelClickSql()).
 *
 * @group integration
 */
final class ClickCpaIsTheClicksIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990327;
    private const CLICK = 990327001;
    private const OLD_CLICK = 990327002;
    private const PUBLIC_ID = 99032701;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../202-config/static-endpoint-helpers.php';
        self::connectScratch();
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::clear();
    }

    protected function tearDown(): void
    {
        if (self::$db !== null) {
            self::clear();
        }
    }

    private static function clear(): void
    {
        foreach ([self::CLICK, self::OLD_CLICK] as $click) {
            self::q("DELETE FROM 202_clicks WHERE click_id = $click");
            self::q("DELETE FROM 202_cpa_trackers WHERE click_id = $click");
        }
        self::q('DELETE FROM 202_trackers WHERE user_id = ' . self::USER);
    }

    private static function tracker(string $cpa): int
    {
        return self::insert('INSERT INTO 202_trackers SET user_id = ' . self::USER . ', tracker_id_public = ' . self::PUBLIC_ID
            . ", aff_campaign_id = 0, text_ad_id = 0, ppc_account_id = 0, landing_page_id = 0, click_cpa = '$cpa',"
            . ' click_cloaking = 0, tracker_time = 1');
    }

    private static function click(int $clickId): void
    {
        self::q("SET SESSION sql_mode=''");
        self::q("INSERT INTO 202_clicks SET click_id = $clickId, user_id = " . self::USER . ', aff_campaign_id = 0, click_time = ' . time());
    }

    /** dl.php's INSERT into 202_cpa_trackers, with its values. */
    private static function recordedByDl(int $clickId, string $cpa): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/tracking202/redirect/dl.php');
        self::assertSame(1, preg_match('/\$insert_sql = ("INSERT INTO 202_cpa_trackers.*?);\n/s', $source, $m), 'dl.php writes 202_cpa_trackers');
        $mysql = ['click_id' => (string) $clickId, 'click_cpa' => $cpa];
        $dlTrackerId = self::PUBLIC_ID;
        $sql = eval('return ' . $m[1] . ';');
        unset($mysql, $dlTrackerId);
        self::q("SET SESSION sql_mode=''");
        self::q($sql);
    }

    private static function cpaOf(int $clickId): ?string
    {
        $row = self::$db->query(p202PixelClickSql($clickId))->fetch_assoc();

        return $row['click_cpa'] ?? null;
    }

    public function testTheCpaIsTheOneAgreedWhenTheClickHappened(): void
    {
        $tracker = self::tracker('1.25000');
        self::click(self::CLICK);
        self::recordedByDl(self::CLICK, '1.25000');

        self::q("UPDATE 202_trackers SET click_cpa = '3.00000' WHERE tracker_id = $tracker");
        $this->assertSame('1.25000', self::cpaOf(self::CLICK), 'a later change of the tracker\'s CPA');

        self::q("DELETE FROM 202_trackers WHERE tracker_id = $tracker");
        $this->assertSame('1.25000', self::cpaOf(self::CLICK), 'the tracker deleted');
    }

    public function testARowFromBeforeFallsBackToTheTracker(): void
    {
        self::tracker('2.50000');
        self::click(self::OLD_CLICK);
        self::q('INSERT INTO 202_cpa_trackers SET click_id = ' . self::OLD_CLICK . ', tracker_id_public = ' . self::PUBLIC_ID);

        $this->assertSame('2.50000', self::cpaOf(self::OLD_CLICK));
    }

    /** Every read of 202_cpa_trackers takes the CPA through ClickCpa, not the tracker's alone. */
    public function testEveryReaderTakesTheClicksCpa(): void
    {
        $skip = ['tracking202/redirect/dl.php', '202-config/Click/ClickRetention.php', '202-config/Click/ClickCpa.php',
            '202-config/functions-upgrade.php', '202-config/Database/Tables/TrackingTables.php', '202-config/Database/Schema/TableRegistry.php',
            '202-config/Setup/RecordPublicId.php'];
        $readers = 0;
        foreach (\Tests\Support\SourceScan::phpFiles() as $path => $source) {
            if (in_array($path, $skip, true) || !str_contains($source, '202_cpa_trackers')) {
                continue;
            }
            $readers++;
            $this->assertStringContainsString('ClickCpa::sql(', $source, $path);
            $this->assertDoesNotMatchRegularExpression('/\b\w+\.`?click_cpa\b/', $source, "$path reads a tracker's CPA directly");
        }
        $this->assertSame(2, $readers, 'connect2.php and static-endpoint-helpers.php');
    }
}
