<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Click\RotatorRoute;
use Prosper202\Database\Connection;

/**
 * MONEY-32 (documentation/invariants/money.md): every write of a click's CPC
 * or value into its Spy view row holds what 202_clicks holds, on a real
 * server under a strict sql_mode. The largest CPC a tracker, a CPA or a bid
 * gives (99.99999) and the largest value a click carries into a re-click
 * (999999.99999) go through each writer: a new click, a re-click of a lead
 * (a new visit, and one in the same second), a repair of a click's visits,
 * the tracking template's fill, and a CPA conversion's cost. On 1.9.80's
 * decimal(4,2) and decimal(8,2) copies each of these failed the write under
 * a strict sql_mode and stored the copy cut under an empty one.
 *
 * @group integration
 */
final class ClickMoneyCopiesIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990932;
    private const CLICK = 99093201;
    private const CPC = '99.99999';
    private const VALUE = '999999.99999';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        require_once dirname(__DIR__, 2) . '/202-config/static-endpoint-helpers.php';
        self::cleanUp();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
    }

    private static function cleanUp(): void
    {
        foreach (
            [
                '202_clicks', '202_clicks_spy', '202_clicks_advance', '202_clicks_tracking', '202_clicks_rotator',
                '202_clicks_record', '202_clicks_site', '202_attribution_rollup_dirty_clicks', '202_click_latest_visits',
                '202_attribution_rollup_dirty_hours',
            ] as $table
        ) {
            self::$db?->query("DELETE FROM $table WHERE click_id = " . self::CLICK);
        }
    }

    private static function repo(): MysqlClickRepository
    {
        return new MysqlClickRepository(new Connection(self::requireScratch()));
    }

    private static function record(int $time, string $cpc, string $payout = '0'): ClickRecord
    {
        return new ClickRecord(
            clickId: self::CLICK,
            userId: self::USER,
            clickTime: $time,
            affCampaignId: 7,
            ppcAccountId: 3,
            clickCpc: $cpc,
            clickPayout: $payout,
            ipId: 13,
            recordsCampaignRows: false,
            // A redirector's click: only the redirector re-clicks one.
            rotator: new RotatorRoute(7, 8, 9),
        );
    }

    /** @return list<array{string, string, string, string}> each visit's [click_time, cpc, payout, lead], 202_clicks then the Spy row */
    private static function rows(string $table): array
    {
        return self::$db->query("SELECT click_time, click_cpc, click_payout, click_lead FROM $table WHERE click_id = "
            . self::CLICK . ' ORDER BY click_time')->fetch_all();
    }

    private static function assertTheSpyRowsAreTheClicks(string $after): void
    {
        $clicks = self::rows('202_clicks');
        self::assertNotSame([], $clicks, "$after: no click row");
        self::assertSame($clicks, self::rows('202_clicks_spy'), "$after: the Spy copy is not the click");
    }

    public function testANewClickAndAReClickOfALeadAtTheLargestValues(): void
    {
        $time = time() - 600;
        self::repo()->recordClick(self::record($time, self::CPC, self::VALUE), static fn (): int => 51);
        self::assertSame([[(string) $time, self::CPC, self::VALUE, '0']], self::rows('202_clicks_spy'));
        self::assertTheSpyRowsAreTheClicks('a new click');

        // A lead worth the most a click holds, as the ledger leaves it; its
        // re-click carries that value into the new visit's rows.
        self::q('UPDATE 202_clicks SET click_lead = 1, click_payout = ' . self::VALUE . ' WHERE click_id = ' . self::CLICK);
        self::q('UPDATE 202_clicks_spy SET click_lead = 1, click_payout = ' . self::VALUE . ' WHERE click_id = ' . self::CLICK);
        self::repo()->recordReClick(self::record($time + 300, '0.5'), static fn (): int => 52);
        self::assertCount(2, self::rows('202_clicks_spy'));
        self::assertSame([self::CPC, self::VALUE, '1'], array_slice(self::rows('202_clicks_spy')[1], 1), 'the re-click: the first visit\'s cost, the lead\'s value');
        self::assertTheSpyRowsAreTheClicks('a re-click of a lead');

        // A second request in the same second rewrites that visit's rows.
        self::repo()->recordReClick(self::record($time + 300, '0.75'), static fn (): int => 53);
        self::assertTheSpyRowsAreTheClicks('a re-click in the same second');

        // The repair of a click's visits writes the first visit's cost and the value onto each.
        self::q('UPDATE 202_clicks_spy SET click_cpc = 1, click_payout = 1 WHERE click_id = ' . self::CLICK);
        self::q('UPDATE 202_clicks SET click_cpc = 1 WHERE click_id = ' . self::CLICK . ' AND click_time > ' . $time);
        self::assertSame('repaired', self::repo()->repairVisits(self::CLICK)['outcome']);
        self::assertSame([self::CPC, self::CPC], array_column(self::rows('202_clicks_spy'), 1));
        self::assertTheSpyRowsAreTheClicks('a repair');
    }

    public function testATemplatesCostAndACpaConversionsCostAtTheLargestCpc(): void
    {
        $time = time() - 600;
        self::repo()->recordClick(self::record($time, '0'), static fn (): int => 51);

        self::repo()->fillFromTemplate(self::record($time, self::CPC));
        self::assertSame(self::CPC, self::rows('202_clicks_spy')[0][1]);
        self::assertTheSpyRowsAreTheClicks('the tracking template\'s fill');

        self::q('UPDATE 202_clicks SET click_cpc = 0 WHERE click_id = ' . self::CLICK);
        self::q('UPDATE 202_clicks_spy SET click_cpc = 0 WHERE click_id = ' . self::CLICK);
        $log = (string) tempnam(sys_get_temp_dir(), 'p202-cpa-');
        $saved = ini_get('error_log');
        ini_set('error_log', $log);
        try {
            self::assertTrue(p202ApplyConversionClickSide(self::$db, self::CLICK, self::CPC));
            self::assertSame('', (string) file_get_contents($log), 'the Spy copy\'s update failed');
        } finally {
            ini_set('error_log', $saved === false ? '' : $saved);
            @unlink($log);
        }
        self::assertSame(self::CPC, self::rows('202_clicks_spy')[0][1]);
        self::assertTheSpyRowsAreTheClicks('a CPA conversion\'s cost');
    }
}
