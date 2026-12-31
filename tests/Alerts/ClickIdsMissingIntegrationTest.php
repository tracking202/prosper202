<?php

declare(strict_types=1);

namespace Tests\Alerts;

use PHPUnit\Framework\TestCase;
use Prosper202\Alerts\AccountActivity;
use Prosper202\Alerts\AlertKind;
use Prosper202\Alerts\AlertRun;
use Prosper202\Alerts\AlertSettings;
use Prosper202\Alerts\ClickIdShare;
use Prosper202\Alerts\ClickIdsMissingDetector;
use Prosper202\Alerts\MysqlAlertStore;
use Prosper202\Click\ClickRecordBuilder;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Database\Connection;
use Tests\Report\ScratchReportDatabase;
use Tests\Schema\InterfaceSchemasMatchCodeTest;

/**
 * The missing click id alert read from clicks the click writer recorded: a
 * traffic source whose clicks carried gclid at these hours on the days
 * before and stopped is alerted; one that never carried an id, one still
 * carrying it, filtered clicks and another account's clicks are not. The
 * incident it opens is kept until the source is clear again, so it is told
 * once (ClickIdShareSimulationTest runs the decision over simulated weeks).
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
        self::q('DELETE FROM 202_alert_state WHERE user_id IN (' . self::OWNER . ', ' . self::OTHER . ')');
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

    /** The alert run's record of an alert sent. */
    private static function sent(\Prosper202\Alerts\Alert $alert): void
    {
        (new MysqlAlertStore(new Connection(self::requireScratch())))->recordAttempt($alert, true, 1, self::$now);
    }

    /** @return array<string, int> the open incidents' rows: "source:kind" => the hour each opened */
    private static function openRows(int $user): array
    {
        $rows = [];
        $result = self::requireScratch()->query(
            "SELECT aff_campaign_id, alert_kind, incident_key FROM 202_alert_state WHERE user_id = $user"
            . " AND alert_kind LIKE 'click\\_ids\\_missing.%'"
        );
        self::assertNotFalse($result);
        foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
            $rows[$row['aff_campaign_id'] . ':' . $row['alert_kind']] = (int) $row['incident_key'];
        }

        return $rows;
    }

    /**
     * $perDay clicks on each of $days days before, in the 6 hours ending at
     * this time of day and the $later hours after it.
     */
    private static function daysBefore(
        int $user,
        int $account,
        int $perDay,
        bool $gclid,
        int $days = 3,
        int $later = 0
    ): void {
        for ($day = 1; $day <= $days; $day++) {
            self::clicks($user, $account, $perDay, $day * 86400 + 5 * 3600, $day * 86400 - $later * 3600 + 60, $gclid);
        }
    }

    /** The usual days: both owner sources and the other account's, Google's with gclid. */
    private static function usualDays(): void
    {
        self::daysBefore(self::OWNER, self::ID, 20, true);
        self::daysBefore(self::OWNER, self::ID + 1, 20, false);
        self::daysBefore(self::OTHER, self::ID + 2, 20, true);
    }

    public function testASourceWhoseClicksStoppedCarryingTheirIdIsAlertedOncePerIncident(): void
    {
        self::usualDays();
        self::clicks(self::OWNER, self::ID, 25, 2 * 3600, 60, false);      // auto-tagging off
        self::clicks(self::OWNER, self::ID + 1, 25, 2 * 3600, 60, false);  // never carried one
        self::clicks(self::OTHER, self::ID + 2, 25, 2 * 3600, 60, true);   // theirs still carries it

        $alerts = self::detect(self::OWNER);
        self::assertCount(1, $alerts);
        $alert = $alerts[0];
        $hour = intdiv(self::$now, 3600);
        self::assertSame(AlertKind::ClickIdsMissing, $alert->kind);
        InterfaceSchemasMatchCodeTest::assertAlertAnswers($alert);
        self::assertSame(0, $alert->campaignId, 'about the account, not a campaign');
        self::assertSame($hour, $alert->incidentKey, 'the hour the incident opened');
        self::assertStringStartsWith(
            'Clicks from one traffic source stopped carrying the ad platform\'s click ID.',
            $alert->message
        );
        self::assertMatchesRegularExpression(
            '/Google Ads \(gclid, gbraid or wbraid\): 0% of \d+ clicks in the last (hour|\d hours), against a usual'
            . ' 100% at these hours over the 7 days before/',
            $alert->message
        );
        self::assertStringContainsString('Setup › Check Links', $alert->message);
        $sources = json_decode((string) $alert->facts['sources'], true, 8, JSON_THROW_ON_ERROR);
        self::assertCount(1, $sources);
        self::assertSame(self::ID, $sources[0]['ppc_network_id']);
        self::assertSame('Google Ads', $sources[0]['traffic_source']);
        self::assertSame(['gclid', 'gbraid', 'wbraid'], $sources[0]['click_ids']);
        self::assertSame(0, $sources[0]['clicks_with_id']);
        self::assertEquals(1, $sources[0]['usual_share_with_id']);
        self::assertLessThan(ClickIdShare::ALPHA, $sources[0]['p_value']);
        self::assertSame($hour * 3600, $sources[0]['since']);
        self::assertSame([self::ID . ':click_ids_missing.google' => $hour], self::openRows(self::OWNER));

        self::assertSame([], self::detect(self::OTHER), 'the other account\'s source still carries its ids');
        self::assertSame([], self::openRows(self::OTHER));

        // An hour later, still without: the same incident, which the run does not send again.
        self::sent($alert);
        self::$now += 3600;
        self::clicks(self::OWNER, self::ID, 25, 3600, 60, false);
        $again = self::detect(self::OWNER);
        self::assertCount(1, $again);
        self::assertSame($hour, $again[0]->incidentKey);
    }

    public function testARecoveredSourceClosesItsIncidentAndAnotherDropIsANewOne(): void
    {
        self::daysBefore(self::OWNER, self::ID, 40, true, 3, 4);  // the hours this test moves through
        self::clicks(self::OWNER, self::ID, 25, 2 * 3600, 60, false);
        $first = self::detect(self::OWNER);
        self::assertCount(1, $first);
        self::sent($first[0]);

        // Fixed: the last hour carries gclid again.
        self::$now += 3600;
        self::clicks(self::OWNER, self::ID, 25, 3600, 60, true);
        self::assertSame([], self::detect(self::OWNER));
        self::assertSame([], self::openRows(self::OWNER), 'clear closes it');

        // Broken again two hours later: told again, under the new hour.
        self::$now += 2 * 3600;
        self::clicks(self::OWNER, self::ID, 25, 3600, 60, false);
        $second = self::detect(self::OWNER);
        self::assertCount(1, $second);
        self::assertSame(intdiv(self::$now, 3600), $second[0]->incidentKey);
        self::assertNotSame($first[0]->incidentKey, $second[0]->incidentKey);
    }

    public function testASourceStillCarryingItsIdIsNotAlerted(): void
    {
        self::usualDays();
        self::clicks(self::OWNER, self::ID, 25, 2 * 3600, 60, true);
        self::assertSame([], self::detect(self::OWNER));

        // Half of them without: at the threshold, not beyond chance below it.
        self::clicks(self::OWNER, self::ID, 25, 2 * 3600, 60, false);
        self::assertSame([], self::detect(self::OWNER), 'half the usual share is not a drop below half');
    }

    public function testFilteredClicksAreNotCounted(): void
    {
        self::usualDays();
        self::clicks(self::OWNER, self::ID, 25, 2 * 3600, 60, true);
        self::clicks(self::OWNER, self::ID, 200, 2 * 3600, 60, false, 1); // bots, with no gclid
        self::assertSame([], self::detect(self::OWNER));
    }

    public function testAClickNamingAnotherAccountsTrafficSourceIsNotGroupedUnderIt(): void
    {
        self::daysBefore(self::OWNER, self::ID + 2, 20, true);
        self::clicks(self::OWNER, self::ID + 2, 25, 2 * 3600, 60, false);
        self::assertSame([], self::detect(self::OWNER));
    }

    public function testTooFewRecentClicksSayNothing(): void
    {
        self::usualDays();
        // Binomial(n, 0.5) gives n zeros with chance 0.5^n; 0.5^13 is above the
        // per-test level of 0.001 / 12, 0.5^14 below it.
        self::clicks(self::OWNER, self::ID, 13, 2 * 3600, 60, false);
        self::assertSame([], self::detect(self::OWNER));
        self::clicks(self::OWNER, self::ID, 1, 30, 30, false);
        self::assertCount(1, self::detect(self::OWNER), 'one more is beyond chance');
    }

    public function testAThinBaselineSaysNothing(): void
    {
        self::daysBefore(self::OWNER, self::ID, 30, true, 1);
        self::clicks(self::OWNER, self::ID, 25, 2 * 3600, 60, false);
        self::assertSame([], self::detect(self::OWNER), 'one day before is too few');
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
