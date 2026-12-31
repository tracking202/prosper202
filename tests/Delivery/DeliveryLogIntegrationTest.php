<?php

declare(strict_types=1);

namespace Tests\Delivery;

use Api\V3\AuthException;
use Api\V3\Controllers\DeliveriesController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Delivery\DeliveryLog;
use Tests\Report\ScratchReportDatabase;

/**
 * One log over the queues: each row in one shape, in the order it was
 * queued, paged without losing or repeating one, the account's own only.
 *
 * @group integration
 */
final class DeliveryLogIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 990810;
    private const OTHER = 990811;
    private const TABLES = ['202_ltv_webhooks', '202_outbox', '202_notification_pending', '202_destination_deliveries', '202_destinations',
        '202_conversion_logs', '202_attribution_exports', '202_users_pref'];

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::clear();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::clear();
    }

    private static function clear(): void
    {
        foreach (self::TABLES as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        }
    }

    public function testThreeQueuesReadAsOneLog(): void
    {
        $webhook = self::webhook();
        self::delivery($webhook, 100, 'failed', ['attempts' => 21, 'last_status_code' => 500, 'last_response_body' => 'api_key=SECRETVALUE nope']);
        $conv = self::conversion();
        self::postback($conv, 101, 'suppressed', ['url' => 'https://user:pw@net.example/pb?key=SECRETVALUE', 'last_error' => 'sent on to https://u:pw@net.example/x/SECRETVALUE?key=SECRETVALUE, not followed']);
        self::postback($conv, 103, 'sent', ['sent_at' => 104, 'destination' => 1]);
        $destination = self::destination();
        self::sent($destination, 102, 'sent', ['conv_id' => $conv, 'sent_at' => 105]);

        $answer = $this->api()->list([]);
        self::assertSame([
            ['postback', 'https://net.example', 'reached', 'delivered', $conv],
            ['destination', 'Store GA4', 'conversion', 'delivered', $conv],
            ['postback', 'https://net.example', 'reached', 'withheld', $conv],
            ['webhook', 'https://hooks.example', 'customer.updated', 'failed', null],
        ], array_map(static fn (array $r): array => [$r['channel'], $r['endpoint'], $r['event'], $r['status'], $r['conversion_id']], $answer['data']));
        self::assertSame([false, false, false, true], array_column($answer['data'], 'can_replay'));
        self::assertSame('sent on to https://net.example not followed', $answer['data'][2]['reason']);
        self::assertNull($answer['next_before']);
        self::assertStringNotContainsString('SECRETVALUE', json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('user:pw', json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame([], $this->api(self::OTHER)->list([])['data'], 'another account sees none of it');
    }

    public function testPagesHoldEachDeliveryOnceThoughMoreArriveMeanwhile(): void
    {
        $webhook = self::webhook();
        $conv = self::conversion();
        $destination = self::destination();
        for ($i = 0; $i < 7; $i++) {
            self::delivery($webhook, 100 + 3 * $i, 'delivered');
            self::postback($conv, 101 + 3 * $i, 'sent', ['destination' => $i]);
        }
        // Older than everything else, so the first pages show none of it.
        self::sent($destination, 50, 'sent', ['conv_id' => $conv]);
        $seen = [];
        $before = null;
        $pages = 0;
        do {
            $answer = $this->api()->list(['limit' => '4'] + ($before === null ? [] : ['before' => $before]));
            foreach ($answer['data'] as $row) {
                $seen[] = $row['channel'] . $row['created_at'];
            }
            $before = $answer['next_before'];
            self::delivery($webhook, 900 + $pages, 'pending');
            self::sent($destination, 900 + $pages, 'pending', ['conv_id' => $conv + 1 + $pages]);
        } while ($before !== null && ++$pages < 20);
        self::assertCount(15, $seen, implode(' ', $seen));
        self::assertCount(15, array_unique($seen));
        $times = array_map(static fn (string $s): int => (int) preg_replace('/\D/', '', $s), $seen);
        $sorted = $times;
        rsort($sorted);
        self::assertSame($sorted, $times);
    }

    public function testAFilterReadsOneChannelOrOneStatus(): void
    {
        $webhook = self::webhook();
        self::delivery($webhook, 100, 'failed');
        self::delivery($webhook, 101, 'delivered');
        self::postback(self::conversion(), 102, 'failed');

        self::assertSame(['postback', 'webhook'], array_column($this->api()->list(['status' => 'failed'])['data'], 'channel'));
        self::assertSame([101, 100], array_column($this->api()->list(['channel' => 'webhook'])['data'], 'created_at'));
        self::assertSame([], $this->api()->list(['channel' => 'webhook', 'status' => 'withheld'])['data']);
        foreach ([['channel' => 'email'], ['status' => 'sent'], ['before' => 'webhook-0'], ['before' => 'webhook-5.webhook-6'], ['page' => '2'], ['limit' => '501']] as $bad) {
            try {
                $this->api()->list($bad);
                self::fail(json_encode($bad) . ' was read');
            } catch (ValidationException $e) {
                self::assertSame([array_key_first($bad)], array_keys($e->getFieldErrors()));
            }
        }
    }

    public function testARoleSeesAndReplaysOnlyItsChannels(): void
    {
        self::assertSame(
            ['webhook', 'slack', 'telegram'],
            DeliveriesController::channelsFor(static fn (string $p): bool => $p === 'access_to_api_integrations')
        );
        self::assertSame(['export'], DeliveriesController::channelsFor(static fn (string $p): bool => $p === 'view_attribution_reports'));
        self::assertSame(['postback', 'destination'], DeliveriesController::channelsFor(
            static fn (string $p): bool => in_array($p, ['access_to_setup_section', 'access_to_campaign_data'], true)));
        self::assertSame(DeliveryLog::CHANNELS, DeliveriesController::channelsFor(static fn (string $p): bool => true));
        self::assertSame([], DeliveriesController::channelsFor(static fn (string $p): bool => $p === 'access_to_setup_section'), 'without campaign data');
        $id = self::postback(self::conversion(), 100, 'failed');
        $webhooksOnly = new DeliveriesController(self::requireScratch(), self::USER, [DeliveryLog::WEBHOOK]);
        self::assertSame([], $webhooksOnly->list([])['data']);
        foreach ([static fn () => $webhooksOnly->list(['channel' => 'postback']), static fn () => $webhooksOnly->replay('postback', $id)] as $act) {
            try {
                $act();
                self::fail('a channel the role may not see was answered');
            } catch (AuthException $e) {
                self::assertSame(403, $e->getCode());
            }
        }
        self::assertSame('failed', self::statusOf('202_notification_pending', 'notification_id', $id));
    }

    public function testAFailedDeliveryIsQueuedAgainUnderItsOwnId(): void
    {
        $webhook = self::webhook();
        $delivery = self::delivery($webhook, 100, 'failed', ['attempts' => 21]);
        $postback = self::postback(self::conversion(), 100, 'failed', ['attempts' => 21]);
        $sent = self::sent(self::destination(), 100, 'failed', ['conv_id' => 5, 'attempts' => 21]);
        $message = self::requireScratch()->query("SELECT message_id FROM 202_outbox WHERE delivery_id = $delivery")->fetch_row()[0];

        foreach ([['webhook', $delivery], ['postback', $postback], ['destination', $sent]] as [$channel, $id]) {
            try {
                $this->api(self::OTHER)->replay($channel, $id);
                self::fail('another account replayed ' . $channel);
            } catch (NotFoundException) {
            }
            self::assertSame(['channel' => $channel, 'delivery_id' => $id, 'status' => 'pending'], $this->api()->replay($channel, $id)['data']);
            $row = (new DeliveryLog(self::requireScratch()))->find(self::USER, $channel, $id);
            self::assertSame('pending', $row['status']);
            self::assertSame(21, $row['max_attempts'] - $row['attempts'], $channel . ': all its tries');
            self::assertLessThanOrEqual(time(), $row['next_attempt_at']);
            try {
                $this->api()->replay($channel, $id);
                self::fail($channel . ' was queued twice');
            } catch (ConflictException $e) {
                self::assertStringContainsString('this one is pending', $e->getMessage());
            }
        }
        self::assertSame($message, self::requireScratch()->query("SELECT message_id FROM 202_outbox WHERE delivery_id = $delivery")->fetch_row()[0]);
    }

    public function testAStoppedWebhooksDeliveryNamesTheReviveFirst(): void
    {
        foreach (['dead', 'disabled'] as $status) {
            $webhook = self::webhook($status);
            $id = self::delivery($webhook, 100, 'failed');
            $first = "its webhook is $status, so nothing is sent to it: revive webhook $webhook ";
            [$row] = $this->api()->list(['channel' => 'webhook'])['data'];
            self::assertFalse($row['can_replay'], 'a button that is refused is not offered');
            self::assertStringStartsWith($first, (string) $row['replay_note']);
            try {
                $this->api()->replay('webhook', $id);
                self::fail('a stopped webhook was sent to');
            } catch (ConflictException $e) {
                self::assertStringContainsString($first, $e->getMessage());
            }
            self::assertSame('failed', self::statusOf('202_outbox', 'delivery_id', $id));
        }
        self::delivery(self::webhook(), 101, 'failed');
        self::assertSame([true, null], array_values(array_intersect_key(
            $this->api()->list(['channel' => 'webhook'])['data'][0], ['can_replay' => 1, 'replay_note' => 1])));
    }

    public function testAPostbackOfADeletedConversionIsNotSentAgain(): void
    {
        $conv = self::conversion();
        $id = self::postback($conv, 100, 'failed');
        self::assertTrue($this->api()->list([])['data'][0]['can_replay']);
        self::q("UPDATE 202_conversion_logs SET deleted = 1 WHERE conv_id = $conv");

        $row = $this->api()->list([])['data'][0];
        self::assertSame([false, null], [$row['can_replay'], $row['replay_note']]);
        try {
            $this->api()->replay('postback', $id);
            self::fail('a deleted sale was announced again');
        } catch (ConflictException $e) {
            self::assertStringContainsString('conversion', $e->getMessage());
            self::assertStringContainsString('deleted', $e->getMessage());
        }
        self::assertSame('failed', self::statusOf('202_notification_pending', 'notification_id', $id));
    }

    /** A Slack notice and an export's file, in the shape of the others: a host, a name, and nothing of either's secret or text. */
    public function testSlackNoticesAndExportsReadAsTheOthersDo(): void
    {
        self::row('202_users_pref', ['user_id' => self::USER, 'user_slack_incoming_webhook' => ' https://hooks.slack.com/services/T0/SECRETVALUE ']);
        self::row('202_attribution_exports', ['user_id' => self::USER, 'model_id' => 1, 'group_by' => 'campaign', 'range_start' => 1, 'range_end' => 2,
            'status' => 'completed', 'webhook_url' => 'https://bi.example/in?key=SECRETVALUE', 'webhook_secret' => 'SECRETVALUE-SECRETVALUE',
            'queued_at' => 1, 'created_at' => 1, 'updated_at' => 1]);
        $export = (int) self::requireScratch()->insert_id;
        self::delivery(self::USER, 100, 'failed', ['channel' => 'slack', 'event_name' => 'failed_login', 'payload' => 'SECRETVALUE', 'attempts' => 21, 'first_failed_at' => 101]);
        self::delivery($export, 102, 'delivered', ['channel' => 'export', 'event_name' => 'attribution.export.completed', 'payload' => '']);
        // Another account's export named by this account's row reads as none.
        self::delivery($export, 103, 'delivered', ['channel' => 'export', 'user_id' => self::OTHER]);

        $rows = $this->api()->list([])['data'];
        self::assertSame([
            ['export', $export, 'https://bi.example', 'attribution.export.completed', 'delivered', null],
            ['slack', self::USER, 'https://hooks.slack.com', 'failed_login', 'failed', 101],
        ], array_map(static fn (array $r): array => [$r['channel'], $r['endpoint_id'], $r['endpoint'], $r['event'], $r['status'], $r['first_failed_at']], $rows));
        self::assertStringNotContainsString('SECRETVALUE', json_encode($rows, JSON_THROW_ON_ERROR));
        self::assertNull($this->api(self::OTHER)->list([])['data'][0]['endpoint']);
        self::assertSame([$export], array_column($this->api()->list(['channel' => 'export', 'endpoint_id' => (string) $export])['data'], 'endpoint_id'));
        try {
            $this->api()->list(['channel' => 'slack', 'endpoint_id' => (string) self::USER]);
            $refused = [];
        } catch (ValidationException $e) {
            $refused = array_keys($e->getFieldErrors());
        }
        self::assertSame(['endpoint_id'], $refused);
    }

    /** A page costs what it shows, not what the account or the install has sent. */
    public function testAPageReadsOnlyWhatItShows(): void
    {
        $webhook = self::webhook();
        $conv = self::conversion();
        $destination = self::destination();
        for ($i = 0; $i < 60; $i++) {
            self::delivery($webhook, 100 + $i, 'delivered');
            self::delivery(self::USER, 100 + $i, 'delivered', ['channel' => 'slack']);
            self::delivery(self::USER, 100 + $i, 'delivered', ['channel' => 'telegram']);
            self::delivery(1 + $i, 100 + $i, 'delivered', ['channel' => 'export']);
            self::postback($conv, 100 + $i, 'sent', ['destination' => $i]);
            self::sent($destination, 100 + $i, 'sent', ['conv_id' => $conv + $i]);
            // What failed for others must not be read to find this account's.
            self::delivery($webhook + 1, 100 + $i, 'failed', ['user_id' => self::OTHER]);
            self::delivery(self::OTHER, 100 + $i, 'failed', ['user_id' => self::OTHER, 'channel' => 'slack']);
            self::delivery(self::OTHER, 100 + $i, 'failed', ['user_id' => self::OTHER, 'channel' => 'telegram']);
            self::delivery(100 + $i, 100 + $i, 'failed', ['user_id' => self::OTHER, 'channel' => 'export']);
            self::postback($conv + 1 + $i, 100 + $i, 'failed', ['user_id' => self::OTHER]);
            self::sent($destination + 1, 100 + $i, 'failed', ['conv_id' => $conv + $i, 'user_id' => self::OTHER]);
        }
        foreach (['202_outbox', '202_notification_pending', '202_destination_deliveries'] as $table) {
            self::requireScratch()->query("ANALYZE TABLE $table");
        }
        $reads = static fn (): int => (int) array_sum(array_column(self::requireScratch()
            ->query("SHOW SESSION STATUS LIKE 'Handler_read%'")->fetch_all(MYSQLI_ASSOC), 'Value'));
        foreach (DeliveryLog::CHANNELS as $channel) {
            foreach ([null, 'delivered', 'failed'] as $status) {
                // Once unmeasured: the first use of a table reads its statistics, which counts too.
                (new DeliveryLog(self::requireScratch()))->page(self::USER, [$channel], $status, 4);
                $before = $reads();
                $page = (new DeliveryLog(self::requireScratch()))->page(self::USER, [$channel], $status, 4);
                self::assertCount($status === 'failed' ? 0 : 4, $page['rows']);
                self::assertLessThan(30, $reads() - $before, $channel . ' ' . ($status ?? 'every status'));
            }
        }
    }

    private function api(int $user = self::USER): DeliveriesController
    {
        return new DeliveriesController(self::requireScratch(), $user, DeliveryLog::CHANNELS);
    }

    private static function webhook(string $status = 'active'): int
    {
        self::row('202_ltv_webhooks', ['user_id' => self::USER, 'webhook_url' => 'https://hooks.example/p202?key=SECRETVALUE',
            'webhook_secret' => 'whsec_a', 'subscribed_events' => '', 'status' => $status, 'created_at' => 1, 'updated_at' => 1]);

        return (int) self::requireScratch()->insert_id;
    }

    /** @param array<string, mixed> $more */
    private static function delivery(int $webhook, int $at, string $status, array $more = []): int
    {
        self::row('202_outbox', $more + ['channel' => 'webhook', 'endpoint_id' => $webhook, 'user_id' => self::USER, 'event_name' => 'customer.updated',
            'message_id' => bin2hex(random_bytes(12)), 'payload' => '{}', 'status' => $status, 'next_attempt_at' => $at, 'created_at' => $at, 'updated_at' => $at]);

        return (int) self::requireScratch()->insert_id;
    }

    private static function conversion(): int
    {
        self::row('202_conversion_logs', ['user_id' => self::USER, 'click_id' => 99081001, 'click_payout' => '5', 'conv_time' => 90, 'click_time' => 80,
            'transaction_id' => 'T1', 'campaign_id' => 1, 'dedupe_key' => bin2hex(random_bytes(8)), 'time_difference' => '', 'ip' => '', 'pixel_type' => 0, 'user_agent' => '', 'deleted' => 0]);

        return (int) self::requireScratch()->insert_id;
    }

    /** @param array<string, mixed> $more */
    private static function postback(int $conv, int $at, string $status, array $more = []): int
    {
        self::row('202_notification_pending', $more + ['user_id' => self::USER, 'conv_id' => $conv, 'pixel_id' => 7, 'destination' => 0, 'kind' => 'reached',
            'status' => $status, 'url' => 'https://net.example/pb?key=SECRETVALUE', 'next_attempt_at' => $at, 'created_at' => $at]);

        return (int) self::requireScratch()->insert_id;
    }

    private static function destination(): int
    {
        self::row('202_destinations', ['user_id' => self::USER, 'type' => 'ga4', 'name' => 'Store GA4', 'enabled' => 1, 'settings' => '{}',
            'credentials' => '', 'created_at' => 1, 'updated_at' => 1]);

        return (int) self::requireScratch()->insert_id;
    }

    /** @param array<string, mixed> $more */
    private static function sent(int $destination, int $at, string $status, array $more = []): int
    {
        self::row('202_destination_deliveries', $more + ['user_id' => self::USER, 'destination_id' => $destination, 'kind' => 'conversion',
            'status' => $status, 'next_attempt_at' => $at, 'created_at' => $at]);

        return (int) self::requireScratch()->insert_id;
    }

    private static function statusOf(string $table, string $key, int $id): string
    {
        return (string) self::requireScratch()->query("SELECT status FROM $table WHERE $key = $id")->fetch_row()[0];
    }
}
