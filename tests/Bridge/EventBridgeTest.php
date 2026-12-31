<?php

declare(strict_types=1);

namespace Tests\Bridge;

use PHPUnit\Framework\TestCase;
use Prosper202\Bridge\EventBridge;
use Prosper202\Bridge\PaidConfirmation;
use Prosper202\Database\Connection;
use Prosper202\Ltv\MysqlEngagementRepository;
use Tests\Support\FakeMysqliConnection;

/**
 * The generic bridge emitter (E.2/E.4): versioned envelope shape,
 * fire-and-forget error swallowing, and the fail-closed remote-config gate
 * for optional events.
 */
final class EventBridgeTest extends TestCase
{
    /** @dataProvider paidConfirmationProbeErrors */
    public function testPaidConfirmationOnlyToleratesAnEarlierSchema(int $errno, string $message, bool $retry): void
    {
        $fixture = new FakeMysqliConnection();
        $db = new class ($fixture, $errno, $message) extends \mysqli {
            public function __construct(private FakeMysqliConnection $fixture, private int $errnoToThrow, private string $errorToThrow)
            {
            }

            public function prepare(string $query): \mysqli_stmt|false
            {
                if (str_contains($query, 'SELECT maxx_paid_confirmed')) {
                    throw new \mysqli_sql_exception($this->errorToThrow, $this->errnoToThrow);
                }

                return $this->fixture->prepare($query);
            }
        };
        $fixture->whenQueryContainsReturnRows('SELECT lpo_bridge_config', [
            ['lpo_bridge_config' => json_encode(['webhook_id' => 7, 'config' => [
                'hook_url' => 'https://maxx.example.test/hooks',
                'enabled_events' => [PaidConfirmation::EVENT],
                'paid_confirmation_v1' => true,
            ]], JSON_THROW_ON_ERROR)],
        ]);
        $fixture->whenQueryContainsReturnRows('SELECT webhook_id, webhook_url', [
            ['webhook_id' => 7, 'webhook_url' => 'https://maxx.example.test/hooks'],
        ]);

        if ($retry) {
            $this->expectException(\mysqli_sql_exception::class);
            $this->expectExceptionCode($errno);
        }
        self::assertFalse(PaidConfirmation::acceptsNewSale(new Connection($db), 9));
    }

    /** @return iterable<string, array{int, string, bool}> */
    public static function paidConfirmationProbeErrors(): iterable
    {
        yield 'deadlock' => [1213, 'fixture deadlock message', true];
        yield 'lock timeout' => [1205, 'fixture timeout message', true];
        yield 'missing ledger column' => [1054, "Unknown column 'maxx_paid_confirmed' in field list", false];
    }

    public function testOnlyScopedShopifyPaymentsWaitForAConfirmedRefundLedgerWrite(): void
    {
        foreach ([false, true] as $confirmation) {
            $db = new FakeMysqliConnection();
            $lookup = $confirmation ? 'FROM 202_provider_receipt_claims' : 'FROM 202_conversion_logs';
            $db->whenQueryContainsReturnRows($lookup, [['owned' => 1]]);
            $db->whenQueryContainsReturnRows('FROM 202_shopify_pending_refunds', [[
                'refund_id' => '88', 'order_id' => '123', 'occurred_at' => 1,
                'transactions' => json_encode([
                    ['id' => '91', 'status' => 'pending', 'amount' => '12.00', 'currency' => 'USD'],
                    ['id' => '92', 'status' => 'pending', 'amount' => '47.00', 'currency' => 'USD'],
                ], JSON_THROW_ON_ERROR),
            ]]);
            $db->whenQueryContainsReturnRows('FROM 202_shopify_refund_transactions', [[
                'transaction_id' => '91', 'status' => 'success', 'amount' => '12.00', 'currency' => 'USD',
            ]]);
            self::assertTrue(PaidConfirmation::awaitsShopifySettlement(new Connection($db), 7, 8, 9, '123', $confirmation));
            self::assertSame($confirmation ? [7, hash('sha256', '123'), 8, 9] : [7, 8, 9, '123'],
                $db->statementsContaining($lookup)[0]->boundValues);
            foreach (['FROM 202_shopify_pending_refunds', 'FROM 202_shopify_refund_transactions'] as $table) {
                $read = $db->statementsContaining($table)[0];
                self::assertSame([7, '123'], $read->boundValues);
                self::assertStringContainsString('LOCK IN SHARE MODE', $read->sql);
            }
        }

        $other = new FakeMysqliConnection();
        self::assertFalse(PaidConfirmation::awaitsShopifySettlement(new Connection($other), 7, 8, 9, '123', true));
        self::assertSame([], $other->statementsContaining('FROM 202_shopify_pending_refunds'));
    }

    public function testAnOpenShopifyRefundWithNoSuccessfulPaymentReturnDoesNotDefer(): void
    {
        $db = new FakeMysqliConnection();
        $db->whenQueryContainsReturnRows('FROM 202_conversion_logs', [['owned' => 1]]);
        $db->whenQueryContainsReturnRows('FROM 202_shopify_pending_refunds', [[
            'refund_id' => '88', 'order_id' => '123', 'occurred_at' => 1,
            'transactions' => json_encode([
                ['id' => '91', 'status' => 'pending', 'amount' => '12.00', 'currency' => 'USD'],
                ['id' => '92', 'status' => 'pending', 'amount' => '47.00', 'currency' => 'USD'],
            ], JSON_THROW_ON_ERROR),
        ]]);
        $db->whenQueryContainsReturnRows('FROM 202_shopify_refund_transactions', [[
            'transaction_id' => '91', 'status' => 'failure', 'amount' => '12.00', 'currency' => 'USD',
        ]]);
        self::assertFalse(PaidConfirmation::awaitsShopifySettlement(new Connection($db), 7, 8, 9, '123', false));
    }

    public function testEmitWrapsPayloadInVersionedEnvelope(): void
    {
        $write = new FakeMysqliConnection();
        $read = new FakeMysqliConnection();
        $read->whenQueryContainsReturnRows('FROM 202_users WHERE', [['install_hash' => 'hash-1234']]);
        $write->whenQueryContainsAffectedRows('INSERT INTO 202_outbox', 1);
        $write->whenQueryContainsReturnRows('FROM 202_ltv_webhooks', [['webhook_id' => 5, 'status' => 'active']]);

        EventBridge::emit(new Connection($write, $read), 9, 'conversion.recorded', ['click_id' => 77, 'payout' => 1.5]);

        $inserts = $write->statementsContaining('INSERT INTO 202_outbox');
        self::assertCount(1, $inserts);
        self::assertSame(5, $inserts[0]->boundValues[1], 'queued against the subscribed webhook');
        self::assertSame(9, $inserts[0]->boundValues[2]);
        self::assertSame('conversion.recorded', $inserts[0]->boundValues[3]);

        $body = (string) $inserts[0]->boundValues[5];
        $wire = json_decode($body, true);
        self::assertSame('conversion.recorded', $wire['event'], 'wire body keeps the dispatcher contract {event, occurred_at, data}');
        self::assertIsInt($wire['occurred_at']);
        // The Standard Webhooks envelope around the same data (NRS0).
        self::assertSame('conversion.recorded.v1', $wire['type']);
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $wire['occurred_at']), $wire['timestamp']);
        self::assertMatchesRegularExpression('/^msg_[0-9a-f]{32}$/D', $wire['id'], 'the webhook-id every attempt sends');

        $envelope = $wire['data'];
        self::assertSame(EventBridge::BRIDGE_VERSION, $envelope['bridge_version']);
        self::assertSame('hash-1234', $envelope['install']['install_hash']);
        self::assertSame(9, $envelope['install']['user_id']);
        self::assertIsString($envelope['install']['p202_version']);
        self::assertSame(['click_id' => 77, 'payout' => 1.5], $envelope['payload']);
        self::assertStringContainsString('"ext":{}', $body, 'ext must encode as a JSON object even when empty');
    }

    public function testEmitCarriesExtBagWhenProvided(): void
    {
        $write = new FakeMysqliConnection();
        $read = new FakeMysqliConnection();
        $write->whenQueryContainsAffectedRows('INSERT INTO 202_outbox', 1);
        $write->whenQueryContainsReturnRows('FROM 202_ltv_webhooks', [['webhook_id' => 5, 'status' => 'active']]);

        EventBridge::emit(new Connection($write, $read), 9, 'conversion.recorded', ['a' => 1], ['trace_id' => 'abc']);

        $inserts = $write->statementsContaining('INSERT INTO 202_outbox');
        $wire = json_decode((string) $inserts[0]->boundValues[5], true);
        self::assertSame(['trace_id' => 'abc'], $wire['data']['ext']);
    }

    public function testEmitIsNoOpWithoutSubscribers(): void
    {
        $write = new FakeMysqliConnection();
        $read = new FakeMysqliConnection(); // subscriber lookup matches no rows

        EventBridge::emit(new Connection($write, $read), 9, 'conversion.recorded', ['a' => 1]);

        self::assertSame([], $write->statementsContaining('INSERT INTO 202_outbox'));
    }

    public function testEmitSwallowsRepositoryFailures(): void
    {
        $write = new FakeMysqliConnection();
        $read = new FakeMysqliConnection();
        $write->whenQueryContainsExecuteReturns('FROM 202_ltv_webhooks', false); // subscriber lookup fails hard

        EventBridge::emit(new Connection($write, $read), 9, 'conversion.recorded', ['a' => 1]);

        self::assertSame([], $write->statementsContaining('INSERT INTO 202_outbox'), 'no delivery may be queued after a failure');
        $this->addToAssertionCount(1); // reaching here proves the Throwable was swallowed
    }

    public function testEmitSwallowsMalformedEventNames(): void
    {
        $write = new FakeMysqliConnection();

        EventBridge::emit(new Connection($write, new FakeMysqliConnection()), 9, 'NOT A SLUG', ['a' => 1]);

        self::assertSame([], $write->statementsContaining('INSERT INTO 202_outbox'));
        $this->addToAssertionCount(1);
    }

    // --- the remote-config gate for optional events (E.4) ---

    private function gate(?string $storedConfig): bool
    {
        $read = new FakeMysqliConnection();
        if ($storedConfig !== null) {
            $read->whenQueryContainsReturnRows('lpo_bridge_config', [['lpo_bridge_config' => $storedConfig]]);
        }

        return EventBridge::isEventEnabled(new Connection(new FakeMysqliConnection(), $read), 7, 'engagement.recorded');
    }

    public function testGateIsClosedByDefault(): void
    {
        self::assertFalse($this->gate(null), 'unpaired install: no pref row');
        self::assertFalse($this->gate(''), 'paired but no config pulled yet');
        self::assertFalse($this->gate('{"webhook_id":3}'), 'state without an applied config');
    }

    public function testGateFailsClosedOnMalformedConfig(): void
    {
        self::assertFalse($this->gate('{broken'));
        self::assertFalse($this->gate('{"config":{"enabled_events":"*"}}'), 'enabled_events must be a list, not a string');
    }

    public function testGateOpensOnExplicitNameOrWildcard(): void
    {
        self::assertTrue($this->gate('{"webhook_id":3,"config":{"enabled_events":["engagement.recorded"]}}'));
        self::assertTrue($this->gate('{"webhook_id":3,"config":{"enabled_events":["*"]}}'));
        self::assertFalse($this->gate('{"webhook_id":3,"config":{"enabled_events":["conversion.recorded"]}}'), 'a list lacking the event keeps it off');
    }

    public function testGateFailsClosedWhenPrefReadFails(): void
    {
        $read = new FakeMysqliConnection();
        $read->whenQueryContainsExecuteReturns('lpo_bridge_config', false);

        self::assertFalse(EventBridge::isEventEnabled(new Connection(new FakeMysqliConnection(), $read), 7, 'engagement.recorded'));
    }

    public function testRecordEventEmitsOnlyWhenRemoteConfigEnablesIt(): void
    {
        // Gate closed (no bridge config): the engagement write succeeds and
        // nothing is queued.
        $write = new FakeMysqliConnection();
        $repo = new MysqlEngagementRepository(new Connection($write, new FakeMysqliConnection()));
        $repo->recordEvent(7, 501, 'pricing_viewed');
        self::assertCount(1, $write->statementsContaining('INSERT INTO 202_engagement_events'));
        self::assertSame([], $write->statementsContaining('INSERT INTO 202_outbox'));

        // Gate open via remote config: one delivery, with the engagement
        // identifiers in the envelope payload.
        $write = new FakeMysqliConnection();
        $read = new FakeMysqliConnection();
        $read->whenQueryContainsReturnRows('lpo_bridge_config', [
            ['lpo_bridge_config' => '{"webhook_id":3,"config":{"enabled_events":["engagement.recorded"]}}'],
        ]);
        $write->whenQueryContainsAffectedRows('INSERT INTO 202_outbox', 1);
        $write->whenQueryContainsReturnRows('FROM 202_ltv_webhooks', [['webhook_id' => 3, 'status' => 'active']]);
        $repo = new MysqlEngagementRepository(new Connection($write, $read));
        $eventId = $repo->recordEvent(7, 501, 'pricing_viewed', 'api', 88, 1700000000, 12.5);

        $inserts = $write->statementsContaining('INSERT INTO 202_outbox');
        self::assertCount(1, $inserts);
        $wire = json_decode((string) $inserts[0]->boundValues[5], true);
        self::assertSame('engagement.recorded', $wire['event']);
        $payload = $wire['data']['payload'];
        self::assertSame($eventId, $payload['engagement_id'], 'the payload carries the id recordEvent returned');
        self::assertSame(501, $payload['customer_id']);
        self::assertSame('pricing_viewed', $payload['event_name']);
        self::assertSame('api', $payload['source']);
        self::assertSame(88, $payload['click_id']);
        self::assertSame(12.5, $payload['event_value']);
        self::assertSame(1700000000, $payload['occurred_at']);
    }
}
