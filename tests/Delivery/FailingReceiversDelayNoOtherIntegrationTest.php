<?php

declare(strict_types=1);

namespace Tests\Delivery;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\Tables\MiscTables;
use Prosper202\Delivery\ReceiverTurns;
use Prosper202\Destinations\ConversionFacts;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\DestinationType;
use Prosper202\Destinations\SendResult;
use Prosper202\Ltv\WebhookDispatcher;
use Prosper202\Notifications\NotificationOutbox;
use Prosper202\Notifications\PostbackResult;
use Tests\Apps\Android\AndroidDatabase;

/**
 * Hours of the minutely cron over each of the three delivery queues, on a
 * clock of the test's own and with senders that only move it: every account
 * has events by the minute, some receivers hang for the whole timeout or
 * answer 500 at volume, and one is healthy. The healthy one's events all
 * arrive, none later than a run or two.
 *
 * @group integration
 */
final class FailingReceiversDelayNoOtherIntegrationTest extends TestCase
{
    use AndroidDatabase {
        setUp as private databaseSetUp;
    }

    private const START = 1_800_000_000;
    private const HOURS = 6;
    /** What a healthy receiver takes to answer, and a run may be late by: two runs and what they overrun. */
    private const ANSWER = 0.1;
    private const LATE = 180;

    private float $time = self::START;
    /** The host of the receiver that answers. */
    private string $healthy = '';
    /** @var array<int, int> event => when it was queued, the healthy receiver's not yet delivered */
    private array $owed = [];
    private int $worst = 0;
    private int $arrived = 0;
    /** @var array<string, int> tries by receiver host */
    private array $tries = [];

    protected function setUp(): void
    {
        $this->databaseSetUp();
        ini_set('error_log', '/dev/null');
        // CI's configuration reports no warning; one in a run is a fault of the run.
        set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
            throw new \ErrorException($message, 0, $level, $file, $line);
        }, E_WARNING | E_NOTICE);
        foreach (['202_ltv_webhooks', '202_outbox', '202_delivery_receivers', '202_destinations', '202_destination_deliveries'] as $table) {
            self::$db->query('TRUNCATE TABLE ' . $table);
        }
        for ($user = 1; $user <= 7; $user++) {
            self::fixture("REPLACE INTO 202_users SET user_id = $user, user_name = 'queue-$user', user_email = 'queue$user@example.com', user_active = 1, user_deleted = 0");
            self::fixture("DELETE FROM 202_users_pref WHERE user_id = $user");
            self::fixture("INSERT INTO 202_users_pref SET user_id = $user, user_pref_privacy = 'disabled', user_account_currency = 'USD'");
        }
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        ini_restore('error_log');
    }

    /** @return array<string, array{string, int, string, int}> queue, failing receivers, how they fail, events a minute each */
    public static function queues(): array
    {
        $cases = [];
        foreach (['webhooks', 'postbacks', 'destinations'] as $queue) {
            $cases[$queue . ', one receiver hangs'] = [$queue, 1, 'hangs', 1];
            $cases[$queue . ', five receivers hang'] = [$queue, 5, 'hangs', 1];
            $cases[$queue . ', one receiver answers 500 to more than a run can send'] = [$queue, 1, 'answers 500', 12];
        }

        return $cases;
    }

    /** @dataProvider queues */
    public function testAHealthyReceiverGetsItsEventsWithinARunOrTwo(string $queue, int $failing, string $how, int $rate): void
    {
        $healthy = $failing + 1;
        $this->healthy = "r$healthy.example";
        $this->receivers($queue, $healthy);
        $run = $this->runner($queue, $how);
        $minutes = self::HOURS * 60;
        $event = 0;
        for ($minute = 0; $minute < $minutes; $minute++) {
            $due = self::START + 60 * $minute;
            $this->queue($queue, $due, $healthy, $rate, $event);
            if ($this->time < $due + 60) {
                // Else the run before is still going, and the next starts with the minute after it.
                $this->time = max($this->time, (float) $due);
                $run();
            }
        }
        // What was queued in the last minutes has had no run yet.
        $lost = array_filter($this->owed, static fn (int $at): bool => $at < self::START + 60 * $minutes - self::LATE);
        $late = max([$this->worst, ...array_map(fn (int $at): int => (int) $this->time - $at, array_values($lost))]);

        self::assertSame([], array_keys($lost), 'every event of the healthy receiver arrived');
        self::assertLessThanOrEqual(self::LATE, $late, 'and none waited longer than a run or two');
        for ($i = 1; $i <= $failing; $i++) {
            self::assertGreaterThan($minutes / ($failing + 2), $this->tries["r$i.example"] ?? 0, "receiver $i is still tried, in turn");
        }
    }

    /**
     * Receivers with more than a run can send do not keep the ones that
     * failed from their one try, by the run's time or by its limit; without
     * it, one that is back would never be noticed.
     *
     * @dataProvider shortRuns
     */
    public function testABusyReceiverLeavesTheFailingOnesTheirTurn(int $seconds, int $limit, int $busy): void
    {
        foreach ([2 => 1, 3 => 2] as $receiver => $standing) {
            self::fixture("INSERT INTO 202_delivery_receivers SET channel = 'webhook', receiver_id = $receiver, user_id = 1,
                standing = $standing, tried_at = 5, failing_since = 5, failures = 1");
        }
        $turns = new ReceiverTurns($this->conn, 'webhook', fn (): float => $this->time, $this->time + $seconds, $limit);
        $row = 0;
        $given = [1 => 0, 2 => 0, 3 => 0];
        $rows = $turns->rows([1 => 1, 2 => 1, 3 => 1], static function (int $id, array $after, int $count) use (&$row): array {
            return array_map(static function () use (&$row, $id): array {
                return ['turn_id' => ++$row, 'next_attempt_at' => 1, 'user_id' => 1, 'receiver' => $id];
            }, range(1, $count));
        });
        foreach ($rows as $next) {
            $given[$next['receiver']]++;
            $this->time += 1;
            $turns->tried($next['receiver'] === 1);
        }
        self::assertSame([1 => $busy, 2 => 1, 3 => 1], $given);
        self::assertTrue($turns->leftMore());
    }

    /** A row its own send queued again waits for the next run, and one queued behind it does not. */
    public function testARowIsGivenOnceARun(): void
    {
        $turns = new ReceiverTurns($this->conn, 'webhook', fn (): float => $this->time, $this->time + 10);
        $due = [7 => 1, 8 => 1];
        $given = [];
        $rows = $turns->rows([1 => 1], static function (int $id, array $after, int $count) use (&$due): array {
            $found = [];
            foreach ($due as $turn => $at) {
                if ([$at, $turn] > $after) {
                    $found[] = ['turn_id' => $turn, 'next_attempt_at' => $at, 'user_id' => 1];
                }
            }
            return $found;
        });
        foreach ($rows as $row) {
            $given[] = $row['turn_id'];
            if ($row['turn_id'] === 7) {
                $due = [7 => 5, 8 => 1, 9 => 6];
            }
            $turns->tried(true);
        }
        self::assertSame([7, 8, 9], $given);
    }

    /** @return array<string, array{int, int, int}> */
    public static function shortRuns(): array
    {
        return ['the time runs out' => [10, 1000, 10], 'the limit is reached' => [1000, 6, 4]];
    }

    /**
     * What a run reads is what it sends, not what waits: a receiver with
     * 20,000 rows costs the others' runs nothing.
     *
     * @dataProvider queueNames
     */
    public function testARunReadsWhatIsNextAndNotTheBacklog(string $queue): void
    {
        $this->healthy = 'r2.example';
        $this->receivers($queue, 2);
        $event = 0;
        for ($batch = 0; $batch < 10; $batch++) {
            $this->queue($queue, self::START + $batch, 2, 2000, $event);
        }
        // Due behind all of the other's: read by time alone, they are found last.
        foreach (['202_outbox', '202_notification_pending', '202_destination_deliveries'] as $table) {
            self::fixture("UPDATE $table SET next_attempt_at = " . (self::START + 30) . ' WHERE user_id = 2');
        }
        foreach (['202_outbox', '202_notification_pending', '202_destination_deliveries', '202_conversion_logs'] as $table) {
            self::$db->query('ANALYZE TABLE ' . $table)->free();
        }
        $this->time = self::START + 60;
        $before = $this->rowsRead();
        $this->runner($queue, 'hangs')();

        self::assertSame(10, $this->arrived, 'the run did its work');
        // A webhook run counts what it left for its report, once and in the index.
        self::assertLessThan(3000 + ($queue === 'webhooks' ? 20000 : 0), $this->rowsRead() - $before);
    }

    /**
     * Code deployed before the upgrade has neither the receivers' table nor
     * the index their rows are read by, and sends all the same.
     *
     * @dataProvider olderQueues
     */
    public function testAQueueIsSentBeforeTheUpgrade(string $queue, string $table): void
    {
        $this->healthy = 'r2.example';
        $this->receivers($queue, 2);
        $event = 0;
        $this->queue($queue, self::START, 2, 1, $event);
        $this->time = self::START + 1;
        self::fixture('DROP TABLE 202_delivery_receivers');
        self::fixture("ALTER TABLE $table DROP INDEX receiver_due");
        try {
            $this->runner($queue, 'hangs')();
        } finally {
            self::fixture("ALTER TABLE $table ADD INDEX receiver_due (" . ($queue === 'postbacks'
                ? 'status, pixel_id, destination, next_attempt_at)' : 'status, destination_id, next_attempt_at)'));
            self::fixture(MiscTables::deliveryReceivers()->createStatement);
        }
        self::assertSame(1, $this->arrived);
        self::assertSame(1, $this->tries['r1.example']);
    }

    /** @return array<string, array{string, string}> */
    public static function olderQueues(): array
    {
        return ['postbacks' => ['postbacks', '202_notification_pending'], 'destinations' => ['destinations', '202_destination_deliveries']];
    }

    /** @return array<string, array{string}> */
    public static function queueNames(): array
    {
        return ['webhooks' => ['webhooks'], 'postbacks' => ['postbacks'], 'destinations' => ['destinations']];
    }

    private function rowsRead(): int
    {
        $rows = self::$db->query("SHOW SESSION STATUS LIKE 'Handler_read%'")->fetch_all(MYSQLI_ASSOC);

        return array_sum(array_map(static fn (array $row): int => (int) $row['Value'], $rows));
    }

    private function receivers(string $queue, int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $host = "r$i.example";
            if ($queue === 'webhooks') {
                self::fixture("INSERT INTO 202_ltv_webhooks SET webhook_id = $i, user_id = $i, webhook_url = 'https://$host/in', webhook_secret = 's',
                    subscribed_events = '', status = 'active', created_at = 1, updated_at = 1");
            } elseif ($queue === 'destinations') {
                (new DestinationStore($this->conn, ['stub' => $this->platform()]))
                    ->create($i, 'stub', $host, ['host' => $host], ['key' => 'k'], self::START);
            }
        }
    }

    /** One minute's events of every receiver, each failing one's $rate of them, the healthy one's one. */
    private function queue(string $queue, int $at, int $healthy, int $rate, int &$event): void
    {
        $clicks = $conversions = $rows = [];
        for ($i = 1; $i <= $healthy; $i++) {
            for ($n = 0; $n < ($i === $healthy ? 1 : $rate); $n++) {
                $id = ++$event;
                if ($i === $healthy) {
                    $this->owed[$id] = $at;
                }
                $conversions[] = "($id, $id, 30, $i, 4, 1, $at, 'api', 'tx:$id', 1, 'click_id', 'USD')";
                $clicks[] = "($id, $i, 30, 70, $at)";
                $rows[] = match ($queue) {
                    'webhooks' => "('webhook', $i, $i, 'revenue.recorded', UUID(), '$id', 'pending', $at, $at, $at)",
                    'postbacks' => "($i, $id, $i, 'reached', 'pending', 'https://r$i.example/p?e=$id', $at, $at)",
                    'destinations' => "($i, $i, $id, 'conversion', 'pending', $at, $at)",
                };
            }
        }
        $rows = implode(', ', $rows);
        self::fixture(match ($queue) {
            'webhooks' => "INSERT INTO 202_outbox (channel, endpoint_id, user_id, event_name, message_id, payload, status, next_attempt_at, created_at, updated_at) VALUES $rows",
            'postbacks' => "INSERT INTO 202_notification_pending (user_id, conv_id, pixel_id, kind, status, url, next_attempt_at, created_at) VALUES $rows",
            'destinations' => "INSERT INTO 202_destination_deliveries (user_id, destination_id, conv_id, kind, status, next_attempt_at, created_at) VALUES $rows",
        });
        if ($queue !== 'webhooks') {
            self::fixture('INSERT INTO 202_clicks (click_id, user_id, aff_campaign_id, ppc_account_id, click_time) VALUES ' . implode(', ', $clicks));
            self::fixture('INSERT INTO 202_conversion_logs (conv_id, click_id, campaign_id, user_id, click_payout, click_time, conv_time, source, dedupe_key, payable, match_method, currency)
                VALUES ' . implode(', ', $conversions));
        }
    }

    /** One run as the minutely cron makes it; at volume a tenth of its limit, as the volume is. */
    private function runner(string $queue, string $how): \Closure
    {
        $clock = fn (): float => $this->time;
        $limit = $how === 'hangs' ? 200 : 20;

        return match ($queue) {
            'webhooks' => fn () => (new WebhookDispatcher($this->conn, function (array $delivery) use ($how): array {
                return $this->sent((string) parse_url((string) $delivery['webhook_url'], PHP_URL_HOST), (int) $delivery['payload'], $how, WebhookDispatcher::RUN_SECONDS)
                    ? [true, 200, 'ok'] : [false, $how === 'hangs' ? null : 500, 'no'];
            }, $clock))->run((int) $this->time + WebhookDispatcher::RUN_SECONDS),
            'postbacks' => fn () => (new NotificationOutbox($this->conn, $clock, function (string $url) use ($how): PostbackResult {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

                return $this->sent((string) parse_url($url, PHP_URL_HOST), (int) $query['e'], $how, 10)
                    ? PostbackResult::delivered(200) : PostbackResult::failed('no', $how === 'hangs' ? null : 500);
            }))->sendDue($limit),
            'destinations' => fn () => (new DestinationQueue($this->conn, new DestinationStore($this->conn, ['stub' => $this->platform($how)]),
                static fn (string $ip): bool => false, $clock))->sendDue($limit, DestinationQueue::RUN_SECONDS, (int) $this->time),
        };
    }

    /** An ad platform of the test's own: it takes what every destination does, and sends through sent(). */
    private function platform(string $how = ''): DestinationType
    {
        $platform = $this->createStub(DestinationType::class);
        $platform->method('validate')->willReturnCallback(static fn (array $settings, ?array $credentials): array => [$settings, $credentials]);
        $platform->method('settingKeys')->willReturn(['host']);
        $platform->method('credentialKeys')->willReturn(['key']);
        $platform->method('takesConsent')->willReturn(true);
        $platform->method('configured')->willReturn(true);
        $platform->method('host')->willReturnCallback(static fn (array $settings): string => $settings['host']);
        $platform->method('send')->willReturnCallback(fn (array $settings, array $credentials, ConversionFacts $facts): SendResult =>
            $this->sent($settings['host'], $facts->convId, $how, 15)
                ? new SendResult(true, false, 200, 'ok') : new SendResult(false, true, $how === 'hangs' ? null : 500, 'no'));

        return $platform;
    }

    /** A sender's answer: whether it arrived, with the clock moved by what it took. */
    private function sent(string $host, int $event, string $how, int $timeout): bool
    {
        $this->tries[$host] = ($this->tries[$host] ?? 0) + 1;
        if ($host !== $this->healthy) {
            $this->time += $how === 'hangs' ? $timeout : self::ANSWER;

            return false;
        }
        $this->time += self::ANSWER;
        self::assertArrayHasKey($event, $this->owed, 'an event goes out once');
        $this->worst = max($this->worst, (int) $this->time - $this->owed[$event]);
        unset($this->owed[$event]);
        $this->arrived++;

        return true;
    }
}
