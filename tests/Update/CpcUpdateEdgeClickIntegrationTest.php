<?php

declare(strict_types=1);

namespace Tests\Update;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickId;
use Prosper202\Database\Connection;
use Prosper202\Update\CpcUpdate;

/**
 * Update CPC on a real server when the edge and the install both record
 * clicks: an edge click's id is above every id the install allocates, so the
 * highest id a check saw says nothing about which clicks came after it. The
 * update is bounded by the time of the check's latest click.
 *
 * @group integration
 */
final class CpcUpdateEdgeClickIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990121;
    private const EDGE = ClickId::EDGE_FIRST + 990_121;
    private const EDGE_LATE = self::EDGE + 1;
    private const FIRST = 99012101;
    private const SECOND = 99012102;
    private const CLICKS = [self::EDGE, self::EDGE_LATE, self::FIRST, self::SECOND];
    private const DAY = 1_790_035_200;

    private string $timezone = 'UTC';

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    protected function setUp(): void
    {
        self::requireScratch();
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        self::cleanUp();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        if (self::$db !== null) {
            self::cleanUp();
        }
    }

    private static function cleanUp(): void
    {
        foreach (['202_clicks', '202_clicks_spy', '202_dirty_hours', '202_attribution_rollup_dirty'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    private static function click(int $click, int $time, int $campaign = 0): void
    {
        self::q("INSERT INTO 202_clicks SET click_id = $click, user_id = " . self::USER
            . ", aff_campaign_id = $campaign, landing_page_id = 0, ppc_account_id = 0, click_cpc = 0.25,"
            . " click_payout = 1, click_lead = 0, click_time = $time");
    }

    /**
     * @param array<string, string> $filters
     * @return array<string, mixed>
     */
    private static function values(int $day, array $filters = []): array
    {
        $on = date('Y-m-d', $day);
        $parsed = CpcUpdate::parse(['from' => $on, 'to' => $on, 'cpc' => '1.00'] + $filters);
        self::assertSame([], $parsed['errors']);

        return $parsed['values'];
    }

    /** @return array<int, string> click => its CPC */
    private static function costs(): array
    {
        $costs = [];
        $rows = self::$db->query('SELECT click_id, click_cpc FROM 202_clicks WHERE click_id IN ('
            . implode(',', self::CLICKS) . ') ORDER BY click_id');
        foreach ($rows as $row) {
            $costs[(int) $row['click_id']] = (string) $row['click_cpc'];
        }

        return $costs;
    }

    public function testAClickTheInstallRecordsAfterTheCheckIsLeftAloneThoughAnEdgeClickHasAHigherId(): void
    {
        $conn = new Connection(self::$db);
        self::click(self::EDGE, self::DAY + 3600);
        self::click(self::FIRST, self::DAY + 7200);
        $values = self::values(self::DAY);

        $check = CpcUpdate::preview($conn, $values, self::USER);
        self::assertSame(
            ['matching' => 2, 'through_click_id' => self::FIRST],
            $check,
            'the latest click, not the highest id: the edge click is older'
        );

        self::click(self::SECOND, self::DAY + 9000);
        $updated = CpcUpdate::apply($conn, $values, self::USER, [
            'count' => $check['matching'], 'through' => $check['through_click_id'],
        ]);

        self::assertSame(2, $updated, 'the two clicks counted, though a third is in the range now');
        self::assertSame(
            [self::FIRST => '1.00000', self::SECOND => '0.25000', self::EDGE => '1.00000'],
            self::costs()
        );
    }

    /** The count alone does not say it: one counted click left the selection and one never counted came in. */
    public function testAClickRecordedSinceNeverStandsInForOneThatLeftTheSelection(): void
    {
        $conn = new Connection(self::$db);
        self::click(self::FIRST, self::DAY + 3600, 7);
        self::click(self::EDGE, self::DAY + 7200, 7);
        $values = self::values(self::DAY, ['aff_campaign_id' => '7']);
        $check = CpcUpdate::preview($conn, $values, self::USER);
        self::assertSame(['matching' => 2, 'through_click_id' => self::EDGE], $check);

        self::q('UPDATE 202_clicks SET aff_campaign_id = 8 WHERE click_id = ' . self::FIRST);
        self::click(self::SECOND, self::DAY + 9000, 7);

        self::assertNull(CpcUpdate::apply($conn, $values, self::USER, [
            'count' => $check['matching'], 'through' => $check['through_click_id'],
        ]));
        self::assertSame(['0.25000'], array_values(array_unique(self::costs())), 'nothing was written');
    }

    public function testAnEdgeClickThatArrivesLateWithAnEarlierTimeIsCheckedAgain(): void
    {
        $conn = new Connection(self::$db);
        self::click(self::EDGE, self::DAY + 3600);
        self::click(self::FIRST, self::DAY + 7200);
        $values = self::values(self::DAY);
        $check = CpcUpdate::preview($conn, $values, self::USER);

        self::click(self::EDGE_LATE, self::DAY + 5400);
        self::assertNull(CpcUpdate::apply($conn, $values, self::USER, [
            'count' => $check['matching'], 'through' => $check['through_click_id'],
        ]), 'it is before the latest click counted, so only the count can tell');
        self::assertSame(['0.25000'], array_values(array_unique(self::costs())), 'nothing was written');

        $again = CpcUpdate::preview($conn, $values, self::USER);
        self::assertSame(['matching' => 3, 'through_click_id' => self::FIRST], $again);
        self::assertSame(3, CpcUpdate::apply($conn, $values, self::USER, [
            'count' => $again['matching'], 'through' => $again['through_click_id'],
        ]));
    }

    public function testAConfirmWhoseLatestClickIsGoneIsCheckedAgain(): void
    {
        $conn = new Connection(self::$db);
        self::click(self::EDGE, self::DAY + 3600);
        self::click(self::FIRST, self::DAY + 7200);
        $values = self::values(self::DAY);
        self::q('DELETE FROM 202_clicks WHERE click_id = ' . self::FIRST);

        self::assertNull(CpcUpdate::apply($conn, $values, self::USER, ['count' => 1, 'through' => self::FIRST]));
        self::assertSame([self::EDGE => '0.25000'], self::costs());
    }

    public function testACheckOfNothingUpdatesNothing(): void
    {
        $conn = new Connection(self::$db);
        $values = self::values(self::DAY);
        $check = CpcUpdate::preview($conn, $values, self::USER);
        self::assertSame(['matching' => 0, 'through_click_id' => 0], $check);

        self::click(self::EDGE, self::DAY + 3600);
        self::assertSame(0, CpcUpdate::apply($conn, $values, self::USER, ['count' => 0, 'through' => 0]));
        self::assertSame([self::EDGE => '0.25000'], self::costs(), 'recorded after the check');
    }

    /** A check of today counts its own second whole, so no click counted later shares the latest one's time. */
    public function testACheckOfTodayCountsTheSecondItWasAskedIn(): void
    {
        $conn = new Connection(self::$db);
        $now = time();
        self::click(self::FIRST, $now);
        $values = self::values($now);

        $check = CpcUpdate::preview($conn, $values, self::USER);

        self::assertSame(['matching' => 1, 'through_click_id' => self::FIRST], $check);
        $after = time();
        self::assertGreaterThan($now, $after, 'the check answers once the click\'s second is over');
        self::click(self::EDGE, $after);
        self::assertSame(1, CpcUpdate::apply($conn, $values, self::USER, ['count' => 1, 'through' => self::FIRST]));
        self::assertSame([self::FIRST => '1.00000', self::EDGE => '0.25000'], self::costs());
    }
}
