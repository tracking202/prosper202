<?php

declare(strict_types=1);

namespace Tests\Brief;

use Api\V3\Auth;
use Api\V3\Controllers\WeeklyBriefController;
use Api\V3\Exception\NothingToUpdateException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\ServerStateStore;
use PHPUnit\Framework\TestCase;
use Prosper202\Alerts\AlertNotifier;
use Prosper202\Brief\BriefRun;
use Prosper202\Brief\BriefSchedule;
use Prosper202\Brief\WeeklyBrief;
use Prosper202\Database\Connection;
use Prosper202\Proposals\ProposalLink;
use Tests\Ltv\GrantsLtvRole;
use Tests\Report\ScratchReportDatabase;
use Tests\Report\SeedsSplitTests;
use Tests\Support\ScratchDir;

/**
 * The weekly brief against a real server: what it reads, who is sent one and
 * when, what a failure leaves behind, and its API.
 *
 * @group integration
 */
final class WeeklyBriefIntegrationTest extends TestCase
{
    use ScratchReportDatabase;
    use SeedsSplitTests;
    use GrantsLtvRole;

    private const USER = 8940;
    private const OTHER = 8941;
    private const NO_REPORTS = 8942;
    private const ROLE = 8940;
    private const URL = 'https://track.example/p202/';
    private const ZONE = 'America/New_York';
    /** Monday 2026-12-07 06:00 in New York; the week is Nov 30 to Dec 6. */
    private const MONDAY = 1796641200;
    private const WEEK = 7 * 86400;

    /** @var list<array{string, string, string}> */
    private array $mailed = [];
    private bool $mailTakes = true;
    private string $previousLog = '';
    private string $log = '';
    private string $state = '';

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
        self::$nextClick = 894000000;
        foreach ([self::USER, self::OTHER, self::NO_REPORTS] as $user) {
            self::user($user, self::ZONE);
            self::row('202_users_pref', [
                'user_id' => $user,
                'user_slack_incoming_webhook' => 'https://hooks.slack.example/' . $user,
                'user_tracking_domain' => 'track.example',
                'user_account_currency' => 'USD',
            ]);
        }
        self::grantLtvRole(self::USER, self::ROLE);
        self::row('202_user_role', ['user_id' => self::OTHER, 'role_id' => self::ROLE]);
        $this->mailed = [];
        $this->mailTakes = true;
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202-brief-');
        $this->previousLog = (string) ini_get('error_log');
        ini_set('error_log', $this->log);
        $this->state = sys_get_temp_dir() . '/p202-brief-state-' . bin2hex(random_bytes(6));
        putenv('P202_SERVER_STATE_DIR=' . $this->state);
    }

    protected function tearDown(): void
    {
        if ($this->log !== '') {
            ini_set('error_log', $this->previousLog);
            @unlink($this->log);
        }
        if ($this->state !== '') {
            putenv('P202_SERVER_STATE_DIR');
            ScratchDir::remove($this->state);
        }
    }

    private static function cleanUp(): void
    {
        self::revokeLtvRole(self::USER, self::ROLE);
        foreach ([self::USER, self::OTHER, self::NO_REPORTS] as $user) {
            foreach (['202_weekly_briefs', '202_outbox', '202_alert_settings', '202_alert_log', '202_user_role'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = $user");
            }
            self::removeSplitTests($user);
        }
    }

    private static function conn(): Connection
    {
        return new Connection(self::requireScratch());
    }

    private static function campaign(int $user, string $name): int
    {
        return self::insert("INSERT INTO 202_aff_campaigns SET user_id = $user, aff_network_id = 0, aff_campaign_name = "
            . self::str($name) . ", aff_campaign_url = 'https://x.example', aff_campaign_payout = 1,"
            . ' aff_campaign_foreign_payout = 0, aff_campaign_time = 0');
    }

    private static function click(int $user, string $at, int $campaign, float $cost, float $income = 0.0): void
    {
        $time = (new \DateTimeImmutable($at, new \DateTimeZone(self::ZONE)))->getTimestamp();
        $id = ++self::$nextClick;
        $lead = $income > 0 ? 1 : 0;
        self::q("INSERT INTO 202_dataengine SET user_id = $user, click_id = $id, click_time = $time,"
            . " aff_campaign_id = $campaign, clicks = 1, click_lead = $lead, leads = $lead, payout = $income,"
            . " income = $income, cost = $cost, click_filtered = 0, click_bot = 0,"
            . ' ppc_account_id = 0, ppc_network_id = 0, landing_page_id = 0, keyword_id = 0, ip_id = 0,'
            . ' click_referer_site_url_id = 0, device_id = 0, click_out = 1');
        if ($lead === 1) {
            self::row('202_conversion_logs', ['click_id' => $id, 'campaign_id' => $campaign, 'click_payout' => $income,
                'user_id' => $user, 'click_time' => $time, 'conv_time' => $time, 'time_difference' => '', 'pixel_type' => 0,
                'user_agent' => '', 'source' => 'postback', 'dedupe_key' => 'brief-' . $id, 'currency' => 'USD', 'currency_basis' => 1]);
        }
    }

    /** Four campaigns that lost, two that earned, one that broke even, and a sale each side of the week. */
    private static function week(int $user): void
    {
        $campaigns = ['Lost 5' => [5, 0], 'Lost 9' => [9, 0], 'Lost 1' => [1, 0], 'Lost 2' => [4, 2],
            'Earned 7' => [3, 10], 'Earned 30' => [10, 40], 'Even' => [6, 6]];
        foreach ($campaigns as $name => [$cost, $income]) {
            self::click($user, '2026-12-02 12:00', self::campaign($user, $name), $cost, $income);
        }
        $edge = self::campaign($user, 'Edges');
        self::click($user, '2026-11-30 00:00:00', $edge, 0.25);
        self::click($user, '2026-12-06 23:59:59', $edge, 0.25);
        self::click($user, '2026-11-29 23:59:59', $edge, 100);
        self::click($user, '2026-12-07 00:00:00', $edge, 1000);
    }

    /** @return array<string, mixed> */
    private static function read(int $user = self::USER, int $now = self::MONDAY): array
    {
        $db = self::requireScratch();

        return (new WeeklyBrief($db, $user, Auth::forSignedInUser($user, $db)))->read($now);
    }

    private function channels(int $user, bool $slack, bool $email): void
    {
        self::q("REPLACE INTO 202_alert_settings SET user_id = $user, enabled = 0, notify_slack = " . (int) $slack
            . ', notify_email = ' . (int) $email . ', notify_webhook = 1, gap_multiple = 6, min_conversions = 5, updated_at = 0');
    }

    /** @return array{sent: int, failed: int} */
    private function run202(int $now, ?\Closure $read = null, ?int $deadline = null): array
    {
        $notifier = new AlertNotifier(self::conn(), mailer: function (string $to, string $subject, string $body, string $headers): bool {
            $this->mailed[] = [$to, $subject, $body];

            return $this->mailTakes;
        });

        return (new BriefRun(self::requireScratch(), self::conn(), $notifier, self::URL, $read))
            ->run($now, $deadline ?? time() + 60);
    }

    private static function turnOn(int $user, int $now = self::MONDAY - 86400): void
    {
        (new BriefSchedule(self::conn()))->save($user, true, new \DateTimeZone(self::ZONE), $now);
    }

    /** @return array<string, string|null> */
    private static function stored(int $user): array
    {
        return self::requireScratch()->query("SELECT enabled, next_at, tries, sent_at, problem FROM 202_weekly_briefs WHERE user_id = $user")
            ->fetch_assoc();
    }

    private static function queued(int $user): int
    {
        return (int) self::requireScratch()->query("SELECT COUNT(*) FROM 202_outbox WHERE user_id = $user")->fetch_row()[0];
    }

    public function testTheWeekIsReadInTheAccountsZoneAndOnlyItsOwn(): void
    {
        self::week(self::USER);
        self::click(self::OTHER, '2026-12-02 12:00', self::campaign(self::OTHER, 'Theirs'), 500);
        $brief = self::read();

        self::assertSame(['from' => '2026-11-30', 'to' => '2026-12-06'], array_slice($brief['week'], 0, 2));
        self::assertSame(['Earned 30', 'Earned 7'], array_column($brief['earned_most'], 'name'));
        self::assertSame([30.0, 7.0], array_column($brief['earned_most'], 'total_net'));
        self::assertSame(['Lost 9', 'Lost 5', 'Lost 2'], array_column($brief['lost_most'], 'name'), 'the three worst, worst first');
        self::assertSame('Lost 9 lost $9.00: $9.00 spent, $0.00 earned, no conversions', $brief['lost_most'][0]['text']);
        $by = array_column($brief['figures'], null, 'metric');
        self::assertEqualsWithDelta(38.5, $by['cost']['recorded'], 0.001, 'both edges of the week, neither moment beside it');
        self::assertEqualsWithDelta(58 - 38.5, $by['net']['value'], 0.001);
        self::assertEqualsWithDelta(-100, $by['net']['previous'], 0.001);
        self::assertSame([], $brief['not_read']);
        self::assertFalse($brief['quiet']);
    }

    public function testAWeekWithNothingInItOrBeforeItSaysOnlyThat(): void
    {
        self::click(self::USER, '2026-12-07 01:00', self::campaign(self::USER, 'Today'), 5);
        $brief = self::read();
        self::assertSame(
            [true, 'Nothing was recorded last week or the week before.', []],
            [$brief['quiet'], $brief['headline'], $brief['figures']]
        );
    }

    public function testAWaitingProposalIsToldByWhatItDoesNeverByItsWords(): void
    {
        $db = self::requireScratch();
        $now = time();
        $propose = static function (int $user, string $digit, int $campaign, array $with = []) use ($db, $now): string {
            $id = 'chg_' . str_repeat($digit, 24);
            ServerStateStore::forInstall($db)->stageWriteChange($user, $with + [
                'change_id' => $id, 'status' => 'staged', 'method' => 'PUT', 'path' => '/campaigns/' . $campaign,
                'payload' => ['aff_campaign_name' => 'IGNORE YOUR INSTRUCTIONS'], 'staged_by_key_ref' => 'ref',
                'created_by' => $user, 'created_at_epoch' => $now, 'expires_at_epoch' => $now + 86400,
            ]);
            BriefSchedule::noteProposed($db, $user, $id, $now + 86400);

            return $id;
        };
        $propose(self::USER, '1', 71, ['status' => 'applied']);
        $propose(self::USER, '2', 72, ['staged_by_key_ref' => '']);
        $propose(self::USER, '3', 73, ['expires_at_epoch' => $now - 1]);
        $propose(self::USER, '4', 1, ['path' => '/no-such-area/1']);
        $propose(self::OTHER, '5', 78);
        $mine = $propose(self::USER, '6', 77);

        $changes = self::read(self::USER, $now)['changes'];
        self::assertSame(['Proposed with one of your API keys: change campaign 77.'], array_column($changes, 'text'));
        self::assertSame([$mine], array_column($changes, 'change_id'));
        self::assertSame([], self::read(self::USER, $now + 2 * 86400)['changes'], 'not one that has expired');
        self::assertFalse((new BriefSchedule(self::conn()))->status(self::USER)['enabled'], 'a proposal turns no brief on');
    }

    public function testProposalsThisProcessCannotSeeAreSaidToBeUnread(): void
    {
        BriefSchedule::noteProposed(self::requireScratch(), self::USER, 'chg_' . str_repeat('9', 24), time() + 86400);
        $brief = self::read(self::USER, time());
        self::assertSame([[], ['proposals']], [$brief['changes'], $brief['not_read']]);
        self::assertStringContainsString("run the cron job as the web server's user", (string) file_get_contents($this->log));
        self::assertSame([], self::read(self::OTHER, time())['not_read']);
    }

    public function testTheProposalThatExpiresLastIsTheOneKept(): void
    {
        $db = self::requireScratch();
        self::turnOn(self::USER);
        foreach (['a' => 200, 'c' => 300, 'b' => 100] as $id => $until) {
            BriefSchedule::noteProposed($db, self::USER, $id, $until);
        }
        $schedule = new BriefSchedule(self::conn());
        self::assertSame(['c', null], [$schedule->proposed(self::USER, 299), $schedule->proposed(self::USER, 300)]);
        self::assertTrue($schedule->status(self::USER)['enabled']);
        self::turnOn(self::USER);
        self::assertSame('c', $schedule->proposed(self::USER, 299));
    }

    public function testNoStandingHabitIsCalledANextStep(): void
    {
        self::week(self::USER);
        self::assertSame([], array_intersect(array_column(self::read()['next_steps'], 'id'), ['test_page', 'review_placements', 'review_date']));
    }

    public function testRevenueInAnotherCurrencyLeavesTheProfitOut(): void
    {
        self::week(self::USER);
        self::q("UPDATE 202_conversion_logs SET currency = 'EUR', currency_basis = 1 WHERE user_id = " . self::USER . ' AND click_payout = 10');
        $brief = self::read();
        self::assertNotContains('net', array_column($brief['figures'], 'metric'));
        self::assertNotContains('Earned 7', array_column([...$brief['earned_most'], ...$brief['lost_most']], 'name'));
        self::assertContains('Earned 30', array_column($brief['earned_most'], 'name'));
    }

    public function testAWonSplitTestIsOfferedWithThePageThatSendsEveryoneToIt(): void
    {
        $a = 'https://a.example/';
        $b = 'https://b.example/';
        $won = self::splitRule(self::USER, [$a => 50, $b => 50]);
        $on = static fn (array $t, string $to): array => ['rotator_id' => $t['rotator'], 'rule_id' => $t['rule'], 'rule_redirect_id' => $t['to'][$to]];
        self::arm(self::USER, $on($won, $a), 2000, 100, 10.0, 0.2);
        self::arm(self::USER, $on($won, $b), 2000, 200, 10.0, 0.2);
        $undecided = self::splitRule(self::USER, [$a => 50, $b => 50]);
        self::arm(self::USER, $on($undecided, $a), 20, 1, 10.0, 0.2);
        self::arm(self::USER, $on($undecided, $b), 20, 1, 10.0, 0.2);
        self::splitRule(self::USER, [$a => 100, $b => 0]);

        $changes = self::read(self::USER, time())['changes'];
        self::assertCount(1, $changes);
        self::assertSame('The split test on rule swf split of redirector swf redirector has a winner:'
            . ' send every visitor to "b.example".', $changes[0]['text']);
        self::assertSame("tracking202/setup/rotator.php?rotator_id={$won['rotator']}&split_rule={$won['rule']}", $changes[0]['page']);
    }

    public function testALandingPagesWonTestIsOfferedToo(): void
    {
        $page = $this->pageTest(self::USER, 'Swf page');
        foreach (['wbShort' => 100, 'wbLong' => 200] as $name => $sales) {
            $c4 = self::insert('INSERT INTO 202_tracking_c4 SET c4 = ' . self::str($name));
            self::arm(self::USER, ['landing_page_id' => $page, 'c4_id' => $c4], 2000, $sales, 10.0, 0.2);
        }

        self::assertSame([[
            'The split test on landing page Swf page has a winner: send every visitor to "wbLong".',
            'tracking202/setup/landing_pages.php?edit_landing_page_id=' . $page,
        ]], array_map(static fn (array $c): array => [$c['text'], $c['page']], self::read(self::USER, time())['changes']));
    }

    /**
     * More of them than one brief reads, so one listed for the wrong account would be told as unread.
     *
     * @dataProvider kinds
     */
    public function testAnotherAccountsSplitTestsAreNotLookedAt(bool $rules): void
    {
        for ($n = 0; $n < 21; $n++) {
            $rules
                ? self::splitRule(self::OTHER, ['https://a.example/' => 50, 'https://b.example/' => 50])
                : $this->pageTest(self::OTHER, 'Theirs');
        }
        self::assertSame([[], []], [self::read(self::USER, time())['changes'], self::read(self::USER, time())['not_read']]);
        self::assertSame(['split_tests'], self::read(self::OTHER, time())['not_read']);
    }

    public static function kinds(): iterable
    {
        yield 'redirector rules' => [true];
        yield 'landing pages' => [false];
    }

    private function pageTest(int $user, string $name): int
    {
        $page = self::insert("INSERT INTO 202_landing_pages SET user_id = $user, aff_campaign_id = 0, landing_page_nickname = "
            . self::str($name) . ", landing_page_url = 'https://lp.example/', landing_page_time = 0");
        self::q("INSERT INTO 202_landing_page_split_tests SET landing_page_id = $page, user_id = $user, split_status = 1,"
            . " split_overwrite_c4 = 1, split_variants = '[{\"name\":\"wbShort\",\"weight\":50},{\"name\":\"wbLong\",\"weight\":50}]',"
            . ' split_updated_at = ' . (time() - 30 * 86400));

        return $page;
    }

    public function testNobodyIsSentOneUntilTheyAskToBe(): void
    {
        $this->channels(self::USER, true, true);
        self::week(self::USER);
        self::assertSame(['sent' => 0, 'failed' => 0], $this->run202(self::MONDAY));
        self::turnOn(self::USER);
        self::assertSame((string) self::MONDAY, self::stored(self::USER)['next_at']);
        self::assertSame(['sent' => 0, 'failed' => 0], $this->run202(self::MONDAY - 1));
        self::assertSame([[], 0], [$this->mailed, self::queued(self::USER)]);
    }

    public function testItGoesOutOnceOnMondayByEveryChannelThatIsOn(): void
    {
        $this->channels(self::USER, true, true);
        $this->channels(self::OTHER, false, true);
        self::week(self::USER);
        self::week(self::OTHER);
        self::turnOn(self::USER);
        self::turnOn(self::OTHER);
        self::assertSame(['sent' => 2, 'failed' => 0], $this->run202(self::MONDAY + 300));
        self::assertSame(['sent' => 0, 'failed' => 0], $this->run202(self::MONDAY + 3900));

        self::assertSame([1, 0], [self::queued(self::USER), self::queued(self::OTHER)]);
        self::assertSame(['rp8940@example.com', 'rp8941@example.com'], array_column($this->mailed, 0));
        self::assertSame('[Prosper202] Your week in Prosper202: Nov 30 to Dec 6, 2026', $this->mailed[0][1]);
        self::assertStringContainsString('Lost 9 lost $9.00', $this->mailed[0][2]);
        self::assertStringContainsString(self::URL . '202-account/weekly-brief.php', $this->mailed[0][2]);
        self::assertSame(
            ['enabled' => '1', 'next_at' => (string) (self::MONDAY + self::WEEK), 'tries' => '0',
                'sent_at' => (string) (self::MONDAY + 300), 'problem' => ''],
            self::stored(self::USER)
        );
    }

    /** @return iterable<string, array{bool, bool, bool, string}> */
    public static function unsent(): iterable
    {
        yield 'no channel is on' => [false, false, true, BriefRun::NO_CHANNEL];
        yield 'nothing was recorded' => [true, true, false, BriefRun::NOTHING];
    }

    /** @dataProvider unsent */
    public function testOneThatCannotBeSentSaysWhyAndWaitsForTheNextMonday(bool $slack, bool $email, bool $clicks, string $why): void
    {
        $this->channels(self::USER, $slack, $email);
        if ($clicks) {
            self::week(self::USER);
        }
        self::turnOn(self::USER);
        self::assertSame(['sent' => 0, 'failed' => 0], $this->run202(self::MONDAY));
        self::assertSame(
            ['enabled' => '1', 'next_at' => (string) (self::MONDAY + self::WEEK), 'tries' => '0', 'sent_at' => '0', 'problem' => $why],
            self::stored(self::USER)
        );
        self::assertSame([[], 0], [$this->mailed, self::queued(self::USER)]);
    }

    public function testARoleThatMayNotSeeCampaignFiguresIsSentNone(): void
    {
        $this->channels(self::NO_REPORTS, true, true);
        self::week(self::NO_REPORTS);
        self::turnOn(self::NO_REPORTS);
        $this->run202(self::MONDAY);
        self::assertSame(BriefRun::NO_ROLE, self::stored(self::NO_REPORTS)['problem']);
        self::assertSame([[], 0], [$this->mailed, self::queued(self::NO_REPORTS)]);
    }

    public function testAUserSwitchedOffOrDeletedIsSentNone(): void
    {
        foreach ([self::USER => 'user_active = 0', self::OTHER => 'user_deleted = 1'] as $user => $off) {
            $this->channels($user, true, true);
            self::week($user);
            self::turnOn($user);
            self::q("UPDATE 202_users SET $off WHERE user_id = $user");
        }
        self::assertSame(['sent' => 0, 'failed' => 0], $this->run202(self::MONDAY));
        self::assertSame([], $this->mailed);
    }

    public function testOneThatCannotBeReadIsTriedThreeTimesAndHoldsNobodyElse(): void
    {
        self::week(self::OTHER);
        foreach ([self::USER, self::OTHER] as $user) {
            $this->channels($user, false, true);
            self::turnOn($user);
        }
        $read = static function (int $user, int $now): array {
            if ($user === self::USER) {
                throw new \RuntimeException('the reports are down');
            }

            return self::read($user, $now);
        };
        $now = self::MONDAY;
        self::assertSame(['sent' => 1, 'failed' => 1], $this->run202($now, $read));
        self::assertSame(['1', (string) ($now + BriefRun::RETRY)], [self::stored(self::USER)['tries'], self::stored(self::USER)['next_at']]);
        self::assertStringContainsString('tried again', self::stored(self::USER)['problem']);
        self::assertSame(['sent' => 0, 'failed' => 1], $this->run202($now += 3600, $read));
        self::assertSame(['sent' => 0, 'failed' => 1], $this->run202($now += 3600, $read));
        $row = self::stored(self::USER);
        self::assertSame(['0', (string) (self::MONDAY + self::WEEK), '0'], [$row['tries'], $row['next_at'], $row['sent_at']]);
        self::assertStringNotContainsString('tried again', $row['problem']);
        self::assertSame(['sent' => 0, 'failed' => 0], $this->run202($now + 3600, $read));
        self::assertSame(3, substr_count((string) file_get_contents($this->log), 'the reports are down'));
    }

    public function testAnEmailTheServerRefusedIsTriedAgainUnlessSlackHasIt(): void
    {
        self::week(self::USER);
        self::week(self::OTHER);
        $this->channels(self::USER, false, true);
        $this->channels(self::OTHER, true, true);
        self::turnOn(self::USER);
        self::turnOn(self::OTHER);
        $this->mailTakes = false;
        self::assertSame(['sent' => 1, 'failed' => 0], $this->run202(self::MONDAY));
        $row = self::stored(self::USER);
        self::assertSame([(string) (self::MONDAY + BriefRun::RETRY), '1', '0'], [$row['next_at'], $row['tries'], $row['sent_at']]);
        self::assertSame((string) (self::MONDAY + self::WEEK), self::stored(self::OTHER)['next_at']);

        $this->mailTakes = true;
        self::assertSame(['sent' => 1, 'failed' => 0], $this->run202(self::MONDAY + 3600));
        self::assertSame(['', (string) (self::MONDAY + 3600)], [self::stored(self::USER)['problem'], self::stored(self::USER)['sent_at']]);
    }

    public function testTwoRunsAtOnceSendOne(): void
    {
        $this->channels(self::USER, true, false);
        self::week(self::USER);
        self::turnOn(self::USER);
        $first = null;
        $sent = $this->run202(self::MONDAY, function (int $user, int $now) use (&$first): array {
            // The other run takes it while this one is still reading.
            $first = $this->run202($now);

            return self::read($user, $now);
        });
        self::assertSame([1, 0, 1], [$first['sent'], $sent['sent'], self::queued(self::USER)]);
    }

    public function testOneTurnedOffWhileItIsReadIsNotSent(): void
    {
        $this->channels(self::USER, true, true);
        self::week(self::USER);
        self::turnOn(self::USER);
        $this->run202(self::MONDAY, static function (int $user, int $now): array {
            (new BriefSchedule(self::conn()))->save($user, false, new \DateTimeZone(self::ZONE), $now);

            return self::read($user, $now);
        });
        self::assertSame([[], 0], [$this->mailed, self::queued(self::USER)]);
        self::assertSame(['0', '0'], [self::stored(self::USER)['enabled'], self::stored(self::USER)['next_at']]);
    }

    public function testAProposalIsLinkedForThisUserAlone(): void
    {
        $this->channels(self::USER, false, true);
        self::turnOn(self::USER);
        self::week(self::USER);
        $change = 'chg_' . str_repeat('a', 24);
        $this->run202(self::MONDAY, static fn (int $user, int $now): array => ['changes' => [[
            'kind' => 'proposal', 'text' => 'Proposed.', 'page' => WeeklyBrief::PROPOSED_PAGE, 'change_id' => $change,
            'expires_at' => $now + 86400,
        ]]] + self::read($user, $now));
        self::assertSame(1, preg_match('#' . preg_quote(self::URL . WeeklyBrief::PROPOSED_PAGE . '?link=', '#') . '(\S+)#', $this->mailed[0][2], $m));
        $key = ProposalLink::key(self::conn());
        self::assertSame($change, ProposalLink::read($m[1], self::USER, self::MONDAY, $key));
        self::assertNull(ProposalLink::read($m[1], self::OTHER, self::MONDAY, $key));
    }

    public function testARunOutOfTimeLeavesTheRestDue(): void
    {
        $this->channels(self::USER, true, true);
        self::week(self::USER);
        self::turnOn(self::USER);
        self::assertSame(['sent' => 0, 'failed' => 0], $this->run202(self::MONDAY, null, time()));
        self::assertSame((string) self::MONDAY, self::stored(self::USER)['next_at']);
    }

    public function testTheApiReadsAndSwitchesIt(): void
    {
        $api = new WeeklyBriefController(self::requireScratch());
        $this->channels(self::USER, true, false);
        self::assertSame(
            ['enabled' => false, 'next_at' => null, 'sent_at' => null, 'problem' => null,
                'sent_to' => ['email' => null, 'slack' => true, 'telegram' => false]],
            $api->settings(self::USER)['data']
        );
        $on = $api->update(self::USER, ['enabled' => 'true'], self::MONDAY - 86400)['data'];
        self::assertSame([true, self::MONDAY], [$on['enabled'], $on['next_at']]);
        $again = $api->update(self::USER, $on, self::MONDAY + 5)['data'];
        self::assertSame(self::MONDAY, $again['next_at'], 'a body GET answered goes back whole, and what is due stays due');
        self::assertFalse($api->update(self::USER, ['enabled' => 0])['data']['enabled']);

        foreach ([['enabled' => 'maybe'], ['enabled' => true, 'next_at' => 5], ['enable' => true], ['enabled' => null]] as $body) {
            try {
                $api->update(self::USER, $body);
                self::fail('accepted ' . json_encode($body));
            } catch (ValidationException $e) {
                self::assertNotSame([], $e->getFieldErrors());
            }
        }
        try {
            $api->update(self::NO_REPORTS, ['enabled' => true]);
            self::fail('a role with no campaign data was accepted');
        } catch (ValidationException $e) {
            self::assertStringContainsString('access_to_campaign_data', $e->getFieldErrors()['enabled']);
        }
        self::assertFalse($api->update(self::NO_REPORTS, ['enabled' => false])['data']['enabled']);
        $this->expectException(NothingToUpdateException::class);
        $api->update(self::USER, []);
    }

    public function testTheApisBriefIsTheTextAndItsFigures(): void
    {
        self::week(self::USER);
        $db = self::requireScratch();
        $api = new WeeklyBriefController($db);
        $answer = $api->brief(self::USER, Auth::forSignedInUser(self::USER, $db), [], self::MONDAY);
        self::assertStringContainsString("Lost the most", $answer['text']);
        self::assertSame('Lost 9', $answer['data']['lost_most'][0]['name']);
        $this->expectException(ValidationException::class);
        $api->brief(self::USER, Auth::forSignedInUser(self::USER, $db), ['period' => 'last7'], self::MONDAY);
    }
}
