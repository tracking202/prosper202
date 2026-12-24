<?php

declare(strict_types=1);

namespace Tests\Setup;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Setup\ProgressPanel;
use Prosper202\Setup\SetupProgress;
use Prosper202\Setup\TestAccount;
use Prosper202\Setup\TrackingCheck\TrackingCheck;

require_once dirname(__DIR__, 2) . '/202-config/functions-ui.php';

/**
 * Each step of "Get started" ticks on the account's own record of its kind
 * and on nothing else, against a real database.
 *
 * @group integration
 */
final class SetupProgressIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 5423;
    private const OTHER = 5424;
    private const TEST_ACCOUNT = TestAccount::BASE + self::USER;
    private const AT = 1790000000;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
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
        foreach (['202_ppc_networks', '202_ppc_accounts', '202_aff_networks', '202_aff_campaigns', '202_landing_pages', '202_rotators', '202_trackers', '202_clicks', '202_conversion_logs'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ', ' . self::TEST_ACCOUNT . ')');
        }
    }

    /** @return array<string, mixed> */
    private static function read(): array
    {
        return SetupProgress::read(new Connection(self::requireScratch()), self::USER);
    }

    /** @return int the account made under the source */
    private static function source(int $sourceOwner, int $deleted = 0): int
    {
        self::q("INSERT INTO 202_ppc_networks SET user_id = $sourceOwner, ppc_network_name = 'Source', ppc_network_deleted = $deleted, ppc_network_time = 0");
        self::q('INSERT INTO 202_ppc_accounts SET user_id = ' . self::USER . ', ppc_network_id = ' . self::$db->insert_id
            . ", ppc_account_name = 'Account <1>', ppc_account_deleted = 0, ppc_account_time = 0");

        return (int) self::$db->insert_id;
    }

    /** @return int the campaign made under the category */
    private static function campaign(int $categoryOwner, int $deleted = 0): int
    {
        self::q("INSERT INTO 202_aff_networks SET user_id = $categoryOwner, aff_network_name = 'Category', aff_network_deleted = $deleted, aff_network_time = 0");
        $category = self::$db->insert_id;
        self::q("SET SESSION sql_mode = ''");
        self::q('INSERT INTO 202_aff_campaigns SET user_id = ' . self::USER . ", aff_network_id = $category, aff_campaign_name = 'Offer', aff_campaign_url = 'https://offer.example', aff_campaign_deleted = 0");
        $campaign = (int) self::$db->insert_id;
        self::q(self::$strict);

        return $campaign;
    }

    private static function landingPage(int $userId): int
    {
        self::q("SET SESSION sql_mode = ''");
        self::q("INSERT INTO 202_landing_pages SET user_id = $userId, landing_page_nickname = 'Page', landing_page_url = 'https://page.example', landing_page_type = 1, landing_page_deleted = 0");
        $page = (int) self::$db->insert_id;
        self::q(self::$strict);

        return $page;
    }

    private static function redirector(int $userId): int
    {
        self::q("SET SESSION sql_mode = ''");
        self::q("INSERT INTO 202_rotators SET user_id = $userId, public_id = 78, name = 'Redirector'");
        $redirector = (int) self::$db->insert_id;
        self::q(self::$strict);

        return $redirector;
    }

    /** @return array{bool, int|null} whether the link step is done, and the tracker it names */
    private static function linkStep(): array
    {
        $step = array_column(self::read()['steps'], null, 'id')['link'];

        return [$step['done'], $step['tracker_id']];
    }

    private static function conversion(int $userId, int $clickId, int $at, int $deleted = 0, string $set = ''): void
    {
        self::q("SET SESSION sql_mode = ''");
        self::q("INSERT INTO 202_conversion_logs SET user_id = $userId, click_id = $clickId, conv_time = $at, click_time = $at, deleted = $deleted, dedupe_key = 'k$clickId$at'$set");
        self::q(self::$strict);
    }

    private static function click(int $userId, int $clickId, int $at, int $lead = 0): void
    {
        self::q("SET SESSION sql_mode = ''");
        self::q("INSERT INTO 202_clicks SET user_id = $userId, click_id = $clickId, click_time = $at, click_lead = $lead");
        self::q(self::$strict);
    }

    /** @param array<string, int> $names the records the link names, by column */
    private static function link(int $userId, array $names): int
    {
        self::q("SET SESSION sql_mode = ''");
        self::q("INSERT INTO 202_trackers SET user_id = $userId, tracker_id_public = 77"
            . implode('', array_map(static fn (string $column, int $id): string => ", $column = $id", array_keys($names), $names)));
        $tracker = (int) self::$db->insert_id;
        self::q(self::$strict);

        return $tracker;
    }

    public function testEachStepTicksInTurnAndNextNamesTheOneLeft(): void
    {
        $seen = [];
        $note = static function () use (&$seen): void {
            $progress = self::read();
            $seen[] = [$progress['done'], $progress['next'], $progress['complete'], $progress['activated']];
        };
        $note();
        self::source(self::USER);
        $note();
        $campaign = self::campaign(self::USER);
        $note();
        self::link(self::USER, ['aff_campaign_id' => $campaign]);
        $note();
        self::click(self::USER, 91000001, self::AT + 9);
        self::click(self::USER, 91000002, self::AT);
        $note();
        self::conversion(self::TEST_ACCOUNT, 91000003, self::AT + 20);
        $note();
        self::assertSame([
            [0, 'traffic_source', false, false], [1, 'campaign', false, false], [2, 'link', false, false],
            [3, 'click', false, false], [4, 'conversion', false, false], [5, null, true, false],
        ], $seen);

        $steps = array_column(self::read()['steps'], null, 'id');
        self::assertSame([91000002, self::AT], [$steps['click']['click_id'], $steps['click']['at']], 'the first by its time, not its id');
        self::assertSame([SetupProgress::TEST, self::AT + 20], [$steps['conversion']['from'], $steps['conversion']['at']]);

        self::conversion(self::USER, 91000001, self::AT + 40);
        $progress = self::read();
        self::assertSame([true, self::AT + 40, SetupProgress::REAL], [$progress['activated'], $progress['activated_at'], $progress['steps'][4]['from']]);
    }

    public function testRemovedOrAnotherAccountsRecordsTickNothing(): void
    {
        self::source(self::USER, 1);
        self::source(self::OTHER);
        self::campaign(self::USER, 1);
        self::campaign(self::OTHER);
        self::link(self::OTHER, []);
        self::click(self::OTHER, 91000011, self::AT);
        self::click(self::TEST_ACCOUNT, 91000012, self::AT);
        self::conversion(self::OTHER, 91000011, self::AT);
        self::conversion(self::USER, 91000013, self::AT, 1);
        self::assertSame([0, 'traffic_source'], [self::read()['done'], self::read()['next']]);
    }

    /**
     * Each kind of record a link names, and how it stops being usable.
     *
     * @return array<string, array{string, string}>
     */
    public static function recordsALinkNames(): array
    {
        return [
            'campaign removed' => ['aff_campaign_id', 'UPDATE 202_aff_campaigns SET aff_campaign_deleted = 1 WHERE aff_campaign_id = %d'],
            'campaign of another account' => ['aff_campaign_id', 'UPDATE 202_aff_campaigns SET user_id = ' . self::OTHER . ' WHERE aff_campaign_id = %d'],
            'category removed' => ['aff_campaign_id', 'UPDATE 202_aff_networks n JOIN 202_aff_campaigns c USING (aff_network_id) SET n.aff_network_deleted = 1 WHERE c.aff_campaign_id = %d'],
            'landing page removed' => ['landing_page_id', 'UPDATE 202_landing_pages SET landing_page_deleted = 1 WHERE landing_page_id = %d'],
            'landing page of another account' => ['landing_page_id', 'UPDATE 202_landing_pages SET user_id = ' . self::OTHER . ' WHERE landing_page_id = %d'],
            'redirector removed' => ['rotator_id', 'DELETE FROM 202_rotators WHERE id = %d'],
            'redirector of another account' => ['rotator_id', 'UPDATE 202_rotators SET user_id = ' . self::OTHER . ' WHERE id = %d'],
            'traffic source account removed' => ['ppc_account_id', 'UPDATE 202_ppc_accounts SET ppc_account_deleted = 1 WHERE ppc_account_id = %d'],
            'traffic source removed' => ['ppc_account_id', 'UPDATE 202_ppc_networks n JOIN 202_ppc_accounts a USING (ppc_network_id) SET n.ppc_network_deleted = 1 WHERE a.ppc_account_id = %d'],
        ];
    }

    /** @dataProvider recordsALinkNames */
    public function testALinkCountsOnlyWhileTheRecordItNamesIsUsable(string $column, string $remove): void
    {
        $make = static fn (): int => match ($column) {
            'aff_campaign_id' => self::campaign(self::USER),
            'landing_page_id' => self::landingPage(self::USER),
            'rotator_id' => self::redirector(self::USER),
            'ppc_account_id' => self::source(self::USER),
        };
        $named = $make();
        $old = self::link(self::USER, [$column => $named]);
        self::assertSame([true, $old], self::linkStep());

        self::q(sprintf($remove, $named));
        self::assertSame(1, self::$db->affected_rows, 'the record is gone');
        self::assertSame([false, null], self::linkStep(), 'the old link is not the one for the ad');

        $new = self::link(self::USER, [$column => $make()]);
        self::assertSame([true, $new], self::linkStep(), 'the link made since is');
    }

    public function testTheNamedCampaignsLinkComesBeforeAnOlderOne(): void
    {
        $named = self::campaign(self::USER);
        $other = self::link(self::USER, ['aff_campaign_id' => self::campaign(self::USER)]);
        self::assertSame([true, $other], self::linkStep(), 'any live link will do');
        $own = self::link(self::USER, ['aff_campaign_id' => $named]);
        self::link(self::USER, ['aff_campaign_id' => $named]);
        self::assertSame([true, $own], self::linkStep());
    }

    public function testAConversionWhoseClickWasDeletedStillSaysThereWasOne(): void
    {
        self::conversion(self::USER, 91000021, self::AT);
        $steps = array_column(self::read()['steps'], null, 'id');
        self::assertSame([true, null, null], [$steps['click']['done'], $steps['click']['click_id'], $steps['click']['at']]);
    }

    public function testAClickVisitedAgainIsStillTheFirst(): void
    {
        self::click(self::USER, 91000041, self::AT);
        self::click(self::USER, 91000042, self::AT + 5);
        self::click(self::USER, 91000041, self::AT + 60);
        self::q('INSERT INTO 202_click_latest_visits SET click_id = 91000041, click_time = ' . (self::AT + 60));
        try {
            $step = array_column(self::read()['steps'], null, 'id')['click'];
            self::assertSame([91000041, self::AT], [$step['click_id'], $step['at']]);
        } finally {
            self::q('DELETE FROM 202_click_latest_visits WHERE click_id = 91000041');
        }
    }

    public function testARefundOrAGoalThatPaysNothingIsNoConversion(): void
    {
        self::conversion(self::USER, 91000051, self::AT, 0, ', payable = 0');
        self::conversion(self::USER, 91000052, self::AT, 0, ', reverses_conv_id = 7');
        self::assertSame([false, null], [self::read()['activated'], self::read()['activated_at']]);
        self::conversion(self::USER, 91000053, self::AT + 30, 0, ", superseded_reason = 'replace'");
        self::assertSame([true, self::AT + 30], [self::read()['activated'], self::read()['activated_at']], 'one replaced since still arrived');
    }

    public function testALeadOlderThanTheLedgerIsAConversionWithNoRow(): void
    {
        self::click(self::USER, 91000061, self::AT, 1);
        $progress = self::read();
        $step = $progress['steps'][4];
        self::assertSame([true, null, true, null, SetupProgress::REAL], [$progress['activated'], $progress['activated_at'], $step['done'], $step['conversion_id'], $step['from']]);
    }

    public function testTheInstallsOwnCheckIsNotANetworksUrlTested(): void
    {
        $own = TrackingCheck::OWN_TRANSACTION;
        self::conversion(self::TEST_ACCOUNT, 91000071, self::AT, 0, ", transaction_id = '{$own}1'");
        self::assertFalse(self::read()['steps'][4]['done']);
        self::conversion(self::TEST_ACCOUNT, 91000072, self::AT + 3, 0, ", transaction_id = 'p202-url-1'");
        self::assertSame([true, SetupProgress::TEST, self::AT + 3], [self::read()['steps'][4]['done'], self::read()['steps'][4]['from'], self::read()['steps'][4]['at']]);
    }

    public function testThePanelOffersClaudeUntilThereIsACampaign(): void
    {
        $panel = static function (): string {
            $progress = self::read();
            $progress['steps'][2]['url'] = null;

            return ProgressPanel::body($progress + ['settings' => ['base_url' => 'https://t.example.com/', 'https' => true, 'timezone' => null]], '/p/');
        };
        $html = $panel();
        self::assertStringContainsString('data-p202-copy="Set up my first campaign in Prosper202."', $html);
        self::assertStringContainsString('https://mcp.tracking202.com/mcp', $html);
        self::campaign(self::USER);
        self::assertStringNotContainsString('Claude', $panel());
    }

    public function testThePanelSaysWhatIsDoneAndEscapesNames(): void
    {
        self::source(self::USER);
        self::link(self::USER, ['aff_campaign_id' => self::campaign(self::USER)]);
        $progress = self::read();
        $progress['steps'][2]['url'] = 'https://t.example.com/r?a=1&b="';
        $progress['settings'] = ['base_url' => 'https://t.example.com/', 'https' => true, 'tracking_domain_saved' => true, 'timezone' => 'Asia/Tokyo'];
        $html = ProgressPanel::body($progress, '/p/');
        self::assertStringContainsString('data-setup-progress="open"', $html);
        self::assertStringContainsString('Account &lt;1&gt;', $html);
        self::assertStringContainsString('data-p202-copy="https://t.example.com/r?a=1&amp;b=&quot;"', $html);
        self::assertStringContainsString('links on t.example.com over HTTPS, time zone Asia/Tokyo', $html);
        self::assertStringContainsString('href="/p/tracking202/setup/get_postback.php#test-conversion"', $html);
        self::assertSame(3, substr_count($html, 'Done: '));

        self::click(self::USER, 91000031, self::AT);
        self::conversion(self::TEST_ACCOUNT, 91000032, self::AT);
        $done = ['steps' => self::read()['steps']] + self::read() + ['settings' => $progress['settings']];
        $done['steps'][2]['url'] = null;
        $html = ProgressPanel::body($done, '/p/');
        self::assertStringContainsString('data-setup-progress="complete"', $html);
        self::assertStringContainsString('Test conversion recorded', $html);
        self::assertStringContainsString('Your first sale will show in your reports.', $html);
    }
}
