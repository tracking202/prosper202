<?php

declare(strict_types=1);

namespace Tests\Edge;

use Api\V3\Apps\Android\InstallToken;
use Api\V3\Apps\Android\InstallTokenKey;
use Api\V3\Controllers\AdministrationController;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickDeletion;
use Prosper202\Click\ClickId;
use Prosper202\Click\ClickRetention;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Click\RepeatVisitOutcomes;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Edge\EdgeClick;
use Prosper202\Edge\EdgeIngest;
use Prosper202\Edge\EdgeKeys;
use Prosper202\Edge\EdgeLedger;
use Prosper202\Edge\EdgeVisit;
use Prosper202\Edge\EdgeVisitReader;

/**
 * POST /edge/clicks over HTTP: who may call it, what it refuses, and that a
 * batch sent again, a click that fails and a request that dies each leave the
 * install with every click once and whole.
 *
 * @group integration
 */
final class EdgeIngestIntegrationTest extends TestCase
{
    use EdgeServed;

    private const OWNER = 5301;
    private const OTHER = 5302;
    private const TRACKER = 105361;
    private const REDIRECTOR = 105363;
    private const FIRST = ClickId::EDGE_FIRST + 5_300_000;

    private static int $next = self::FIRST;

    public static function setUpBeforeClass(): void
    {
        if (!self::serve()) {
            return;
        }
        self::cleanUp();
        foreach ([self::OWNER, self::OTHER] as $user) {
            self::user($user);
            self::row('202_users_pref', [
                'user_id' => $user, 'user_pref_privacy' => 'disabled', 'user_keyword_searched_or_bidded' => 'bidded',
            ]);
            self::row('202_aff_campaigns', [
                'aff_campaign_id' => $user + 20, 'aff_campaign_id_public' => $user, 'user_id' => $user,
                'aff_network_id' => 0, 'aff_campaign_name' => "campaign of $user", 'aff_campaign_url' => 'https://offer.example/',
                'aff_campaign_payout' => 1, 'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => 1,
            ]);
        }
        self::row('202_rotators', [
            'id' => 5350, 'public_id' => 5350, 'user_id' => self::OWNER, 'name' => 'r', 'default_url' => 'https://d.example/',
        ]);
        foreach ([[5361, 0], [5363, 5350]] as [$id, $rotator]) {
            self::row('202_trackers', [
                'tracker_id' => $id, 'user_id' => self::OWNER, 'tracker_id_public' => $id + 100000,
                'aff_campaign_id' => $rotator === 0 ? 5321 : 0, 'text_ad_id' => 0, 'ppc_account_id' => 0,
                'landing_page_id' => 0, 'rotator_id' => $rotator, 'click_cpc' => 0.1, 'click_cloaking' => 0, 'tracker_time' => 1,
            ]);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
        }
        self::stopServing();
    }

    private static function cleanUp(): void
    {
        foreach (ClickRetention::TABLES as $table) {
            self::q("DELETE FROM $table WHERE click_id BETWEEN " . self::FIRST . ' AND ' . (self::FIRST + 99999));
        }
        foreach ([
            '202_trackers' => 'tracker_id', '202_aff_campaigns' => 'aff_campaign_id', '202_rotators' => 'id',
            '202_users_pref' => 'user_id', '202_last_ips' => 'user_id', '202_identity_visitors' => 'user_id',
            '202_identity_signals' => 'user_id', '202_attribution_rollup_dirty' => 'user_id', '202_ipqs_progress' => 'user_id',
            '202_attribution_models' => 'user_id', '202_attribution_rollup_dirty_clicks' => 'user_id',
            '202_conversion_logs' => 'user_id', '202_users' => 'user_id', '202_repeat_visit_outcomes' => 'user_id',
            '202_repeat_visit_superseded' => 'user_id', '202_dirty_hours' => 'user_id',
        ] as $table => $id) {
            self::q("DELETE FROM $table WHERE $id BETWEEN 5300 AND 5399");
        }
        self::q('DELETE FROM 202_attribution_pending WHERE conv_id = 5390');
        self::q('DELETE FROM 202_edge_refusals');
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function click(array $fields = []): array
    {
        $id = $fields['id'] ?? ++self::$next;

        return $fields + [
            'id' => $id, 'at' => time() - 5, 'entry' => 'direct', 'tracker' => self::TRACKER,
            'url' => 'https://edge.example/tracking202/redirect/dl.php?t202id=' . self::TRACKER, 'ip' => '81.2.69.142',
            'headers' => ['user-agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0 Safari/537.36'],
            'campaign_id' => 5321, 'cpc' => '0.10', 'payout' => '1.00', 'destination' => "https://offer.example/?s=$id",
        ];
    }

    /** How many tables hold a row of the click, its receipt aside. */
    private static function tablesHolding(int $clickId): int
    {
        $held = 0;
        foreach (array_diff(ClickRetention::TABLES, ['202_edge_clicks']) as $table) {
            $held += (int) (self::one("SELECT COUNT(*) FROM $table WHERE click_id = $clickId") > 0);
        }

        return $held;
    }

    /** @return array<string, string> a checksum of every table a click is written to */
    private static function everything(): array
    {
        $sums = [];
        foreach ([...ClickRetention::TABLES, '202_last_ips', '202_edge_state', '202_attribution_rollup_dirty'] as $table) {
            $sums[$table] = json_encode(self::requireScratch()->query("SELECT * FROM $table")->fetch_all());
            self::assertIsString(json_encode($table));
        }

        return array_map(static fn ($s): string => md5((string) $s), $sums);
    }

    public function testABatchSentAgainChangesNothingAndTheTotalsCountEachClickOnce(): void
    {
        $before = (int) self::one('SELECT clicks_stored FROM 202_edge_state');
        $batch = [self::click(), self::click(['at' => time() - 90000]), self::click(['ip' => '2a00:1450:4001:81b::200e'])];
        [$status, $body] = self::send($batch);
        self::assertSame(200, $status, self::serverLog());
        self::assertSame(['stored' => 3, 'already_stored' => 0, 'refused' => 0, 'retry' => 0], array_slice($body['data'], 0, 4));
        self::assertSame(array_column($batch, 'id'), array_column($body['data']['clicks'], 'id'));
        $held = self::everything();
        self::assertSame(['already_stored', 'already_stored', 'already_stored'], self::statuses($batch));
        [$status, $body] = self::send($batch, false);
        self::assertSame([200, 3], [$status, $body['data']['already_stored']], 'and as plain JSON');
        self::assertSame($held, self::everything());
        $state = self::requireScratch()->query('SELECT * FROM 202_edge_state')->fetch_assoc();
        self::assertSame($before + 3, (int) $state['clicks_stored']);
        self::assertSame($batch[2]['id'], (int) $state['highest_click_id']);
        self::assertSame('0', (string) self::one('SELECT COUNT(*) FROM 202_clicks_counter WHERE click_id >= ' . ClickId::EDGE_FIRST));
    }

    /** The figure Settings and GET /system/info show. */
    public function testTheTotalIsTheInstallsOwnClicksAndTheEdgesTogether(): void
    {
        $total = static fn (): int => (int) (new AdministrationController(self::requireScratch(), 1))
            ->info()['data']['clicks_recorded'];
        $before = $total();
        for ($i = 0; $i < 2; $i++) {
            self::assertSame(302, self::request('GET', '/tracking202/redirect/dl.php?t202id=' . self::TRACKER)[0], self::serverLog());
        }
        self::assertSame($before + 2, $total());
        $batch = [self::click(), self::click(), self::click()];
        self::assertSame(['stored', 'stored', 'stored', 'refused'], self::statuses([...$batch, self::click(['campaign_id' => 1])]));
        self::assertSame($before + 5, $total());
        self::statuses($batch);
        self::q("DELETE FROM 202_clicks WHERE click_id = {$batch[0]['id']}");
        self::assertSame($before + 5, $total(), 'a click sent twice is one, and one deleted since was recorded');
        // A database before the upgrade that makes the table.
        self::q('RENAME TABLE 202_edge_state TO 202_edge_state_away');
        try {
            self::assertSame((int) self::one('SELECT MAX(click_id) FROM 202_clicks_counter'), $total());
        } finally {
            self::q('RENAME TABLE 202_edge_state_away TO 202_edge_state');
        }
    }

    /** MySQL 8 keeps the NULL it answered for a new, empty counter for a day. */
    public function testTheTotalCountsClicksMadeAfterTheCounterWasReadEmpty(): void
    {
        $total = static fn (): mixed => (new AdministrationController(self::requireScratch(), 1))
            ->info()['data']['clicks_recorded'];
        self::q('RENAME TABLE 202_clicks_counter TO 202_clicks_counter_away');
        try {
            // Twice: only the drop clears the statistics kept under the name.
            self::q('CREATE TABLE 202_clicks_counter LIKE 202_clicks_counter_away');
            self::q('DROP TABLE 202_clicks_counter');
            self::q('CREATE TABLE 202_clicks_counter LIKE 202_clicks_counter_away');
            // Before anything opens the table: a read that opened it first is answered 1.
            self::one("SELECT `AUTO_INCREMENT` FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '202_clicks_counter'");
            $edge = (int) self::one('SELECT clicks_stored FROM 202_edge_state');
            self::assertSame($edge, $total(), 'no click of its own yet');
            self::q('INSERT INTO 202_clicks_counter (click_id) VALUES (NULL), (NULL), (NULL)');
            self::assertSame($edge + 3, $total());
            self::assertSame(['stored'], self::statuses([self::click()]));
            self::assertSame($edge + 4, $total());
        } finally {
            self::q('DROP TABLE IF EXISTS 202_clicks_counter');
            self::q('RENAME TABLE 202_clicks_counter_away TO 202_clicks_counter');
        }
    }

    public function testTheSameIdWithOtherContentsIsRefusedReportedAndLogged(): void
    {
        $click = self::click(['cpc' => '0.20']);
        self::assertSame(['stored'], self::statuses([$click]));
        $held = self::everything();
        [$status, $body] = self::send([['cpc' => '9.99'] + $click]);
        self::assertSame(200, $status);
        $answer = $body['data']['clicks'][0];
        self::assertSame([$click['id'], 'refused', 'conflict'], [$answer['id'], $answer['status'], $answer['reason']]);
        self::assertStringContainsString('stored with other contents', $answer['message']);
        self::assertSame($held, self::everything());
        self::assertStringContainsString("Click {$click['id']} is stored with other contents", self::serverLog());
        self::assertSame('conflict', self::one("SELECT reason FROM 202_edge_refusals WHERE click_id = {$click['id']}"));
        self::statuses([['cpc' => '9.99'] + $click]);
        self::assertSame('2', self::one("SELECT times FROM 202_edge_refusals WHERE click_id = {$click['id']}"));
    }

    public function testAnIdSentTwiceInOneBatchIsComparedWithTheFirst(): void
    {
        $one = self::click();
        $two = self::click();
        $other = ['payout' => '7.00'] + $two;
        self::assertSame(['stored', 'already_stored', 'stored', 'refused'], self::statuses([$one, $one, $two, $other]));
        self::assertSame('1.00000', self::one("SELECT click_payout FROM 202_clicks WHERE click_id = {$two['id']}"));
    }

    /** One click the database refuses is undone and answered alone, wherever it stands in its chunk. */
    public function testAClickTheDatabaseRefusesIsUndoneAlone(): void
    {
        $batch = array_map(static fn (): array => self::click(), range(1, 7));
        $bad = $batch[3]['id'];
        // A row under its id that no click left: the insert after 202_clicks' own refuses it.
        self::q("INSERT INTO 202_clicks_tracking (click_id, c1_id, c2_id, c3_id, c4_id) VALUES ($bad, 0, 0, 0, 0)");
        [$status, $body] = self::send($batch);
        self::assertSame(200, $status);
        self::assertSame(
            ['stored', 'stored', 'stored', 'refused', 'stored', 'stored', 'stored'],
            array_column($body['data']['clicks'], 'status'),
            self::serverLog()
        );
        self::assertSame('value_refused', $body['data']['clicks'][3]['reason']);
        self::assertSame(1, self::tablesHolding($bad), 'only the row that was there');
        self::assertNull(self::one("SELECT 1 FROM 202_edge_clicks WHERE click_id = $bad"));
        foreach ([0, 1, 2, 4, 5, 6] as $n) {
            self::assertGreaterThanOrEqual(9, self::tablesHolding($batch[$n]['id']));
        }
        self::assertStringContainsString("click $bad is refused: ", self::serverLog());
    }

    /** @return iterable<string, array{string}> */
    public static function refusingTables(): iterable
    {
        yield 'by one of its rows' => ['202_clicks_tracking'];
        yield 'by its keyword, before a row is written' => ['202_keywords'];
    }

    /**
     * What makes a click a repeat visit is a visit that is stored: one the
     * database refused leaves the next from its address the first.
     *
     * @dataProvider refusingTables
     */
    public function testAVisitAfterARefusedOneFromItsAddressIsNotItsRepeat(string $table): void
    {
        $net = $table === '202_keywords' ? '81.2.70.' : '81.2.71.';
        $ip = $net . '1';
        $word = 'refused' . bin2hex(random_bytes(4));
        $batch = [];
        foreach ([$word, 'second', 'third', 'fourth'] as $n => $keyword) {
            $batch[] = self::click([
                'ip' => $ip, 'at' => time() - 100 + $n,
                'url' => 'https://edge.example/tracking202/redirect/dl.php?t202id=' . self::TRACKER . "&t202kw=$keyword",
            ]);
        }
        // Another address between them, which none of it touches.
        $batch[] = self::click(['ip' => $net . '2', 'at' => time() - 99]);
        $refused = $table === '202_keywords' ? "NEW.keyword = '$word'" : "NEW.click_id = {$batch[0]['id']}";
        self::q("CREATE TRIGGER p202_test_refuses BEFORE INSERT ON $table FOR EACH ROW BEGIN IF $refused THEN"
            . " SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO = 1366, MESSAGE_TEXT = 'Incorrect string value'; END IF; END");
        try {
            self::assertSame(['refused', 'stored', 'stored', 'stored', 'stored'], self::statuses($batch), self::serverLog());
        } finally {
            self::q('DROP TRIGGER p202_test_refuses');
        }
        $filtered = array_map(
            static fn (array $c): ?string => self::one("SELECT click_filtered FROM 202_clicks WHERE click_id = {$c['id']}"),
            $batch
        );
        self::assertSame([null, '0', '1', '1', '0'], $filtered);
        self::assertSame((string) $batch[1]['at'], self::one('SELECT GROUP_CONCAT(l.time) FROM 202_last_ips AS l'
            . " JOIN 202_ips AS i ON i.ip_id = l.ip_id WHERE i.ip_address = '$ip'"));
        $ids = implode(', ', array_column($batch, 'id'));
        self::assertSame('4', self::one("SELECT COUNT(*) FROM 202_edge_clicks WHERE finished = 1 AND click_id IN ($ids)"));
        self::assertSame('4', self::one("SELECT COUNT(*) FROM 202_dataengine WHERE click_id IN ($ids)"));
        self::assertSame(array_fill(0, 4, 'already_stored'), self::statuses(array_slice($batch, 1)));
    }

    /** Each refusal has the rest of its address read again: only so many a request, and every request ends some. */
    public function testManyRefusedFromOneAddressAreNotReadAgainWithoutEnd(): void
    {
        $batch = array_map(static fn (int $n): array => self::click(['ip' => '81.2.72.1', 'at' => time() - 100 + $n]), range(1, 13));
        $ids = array_column(array_slice($batch, 0, 12), 'id');
        self::q('CREATE TRIGGER p202_test_refuses BEFORE INSERT ON 202_clicks_tracking FOR EACH ROW BEGIN'
            . ' IF NEW.click_id IN (' . implode(', ', $ids) . ") THEN SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO = 1366,"
            . " MESSAGE_TEXT = 'Incorrect string value'; END IF; END");
        try {
            [$status, $body] = self::send($batch);
            self::assertSame(503, $status);
            self::assertSame(
                [...array_fill(0, 10, 'refused'), ...array_fill(0, 3, 'retry')],
                array_column($body['data']['clicks'], 'status')
            );
            self::assertSame(['refused', 'refused', 'stored'], self::statuses(array_slice($batch, 10)), self::serverLog());
        } finally {
            self::q('DROP TRIGGER p202_test_refuses');
        }
        self::assertSame('0', self::one("SELECT click_filtered FROM 202_clicks WHERE click_id = {$batch[12]['id']}"));
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function refusedClicks(): iterable
    {
        yield 'an id of the install\'s own' => [['id' => ClickId::EDGE_FIRST - 1], 'id_out_of_range', '10000000000'];
        yield 'an id with too many digits for a public id' => [['id' => 1_000_000_000_000], 'id_out_of_range', '999999999999'];
        yield 'an id as text' => [['id' => '10000000001'], 'invalid', 'id is a whole number'];
        yield 'another account\'s campaign' => [['campaign_id' => 5322], 'not_the_accounts', 'campaign_id 5322'];
        yield 'a campaign that does not exist' => [['campaign_id' => 5399], 'not_the_accounts', 'campaign_id 5399'];
        yield 'a tracking link that does not exist' => [['tracker' => 999999999], 'tracker_unknown', '999999999'];
        yield 'a direct link called a redirector' => [['entry' => 'redirector'], 'tracker_unknown', 'no redirector'];
        yield 'an account' => [['user_id' => 5302], 'invalid', '"user_id"'];
        yield 'a cookie' => [['headers' => ['cookie' => 'a=b']], 'invalid', '"cookie"'];
        yield 'a time to come' => [['at' => time() + 4000], 'invalid', 'future'];
        yield 'a time in milliseconds' => [['at' => time() * 1000], 'invalid', 'future'];
        yield 'an amount as a number' => [['cpc' => 0.1], 'invalid', 'cpc'];
        yield 'an amount below 0' => [['cpc' => '-0.1'], 'invalid', 'cpc'];
        yield 'a cost the column cannot hold' => [['cpc' => '100.00'], 'invalid', '99.99999'];
        yield 'no address' => [['ip' => 'unknown'], 'invalid', 'ip'];
        yield 'another click\'s public id' => [['public_id' => '1010000000001123456'], 'invalid', 'public_id'];
        yield 'a header line in a URL' => [['destination' => "https://a.example/\r\nX: y"], 'invalid', 'destination'];
    }

    /**
     * @dataProvider refusedClicks
     * @param array<string, mixed> $fields
     */
    public function testAClickThatIsNotTheInstallsToStoreIsRefusedAndTheOthersStored(array $fields, string $reason, string $says): void
    {
        $good = self::click();
        $bad = $fields + self::click();
        [$status, $body] = self::send([$bad, $good]);
        self::assertSame(200, $status, self::serverLog());
        [$refused, $stored] = $body['data']['clicks'];
        self::assertSame(['refused', $reason], [$refused['status'], $refused['reason'] ?? null]);
        self::assertStringContainsString($says, $refused['message']);
        self::assertSame('stored', $stored['status']);
        if (is_int($bad['id'])) {
            self::assertSame(0, self::tablesHolding($bad['id']));
            $at = is_int($bad['at']) && $bad['at'] < 0xFFFFFFFF ? $bad['at'] : 0;
            self::assertSame("$reason $at", self::one("SELECT CONCAT(reason, ' ', click_time) FROM 202_edge_refusals WHERE click_id = {$bad['id']}"));
        }
    }

    public function testAReClickWaitsForItsClickAndIsStoredOnce(): void
    {
        $click = self::click([
            'entry' => 'redirector', 'tracker' => self::REDIRECTOR, 'campaign_id' => 0, 'at' => time() - 60,
            'url' => 'https://edge.example/tracking202/redirect/rtr.php?t202id=' . self::REDIRECTOR,
        ]);
        $again = ['reclick' => true, 'at' => time() - 10] + $click;
        [$status, $body] = self::send([$again]);
        self::assertSame([503, 'retry'], [$status, $body['data']['clicks'][0]['status']]);
        self::assertStringContainsString('send the click first', $body['data']['clicks'][0]['message']);
        self::assertSame(['stored', 'stored'], self::statuses([$again, $click]), self::serverLog());
        self::assertSame(['already_stored', 'already_stored'], self::statuses([$again, $click]));
        self::assertSame('2', self::one("SELECT COUNT(*) FROM 202_clicks WHERE click_id = {$click['id']}"));
        self::assertSame('1', self::one("SELECT COUNT(*) FROM 202_dataengine WHERE click_id = {$click['id']}"));
    }

    /** @return iterable<string, array{string, array<string, string>}> what the link says, and the browser */
    public static function refusals(): iterable
    {
        yield 'by the link' => ['&p202_consent=0', []];
        yield 'by Global Privacy Control' => ['', ['sec-gpc' => '1']];
    }

    /**
     * rtr.php records it as a new click: the click before may be somebody else's.
     *
     * @dataProvider refusals
     * @param array<string, string> $says
     */
    public function testAVisitThatRefusesIsNoReClick(string $query, array $says): void
    {
        $click = self::click([
            'entry' => 'redirector', 'tracker' => self::REDIRECTOR, 'campaign_id' => 0, 'at' => time() - 60,
            'url' => 'https://edge.example/tracking202/redirect/rtr.php?t202id=' . self::REDIRECTOR,
        ]);
        $refusing = ['at' => time() - 10, 'url' => $click['url'] . '&lpr=1' . $query, 'headers' => $says + $click['headers']] + $click;
        self::assertSame(['stored'], self::statuses([$click]), self::serverLog());
        $before = self::everything();

        [$status, $body] = self::send([['reclick' => true] + $refusing]);
        $answer = $body['data']['clicks'][0];
        self::assertSame([200, 'refused', 'invalid'], [$status, $answer['status'], $answer['reason'] ?? null]);
        self::assertStringContainsString('send it as a new click', $answer['message']);
        self::assertSame($before, self::everything(), 'the first click is as it was');
        self::assertNull(self::one("SELECT 1 FROM 202_click_consent_refusals WHERE click_id = {$click['id']}"));

        $new = ['id' => ++self::$next] + $refusing;
        $again = ['reclick' => true, 'at' => time() - 5] + $click;
        self::assertSame(['stored', 'stored'], self::statuses([$new, $again]), self::serverLog());
        self::assertSame('1', self::one("SELECT 1 FROM 202_click_consent_refusals WHERE click_id = {$new['id']}"));
        self::assertNull(self::one("SELECT 1 FROM 202_click_consent_refusals WHERE click_id = {$click['id']}"));
        self::assertSame('2', self::one("SELECT COUNT(*) FROM 202_clicks WHERE click_id = {$click['id']}"), 'a visitor who does not refuse re-clicks');
    }

    /** A request that died after its clicks were committed: sent again, what it left undone is done. */
    public function testAClickLeftUnfinishedIsFinishedWhenSentAgain(): void
    {
        $click = self::click(['visitor_id' => str_repeat('9a', 16), 'ip' => '81.2.69.150']);
        self::statuses([$click]);
        $whole = self::tablesHolding($click['id']);
        foreach (['202_dataengine', '202_clicks_visitor', '202_identity_observations', '202_click_request_flags'] as $table) {
            self::q("DELETE FROM $table WHERE click_id = {$click['id']}");
        }
        self::q("UPDATE 202_edge_clicks SET finished = 0 WHERE click_id = {$click['id']}");
        self::assertSame($whole - 4, self::tablesHolding($click['id']));
        self::assertSame(['already_stored'], self::statuses([$click]), self::serverLog());
        self::assertSame($whole, self::tablesHolding($click['id']));
        self::assertSame('1', self::one("SELECT finished FROM 202_edge_clicks WHERE click_id = {$click['id']}"));
        self::assertNull(
            self::one("SELECT 1 FROM 202_clicks_filter_reason WHERE click_id = {$click['id']}"),
            'the visit is not taken for its own repeat'
        );
    }

    /** What was complete for a stretch of time is told of a click that lands in it afterwards. */
    public function testALateClickIsPutWhereItsTimeSays(): void
    {
        $at = time() - 4 * 86400;
        self::row('202_attribution_models', [
            'user_id' => self::OWNER, 'model_name' => 'm', 'model_slug' => 'm',
            'model_type' => 'last_touch', 'weighting_config' => '{}', 'created_at' => 1, 'updated_at' => 1,
        ]);
        // Every edge click of the account writes its row; this one is a run that got past the clicks below.
        self::q('DELETE FROM 202_ipqs_progress WHERE user_id = ' . self::OWNER);
        self::row('202_ipqs_progress', ['user_id' => self::OWNER, 'cursor_time' => $at + 500, 'cursor_click_id' => 7, 'last_run_at' => 1]);
        $visitor = str_repeat('7b', 16);
        $converted = self::click(['at' => $at + 200, 'visitor_id' => $visitor]);
        self::statuses([$converted]);
        self::row('202_conversion_logs', [
            'conv_id' => 5390, 'click_id' => $converted['id'], 'transaction_id' => 'late', 'campaign_id' => 5321,
            'click_payout' => 1, 'user_id' => self::OWNER, 'click_time' => $at + 200, 'conv_time' => $at + 300, 'deleted' => 0,
            'time_difference' => '', 'ip' => '', 'pixel_type' => 0, 'user_agent' => '',
            'dedupe_key' => 'late',
        ]);
        self::q('DELETE FROM 202_attribution_rollup_dirty WHERE user_id = ' . self::OWNER);
        self::q('DELETE FROM 202_attribution_pending WHERE conv_id = 5390');
        self::q('DELETE FROM 202_ledger_state');
        self::row('202_ledger_state', ['state_id' => 1, 'head' => str_repeat('0', 32), 'started_at' => 1, 'clicks_through' => time(), 'swept_at' => time()]);

        self::statuses([self::click(['at' => $at + 400, 'visitor_id' => $visitor])]);
        self::assertNull(self::one('SELECT 1 FROM 202_attribution_pending WHERE conv_id = 5390'), 'a click after the conversion');
        self::statuses([self::click(['at' => $at, 'visitor_id' => $visitor])]);
        $hour = intdiv($at, 3600);
        self::assertSame('1', self::one('SELECT 1 FROM 202_attribution_rollup_dirty WHERE user_id = ' . self::OWNER
            . " AND hour_from <= $hour AND hour_to >= $hour"));
        self::assertSame((string) $at, self::one('SELECT late_from FROM 202_ipqs_progress WHERE user_id = ' . self::OWNER));
        self::assertSame('late_click', self::one('SELECT reason FROM 202_attribution_pending WHERE conv_id = 5390'));
        self::assertSame((string) $at, self::one('SELECT late_from FROM 202_ledger_state'), 'the event ledger reads it');
        self::q('DELETE FROM 202_ledger_state');
    }

    /** A repeat visit's outcomes count on the real click before it, which may be the one that comes last. */
    public function testALateClickIsTheRealClickOfARepeatVisitAlreadyCounted(): void
    {
        // The start of an hour: the clicks 7200 and 7300 seconds on are in one.
        $at = intdiv(time(), 3600) * 3600 - 5 * 86400;
        $visitor = str_repeat('8b', 16);
        $repeat = self::click(['at' => $at + 7200, 'visitor_id' => $visitor, 'ip' => '81.2.69.161']);
        self::statuses([$repeat]);
        self::q("REPLACE INTO 202_clicks_filter_reason (click_id, filter_reason) VALUES ({$repeat['id']}, 'repeat_visit')");
        self::q('UPDATE 202_clicks SET click_filtered = 1 WHERE click_id = ' . $repeat['id']);
        $conn = new Connection(self::requireScratch());
        (new MysqlConversionRepository($conn))->record(self::OWNER, [
            'click_id' => $repeat['id'], 'payout' => '1', 'source' => 'postback', 'transaction_id' => 'repeat',
            'conv_time' => $at + 7300, 'skip_ltv' => true, 'skip_bridge' => true,
        ], MatchMethod::CLICK_ID);
        $counted = static fn (): ?string => self::one('SELECT counted_click_id FROM 202_repeat_visit_outcomes WHERE click_id = ' . $repeat['id']);
        self::assertSame((string) $repeat['id'], $counted());
        $hour = intdiv($at + 7200, 3600) * 3600;
        $queued = static fn (): ?string => self::one('SELECT 1 FROM 202_dirty_hours WHERE processed = 0 AND user_id = ' . self::OWNER . " AND click_time_from = $hour");
        self::q('DELETE FROM 202_dirty_hours WHERE user_id = ' . self::OWNER);

        self::statuses([self::click(['at' => $at + 9000, 'visitor_id' => $visitor, 'ip' => '81.2.69.162'])]);
        self::assertNull($queued(), 'a click after the repeat visit');
        $real = self::click(['at' => $at, 'visitor_id' => $visitor, 'ip' => '81.2.69.163']);
        self::statuses([$real]);
        self::assertSame('1', $queued());
        (new RepeatVisitOutcomes($conn))->refreshRange(self::OWNER, $hour, $hour + 3599);
        self::assertSame((string) $real['id'], $counted());

        $redirected = self::click([
            'entry' => 'redirector', 'tracker' => self::REDIRECTOR, 'campaign_id' => 0, 'at' => $at + 7300,
            'url' => 'https://edge.example/tracking202/redirect/rtr.php?t202id=' . self::REDIRECTOR,
        ]);
        self::assertSame(['stored'], self::statuses([$redirected]));
        self::row('202_repeat_visit_outcomes', ['click_id' => $redirected['id'], 'user_id' => self::OWNER, 'campaign_id' => 0,
            'click_time' => $at + 7300, 'counted_click_id' => $redirected['id'], 'is_repeat' => 1, 'has_outcomes' => 1]);
        self::q('DELETE FROM 202_dirty_hours WHERE user_id = ' . self::OWNER);
        self::assertSame(['stored'], self::statuses([['reclick' => true, 'at' => $at + 20000] + $redirected]));
        self::assertSame('1', $queued(), 'a re-click moves a repeat visit out of the hour it is counted in');
    }

    public function testWhileAnotherBatchIsBeingStoredTheClicksAreAskedForAgain(): void
    {
        self::assertSame('1', self::one("SELECT GET_LOCK(CONCAT('p202_edge_clicks_', SHA1(DATABASE())), 0)"));
        try {
            $click = self::click();
            [$status, $headers, $body] = self::request('POST', '/api/v3/edge/clicks', [
                'Authorization: Bearer ' . self::$key,
            ], (string) json_encode(['clicks' => [$click]]));
        } finally {
            self::one("SELECT RELEASE_LOCK(CONCAT('p202_edge_clicks_', SHA1(DATABASE())))");
        }
        self::assertSame(503, $status);
        self::assertMatchesRegularExpression('/^Retry-After: 5\r$/mi', $headers);
        self::assertSame('retry', json_decode($body, true)['data']['clicks'][0]['status']);
        self::assertSame(0, self::tablesHolding($click['id']));
    }

    /** A lock another transaction holds is the moment's fault: the whole chunk is undone and asked for again. */
    public function testAChunkThatCannotBeWrittenNowIsAskedForAgainWhole(): void
    {
        $batch = [self::click(), self::click()];
        self::assertSame(['retry', 'retry'], array_column(self::storeWhileLocked($batch), 'status'));
        self::assertSame([0, 0], array_map(static fn (array $c): int => self::tablesHolding($c['id']), $batch));
        self::assertSame(['stored', 'stored'], self::statuses($batch));
    }

    /**
     * A replay after days: a re-click is given up when its click is not
     * coming, not when the click beside it is only asked for again.
     */
    public function testAnOldReClickIsAskedForAgainWithItsClick(): void
    {
        $visit = static function (): array {
            $click = self::click([
                'entry' => 'redirector', 'tracker' => self::REDIRECTOR, 'campaign_id' => 0, 'at' => time() - 3 * 86400,
                'url' => 'https://edge.example/tracking202/redirect/rtr.php?t202id=' . self::REDIRECTOR,
            ]);

            return [$click, ['reclick' => true, 'at' => $click['at'] + 60] + $click];
        };
        $visits = static fn (array $click): string
            => (string) self::one("SELECT COUNT(*) FROM 202_clicks WHERE click_id = {$click['id']}");

        $unlocked = $visit();
        self::assertSame(['stored', 'stored'], self::statuses($unlocked), self::serverLog());
        self::assertSame('2', $visits($unlocked[0]));

        $locked = $visit();
        [, $alone] = $visit();
        $answers = self::storeWhileLocked([...$locked, $alone]);
        self::assertSame(['retry', 'retry', 'refused'], array_column($answers, 'status'));
        self::assertStringContainsString('send both again', $answers[1]['message']);
        self::assertSame('click_unknown', $answers[2]['reason'], 'one whose click was not sent is given up');
        self::assertNull(self::one("SELECT 1 FROM 202_edge_refusals WHERE click_id = {$locked[0]['id']}"));
        self::assertSame('0', $visits($locked[0]));
        self::assertSame(['stored', 'stored'], self::statuses($locked), self::serverLog());
        self::assertSame('2', $visits($locked[0]));
    }

    /**
     * What a batch is answered while another transaction holds the totals' row.
     *
     * @param list<mixed> $batch
     * @return list<array{id: ?int, status: string, reason?: string, message?: string}>
     */
    private static function storeWhileLocked(array $batch): array
    {
        $holder = mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) getenv('P202_TEST_DB_USER'),
            (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::statuses([self::click()]);
        $db = self::requireScratch();
        $db->query('SET SESSION innodb_lock_wait_timeout = 1');
        $holder->begin_transaction();
        $holder->query('SELECT * FROM 202_edge_state WHERE state_id = 1 FOR UPDATE');
        try {
            return (new EdgeIngest($db, new Connection($db)))->store($batch, time());
        } finally {
            $holder->rollback();
            $db->query('SET SESSION innodb_lock_wait_timeout = 50');
        }
    }

    /** What is left undone is asked for until it is done, whatever stops it. */
    public function testAnUnfinishedClickIsAskedForAgainUntilItIsFinished(): void
    {
        $click = self::click();
        self::statuses([$click]);
        $undo = static function () use ($click): void {
            self::q("DELETE FROM 202_dataengine WHERE click_id = {$click['id']}");
            self::q("UPDATE 202_edge_clicks SET finished = 0 WHERE click_id = {$click['id']}");
        };
        $undo();
        self::q('RENAME TABLE 202_trackers TO trackers_away');
        try {
            [$status, $body] = self::send([$click]);
            self::assertSame([503, 'retry'], [$status, $body['data']['clicks'][0]['status']]);
        } finally {
            self::q('RENAME TABLE trackers_away TO 202_trackers');
        }
        self::assertSame(['already_stored'], self::statuses([$click]));
        self::assertSame('1', self::one("SELECT finished FROM 202_edge_clicks WHERE click_id = {$click['id']}"));

        // Its link was deleted since: it can't be read again, and it is in the reports all the same.
        $undo();
        self::q('UPDATE 202_trackers SET tracker_id_public = 105399 WHERE tracker_id = 5361');
        try {
            self::assertSame(['already_stored'], self::statuses([$click]), self::serverLog());
        } finally {
            self::q('UPDATE 202_trackers SET tracker_id_public = ' . self::TRACKER . ' WHERE tracker_id = 5361');
        }
        self::assertSame('1', self::one("SELECT finished FROM 202_edge_clicks WHERE click_id = {$click['id']}"));
        self::assertSame('1', self::one("SELECT COUNT(*) FROM 202_dataengine WHERE click_id = {$click['id']}"));
    }

    /** A connection takes a server's three-byte UTF-8, which carries no emoji (errno 3988, 1267 on MariaDB). */
    public function testAnEmojiIsStoredWhateverTheServersCharacterSet(): void
    {
        $emoji = self::click(['url' => self::click()['url'] . '&t202kw=%F0%9F%98%80' . bin2hex(random_bytes(4))]);
        $other = self::click();
        $db = self::hooked('');
        try {
            self::assertTrue($db->query('SET NAMES utf8mb3 COLLATE utf8mb3_unicode_ci'));
            $answers = (new EdgeIngest($db, new Connection($db)))->store([$emoji, $other], time());
        } finally {
            $db->close();
        }
        self::assertSame(['stored', 'stored'], array_column($answers, 'status'));
    }

    /** A click deleted by its id once it is stored gets none of the rows written after it. */
    public function testAClickDeletedBeforeItsBatchIsFinishedLeavesNoRows(): void
    {
        $db = new class (
            (string) getenv('P202_TEST_DB_HOST'),
            (string) getenv('P202_TEST_DB_USER'),
            (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        ) extends \mysqli {
            private bool $wrote = false;
            public ?\Closure $stored = null;

            public function prepare(string $query): \mysqli_stmt|false
            {
                $this->wrote = $this->wrote || str_starts_with($query, 'INSERT INTO 202_clicks_advance');

                return parent::prepare($query);
            }

            public function commit(int $flags = 0, ?string $name = null): bool
            {
                $done = parent::commit($flags, $name);
                if ($this->wrote && $this->stored !== null) {
                    [$run, $this->stored] = [$this->stored, null];
                    $run();
                }

                return $done;
            }
        };
        self::assertTrue($db->query("SET SESSION sql_mode = ''"));
        $gone = self::click(['visitor_id' => str_repeat('7c', 16), 'ip' => '81.2.69.151']);
        $kept = self::click(['visitor_id' => str_repeat('7d', 16), 'ip' => '81.2.69.152']);
        $deleted = 0;
        $db->stored = static function () use ($gone, &$deleted): void {
            $conn = new Connection(self::requireScratch());
            $deleted = (new ClickRetention($conn))->deleteClicks([$gone['id']])['202_clicks'];
        };
        try {
            $answers = (new EdgeIngest($db, new Connection($db)))->store([$gone, $kept], time());
        } finally {
            $db->close();
        }
        self::assertSame(1, $deleted);
        self::assertSame(['stored', 'stored'], array_column($answers, 'status'));
        self::assertSame(0, self::tablesHolding($gone['id']));
        foreach (['202_clicks', '202_click_request_flags', '202_identity_observations', '202_clicks_visitor'] as $table) {
            self::assertNotSame('0', self::one("SELECT COUNT(*) FROM $table WHERE click_id = {$kept['id']}"), $table);
        }
    }

    /** What follows a click's own rows is written under its lock, for a click still there. */
    public function testAClickDeletedBeforeItIsFinishedLeavesNothing(): void
    {
        $deleted = self::click(['visitor_id' => bin2hex(random_bytes(16))]);
        $other = self::click(['visitor_id' => bin2hex(random_bytes(16))]);
        $db = self::hooked('FORCE INDEX (click_id)');
        $db->before = static function () use ($deleted): void {
            $conn = new Connection(self::requireScratch());
            $deletion = new ClickDeletion($conn, new MysqlConversionRepository($conn), new ClickRetention($conn));
            self::assertSame(1, $deletion->delete(self::OWNER, [$deleted['id']])['clicks_deleted']);
        };
        try {
            $answers = (new EdgeIngest($db, new Connection($db)))->store([$deleted, $other], time());
            self::assertNull($db->before, 'the click was deleted once the batch was committed');
        } finally {
            $db->close();
        }
        self::assertSame(['stored', 'stored'], array_column($answers, 'status'));
        self::assertSame(0, self::tablesHolding($deleted['id']));
        foreach (['202_click_request_flags', '202_clicks_visitor', '202_dataengine'] as $table) {
            self::assertSame('1', self::one("SELECT COUNT(*) FROM $table WHERE click_id = {$other['id']}"), $table);
        }
    }

    /** A re-click whose receipt can't be marked finished is asked for again, as a click is. */
    public function testAReClickThatIsNotFinishedIsAskedForAgain(): void
    {
        $click = self::click([
            'entry' => 'redirector', 'tracker' => self::REDIRECTOR, 'campaign_id' => 0,
            'url' => 'https://edge.example/tracking202/redirect/rtr.php?t202id=' . self::REDIRECTOR,
        ]);
        self::assertSame(['stored'], self::statuses([$click]), self::serverLog());
        $again = ['reclick' => true, 'at' => time()] + $click;
        $db = self::hooked('SET finished = 1');
        $db->before = static fn () => throw new \RuntimeException('the connection is gone');
        try {
            $ingest = new EdgeIngest($db, new Connection($db));
            self::assertSame('retry', $ingest->store([$again], time())[0]['status']);
            $db->before = static fn () => throw new \RuntimeException('the connection is gone');
            self::assertSame('retry', $ingest->store([$again], time())[0]['status']);
            self::assertSame('already_stored', $ingest->store([$again], time())[0]['status']);
        } finally {
            $db->close();
        }
        self::assertSame('2', self::one("SELECT COUNT(*) FROM 202_edge_clicks WHERE click_id = {$click['id']} AND finished = 1"));
        self::assertSame('2', self::one("SELECT COUNT(*) FROM 202_clicks WHERE click_id = {$click['id']}"));
    }

    /** @return iterable<string, array{bool}> */
    public static function visitsWithNoReportRows(): iterable
    {
        yield 'a click' => [false];
        yield 'a re-click' => [true];
    }

    /**
     * Report rows that can neither be made nor left to the cron job are asked
     * for again: marked finished, they would be missing for good.
     *
     * @dataProvider visitsWithNoReportRows
     */
    public function testAClickIsNotFinishedWhileItsReportRowsAreNeitherMadeNorQueued(bool $reclick): void
    {
        $click = self::click([
            'entry' => 'redirector', 'tracker' => self::REDIRECTOR, 'campaign_id' => 0,
            'url' => 'https://edge.example/tracking202/redirect/rtr.php?t202id=' . self::REDIRECTOR,
        ]);
        if ($reclick) {
            self::assertSame(['stored'], self::statuses([$click]), self::serverLog());
            $click = ['reclick' => true, 'at' => time()] + $click;
        }
        $rows = "SELECT COUNT(*) FROM 202_dataengine WHERE click_id = {$click['id']} AND click_time = {$click['at']}";
        $unfinished = "SELECT COUNT(*) FROM 202_edge_clicks WHERE click_id = {$click['id']} AND finished = 0";
        self::q('RENAME TABLE 202_dataengine TO dataengine_away, 202_dirty_hours TO dirty_hours_away');
        try {
            foreach ([1, 2] as $time) {
                [$status, $body] = self::send([$click]);
                self::assertSame([503, 'retry'], [$status, $body['data']['clicks'][0]['status']], "time $time");
                self::assertSame('1', self::one($unfinished));
            }
        } finally {
            self::q('RENAME TABLE dataengine_away TO 202_dataengine, dirty_hours_away TO 202_dirty_hours');
        }
        self::assertSame(['already_stored'], self::statuses([$click]), self::serverLog());
        self::assertSame(['0', '1'], [self::one($unfinished), self::one($rows)]);
    }

    /** A connection that runs $before once, ahead of the first statement that says $words. */
    private static function hooked(string $words): \mysqli
    {
        $db = new class (
            (string) getenv('P202_TEST_DB_HOST'),
            (string) getenv('P202_TEST_DB_USER'),
            (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        ) extends \mysqli {
            public string $words = '';
            public ?\Closure $before = null;

            public function prepare(string $query): \mysqli_stmt|false
            {
                if ($this->before !== null && str_contains($query, $this->words)) {
                    [$run, $this->before] = [$this->before, null];
                    $run();
                }

                return parent::prepare($query);
            }
        };
        $db->words = $words;
        self::assertTrue($db->query("SET SESSION sql_mode = ''"));

        return $db;
    }

    public function testClicksPastTheRequestsTimeAreAskedForAgain(): void
    {
        $db = self::requireScratch();
        $seconds = 0.0;
        $clock = static function () use (&$seconds): float {
            return $seconds += 6.0;
        };
        $batch = [self::click(), self::click(), self::click(), self::click()];
        $answers = (new EdgeIngest($db, new Connection($db), $clock, 1))->store($batch, time());
        self::assertSame(['stored', 'stored', 'retry', 'retry'], array_column($answers, 'status'));
        self::assertSame(['already_stored', 'already_stored', 'stored', 'stored'], self::statuses($batch));
    }

    /** A flag that asks for no write is refused, not passed over. */
    public function testAPreviewIsRefusedAndStoresNothing(): void
    {
        foreach (['dry_run', 'staged'] as $flag) {
            $click = self::click();
            [$status, , $answer] = self::request(
                'POST',
                "/api/v3/edge/clicks?$flag=1",
                ['Authorization: Bearer ' . self::$key],
                (string) json_encode(['clicks' => [$click]])
            );
            self::assertSame(422, $status, $answer);
            self::assertStringContainsString("$flag is not supported", $answer);
            self::assertSame('dry_run_unsupported', json_decode($answer, true)['code'] ?? null);
            self::assertSame(0, self::tablesHolding($click['id']));
        }
    }

    /** Why a click was filtered is stored with it: a request that died after it leaves the reason. */
    public function testAFilteredClicksReasonIsStoredInItsTransaction(): void
    {
        $db = self::requireScratch();
        $clicks = [self::click(['ip' => '81.2.69.178']), self::click(['ip' => '81.2.69.178'])];
        $conn = new Connection($db);
        $visits = (new EdgeVisitReader($db, $conn))->read(array_map(
            static fn (array $c): EdgeClick => EdgeClick::read($c, time()),
            $clicks
        ))['visits'];
        $conn->transaction(static fn () => (new MysqlClickRepository($conn))->recordClicksInTransaction(
            array_map(static fn (EdgeVisit $v) => $v->record, $visits)
        ));
        self::assertSame('1', self::one("SELECT click_filtered FROM 202_clicks WHERE click_id = {$clicks[1]['id']}"));
        self::assertSame(
            'repeat_visit',
            self::one("SELECT filter_reason FROM 202_clicks_filter_reason WHERE click_id = {$clicks[1]['id']}")
        );
        self::assertNull(self::one("SELECT 1 FROM 202_clicks_filter_reason WHERE click_id = {$clicks[0]['id']}"));
    }

    /** A click that arrives days late is no repeat of a visit its address made days after it. */
    public function testALateClickIsNotARepeatOfAVisitDaysAfterIt(): void
    {
        $today = self::click(['ip' => '81.2.69.177']);
        $days = self::click(['ip' => '81.2.69.177', 'at' => time() - 3 * 86400]);
        $hour = self::click(['ip' => '81.2.69.177', 'at' => time() - 3600]);
        foreach ([[$today, '0'], [$days, '0'], [$hour, '1']] as [$click, $filtered]) {
            self::assertSame(['stored'], self::statuses([$click]));
            self::assertSame($filtered, self::one("SELECT click_filtered FROM 202_clicks WHERE click_id = {$click['id']}"));
        }
    }

    /** Editing a redirector removes rules that clicks still on their way were sent by. */
    public function testAClickSentByARuleRemovedSinceIsStoredWithIt(): void
    {
        $redirector = static fn (int $rule, int $redirect): array => self::click([
            'entry' => 'redirector', 'tracker' => self::REDIRECTOR, 'campaign_id' => 0, 'rule_id' => $rule,
            'redirect_id' => $redirect,
            'url' => 'https://edge.example/tracking202/redirect/rtr.php?t202id=' . self::REDIRECTOR,
        ]);
        self::row('202_rotators', [
            'id' => 5351, 'public_id' => 5351, 'user_id' => self::OWNER, 'name' => 'r2', 'default_url' => 'https://d.example/',
        ]);
        self::row('202_rotators', [
            'id' => 5352, 'public_id' => 5352, 'user_id' => self::OTHER, 'name' => 'r3', 'default_url' => 'https://d.example/',
        ]);
        foreach ([5391 => 5350, 5392 => 5351, 5393 => 5352] as $rule => $rotator) {
            self::row('202_rotator_rules', [
                'id' => $rule, 'rotator_id' => $rotator, 'rule_name' => 'x', 'splittest' => 0, 'status' => 1, 'position' => 1,
            ]);
            self::row('202_rotator_rules_redirects', [
                'id' => $rule, 'rule_id' => $rule, 'weight' => '0', 'name' => '', 'redirect_url' => 'https://z.example/',
            ]);
        }
        try {
            $late = $redirector(5391, 5391);
            self::q('DELETE FROM 202_rotator_rules WHERE id = 5391');
            self::q('DELETE FROM 202_rotator_rules_redirects WHERE id = 5391');
            $moved = $redirector(5392, 5392);
            self::assertSame(['stored', 'stored'], self::statuses([$late, $moved]), self::serverLog());
            foreach ([[$late, '5350 5391 5391'], [$moved, '5351 5392 5392']] as [$click, $route]) {
                self::assertSame($route, self::one("SELECT CONCAT_WS(' ', rotator_id, rule_id, rule_redirect_id)"
                    . " FROM 202_clicks_rotator WHERE click_id = {$click['id']}"));
            }
            foreach ([[5393, 5393, 'rule_id 5393'], [5392, 5393, 'redirect_id 5393'], [0, 5392, 'redirect_id 5392']] as [$rule, $redirect, $says]) {
                $answer = self::send([$redirector($rule, $redirect)])[1]['data']['clicks'][0];
                self::assertSame(['refused', 'not_the_accounts'], [$answer['status'], $answer['reason']]);
                self::assertStringContainsString($says, $answer['message']);
            }
        } finally {
            self::q('DELETE FROM 202_rotator_rules WHERE id BETWEEN 5391 AND 5393');
            self::q('DELETE FROM 202_rotator_rules_redirects WHERE id BETWEEN 5391 AND 5393');
        }
    }

    /** A click's rows say what its latest visit was, in whatever order its re-clicks arrive. */
    public function testAnEarlierReClickArrivingLastLeavesTheLatestVisitsValues(): void
    {
        foreach (['in one batch', 'in a batch of its own'] as $how) {
            $url = 'https://edge.example/tracking202/redirect/rtr.php?t202id=' . self::REDIRECTOR;
            $click = self::click([
                'entry' => 'redirector', 'tracker' => self::REDIRECTOR, 'campaign_id' => 0, 'at' => time() - 60, 'url' => $url,
            ]);
            $earlier = ['reclick' => true, 'at' => time() - 40, 'url' => $url . '&c1=earlier', 'destination' => 'https://e.example/'] + $click;
            $latest = ['reclick' => true, 'at' => time() - 20, 'url' => $url . '&c1=latest', 'destination' => 'https://l.example/'] + $click;
            foreach ($how === 'in one batch' ? [[$click, $latest, $earlier]] : [[$click, $latest], [$earlier]] as $batch) {
                self::assertSame(array_fill(0, count($batch), 'stored'), self::statuses($batch), self::serverLog());
            }
            $id = $click['id'];
            self::assertSame('3', self::one("SELECT COUNT(*) FROM 202_clicks WHERE click_id = $id"));
            self::assertSame('latest', self::one('SELECT c.c1 FROM 202_clicks_tracking AS t JOIN 202_tracking_c1 AS c'
                . " ON c.c1_id = t.c1_id WHERE t.click_id = $id"), $how);
            self::assertSame('https://l.example/', self::one('SELECT u.site_url_address FROM 202_clicks_site AS s'
                . ' JOIN 202_site_urls AS u ON u.site_url_id = s.click_redirect_site_url_id'
                . " WHERE s.click_id = $id"), $how);
        }
    }

    /** A re-click is not asked for again for ever when its click will not come. */
    public function testAReClickOfAClickThatWillNotComeIsRefused(): void
    {
        $click = self::click([
            'entry' => 'redirector', 'tracker' => self::REDIRECTOR, 'campaign_id' => 5322, 'at' => time() - 60,
            'url' => 'https://edge.example/tracking202/redirect/rtr.php?t202id=' . self::REDIRECTOR,
        ]);
        $again = ['reclick' => true, 'campaign_id' => 0, 'at' => time() - 10] + $click;
        foreach ([[$again, $click], [$again, ['cpc' => 1] + $click]] as $batch) {
            [$status, $body] = self::send($batch);
            self::assertSame([200, 'refused', 'click_unknown'], [
                $status, $body['data']['clicks'][0]['status'], $body['data']['clicks'][0]['reason'] ?? null,
            ]);
        }
        self::assertSame(['retry'], self::statuses([$again]), 'the click may still come');
        self::assertSame(['refused'], self::statuses([['at' => time() - 90000] + $again]));

        // A click that is itself asked for again is still on its way, however old.
        $db = self::requireScratch();
        $old = ['at' => time() - 90000, 'campaign_id' => 0] + $click;
        $clock = [0.0, 0.0, 20.0, 1.0]; // out of time for the click, and not for the re-click
        $answers = (new EdgeIngest($db, new Connection($db), static function () use (&$clock): float {
            return (float) array_shift($clock);
        }, 1))->store([self::click(), $old, ['reclick' => true, 'at' => time() - 89000] + $old], time());
        self::assertSame(['stored', 'retry', 'retry'], array_column($answers, 'status'));
        self::assertStringContainsString('send the click first', $answers[2]['message']);
    }

    /** A late re-click is scored for fraud, and its click joins the journeys its visitor's conversions made since. */
    public function testALateReClickIsPutWhereItsTimeSays(): void
    {
        $at = time() - 7200;
        $visitor = str_repeat('5d', 16);
        $click = self::click([
            'entry' => 'redirector', 'tracker' => self::REDIRECTOR, 'campaign_id' => 0, 'at' => $at,
            'url' => 'https://edge.example/tracking202/redirect/rtr.php?t202id=' . self::REDIRECTOR,
        ]);
        $converted = self::click(['at' => $at + 200, 'visitor_id' => $visitor]);
        self::statuses([$click, $converted]);
        self::row('202_conversion_logs', [
            'conv_id' => 5389, 'click_id' => $converted['id'], 'transaction_id' => 'late re-click', 'campaign_id' => 5321,
            'click_payout' => 1, 'user_id' => self::OWNER, 'click_time' => $at + 200, 'conv_time' => $at + 300, 'deleted' => 0,
            'time_difference' => '', 'ip' => '', 'pixel_type' => 0, 'user_agent' => '', 'dedupe_key' => 'late re-click',
        ]);
        self::q('DELETE FROM 202_ipqs_progress WHERE user_id = ' . self::OWNER);
        self::row('202_ipqs_progress', ['user_id' => self::OWNER, 'cursor_time' => $at + 500, 'cursor_click_id' => 7, 'last_run_at' => 1]);
        try {
            self::assertSame(['stored'], self::statuses([['reclick' => true, 'at' => $at + 100, 'visitor_id' => $visitor] + $click]));
            self::assertSame((string) ($at + 100), self::one('SELECT late_from FROM 202_ipqs_progress WHERE user_id = ' . self::OWNER));
            self::assertSame('late_click', self::one('SELECT reason FROM 202_attribution_pending WHERE conv_id = 5389'));
        } finally {
            self::q('DELETE FROM 202_conversion_logs WHERE conv_id = 5389');
            self::q('DELETE FROM 202_attribution_pending WHERE conv_id = 5389');
            self::q('DELETE FROM 202_ipqs_progress WHERE user_id = ' . self::OWNER);
        }
    }

    /** A campaign with visitor recognition off keeps it off for clicks its link was sent before it took another campaign. */
    public function testTheCampaignTheVisitorWasSentToDecidesRecognition(): void
    {
        self::row('202_aff_campaigns', [
            'aff_campaign_id' => 5330, 'aff_campaign_id_public' => 5330, 'user_id' => self::OWNER, 'identity_signals' => 0,
            'aff_network_id' => 0, 'aff_campaign_name' => 'recognises nobody', 'aff_campaign_url' => 'https://offer.example/',
            'aff_campaign_payout' => 1, 'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => 1,
        ]);
        $off = self::click(['campaign_id' => 5330, 'visitor_id' => str_repeat('3c', 16)]);
        $on = self::click(['visitor_id' => str_repeat('3c', 16)]);
        self::assertSame(['stored', 'stored'], self::statuses([$off, $on]));
        self::assertNull(self::one("SELECT 1 FROM 202_clicks_visitor WHERE click_id = {$off['id']}"));
        self::assertSame('1', self::one("SELECT 1 FROM 202_clicks_visitor WHERE click_id = {$on['id']}"));
    }

    /** A click stored and not finished is finished when its link was removed in between. */
    public function testAnUnfinishedClickWhoseLinkWasRemovedIsFinished(): void
    {
        self::row('202_trackers', [
            'tracker_id' => 5364, 'user_id' => self::OWNER, 'tracker_id_public' => 105364, 'aff_campaign_id' => 5321,
            'text_ad_id' => 0, 'ppc_account_id' => 0, 'landing_page_id' => 0, 'rotator_id' => 0, 'click_cpc' => 0.1,
            'click_cloaking' => 0, 'tracker_time' => 1,
        ]);
        $click = self::click(['tracker' => 105364, 'url' => 'https://edge.example/tracking202/redirect/dl.php?t202id=105364']);
        $other = self::click();
        self::assertSame(['stored', 'stored'], self::statuses([$click, $other]));
        $ids = "({$click['id']}, {$other['id']})";
        self::q("DELETE FROM 202_dataengine WHERE click_id IN $ids");
        self::q("UPDATE 202_edge_clicks SET finished = 0 WHERE click_id IN $ids");
        self::q('DELETE FROM 202_trackers WHERE tracker_id = 5364');
        self::assertSame(['already_stored', 'already_stored'], self::statuses([$click, $other]), self::serverLog());
        self::assertSame('2', self::one("SELECT COUNT(*) FROM 202_dataengine WHERE click_id IN $ids"));
        self::assertSame('2', self::one("SELECT SUM(finished) FROM 202_edge_clicks WHERE click_id IN $ids"));
    }

    /** @return iterable<string, array{string, list<string>, int, string}> */
    public static function badBodies(): iterable
    {
        $gzip = ['Content-Encoding: gzip'];
        $packed = (string) gzencode('{"clicks":[]}');
        yield 'not gzip' => ['{"clicks":[]}', $gzip, 400, 'not gzip'];
        yield 'gzip cut short' => [substr($packed, 0, -9), $gzip, 400, 'ends early'];
        yield 'gzip that unpacks to too much' => [(string) gzencode(str_repeat(' ', 13_000_000)), $gzip, 413, 'once unpacked'];
        yield 'another encoding' => ['x', ['Content-Encoding: br'], 415, 'gzip'];
        yield 'not JSON' => ['clicks', [], 400, 'Invalid JSON'];
        yield 'no clicks' => [$packed, $gzip, 422, '1 to 2000'];
        yield 'too many clicks' => ['{"clicks":[' . rtrim(str_repeat('1,', 2001), ',') . ']}', [], 422, '1 to 2000'];
        yield 'an object of clicks' => ['{"clicks":{"a":{}}}', [], 422, '1 to 2000'];
        yield 'a field it does not read' => ['{"clicks":[1],"dry_run":true}', [], 422, 'dry_run'];
    }

    /**
     * @dataProvider badBodies
     * @param list<string> $headers
     */
    public function testABodyThatIsNotABatchIsRefusedWhole(string $body, array $headers, int $status, string $says): void
    {
        [$answered, , $answer] = self::request(
            'POST',
            '/api/v3/edge/clicks',
            ['Authorization: Bearer ' . self::$key, ...$headers],
            $body
        );
        self::assertSame($status, $answered, $answer);
        self::assertStringContainsString($says, $answer);
    }

    public function testAFailedCallIsLoggedUnderTheIdItWasSent(): void
    {
        self::q('RENAME TABLE 202_edge_keys TO edge_keys_away');
        try {
            [$status] = self::request('POST', '/api/v3/edge/clicks', ['Authorization: Bearer ' . self::$key, 'X-P202-Request-Id: edge-7f3a'], '{}');
        } finally {
            self::q('RENAME TABLE edge_keys_away TO 202_edge_keys');
        }
        self::assertGreaterThanOrEqual(500, $status);
        $log = (string) file_get_contents(self::$log);
        self::assertStringContainsString('API v3 POST /edge/clicks (request edge-7f3a): ', $log);
        self::assertStringContainsString("id=edge-7f3a method=POST route=/edge/... status=$status ", $log);
    }

    /** @return array<string, mixed> */
    private static function handshake(): array
    {
        [$status, , $body] = self::request('GET', '/api/v3/edge/handshake', ['Authorization: Bearer ' . self::$key]);
        self::assertSame(200, $status, $body . self::serverLog());

        return json_decode($body, true, 8, JSON_THROW_ON_ERROR)['data'];
    }

    /**
     * An install put back to an earlier backup, whose edge has sent new
     * clicks since: last_stored_at is after the gap by then, and the counts
     * by hour are what finds it.
     */
    public function testAfterARestoreTheCountsLeadToTheMissingClicksAndNoOthers(): void
    {
        // An hour the other tests store no click in.
        $hour = intdiv(time(), 3600) * 3600 - 400 * 3600;
        $redirector = [
            'entry' => 'redirector', 'tracker' => self::REDIRECTOR, 'campaign_id' => 0,
            'url' => 'https://edge.example/tracking202/redirect/rtr.php?t202id=' . self::REDIRECTOR,
        ];
        $click = static fn (int $n, int $at, array $more = []): array => self::click(['id' => self::FIRST + 50000 + $n, 'at' => $at] + $more);
        /** @var array<int, array{0: array<string, mixed>, 1: bool}> $archive what the edge keeps: a visit, and whether it was answered stored or already_stored */
        $archive = [];
        $send = static function (array $batch) use (&$archive): array {
            $statuses = self::statuses($batch);
            foreach ($batch as $n => $visit) {
                $archive[json_encode($visit)] = [$visit, in_array($statuses[$n], ['stored', 'already_stored'], true)];
            }

            return $statuses;
        };
        $shared = $click(1, $hour - 30 * 3600);
        $send([$shared, $click(2, $hour - 50 * 3600), $click(3, $hour - 30 * 3600 + 60, $redirector)]);
        $tables = [...ClickRetention::TABLES, '202_edge_state', '202_last_ips'];
        $held = static fn (): array => array_map(static fn (string $table): int => (int) self::one("SELECT COUNT(*) FROM $table"), array_combine($tables, $tables));
        foreach ($tables as $table) {
            self::q("DROP TABLE IF EXISTS backup_$table");
            self::q("CREATE TABLE backup_$table AS SELECT * FROM $table");
        }
        $backup = self::handshake();
        // Lost with the restore: a click in an hour the backup holds others of, an hour of its own, and
        // re-clicks more than a day old, one of a click that is lost too.
        $lost = $click(5, $hour - 28 * 3600, $redirector);
        self::assertSame(array_fill(0, 5, 'stored'), $send([
            $click(4, $hour - 30 * 3600 + 5), $lost, $click(6, $hour - 5 * 3600),
            ['reclick' => true, 'at' => $hour - 27 * 3600] + $lost,
            ['reclick' => true, 'at' => $hour - 26 * 3600] + $click(3, $hour - 30 * 3600 + 60, $redirector),
        ]), self::serverLog());
        $whole = $held();
        $before = self::handshake();
        try {
            foreach ($tables as $table) {
                self::q("DELETE FROM $table");
                self::q("INSERT INTO $table SELECT * FROM backup_$table");
            }
        } finally {
            foreach ($tables as $table) {
                self::q("DROP TABLE backup_$table");
            }
        }
        self::assertSame(array_diff_key($backup, ['time' => 0]), array_diff_key(self::handshake(), ['time' => 0]), 'it answers what the backup held');

        // The edge goes on as before, and looks at the install only then.
        self::assertSame(['stored', 'stored'], $send([$click(7, $hour), $click(8, $hour - 30 * 3600 + 7)]));
        self::assertLessThan($before['clicks_stored'], self::handshake()['clicks_stored']);
        self::assertGreaterThanOrEqual($before['last_stored_at'], self::handshake()['last_stored_at'], 'it is after the gap');

        // Its rule (documentation/api/34-edge.md): the hours that hold fewer are sent again, clicks before re-clicks.
        $hourOf = static fn (array $visit): int => intdiv($visit['at'], 3600) * 3600;
        $installs = self::heldHours($hour - 60 * 3600, $hour + 3600);
        $edges = [];
        foreach ($archive as [$visit, $answered]) {
            $edges[$hourOf($visit)] ??= ['clicks' => 0, 'reclicks' => 0];
            $edges[$hourOf($visit)][isset($visit['reclick']) ? 'reclicks' : 'clicks'] += (int) $answered;
        }
        $short = array_keys(array_filter($edges, static fn (array $n, int $at): bool => $n !== ($installs[$at] ?? null), ARRAY_FILTER_USE_BOTH));
        sort($short);
        self::assertSame([$hour - 30 * 3600, $hour - 28 * 3600, $hour - 27 * 3600, $hour - 26 * 3600, $hour - 5 * 3600], $short);
        $again = array_filter(array_column($archive, 0), static fn (array $visit): bool => in_array($hourOf($visit), $short, true));
        $first = array_values(array_filter($again, static fn (array $visit): bool => !isset($visit['reclick'])));
        self::assertSame(
            ['already_stored', 'already_stored', 'stored', 'stored', 'stored', 'already_stored'],
            self::statuses($first)
        );
        self::assertSame(['stored', 'stored'], self::statuses(array_values(array_filter($again, static fn (array $visit): bool => isset($visit['reclick'])))));

        ksort($edges);
        self::assertSame($edges, self::heldHours($hour - 60 * 3600, $hour + 3600), 'every hour is whole');
        $now = $held();
        self::assertSame($whole['202_edge_clicks'] + 2, $now['202_edge_clicks']);
        self::assertSame($whole['202_clicks'] + 2, $now['202_clicks'], 'no click twice');
        self::assertSame($before['clicks_stored'] + 2, self::handshake()['clicks_stored']);
    }

    /** @return array<int, array{clicks: int, reclicks: int}> by the hour's start */
    private static function heldHours(int $from, int $to): array
    {
        [$status, , $body] = self::request('GET', "/api/v3/edge/held?from=$from&to=$to", ['Authorization: Bearer ' . self::$key]);
        self::assertSame(200, $status, $body . self::serverLog());
        $data = json_decode($body, true, 8, JSON_THROW_ON_ERROR)['data'];
        self::assertSame([$from, $to], [$data['from'], $data['to']]);
        $hours = [];
        foreach ($data['hours'] as ['hour' => $hour, 'clicks' => $clicks, 'reclicks' => $reclicks]) {
            $hours[$hour] = ['clicks' => $clicks, 'reclicks' => $reclicks];
        }

        return $hours;
    }

    public function testTheCountsAreByTheClicksOwnHourAndLeaveEmptyHoursOut(): void
    {
        $hour = intdiv(time(), 3600) * 3600 - 200 * 3600;
        $click = self::click([
            'entry' => 'redirector', 'tracker' => self::REDIRECTOR, 'campaign_id' => 0, 'at' => $hour + 3599,
            'url' => 'https://edge.example/tracking202/redirect/rtr.php?t202id=' . self::REDIRECTOR,
        ]);
        self::assertSame(array_fill(0, 5, 'stored'), self::statuses([
            self::click(['at' => $hour]), $click, self::click(['at' => $hour + 3 * 3600]),
            ['reclick' => true, 'at' => $hour + 3600] + $click, ['reclick' => true, 'at' => $hour + 3601] + $click,
        ]), self::serverLog());
        $held = [
            $hour => ['clicks' => 2, 'reclicks' => 0], $hour + 3600 => ['clicks' => 0, 'reclicks' => 2],
            $hour + 3 * 3600 => ['clicks' => 1, 'reclicks' => 0],
        ];
        self::assertSame($held, self::heldHours($hour, $hour + 4 * 3600));
        $twice = ['reclick' => true, 'at' => $hour + 3601] + $click;
        self::assertSame(['already_stored', 'already_stored'], self::statuses([$twice, $twice]));
        self::assertSame($held, self::heldHours($hour, $hour + 4 * 3600), 'the same re-click is held once');
        self::assertSame(array_slice($held, 0, 2, true), self::heldHours($hour, $hour + 3 * 3600), 'to is not in it');
        self::assertSame([], self::heldHours($hour + 5 * 3600, $hour + 6 * 3600));
        self::assertArrayNotHasKey($hour, self::heldHours($hour - 31 * 86400, $hour), 'the longest span');
    }

    /** @return iterable<string, array{string, string}> */
    public static function badSpans(): iterable
    {
        yield 'no from' => ['to=3600', 'from'];
        yield 'no to' => ['from=3600', 'to'];
        yield 'an empty to' => ['from=3600&to=', 'to'];
        yield 'not a number' => ['from=3600x&to=7200', 'from'];
        yield 'below 0' => ['from=-3600&to=7200', 'from'];
        yield 'a list' => ['from[]=3600&to=7200', 'from'];
        yield 'not the start of an hour' => ['from=3600&to=7201', 'to'];
        yield 'an empty span' => ['from=7200&to=7200', 'to'];
        yield 'the wrong way round' => ['from=7200&to=3600', 'to'];
        yield 'more than 31 days' => ['from=0&to=' . (31 * 86400 + 3600), 'to'];
        yield 'a parameter it does not read' => ['from=3600&to=7200&tz=UTC', 'tz'];
    }

    /** @dataProvider badSpans */
    public function testASpanThatIsNotOneIsRefusedNamingWhatIsWrong(string $query, string $field): void
    {
        [$status, , $body] = self::request('GET', '/api/v3/edge/held?' . $query, ['Authorization: Bearer ' . self::$key]);
        self::assertSame(422, $status, $body);
        self::assertSame([$field], array_keys(json_decode($body, true)['field_errors']));
    }

    public function testTheHandshakeNamesTheInstallAndTheKeyAndNoSecret(): void
    {
        $answer = self::handshake();
        self::assertSame('active', $answer['key']['status']);
        self::assertSame($answer['install_id'], self::handshake()['install_id']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $answer['install_id']);
        $secrets = array_column(self::requireScratch()->query(
            'SELECT secret_value FROM 202_deployment_secrets WHERE CHAR_LENGTH(secret_value) >= 32'
        )->fetch_all(), 0);
        self::assertNotSame([], $secrets);
        self::assertSame(str_replace($secrets, '', json_encode($answer)), json_encode($answer), 'no value of 202_deployment_secrets');
        self::statuses([self::click(['id' => ClickId::EDGE_FALLBACK_FIRST + 5])]);
        self::assertSame(ClickId::EDGE_FALLBACK_FIRST + 5, self::handshake()['highest_fallback_click_id']);
        foreach (ClickRetention::TABLES as $table) {
            self::q("DELETE FROM $table WHERE click_id = " . (ClickId::EDGE_FALLBACK_FIRST + 5));
        }
        self::assertSame(401, self::request('GET', '/api/v3/edge/handshake', ['Authorization: Bearer ' . EdgeKeys::PREFIX . str_repeat('0', 64)])[0]);
    }

    /** Clicks the install deleted on purpose do not come back with a replay. */
    public function testAClickFromBeforeADeletionIsNotStoredASecondTime(): void
    {
        $old = self::click(['at' => time() - 40 * 86400]);
        $new = self::click();
        self::assertSame(['stored', 'stored'], self::statuses([$old, $new]), self::serverLog());
        $total = self::handshake()['clicks_stored'];
        $cutoff = time() - 30 * 86400;
        (new ClickRetention(new Connection(self::requireScratch())))->deleteOlderThan($cutoff, time() + 60);
        self::assertSame(0, self::tablesHolding($old['id']));
        self::assertSame($cutoff, self::handshake()['clicks_deleted_before']);
        $reclick = ['entry' => 'redirector', 'tracker' => self::REDIRECTOR, 'campaign_id' => 0, 'reclick' => true] + $old;
        [$status, $body] = self::send([$old, $new, ['at' => time() - 10] + $reclick, ['at' => time() - 90000] + $reclick, $reclick]);
        self::assertSame(
            ['deleted', null, 'click_unknown', 'click_unknown', 'deleted'],
            array_map(static fn (array $c): ?string => $c['reason'] ?? null, $body['data']['clicks'])
        );
        self::assertSame([200, 'already_stored'], [$status, $body['data']['clicks'][1]['status']]);
        self::assertSame(['retry'], self::statuses([['at' => time() - 10] + $reclick]), 'without its click it is waited for');
        self::assertSame(0, self::tablesHolding($old['id']));
        self::assertSame($total, self::handshake()['clicks_stored']);
        self::q('UPDATE 202_edge_state SET clicks_deleted_before = 0');
    }

    /** A click deleted by name is still counted as held, so a replay has no reason to send it, and does not bring it back. */
    public function testAClickDeletedByNameDoesNotComeBack(): void
    {
        $day = intdiv(time(), 86400) * 86400 - 40 * 86400;
        $click = self::click([
            'entry' => 'redirector', 'tracker' => self::REDIRECTOR, 'campaign_id' => 0, 'at' => $day + 60,
            'url' => 'https://edge.example/tracking202/redirect/rtr.php?t202id=' . self::REDIRECTOR,
        ]);
        $again = ['reclick' => true, 'at' => $day + 120] + $click;
        self::assertSame(['stored', 'stored'], self::statuses([$click, $again]), self::serverLog());
        $held = self::heldHours($day, $day + 3600);
        // Its first batch died before it was finished.
        self::q("UPDATE 202_edge_clicks SET finished = 0 WHERE click_id = {$click['id']}");
        $conn = new Connection(self::requireScratch());
        $deletion = new ClickDeletion($conn, new MysqlConversionRepository($conn), new ClickRetention($conn));
        self::assertSame(0, $deletion->preview(self::OWNER, [$click['id']])['rows']['202_edge_clicks']);
        $done = $deletion->delete(self::OWNER, [$click['id']]);
        self::assertSame([1, 2, 0], [$done['clicks_deleted'], $done['rows']['202_clicks'], $done['rows']['202_edge_clicks']]);

        self::assertSame($held, self::heldHours($day, $day + 3600));
        self::assertSame(['already_stored', 'already_stored'], self::statuses([$click, $again]));
        [, $body] = self::send([['at' => $day + 180] + $again]);
        self::assertSame('not_the_accounts', $body['data']['clicks'][0]['reason'] ?? null);
        self::assertStringContainsString('deleted', $body['data']['clicks'][0]['message']);
        self::assertSame(0, self::tablesHolding($click['id']));

        // The automatic deletion ends the receipts, and its cutoff keeps the click out from then on.
        $receipts = "SELECT COUNT(*) FROM 202_edge_clicks WHERE click_id = {$click['id']}";
        $ledger = new EdgeLedger($conn);
        try {
            self::assertSame(1, $ledger->dropReceipts($day + 100, 50));
            self::assertSame('1', self::one($receipts), 'the re-click was made after it');
            self::assertSame($day + 100, self::handshake()['clicks_deleted_before']);
            self::assertSame([1, 0], [$ledger->dropReceipts($day + 3600, 50), $ledger->dropReceipts($day + 3600, 50)]);
            self::assertSame('0', self::one($receipts));
            [, $body] = self::send([$click, $again]);
            self::assertSame(['deleted', 'deleted'], array_column($body['data']['clicks'], 'reason'));
            self::assertSame(0, self::tablesHolding($click['id']));
        } finally {
            self::q('UPDATE 202_edge_state SET clicks_deleted_before = 0');
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function visitsDeletedInBetween(): iterable
    {
        yield 'a click' => [[]];
        yield 'a re-click' => [['reclick' => true]];
    }

    /**
     * A retention run that starts while a batch is stored, and deletes
     * between the batch's start and the moment its click is looked for.
     *
     * @dataProvider visitsDeletedInBetween
     * @param array<string, mixed> $as
     */
    public function testAClickDeletedWhileItsBatchIsStoredIsNotStoredASecondTime(array $as): void
    {
        $old = self::click([
            'entry' => 'redirector', 'tracker' => self::REDIRECTOR, 'campaign_id' => 0, 'at' => time() - 40 * 86400,
            'url' => 'https://edge.example/tracking202/redirect/rtr.php?t202id=' . self::REDIRECTOR,
        ]);
        self::assertSame(['stored'], self::statuses([$old]), self::serverLog());
        $db = self::hooked('HEX(fingerprint)');
        $deleted = 0;
        $db->before = static function () use (&$deleted): void {
            $deleted = (new ClickRetention(new Connection(self::requireScratch())))
                ->deleteOlderThan(time() - 30 * 86400, time() + 60)['clicks'];
        };
        try {
            $answers = (new EdgeIngest($db, new Connection($db)))->store([$as + $old], time());
            self::assertGreaterThan(0, $deleted);
            self::assertSame(['refused', 'deleted'], [$answers[0]['status'], $answers[0]['reason'] ?? null]);
            self::assertSame(0, self::tablesHolding($old['id']));
        } finally {
            $db->close();
            self::q('UPDATE 202_edge_state SET clicks_deleted_before = 0');
        }
    }

    /** A deletion before the first edge click is stored is noted too: an older click may still come. */
    public function testADeletionBeforeTheFirstEdgeClickIsNoted(): void
    {
        $db = self::requireScratch();
        $conn = new Connection($db);
        $state = $db->query('SELECT * FROM 202_edge_state WHERE state_id = 1')->fetch_assoc();
        $cutoff = time() - 30 * 86400;
        // Any click old enough to delete; the totals' row is then as on an install no edge has sent one.
        $own = self::click(['at' => $cutoff - 86400]);
        self::assertSame(['stored'], self::statuses([$own]), self::serverLog());
        self::q('DELETE FROM 202_edge_state');
        try {
            (new ClickRetention($conn))->deleteOlderThan($cutoff, time() + 60);
            self::assertSame(0, self::tablesHolding($own['id']));
            $answer = self::handshake();
            self::assertSame(
                [0, null, null, $cutoff],
                [
                    $answer['clicks_stored'], $answer['highest_click_id'],
                    $answer['last_stored_at'], $answer['clicks_deleted_before'],
                ]
            );
            (new EdgeLedger($conn))->clicksDeleted($cutoff - 86400);
            self::assertSame($cutoff, self::handshake()['clicks_deleted_before'], 'an earlier one does not lower it');
            $late = self::click(['at' => $cutoff - 3600]);
            $kept = self::click(['at' => $cutoff + 3600]);
            self::assertSame(['refused', 'stored'], self::statuses([$late, $kept]), self::serverLog());
            self::assertSame(0, self::tablesHolding($late['id']));
            $answer = self::handshake();
            self::assertSame(1, $answer['clicks_stored']);
            self::assertSame($cutoff, $answer['clicks_deleted_before'], 'the first click keeps it');
        } finally {
            self::q('DELETE FROM 202_edge_state');
            if ($state !== null) {
                self::row('202_edge_state', $state);
            }
        }
    }

    public function testAnotherMethodOrPathIsNotFound(): void
    {
        foreach ([['GET', '/api/v3/edge/clicks'], ['POST', '/api/v3/edge/keys']] as [$method, $path]) {
            self::assertSame(404, self::request($method, $path, ['Authorization: Bearer ' . self::$key])[0]);
        }
    }

    /** The key opens the edge's endpoints and nothing else, and an API key does not open them. */
    public function testTheKeyIsScopedToTheEdgesEndpoints(): void
    {
        foreach (['/api/v3/campaigns', '/api/v3/system/edge', '/api/v3/me'] as $path) {
            self::assertSame(401, self::request('GET', $path, ['Authorization: Bearer ' . self::$key])[0], $path);
        }
        foreach (['/api/v2/?apikey=', '/api/v1/?apikey='] as $path) {
            [, , $body] = self::request('GET', $path . self::$key);
            self::assertDoesNotMatchRegularExpression('/"(data|campaigns|report)"/', $body, $path);
        }
        self::assertStringNotContainsString(self::$key, (string) self::one('SELECT key_hash FROM 202_edge_keys LIMIT 1'));
        self::assertSame(401, self::send([self::click()], true, EdgeKeys::PREFIX . str_repeat('0', 64))[0]);
        self::assertSame('0', self::one("SELECT COUNT(*) FROM 202_api_keys WHERE api_key LIKE 'p202edge%'"));
        // Without an edge key the paths are any unknown path's.
        foreach ([[], ['Authorization: Bearer ' . str_repeat('a', 32)]] as $headers) {
            [$status, , $edge] = self::request('POST', '/api/v3/edge/clicks', $headers, '{}');
            [$other, , $unknown] = self::request('POST', '/api/v3/nothing/here', $headers, '{}');
            self::assertSame([$other, $unknown], [$status, $edge]);
        }
    }

    /** A landing page's link to the store names the edge's click by the proof cookie the edge set. */
    public function testALandingPagesStoreLinkIsSignedForAVisitorWithTheEdgesProof(): void
    {
        $conn = new Connection(self::requireScratch());
        self::row('202_aff_campaigns', [
            'aff_campaign_id' => 5380, 'aff_campaign_id_public' => 5380, 'user_id' => self::OWNER, 'aff_network_id' => 0,
            'aff_campaign_name' => 'app', 'aff_campaign_url' => 'https://play.example/?referrer=p202%3D[[p202_install_token]]',
            'aff_campaign_payout' => 1, 'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => 1,
        ]);
        self::q('DELETE FROM 202_landing_pages WHERE landing_page_id = 5381');
        self::row('202_landing_pages', [
            'landing_page_id' => 5381, 'user_id' => self::OWNER, 'landing_page_id_public' => 105381, 'aff_campaign_id' => 5380,
            'landing_page_nickname' => 'page', 'landing_page_url' => 'https://shop.example/', 'landing_page_type' => 0,
            'landing_page_time' => 1,
        ]);
        $click = self::click(['campaign_id' => 5380]);
        self::assertSame(['stored'], self::statuses([$click]));
        $store = static function (string $proof) use ($click): string {
            [, $headers] = self::request('GET', '/tracking202/redirect/lp.php?lpip=105381', [
                'User-Agent: Mozilla/5.0 (Linux; Android 13) Chrome/120.0', 'Sec-Fetch-Dest: document',
                "Cookie: tracking202subid_a_5380={$click['id']}; tracking202itok_a_5380=$proof",
            ]);

            return preg_match('/^location:\s*(\S+)/mi', $headers, $m) === 1 ? $m[1] : "none:\n$headers";
        };
        InstallTokenKey::ensure(self::requireScratch());
        $edge = InstallTokenKey::ensureEdge($conn);
        $signed = InstallToken::forClick($click['id'], (string) InstallTokenKey::load(self::requireScratch()));
        try {
            self::assertSame(
                'https://play.example/?referrer=p202%3D' . $signed,
                $store(InstallToken::forClick($click['id'], $edge)),
                self::serverLog()
            );
            InstallTokenKey::deleteEdge($conn);
            self::assertSame('https://play.example/?referrer=p202%3D', $store(InstallToken::forClick($click['id'], $edge)));
            self::assertSame('https://play.example/?referrer=p202%3D' . $signed, $store($signed));
        } finally {
            InstallTokenKey::ensureEdge($conn);
            self::q('DELETE FROM 202_landing_pages WHERE landing_page_id = 5381');
        }
    }

    public function testAKeyIsReplacedWithoutAGapAndRevokedAtOnce(): void
    {
        $db = self::requireScratch();
        $keys = new EdgeKeys(new Connection($db));
        $first = self::$key;
        $second = $keys->issue(1, time())['key'];
        self::assertSame(['active', 'replaced'], array_column($keys->working(time()), 'status'));
        foreach ([$first, $second] as $key) {
            self::assertSame(200, self::send([self::click()], true, $key)[0]);
        }
        self::assertNull($keys->authenticate($first, time() + EdgeKeys::REPLACED_KEY_GRACE), 'its day is over');
        self::assertNotNull($keys->authenticate($second, time() + EdgeKeys::REPLACED_KEY_GRACE));
        $third = $keys->issue(1, time())['key'];
        self::assertSame([401, 200, 200], array_map(
            static fn (string $key): int => self::send([self::click()], true, $key)[0],
            [$first, $second, $third]
        ));
        self::assertSame(2, $keys->revokeAll(time()));
        self::assertFalse($keys->anyWorking(time()));
        self::assertSame([401, 401], array_map(static fn (string $key): int => self::send([self::click()], true, $key)[0], [$second, $third]));
        self::$key = $keys->issue(1, time())['key'];
        self::assertSame(200, self::send([self::click()])[0]);
    }
}
