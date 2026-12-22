<?php

declare(strict_types=1);

namespace Tests\Setup;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Setup\ProgressPanel;
use Prosper202\Setup\SetupProgress;
use Prosper202\Setup\TestAccount;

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
        foreach (['202_ppc_networks', '202_ppc_accounts', '202_aff_networks', '202_aff_campaigns', '202_trackers', '202_clicks', '202_conversion_logs'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ', ' . self::TEST_ACCOUNT . ')');
        }
    }

    /** @return array<string, mixed> */
    private static function read(): array
    {
        return SetupProgress::read(new Connection(self::requireScratch()), self::USER);
    }

    private static function source(int $sourceOwner, int $deleted = 0): void
    {
        self::q("INSERT INTO 202_ppc_networks SET user_id = $sourceOwner, ppc_network_name = 'Source', ppc_network_deleted = $deleted, ppc_network_time = 0");
        self::q('INSERT INTO 202_ppc_accounts SET user_id = ' . self::USER . ', ppc_network_id = ' . self::$db->insert_id
            . ", ppc_account_name = 'Account <1>', ppc_account_deleted = 0, ppc_account_time = 0");
    }

    private static function campaign(int $categoryOwner, int $deleted = 0): void
    {
        self::q("INSERT INTO 202_aff_networks SET user_id = $categoryOwner, aff_network_name = 'Category', aff_network_deleted = $deleted, aff_network_time = 0");
        $category = self::$db->insert_id;
        self::q("SET SESSION sql_mode = ''");
        self::q('INSERT INTO 202_aff_campaigns SET user_id = ' . self::USER . ", aff_network_id = $category, aff_campaign_name = 'Offer', aff_campaign_url = 'https://offer.example', aff_campaign_deleted = 0");
        self::q(self::$strict);
    }

    private static function conversion(int $userId, int $clickId, int $at, int $deleted = 0): void
    {
        self::q("SET SESSION sql_mode = ''");
        self::q("INSERT INTO 202_conversion_logs SET user_id = $userId, click_id = $clickId, conv_time = $at, click_time = $at, deleted = $deleted, dedupe_key = 'k$clickId$at'");
        self::q(self::$strict);
    }

    private static function click(int $userId, int $clickId, int $at): void
    {
        self::q("SET SESSION sql_mode = ''");
        self::q("INSERT INTO 202_clicks SET user_id = $userId, click_id = $clickId, click_time = $at");
        self::q(self::$strict);
    }

    private static function link(int $userId): void
    {
        self::q("SET SESSION sql_mode = ''");
        self::q("INSERT INTO 202_trackers SET user_id = $userId, tracker_id_public = 77, aff_campaign_id = 1");
        self::q(self::$strict);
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
        self::campaign(self::USER);
        $note();
        self::link(self::USER);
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
        self::link(self::OTHER);
        self::click(self::OTHER, 91000011, self::AT);
        self::click(self::TEST_ACCOUNT, 91000012, self::AT);
        self::conversion(self::OTHER, 91000011, self::AT);
        self::conversion(self::USER, 91000013, self::AT, 1);
        self::assertSame([0, 'traffic_source'], [self::read()['done'], self::read()['next']]);
    }

    public function testAConversionWhoseClickWasDeletedStillSaysThereWasOne(): void
    {
        self::conversion(self::USER, 91000021, self::AT);
        $steps = array_column(self::read()['steps'], null, 'id');
        self::assertSame([true, null, null], [$steps['click']['done'], $steps['click']['click_id'], $steps['click']['at']]);
    }

    public function testThePanelSaysWhatIsDoneAndEscapesNames(): void
    {
        self::source(self::USER);
        self::campaign(self::USER);
        self::link(self::USER);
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
