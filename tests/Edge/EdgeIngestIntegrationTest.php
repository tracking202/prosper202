<?php

declare(strict_types=1);

namespace Tests\Edge;

use Api\V3\Apps\Android\InstallToken;
use Api\V3\Apps\Android\InstallTokenKey;
use Api\V3\Controllers\AdministrationController;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickId;
use Prosper202\Click\ClickRetention;
use Prosper202\Database\Connection;
use Prosper202\Edge\EdgeIngest;
use Prosper202\Edge\EdgeKeys;
use Prosper202\Edge\EdgeLedger;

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
            '202_conversion_logs' => 'user_id', '202_users' => 'user_id',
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
        yield 'an amount as a number' => [['cpc' => 0.1], 'invalid', 'cpc'];
        yield 'an amount below 0' => [['cpc' => '-0.1'], 'invalid', 'cpc'];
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
            self::assertSame($reason, self::one("SELECT reason FROM 202_edge_refusals WHERE click_id = {$bad['id']}"));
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

        self::statuses([self::click(['at' => $at + 400, 'visitor_id' => $visitor])]);
        self::assertNull(self::one('SELECT 1 FROM 202_attribution_pending WHERE conv_id = 5390'), 'a click after the conversion');
        self::statuses([self::click(['at' => $at, 'visitor_id' => $visitor])]);
        $hour = intdiv($at, 3600);
        self::assertSame('1', self::one('SELECT 1 FROM 202_attribution_rollup_dirty WHERE user_id = ' . self::OWNER
            . " AND hour_from <= $hour AND hour_to >= $hour"));
        self::assertSame((string) $at, self::one('SELECT cursor_time FROM 202_ipqs_progress WHERE user_id = ' . self::OWNER));
        self::assertSame('late_click', self::one('SELECT reason FROM 202_attribution_pending WHERE conv_id = 5390'));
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

    /** @return array<string, mixed> */
    private static function handshake(): array
    {
        [$status, , $body] = self::request('GET', '/api/v3/edge/handshake', ['Authorization: Bearer ' . self::$key]);
        self::assertSame(200, $status, $body . self::serverLog());

        return json_decode($body, true, 8, JSON_THROW_ON_ERROR)['data'];
    }

    /**
     * An install put back to an earlier backup: the handshake says when it
     * last stored a click, and what the edge sent from then on, sent again,
     * leaves every click once.
     */
    public function testAfterARestoreTheHandshakeLeadsToTheMissingClicksAndNoOthers(): void
    {
        $batches = [];
        $send = static function (int ...$offsets) use (&$batches): void {
            $batch = array_map(static fn (int $n): array => self::click(['id' => self::FIRST + 50000 + $n]), $offsets);
            self::assertSame(array_fill(0, count($batch), 'stored'), self::statuses($batch), self::serverLog());
            $batches[] = [time(), $batch];
        };
        $send(3, 1);
        $tables = [...ClickRetention::TABLES, '202_edge_state', '202_last_ips'];
        $held = static fn (): array => array_map(static fn (string $table): int => (int) self::one("SELECT COUNT(*) FROM $table"), array_combine($tables, $tables));
        $backup = self::handshake();
        foreach ($tables as $table) {
            self::q("DROP TABLE IF EXISTS backup_$table");
            self::q("CREATE TABLE backup_$table AS SELECT * FROM $table");
        }
        sleep(1);
        $send(5, 2);
        $send(9);
        $whole = $held();
        $before = self::handshake();
        self::assertSame(self::FIRST + 50009, $before['highest_click_id']);
        self::assertSame($backup['clicks_stored'] + 3, $before['clicks_stored']);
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

        $restored = self::handshake();
        self::assertSame(array_diff_key($backup, ['time' => 0]), array_diff_key($restored, ['time' => 0]), 'it answers what the backup held');
        self::assertNotSame($whole, $held());
        // The edge's rule (documentation/api/34-edge.md): every batch sent from then on, and one that overlaps.
        self::assertLessThan($before['clicks_stored'], $restored['clicks_stored'], 'the gap the edge sees');
        $again = [];
        foreach ($batches as [$sentAt, $batch]) {
            if ($sentAt >= $restored['last_stored_at'] - 3600) {
                $again = [...$again, ...self::statuses($batch)];
            }
        }
        self::assertSame(['already_stored', 'already_stored', 'stored', 'stored', 'stored'], $again);
        self::assertSame($whole, $held(), 'every table as before the restore, no click twice');
        $after = self::handshake();
        foreach (['install_id', 'clicks_stored', 'highest_click_id', 'clicks_deleted_before'] as $field) {
            self::assertSame($before[$field], $after[$field], $field);
        }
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
            ['deleted', null, null, 'click_unknown', 'deleted'],
            array_map(static fn (array $c): ?string => $c['reason'] ?? null, $body['data']['clicks'])
        );
        self::assertSame([503, 'already_stored', 'retry'], [$status, $body['data']['clicks'][1]['status'], $body['data']['clicks'][2]['status']]);
        self::assertSame(0, self::tablesHolding($old['id']));
        self::assertSame($total, self::handshake()['clicks_stored']);
        self::q('UPDATE 202_edge_state SET clicks_deleted_before = 0');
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
