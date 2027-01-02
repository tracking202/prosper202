<?php

declare(strict_types=1);

namespace Tests\Ltv;

use Api\V3\Controllers\LtvController;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Bridge\EventBridge;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Lpo\CtxToken;
use Prosper202\Ltv\LtvConflictException;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Ltv\RecordNotFoundException;
use Prosper202\Ltv\WebhookDispatcher;

/**
 * Reviving a dead LTV webhook, on a real server with a receiver on loopback
 * (LocalWebhookReceiver): what a dead webhook's deliveries become (held,
 * never tried), what a revival sends (what it missed in the last 7 days,
 * once, and nothing it delivered), what it does with the deliveries still
 * pending (held without requeue, sent with it), the failure count it resets,
 * a revival waiting for a run that has claimed a delivery, a revival landing
 * between the dispatcher's read and its hold, PUT /ltv/webhooks/{id}
 * through the controller, and the Landing Page Optimizer's pairing webhook
 * going on without pairing again.
 *
 * The dispatcher reads every account's deliveries, so the tables are emptied
 * for each test.
 *
 * @group integration
 */
final class WebhookReviveIntegrationTest extends TestCase
{
    private const USER = 990811;
    private const OTHER = 990812;

    private static ?\mysqli $db = null;
    private static ?LocalWebhookReceiver $receiver = null;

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
            self::$db->query('DELETE FROM 202_conversion_logs WHERE user_id = ' . self::USER);
            self::$db->query('DELETE FROM 202_clicks WHERE user_id = ' . self::USER);
            self::$db->query('DELETE FROM 202_users_pref WHERE user_id IN (' . self::USER . ', ' . self::OTHER . ')');
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::q('TRUNCATE TABLE 202_ltv_webhooks');
        self::q('TRUNCATE TABLE 202_delivery_receivers');
        self::q('TRUNCATE TABLE 202_outbox');
        self::q('DELETE FROM 202_users_pref WHERE user_id IN (' . self::USER . ', ' . self::OTHER . ')');
        self::receiver()->forget();
        $log = tempnam(sys_get_temp_dir(), 'p202-ltv-revive-log');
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

    /** Another session on the test database, as a web request beside a cron run has. */
    private static function otherSession(): \mysqli
    {
        $db = mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::assertInstanceOf(\mysqli::class, $db);

        return $db;
    }

    /** @return list<string> the ids of the last $count deliveries, oldest first */
    private static function lastIds(int $count): array
    {
        return array_map(strval(...), array_slice(array_keys(self::deliveries()), -$count));
    }

    private static function repo(): MysqlWebhookRepository
    {
        return new MysqlWebhookRepository(self::conn());
    }

    /** @return array{delivered: int, failed: int, held: int, expired: int, deferred: int, taken: int, more: bool} */
    private static function dispatch(?callable $clock = null): array
    {
        $base = self::receiver()->base();
        $report = WebhookDispatcher::runExclusive(
            self::conn(),
            time() + 30,
            static fn (array $delivery): array => LocalWebhookReceiver::send($base, $delivery),
            $clock
        );
        self::assertNotNull($report, 'no other run holds the lock');

        return $report;
    }

    /** @return array{webhookId: int, secret: string} */
    private static function hook(int $user = self::USER, array $events = ['revenue.recorded']): array
    {
        return self::repo()->create($user, LocalWebhookReceiver::url(200), $events);
    }

    private static function queue(int $count = 1, int $user = self::USER): void
    {
        for ($i = 0; $i < $count; $i++) {
            self::repo()->enqueue($user, 'revenue.recorded', ['revenue_event_id' => 2000 + $i]);
        }
    }

    /** @return array<string, array<string, string|null>> by delivery id */
    private static function deliveries(): array
    {
        $result = self::$db?->query('SELECT *, endpoint_id AS webhook_id FROM 202_outbox ORDER BY delivery_id');
        self::assertInstanceOf(\mysqli_result::class, $result);
        $rows = [];
        foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
            $rows[(string) $row['delivery_id']] = $row;
        }

        return $rows;
    }

    private static function statusOf(int $webhookId): ?string
    {
        return self::repo()->get(self::USER, $webhookId)['status'] ?? null;
    }

    private static function q(string $sql): void
    {
        self::assertNotNull(self::$db);
        self::assertTrue(self::$db->query($sql), self::$db->error . ' in ' . $sql);
    }

    /**
     * The receiver's 2xx-answered requests' delivery ids, in order.
     *
     * @return list<?string>
     */
    private static function received(): array
    {
        return array_column(self::receiver()->requests(), 'delivery');
    }

    /** Kill the webhook the way the dispatcher does: a delivery's last attempt fails. */
    private static function kill(int $webhookId): string
    {
        self::receiver()->down(true);
        self::queue();
        $last = (string) array_key_last(self::deliveries());
        self::q('UPDATE 202_outbox SET attempts = ' . (MysqlWebhookRepository::MAX_ATTEMPTS - 1)
            . ' WHERE delivery_id = ' . $last);
        self::dispatch();
        self::assertSame('dead', self::statusOf($webhookId), 'the last attempt failed and marked it dead');
        self::receiver()->down(false);
        self::receiver()->forget();

        return $last;
    }

    public function testADeadWebhookHoldsItsDeliveriesAndARevivalSendsWhatItMissedOnce(): void
    {
        $hook = self::hook();
        self::queue();
        self::assertSame(1, self::dispatch()['delivered']);
        $delivered = (string) array_key_first(self::deliveries());
        $killer = self::kill($hook['webhookId']);

        // While dead: queued, then held at the next run, never tried. Until
        // that run they are pending, and a revival would send them too.
        self::queue(2);
        self::assertSame([$hook['webhookId'] => 3], self::repo()->missedCounts(self::USER, time()));
        $report = self::dispatch();
        self::assertSame(
            [2, 0, 0],
            [$report['held'], $report['delivered'], $report['failed']],
            WebhookDispatcher::summary($report)
        );
        self::assertStringContainsString('2 held for a webhook that is not active', WebhookDispatcher::summary($report));
        $held = array_map(strval(...), array_slice(array_keys(self::deliveries()), 2));
        foreach ($held as $id) {
            $row = self::deliveries()[$id];
            self::assertSame(
                ['failed', '0', MysqlWebhookRepository::HELD_REASON],
                [$row['status'], $row['attempts'], $row['last_response_body']]
            );
        }
        self::assertSame([], self::received(), 'nothing is sent to a dead webhook');
        self::assertSame([$hook['webhookId'] => 3], self::repo()->missedCounts(self::USER, time()));

        $revival = self::repo()->revive(self::USER, $hook['webhookId'], true, time());
        self::assertSame(['revived' => true, 'requeued' => 3, 'attempts_reset' => 0, 'held' => 0], $revival);
        self::assertSame('active', self::statusOf($hook['webhookId']));
        foreach ([$killer, ...$held] as $id) {
            $row = self::deliveries()[$id];
            self::assertSame('pending/0', $row['status'] . '/' . $row['attempts']);
        }

        $report = self::dispatch();
        self::assertSame(3, $report['delivered'], WebhookDispatcher::summary($report));
        self::assertSame([$killer, ...$held], self::received(), 'each missed delivery once, oldest first');
        self::assertNotContains($delivered, self::received(), 'a delivered one is not sent again');
        self::assertFalse(WebhookDispatcher::didWork(self::dispatch()));
        self::assertCount(3, self::received());
    }

    public function testWithoutRequeueOnlyNewEventsAreSent(): void
    {
        $hook = self::hook();
        $killer = self::kill($hook['webhookId']);

        self::assertSame(
            ['revived' => true, 'requeued' => 0, 'attempts_reset' => 0, 'held' => 0],
            self::repo()->revive(self::USER, $hook['webhookId'], false, time())
        );
        self::queue();
        $new = (string) array_key_last(self::deliveries());
        self::assertSame(1, self::dispatch()['delivered']);
        self::assertSame([$new], self::received());
        self::assertSame('failed', self::deliveries()[$killer]['status'], 'the missed one stays failed');
    }

    /**
     * Without requeue, a delivery queued before the revival and still pending
     * (one no run had held yet, one waiting out a retry's backoff when the
     * webhook died) is set aside as the dead webhook's are: failed, with the
     * attempts it had, a `held:` reason, never sent.
     */
    public function testWithoutRequeueTheDeliveriesStillPendingAreHeld(): void
    {
        $hook = self::hook();
        self::kill($hook['webhookId']);
        self::queue(2);
        [$unseen, $backingOff] = self::lastIds(2);
        self::q('UPDATE 202_outbox SET attempts = 2, next_attempt_at = ' . (time() + 240)
            . ' WHERE delivery_id = ' . $backingOff);

        self::assertSame(
            ['revived' => true, 'requeued' => 0, 'attempts_reset' => 0, 'held' => 2],
            self::repo()->revive(self::USER, $hook['webhookId'], false, time())
        );
        foreach ([$unseen => '0', $backingOff => '2'] as $id => $attempts) {
            $row = self::deliveries()[$id];
            self::assertSame(
                ['failed', $attempts, null, MysqlWebhookRepository::REVIVED_HELD_REASON],
                [$row['status'], $row['attempts'], $row['last_status_code'], $row['last_response_body']]
            );
        }
        self::assertStringStartsWith('held: ', MysqlWebhookRepository::REVIVED_HELD_REASON);

        self::queue();
        [$new] = self::lastIds(1);
        self::q('UPDATE 202_outbox SET next_attempt_at = ' . time()
            . ' WHERE delivery_id = ' . $backingOff);
        self::assertSame(1, self::dispatch()['delivered']);
        self::assertSame([$new], self::received(), 'only the event queued after the revival is sent');
        self::assertFalse(WebhookDispatcher::didWork(self::dispatch()));
    }

    /**
     * With requeue, the deliveries still pending are sent too, each once:
     * one no run had held yet in its place among the ones sent again (oldest
     * first), and so is one waiting out a retry's backoff, its attempts from 0.
     */
    public function testWithRequeueTheDeliveriesStillPendingAreSentOnce(): void
    {
        $hook = self::hook();
        $killer = self::kill($hook['webhookId']);
        self::queue(2);
        [$unseen, $backingOff] = self::lastIds(2);
        $now = time();
        self::q('UPDATE 202_outbox SET created_at = ' . ($now - 300)
            . ' WHERE delivery_id = ' . $killer);
        self::q('UPDATE 202_outbox SET created_at = ' . ($now - 120) . ', next_attempt_at = '
            . ($now - 120) . ' WHERE delivery_id = ' . $unseen);
        self::q('UPDATE 202_outbox SET created_at = ' . ($now - 60) . ', attempts = 3,'
            . ' next_attempt_at = ' . ($now + 240) . ' WHERE delivery_id = ' . $backingOff);

        self::assertSame(
            ['revived' => true, 'requeued' => 1, 'attempts_reset' => 1, 'held' => 0],
            self::repo()->revive(self::USER, $hook['webhookId'], true, $now)
        );
        $row = self::deliveries()[$backingOff];
        self::assertSame(['pending', '0', (string) ($now - 60)], [$row['status'], $row['attempts'], $row['next_attempt_at']]);
        self::assertSame(3, self::dispatch()['delivered']);
        self::assertSame([$killer, $unseen, $backingOff], self::received(), 'what it missed, oldest first');
        self::assertFalse(WebhookDispatcher::didWork(self::dispatch()));
    }

    /**
     * A run has claimed a delivery and is sending it when the webhook is
     * revived from another session (a web request beside the cron job). The
     * revival waits for the run's lock; while the run goes on it is refused
     * (409 through the API) and changes nothing, so the claimed delivery is
     * recorded once, by the run. Once the run ends, the revival goes through.
     */
    public function testARevivalWaitsForARunThatHasClaimedADelivery(): void
    {
        $hook = self::hook();
        self::queue();
        [$sending] = self::lastIds(1);
        $web = self::otherSession();
        $webRepo = new MysqlWebhookRepository(new Connection($web));

        $refused = null;
        $clock = function () use (&$refused, $hook, $webRepo, $sending): int {
            // Once the delivery is claimed and before it is recorded. The
            // webhook has died meanwhile, as another delivery's last failure
            // in the same run would make it.
            $row = self::deliveries()[$sending];
            if ($refused === null && (int) $row['lease_until'] > time()) {
                self::assertSame('pending', $row['status']);
                self::q("UPDATE 202_ltv_webhooks SET status = 'dead' WHERE webhook_id = " . $hook['webhookId']);
                try {
                    $webRepo->revive(self::USER, $hook['webhookId'], false, time(), 1);
                    $refused = false;
                } catch (LtvConflictException $e) {
                    $refused = $e->getMessage();
                }
                self::assertSame('pending', self::deliveries()[$sending]['status'], 'not held under the run');
                self::assertSame('dead', self::statusOf($hook['webhookId']), 'not revived under the run');
            }

            return time();
        };
        $report = self::dispatch($clock);

        self::assertIsString($refused, 'the revival did not wait for the run');
        self::assertStringContainsString('being sent right now', $refused);
        self::assertSame(1, $report['delivered'], WebhookDispatcher::summary($report));
        self::assertSame('delivered', self::deliveries()[$sending]['status']);
        self::assertSame(
            ['revived' => true, 'requeued' => 0, 'attempts_reset' => 0, 'held' => 0],
            $webRepo->revive(self::USER, $hook['webhookId'], false, time(), 1)
        );
        self::assertSame('delivered', self::deliveries()[$sending]['status']);
        self::assertFalse(WebhookDispatcher::didWork(self::dispatch()));
        self::assertSame([$sending], self::received(), 'sent once');
        $web->close();
    }

    public function testARevivalStartsTheFailureCountAgain(): void
    {
        $hook = self::hook();
        self::queue(2);
        self::q('UPDATE 202_outbox SET attempts = ' . (MysqlWebhookRepository::MAX_ATTEMPTS - 1));
        self::q("UPDATE 202_ltv_webhooks SET status = 'dead' WHERE webhook_id = " . $hook['webhookId']);

        self::assertSame(2, self::repo()->revive(self::USER, $hook['webhookId'], true, time())['attempts_reset']);
        self::receiver()->down(true);
        $report = self::dispatch();
        self::assertSame(2, $report['failed'], WebhookDispatcher::summary($report));
        foreach (self::deliveries() as $row) {
            self::assertSame('pending/1', $row['status'] . '/' . $row['attempts']);
        }
        self::assertSame('active', self::statusOf($hook['webhookId']), 'one more failure does not kill it again');
    }

    public function testOnlyTheLastSevenDaysAreSentAgain(): void
    {
        $hook = self::hook();
        $killer = self::kill($hook['webhookId']);
        self::queue();
        $old = (string) array_key_last(self::deliveries());
        self::dispatch();
        $weekAgo = time() - WebhookDispatcher::MAX_AGE_SECONDS - 60;
        self::q('UPDATE 202_outbox SET created_at = ' . $weekAgo . ' WHERE delivery_id = ' . $old);

        self::assertSame(1, self::repo()->revive(self::USER, $hook['webhookId'], true, time())['requeued']);
        self::assertSame('pending', self::deliveries()[$killer]['status']);
        self::assertSame('failed', self::deliveries()[$old]['status'], 'older than 7 days: not sent');
    }

    /** @return array<string, array{string, int}> what the webhook's death left of it: its status and tries */
    public static function replayedRows(): array
    {
        return ['held while it was dead' => ['failed', 0], 'waiting out a retry' => ['pending', 3]];
    }

    /** @dataProvider replayedRows */
    public function testAnOldDeliverySentAgainSinceIsPartOfTheRevival(string $status, int $attempts): void
    {
        $hook = self::hook();
        $killer = self::kill($hook['webhookId']);
        self::q("DELETE FROM 202_outbox WHERE delivery_id = $killer");
        self::queue();
        $old = (string) array_key_last(self::deliveries());
        $now = time();
        self::q("UPDATE 202_outbox SET status = '$status', attempts = $attempts, created_at = " . ($now - 10 * 86400)
            . ', replayed_at = ' . ($now - 86400) . ', next_attempt_at = ' . ($now + 3600) . " WHERE delivery_id = $old");

        self::assertSame([$hook['webhookId'] => 1], self::repo()->missedCounts(self::USER, $now));
        self::repo()->revive(self::USER, $hook['webhookId'], true, $now);
        self::dispatch();
        self::assertSame([$old], self::received());
        self::assertSame('delivered', self::deliveries()[$old]['status']);
    }

    public function testAnActiveWebhookIsLeftAsItIsAndAnotherAccountsIsNotFound(): void
    {
        $hook = self::hook();
        $killer = self::kill($hook['webhookId']);
        self::q("UPDATE 202_ltv_webhooks SET status = 'active' WHERE webhook_id = " . $hook['webhookId']);

        self::assertSame(
            ['revived' => false, 'requeued' => 0, 'attempts_reset' => 0, 'held' => 0],
            self::repo()->revive(self::USER, $hook['webhookId'], true, time())
        );
        self::assertSame('failed', self::deliveries()[$killer]['status']);

        self::q("UPDATE 202_ltv_webhooks SET status = 'dead' WHERE webhook_id = " . $hook['webhookId']);
        try {
            self::repo()->revive(self::OTHER, $hook['webhookId'], true, time());
            self::fail('another account revived the webhook');
        } catch (RecordNotFoundException) {
        }
        self::assertSame('dead', self::statusOf($hook['webhookId']));
        self::assertSame('failed', self::deliveries()[$killer]['status']);
    }

    /**
     * The dispatcher read the delivery while its webhook was dead, and the
     * webhook was revived before the hold: the hold asks again, finds it
     * active, and the delivery is sent. The revival is made on the run's own
     * session, which holds the lock already and takes it again, as a run
     * the lock does not see would meet it.
     */
    public function testARevivalBetweenTheDispatchersReadAndItsHoldIsSent(): void
    {
        $other = self::hook(self::OTHER);
        $hook = self::hook();
        self::repo()->enqueue(self::OTHER, 'revenue.recorded', ['revenue_event_id' => 1]);
        self::queue();
        self::q("UPDATE 202_ltv_webhooks SET status = 'dead' WHERE webhook_id = " . $hook['webhookId']);
        $mine = (string) array_key_last(self::deliveries());

        $revived = false;
        $clock = function () use (&$revived, $hook): int {
            // Asked before the second delivery: after the read, before the hold.
            if (!$revived && count(self::received()) === 1) {
                $revived = true;
                self::repo()->revive(self::USER, $hook['webhookId'], true, time());
            }

            return time();
        };
        $report = self::dispatch($clock);

        self::assertTrue($revived, 'the revival landed mid-run');
        self::assertSame([2, 0], [$report['delivered'], $report['held']], WebhookDispatcher::summary($report));
        self::assertSame($mine, self::received()[1]);
        self::assertSame('delivered', self::deliveries()[$mine]['status']);
        self::assertSame('active', self::repo()->get(self::OTHER, $other['webhookId'])['status'] ?? null);
    }

    public function testPutRevivesThroughTheController(): void
    {
        $hook = self::hook();
        self::kill($hook['webhookId']);
        $api = new LtvController(self::$db ?? throw new \LogicException(), self::USER);

        $answer = $api->updateWebhook($hook['webhookId'], ['status' => 'active']);
        self::assertSame(true, $answer['data']['revived']);
        self::assertSame(1, $answer['data']['requeued']);
        self::assertSame(true, $answer['data']['requeue']);
        self::assertSame('active', $answer['data']['status']);
        self::assertArrayNotHasKey('webhook_secret', $answer['data']);
        $again = $api->updateWebhook($hook['webhookId'], ['status' => 'active', 'requeue' => 'false'])['data'];
        self::assertSame([false, false], [$again['revived'], $again['requeue']], 'already active: nothing changed');

        $killer = self::kill($hook['webhookId']);
        $without = $api->updateWebhook($hook['webhookId'], ['status' => 'active', 'requeue' => false])['data'];
        self::assertSame([true, 0], [$without['revived'], $without['requeued']]);
        self::assertSame('failed', self::deliveries()[$killer]['status'], 'requeue false sends nothing again');

        $refusals = [
            [[], 'status'],
            [['status' => 'dead'], 'status'],
            [['status' => 'disabled'], 'status'],
            [['status' => 'active', 'requeue' => 'maybe'], 'requeue'],
            [['status' => 'active', 'url' => 'https://elsewhere.example/'], 'url'],
        ];
        foreach ($refusals as [$body, $field]) {
            try {
                $api->updateWebhook($hook['webhookId'], $body);
                self::fail('accepted ' . json_encode($body));
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->getFieldErrors(), json_encode($body));
            }
        }
        try {
            (new LtvController(self::$db, self::OTHER))->updateWebhook($hook['webhookId'], ['status' => 'active']);
            self::fail('another account revived the webhook');
        } catch (NotFoundException) {
        }
    }

    /**
     * The Landing Page Optimizer pairs once: its webhook's id, secret and the
     * t202ctx key derived from the secret are stored with the pairing
     * (202-account/api-integrations.php). A revival keeps all three, so the
     * events the pairing missed while the webhook was dead reach it signed
     * with the secret the optimizer holds, and new ones follow, with no
     * pairing again.
     */
    public function testARevivedLpoPairingWebhookGoesOnWithoutPairingAgain(): void
    {
        $hook = self::hook(self::USER, ['*']);
        $state = json_encode([
            'webhook_id' => $hook['webhookId'],
            'ctx_key' => bin2hex(CtxToken::deriveKey($hook['secret'])),
            'config' => ['enabled_events' => ['*']],
        ]);
        self::q('INSERT INTO 202_users_pref SET user_id = ' . self::USER . ", lpo_status = 'active',"
            . " lpo_bridge_config = '" . self::$db?->real_escape_string((string) $state) . "'");
        self::q("UPDATE 202_ltv_webhooks SET status = 'dead' WHERE webhook_id = " . $hook['webhookId']);

        $sales = [];
        $now = time();
        foreach ([990811001 => 1.5, 990811002 => 2.0] as $clickId => $payout) {
            self::q("INSERT INTO 202_clicks SET click_id = $clickId, click_time = $now, ppc_account_id = 0, click_cpc = 0,"
                . ' user_id = ' . self::USER);
            self::q("INSERT INTO 202_conversion_logs SET click_id = $clickId, campaign_id = 0, click_payout = $payout,"
                . ' user_id = ' . self::USER . ", click_time = $now, conv_time = $now, time_difference = '',"
                . " pixel_type = 0, user_agent = '', dedupe_key = 'lpo-revive-sale', consent_withheld = 0");
            $sales[] = ['click_id' => $clickId, 'conv_id' => (int) self::$db?->insert_id, 'payout' => $payout];
        }
        EventBridge::emit(self::conn(), self::USER, 'conversion.recorded', $sales[0]);
        self::assertSame(1, self::dispatch()['held'], 'the optimizer\'s event is held while its webhook is dead');

        $answer = (new LtvController(self::$db ?? throw new \LogicException(), self::USER))
            ->updateWebhook($hook['webhookId'], ['status' => 'active']);
        self::assertSame([true, 1], [$answer['data']['revived'], $answer['data']['requeued']]);

        self::assertSame(1, self::dispatch()['delivered']);
        EventBridge::emit(self::conn(), self::USER, 'conversion.recorded', $sales[1]);
        self::assertSame(1, self::dispatch()['delivered'], 'a new event goes as it did before the webhook died');

        $requests = self::receiver()->requests();
        self::assertCount(2, $requests);
        foreach ($requests as $i => $request) {
            self::assertSame('conversion.recorded', $request['event']);
            self::assertSame(
                'sha256=' . hash_hmac('sha256', $request['body'], $hook['secret']),
                $request['signature'],
                'signed with the secret the pairing handed over'
            );
            $body = json_decode($request['body'], true, 8, JSON_THROW_ON_ERROR);
            self::assertSame($sales[$i]['click_id'], $body['data']['payload']['click_id']);
            self::assertSame($sales[$i]['conv_id'], $body['data']['payload']['conv_id']);
        }

        // The pairing's own record still names this webhook and its key.
        $read = self::$db?->query('SELECT w.webhook_id, w.webhook_secret, p.lpo_bridge_config, p.lpo_status'
            . ' FROM 202_ltv_webhooks w JOIN 202_users_pref p ON p.user_id = w.user_id'
            . ' WHERE w.webhook_id = ' . $hook['webhookId']);
        self::assertInstanceOf(\mysqli_result::class, $read);
        $row = $read->fetch_assoc();
        self::assertIsArray($row);
        self::assertSame($hook['secret'], $row['webhook_secret']);
        self::assertSame('active', $row['lpo_status']);
        $stored = json_decode((string) $row['lpo_bridge_config'], true, 8, JSON_THROW_ON_ERROR);
        self::assertSame($hook['webhookId'], $stored['webhook_id']);
        self::assertSame(bin2hex(CtxToken::deriveKey((string) $row['webhook_secret'])), $stored['ctx_key']);
        self::assertSame($hook['webhookId'], EventBridge::readState(self::conn(), self::USER)['webhook_id']);
    }
}
