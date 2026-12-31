<?php

declare(strict_types=1);

namespace Tests\Attention;

use Api\V3\AuthException;
use Api\V3\Controllers\AttentionController;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Alerts\AlertKind;
use Prosper202\Attention\AttentionSignals;
use Prosper202\Attention\Dismissals;
use Prosper202\Conversion\PostbackAuth\PostbackAuthNotice;

/**
 * GET /dashboard/attention against a real server: that it lists what Home
 * shows and the campaigns the waste report judges, that a dismissal is kept
 * for both and ends when it should, and that a signal that was not read is
 * told from one with nothing to say.
 *
 * @group integration
 */
final class AttentionIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990841;
    private const OTHER = 990842;
    private const USERS = self::USER . ', ' . self::OTHER;
    private const LOSER = 9908401;
    private const EARNER = 9908402;
    private const THEIRS = 9908403;
    private const BASE = 'https://t.example/';
    private const TABLES = [
        '202_alert_state', '202_alert_log', '202_notification_pending', '202_postback_auth', '202_inbound_log',
        '202_dataengine', '202_aff_campaigns', '202_users_pref', '202_users',
    ];

    private string $log = '';
    private string $previousLog = '';
    /** @var list<array<string, mixed>>|null 202_cronjob_logs as found, put back after */
    private static ?array $cronLog = null;

    public static function setUpBeforeClass(): void
    {
        foreach (['functions-ui.php', 'functions-alerts-ui.php', 'functions-postback-auth-ui.php'] as $file) {
            require_once dirname(__DIR__, 2) . '/202-config/' . $file;
        }
        if (!self::connectScratch()) {
            return;
        }
        self::$cronLog = self::$db->query('SELECT id, last_execution_time FROM 202_cronjob_logs')->fetch_all(MYSQLI_ASSOC);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        self::cleanUp();
        foreach (self::$cronLog ?? [] as $row) {
            self::row('202_cronjob_logs', ['id' => (int) $row['id'], 'last_execution_time' => (int) $row['last_execution_time']]);
        }
        self::$db->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
        self::user(self::USER);
        self::user(self::OTHER);
        foreach ([self::LOSER => [self::USER, 'Loser'], self::EARNER => [self::USER, 'Earner'], self::THEIRS => [self::OTHER, 'Theirs']] as $id => [$user, $name]) {
            self::row('202_aff_campaigns', ['aff_campaign_id' => $id, 'user_id' => $user, 'aff_network_id' => 1,
                'aff_campaign_name' => $name, 'aff_campaign_url' => 'https://shop.example.com/', 'aff_campaign_payout' => 10,
                'aff_campaign_time' => 0, 'aff_campaign_foreign_payout' => 0]);
        }
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202-attention-');
        $this->previousLog = (string) ini_get('error_log');
        ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        if ($this->log !== '') {
            ini_set('error_log', $this->previousLog);
            @unlink($this->log);
        }
    }

    private static function cleanUp(): void
    {
        foreach (self::TABLES as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USERS . ')');
        }
        self::q('DELETE FROM 202_cronjob_logs');
        self::q('DELETE FROM 202_legacy_google_feed_fetches WHERE aff_campaign_id = ' . self::LOSER);
    }

    /** @param array<string, string> $refused */
    private static function api(int $user = self::USER, array $refused = []): AttentionController
    {
        return new AttentionController(self::$db, $user, $refused);
    }

    /** @return list<string> the ids listed */
    private static function ids(array $params = [], int $user = self::USER): array
    {
        return array_column(self::api($user)->list($params)['data'], 'id');
    }

    private static function alert(int $lastSeen, int $campaign = self::LOSER, int $user = self::USER, string $kind = 'conversions_stopped'): int
    {
        static $incident = 0;

        return self::insert("INSERT INTO 202_alert_log SET user_id = $user, aff_campaign_id = $campaign, alert_kind = '$kind',"
            . ' incident_key = ' . (++$incident) . ", message = 'Loser stopped converting', first_seen_at = " . ($lastSeen - 60)
            . ", last_seen_at = $lastSeen, delivery = 1, attempts = 1, sent_by = 'email', delivery_note = ''");
    }

    private static function queuedPostback(int $user = self::USER): void
    {
        static $conv = 99084100;
        $due = time() - 7200;
        self::row('202_notification_pending', ['user_id' => $user, 'conv_id' => ++$conv, 'pixel_id' => 1, 'kind' => 'reached',
            'status' => 'pending', 'url' => 'https://ads.example/p?id=' . $conv, 'next_attempt_at' => $due, 'created_at' => $due]);
    }

    private static function tokenOff(int $user = self::USER): void
    {
        self::postbackAuthOff($user);
    }

    /** Clicks of the last days that cost $cost each, $leads of them converting for $income. */
    private static function clicks(int $campaign, int $count, float $cost, int $leads = 0, float $income = 0.0, int $user = self::USER): void
    {
        static $click = 990841000;
        for ($i = 0; $i < $count; $i++) {
            $lead = $i < $leads ? 1 : 0;
            self::q("INSERT INTO 202_dataengine SET user_id = $user, click_id = " . (++$click)
                . ', click_time = ' . (time() - 4 * 86400 + $i) . ", aff_campaign_id = $campaign, ppc_account_id = 0,"
                . ' ppc_network_id = 0, landing_page_id = 0, keyword_id = 0, ip_id = 0, click_referer_site_url_id = 0,'
                . " device_id = 0, click_filtered = 0, click_bot = 0, click_lead = $lead, clicks = 1, click_out = 1,"
                . " leads = $lead, payout = 0, income = " . ($lead * $income) . ", cost = $cost");
        }
    }

    private static function losing(): void
    {
        self::clicks(self::LOSER, 200, 2.0);
        self::clicks(self::EARNER, 200, 1.0, 40, 20.0);
    }

    public function testAnAccountWithNothingWrongAnswersAnEmptyListThatEverySignalWasReadFor(): void
    {
        $answer = self::api()->list([]);

        self::assertSame([], $answer['data']);
        self::assertTrue($answer['complete']);
        self::assertSame(AttentionSignals::SIGNALS, array_keys($answer['signals']));
        self::assertSame(['read'], array_values(array_unique(array_column($answer['signals'], 'status'))));
    }

    public function testItListsWhatHomeShowsInTheSameWordsAndTheLosingCampaigns(): void
    {
        $going = self::alert(time() - 60);
        $ended = self::alert(time() - 3 * 86400, self::EARNER);
        self::alert(time() - 8 * 86400);
        self::queuedPostback();
        self::tokenOff();
        self::losing();
        // Another account's of each is not listed.
        self::alert(time() - 60, self::THEIRS, self::OTHER);
        self::clicks(self::THEIRS, 200, 2.0, 0, 0.0, self::OTHER);

        $data = self::api()->list([])['data'];
        self::assertSame(
            ["alert-$going", 'postbacks_unsent-0', 'postback_token_off-0', 'losing_campaign-' . self::LOSER, "alert-$ended"],
            array_column($data, 'id'),
            'what is still going on, in the signals\' order, then the alerts that ended'
        );
        self::assertSame([true, true, true, true, false], array_column($data, 'active'));

        $home = p202_alerts_home_panel(self::$db, self::USER, self::BASE, time())
            . p202_postback_queue_notice(self::$db, self::USER, self::BASE)
            . p202_postback_auth_home_notice(self::$db, self::USER, true, self::BASE);
        foreach ($data as $item) {
            if ($item['signal'] === 'losing_campaigns') {
                continue;
            }
            self::assertStringContainsString(htmlspecialchars($item['message'], ENT_QUOTES), $home, $item['id'] . ' says what Home says');
            self::assertStringContainsString(self::BASE . $item['page'], $home, $item['id'] . ' names the page Home links');
        }

        $loser = $data[3];
        self::assertSame([self::LOSER, 400.0, 0.0, 0], [
            $loser['campaign_id'], $loser['figures']['total_cost'], $loser['figures']['total_income'], $loser['figures']['total_leads'],
        ]);
        self::assertStringContainsString('Loser (campaign #' . self::LOSER . ')', $loser['message']);
        self::assertStringContainsString('last 7 days', $loser['message']);
    }

    public function testADismissedAlertIsHiddenFromHomeAndTheListUntilTheNextIncident(): void
    {
        $earlier = self::alert(time() - 7200);
        $alert = self::alert(time() - 60);
        $elsewhere = self::alert(time() - 60, self::EARNER);
        $theirs = self::alert(time() - 60, self::THEIRS, self::OTHER);

        $answer = self::api()->dismiss("alert-$alert", [])['data'];
        self::assertTrue($answer['dismissed']);
        self::assertNull($answer['dismissed_until'], 'an alert stays dismissed');
        self::assertSame(["alert-$elsewhere"], self::ids(), 'with the campaign\'s earlier one of the kind, and no other campaign\'s');
        self::assertSame(["alert-$theirs"], self::ids([], self::OTHER));
        $home = p202_alerts_home_panel(self::$db, self::USER, self::BASE, time());
        self::assertSame(1, substr_count($home, 'Loser stopped converting'));

        $all = self::api()->list(['include_dismissed' => '1'])['data'];
        self::assertSame(
            ["alert-$elsewhere" => false, "alert-$alert" => true, "alert-$earlier" => true],
            array_column($all, 'dismissed', 'id')
        );

        // An earlier one dismissed again does not bring the later one back.
        self::api()->dismiss("alert-$earlier", []);
        self::assertSame(["alert-$elsewhere"], self::ids());

        $next = self::alert(time());
        self::assertSame(["alert-$next", "alert-$elsewhere"], self::ids(), 'the next incident is told');

        self::api()->dismiss("alert-$elsewhere", []);
        self::api()->restore("alert-$alert", []);
        $shown = self::ids();
        sort($shown);
        self::assertSame(["alert-$earlier", "alert-$alert", "alert-$next"], $shown, 'the other campaign\'s stays dismissed');
    }

    /** Account-wide items have campaign 0 in every account, so only user_id tells two accounts apart. */
    public function testOneAccountsDismissalHidesNothingOfAnothers(): void
    {
        self::alert(time() - 60, 0, self::OTHER, 'postback_refusals_spiked');
        $mine = self::alert(time() - 60, 0, self::USER, 'postback_refusals_spiked');
        self::tokenOff();
        self::tokenOff(self::OTHER);
        $theirs = self::ids([], self::OTHER);
        self::assertCount(2, $theirs);

        self::api()->dismiss("alert-$mine", []);
        self::api()->dismiss('postback_token_off-0', []);
        self::assertSame([], self::ids());
        self::assertSame($theirs, self::ids([], self::OTHER));

        self::api(self::OTHER)->dismiss('postback_token_off-0', []);
        self::api()->restore('postback_token_off-0', []);
        self::assertNotContains('postback_token_off-0', self::ids([], self::OTHER));
    }

    public function testHomeLeavesOutADismissedOldFeedNotice(): void
    {
        self::q('INSERT INTO 202_legacy_google_feed_fetches SET aff_campaign_id = ' . self::LOSER
            . ", conversion_name = 'Sale', first_fetched_at = " . (time() - 600) . ', last_fetched_at = ' . (time() - 60) . ', fetches = 2');
        $home = static fn (): string => p202_old_google_feed_notice(self::$db, self::USER, true, self::BASE);
        self::assertStringContainsString('conversion uploads have stopped', $home());
        self::assertSame(['google_feed-1'], self::ids());

        self::api()->dismiss('google_feed-1', []);
        self::assertSame('', $home());
        self::assertSame([], self::ids());
    }

    public function testAStandingProblemIsDismissedForItsDaysAndItsIncident(): void
    {
        self::queuedPostback();
        $answer = self::api()->dismiss('postbacks_unsent-0', [])['data'];
        self::assertSame($answer['dismissed_at'] + 7 * 86400, $answer['dismissed_until']);
        self::assertSame([], self::ids());
        self::assertSame('', p202_postback_queue_notice(self::$db, self::USER, self::BASE), 'Home leaves it out too');

        // The cron job ran and stopped again: another incident, and the old id names nothing.
        $ran = time() - 3600;
        self::q("INSERT INTO 202_cronjob_logs (id, last_execution_time) VALUES (1, $ran)");
        self::assertSame(["postbacks_unsent-$ran"], self::ids());
        self::assertNotSame('', p202_postback_queue_notice(self::$db, self::USER, self::BASE));
        try {
            self::api()->dismiss('postbacks_unsent-0', []);
            self::fail('a stale id was dismissed');
        } catch (NotFoundException $e) {
            self::assertStringContainsString('needs attention now', $e->getMessage());
        }

        self::api()->dismiss("postbacks_unsent-$ran", []);
        self::assertSame([], self::ids());
        self::q('UPDATE 202_alert_state SET alerted_at = ' . (time() - Dismissals::STANDING_DAYS * 86400)
            . ' WHERE user_id = ' . self::USER);
        self::assertSame(["postbacks_unsent-$ran"], self::ids(), 'still there after its days, it is told again');
    }

    public function testADismissedLosingCampaignAndTokenNoticeComeBackWhenRestored(): void
    {
        self::losing();
        self::tokenOff();
        $loser = 'losing_campaign-' . self::LOSER;
        self::assertSame(['postback_token_off-0', $loser], self::ids());

        self::api()->dismiss($loser, []);
        self::api()->dismiss('postback_token_off-0', []);
        self::assertSame([], self::ids());
        self::assertSame('', p202_postback_auth_home_notice(self::$db, self::USER, true, self::BASE));

        self::assertFalse(self::api()->restore($loser, [])['data']['dismissed']);
        self::api()->restore('postback_token_off-0', []);
        self::assertSame(['postback_token_off-0', $loser], self::ids());
        self::assertNotSame('', p202_postback_auth_home_notice(self::$db, self::USER, true, self::BASE));
    }

    public function testASignalTheCallerMayNotSeeIsNamedNotListedAndNotDismissed(): void
    {
        self::losing();
        self::tokenOff();
        $api = self::api(self::USER, ['losing_campaigns' => 'the x permission', 'postback_token' => 'the y permission']);

        $answer = $api->list([]);
        self::assertSame([], $answer['data']);
        self::assertTrue($answer['complete'], 'everything the caller may see was read');
        self::assertSame(['not_permitted', 'Needs the x permission'], [
            $answer['signals']['losing_campaigns']['status'], $answer['signals']['losing_campaigns']['reason'],
        ]);
        foreach (['losing_campaign-' . self::LOSER, 'postback_token_off-0'] as $id) {
            try {
                $api->dismiss($id, []);
                self::fail("$id was dismissed");
            } catch (AuthException $e) {
                self::assertSame(403, $e->getCode());
            }
        }
        self::assertCount(2, self::ids(), 'nothing was written');
    }

    public function testAnotherAccountsItemIsNotFound(): void
    {
        $theirs = self::alert(time() - 60, self::THEIRS, self::OTHER);
        foreach (["alert-$theirs", 'losing_campaign-' . self::THEIRS, 'alert-0', 'alert-', "alert-$theirs ", 'nothing-1', 'alert-01', ''] as $id) {
            foreach (['dismiss', 'restore'] as $act) {
                try {
                    self::api()->$act($id, []);
                    self::fail("$act of '$id' was accepted");
                } catch (NotFoundException) {
                    self::assertSame(["alert-$theirs"], self::ids([], self::OTHER));
                }
            }
        }
    }

    public function testAFailedReadIsToldFromNothingToSay(): void
    {
        $alert = self::alert(time() - 60);
        self::q('RENAME TABLE 202_notification_pending TO 202_notification_pending_away');
        try {
            $answer = self::api()->list([]);
        } finally {
            self::q('RENAME TABLE 202_notification_pending_away TO 202_notification_pending');
        }
        self::assertSame(["alert-$alert"], array_column($answer['data'], 'id'), 'the signals that were read are answered');
        self::assertFalse($answer['complete']);
        self::assertSame('failed', $answer['signals']['postbacks_unsent']['status']);
        self::assertStringNotContainsString('202_notification', (string) json_encode($answer), 'the server\'s words stay in its log');
        self::assertStringContainsString('postbacks_unsent could not be read', (string) file_get_contents($this->log));
    }

    /** Spend with no conversion anywhere: no revenue says what one is worth, so no campaign is called losing or fine. */
    public function testCampaignsThatCannotBeJudgedAreSaidToBe(): void
    {
        self::clicks(self::LOSER, 200, 2.0);

        $answer = self::api()->list([]);
        self::assertSame([], $answer['data']);
        self::assertFalse($answer['complete']);
        self::assertSame('not_judged', $answer['signals']['losing_campaigns']['status']);
        self::assertStringContainsString('payout', (string) $answer['signals']['losing_campaigns']['reason']);
        self::assertSame('', (string) file_get_contents($this->log), 'nothing failed');
    }

    public function testAnAnswerNoSignalWasReadForIsAFailure(): void
    {
        $refused = array_fill_keys(array_diff(AttentionSignals::SIGNALS, [AttentionSignals::ALERTS]), 'x');
        $failure = null;
        self::q('RENAME TABLE 202_alert_log TO 202_alert_log_away');
        try {
            self::api(self::USER, $refused)->list([]);
        } catch (\RuntimeException $e) {
            $failure = $e->getMessage();
        } finally {
            self::q('RENAME TABLE 202_alert_log_away TO 202_alert_log');
        }
        self::assertStringContainsString('202_alert_log', (string) $failure, 'answered as though nothing needed attention');
    }

    /** A dismissal that cannot be read hides nothing on Home, and fails the list's signal. */
    public function testUnreadableDismissalsHideNothing(): void
    {
        self::queuedPostback();
        self::api()->dismiss('postbacks_unsent-0', []);
        self::q('RENAME TABLE 202_alert_state TO 202_alert_state_away');
        try {
            $home = p202_postback_queue_notice(self::$db, self::USER, self::BASE);
            $status = self::api(self::USER, ['alerts' => 'x'])->list([])['signals']['postbacks_unsent']['status'];
        } finally {
            self::q('RENAME TABLE 202_alert_state_away TO 202_alert_state');
        }
        self::assertNotSame('', $home);
        self::assertSame('failed', $status);
    }

    public function testItSaysWhenASignalHasMoreThanItLists(): void
    {
        for ($i = 0; $i <= AttentionSignals::LISTED; $i++) {
            self::alert(time() - 60 - $i);
        }
        $signal = self::api()->list([])['signals']['alerts'];
        self::assertSame([AttentionSignals::LISTED, true], [$signal['items'], $signal['truncated']]);
    }

    public function testWhatItCannotReadIsRefusedByName(): void
    {
        $alert = self::alert(time() - 60);
        foreach ([
            'include_dismised' => static fn () => self::api()->list(['include_dismised' => '1']),
            'include_dismissed' => static fn () => self::api()->list(['include_dismissed' => 'perhaps']),
            'days' => static fn () => self::api()->dismiss("alert-$alert", ['days' => 3]),
            'why' => static fn () => self::api()->restore("alert-$alert", ['why' => 'x']),
        ] as $field => $call) {
            try {
                $call();
                self::fail("$field was accepted");
            } catch (ValidationException $e) {
                self::assertSame([$field], array_keys($e->getFieldErrors()));
            }
        }
        self::assertSame(["alert-$alert"], self::ids());
    }

    /** 202_alert_state.alert_kind is varchar(40): a longer key would be cut, and never read back. */
    public function testEveryKindsDismissalFitsItsColumn(): void
    {
        $kinds = [
            ...array_map(static fn (AlertKind $k): string => $k->stateKey(), AlertKind::cases()),
            AttentionSignals::POSTBACKS_UNSENT, AttentionSignals::GOOGLE_FEED, 'losing_campaign',
            PostbackAuthNotice::OFF, PostbackAuthNotice::SWITCHED,
        ];
        foreach ($kinds as $kind) {
            self::assertLessThanOrEqual(40, strlen(Dismissals::KIND_PREFIX . $kind), $kind);
        }
    }
}
