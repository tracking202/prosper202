<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Delivery\Outbox;
use Prosper202\Delivery\RetryPolicy;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Ltv\WebhookDispatcher;
use Tests\Support\FreedLock;

/**
 * The LTV webhook dispatcher on a real server, with a receiver on loopback
 * (LocalWebhookReceiver): a queued event delivered once, signed; a
 * receiver's failure recorded on its row with its retry, and retried; the
 * run's deadline; a slow receiver held to one try per run; a refusal or a
 * failed lookup failing its own delivery only; the lock, and the claim
 * under runs the lock does not see; and the expiry of deliveries nothing
 * sent for a week.
 *
 * The dispatcher reads every account's deliveries, so the two tables are
 * emptied for each test.
 *
 * @group integration
 */
final class WebhookDispatchIntegrationTest extends TestCase
{
    private const USER = 990801;
    private const OTHER = 990802;

    private static ?\mysqli $db = null;
    private static ?LocalWebhookReceiver $receiver = null;

    /** What the dispatcher logged in this test. */
    private string $log = '';
    private string $errorLogBefore = '';

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) {'
                . ' return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        try {
            $db = @mysqli_connect(
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        } catch (\Throwable) {
            return;
        }
        if (!$db) {
            return;
        }
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        $db->query("SET SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,"
            . "NO_ENGINE_SUBSTITUTION'");
        self::$db = $db;
        self::$receiver = LocalWebhookReceiver::start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$receiver?->stop();
        self::$receiver = null;
        if (self::$db !== null) {
            self::$db->query('TRUNCATE TABLE 202_ltv_webhooks');
            self::$db->query('TRUNCATE TABLE 202_outbox');
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::$db->query('TRUNCATE TABLE 202_ltv_webhooks');
        self::$db->query('TRUNCATE TABLE 202_outbox');
        self::$db->query('TRUNCATE TABLE 202_delivery_receivers');
        self::receiver()->forget();
        $log = tempnam(sys_get_temp_dir(), 'p202-ltv-dispatch-log');
        self::assertIsString($log);
        $this->log = $log;
        $this->errorLogBefore = (string) ini_get('error_log');
        ini_set('error_log', $log);
    }

    protected function tearDown(): void
    {
        if ($this->log !== '') {
            ini_set('error_log', $this->errorLogBefore);
            if (is_file($this->log)) {
                unlink($this->log);
            }
        }
    }

    private static function receiver(): LocalWebhookReceiver
    {
        self::assertNotNull(self::$receiver);

        return self::$receiver;
    }

    private static function conn(): Connection
    {
        self::assertNotNull(self::$db);

        return new Connection(self::$db);
    }

    private static function repo(): MysqlWebhookRepository
    {
        return new MysqlWebhookRepository(self::conn());
    }

    /** @return callable(array<string, mixed>): array{0: bool, 1: ?int, 2: string} */
    private static function toReceiver(): callable
    {
        $base = self::receiver()->base();

        return static fn (array $delivery): array => LocalWebhookReceiver::send($base, $delivery);
    }

    /** @return array{delivered: int, failed: int, held: int, expired: int, deferred: int, taken: int, more: bool} */
    private static function dispatch(?callable $send = null, int $seconds = 30, ?callable $clock = null): array
    {
        $report = WebhookDispatcher::runExclusive(self::conn(), time() + $seconds, $send ?? self::toReceiver(), $clock);
        self::assertNotNull($report, 'no other run holds the lock');

        return $report;
    }

    /** @return array{webhookId: int, secret: string} */
    private static function hook(string $url, int $user = self::USER): array
    {
        // A receiver URL resolves nowhere, so it is written as the API's
        // create() writes it, past the well-formedness check alone.
        return self::repo()->create($user, $url, ['revenue.recorded']);
    }

    private static function queue(int $count = 1, int $user = self::USER): void
    {
        for ($i = 0; $i < $count; $i++) {
            self::repo()->enqueue($user, 'revenue.recorded', ['revenue_event_id' => 1000 + $i, 'amount' => 49.0]);
        }
    }

    /** @return list<array<string, string|null>> */
    private static function deliveries(): array
    {
        $result = self::$db->query('SELECT *, endpoint_id AS webhook_id FROM 202_outbox ORDER BY delivery_id');
        self::assertInstanceOf(\mysqli_result::class, $result);

        return $result->fetch_all(MYSQLI_ASSOC);
    }

    private static function q(string $sql): void
    {
        self::assertTrue(self::$db->query($sql), self::$db->error . ' in ' . $sql);
    }

    /** InnoDB's deadlock count: MariaDB's Innodb_deadlocks, or MySQL's lock_deadlocks metric (on by default). */
    private static function deadlocks(): int
    {
        $status = self::$db->query("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'");
        self::assertInstanceOf(\mysqli_result::class, $status, self::$db->error);
        $row = $status->fetch_row();
        if (is_array($row)) {
            return (int) $row[1];
        }
        $metric = self::$db->query("SELECT `COUNT` FROM information_schema.INNODB_METRICS
            WHERE NAME = 'lock_deadlocks' AND STATUS = 'enabled'");
        self::assertInstanceOf(\mysqli_result::class, $metric, self::$db->error);
        $row = $metric->fetch_row();
        self::assertIsArray($row, 'the server counts no deadlocks (no Innodb_deadlocks, no enabled lock_deadlocks)');

        return (int) $row[0];
    }

    public function testAQueuedEventIsDeliveredOnceSignedAndRecorded(): void
    {
        $hook = self::hook(LocalWebhookReceiver::url(200));
        self::queue();
        [$queued] = self::deliveries();

        $report = self::dispatch();

        self::assertSame(1, $report['delivered'], WebhookDispatcher::summary($report));
        self::assertSame(0, $report['failed']);
        $requests = self::receiver()->requests();
        self::assertCount(1, $requests);
        self::assertSame($queued['delivery_id'], $requests[0]['delivery']);
        self::assertSame('revenue.recorded', $requests[0]['event']);
        self::assertSame($queued['payload'], $requests[0]['body']);
        $signature = 'sha256=' . hash_hmac('sha256', $requests[0]['body'], $hook['secret']);
        self::assertSame($signature, $requests[0]['signature']);
        $body = json_decode($requests[0]['body'], true, 8, JSON_THROW_ON_ERROR);
        self::assertSame(1000, $body['data']['revenue_event_id']);

        [$row] = self::deliveries();
        self::assertSame('delivered', $row['status']);
        self::assertSame('1', $row['attempts']);
        self::assertSame('200', $row['last_status_code']);
        self::assertSame('answered 200', $row['last_response_body']);

        $again = self::dispatch();
        self::assertFalse(WebhookDispatcher::didWork($again), WebhookDispatcher::summary($again));
        self::assertCount(1, self::receiver()->requests(), 'a delivered event is not sent again');
    }

    /** RF6P: the optimizer's webhook is not told what a visitor did on a click that refused. */
    public function testMaxxIsNotSentTheEngagementOfAClickThatRefused(): void
    {
        $maxx = self::repo()->create(self::USER, 'https://maxx.example/hook', ['engagement.recorded']);
        $own = self::repo()->create(self::USER, 'https://own.example/hook', ['engagement.recorded']);
        self::q("INSERT INTO 202_users_pref (user_id, lpo_bridge_config) VALUES (" . self::USER . ", '"
            . json_encode(['webhook_id' => $maxx['webhookId']]) . "') ON DUPLICATE KEY UPDATE lpo_bridge_config = VALUES(lpo_bridge_config)");
        self::q('REPLACE INTO 202_click_consent_refusals (click_id, refused_at) VALUES (8801, ' . time() . ')');
        try {
            foreach ([8801, 8802, null] as $click) {
                self::repo()->enqueue(self::USER, 'engagement.recorded', ['payload' => ['event_name' => 'demo', 'click_id' => $click]]);
            }
            $sent = [];
            self::dispatch(static function (array $d) use (&$sent): array {
                $body = json_decode((string) $d['payload'], true);
                $sent[] = [(int) $d['webhook_id'], $body['data']['payload']['click_id']];

                return [true, 200, 'ok'];
            });
        } finally {
            self::q('UPDATE 202_users_pref SET lpo_bridge_config = NULL WHERE user_id = ' . self::USER);
            self::q('DELETE FROM 202_click_consent_refusals WHERE click_id = 8801');
        }

        sort($sent);
        $expected = [
            [$maxx['webhookId'], null], [$maxx['webhookId'], 8802],
            [$own['webhookId'], null], [$own['webhookId'], 8801], [$own['webhookId'], 8802],
        ];
        sort($expected);
        self::assertSame($expected, $sent);
        $held = array_values(array_filter(self::deliveries(), static fn (array $d): bool => $d['status'] === 'failed'));
        self::assertCount(1, $held);
        self::assertSame('consent withheld: the Maxx engagement was not sent', $held[0]['last_response_body']);
    }

    public function testAReceiverFailureIsRecordedWithItsRetryAndRetried(): void
    {
        self::hook(LocalWebhookReceiver::url(200));
        self::queue();
        self::receiver()->down(true);

        $before = time();
        $report = self::dispatch();

        self::assertSame(1, $report['failed'], WebhookDispatcher::summary($report));
        [$row] = self::deliveries();
        self::assertSame('pending', $row['status']);
        self::assertSame('1', $row['attempts']);
        self::assertSame('503', $row['last_status_code']);
        self::assertSame('receiver down', $row['last_response_body']);
        $logged = (string) file_get_contents($this->log);
        self::assertStringContainsString(
            'ltv_webhooks: delivery ' . $row['delivery_id'] . ' to webhook ' . $row['webhook_id']
                . ' failed (status 503)',
            $logged
        );
        self::assertStringNotContainsString('revenue_event_id', $logged, 'ids and the status only, never the payload');
        $retryAt = (int) $row['next_attempt_at'];
        self::assertGreaterThanOrEqual($before + 48, $retryAt, 'the first retry is about a minute on');
        self::assertLessThanOrEqual(time() + 60, $retryAt);
        $api = self::repo()->deliveries(self::USER, (int) $row['webhook_id'], 25);
        self::assertSame('503', (string) $api[0]['last_status_code'], 'the log the API serves has it');
        self::assertSame((string) $retryAt, (string) $api[0]['next_attempt_at']);

        self::receiver()->down(false);
        $early = self::dispatch();
        self::assertFalse(WebhookDispatcher::didWork($early), 'not before its retry is due');
        self::assertCount(1, self::receiver()->requests());

        self::q('UPDATE 202_outbox SET next_attempt_at = ' . (time() - 1));
        $retry = self::dispatch();
        self::assertSame(1, $retry['delivered'], WebhookDispatcher::summary($retry));
        [$row] = self::deliveries();
        self::assertSame('delivered', $row['status']);
        self::assertSame('2', $row['attempts']);
        self::assertCount(2, self::receiver()->requests());
    }

    /**
     * A receiver's answer is any bytes; the log keeps the first 1,000 of it
     * as text under a strict sql_mode too, where a body that is not UTF-8 (or
     * is cut mid-character) was refused, the outcome went unrecorded and the
     * delivery would be sent again once its claim lapsed.
     */
    public function testAReceiversAnswerIsLoggedWhateverItsBytes(): void
    {
        self::hook(LocalWebhookReceiver::url(500) . '/bytes');
        self::queue();

        $report = self::dispatch();

        self::assertSame(1, $report['failed'], WebhookDispatcher::summary($report));
        [$row] = self::deliveries();
        self::assertSame('pending/1', $row['status'] . '/' . $row['attempts']);
        self::assertSame('??' . str_repeat('é', 499), $row['last_response_body']);
    }

    /**
     * A receiver that answers with what it was sent, or with its own sign-in
     * failing, has its answer logged without the webhook's signing secret
     * or a credential: the Log, the API and the CLI all show that column.
     */
    public function testAnAnswerIsLoggedWithoutTheSecretOrACredential(): void
    {
        $hook = self::hook(LocalWebhookReceiver::url(200));
        self::queue();
        $secret = $hook['secret'];

        $report = self::dispatch(static fn (array $delivery): array => [
            false,
            401,
            'bad signature, expected with ' . $secret . "\nAuthorization: Bearer receiver-token\n"
                . 'X-P202-Signature: ' . \Prosper202\Ltv\MysqlWebhookRepository::signature(
                    (string) $delivery['payload'],
                    $secret
                ),
        ]);

        self::assertSame(1, $report['failed'], WebhookDispatcher::summary($report));
        [$row] = self::deliveries();
        self::assertSame(
            "bad signature, expected with [removed]\nAuthorization: [removed]\nX-P202-Signature: [removed]",
            $row['last_response_body']
        );
        $api = self::repo()->deliveries(self::USER, (int) $row['webhook_id'], 25);
        self::assertSame($row['last_response_body'], $api[0]['last_response_body']);
    }

    public function testTheLastAttemptFailsTheDeliveryAndMarksTheWebhookDead(): void
    {
        $hook = self::hook(LocalWebhookReceiver::url(500));
        self::queue();
        self::q('UPDATE 202_outbox SET attempts = ' . (MysqlWebhookRepository::MAX_ATTEMPTS - 1));

        $report = self::dispatch();

        self::assertSame(1, $report['failed']);
        [$row] = self::deliveries();
        self::assertSame('failed', $row['status']);
        self::assertSame((string) MysqlWebhookRepository::MAX_ATTEMPTS, $row['attempts']);
        self::assertSame('500', $row['last_status_code']);
        self::assertSame('dead', self::repo()->get(self::USER, $hook['webhookId'])['status'] ?? null);
    }

    /**
     * The deadline is asked before each delivery: a receiver that takes a
     * second a request is sent to for about the run's budget, and the rest
     * wait, due and untried, for the next run.
     */
    public function testARunStopsAtItsDeadline(): void
    {
        self::hook(LocalWebhookReceiver::url(200, 1000));
        self::queue(6);

        $started = microtime(true);
        $report = self::dispatch(null, 2);
        $took = microtime(true) - $started;

        self::assertTrue($report['more'], WebhookDispatcher::summary($report));
        self::assertGreaterThanOrEqual(1, $report['delivered']);
        self::assertLessThanOrEqual(3, $report['delivered'], WebhookDispatcher::summary($report));
        self::assertLessThan(4.5, $took, 'the budget and the one delivery begun before its end');
        $rows = self::deliveries();
        $untried = array_filter(
            $rows,
            static fn (array $r): bool => $r['status'] === 'pending' && $r['attempts'] === '0'
        );
        self::assertCount(6 - $report['delivered'], $untried, 'the rest wait untried');
        foreach ($untried as $row) {
            self::assertLessThanOrEqual(time(), (int) $row['next_attempt_at'], 'and due');
        }

        $next = self::dispatch();
        self::assertSame(6 - $report['delivered'], $next['delivered'], WebhookDispatcher::summary($next));
    }

    /** At least one delivery a run, whatever its deadline; then none past it. */
    public function testARunPastItsDeadlineSendsOne(): void
    {
        self::hook(LocalWebhookReceiver::url(200));
        self::queue(3);
        $now = time();

        $clock = static fn (): int => $now;
        $report = WebhookDispatcher::runExclusive(self::conn(), $now - 10, self::toReceiver(), $clock);

        self::assertNotNull($report);
        self::assertSame(1, $report['delivered']);
        self::assertTrue($report['more']);
        self::assertCount(1, self::receiver()->requests());
    }

    /**
     * A receiver that is slow to fail is sent to once a run, and its other
     * deliveries wait, due and untried, for the next: the budget goes to
     * every other webhook. One that fails at once is tried for each delivery,
     * as before.
     */
    public function testASlowFailingWebhookIsSentToOncePerRun(): void
    {
        $slow = self::hook(LocalWebhookReceiver::url(500, 2100));
        $fast = self::hook(LocalWebhookReceiver::url(500), self::OTHER);
        $healthy = self::hook(LocalWebhookReceiver::url(200), self::OTHER);
        self::queue(3);
        self::repo()->enqueue(self::OTHER, 'revenue.recorded', ['revenue_event_id' => 1]);
        self::repo()->enqueue(self::OTHER, 'revenue.recorded', ['revenue_event_id' => 2]);

        $report = self::dispatch();

        self::assertSame(2, $report['deferred'], WebhookDispatcher::summary($report));
        self::assertSame(2, $report['delivered'], 'the healthy webhook was sent to');
        self::assertSame(3, $report['failed'], 'the slow one once, the fast one each time');
        $byHook = [];
        foreach (self::deliveries() as $row) {
            $byHook[(int) $row['webhook_id']][] = $row['status'] . '/' . $row['attempts'];
        }
        self::assertSame(['pending/1', 'pending/0', 'pending/0'], $byHook[$slow['webhookId']]);
        self::assertSame(['pending/1', 'pending/1'], $byHook[$fast['webhookId']]);
        self::assertSame(['delivered/1', 'delivered/1'], $byHook[$healthy['webhookId']]);
    }

    /**
     * More of a slow webhook's deliveries than one read holds: the run steps
     * past them to the deliveries after them, rather than reading the same
     * deferred rows again until its deadline.
     */
    public function testDeferredDeliveriesBeyondOneReadAreSteppedPast(): void
    {
        $slow = self::hook(LocalWebhookReceiver::url(500, 2100));
        $healthy = self::hook(LocalWebhookReceiver::url(200), self::OTHER);
        self::queue(150);
        self::repo()->enqueue(self::OTHER, 'revenue.recorded', ['revenue_event_id' => 1]);

        $started = microtime(true);
        $report = self::dispatch(null, 20);

        self::assertLessThan(8, microtime(true) - $started, WebhookDispatcher::summary($report));
        self::assertFalse($report['more']);
        self::assertSame(149, $report['deferred']);
        self::assertSame(1, $report['delivered']);
        $sent = array_count_values(array_column(self::receiver()->requests(), 'path'));
        self::assertSame(['/hook/500/2100' => 1, '/hook/200/0' => 1], $sent);
        $last = self::deliveries()[150];
        self::assertSame((string) $healthy['webhookId'], $last['webhook_id']);
        self::assertSame((string) $slow['webhookId'], self::deliveries()[0]['webhook_id']);
    }

    /**
     * A webhook disabled or dead after its deliveries were queued is sent
     * nothing; each delivery is held with the reason, never tried, and the
     * deliveries of other webhooks go on.
     */
    public function testAWebhookNoLongerActiveIsSentNothing(): void
    {
        $off = self::hook(LocalWebhookReceiver::url(200));
        self::hook(LocalWebhookReceiver::url(200), self::OTHER);
        self::queue();
        self::repo()->enqueue(self::OTHER, 'revenue.recorded', ['revenue_event_id' => 1]);
        self::q("UPDATE 202_ltv_webhooks SET status = 'disabled' WHERE webhook_id = " . $off['webhookId']);

        $report = self::dispatch();

        self::assertSame(1, $report['held'], WebhookDispatcher::summary($report));
        self::assertSame(1, $report['delivered']);
        [$row] = self::deliveries();
        self::assertSame('failed/0', $row['status'] . '/' . $row['attempts']);
        self::assertSame(MysqlWebhookRepository::OFF_REASON, $row['last_response_body']);
        self::assertCount(1, self::receiver()->requests());
    }

    /** 410: the receiver is gone for good. */
    public function testAGoneReceiverSwitchesItsWebhookOffAtOnceAndARevivalSendsWhatItMissed(): void
    {
        $hook = self::hook(LocalWebhookReceiver::url(200));
        self::queue(2);
        $answer = [false, 410, 'gone'];
        $sent = 0;
        $send = static function () use (&$answer, &$sent): array {
            $sent++;

            return $answer;
        };

        $report = self::dispatch($send);
        self::assertSame(1, $report['failed'], WebhookDispatcher::summary($report));
        self::assertSame(1, $sent, 'and the webhook\'s other delivery is not tried');
        self::assertSame('disabled', self::repo()->get(self::USER, $hook['webhookId'])['status']);
        self::dispatch($send);
        self::assertSame(1, $sent);
        self::assertSame(
            ['failed/1/410', 'failed/0/'],
            array_map(static fn (array $r): string => $r['status'] . '/' . $r['attempts'] . '/' . $r['last_status_code'], self::deliveries())
        );
        self::assertSame(1, self::repo()->enqueue(self::USER, 'revenue.recorded', ['n' => 1]), 'its events are still queued');
        self::assertSame(1, self::dispatch($send)['held']);
        self::assertSame(1, $sent);
        self::assertSame(MysqlWebhookRepository::OFF_REASON, self::deliveries()[2]['last_response_body']);

        self::repo()->revive(self::USER, $hook['webhookId'], true, time());
        $answer = [true, 200, 'ok'];
        self::assertSame(3, self::dispatch($send)['delivered'], 'the one queued while it was off too');
        self::assertSame('active', self::repo()->get(self::USER, $hook['webhookId'])['status']);
    }

    /**
     * With many deliveries waiting no one of them reaches its 21st try for
     * weeks, so failing without a break for longer than those take stops the
     * webhook too; an outage of three days does not.
     *
     * @dataProvider outages
     */
    public function testAWebhookThatNeverStoppedFailingIsStopped(int $days, int $failures, string $status): void
    {
        $hook = self::hook(LocalWebhookReceiver::url(200));
        self::q("INSERT INTO 202_delivery_receivers SET channel = 'webhook', receiver_id = {$hook['webhookId']}, user_id = " . self::USER
            . ", standing = 2, tried_at = 1, failures = $failures, failing_since = " . (time() - 86400 * $days));
        self::queue(2);
        $answer = [false, null, 'curl: timed out'];
        $send = static function () use (&$answer): array {
            return $answer;
        };

        self::dispatch($send);
        self::assertSame($status, self::repo()->get(self::USER, $hook['webhookId'])['status']);
        self::assertSame('pending', self::deliveries()[0]['status'], 'its tries are not used up');
        if ($status === 'active') {
            return;
        }
        self::q('UPDATE 202_outbox SET next_attempt_at = created_at');
        self::assertSame(2, self::dispatch($send)['held']);
        self::repo()->revive(self::USER, $hook['webhookId'], true, time());
        $answer = [true, 200, 'ok'];
        self::assertSame(2, self::dispatch($send)['delivered']);
        self::assertSame([['0', '0', '0']], self::$db->query('SELECT standing, failures, failing_since FROM 202_delivery_receivers
            UNION SELECT 0, 0, 0')->fetch_all(), 'and nothing is held against it');
    }

    /** @return array<string, array{int, int, string}> */
    public static function outages(): array
    {
        return [
            'three days down' => [3, 3000, 'active'],
            'four days down' => [4, 3000, 'dead'],
            'four days since a first failure, few tries' => [4, 10, 'active'],
        ];
    }

    /** What a deleted webhook leaves behind goes in small steps, after the webhook: no event is queued for it meanwhile. */
    public function testADeletedWebhookGoesFirstAndADeliveryHeldElsewhereDoesNotKeepIt(): void
    {
        $hook = self::hook(LocalWebhookReceiver::url(200));
        $kept = self::hook(LocalWebhookReceiver::url(200), self::OTHER);
        self::queue(450);
        self::repo()->enqueue(self::OTHER, 'revenue.recorded', ['revenue_event_id' => 1]);
        $second = self::hook(LocalWebhookReceiver::url(200));
        self::repo()->delete(self::USER, $hook['webhookId']);
        self::assertSame([(string) $kept['webhookId']], array_column(self::deliveries(), 'webhook_id'));

        self::queue();
        $other = self::connect();
        $other->query('BEGIN');
        $other->query('SELECT 1 FROM 202_outbox WHERE endpoint_id = ' . $second['webhookId'] . ' FOR UPDATE');
        self::q('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            self::repo()->delete(self::USER, $second['webhookId']);
        } finally {
            self::q('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            $other->query('ROLLBACK');
            $other->close();
        }
        self::assertNull(self::repo()->get(self::USER, $second['webhookId']), 'the webhook is gone');
        self::assertStringContainsString('was deleted, but not all of its deliveries', (string) file_get_contents($this->log));
        self::assertSame(0, self::dispatch()['failed']);
        self::assertCount(1, self::receiver()->requests(), 'and what was left is sent to nobody');
    }

    /**
     * While an account's deliveries are deleted in one transaction, another
     * account's sale queues its event.
     */
    public function testDeletingAnAccountsDeliveriesHoldsUpNoOtherAccount(): void
    {
        self::hook(LocalWebhookReceiver::url(200));
        self::hook(LocalWebhookReceiver::url(200), self::OTHER);
        self::queue(300);
        self::repo()->enqueue(self::OTHER, 'revenue.recorded', ['n' => 0]);
        $other = self::connect();
        $other->query('SET SESSION innodb_lock_wait_timeout = 1');
        $conn = self::conn();
        $conn->transaction(static function () use ($conn, $other): void {
            (new Outbox($conn))->deleteOf(self::USER, Outbox::WEBHOOK);
            self::assertSame(1, (new MysqlWebhookRepository(new Connection($other)))->enqueue(self::OTHER, 'revenue.recorded', ['n' => 1]));
        });
        $other->close();
        self::assertSame([(string) self::OTHER, (string) self::OTHER], array_column(self::deliveries(), 'user_id'));
    }

    /** A Retry-After is waited out, by the delivery and by the run. */
    public function testARetryAfterIsHonouredUpToTheLongestWait(): void
    {
        self::hook(LocalWebhookReceiver::url(200));
        self::queue(2);
        $sent = 0;
        $before = time();
        $report = self::dispatch(static function () use (&$sent): array {
            $sent++;

            return [false, 429, 'slow down', 86400 * 30];
        });

        self::assertSame(1, $sent, 'the webhook asked for a pause');
        self::assertSame([1, 1], [$report['failed'], $report['deferred']]);
        [$tried, $untried] = self::deliveries();
        self::assertGreaterThanOrEqual($before + RetryPolicy::LONGEST_WAIT, (int) $tried['next_attempt_at']);
        self::assertLessThanOrEqual(time() + RetryPolicy::LONGEST_WAIT, (int) $tried['next_attempt_at']);
        self::assertSame('pending/0', $untried['status'] . '/' . $untried['attempts']);
    }

    /** A worker that died holds its row for the lease and no longer. */
    public function testARowIsLeasedAndDueAgainWhenItsWorkerDied(): void
    {
        self::hook(LocalWebhookReceiver::url(200));
        self::queue();
        $id = (int) self::deliveries()[0]['delivery_id'];
        $outbox = new Outbox(self::conn());
        $first = $outbox->claim(self::USER, $id, time() - Outbox::LEASE_SECONDS - 1);
        self::assertNull($first, 'not due yet at that time');
        self::q('UPDATE 202_outbox SET next_attempt_at = 1');
        $first = $outbox->claim(self::USER, $id, time() - Outbox::LEASE_SECONDS - 1);
        self::assertIsInt($first);
        $second = $outbox->claim(self::USER, $id, time());
        self::assertIsInt($second);
        self::assertNull($outbox->tried(self::USER, $id, $first, 1, 500, 'late', null, time()), 'the replaced claim records nothing');
        self::assertFalse(WebhookDispatcher::didWork(self::dispatch()), 'leased');
        self::assertSame(['pending', '0'], [self::deliveries()[0]['status'], self::deliveries()[0]['attempts']]);
        $outbox->delivered(self::USER, $id, 200, 'ok', time());
        self::assertSame(['delivered', '0'], [self::deliveries()[0]['status'], self::deliveries()[0]['lease_until']]);
        self::assertFalse($outbox->replay(self::USER, Outbox::WEBHOOK, $id, time()), 'a delivered one is not sent again');
    }

    public function testAReplayIsTheSameMessageOfTheAccountAlone(): void
    {
        self::hook(LocalWebhookReceiver::url(200));
        self::queue();
        [$row] = self::deliveries();
        $id = (int) $row['delivery_id'];
        self::q("UPDATE 202_outbox SET status = 'failed', attempts = 21, created_at = 5, next_attempt_at = 5");
        $outbox = new Outbox(self::conn());

        self::assertFalse($outbox->replay(self::OTHER, Outbox::WEBHOOK, $id, time()));
        self::assertTrue($outbox->replay(self::USER, Outbox::WEBHOOK, $id, time()));
        self::assertFalse($outbox->replay(self::USER, Outbox::WEBHOOK, $id, time()), 'already waiting');
        self::assertSame(1, self::dispatch()['delivered'], 'queued long ago, asked for now: not expired');
        self::assertSame($row['message_id'], self::receiver()->requests()[0]['webhook_id']);
        self::assertCount(1, self::deliveries());
    }

    /**
     * Through the real POST: a URL the guard refuses and a host with no
     * address (no nameserver is asked in a test run, OfflineRun) each fail
     * their own delivery, recorded with the reason, and the run goes on to
     * the next (CLAUDE.md #24). So does a send that throws.
     */
    public function testARefusedOrUnresolvableDeliveryFailsOnlyItself(): void
    {
        // Stored before the write boundary checked an address literal, or a
        // name that resolves to loopback by the time it is sent.
        self::q('INSERT INTO 202_ltv_webhooks SET user_id = ' . self::USER . ", webhook_url = 'https://127.0.0.1/hook',"
            . " webhook_secret = 'loopback-secret', subscribed_events = '', status = 'active',"
            . ' created_at = 0, updated_at = 0');
        $loopback = ['webhookId' => (int) self::$db->insert_id];
        $nowhere = self::hook('https://p202-no-such-host.invalid/hook');
        $throws = self::hook('https://throws.example.com/hook');
        $healthy = self::hook(LocalWebhookReceiver::url(200));
        self::queue();
        $base = self::receiver()->base();
        $send = static function (array $d) use ($base): array {
            $url = (string) $d['webhook_url'];
            if ($url === 'https://throws.example.com/hook') {
                throw new \RuntimeException('the send broke');
            }

            return str_starts_with($url, LocalWebhookReceiver::HOST)
                ? LocalWebhookReceiver::send($base, $d)
                : WebhookDispatcher::post($d);
        };

        $report = self::dispatch($send);

        self::assertSame(1, $report['delivered'], WebhookDispatcher::summary($report));
        self::assertSame(3, $report['failed']);
        $byHook = [];
        foreach (self::deliveries() as $row) {
            $byHook[(int) $row['webhook_id']] = $row;
        }
        self::assertSame('pending', $byHook[$loopback['webhookId']]['status']);
        self::assertSame('1', $byHook[$loopback['webhookId']]['attempts']);
        self::assertNull($byHook[$loopback['webhookId']]['last_status_code']);
        self::assertStringStartsWith(
            'blocked: 127.0.0.1, which is a loopback address',
            $byHook[$loopback['webhookId']]['last_response_body']
        );
        $nowhereRow = $byHook[$nowhere['webhookId']];
        self::assertStringStartsWith(
            'blocked: p202-no-such-host.invalid was not looked up: no nameserver',
            $nowhereRow['last_response_body']
        );
        $throwsRow = $byHook[$throws['webhookId']];
        self::assertSame('pending/1', $throwsRow['status'] . '/' . $throwsRow['attempts']);
        self::assertSame('error: the send broke', $throwsRow['last_response_body']);
        self::assertSame('delivered', $byHook[$healthy['webhookId']]['status']);
        self::assertCount(1, self::receiver()->requests());
    }

    /** A receiver's huge answer is stored cut and redacted, and the run goes on to the next delivery. */
    public function testAHugeAnswerIsStoredRedactedAndDoesNotStopTheRun(): void
    {
        $huge = self::hook('https://huge.example.com/hook');
        $healthy = self::hook(LocalWebhookReceiver::url(200));
        self::queue();
        $base = self::receiver()->base();
        $send = static function (array $d) use ($base): array {
            if ((string) $d['webhook_url'] === 'https://huge.example.com/hook') {
                return [false, 200, str_repeat('a', 2_000_000)];
            }

            return LocalWebhookReceiver::send($base, $d);
        };

        $report = self::dispatch($send);

        self::assertSame(1, $report['delivered'], WebhookDispatcher::summary($report));
        self::assertSame(1, $report['failed']);
        $byHook = [];
        foreach (self::deliveries() as $row) {
            $byHook[(int) $row['webhook_id']] = $row;
        }
        self::assertSame('1', $byHook[$huge['webhookId']]['attempts']);
        self::assertSame(1000, strlen($byHook[$huge['webhookId']]['last_response_body']));
        self::assertSame('delivered', $byHook[$healthy['webhookId']]['status']);
    }

    public function testTheLockKeepsASecondRunOut(): void
    {
        self::hook(LocalWebhookReceiver::url(200));
        self::queue();
        $other = self::connect();
        $name = WebhookDispatcher::lockName(self::conn());
        $held = $other->query("SELECT GET_LOCK('" . $other->real_escape_string($name) . "', 0)");
        self::assertInstanceOf(\mysqli_result::class, $held);
        self::assertSame('1', (string) $held->fetch_row()[0]);
        try {
            self::assertNull(WebhookDispatcher::runExclusive(self::conn(), time() + 30, self::toReceiver()));
        } finally {
            $other->close();
        }
        FreedLock::await(self::$db, $name);
        self::assertSame([], self::receiver()->requests());
        self::assertSame('0', self::deliveries()[0]['attempts']);

        self::assertSame(1, self::dispatch()['delivered'], 'the lock goes with the session that held it');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function overlapModes(): iterable
    {
        yield 'under the lock, as the cron runs it' => ['exclusive'];
        yield 'without it: the claim alone' => ['unlocked'];
    }

    /**
     * Two runs started together over a receiver that takes a fifth of a
     * second a request: every delivery reaches it once.
     *
     * @dataProvider overlapModes
     */
    public function testOverlappingRunsSendEachDeliveryOnce(string $mode): void
    {
        self::hook(LocalWebhookReceiver::url(200, 200));
        self::queue(12);
        $startAt = microtime(true) + 2.0;

        $runs = [];
        foreach ([1, 2] as $n) {
            $proc = proc_open(
                [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/fixtures/dispatch-runner.php',
                    $mode, self::receiver()->base(), '30', sprintf('%.3F', $startAt)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            self::assertIsResource($proc);
            $runs[$n] = [$proc, $pipes];
        }
        $reports = [];
        foreach ($runs as $n => [$proc, $pipes]) {
            $out = trim((string) stream_get_contents($pipes[1]));
            $err = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($proc), "run $n: $out $err");
            $reports[$n] = json_decode($out, true, 4, JSON_THROW_ON_ERROR);
        }

        $sent = array_map(static fn (array $r): ?string => $r['delivery'], self::receiver()->requests());
        sort($sent);
        $ids = array_map(static fn (array $r): ?string => $r['delivery_id'], self::deliveries());
        self::assertSame($ids, $sent, 'each delivery once: ' . json_encode($reports));
        foreach (self::deliveries() as $row) {
            self::assertSame('delivered/1', $row['status'] . '/' . $row['attempts']);
        }
        if ($mode === 'exclusive') {
            self::assertContains(null, $reports, 'one run found the lock held');
        } else {
            self::assertSame(12, $reports[1]['delivered'] + $reports[2]['delivered']);
            $taken = $reports[1]['taken'] + $reports[2]['taken'];
            self::assertGreaterThan(0, $taken, 'the runs met: ' . json_encode($reports));
        }
    }

    /**
     * The run's hold of delivery 1 takes it and waits for its webhook, which
     * another session holds and then asks for 1: InnoDB rolls the run's
     * statement back (1213), and the run tries it again and goes on.
     */
    public function testARunWhoseStatementIsADeadlockVictimGoesOn(): void
    {
        self::hook(LocalWebhookReceiver::url(200));
        self::queue(22);
        self::q("UPDATE 202_outbox SET status = 'delivered', attempts = 1 WHERE delivery_id > 1");
        self::q("UPDATE 202_ltv_webhooks SET status = 'dead'");

        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/fixtures/deadlock-holder.php', '22'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($proc);
        $deadlocksBefore = self::deadlocks();
        self::assertSame("holding\n", fgets($pipes[1]));
        $report = self::dispatch();
        $held = trim((string) stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), $held);

        self::assertSame('committed', $held);
        // The holder committed, so the deadlock's victim was the run's statement.
        self::assertGreaterThan($deadlocksBefore, self::deadlocks(), 'no deadlock happened, so no retry was exercised');
        self::assertSame(1, $report['held'], json_encode($report) . ' ' . (string) @file_get_contents($this->log));
        self::assertCount(0, self::receiver()->requests());
    }

    /**
     * A delivery still waiting a week after it was queued is not sent: it is
     * failed with the reason in its log, its webhook left active. The rest are
     * sent, oldest first; one a run has claimed is left to that run.
     */
    public function testAnUnsentDeliveryAWeekOldExpiresWithItsReason(): void
    {
        $hook = self::hook(LocalWebhookReceiver::url(200));
        self::queue(3);
        [$old, $recent, $claimed] = self::deliveries();
        $weekAgo = time() - WebhookDispatcher::MAX_AGE_SECONDS;
        self::q("UPDATE 202_outbox SET created_at = $weekAgo - 60, next_attempt_at = $weekAgo - 60"
            . " WHERE delivery_id = {$old['delivery_id']}");
        self::q("UPDATE 202_outbox SET created_at = $weekAgo + 3600, next_attempt_at = $weekAgo + 3600"
            . " WHERE delivery_id = {$recent['delivery_id']}");
        self::q("UPDATE 202_outbox SET created_at = $weekAgo - 60, next_attempt_at = " . (time() + 300)
            . " WHERE delivery_id = {$claimed['delivery_id']}");

        $report = self::dispatch();

        self::assertSame(1, $report['expired'], WebhookDispatcher::summary($report));
        self::assertSame(1, $report['delivered']);
        $rows = self::deliveries();
        self::assertSame('failed', $rows[0]['status']);
        self::assertSame('0', $rows[0]['attempts'], 'never tried');
        self::assertNull($rows[0]['last_status_code']);
        self::assertSame(WebhookDispatcher::EXPIRED_REASON, $rows[0]['last_response_body']);
        self::assertSame('delivered', $rows[1]['status']);
        self::assertSame('pending', $rows[2]['status'], 'in flight in another run');
        self::assertSame([$recent['delivery_id']], array_column(self::receiver()->requests(), 'delivery'));
        self::assertSame('active', self::repo()->get(self::USER, $hook['webhookId'])['status'] ?? null);
        self::assertStringContainsString('7 days', WebhookDispatcher::EXPIRED_REASON);
        self::assertSame(7 * 86400, WebhookDispatcher::MAX_AGE_SECONDS);
    }

    /**
     * An upgrade's backlog is expired a thousand at a time, after what is
     * new is sent: a run whose deadline has come still sends one and expires
     * one batch, and the next run goes on.
     */
    public function testABacklogIsExpiredAndHoldsUpNoNewEvent(): void
    {
        $hook = self::hook(LocalWebhookReceiver::url(200));
        $old = time() - WebhookDispatcher::MAX_AGE_SECONDS - 86400 * 90;
        self::q('INSERT INTO 202_outbox (channel, message_id, endpoint_id, user_id, event_name, payload, status, attempts,'
            . ' next_attempt_at, created_at, updated_at)'
            . " SELECT 'webhook', CONCAT('msg_', seq), " . $hook['webhookId'] . ', ' . self::USER
            . ", 'revenue.recorded', '{}', 'pending', 0, $old + seq, $old + seq, $old"
            . ' FROM (SELECT a.n * 100 + b.n * 10 + c.n AS seq FROM'
            . ' (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6'
            . ' UNION SELECT 7 UNION SELECT 8 UNION SELECT 9 UNION SELECT 10 UNION SELECT 11 UNION SELECT 12'
            . ' UNION SELECT 13 UNION SELECT 14) a,'
            . ' (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6'
            . ' UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) b,'
            . ' (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6'
            . ' UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) c) s');
        self::queue();
        self::assertCount(1501, self::deliveries());
        $now = time();

        $first = WebhookDispatcher::runExclusive(self::conn(), $now - 1, self::toReceiver(), static fn (): int => $now);
        self::assertNotNull($first);
        self::assertSame(WebhookDispatcher::EXPIRE_BATCH, $first['expired'], WebhookDispatcher::summary($first));
        self::assertSame(1, $first['delivered']);
        $sent = array_column(self::receiver()->requests(), 'delivery');
        self::assertSame([self::deliveries()[1500]['delivery_id']], $sent, 'the new one, no stale one');

        $second = self::dispatch();
        self::assertSame(500, $second['expired'], WebhookDispatcher::summary($second));
        self::assertSame(0, $second['delivered']);
        self::assertCount(1, self::receiver()->requests());
    }

    private static function connect(): \mysqli
    {
        return new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
    }
}
