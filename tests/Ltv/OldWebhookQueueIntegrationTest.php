<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Alerts\AlertKind;
use Prosper202\Database\Connection;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Ltv\OldWebhookQueue;
use Prosper202\Ltv\WebhookDispatcher;
use Tests\Report\ScratchReportDatabase;

/**
 * What an upgrade finds in 202_ltv_webhook_deliveries is delivered once: a
 * waiting row, one the old dispatcher is sending at that moment, and what is
 * queued there while the new table does not exist yet.
 *
 * @group integration
 */
final class OldWebhookQueueIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 990803;

    /** @var list<array{delivery: string, id: string}> what the receiver got */
    private array $sent = [];

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        self::empty();
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::empty();
        $this->sent = [];
    }

    private static function empty(): void
    {
        foreach (['202_ltv_webhooks', '202_outbox', '202_ltv_webhook_deliveries', '202_delivery_receivers'] as $table) {
            if (self::$db !== null) {
                self::q('TRUNCATE TABLE ' . $table);
            }
        }
    }

    /** @param array<string, mixed> $row */
    private static function added(string $table, array $row): int
    {
        self::row($table, $row);

        return (int) self::requireScratch()->insert_id;
    }

    private static function hook(string $status = 'active'): int
    {
        return self::added('202_ltv_webhooks', [
            'user_id' => self::USER, 'webhook_url' => 'https://hooks.example/p202', 'webhook_secret' => 'whsec_a',
            'subscribed_events' => '', 'status' => $status, 'created_at' => 1, 'updated_at' => 1,
        ]);
    }

    /** @param array<string, mixed> $set */
    private static function oldRow(int $hook, array $set = []): int
    {
        $now = time();

        return self::added('202_ltv_webhook_deliveries', $set + [
            'webhook_id' => $hook, 'user_id' => self::USER, 'event_name' => 'revenue.recorded',
            'payload' => '{"id":"msg_' . bin2hex(random_bytes(16)) . '"}', 'status' => 'pending', 'attempts' => 0,
            'next_attempt_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** @return array{delivered: int, failed: int, held: int, expired: int, deferred: int, taken: int, more: bool} */
    private function dispatch(bool $ok = true): array
    {
        $report = WebhookDispatcher::runExclusive(new Connection(self::requireScratch()), time() + 30, function (array $d) use ($ok): array {
            $this->sent[] = ['delivery' => (string) $d['delivery_id'], 'id' => MysqlWebhookRepository::messageId($d)];

            return $ok ? [true, 200, 'ok'] : [false, 500, 'no'];
        });
        self::assertNotNull($report);

        return $report;
    }

    /** @return list<array<string, string|null>> */
    private static function outbox(): array
    {
        return self::requireScratch()->query('SELECT * FROM 202_outbox ORDER BY delivery_id')->fetch_all(MYSQLI_ASSOC);
    }

    private static function old(): int
    {
        return (int) self::requireScratch()->query('SELECT COUNT(*) FROM 202_ltv_webhook_deliveries')->fetch_row()[0];
    }

    public function testAWaitingRowIsDeliveredOnceUnderTheIdsItHad(): void
    {
        $hook = self::hook();
        $message = 'msg_' . str_repeat('ab', 16);
        $id = self::oldRow($hook, ['payload' => '{"id":"' . $message . '","n":1}', 'attempts' => 3, 'last_status_code' => 503,
            'last_response_body' => 'down']);
        $unnamed = self::oldRow($hook, ['payload' => '{"event":"x"}']);

        self::assertSame(2, $this->dispatch()['delivered']);
        self::assertSame([['delivery' => (string) $id, 'id' => $message], ['delivery' => (string) $unnamed, 'id' => 'msg_ltv_' . $unnamed]],
            $this->sent);
        self::assertSame(0, self::old());
        [$row] = self::outbox();
        self::assertSame(['delivered', '4', '{"id":"' . $message . '","n":1}'], [$row['status'], $row['attempts'], $row['payload']]);

        $this->dispatch();
        self::assertCount(2, $this->sent, 'and not again');
    }

    /**
     * What waited more than a week arrives expired, with its reason, and is
     * sent to nobody; however much of it there is, the first run sends what is new.
     */
    public function testAStaleBacklogArrivesExpiredAndHoldsUpNoNewEvent(): void
    {
        $hook = self::hook();
        $now = time();
        $stale = [];
        foreach ([400, 30, 8] as $days) {
            $at = $now - 86400 * $days;
            $stale[] = self::oldRow($hook, ['created_at' => $at, 'next_attempt_at' => $at, 'updated_at' => $at]);
        }
        $digits = '(SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9)';
        $old = $now - 86400 * 90;
        self::q("INSERT INTO 202_ltv_webhook_deliveries (webhook_id, user_id, event_name, payload, status, next_attempt_at, created_at, updated_at)
            SELECT $hook, " . self::USER . ", 'revenue.recorded', '{}', 'pending', $old, $old, $old
            FROM (SELECT 1 FROM $digits a, $digits b, $digits c, $digits d, $digits e WHERE e.n < 5) many");
        $six = $now - 86400 * 6;
        $new = [self::oldRow($hook, ['created_at' => $six, 'next_attempt_at' => $six]),
            self::oldRow($hook, ['created_at' => $now, 'next_attempt_at' => $now])];

        $report = WebhookDispatcher::runExclusive(new Connection(self::requireScratch()), $now + 15, function (array $d): array {
            $this->sent[] = ['delivery' => (string) $d['delivery_id'], 'id' => ''];

            return [true, 200, 'ok'];
        }, static function () use ($now): int {
            // Fifteen seconds that end with the sends: the backlog is not waited for.
            static $asked = 0;

            return ++$asked > 40 ? $now + 15 : $now;
        });
        self::assertNotNull($report);
        self::assertSame(array_map('strval', $new), array_column($this->sent, 'delivery'));
        self::assertGreaterThan(0, $report['expired']);
        self::assertGreaterThan(40000, self::old(), 'the rest waits for later runs');

        self::q("DELETE FROM 202_ltv_webhook_deliveries WHERE payload = '{}'");
        $this->dispatch();
        self::assertCount(2, $this->sent, 'no stale event is ever sent');
        foreach (self::requireScratch()->query('SELECT status, attempts, last_response_body FROM 202_outbox WHERE delivery_id IN ('
            . implode(',', $stale) . ')')->fetch_all() as $row) {
            self::assertSame(['failed', '0', WebhookDispatcher::EXPIRED_REASON], $row);
        }
        self::assertSame(3, (int) self::requireScratch()->query('SELECT COUNT(*) FROM 202_outbox WHERE delivery_id IN (' . implode(',', $stale) . ')')->fetch_row()[0]);
    }

    /** The old code's claim moved next_attempt_at 300 seconds on. */
    public function testARowTheOldDispatcherIsSendingIsLeftToIt(): void
    {
        $hook = self::hook();
        $now = time();
        $landed = self::oldRow($hook, ['next_attempt_at' => $now + 300]);
        $died = self::oldRow($hook, ['next_attempt_at' => $now + 300]);

        $this->dispatch();
        self::assertSame([], $this->sent, 'sent by neither twice');
        self::assertSame(2, self::old());

        // The old process records its success where it knows the row.
        self::q("UPDATE 202_ltv_webhook_deliveries SET status = 'delivered', attempts = attempts + 1, last_status_code = 200
            WHERE delivery_id = $landed");
        // The other never came back, and its claim ran out.
        self::q('UPDATE 202_ltv_webhook_deliveries SET next_attempt_at = ' . ($now - 1) . " WHERE delivery_id = $died");

        $this->dispatch();
        self::assertSame([(string) $died], array_column($this->sent, 'delivery'));
        self::assertSame(0, self::old());
        self::assertSame(['delivered', 'delivered'], array_column(self::outbox(), 'status'), 'its log came along');
    }

    /** Between the select and the move, the old dispatcher may claim the row. */
    public function testARowClaimedAfterItWasReadIsNotTaken(): void
    {
        $hook = self::hook();
        $id = self::oldRow($hook, ['next_attempt_at' => time() + 300]);
        $take = new \ReflectionMethod(OldWebhookQueue::class, 'take');
        $taken = $take->invoke(new OldWebhookQueue(new Connection(self::requireScratch())),
            'SELECT delivery_id FROM 202_ltv_webhook_deliveries WHERE delivery_id = ?', [$id], time(), time());

        self::assertSame(0, $taken);
        self::assertSame(1, self::old());
        self::assertSame([], self::outbox());
    }

    public function testARowWhoseNumberOrMessageIsTakenStillMoves(): void
    {
        $hook = self::hook();
        $first = self::oldRow($hook, ['payload' => '{"id":"msg_twice"}']);
        self::q("UPDATE 202_ltv_webhook_deliveries SET delivery_id = 500 WHERE delivery_id = $first");
        $this->dispatch();
        self::oldRow($hook, ['delivery_id' => 500, 'payload' => '{"id":"msg_other"}']);
        self::oldRow($hook, ['delivery_id' => 501, 'payload' => '{"id":"msg_twice"}']);

        self::assertSame(2, $this->dispatch()['delivered']);
        self::assertSame(0, self::old(), 'neither holds up what is behind it');
        self::assertCount(3, array_unique(array_column(self::outbox(), 'message_id')));
        self::assertCount(3, $this->sent);
    }

    public function testADeadWebhooksHeldRowsAreRevivedFromTheOldQueue(): void
    {
        $hook = self::hook('dead');
        $held = self::oldRow($hook, ['status' => 'failed', 'last_response_body' => MysqlWebhookRepository::HELD_REASON]);
        $waiting = self::oldRow($hook, ['next_attempt_at' => time() + 240, 'attempts' => 2]);
        $delivered = self::oldRow($hook, ['status' => 'delivered', 'attempts' => 1]);
        $repo = new MysqlWebhookRepository(new Connection(self::requireScratch()));
        self::assertSame([$hook => 2], $repo->missedCounts(self::USER, time()));
        self::assertSame(['delivered' => 1, 'failed' => 1, 'pending' => 1], $repo->deliveryCounts(self::USER, $hook));

        self::assertSame(['revived' => true, 'requeued' => 1, 'attempts_reset' => 1, 'held' => 0],
            $repo->revive(self::USER, $hook, true, time(), 1));
        self::assertSame(0, self::old());
        $this->dispatch();
        self::assertSame([(string) $held, (string) $waiting], array_column($this->sent, 'delivery'));
        self::assertSame(['delivered', 'delivered', 'delivered'], array_column(self::outbox(), 'status'));
        self::assertSame([$held, $waiting, $delivered], array_map('intval', array_column(self::outbox(), 'delivery_id')));
    }

    /** The alerts run asks for an incident while the dispatcher moves its delivery to the new queue. */
    public function testAnIncidentMovedWhileItIsLookedForIsNotQueuedAgain(): void
    {
        $told = self::oldRow(self::hook(), ['event_name' => AlertKind::ConversionsStopped->value,
            'payload' => '{"data":{"incident":"alert.conversions_stopped:7:1"}}']);
        $between = new class (fn (): array => $this->dispatch()) extends \mysqli {
            private int $asked = 0;

            public function __construct(private readonly \Closure $move)
            {
                parent::__construct(
                    (string) getenv('P202_TEST_DB_HOST'),
                    (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                    (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                    (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
                );
            }

            public function prepare(string $query): \mysqli_stmt|false
            {
                if (preg_match('/202_outbox|202_ltv_webhook_deliveries/', $query) === 1 && ++$this->asked === 2) {
                    ($this->move)();
                }

                return parent::prepare($query);
            }
        };
        try {
            self::assertSame(['active' => 1, 'held' => 0], (new MysqlWebhookRepository(new Connection($between)))->enqueueFor(
                self::USER,
                AlertKind::ConversionsStopped->value,
                [AlertKind::ConversionsStopped->value],
                ['n' => 1],
                null,
                'alert.conversions_stopped:7:1'
            ));
        } finally {
            $between->close();
        }
        $this->dispatch();
        self::assertSame([(string) $told], array_column($this->sent, 'delivery'), 'told once');
    }

    /** The code is deployed before the upgrade is run. */
    public function testAnEventQueuedBeforeTheTableExistsIsDeliveredAfterIt(): void
    {
        $hook = self::hook();
        $repo = new MysqlWebhookRepository(new Connection(self::requireScratch()));
        self::q('DROP TABLE 202_outbox');
        try {
            self::assertSame(1, $repo->enqueue(self::USER, 'revenue.recorded', ['n' => 1]));
            $this->dispatch();
            self::assertSame([], $this->sent, 'the dispatcher waits for the upgrade');
            self::assertSame(1, self::old());
        } finally {
            self::q(\Prosper202\Database\Tables\MiscTables::outbox()->createStatement);
        }
        $this->dispatch();
        self::assertCount(1, $this->sent);
        self::assertMatchesRegularExpression('/^msg_[0-9a-f]{32}$/D', $this->sent[0]['id']);
        self::assertSame((string) $hook, self::outbox()[0]['endpoint_id']);
    }
}
