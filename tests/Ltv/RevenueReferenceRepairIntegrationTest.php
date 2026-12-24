<?php

declare(strict_types=1);

namespace Tests\Ltv;

use Api\V3\Controllers\LtvController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Ltv\MysqlCustomerCrmRepository;
use Prosper202\Ltv\MysqlCustomerFieldRepository;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Ltv\MysqlWebhookRepository;

/**
 * Filling the transaction_id or external_ref a ledger event lacks: only the
 * empty reference changes, once, on the event the caller described, and
 * nothing that counts money, credits a click or notifies anyone moves.
 *
 * @group integration
 */
final class RevenueReferenceRepairIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const int USER = 990601;
    private const int OTHER = 990602;
    private const int PAID_AT = 1764000000;

    private const array TABLES = [
        '202_revenue_reference_repairs', '202_revenue_line_items', '202_revenue_events', '202_revenue_receipts',
        '202_subscriptions', '202_customer_aliases', '202_customers', '202_ltv_webhook_deliveries', '202_ltv_webhooks',
        '202_conversion_logs', '202_users_pref', '202_users',
    ];

    public static function setUpBeforeClass(): void
    {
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
        foreach ([self::USER, self::OTHER] as $user) {
            self::user($user);
            self::q("INSERT INTO 202_users_pref SET user_id = $user, user_account_currency = 'USD'");
        }
        (new MysqlWebhookRepository(new Connection(self::$db)))->create(self::USER, 'https://hooks.example/all', ['*']);
    }

    private static function cleanUp(): void
    {
        foreach (self::TABLES as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        }
    }

    private static function api(int $user = self::USER): LtvController
    {
        return new LtvController(self::requireScratch(), $user);
    }

    private static function customer(string $ref, int $user = self::USER): int
    {
        return (int) self::api($user)->upsertCustomer(['customer_ref' => $ref])['data']['customer_id'];
    }

    /** @param array<string, mixed> $more */
    private static function revenue(int $customer, string $type, string $amount, array $more = [], int $user = self::USER): int
    {
        return (int) self::api($user)->recordRevenue([
            'customer_id' => $customer, 'event_type' => $type, 'amount' => $amount, 'currency' => 'USD',
            'occurred_at' => self::PAID_AT, ...$more,
        ])['data']['event_id'];
    }

    /**
     * The body that describes the event as stored.
     *
     * @param array<string, mixed> $change
     * @return array<string, mixed>
     */
    private static function body(int $event, array $change): array
    {
        $row = self::api()->revenueReferences($event)['data']['event'];

        return array_filter([
            'customer_id' => $row['customer_id'], 'idempotency_key' => $row['idempotency_key'],
            'event_type' => $row['event_type'], 'amount' => $row['amount'], 'currency' => $row['currency'],
            'occurred_at' => $row['occurred_at'], 'reason' => 'The portal sent the invoice without its payment id', ...$change,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $change
     * @return array<string, mixed>
     */
    private static function fill(int $event, array $change, bool $dryRun = false): array
    {
        return self::api()->fillReferences($event, self::body($event, $change), $dryRun)['data'];
    }

    /**
     * Everything the repair must leave alone.
     *
     * @return array<string, mixed>
     */
    private static function everythingElse(): array
    {
        $rows = static function (string $sql): array {
            $found = self::$db->query($sql);
            self::assertInstanceOf(\mysqli_result::class, $found, self::$db->error);

            return $found->fetch_all(MYSQLI_ASSOC);
        };
        $u = self::USER;

        return [
            'events' => $rows("SELECT event_id, customer_id, event_type, amount, currency, occurred_at, source, conv_id,
                subscription_id, click_id, idempotency_key, created_at FROM 202_revenue_events WHERE user_id = $u ORDER BY event_id"),
            'customers' => $rows("SELECT customer_id, order_count, total_revenue, refunded_amount, mrr, active_subscription_count,
                first_click_id, first_seen_time, last_activity_time FROM 202_customers WHERE user_id = $u ORDER BY customer_id"),
            'subscriptions' => $rows("SELECT * FROM 202_subscriptions WHERE user_id = $u"),
            'conversions' => $rows("SELECT * FROM 202_conversion_logs WHERE user_id = $u"),
            'deliveries' => $rows("SELECT * FROM 202_ltv_webhook_deliveries WHERE user_id = $u ORDER BY delivery_id"),
            'summary' => self::api()->summary([]), 'mrr' => self::api()->mrr(), 'cohorts' => self::api()->cohorts([]),
            'campaigns' => self::api()->breakdown(['by' => 'campaign']),
        ];
    }

    private static function rowsIn(string $table): int
    {
        return (int) self::$db->query("SELECT COUNT(*) FROM $table WHERE user_id = " . self::USER)->fetch_row()[0];
    }

    /** @param class-string<\Throwable> $class */
    private function refused(string $class, string $says, callable $call): void
    {
        $before = [self::everythingElse(), self::references(), self::rowsIn('202_revenue_reference_repairs')];
        try {
            $call();
        } catch (\Throwable $e) {
            self::assertInstanceOf($class, $e, $e::class . ': ' . $e->getMessage());
            $all = $e->getMessage() . ($e instanceof ValidationException ? ' ' . json_encode($e->getFieldErrors()) : '');
            self::assertStringContainsString($says, $all);
            self::assertSame(
                $before,
                [self::everythingElse(), self::references(), self::rowsIn('202_revenue_reference_repairs')],
                'a refused repair wrote something'
            );

            return;
        }
        self::fail("not refused: $says");
    }

    /** @return list<array<int, mixed>> */
    private static function references(): array
    {
        return self::$db->query('SELECT event_id, transaction_id, external_ref FROM 202_revenue_events WHERE user_id IN ('
            . self::USER . ', ' . self::OTHER . ') ORDER BY event_id')->fetch_all();
    }

    public function testARepairFillsTheReferenceOnceAndNothingElseMoves(): void
    {
        $customer = self::customer('buyer');
        self::api()->upsertSubscription(['external_sub_id' => 'SUB-1', 'customer_id' => $customer, 'amount' => 30]);
        $event = self::revenue($customer, 'purchase', '49.95', ['idempotency_key' => 'INV-1001']);
        self::revenue($customer, 'refund', '9.95', ['idempotency_key' => 'REF-1', 'external_ref' => 'other']);
        self::assertGreaterThan(0, self::rowsIn('202_ltv_webhook_deliveries'), 'the webhook hears of revenue');
        self::q('UPDATE 202_customers SET updated_at = 5 WHERE customer_id = ' . $customer);
        $before = self::everythingElse();

        $body = self::body($event, ['transaction_id' => 'pi_77', 'external_ref' => 'INV-1001']);
        $first = self::api()->fillReferences($event, $body, false)['data'];
        self::assertSame('filled', $first['status']);
        self::assertSame(['transaction_id' => 'pi_77', 'external_ref' => 'INV-1001'], $first['filled']);
        self::assertSame(['pi_77', 'INV-1001', []], [
            $first['event']['transaction_id'], $first['event']['external_ref'], $first['event']['missing'],
        ]);
        self::assertGreaterThan(5, (int) self::$db->query("SELECT updated_at FROM 202_customers WHERE customer_id = $customer")
            ->fetch_row()[0], 'a client syncing by updated_at sees the event again');
        self::q('UPDATE 202_customers SET updated_at = 5 WHERE customer_id = ' . $customer);

        $second = self::api()->fillReferences($event, $body, false)['data'];
        self::assertSame(['unchanged', [], null], [$second['status'], $second['filled'], $second['repair_id']]);
        self::assertSame(1, self::rowsIn('202_revenue_reference_repairs'), 'the second call recorded nothing');
        self::assertSame('5', (string) self::$db->query("SELECT updated_at FROM 202_customers WHERE customer_id = $customer")->fetch_row()[0]);

        self::assertSame($before, self::everythingElse());
        // The totals are the ledger's own, so the hourly rebuild gives them again.
        $conn = new Connection(self::$db);
        $customers = new MysqlCustomerRepository($conn);
        (new MysqlCustomerCrmRepository($conn, $customers, new MysqlCustomerFieldRepository($conn)))
            ->reconcileCustomer(self::USER, $customer, time());
        self::assertSame($before['customers'], self::everythingElse()['customers']);

        $repairs = self::api()->revenueReferences($event)['data']['repairs'];
        self::assertCount(1, $repairs);
        self::assertSame(['pi_77', 'INV-1001', 'The portal sent the invoice without its payment id'], [
            $repairs[0]['transaction_id'], $repairs[0]['external_ref'], $repairs[0]['reason'],
        ]);
        self::assertEquals([
            'customer_id' => $customer, 'idempotency_key' => 'INV-1001', 'event_type' => 'purchase', 'amount' => 49.95,
            'currency' => 'USD', 'occurred_at' => self::PAID_AT,
        ], $repairs[0]['verified']);
    }

    public function testADryRunRunsTheSameChecksAndWritesNothing(): void
    {
        $event = self::revenue(self::customer('buyer'), 'purchase', '10', ['idempotency_key' => 'INV-1']);
        $before = [self::everythingElse(), self::references()];
        $plan = self::fill($event, ['transaction_id' => 'pi_1'], true);
        self::assertSame([true, 'would_fill', ['transaction_id' => 'pi_1'], null, null], [
            $plan['dry_run'], $plan['status'], $plan['filled'], $plan['repair_id'], $plan['event']['transaction_id'],
        ]);
        self::assertSame($before, [self::everythingElse(), self::references()]);
        self::assertSame(0, self::rowsIn('202_revenue_reference_repairs'));
        $this->refused(ConflictException::class, 'idempotency_key differs', fn () => self::fill($event, ['transaction_id' => 'pi_1', 'idempotency_key' => 'INV-2'], true));
    }

    /** The customer, the invoice, and each other value the caller read: any change since stops it. */
    public function testAnEventThatIsNotTheOneDescribedIsRefused(): void
    {
        $customer = self::customer('buyer');
        $event = self::revenue($customer, 'purchase', '10', ['idempotency_key' => 'INV-1']);
        foreach ([
            'customer_id' => self::customer('someone-else'), 'idempotency_key' => 'INV-2', 'event_type' => 'one_time',
            'amount' => 10.00001, 'currency' => 'EUR', 'occurred_at' => self::PAID_AT + 1,
        ] as $field => $wrong) {
            $this->refused(ConflictException::class, "$field differs", fn () => self::fill($event, ['transaction_id' => 'pi_1', $field => $wrong]));
        }
        // An event with an invoice is not described by leaving the invoice out.
        $this->refused(ConflictException::class, 'idempotency_key differs', fn () => self::fill($event, ['transaction_id' => 'pi_1', 'idempotency_key' => null]));
        // The customer merged away since it was read: the event is the other customer's now.
        $body = self::body($event, ['transaction_id' => 'pi_1']);
        self::api()->mergeCustomer(self::customer('kept'), ['source_customer_id' => $customer]);
        $this->refused(ConflictException::class, 'customer_id differs', fn () => self::api()->fillReferences($event, $body, false));
    }

    public function testAConflictingReferenceIsRefused(): void
    {
        $customer = self::customer('buyer');
        $event = self::revenue($customer, 'purchase', '10', ['idempotency_key' => 'INV-1']);
        self::fill($event, ['transaction_id' => 'pi_1']);
        $this->refused(ConflictException::class, 'already has transaction_id "pi_1"', fn () => self::fill($event, ['transaction_id' => 'pi_2']));
        // One reference in conflict stops the other, empty one too.
        $this->refused(ConflictException::class, 'already has transaction_id "pi_1"', fn () => self::fill($event, ['transaction_id' => 'PI_1', 'external_ref' => 'order 1']));

        $second = self::revenue($customer, 'purchase', '10', ['idempotency_key' => 'INV-2']);
        $this->refused(ConflictException::class, "already names revenue event $event", fn () => self::fill($second, ['transaction_id' => 'pi_1']));
        $this->refused(ConflictException::class, "already names revenue event $event", fn () => self::fill($second, ['transaction_id' => 'INV-1']));
        // Another account's payment id is not this account's.
        self::revenue(self::customer('theirs', self::OTHER), 'purchase', '10', ['transaction_id' => 'pi_9'], self::OTHER);
        self::assertSame('filled', self::fill($second, ['transaction_id' => 'pi_9'])['status']);

        self::api()->upsertSubscription(['external_sub_id' => 'SUB-1', 'customer_id' => $customer, 'amount' => 30]);
        $renewal = (int) self::api()->subscriptionEvent('SUB-1', ['event_type' => 'renewal', 'idempotency_key' => 'in_5'])['data']['eventId'];
        $third = self::revenue($customer, 'purchase', '30', ['idempotency_key' => 'INV-3']);
        $this->refused(ConflictException::class, "already names revenue event $renewal", fn () => self::fill($third, ['transaction_id' => 'in_5']));
    }

    public function testMoneySentBackNamesThePaymentItCameFrom(): void
    {
        $customer = self::customer('buyer');
        $sale = self::revenue($customer, 'purchase', '10', ['idempotency_key' => 'INV-1']);
        $refund = self::revenue($customer, 'refund', '6', ['idempotency_key' => 'REF-1', 'transaction_id' => 're_1']);
        $another = self::revenue($customer, 'refund', '6', ['idempotency_key' => 'REF-2', 'transaction_id' => 're_2']);
        $early = self::revenue($customer, 'refund', '1', ['idempotency_key' => 'REF-3', 'transaction_id' => 're_3', 'occurred_at' => self::PAID_AT - 1]);
        $theirs = self::revenue(self::customer('someone-else'), 'refund', '1', ['idempotency_key' => 'REF-4', 'transaction_id' => 're_4']);

        $this->refused(ConflictException::class, 'the transaction_id of no payment', fn () => self::fill($refund, ['external_ref' => 'pi_1']));
        $this->refused(ConflictException::class, 'own transaction_id', fn () => self::fill($refund, ['external_ref' => 're_1']));
        self::fill($sale, ['transaction_id' => 'pi_1']);
        $before = self::everythingElse();
        self::assertSame('filled', self::fill($refund, ['external_ref' => 'pi_1'])['status']);
        self::assertSame($before, self::everythingElse(), 'the refund counted before and counts the same');
        $this->refused(ConflictException::class, 'less left', fn () => self::fill($another, ['external_ref' => 'pi_1']));
        $this->refused(ConflictException::class, 'or later', fn () => self::fill($early, ['external_ref' => 'pi_1']));
        $this->refused(ConflictException::class, 'another customer', fn () => self::fill($theirs, ['external_ref' => 'pi_1']));
    }

    /** The report asks each event, not the totals: here they agree throughout. */
    public function testTheReportListsEventsMissingIdsWhileTheTotalsBalance(): void
    {
        $customer = self::customer('buyer');
        $sale = self::revenue($customer, 'purchase', '10', ['idempotency_key' => 'INV-1']);
        self::revenue($customer, 'purchase', '20', ['transaction_id' => 'pi_2']);
        $refund = self::revenue($customer, 'refund', '3', ['transaction_id' => 're_1']);
        $blank = self::revenue($customer, 'one_time', '5', ['transaction_id' => 'x']);
        self::q("UPDATE 202_revenue_events SET transaction_id = '' WHERE event_id = $blank");
        self::revenue($customer, 'purchase', '0', ['idempotency_key' => 'FREE']);
        self::revenue($customer, 'adjustment', '1', ['idempotency_key' => 'GOODWILL']);
        $other = self::customer('other');
        $conversion = self::insert("INSERT INTO 202_revenue_events SET user_id = " . self::USER . ", customer_id = $other,
            event_type = 'purchase', amount = 7, currency = 'USD', occurred_at = 1, source = 'conversion', conv_id = 990601001, created_at = 1");
        self::revenue(self::customer('theirs', self::OTHER), 'purchase', '10', [], self::OTHER);
        $totals = self::$db->query("SELECT MAX(c.total_revenue) - SUM(e.amount) FROM 202_customers c JOIN 202_revenue_events e
            USING (user_id, customer_id) WHERE c.customer_id = $customer")->fetch_row()[0];
        self::assertSame(0.0, (float) $totals, 'the customer\'s total is its ledger\'s');

        $report = self::api()->missingReferences([])['data'];
        self::assertSame(
            [[$sale, ['transaction_id'], true], [$refund, ['external_ref'], true], [$blank, ['transaction_id'], true],
                [$conversion, ['transaction_id'], false]],
            array_map(static fn (array $e): array => [$e['event_id'], $e['missing'], $e['repairable']], $report['events'])
        );
        self::assertNull($report['next_after']);
        self::assertStringContainsString('from a conversion', $report['events'][3]['reason']);
        self::assertSame('INV-1', $report['events'][0]['idempotency_key']);
        $this->refused(ConflictException::class, 'from a conversion', fn () => self::fill($conversion, ['transaction_id' => 'pi_8']));

        $page = self::api()->missingReferences(['limit' => '2', 'customer_id' => (string) $customer])['data'];
        self::assertSame([[$sale, $refund], $refund], [array_column($page['events'], 'event_id'), $page['next_after']]);
        $page = self::api()->missingReferences(['limit' => '2', 'customer_id' => (string) $customer, 'after' => (string) $refund])['data'];
        self::assertSame([[$blank], null], [array_column($page['events'], 'event_id'), $page['next_after']]);
        self::assertSame([$conversion], array_column(self::api()->missingReferences(['source' => 'conversion'])['data']['events'], 'event_id'));

        self::fill($sale, ['transaction_id' => 'pi_1']);
        self::fill($blank, ['transaction_id' => 'pi_5']);
        self::fill($refund, ['external_ref' => 'pi_1']);
        self::assertSame([$conversion], array_column(self::api()->missingReferences([])['data']['events'], 'event_id'));
    }

    /** The provider's own retry, sent before anyone knew the id, is still that event's. */
    public function testTheOriginalRequestStillReplaysTheRepairedEvent(): void
    {
        $customer = self::customer('buyer');
        $sent = ['customer_id' => $customer, 'event_type' => 'purchase', 'amount' => '10', 'idempotency_key' => 'INV-1'];
        $event = (int) self::api()->recordRevenue($sent)['data']['event_id'];
        self::fill($event, ['transaction_id' => 'pi_1']);
        $before = self::everythingElse();
        foreach ([$sent, $sent + ['transaction_id' => 'pi_1']] as $again) {
            $answer = self::api()->recordRevenue($again)['data'];
            self::assertSame([$event, true], [$answer['event_id'], $answer['duplicate']]);
        }
        self::assertSame($before, self::everythingElse());
        $this->refused(ValidationException::class, 'transaction_id', fn () => self::api()->recordRevenue($sent + ['transaction_id' => 'pi_2']));
        // An event recorded with its id is still held to it.
        self::api()->recordRevenue(['idempotency_key' => 'INV-2', 'transaction_id' => 'pi_7'] + $sent);
        $this->refused(ValidationException::class, 'transaction_id', fn () => self::api()->recordRevenue(['idempotency_key' => 'INV-2'] + $sent));

        self::api()->upsertSubscription(['external_sub_id' => 'SUB-1', 'customer_id' => $customer, 'amount' => 30]);
        $renewal = ['event_type' => 'renewal', 'idempotency_key' => 'in_5'];
        $id = (int) self::api()->subscriptionEvent('SUB-1', $renewal)['data']['eventId'];
        self::fill($id, ['transaction_id' => 'ch_5']);
        $answer = self::api()->subscriptionEvent('SUB-1', $renewal)['data'];
        self::assertSame([$id, false], [$answer['eventId'], $answer['changed']]);
    }

    /** What reconciliation holds for lack of an id, it matches once the id is there, and it records no second sale. */
    public function testAHeldReconciliationRowMatchesOnceTheReferenceIsFilled(): void
    {
        $customer = self::customer('buyer');
        $event = self::revenue($customer, 'purchase', '10', ['idempotency_key' => 'INV-1']);
        $export = ['export' => ['version' => 1, 'profiles' => [['customer_id' => $customer, 'events' => [[
            'transaction_id' => 'pi_1', 'event_type' => 'purchase', 'amount' => '10.00', 'currency' => 'USD', 'occurred_at' => self::PAID_AT,
        ]]]]]];
        $row = self::api()->previewReconciliation($export)['data']['rows'][0];
        self::assertSame(['hold', 'possible prior event without a transaction ID'], [$row['status'], $row['reason']]);
        self::fill($event, ['transaction_id' => 'pi_1']);
        $row = self::api()->previewReconciliation($export)['data']['rows'][0];
        self::assertSame(['matched', $event], [$row['status'], $row['event_id']]);
    }

    public function testWhatTheBodyMustSay(): void
    {
        $event = self::revenue(self::customer('buyer'), 'adjustment', '-10', ['idempotency_key' => 'INV-1']);
        $good = self::body($event, ['transaction_id' => 'pi_1']);
        foreach ([
            'customer_id' => '12abc', 'occurred_at' => '2026-12-11', 'event_type' => 'sale', 'amount' => 'ten', 'currency' => 'usd',
            'reason' => ' ', 'transaction_id' => ['a' => 1], 'external_ref' => str_repeat('x', 256), 'amonut' => 1,
        ] as $field => $bad) {
            $this->refused(ValidationException::class, $field, fn () => self::api()->fillReferences($event, [$field => $bad] + $good, false));
        }
        foreach (['customer_id', 'occurred_at', 'event_type', 'amount', 'currency', 'reason', 'transaction_id'] as $field) {
            $without = $good;
            unset($without[$field]);
            $this->refused(ValidationException::class, $field, fn () => self::api()->fillReferences($event, $without, false));
        }
        // "void:" on an adjustment takes an order off the customer at the next rebuild, in any case.
        foreach (['void:conv:1', 'VOID:x', 'reinstate:conv:1', '', ' pi_1', "pi\n1"] as $reference) {
            foreach (['transaction_id', 'external_ref'] as $field) {
                $this->refused(ValidationException::class, $field, fn () => self::api()->fillReferences($event, [$field => $reference] + $good, false));
            }
        }
        $this->refused(NotFoundException::class, 'not found', fn () => self::api(self::OTHER)->fillReferences($event, $good, false));
        $this->refused(NotFoundException::class, 'not found', fn () => self::api(self::OTHER)->revenueReferences($event));
        $this->refused(NotFoundException::class, 'not found', fn () => self::api()->fillReferences($event + 1000, $good, false));
    }
}
