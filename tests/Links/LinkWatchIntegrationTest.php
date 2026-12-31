<?php

declare(strict_types=1);

namespace Tests\Links;

use Api\V3\Controllers\AlertsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Alerts\AlertNotifier;
use Prosper202\Alerts\AlertRun;
use Prosper202\Alerts\AlertSettings;
use Prosper202\Alerts\MysqlAlertStore;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Database\Connection;
use Prosper202\Links\LinkProbe;
use Prosper202\Links\LinkState;
use Prosper202\Links\LinkWatch;
use Prosper202\Links\LinkWatchStore;
use Prosper202\Links\WatchedLinks;

/**
 * The hourly link check on a real server: which links it takes, when one is
 * alerted, and the redirector rules it switches. The sites answer as
 * $answers says, by host.
 *
 * @group integration
 */
final class LinkWatchIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 991201;
    private const OTHER = 991202;
    private const USERS = self::USER . ', ' . self::OTHER;
    private const ID = 991200;
    private const HOUR = 3600;

    private static int $now = 0;
    /** @var array<string, int|string> host => the HTTP status, a curl errno as 'e7', or where it redirects */
    private array $answers = [];
    /** @var list<string> "open|connect host" in the order asked */
    private array $asked = [];

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/202-config/functions-alerts-ui.php';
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
        self::$now = time();
        self::user(self::USER);
        self::user(self::OTHER);
        $this->settings(self::USER);
        // Every other account in the shared database keeps its links out of the run.
        self::q('UPDATE 202_alert_settings SET check_links = 0 WHERE user_id NOT IN (' . self::USERS . ')');
        self::q(
            'INSERT INTO 202_alert_settings SET user_id = '
            . self::OTHER
            . ', check_links = 0, notify_email = 0, updated_at = 1'
        );
    }

    private static function cleanUp(): void
    {
        self::q('DELETE rr FROM 202_rotator_rules_redirects rr JOIN 202_rotator_rules ru'
            . ' ON ru.id = rr.rule_id WHERE ru.rotator_id BETWEEN '
            . self::ID . ' AND ' . (self::ID + 9));
        self::q('DELETE FROM 202_rotator_rules WHERE rotator_id BETWEEN ' . self::ID . ' AND ' . (self::ID + 9));
        foreach (
            [
            '202_rotators', '202_landing_pages', '202_aff_campaigns', '202_dataengine', '202_link_checks',
            '202_link_rule_switches',
            '202_alert_settings', '202_alert_state', '202_alert_log', '202_users_pref', '202_users',
            ] as $table
        ) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USERS . ')');
        }
    }

    private function settings(
        int $user,
        bool $check = true,
        bool $open = false,
        bool $switch = false,
        bool $enabled = true
    ): void {
        (new MysqlAlertStore(new Connection(self::$db)))->saveSettings($user, new AlertSettings(
            enabled: $enabled,
            notifySlack: false,
            notifyEmail: false,
            notifyWebhook: false,
            checkLinks: $check,
            openOfferLinks: $open,
            switchOffDeadRules: $switch
        ));
    }

    /** A row whose other columns take what a loose server gives them. @param array<string, int|float|string|null> $row */
    private static function seed(string $table, array $row): void
    {
        self::q("SET SESSION sql_mode=''");
        self::row($table, $row);
        self::q(self::$strict);
    }

    private static function campaign(int $id, string $url, int $user = self::USER, array $more = []): void
    {
        self::seed('202_aff_campaigns', $more + [
            'aff_campaign_id' => $id, 'aff_campaign_id_public' => $id, 'user_id' => $user, 'aff_network_id' => 1,
            'aff_campaign_name' => 'Offer '
                . $id, 'aff_campaign_url' => $url, 'aff_campaign_url_2' => '', 'aff_campaign_url_3' => '',
            'aff_campaign_url_4' => '', 'aff_campaign_url_5' => '', 'aff_campaign_payout' => 1,
            'aff_campaign_time' => 1,
        ]);
    }

    private static function page(int $id, string $url, int $user = self::USER): void
    {
        self::seed('202_landing_pages', [
            'landing_page_id' => $id, 'landing_page_id_public' => $id, 'user_id' => $user, 'aff_campaign_id' => 0,
            'landing_page_nickname' => 'Page '
                . $id, 'landing_page_url' => $url, 'leave_behind_page_url' => '', 'landing_page_time' => 1,
        ]);
    }

    private static function click(
        int $campaign,
        int $page = 0,
        int $rotator = 0,
        int $ago = 60,
        int $user = self::USER
    ): void {
        static $id = self::ID * 1000;
        self::seed('202_dataengine', [
            'user_id' => $user, 'click_id' => ++$id, 'click_time' => self::$now - $ago, 'aff_campaign_id' => $campaign,
            'landing_page_id' => $page, 'rotator_id' => $rotator,
        ]);
    }

    /** A redirector whose default and rules are campaigns or URLs. @param list<int|string> $to @return list<int> the rules' ids */
    private static function redirector(int $id, int|string $default, array ...$rules): array
    {
        self::seed('202_rotators', ['id' => $id, 'public_id' => $id, 'user_id' => self::USER, 'name' => 'Split',
            'default_url' => is_string($default)
                ? $default
                : null, 'default_campaign' => is_int($default)
                ? $default
                : null]);
        $ids = [];
        foreach ($rules as $to) {
            $rule = self::insert("INSERT INTO 202_rotator_rules SET rotator_id = $id,"
                . " rule_name = 'Phones', status = 1");
            foreach ($to as $destination) {
                self::row('202_rotator_rules_redirects', ['rule_id' => $rule, 'name' => 'd',
                    is_int($destination) ? 'redirect_campaign' : 'redirect_url' => $destination]);
            }
            $ids[] = $rule;
        }

        return $ids;
    }

    /** @return array{checked: int, down: int, changed: int, off: int, on: int, offline: bool, tell: list<int>} */
    private function check(int $at, ?int $deadline = null): array
    {
        $guard = new WebhookGuard(static fn (string $host): array => ['93.184.216.34']);
        $probe = new LinkProbe($guard, function (array $options): array {
            $host = (string) parse_url((string) $options[CURLOPT_URL], PHP_URL_HOST);
            $connect = ($options[CURLOPT_CONNECT_ONLY] ?? false) === true;
            $this->asked[] = ($connect ? 'connect ' : 'open ') . $host;
            $is = $this->answers[$host] ?? 200;
            $reply = [
                'status' => $connect ? 0 : 200,
                'errno' => 0,
                'error' => null,
                'primary_ip' => '93.184.216.34',
                'redirect_url' => null,
            ];
            if (is_string($is) && $is[0] === 'e') {
                return ['status' => 0, 'errno' => (int) substr($is, 1), 'error' => 'failed'] + $reply;
            }
            if ($connect) {
                return $reply;
            }

            return is_string($is) ? ['status' => 302, 'redirect_url' => $is] + $reply : ['status' => $is] + $reply;
        });
        $this->asked = [];

        return (new LinkWatch(new Connection(self::$db), $probe, static function (int $seconds): void {
        }))->run($at, $deadline ?? time() + 60);
    }

    /** @return array<string, string> key => status */
    private static function statuses(int $user = self::USER): array
    {
        return array_map(
            static fn (array $row): string => $row['state']->status,
            (new LinkWatchStore(new Connection(self::$db)))->rows($user)
        );
    }

    private static function alerts(int $at): array
    {
        $conn = new Connection(self::$db);

        return (new AlertRun(
            $conn,
            new AlertNotifier($conn),
            AlertRun::linkDetectors()
        ))->run($at, time() + 60, [self::USER]);
    }

    /** @return list<array<string, mixed>> */
    private static function log(): array
    {
        return self::$db->query(
            'SELECT alert_kind, incident_key, message FROM 202_alert_log WHERE user_id = '
            . self::USER
            . ' ORDER BY alert_id'
        )
            ->fetch_all(MYSQLI_ASSOC);
    }

    private static function statusOf(int $rule): ?int
    {
        $row = self::$db->query("SELECT status FROM 202_rotator_rules WHERE id = $rule")->fetch_row();

        return $row === null || $row[0] === null ? null : (int) $row[0];
    }

    public function testItWatchesWhatTheAccountsRecentClicksWentTo(): void
    {
        self::campaign(self::ID, 'https://used.example.com/?s=[[subid]]');
        self::campaign(self::ID + 1, 'https://old.example.com/');
        self::campaign(self::ID + 2, 'https://theirs.example.com/', self::OTHER);
        self::campaign(
            self::ID + 3,
            'https://one.example.com/',
            self::USER,
            ['aff_campaign_rotate' => 1, 'aff_campaign_url_3' => 'https://three.example.com/']
        );
        self::campaign(self::ID + 4, 'https://removed.example.com/', self::USER, ['aff_campaign_deleted' => 1]);
        self::campaign(self::ID + 5, 'https://byrule.example.com/');
        self::page(self::ID, 'https://page.example.com/');
        self::page(self::ID + 1, 'https://unused.example.com/');
        self::redirector(
            self::ID,
            'https://default.example.com/',
            [self::ID + 5, 'https://ruleurl.example.com/'],
            [self::ID + 2]
        );
        self::redirector(self::ID + 1, 'https://idle.example.com/', ['https://idlerule.example.com/']);
        self::click(self::ID, self::ID);
        self::click(self::ID + 1, 0, 0, 8 * 86400);
        self::click(self::ID + 2);
        self::click(self::ID + 3, 0, self::ID);
        self::click(self::ID + 4);

        $watched = WatchedLinks::read(new Connection(self::$db), self::USER, self::$now);
        $urls = array_map(
            static fn ($link): string => (string) parse_url($link->url, PHP_URL_HOST),
            array_values($watched->links)
        );
        sort($urls);
        self::assertSame(['byrule.example.com', 'default.example.com', 'one.example.com', 'page.example.com',
            'ruleurl.example.com',
            'three.example.com', 'used.example.com'], $urls);
        self::assertSame(
            'offer Offer ' . (self::ID + 3) . ' (campaign #' . (self::ID + 3) . ', URL 2 of 2)',
            $watched->links['offer:' . (self::ID + 3) . ':2']->label
        );
        self::assertCount(2, $watched->rules);
        self::assertCount(2, $watched->rules[0]->destinations);
        self::assertSame(['offer:' . (self::ID + 5) . ':1'], $watched->rules[0]->destinations[0]);
        self::assertSame(['redirector_default:' . self::ID . ':1'], $watched->rules[0]->default);
        self::assertSame([], $watched->rules[1]->destinations, 'another account\'s campaign is no destination');
    }

    public function testAnOfferIsConnectedToAndALandingPageOpened(): void
    {
        self::campaign(self::ID, 'https://net.example.com/a?s=[[subid]]');
        self::campaign(self::ID + 1, 'https://net.example.com/b');
        self::page(self::ID, 'https://page.example.com/');
        self::click(self::ID, self::ID);
        self::click(self::ID + 1);
        $this->check(self::$now);
        sort($this->asked);
        self::assertSame(['connect net.example.com', 'open page.example.com'], $this->asked, 'one host is asked once');
        $this->check(self::$now + 600);
        self::assertSame([], $this->asked, 'not due yet');

        $this->settings(self::USER, true, true);
        $this->check(self::$now + self::HOUR);
        sort($this->asked);
        self::assertSame(['open net.example.com', 'open net.example.com', 'open page.example.com'], $this->asked);
        $this->check(self::$now + 2 * self::HOUR);
        self::assertContains('connect net.example.com', $this->asked);
        self::assertNotContains('open net.example.com', $this->asked, 'an offer is opened once a day');
        $this->check(self::$now + 25 * self::HOUR);
        self::assertContains('open net.example.com', $this->asked);
        $this->settings(self::USER, false);
        $this->check(self::$now + 26 * self::HOUR);
        self::assertSame([], $this->asked);
    }

    public function testAnOfferThatIsDownIsOpenedOnceAnHour(): void
    {
        self::campaign(self::ID, 'https://net.example.com/a');
        self::campaign(self::ID + 1, 'https://net.example.com/a');
        self::click(self::ID);
        $this->settings(self::USER, true, true);
        $this->answers = ['net.example.com' => 404];
        self::assertSame(1, $this->check(self::$now)['down']);
        self::assertSame(
            ['open net.example.com', 'open net.example.com'],
            $this->asked,
            'asked again before it is called down'
        );
        self::assertSame(0, $this->check(self::$now + self::HOUR)['down']);
        self::assertSame(['open net.example.com'], $this->asked);
        self::click(self::ID + 1);
        self::assertSame(1, $this->check(self::$now + 2 * self::HOUR)['down']);
        self::assertSame(
            ['open net.example.com', 'open net.example.com'],
            $this->asked,
            'one address, new for the second offer'
        );
        unset($this->answers['net.example.com']);
        $this->check(self::$now + 3 * self::HOUR);
        self::assertSame(['open net.example.com'], $this->asked);
        self::assertSame(
            ['offer:' . self::ID . ':1' => 'ok', 'offer:' . (self::ID + 1) . ':1' => 'ok'],
            self::statuses()
        );
        $this->check(self::$now + 4 * self::HOUR);
        self::assertSame(['connect net.example.com'], $this->asked, 'back to once a day');

        // Two offers share the address: the one down since longer is asked for first.
        self::q(
            "UPDATE 202_link_checks SET link_status = 'down', failures = 2, checked_at = 1 WHERE link_id = "
            . self::ID
        );
        $this->answers = ['net.example.com' => 404];
        $this->settings(self::USER, true, true);
        self::q('UPDATE 202_link_checks SET opened_at = 0 WHERE user_id = ' . self::USER);
        self::assertSame(1, $this->check(self::$now + 5 * self::HOUR)['down']);
        self::assertSame(['open net.example.com', 'open net.example.com'], $this->asked);
    }

    public function testAnOfferThatGoesSomewhereNewIsOpenedAgainTheNextHour(): void
    {
        self::campaign(self::ID, 'https://net.example.com/a');
        self::click(self::ID);
        $this->settings(self::USER, true, true);
        $this->check(self::$now);
        $this->answers = ['net.example.com' => 'https://new.example.com/'];
        self::assertSame(0, $this->check(self::$now + 25 * self::HOUR)['changed']);
        self::assertSame(1, $this->check(self::$now + 26 * self::HOUR)['changed']);
        self::assertSame(0, $this->check(self::$now + 27 * self::HOUR)['changed']);
        self::assertSame(['connect net.example.com'], $this->asked);
    }

    public function testALinkThatFailsTwiceIsAlertedOnceAndTheNextOneAgain(): void
    {
        self::campaign(self::ID, 'https://net.example.com/a');
        self::page(self::ID, 'https://page.example.com/x');
        self::click(self::ID, self::ID);
        self::assertSame(0, $this->check(self::$now)['down']);

        $this->answers = ['net.example.com' => 'e7'];
        $first = $this->check(self::$now + self::HOUR);
        self::assertSame([0, []], [$first['down'], $first['tell']]);
        self::assertSame(0, self::alerts(self::$now + self::HOUR)['unsent']);
        $second = $this->check(self::$now + 2 * self::HOUR);
        self::assertSame([1, [self::USER]], [$second['down'], $second['tell']]);
        self::assertSame(1, self::alerts(self::$now + 2 * self::HOUR)['unsent']);
        $log = self::log();
        self::assertSame(
            ['link_down', (string) (self::$now + self::HOUR)],
            [$log[0]['alert_kind'], (string) $log[0]['incident_key']]
        );
        self::assertStringContainsString(
            'offer Offer '
                . self::ID
                . ' (campaign #'
                . self::ID
                . '): net.example.com could not be reached, first seen 1 h ago',
            $log[0]['message']
        );

        // A 404 is asked twice at once, so it is down the hour it is found.
        $this->answers['page.example.com'] = 404;
        self::assertSame(1, $this->check(self::$now + 3 * self::HOUR)['down']);
        self::assertSame(1, self::alerts(self::$now + 3 * self::HOUR)['unsent'], 'one more link down is told');
        self::assertStringStartsWith('2 links you send visitors to are not working', self::log()[1]['message']);

        // The later one comes back: the first is still down and has been told.
        unset($this->answers['page.example.com']);
        self::assertSame(0, $this->check(self::$now + 4 * self::HOUR)['down']);
        self::assertSame(0, self::alerts(self::$now + 4 * self::HOUR)['unsent']);
        self::assertCount(2, self::log());
        self::assertSame(
            ['landing_page:' . self::ID . ':1' => 'ok', 'offer:' . self::ID . ':1' => 'down'],
            self::statuses()
        );
    }

    public function testALandingPageThatGoesSomewhereNewIsAlerted(): void
    {
        self::page(self::ID, 'https://page.example.com/?s=[[subid]]');
        self::click(0, self::ID);
        $this->check(self::$now);
        $this->answers = ['page.example.com' => 'https://else.example.net/'];
        self::assertSame(0, $this->check(self::$now + self::HOUR)['changed']);
        $run = $this->check(self::$now + 2 * self::HOUR);
        self::assertSame([1, [self::USER]], [$run['changed'], $run['tell']]);
        self::assertSame(1, self::alerts(self::$now + 2 * self::HOUR)['unsent']);
        self::assertSame('link_changed', self::log()[0]['alert_kind']);
        self::assertStringContainsString('now goes page.example.com → else.example.net (before: page.example.com),'
            . ' and no longer carries'
            . ' your click\'s values to the page it ends on', self::log()[0]['message']);
        $this->check(self::$now + 3 * self::HOUR);
        self::assertSame(0, self::alerts(self::$now + 3 * self::HOUR)['unsent'], 'told once');
        self::alerts(self::$now + 40 * self::HOUR);
        self::assertCount(1, self::log());
    }

    public function testAServerThatReachesNothingWaitsLonger(): void
    {
        foreach ([0, 1, 2] as $i) {
            self::campaign(self::ID + $i, "https://n$i.example.com/");
            self::click(self::ID + $i);
            $this->answers["n$i.example.com"] = 'e7';
        }
        for ($h = 0; $h < 3; $h++) {
            $run = $this->check(self::$now + $h * self::HOUR);
            self::assertSame([true, 3, 0], [$run['offline'], $run['checked'], $run['down']], "hour $h");
        }
        self::assertSame(3, $this->check(self::$now + 3 * self::HOUR)['down']);
    }

    public function testAChangedAddressStartsOverAndALinkNoLongerUsedIsForgotten(): void
    {
        self::campaign(self::ID, 'https://net.example.com/');
        self::campaign(self::ID + 1, 'https://aside.example.com/');
        self::click(self::ID);
        self::click(self::ID + 1);
        $this->answers = ['net.example.com' => 'e7'];
        $this->check(self::$now);
        $this->check(self::$now + self::HOUR);
        self::assertSame('down', self::statuses()['offer:' . self::ID . ':1']);
        self::q(
            "UPDATE 202_aff_campaigns SET aff_campaign_url = 'https://net.example.com/new' WHERE aff_campaign_id = "
            . self::ID
        );
        self::q(
            'DELETE FROM 202_dataengine WHERE user_id = '
            . self::USER
            . ' AND aff_campaign_id = '
            . (self::ID + 1)
        );
        $this->check(self::$now + self::HOUR + 60);
        self::assertSame(
            ['offer:' . self::ID . ':1' => 'failing'],
            self::statuses(),
            'checked again at once, from nothing'
        );
    }

    public function testARunOutOfTimeStartsWithTheOthersNextTime(): void
    {
        foreach ([0, 1] as $i) {
            self::campaign(self::ID + $i, "https://n$i.example.com/");
            self::click(self::ID + $i);
        }
        self::assertSame(0, $this->check(self::$now, time())['checked']);
        self::assertSame([], self::statuses(), 'none is recorded as checked');
        self::assertSame(2, $this->check(self::$now + 1)['checked']);
        foreach ([['n0', 'n1'], ['n1', 'n0']] as $i => $order) {
            self::q(
                'UPDATE 202_link_checks SET checked_at = IF(link_id = '
                . (self::ID + $i)
                . ', 1, 2) WHERE user_id = '
                . self::USER
            );
            $this->check(self::$now + (2 + $i) * self::HOUR);
            self::assertSame(
                array_map(static fn (string $n): string => "connect $n.example.com", $order),
                $this->asked
            );
        }
    }

    public function testARuleFollowsOnlyWhatTheCheckKnowsOfItsLinks(): void
    {
        self::campaign(self::ID, 'https://dead.example.com/');
        [$rule] = self::redirector(self::ID, 'https://default.example.com/', [self::ID]);
        self::page(self::ID, 'https://theirs.example.com/', self::OTHER);
        self::row('202_rotator_rules_redirects', ['rule_id' => $rule, 'name' => 'd', 'redirect_lp' => self::ID]);
        self::click(0, 0, self::ID);
        $this->settings(self::USER, true, true);
        $this->answers = ['dead.example.com' => 'e7'];
        $this->check(self::$now);
        self::assertSame(1, $this->check(self::$now + self::HOUR)['down']);

        // An address changed since, in a run with no time left for it.
        $this->settings(self::USER, true, true, true);
        self::q(
            "UPDATE 202_aff_campaigns SET aff_campaign_url = 'https://new.example.com/' WHERE aff_campaign_id = "
            . self::ID
        );
        self::assertSame(0, $this->check(self::$now + 2 * self::HOUR, time())['off']);
        self::q(
            "UPDATE 202_aff_campaigns SET aff_campaign_url = 'https://dead.example.com/' WHERE aff_campaign_id = "
            . self::ID
        );
        self::assertSame(
            1,
            $this->check(self::$now + 2 * self::HOUR)['off'],
            'another account\'s page is nowhere the rule can send to'
        );

        // Settings that cannot be read say nothing about the rule.
        self::q('UPDATE 202_alert_settings SET gap_multiple = 99 WHERE user_id = ' . self::USER);
        self::assertSame(0, $this->check(self::$now + 3 * self::HOUR)['on']);
        self::assertSame(0, self::statusOf($rule));
        self::q('UPDATE 202_alert_settings SET gap_multiple = 5 WHERE user_id = ' . self::USER);

        // Its owner has it on again: the page no longer says it is off.
        $store = new LinkWatchStore(new Connection(self::$db));
        self::assertSame([$rule], array_keys($store->switchedOff(self::USER)));
        self::q("UPDATE 202_rotator_rules SET status = 1 WHERE id = $rule");
        self::assertSame([], $store->switchedOff(self::USER));
        self::q("UPDATE 202_rotator_rules SET status = 0 WHERE id = $rule");

        // An answer that may be only for this check is an answer.
        $this->answers = ['dead.example.com' => 403];
        self::assertSame(1, $this->check(self::$now + 4 * self::HOUR)['on']);
        self::assertSame(['unknown', 1], [self::statuses()['offer:' . self::ID . ':1'], self::statusOf($rule)]);

        // A rule removed while it is off leaves nothing behind.
        $this->answers = ['dead.example.com' => 'e7'];
        $this->check(self::$now + 5 * self::HOUR);
        self::assertSame(1, $this->check(self::$now + 6 * self::HOUR)['off']);
        self::q("DELETE FROM 202_rotator_rules WHERE id = $rule");
        $this->check(self::$now + 7 * self::HOUR);
        self::assertSame(
            '0',
            self::$db->query(
                'SELECT COUNT(*) FROM 202_link_rule_switches WHERE user_id = '
                . self::USER
            )->fetch_row()[0]
        );
    }

    public function testARuleIsOffWhileItsLinksAreDownAndComesBack(): void
    {
        self::campaign(self::ID, 'https://dead.example.com/');
        [$dead, $half] = self::redirector(
            self::ID,
            'https://default.example.com/',
            [self::ID, 'https://dead2.example.com/'],
            [self::ID, 'https://fine.example.com/']
        );
        self::click(0, 0, self::ID);
        $this->answers = ['dead.example.com' => 'e7', 'dead2.example.com' => 'e7'];
        $this->check(self::$now);
        $this->check(self::$now + self::HOUR);
        self::assertSame([1, 1], [self::statusOf($dead), self::statusOf($half)], 'not asked for');

        $this->settings(self::USER, true, false, true);
        self::assertSame(
            [1, 0],
            array_values(array_intersect_key($this->check(self::$now + 2 * self::HOUR), ['off' => 1, 'on' => 1]))
        );
        self::assertSame([0, 1], [self::statusOf($dead), self::statusOf($half)], 'the rule with a link that works stays');
        self::alerts(self::$now + 2 * self::HOUR);
        self::assertStringContainsString('Switched off until their links answer', self::log()[0]['message']);
        self::assertStringContainsString('rule Phones of redirector Split', self::log()[0]['message']);
        $answer = (new AlertsController(self::$db))->links(self::USER);
        self::assertSame([$dead], array_column($answer['rules_switched_off'], 'rule_id'));

        // One answers again: the clicks of the week may be the default's alone.
        unset($this->answers['dead2.example.com']);
        self::assertSame(1, $this->check(self::$now + 3 * self::HOUR)['on']);
        self::assertSame(1, self::statusOf($dead));
        self::assertSame([], (new LinkWatchStore(new Connection(self::$db)))->switchedOff(self::USER));

        // Down again, and switched back on by its owner: left alone.
        $this->answers['dead2.example.com'] = 'e7';
        $this->check(self::$now + 4 * self::HOUR);
        self::assertSame(1, $this->check(self::$now + 5 * self::HOUR)['off']);
        self::q("UPDATE 202_rotator_rules SET status = 1 WHERE id = $dead");
        self::assertSame(0, $this->check(self::$now + 6 * self::HOUR)['off']);
        self::assertSame(1, self::statusOf($dead));
    }

    public function testARuleIsNotSwitchedOffForADefaultThatIsDownAndComesBackWithTheSetting(): void
    {
        [$rule] = self::redirector(self::ID, 'https://default.example.com/', ['https://dead.example.com/']);
        self::page(self::ID, 'https://page.example.com/');
        self::click(0, self::ID, self::ID);
        $this->settings(self::USER, true, false, true);
        $this->answers = ['dead.example.com' => 'e7', 'default.example.com' => 'e7'];
        $this->check(self::$now);
        $this->check(self::$now + self::HOUR);
        self::assertSame(1, self::statusOf($rule));
        unset($this->answers['default.example.com']);
        self::assertSame(1, $this->check(self::$now + 2 * self::HOUR)['off']);
        self::assertSame(0, self::statusOf($rule));

        foreach (
            [
            fn () => $this->settings(self::USER, true, false, false),
            fn () => $this->settings(self::USER, true, false, true, false),
            ] as $i => $turnOff
        ) {
            $turnOff();
            self::assertSame(1, $this->check(self::$now + (3 + 2 * $i) * self::HOUR)['on'], "way $i");
            self::assertSame(1, self::statusOf($rule));
            $this->settings(self::USER, true, false, true);
            $this->check(self::$now + (4 + 2 * $i) * self::HOUR);
            self::assertSame(0, self::statusOf($rule));
        }
    }

    public function testAnotherAccountsRuleIsNeverSwitched(): void
    {
        [$rule] = self::redirector(self::ID, 'https://default.example.com/', ['https://dead.example.com/']);
        self::q('UPDATE 202_rotators SET user_id = ' . self::OTHER . ' WHERE id = ' . self::ID);
        self::click(0, 0, self::ID);
        $this->settings(self::USER, true, false, true);
        $this->answers = ['dead.example.com' => 'e7'];
        $this->check(self::$now);
        $this->check(self::$now + self::HOUR);
        self::assertSame([1, []], [self::statusOf($rule), self::statuses()]);
    }

    public function testTheApiAndThePageListWhatTheCheckFound(): void
    {
        self::campaign(self::ID, 'https://net.example.com/secret-key?s=[[subid]]');
        self::page(self::ID, 'https://page.example.com/');
        self::click(self::ID, self::ID);
        $this->answers = ['net.example.com' => 'e7'];
        $this->check(self::$now);
        $this->check(self::$now + self::HOUR);
        $answer = (new AlertsController(self::$db))->links(self::USER);
        self::assertSame([true, 7, []], [$answer['checking'], $answer['days'], $answer['rules_switched_off']]);
        $links = array_column($answer['data'], null, 'kind');
        self::assertSame(['down', 'net.example.com', self::ID, null, self::$now, null], [
            $links['offer']['status'], $links['offer']['host'], $links['offer']['campaign_id'],
            $links['offer']['route'],
            $links['offer']['down_since'], $links['offer']['opened_at'],
        ]);
        self::assertSame(['ok', ['page.example.com'], 200], [
            $links['landing_page']['status'], $links['landing_page']['route'], $links['landing_page']['http_status'],
        ]);
        self::assertStringNotContainsString('secret-key', (string) json_encode($answer));

        $html = p202_watched_links_panel(self::$db, self::USER, 'https://t.example.com/');
        self::assertStringContainsString('p202-pill--bad">Down</span>', $html);
        self::assertLessThan(
            strpos($html, 'Landing page Page'),
            strpos($html, 'Offer Offer'),
            'a link that is down comes first'
        );
        self::assertStringContainsString('None yet', p202_watched_links_panel(self::$db, self::OTHER, '/'));
        self::assertStringContainsString('not being checked', p202_watched_links_panel(self::$db, self::OTHER, '/'));
    }

    public function testTheSettingsCardShowsAndSavesTheSwitches(): void
    {
        require_once dirname(__DIR__, 2) . '/202-config/functions-account-ui.php';
        if (!function_exists('get_absolute_url')) {
            eval('function get_absolute_url(): string { return "/"; }');
        }
        $_SESSION['token'] = 'a-token';
        $this->settings(self::USER, true, false, true);
        $view = p202_alerts_view(self::$db, self::USER);
        self::assertNotNull($view['settings']);
        $html = p202_alerts_card($view['settings'], $view['contact'], [], []);
        foreach (
            [
            'check_links' => true,
            'open_offer_links' => false,
            'switch_off_dead_rules' => true,
            ] as $name => $on
        ) {
            self::assertSame(1, preg_match('/name="alerts_' . $name . '" value="1"( checked)?>/', $html, $m), $name);
            self::assertSame($on, isset($m[1]), $name);
        }
        self::assertStringContainsString(
            '<code>alert.link_down</code> or <code>alert.link_changed</code> (or to every event)',
            $html
        );
        $refused = p202_alerts_card(
            $view['settings'],
            $view['contact'],
            ['alerts_open_offer_links' => 'Open offer links must be on or off.'],
            []
        );
        self::assertStringContainsString('data-p202-remember="alerts-links-advanced" open>', $refused);
    }

    public function testTheWebhookPayloadsHoldToTheirSchema(): void
    {
        self::campaign(self::ID, 'https://net.example.com/');
        self::page(self::ID, 'https://page.example.com/');
        self::click(self::ID, self::ID);
        $this->check(self::$now);
        $this->answers = ['net.example.com' => 'e7', 'page.example.com' => 'https://else.example.net/'];
        $this->check(self::$now + self::HOUR);
        $this->check(self::$now + 2 * self::HOUR);
        $conn = new Connection(self::$db);
        $activity = \Prosper202\Alerts\AccountActivity::read($conn, self::USER, self::$now + 2 * self::HOUR);
        $kinds = [];
        foreach (AlertRun::linkDetectors() as $detector) {
            foreach ($detector->detect($conn, $activity, AlertSettings::defaults()) as $alert) {
                $kinds[] = $alert->kind->value;
                \Tests\Schema\InterfaceSchemasMatchCodeTest::assertAlertAnswers($alert);
                $links = json_decode((string) $alert->payload()['links'], true, 8, JSON_THROW_ON_ERROR);
                self::assertSame([self::ID, 1], [$links[0]['id'], count($links)]);
            }
        }
        self::assertSame(['alert.link_down', 'alert.link_changed'], $kinds);
        self::assertSame(LinkState::DOWN, self::statuses()['offer:' . self::ID . ':1']);
    }

    public function testWithoutTheUpgradesTableAndColumnsTheAlertsStillRun(): void
    {
        self::q('RENAME TABLE 202_link_checks TO 202_link_checks_away,'
            . ' 202_link_rule_switches TO 202_link_rule_switches_away');
        try {
            self::assertSame([], self::statuses());
            self::assertSame(0, self::alerts(self::$now)['errors']);
            self::assertNull(LinkWatch::hourly(self::$db, [], dirname(__DIR__, 2)));
        } finally {
            self::q('RENAME TABLE 202_link_checks_away TO 202_link_checks,'
                . ' 202_link_rule_switches_away TO 202_link_rule_switches');
        }
    }
}
