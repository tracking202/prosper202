<?php

declare(strict_types=1);

namespace Tests\Alerts;

use PHPUnit\Framework\TestCase;
use Prosper202\Alerts\AccountActivity;
use Prosper202\Alerts\AlertKind;
use Prosper202\Alerts\AlertRun;
use Prosper202\Alerts\AlertSettings;
use Prosper202\Alerts\ClickIdsMissingDetector;
use Prosper202\Click\ClickRecordBuilder;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Database\Connection;
use Tests\Report\ScratchReportDatabase;

/**
 * The missing click id alert read from clicks the click writer recorded: a
 * traffic source whose clicks carried gclid and stopped is alerted; one that
 * never carried an id, one still carrying it, filtered clicks and another
 * account's clicks are not.
 *
 * @group integration
 */
final class ClickIdsMissingIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const OWNER = 990701;
    private const OTHER = 990702;
    private const ID = 990701;          // the first network and account id
    private const FIRST_CLICK = 99070000;
    private const TABLES = [
        '202_clicks', '202_clicks_spy', '202_clicks_advance', '202_clicks_tracking', '202_clicks_variable',
        '202_google', '202_clicks_rotator', '202_clicks_record', '202_clicks_site', '202_click_latest_visits',
    ];

    private static int $now = 0;
    private static int $nextClick = self::FIRST_CLICK;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        $id = self::ID;
        $t = time();
        // Google Ads and Display are the owner's; the third is the other account's.
        self::q("INSERT INTO 202_ppc_networks (ppc_network_id, user_id, ppc_network_name, ppc_network_time) VALUES
            ($id, " . self::OWNER . ", 'Google Ads', $t), ($id + 1, " . self::OWNER . ", 'Display', $t),
            ($id + 2, " . self::OTHER . ", 'Their Google', $t)");
        self::q("INSERT INTO 202_ppc_accounts
                (ppc_account_id, user_id, ppc_network_id, ppc_account_name, ppc_account_time) VALUES
            ($id, " . self::OWNER . ", $id, 'Main', $t), ($id + 1, " . self::OWNER . ", $id + 1, 'Display', $t),
            ($id + 2, " . self::OTHER . ", $id + 2, 'Theirs', $t)");
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::clearClicks();
        self::$now = time();
    }

    private static function cleanUp(): void
    {
        self::clearClicks();
        $users = self::OWNER . ', ' . self::OTHER;
        self::q("DELETE FROM 202_ppc_accounts WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_ppc_networks WHERE user_id IN ($users)");
    }

    private static function clearClicks(): void
    {
        foreach (self::TABLES as $table) {
            self::q(
                "DELETE FROM $table WHERE click_id BETWEEN " . self::FIRST_CLICK . ' AND ' . (self::FIRST_CLICK + 9999)
            );
        }
    }

    /**
     * $count clicks spread from $from to $to seconds before now, through the
     * click writer.
     */
    private static function clicks(
        int $user,
        int $account,
        int $count,
        int $from,
        int $to,
        bool $gclid,
        int $filtered = 0
    ): void {
        $repo = new MysqlClickRepository(new Connection(self::requireScratch()));
        for ($i = 0; $i < $count; $i++) {
            $mysql = [
                'user_id' => (string) $user,
                'ppc_account_id' => (string) $account,
                'click_time' => (string) (self::$now - $from + intdiv(($from - $to) * $i, max(1, $count))),
                'click_cpc' => '0.10000',
                'click_filtered' => (string) $filtered,
            ];
            if ($gclid) {
                $mysql['gclid'] = 'Cj0KCQiA' . $i;
            }
            $repo->recordClick(ClickRecordBuilder::fromLegacyArray($mysql, self::$nextClick++));
        }
    }

    /** @return list<\Prosper202\Alerts\Alert> */
    private static function detect(int $user): array
    {
        $activity = new AccountActivity($user, self::$now, 'UTC', self::$now - self::$now % 86400, 'USD', []);

        return (new ClickIdsMissingDetector())->detect(
            new Connection(self::requireScratch()),
            $activity,
            AlertSettings::defaults()
        );
    }

    /** The usual day: both owner sources and the other account's, Google's with gclid. */
    private static function usualDay(): void
    {
        self::clicks(self::OWNER, self::ID, 60, 26 * 3600, 4 * 3600, true);
        self::clicks(self::OWNER, self::ID + 1, 60, 26 * 3600, 4 * 3600, false);
        self::clicks(self::OTHER, self::ID + 2, 60, 26 * 3600, 4 * 3600, true);
    }

    public function testASourceWhoseClicksStoppedCarryingTheirIdIsAlerted(): void
    {
        self::usualDay();
        self::clicks(self::OWNER, self::ID, 25, 2 * 3600, 60, false);      // auto-tagging off
        self::clicks(self::OWNER, self::ID + 1, 25, 2 * 3600, 60, false);  // never carried one
        self::clicks(self::OTHER, self::ID + 2, 25, 2 * 3600, 60, true);   // theirs still carries it

        $alerts = self::detect(self::OWNER);
        self::assertCount(1, $alerts);
        $alert = $alerts[0];
        self::assertSame(AlertKind::ClickIdsMissing, $alert->kind);
        self::assertSame(0, $alert->campaignId, 'about the account, not a campaign');
        self::assertSame(intdiv(self::$now, 86400), $alert->incidentKey, 'once a day while it lasts');
        self::assertStringStartsWith(
            'Clicks from one traffic source stopped carrying the ad platform\'s click ID.',
            $alert->message
        );
        self::assertStringContainsString(
            'Google Ads (gclid, gbraid or wbraid): 0% of 25 clicks in the last 3 hours, against 100% in the 24 hours '
            . 'before',
            $alert->message
        );
        self::assertStringContainsString('Setup › Check Links', $alert->message);
        self::assertSame([[
            'ppc_network_id' => self::ID,
            'traffic_source' => 'Google Ads',
            'platform' => 'Google Ads',
            'click_ids' => ['gclid', 'gbraid', 'wbraid'],
            'clicks' => 25,
            'clicks_with_id' => 0,
            'share_with_id' => 0,
            'usual_share_with_id' => 1,
        ]], json_decode((string) $alert->facts['sources'], true, 8, JSON_THROW_ON_ERROR));

        self::assertSame([], self::detect(self::OTHER), 'the other account\'s source still carries its ids');
    }

    public function testASourceStillCarryingItsIdIsNotAlerted(): void
    {
        self::usualDay();
        self::clicks(self::OWNER, self::ID, 25, 2 * 3600, 60, true);
        self::assertSame([], self::detect(self::OWNER));

        // The same hours with half of them without: at the threshold, alerted.
        self::clicks(self::OWNER, self::ID, 25, 2 * 3600, 60, false);
        self::assertCount(1, self::detect(self::OWNER), 'half the usual share is a drop');
    }

    public function testFilteredClicksAreNotCounted(): void
    {
        self::usualDay();
        self::clicks(self::OWNER, self::ID, 25, 2 * 3600, 60, true);
        self::clicks(self::OWNER, self::ID, 200, 2 * 3600, 60, false, 1); // bots, with no gclid
        self::assertSame([], self::detect(self::OWNER));
    }

    public function testAClickNamingAnotherAccountsTrafficSourceIsNotGroupedUnderIt(): void
    {
        self::clicks(self::OWNER, self::ID + 2, 60, 26 * 3600, 4 * 3600, true);
        self::clicks(self::OWNER, self::ID + 2, 25, 2 * 3600, 60, false);
        self::assertSame([], self::detect(self::OWNER));
    }

    public function testTooFewRecentClicksSayNothing(): void
    {
        self::usualDay();
        self::clicks(self::OWNER, self::ID, ClickIdsMissingDetector::MIN_RECENT_CLICKS - 1, 2 * 3600, 60, false);
        self::assertSame([], self::detect(self::OWNER));
        self::clicks(self::OWNER, self::ID, 1, 30, 30, false);
        self::assertCount(1, self::detect(self::OWNER), 'at the minimum it does');
    }

    public function testAThinBaselineSaysNothing(): void
    {
        self::clicks(
            self::OWNER,
            self::ID,
            ClickIdsMissingDetector::MIN_BASELINE_CLICKS - 1,
            26 * 3600,
            4 * 3600,
            true
        );
        self::clicks(self::OWNER, self::ID, 25, 2 * 3600, 60, false);
        self::assertSame([], self::detect(self::OWNER));
    }

    public function testItIsAmongTheDetectorsTheHourlyRunUsesAndRunsLast(): void
    {
        $classes = array_map(static fn (object $d): string => $d::class, AlertRun::detectors());
        self::assertContains(ClickIdsMissingDetector::class, $classes);
        self::assertSame(
            ClickIdsMissingDetector::class,
            end($classes),
            'its read of the click table fails alone, after the others have run'
        );
    }
}
