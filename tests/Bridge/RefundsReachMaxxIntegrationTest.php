<?php

declare(strict_types=1);

namespace Tests\Bridge;

use PHPUnit\Framework\TestCase;
use Prosper202\Bridge\EventBridge;
use Prosper202\Click\ClickDeletion;
use Prosper202\Click\ClickRetention;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Conversion\Ledger\ReversalException;
use Prosper202\Conversion\Ledger\SupersededReason;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Conversion\RevenueUploadImporter;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Goals\GoalDefinition;
use Prosper202\Goals\GoalEngine;
use Prosper202\Goals\GoalEvent;
use Prosper202\Goals\GoalScope;
use Prosper202\Goals\MysqlGoalRepository;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Ltv\WebhookDispatcher;
use Prosper202\Update\SubidBatch;

/**
 * A refund from the ledger write to the body the dispatcher hands the paired
 * Maxx webhook, which alone is sent one, and what is not a refund to it.
 *
 * @group integration
 */
final class RefundsReachMaxxIntegrationTest extends TestCase
{
    private const CLICK = 9600;

    private static ?\mysqli $db = null;
    private Connection $conn;
    private MysqlConversionRepository $ledger;
    private int $paired;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        self::$db = new \mysqli(
            $host,
            (string) getenv('P202_TEST_DB_USER'),
            (string) getenv('P202_TEST_DB_PASS'),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::q("SET SESSION sql_mode=''");
        (new SchemaInstaller(self::$db))->install();
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (set P202_TEST_DB_HOST).');
        }
        self::q("SET SESSION sql_mode=''");
        foreach ([
            '202_aff_campaigns', '202_conversion_logs', '202_clicks', '202_clicks_spy', '202_clicks_tracking',
            '202_click_latest_visits', '202_ltv_webhooks', '202_outbox', '202_users', '202_users_pref',
            '202_click_consent_refusals', '202_provider_receipt_claims', '202_aff_networks', '202_dirty_hours',
            '202_goals', '202_goal_versions', '202_campaign_goals', '202_goal_subjects', '202_goal_events', '202_goal_progress',
            '202_goal_outcomes', '202_revenue_events', '202_customers', '202_customer_aliases', '202_exchange_rates',
        ] as $table) {
            self::q('DELETE FROM ' . $table);
        }
        self::q("INSERT IGNORE INTO 202_users SET user_id=1, user_name='refunds', user_pass='x', install_hash='ih-refunds'");
        self::q("INSERT IGNORE INTO 202_users_pref SET user_id=1, user_account_currency='USD', lpo_status='active'");
        $this->conn = new Connection(self::$db);
        $this->ledger = new MysqlConversionRepository($this->conn);
        $this->paired = $this->webhook();
        $this->pair($this->paired);
        $this->click(self::CLICK);
        self::q("SET SESSION sql_mode='STRICT_TRANS_TABLES'");
    }

    private static function q(string $sql): void
    {
        self::assertNotFalse(self::$db?->query($sql), $sql);
    }

    private function click(int $id): void
    {
        foreach (['202_clicks', '202_clicks_spy'] as $table) {
            self::q("INSERT INTO $table SET click_id=$id, user_id=1, aff_campaign_id=7, click_payout=10, click_cpc=0,"
                . ' click_lead=0, click_time=1700000000');
        }
    }

    private function webhook(string $event = '*', int $user = 1): int
    {
        return (new MysqlWebhookRepository($this->conn))
            ->create($user, 'https://8.8.8.8/v1/hooks/p202?site=pk_live_test', [$event])['webhookId'];
    }

    private function pair(?int $webhook): void
    {
        $config = $webhook === null ? 'NULL' : "'" . json_encode(['webhook_id' => $webhook], JSON_THROW_ON_ERROR) . "'";
        self::q("UPDATE 202_users_pref SET lpo_bridge_config=$config WHERE user_id=1");
    }

    /** @param array<string, mixed> $data */
    private function record(array $data): array
    {
        return $this->ledger->record(1, $data + ['click_id' => self::CLICK, 'source' => 'postback'], MatchMethod::CLICK_ID);
    }

    /** @param array<string, mixed> $more */
    private function sale(string $tx = 'ORDER-1', string $payout = '10', array $more = []): int
    {
        return (int) $this->record(['transaction_id' => $tx, 'payout' => $payout] + $more)['convId'];
    }

    /** @param array<string, mixed> $more */
    private function refund(string $payout, string $ref, string $tx = 'ORDER-1', array $more = []): int
    {
        return (int) $this->record($more + [
            'transaction_id' => $tx, 'payout' => $payout, 'reversal' => true, 'reversal_ref' => $ref,
            'cap_at_sale' => true, 'reverses_partially' => true,
        ])['convId'];
    }

    /** @return list<array<string, mixed>> the bridge payloads queued with a negative payout, for every webhook */
    private function refundsQueued(): array
    {
        $result = self::$db?->query('SELECT endpoint_id AS webhook_id, payload FROM 202_outbox ORDER BY delivery_id');
        self::assertInstanceOf(\mysqli_result::class, $result);
        $refunds = [];
        foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
            $payload = json_decode((string) $row['payload'], true, 512, JSON_THROW_ON_ERROR)['data']['payload'];
            if ($payload['payout'] < 0) {
                self::assertSame($this->paired, (int) $row['webhook_id'], 'only Maxx is sent a refund');
                $refunds[] = $payload;
            }
        }

        return $refunds;
    }

    /**
     * Runs the dispatcher and answers the bridge payloads it handed the transport.
     *
     * @return list<array<string, mixed>>
     */
    private function dispatch(): array
    {
        $sent = [];
        $report = WebhookDispatcher::runExclusive($this->conn, time() + 10, static function (array $delivery) use (&$sent): array {
            $sent[] = json_decode((string) $delivery['payload'], true, 512, JSON_THROW_ON_ERROR);

            return [true, 200, '{"ok":true}'];
        });
        self::assertNotNull($report);

        return $sent;
    }

    /** @param list<array<string, mixed>> $payloads @return list<array{int, float}> */
    private static function amounts(array $payloads): array
    {
        return array_map(static fn (array $p): array => [$p['conv_id'], (float) $p['payout']], $payloads);
    }

    private function lastReason(): string
    {
        $row = self::$db?->query('SELECT status, attempts, last_response_body FROM 202_outbox'
            . ' ORDER BY delivery_id DESC LIMIT 1');
        self::assertInstanceOf(\mysqli_result::class, $row);
        $last = $row->fetch_assoc();
        self::assertIsArray($last);
        self::assertSame(['failed', 0], [$last['status'], (int) $last['attempts']], 'suppressed, never tried');

        return (string) $last['last_response_body'];
    }

    public function testAFullRefundReachesMaxxUnderItsSalesTransactionAndItsOwnKey(): void
    {
        $generic = $this->webhook();
        self::assertNotSame($generic, $this->paired);
        $sale = $this->sale(payout: '10.55');
        $refund = $this->refund('-10.55', 'R1', more: ['conv_time' => 1700005000, 'ip' => '203.0.113.9']);

        self::assertCount(1, $this->refundsQueued());
        $sent = $this->dispatch();
        self::assertCount(3, $sent, 'the sale to both webhooks and the refund to Maxx');
        self::assertSame('conversion.recorded', $sent[2]['event'], 'the event Maxx reads refunds from');
        self::assertSame(EventBridge::BRIDGE_VERSION, $sent[2]['data']['bridge_version']);
        self::assertSame('ih-refunds', $sent[2]['data']['install']['install_hash']);
        self::assertEquals([
            'paid_order' => false,
            'idempotency_key' => self::CLICK . ':ORDER-1:refund:' . $refund,
            'click_id' => self::CLICK,
            'transaction_id' => 'ORDER-1',
            'conv_id' => $refund,
            'reversal_conv_id' => $refund,
            'reverses_conv_id' => $sale,
            'campaign_id' => 7,
            'payout' => -10.55,
            'currency' => 'USD',
            'conv_time' => 1700005000,
            'click_time' => 1700000000,
            'consent_withheld' => false,
        ], $sent[2]['data']['payload']);
        self::assertSame($sent[0]['data']['payload']['transaction_id'], $sent[2]['data']['payload']['transaction_id']);
        self::assertNotSame($sent[0]['data']['payload']['idempotency_key'], $sent[2]['data']['payload']['idempotency_key']);
    }

    public function testEachPartialRefundIsSentWithWhatTheLedgerTookAndARepeatedNoticeIsNot(): void
    {
        $this->sale();
        $first = $this->refund('-6', 'R1');
        $second = $this->refund('-8', 'R2');
        self::assertSame($first, $this->refund('-6', 'R1'), 'the same notice again');

        $refunds = $this->refundsQueued();
        self::assertSame([[$first, -6.0], [$second, -4.0]], self::amounts($refunds), 'the second took the 4 that were left');
        self::assertCount(2, array_unique(array_column($refunds, 'idempotency_key')));
        $this->expectException(ReversalException::class);
        try {
            $this->refund('-1', 'R3');
        } finally {
            self::assertCount(2, $this->refundsQueued(), 'a refund the ledger refused is not sent');
        }
    }

    public function testANoticeStatingMoreThanTheSaleIsSentAsTheSale(): void
    {
        $this->sale();
        $refund = $this->refund('-25', 'CHARGEBACK', more: ['reverses_partially' => false]);

        self::assertSame([[$refund, -10.0]], self::amounts($this->refundsQueued()));
    }

    public function testARefundIsSentInItsSalesCurrency(): void
    {
        $this->sale(more: ['currency' => 'EUR']);
        self::q("UPDATE 202_users_pref SET user_account_currency='GBP' WHERE user_id=1");
        foreach (['EUR' => '0.8', 'JPY' => '0.005'] as $from => $rate) {
            self::q("REPLACE INTO 202_exchange_rates SET from_currency='$from', to_currency='GBP', rate=$rate, fetched_at=" . time());
        }
        try {
            $refund = $this->refund('-640', 'R1', more: ['currency' => 'JPY']);
        } finally {
            self::q('DELETE FROM 202_exchange_rates');
        }

        self::assertSame([[$refund, -4.0]], self::amounts($this->refundsQueued()));
        self::assertSame(['EUR'], array_column($this->refundsQueued(), 'currency'));
    }

    public function testANegativePostbackNamingTheSaleIsARefundOfIt(): void
    {
        $sale = $this->sale();
        $row = $this->record(['transaction_id' => 'ORDER-1', 'payout' => '-3']);

        self::assertSame($sale, $row['reversesConvId']);
        self::assertSame([[(int) $row['convId'], -3.0]], self::amounts($this->refundsQueued()));
    }

    public function testARefundBeforeItsSaleIsSentOnceTheSaleIsThere(): void
    {
        try {
            $this->refund('-10', 'R1');
            self::fail('a refund of no sale was recorded');
        } catch (ReversalException $e) {
            self::assertSame(ReversalException::NO_TARGET, $e->kind);
        }
        self::assertSame([], $this->refundsQueued());

        $this->sale();
        $refund = $this->refund('-10', 'R1');
        self::assertSame([[$refund, -10.0]], self::amounts($this->refundsQueued()), 'the notice sent again');
    }

    public function testANegativeAmountOfNoSaleIsNotSent(): void
    {
        $this->sale();
        $this->record(['transaction_id' => 'NO-SALE', 'payout' => '-4']);
        $this->record(['payout' => '-3']);

        self::assertSame([], $this->refundsQueued());
    }

    public function testARefundOfASaleMaxxWasNeverSentIsNotSent(): void
    {
        $this->sale('FREE', '0');
        $this->record(['transaction_id' => 'FREE', 'payout' => '-3']);
        self::assertSame([], $this->refundsQueued(), 'a sale of 0');
        $this->sale('TRACKED', '5', ['payable' => false, 'skip_bridge' => true]);
        $this->refund('-5', 'R1', 'TRACKED', ['reverses_partially' => false]);
        self::assertSame([], $this->refundsQueued(), 'a conversion that is only tracked');
        $this->sale('REFUSED', '5');
        ConsentRefusal::record($this->conn, self::CLICK, time());
        $this->refund('-5', 'R2', 'REFUSED');

        self::assertSame([], $this->refundsQueued(), 'a visitor who refused');
    }

    public function testARefundOfTheValueCarriedFromBeforeTheLedgerIsNotSent(): void
    {
        self::q('UPDATE 202_clicks SET click_lead=1, click_payout=10 WHERE click_id=' . self::CLICK);
        $row = $this->record(['transaction_id' => 'OLD', 'payout' => '-4', 'reversal' => true, 'reverses_carried_value' => true]);

        self::assertGreaterThan(0, $row['reversesConvId'], 'taken off the carried value');
        self::assertSame([], $this->refundsQueued(), 'that value has no transaction id Maxx could find it by');
    }

    public function testARefundOfNothingIsNotSentAsASaleOfNothing(): void
    {
        $sale = $this->sale();
        $row = $this->record(['transaction_id' => 'ORDER-1', 'payout' => '0', 'reversal' => true]);

        self::assertSame([$sale, 0.0], [$row['reversesConvId'], abs((float) $row['payout'])]);
        self::assertCount(1, $this->dispatch(), 'the sale');
        self::assertSame(1, $this->deliveries(), 'nothing was queued for it');
    }

    /** @dataProvider reversalsThatAreNotSent */
    public function testAReversalThatIsNotCountedOrAsksNotToBeSentIsNotSent(array $how): void
    {
        $sale = $this->sale();
        $row = $this->record($how + ['transaction_id' => 'ORDER-1', 'payout' => '-4', 'reversal' => true]);

        self::assertSame($sale, $row['reversesConvId']);
        self::assertSame([], $this->refundsQueued());
    }

    /** @return iterable<string, array{array<string, bool>}> */
    public static function reversalsThatAreNotSent(): iterable
    {
        yield 'not payable' => [['payable' => false]];
        yield 'skip_bridge' => [['skip_bridge' => true]];
    }

    public function testASecondSaleUnderOneTransactionIsNotTakenOffTheFirst(): void
    {
        $first = $this->sale(more: ['source' => 'jvzoo']);
        $second = $this->sale(more: ['source' => 'zaxaa']);
        self::assertNotSame($first, $second);

        $this->refund('-10', 'Z', more: ['source' => 'zaxaa']);
        self::assertSame([], $this->refundsQueued(), 'Maxx counted one order under the id: the first');
        $refund = $this->refund('-10', 'J', more: ['source' => 'jvzoo']);
        self::assertSame([[$refund, -10.0]], self::amounts($this->refundsQueued()));
    }

    /** @dataProvider earlierRowsMaxxDidNotCountUnderTheId */
    public function testARowMaxxDidNotCountUnderTheIdDoesNotHideTheSale(array $earlier): void
    {
        $this->record($earlier + ['source' => 'jvzoo', 'transaction_id' => 'ORDER-1', 'payout' => '10']);
        $this->sale(more: ['source' => 'zaxaa']);
        $refund = $this->refund('-10', 'Z', more: ['source' => 'zaxaa']);

        self::assertSame([[$refund, -10.0]], self::amounts($this->refundsQueued()));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function earlierRowsMaxxDidNotCountUnderTheId(): iterable
    {
        yield 'only tracked' => [['payable' => false, 'skip_bridge' => true]];
        yield 'of nothing' => [['payout' => '0']];
        yield 'an id in another case' => [['transaction_id' => 'order-1']];
    }

    /**
     * A goal reports an order under the id its payment has. Maxx counts the
     * two as one order, whichever comes first, and a refund reverses the
     * payment's row. What the goal's row counts beside it stays in the ledger.
     *
     * @dataProvider ordersAGoalReportsToo
     */
    public function testARefundOfAnOrderAGoalReportsTooIsSentOnce(string $mode, bool $goalFirst, string $left): void
    {
        [$engine] = $this->purchaseGoal($mode);
        $payment = 0;
        foreach ($goalFirst ? ['goal', 'payment'] : ['payment', 'goal'] as $next) {
            if ($next === 'goal') {
                $this->reachGoal($engine, 'e1');
            } else {
                $payment = $this->sale(more: ['source' => 'shopify']);
            }
        }
        $orders = array_map(static fn (array $s): array => [$s['data']['payload']['transaction_id'], (float) $s['data']['payload']['payout']], $this->dispatch());
        self::assertSame([['ORDER-1', 10.0], ['ORDER-1', 10.0]], $orders, 'Maxx is sent both, under one id');
        $refund = $this->refund('-10', 'R1', more: ['source' => 'shopify']);

        $sent = array_map(static fn (array $s): array => $s['data']['payload'], $this->dispatch());
        self::assertSame([[$refund, -10.0]], self::amounts($sent));
        self::assertSame([$payment, 'ORDER-1'], [$sent[0]['reverses_conv_id'], $sent[0]['transaction_id']]);
        self::assertSame($left, $this->clickPayout());
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function ordersAGoalReportsToo(): iterable
    {
        yield 'replace, goal first' => ['replace', true, '0.00000'];
        yield 'replace, payment first' => ['replace', false, '10.00000'];
        yield 'accumulate, goal first' => ['accumulate', true, '10.00000'];
        yield 'accumulate, payment first' => ['accumulate', false, '10.00000'];
    }

    /**
     * A refund that comes between the goal and the payment reverses the
     * goal's row. Sent again after the payment it reverses the payment's too,
     * and Maxx, which takes one conv_id off once, is sent both under the first.
     *
     * @dataProvider refundsSentAgain
     */
    public function testARefundSentAgainAfterThePaymentKeepsTheConvIdMaxxKnowsItBy(
        string $mode,
        string $first,
        string $second,
        string $again,
        bool $one
    ): void {
        [$engine] = $this->purchaseGoal($mode);
        $this->reachGoal($engine, 'e1');
        $early = $this->reversed('-4', $first);
        $payment = $this->sale();
        $late = $this->reversed($again, $second);

        self::assertGreaterThan($early, $late, 'the ledger takes it off the payment as well');
        $sent = $this->refundsQueued();
        $known = $one ? $early : $late;
        self::assertSame([[$early, -4.0], [$known, (float) $again]], self::amounts($sent), 'each as the ledger took it');
        self::assertSame([$early, $late], array_column($sent, 'reversal_conv_id'));
        self::assertSame($payment, $sent[1]['reverses_conv_id']);
        self::assertSame(self::CLICK . ':ORDER-1:refund:' . $known, $sent[1]['idempotency_key']);
    }

    /** @return iterable<string, array{string, string, string, string, bool}> */
    public static function refundsSentAgain(): iterable
    {
        foreach (['replace', 'accumulate'] as $mode) {
            yield "$mode, the same refund" => [$mode, 'R1', 'R1', '-4', true];
            yield "$mode, the same refund of more" => [$mode, 'R1', 'R1', '-10', true];
            yield "$mode, its reference spaced" => [$mode, 'R1', " R1\t", '-4', true];
            yield "$mode, neither with a reference" => [$mode, '', '', '-4', true];
            yield "$mode, another refund" => [$mode, 'R1', 'R2', '-4', false];
            yield "$mode, a reference in another case" => [$mode, 'R1', 'r1', '-4', false];
            yield "$mode, a reference that starts like it" => [$mode, 'R1', 'R10', '-4', false];
            yield "$mode, a reference it starts with" => [$mode, 'R10', 'R1', '-4', false];
        }
    }

    /** @dataProvider ordersWorthLessToOneOfThem */
    public function testAFullRefundOfAGoalAndOfItsPaymentIsOneRefundOfTheWholeOfEach(int $goal, string $payment): void
    {
        [$engine] = $this->purchaseGoal('replace', true, $goal);
        $this->reachGoal($engine, 'e1');
        $full = ['transaction_id' => 'ORDER-1', 'reversal' => true, 'reversal_ref' => 'R1'];
        $first = (int) $this->record($full)['convId'];
        $this->sale(payout: $payment);
        $this->record($full);

        self::assertSame([[$first, (float) -$goal], [$first, -(float) $payment]], self::amounts($this->refundsQueued()));
        self::assertSame('0.00000', $this->clickPayout());
    }

    /** @return iterable<string, array{int, string}> */
    public static function ordersWorthLessToOneOfThem(): iterable
    {
        yield 'the goal' => [3, '10'];
        yield 'the payment' => [10, '3'];
    }

    /**
     * The goal's refund is in the ledger, but Maxx never got it, so the
     * payment's must reach it.
     *
     * @dataProvider waysMaxxMissesTheGoalsRefund
     * @param callable(self, callable(): int): void $miss refunds the goal
     */
    public function testARefundThatNeverReachedMaxxIsSentWhenItComesAgain(string $mode, callable $miss): void
    {
        [$engine] = $this->purchaseGoal($mode);
        $this->reachGoal($engine, 'e1');
        self::assertCount(1, $this->dispatch(), 'the goal');
        $early = 0;
        $miss($this, function () use (&$early): int {
            return $early = $this->reversed('-4', 'R1');
        });
        self::assertGreaterThan(0, $early);
        self::assertSame([], $this->refundsSent());
        $this->sale();
        $late = $this->reversed('-4', 'R1');

        $sent = $this->refundsSent();
        self::assertSame([[$early, -4.0]], self::amounts($sent));
        self::assertSame([$late], array_column($sent, 'reversal_conv_id'));
    }

    /** @return iterable<string, array{string, callable}> */
    public static function waysMaxxMissesTheGoalsRefund(): iterable
    {
        $status = static fn (string $status) => self::q("UPDATE 202_ltv_webhooks SET status='$status'");
        $ways = [
            'paired after it' => static function (self $t, callable $refund): void {
                $t->pair(null);
                $refund();
                $t->pair($t->paired);
            },
            'the webhook was switched off, and revived without its queue' => static function (self $t, callable $refund) use ($status): void {
                $status('disabled');
                $refund();
                (new MysqlWebhookRepository($t->conn))->revive(1, $t->paired, false, time());
            },
            'the webhook was dead, and revived without its queue' => static function (self $t, callable $refund) use ($status): void {
                $status('dead');
                $refund();
                (new MysqlWebhookRepository($t->conn))->revive(1, $t->paired, false, time());
            },
            'it could not be queued' => static function (self $t, callable $refund): void {
                self::q("CREATE TRIGGER fixture_queue_fails BEFORE INSERT ON 202_outbox FOR EACH ROW
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture queue is full'");
                $log = ini_set('error_log', '/dev/null');
                try {
                    $refund();
                } finally {
                    ini_set('error_log', (string) $log);
                    self::q('DROP TRIGGER fixture_queue_fails');
                }
            },
            'its delivery failed for good' => static function (self $t, callable $refund): void {
                $refund();
                self::q("UPDATE 202_outbox SET status='failed', attempts=6 WHERE status='pending'");
            },
            'it went to the webhook paired before' => static function (self $t, callable $refund) use ($status): void {
                $refund();
                self::assertSame([-4.0], array_column(self::amounts($t->refundsSent()), 1));
                $status('disabled');
                $t->pair($t->paired = $t->webhook());
            },
            'unpaired while it waited, and paired again' => static function (self $t, callable $refund): void {
                $refund();
                $t->pair(null);
                self::assertSame([], $t->refundsSent());
                $t->pair($t->paired);
            },
            'deleted before it was sent' => static function (self $t, callable $refund): void {
                $t->ledger->softDelete($refund(), 1);
            },
        ];
        foreach (['replace', 'accumulate'] as $mode) {
            foreach ($ways as $why => $miss) {
                yield "$mode, $why" => [$mode, $miss];
            }
        }
    }

    public function testTheGoalsRefundDeletedAfterThePaymentsWasQueuedLeavesThePayments(): void
    {
        [$engine] = $this->purchaseGoal('replace');
        $this->reachGoal($engine, 'e1');
        $early = $this->reversed('-4', 'R1');
        $this->sale();
        $late = $this->reversed('-4', 'R1');
        $this->ledger->softDelete($early, 1);

        $sent = $this->refundsSent();
        self::assertSame([[$early, -4.0]], self::amounts($sent));
        self::assertSame([$late], array_column($sent, 'reversal_conv_id'));
        self::assertSame('6.00000', $this->clickPayout());
    }

    /**
     * The recheck reads the payment's reversal, not the goal's that names the refund to Maxx.
     *
     * @dataProvider ownRowsThatAreWithdrawn
     */
    public function testThePaymentsRefundIsRecheckedByItsOwnRow(string $column, string $reason): void
    {
        [$engine] = $this->purchaseGoal('replace');
        $this->reachGoal($engine, 'e1');
        $early = $this->reversed('-4', 'R1');
        $this->sale();
        $late = $this->reversed('-4', 'R1');
        self::q("UPDATE 202_conversion_logs SET $column=1 WHERE conv_id=$late");

        self::assertSame([$early], array_column($this->refundsSent(), 'reversal_conv_id'));
        self::assertStringStartsWith($reason, $this->lastReason());
    }

    /** @return iterable<string, array{string, string}> */
    public static function ownRowsThatAreWithdrawn(): iterable
    {
        yield 'deleted' => ['deleted', 'refund suppressed: it was deleted'];
        yield 'refused' => ['consent_withheld', 'consent withheld:'];
    }

    public function testARefundIsSentOnceWhenADeadWebhookIsRevivedWithItsQueue(): void
    {
        [$engine] = $this->purchaseGoal('replace');
        $this->reachGoal($engine, 'e1');
        $this->dispatch();
        self::q("UPDATE 202_ltv_webhooks SET status='dead'");
        $early = $this->reversed('-4', 'R1');
        $this->sale();
        $this->reversed('-4', 'R1');
        self::assertSame([], $this->dispatch(), 'held');
        (new MysqlWebhookRepository($this->conn))->revive(1, $this->paired, true, time());

        self::assertSame([[$early, -4.0], [$early, -4.0]], self::amounts($this->refundsSent()), 'one refund to Maxx');
    }

    /**
     * @dataProvider goalRefundsThatAreNotQueued
     * @param array<string, bool> $how
     */
    public function testARefundTakenOffAGoalButNotQueuedIsSentOnceItComesOffThePayment(int $worth, array $how): void
    {
        [$engine] = $this->purchaseGoal('replace', true, $worth);
        $this->reachGoal($engine, 'e1');
        $early = $this->reversed('-4', 'R1', $how);
        self::assertSame([], $this->refundsQueued());
        $this->sale();
        $this->reversed('-4', 'R1');

        self::assertSame([[$early, -4.0]], self::amounts($this->refundsQueued()));
    }

    /** @return iterable<string, array{int, array<string, bool>}> */
    public static function goalRefundsThatAreNotQueued(): iterable
    {
        yield 'a goal of 0' => [0, []];
        yield 'a refund that is not counted' => [10, ['payable' => false]];
    }

    public function testARefundOfAGoalThatIsOnlyTrackedIsRefusedAndSentOnceItComesOffThePayment(): void
    {
        [$engine] = $this->purchaseGoal('replace', false);
        $this->reachGoal($engine, 'e1');
        try {
            $this->reversed('-4', 'R1');
            self::fail('a refund of a goal that paid nothing was recorded');
        } catch (ReversalException $e) {
            self::assertSame(ReversalException::NO_TARGET, $e->kind);
        }
        self::assertSame([], $this->refundsQueued());
        $this->sale();
        $refund = $this->reversed('-4', 'R1');

        self::assertSame([[$refund, -4.0]], self::amounts($this->refundsQueued()));
    }

    /** @return list<array<string, mixed>> the refunds the dispatcher now hands the transport */
    private function refundsSent(): array
    {
        $sent = array_map(static fn (array $s): array => $s['data']['payload'], $this->dispatch());

        return array_values(array_filter($sent, static fn (array $p): bool => $p['payout'] < 0));
    }

    public function testRefundsOfTwoOrdersUnderOneReferenceAreBothSent(): void
    {
        [$engine] = $this->purchaseGoal('accumulate');
        $this->reachGoal($engine, 'e1');
        $goal = $this->reversed('-10', '1');
        $this->sale('ORDER-2');
        $payment = $this->reversed('-4', '1', ['transaction_id' => 'ORDER-2']);

        self::assertSame([[$goal, -10.0], [$payment, -4.0]], self::amounts($this->refundsQueued()));
    }

    /** @dataProvider reversalsThatAreNoneOfThisClicks */
    public function testAReversalOfAnotherClickOrAccountDoesNotNameTheRefund(string $of): void
    {
        self::q("SET SESSION sql_mode=''");
        $this->click(self::CLICK + 1);
        self::q("SET SESSION sql_mode='STRICT_TRANS_TABLES'");
        $sale = $this->sale(more: ['click_id' => self::CLICK + 1]);
        $other = $this->refund('-4', 'R1', more: ['click_id' => self::CLICK + 1]);
        if ($of !== 'click') {
            $owner = $of === 'account' ? '2' : "IF(conv_id=$sale, 2, 1)";
            self::q("UPDATE 202_conversion_logs SET user_id=$owner, click_id=" . self::CLICK . ", dedupe_key=CONCAT(dedupe_key, IF(conv_id=$sale, ':2', ''))"
                . " WHERE conv_id IN ($sale, $other)");
            self::assertSame(2, self::$db?->affected_rows);
        }
        $this->sale();
        $refund = $this->refund('-4', 'R1');

        self::assertGreaterThan($other, $refund);
        self::assertSame([[$other, -4.0], [$refund, -4.0]], self::amounts($this->refundsQueued()));
    }

    /** @return iterable<string, array{string}> */
    public static function reversalsThatAreNoneOfThisClicks(): iterable
    {
        yield 'another click' => ['click'];
        yield 'another account' => ['account'];
        yield 'a sale of another account' => ['sale'];
    }

    public function testARefundOfTheSecondPlatformsSaleHoldsBackNoneOfTheFirsts(): void
    {
        $this->sale(more: ['source' => 'jvzoo']);
        $this->sale(more: ['source' => 'zaxaa']);
        $second = $this->refund('-4', '1', more: ['source' => 'zaxaa']);
        self::assertSame([], $this->refundsQueued());
        $first = $this->refund('-4', '1', more: ['source' => 'jvzoo']);

        // One reference under one id reads as one refund, and Maxx was sent none under it.
        self::assertSame([[$second, -4.0]], self::amounts($this->refundsQueued()));
        self::assertSame([$first], array_column($this->refundsQueued(), 'reversal_conv_id'));
    }

    /** @dataProvider modes */
    public function testAGoalWithdrawnBesideItsPaymentSendsNothingAndHidesNoRefund(string $mode): void
    {
        [$engine, $goals, $goal] = $this->purchaseGoal($mode);
        $this->reachGoal($engine, 'e1');
        $payment = $this->sale(more: ['source' => 'shopify']);
        $goals->addVersion(1, $goal, GoalDefinition::parse(['name' => 'Purchase', 'trigger' => ['event' => 'another']], $goal), time());
        self::assertSame(1, $engine->reevaluate(1, $goal, null, true)['totals']['retire']);
        self::assertSame([], $this->refundsQueued());
        self::assertSame('10.00000', $this->clickPayout(), 'the payment stands');
        $refund = $this->refund('-10', 'R1', more: ['source' => 'shopify']);

        self::assertSame([[$refund, -10.0]], self::amounts($this->refundsQueued()));
        self::assertSame($payment, $this->refundsQueued()[0]['reverses_conv_id']);
        self::assertSame('0.00000', $this->clickPayout());
    }

    /** @return iterable<string, array{string}> */
    public static function modes(): iterable
    {
        yield 'replace' => ['replace'];
        yield 'accumulate' => ['accumulate'];
    }

    /**
     * One event under one transaction id can reach several paid goals. Its
     * refund reverses a row of each, and is one refund to Maxx.
     *
     * @dataProvider refundsSplitOverGoals
     * @param list<int> $worth
     * @param list<string> $taken
     */
    public function testARefundSplitOverTheGoalsOfItsSaleIsOneSumToMaxx(string $mode, array $worth, ?string $payout, array $taken, float $sum): void
    {
        $engine = $this->purchaseGoals($mode, ...$worth);
        $this->reachGoals($engine, count($worth));
        $this->dispatch();
        $refund = ['transaction_id' => 'ORDER-1', 'reversal' => true, 'reversal_ref' => 'R1'] + ($payout === null ? [] : ['payout' => $payout]);
        $row = $this->record($refund);

        self::assertSame($taken, $this->takenOffEach(), 'the ledger splits it');
        $sent = $this->refundsSent();
        self::assertSame([[(int) $row['convId'], $sum]], self::amounts($sent));
        self::assertTrue($this->record($refund)['duplicate']);
        self::assertSame([], $this->refundsSent(), 'the same notice again');
        self::assertCount(1, $this->refundsQueued());
    }

    /** @return iterable<string, array{string, list<int>, ?string, list<string>, float}> */
    public static function refundsSplitOverGoals(): iterable
    {
        yield 'accumulate, two goals, all of it' => ['accumulate', [10, 5], null, ['-10.00000', '-5.00000'], -15.0];
        yield 'accumulate, two goals, 12 of 15' => ['accumulate', [10, 5], '-12', ['-10.00000', '-2.00000'], -12.0];
        yield 'accumulate, three goals, all of it' => ['accumulate', [10, 5, 2], null, ['-10.00000', '-5.00000', '-2.00000'], -17.0];
        yield 'accumulate, three goals, 16 of 17' => ['accumulate', [10, 5, 2], '-16', ['-10.00000', '-5.00000', '-1.00000'], -16.0];
        yield 'accumulate, 4 of the first goal' => ['accumulate', [10, 5], '-4', ['-4.00000'], -4.0];
        // The goal that counts, the last, gives first.
        yield 'replace, two goals, all of it' => ['replace', [10, 5], null, ['-5.00000', '-10.00000'], -15.0];
        yield 'replace, three goals, 9 of 17' => ['replace', [10, 5, 2], '-9', ['-2.00000', '-7.00000'], -9.0];
    }

    public function testASplitRefundNamesEveryRowItReversed(): void
    {
        $this->reachGoals($this->purchaseGoals('replace', 10, 5), 2);
        [$ten, $five] = $this->convIds('source=\'goal\' AND reverses_conv_id IS NULL');
        $this->reversed('-12', 'R1');
        [$offFive, $offTen] = $this->convIds('reverses_conv_id IS NOT NULL');

        // The goal Maxx was sent first gives the refund its sale. conv_id is the refund's first row.
        $sent = $this->refundsSent()[0];
        self::assertSame(
            [$offFive, $offTen, $ten, self::CLICK . ':ORDER-1:refund:' . $offFive],
            [$sent['conv_id'], $sent['reversal_conv_id'], $sent['reverses_conv_id'], $sent['idempotency_key']]
        );
        self::assertEquals([
            ['reversal_conv_id' => $offTen, 'reverses_conv_id' => $ten, 'payout' => -7],
            ['reversal_conv_id' => $offFive, 'reverses_conv_id' => $five, 'payout' => -5],
        ], $sent['parts']);
    }

    /**
     * @dataProvider partsDeleted
     * @param list<int> $deleted by the order the reversals were recorded in
     */
    public function testAPartDeletedBeforeTheRefundIsSentIsLeftOutOfTheSum(array $deleted, ?float $sum, int $parts): void
    {
        $this->reachGoals($this->purchaseGoals('accumulate', 10, 5, 2), 3);
        $this->dispatch();
        $refund = (int) $this->record(['transaction_id' => 'ORDER-1', 'reversal' => true, 'reversal_ref' => 'R1'])['convId'];
        $rows = $this->convIds('reverses_conv_id IS NOT NULL');
        foreach ($deleted as $i) {
            $this->ledger->softDelete($rows[$i], 1);
        }

        $sent = $this->refundsSent();
        if ($sum === null) {
            self::assertSame([], $sent);
            self::assertStringStartsWith('refund suppressed: it was deleted', $this->lastReason());

            return;
        }
        self::assertSame([[$refund, $sum]], self::amounts($sent), 'still the same refund to Maxx');
        self::assertCount($parts, $sent[0]['parts'] ?? [1]);
        $left = array_values(array_diff_key($rows, array_flip($deleted)));
        self::assertSame($left, array_column($sent[0]['parts'] ?? $sent, 'reversal_conv_id'));
        self::assertSame($left[0], $sent[0]['reversal_conv_id']);
    }

    /** @return iterable<string, array{list<int>, ?float, int}> */
    public static function partsDeleted(): iterable
    {
        yield 'none' => [[], -17.0, 3];
        yield 'the first' => [[0], -7.0, 2];
        yield 'the last' => [[2], -15.0, 2];
        yield 'all but one' => [[0, 2], -5.0, 1];
        yield 'every one' => [[0, 1, 2], null, 0];
    }

    /** @dataProvider rowsOfThePartThatRefused */
    public function testARefusalOnAnyPartKeepsTheSplitRefundFromBeingSent(string $where): void
    {
        $this->reachGoals($this->purchaseGoals('accumulate', 10, 5), 2);
        $this->dispatch();
        $this->record(['transaction_id' => 'ORDER-1', 'reversal' => true, 'reversal_ref' => 'R1']);
        self::q("UPDATE 202_conversion_logs SET consent_withheld=1 WHERE $where");
        self::assertSame(1, self::$db?->affected_rows);

        self::assertSame([], $this->refundsSent());
        self::assertStringStartsWith('consent withheld:', $this->lastReason());
    }

    /** @return iterable<string, array{string}> */
    public static function rowsOfThePartThatRefused(): iterable
    {
        yield 'its reversal' => ['click_payout=-5'];
        yield 'its sale' => ['click_payout=5'];
    }

    /** @dataProvider tablesThatDeadlock */
    public function testASplitRefundThatDeadlocksOnceIsRecordedAgainAndSentOnce(string $table, string $when): void
    {
        $this->reachGoals($this->purchaseGoals('accumulate', 10, 5), 2);
        $this->dispatch();
        self::q('SET @fixture_deadlocks = 0');
        self::q("CREATE TRIGGER fixture_deadlocks_once BEFORE INSERT ON $table FOR EACH ROW BEGIN
            IF @fixture_deadlocks = 0 AND $when THEN
                SET @fixture_deadlocks = 1;
                SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'fixture deadlock';
            END IF; END");
        try {
            $refund = (int) $this->record(['transaction_id' => 'ORDER-1', 'reversal' => true, 'reversal_ref' => 'R1'])['convId'];
        } finally {
            self::q('DROP TRIGGER fixture_deadlocks_once');
        }

        $hit = self::$db?->query('SELECT @fixture_deadlocks');
        self::assertInstanceOf(\mysqli_result::class, $hit);
        self::assertSame('1', (string) ($hit->fetch_row()[0] ?? ''), 'it deadlocked');
        self::assertSame(['-10.00000', '-5.00000'], $this->takenOffEach());
        self::assertSame([[$refund, -15.0]], self::amounts($this->refundsSent()));
    }

    /** @return iterable<string, array{string, string}> */
    public static function tablesThatDeadlock(): iterable
    {
        yield 'at the second row' => ['202_conversion_logs', 'NEW.click_payout = -5'];
        yield 'at the queue' => ['202_outbox', "NEW.payload LIKE '%reversal_conv_id%'"];
    }

    /** @dataProvider refundsOfAGoalThenOfItsPayment */
    public function testASplitRefundSentAgainAfterThePaymentKeepsItsConvIdAndIsWhole(string $mode, ?string $reference): void
    {
        $this->reachGoals($this->purchaseGoals($mode, 10, 5), 2);
        $refund = ['transaction_id' => 'ORDER-1', 'reversal' => true, 'reversal_ref' => $reference, 'payout' => '-12'];
        $first = (int) $this->record($refund)['convId'];
        $payment = $this->sale(payout: '15');
        $again = $this->record($refund);

        self::assertFalse($again['duplicate'], 'the ledger takes it off the payment as well');
        $sent = $this->refundsSent();
        self::assertSame([[$first, -12.0], [$first, -12.0]], self::amounts($sent), 'one conv_id, which Maxx takes off once');
        self::assertCount(2, $sent[0]['parts']);
        self::assertSame([$payment, false], [$sent[1]['reverses_conv_id'], array_key_exists('parts', $sent[1])]);
        self::assertTrue($this->record($refund)['duplicate']);
        self::assertSame([], $this->refundsSent());
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function refundsOfAGoalThenOfItsPayment(): iterable
    {
        yield 'replace' => ['replace', 'R1'];
        yield 'accumulate' => ['accumulate', 'R1'];
        yield 'without a reference' => ['replace', null];
    }

    /** An install from before a refund took every goal of a sale has one row of it on file. */
    public function testASplitRefundFinishedByItsRetryIsSentWhole(): void
    {
        $this->reachGoals($this->purchaseGoals('accumulate', 10, 5), 2);
        $this->dispatch();
        $refund = ['transaction_id' => 'ORDER-1', 'reversal' => true, 'reversal_ref' => 'R1'];
        $first = (int) $this->record($refund)['convId'];
        self::q('DELETE FROM 202_outbox');
        self::q('DELETE FROM 202_conversion_logs WHERE click_payout=-5');
        self::assertFalse($this->record($refund)['duplicate']);

        self::assertSame([[$first, -15.0]], self::amounts($this->refundsSent()));
    }

    /**
     * @dataProvider salesAfterTheirRefund
     * @param list<int> $goals none for a sale by postback
     */
    public function testARefundThatCameBeforeItsSaleIsSentOnceItSettles(array $goals, string $refund, float $sum, int $parts): void
    {
        $engine = $goals === [] ? null : $this->purchaseGoals('accumulate', ...$goals);
        $early = ['transaction_id' => 'ORDER-1', 'payout' => $refund, 'reversal_ref' => 'R1'];
        $this->record($early);
        self::assertSame([], $this->refundsQueued(), 'no sale to take it off');
        $engine === null ? $this->sale() : $this->reachGoals($engine, count($goals));

        $sent = $this->refundsSent();
        self::assertSame([[$this->convIds('reverses_conv_id IS NOT NULL')[0], $sum]], self::amounts($sent));
        self::assertCount($parts, $sent[0]['parts'] ?? [1]);
        self::assertTrue($this->record($early)['duplicate']);
        self::assertSame([], $this->refundsSent(), 'the same notice again');
    }

    /** @return iterable<string, array{list<int>, string, float, int}> */
    public static function salesAfterTheirRefund(): iterable
    {
        yield 'a postback' => [[], '-4', -4.0, 1];
        yield 'one goal' => [[10], '-4', -4.0, 1];
        yield 'two goals' => [[10, 5], '-12', -12.0, 2];
    }

    /**
     * @dataProvider earlyRefundsThatStay
     * @param array<string, string> $of what the refund and the sale both state
     * @param array<string, string> $refund
     */
    public function testAnEarlyRefundThatStaysOnFileIsNotSent(array $of, array $refund, bool $debit, bool $twoPayments): void
    {
        $of += ['transaction_id' => 'ORDER-1'];
        $early = $this->record($refund + $of + ['payout' => '-4', 'reversal_ref' => 'R1']);
        if ($twoPayments) {
            self::q("SET SESSION sql_mode=''");
            $this->click(self::CLICK + 1);
            $this->sale(more: $of + ['click_id' => self::CLICK + 1]);
        }
        $event = 'INSERT INTO 202_revenue_events SET user_id=1, customer_id=' . (int) $early['customerId']
            . ", currency='USD', occurred_at=1700000100, created_at=1700000100, ";
        if ($twoPayments) {
            self::q($event . "event_type='purchase', amount=10, source='import', transaction_id='ORDER-1', idempotency_key='ORDER-1'");
        }
        if ($debit) {
            self::q($event . "event_type='refund', amount=-4, source='api', external_ref='ORDER-1', idempotency_key='rf-1'");
        }
        $log = ini_set('error_log', '/dev/null');
        try {
            $sale = $this->record($of + ['payout' => '10']);
        } finally {
            ini_set('error_log', (string) $log);
        }

        self::assertFalse($sale['duplicate']);
        self::assertSame([$early['convId'], $sale['convId']], $this->convIds('deleted=0 AND click_id=' . self::CLICK), 'both stand');
        self::assertSame([], $this->refundsQueued());
    }

    /** @return iterable<string, array{array<string, string>, array<string, string>, bool, bool}> */
    public static function earlyRefundsThatStay(): iterable
    {
        $customer = ['customer_ref' => 'early-1', 'customer_ref_type' => 'custom'];
        yield 'no rate to its sale' => [[], ['currency' => 'JPY'], false, false];
        yield 'a debit to review' => [$customer, [], true, false];
        yield 'a debit of one of two payments' => [$customer, [], true, true];
    }

    public function testAGoalOfNothingIsNoPartOfTheRefund(): void
    {
        $this->reachGoals($this->purchaseGoals('accumulate', 0, 10), 2);
        $this->record(['transaction_id' => 'ORDER-1', 'reversal' => true]);
        [$free, $paid] = $this->convIds('source=\'goal\' AND reverses_conv_id IS NULL');
        self::assertLessThan($paid, $free);

        $sent = $this->refundsSent();
        self::assertSame([-10.0], array_column(self::amounts($sent), 1));
        self::assertSame([$paid, false], [$sent[0]['reverses_conv_id'], array_key_exists('parts', $sent[0])]);
    }

    public function testAPartInAnotherCurrencyThanMaxxsOrderIsLeftOutAndLogged(): void
    {
        $this->reachGoals($this->purchaseGoals('accumulate', 10, 5), 2);
        $this->dispatch();
        self::q("UPDATE 202_conversion_logs SET currency='EUR' WHERE click_payout=5");
        $log = (string) tempnam(sys_get_temp_dir(), 'refund');
        $before = ini_set('error_log', $log);
        try {
            $this->record(['transaction_id' => 'ORDER-1', 'reversal' => true]);
        } finally {
            ini_set('error_log', (string) $before);
        }
        $logged = (string) file_get_contents($log);
        unlink($log);

        $sent = $this->refundsSent();
        self::assertSame([[-10.0], ['USD']], [array_column(self::amounts($sent), 1), array_column($sent, 'currency')]);
        self::assertStringContainsString('was not sent to Maxx: it is in EUR, and Maxx holds its order in USD', $logged);
    }

    public function testASplitRefundWithoutASumIsSetAside(): void
    {
        $this->reachGoals($this->purchaseGoals('accumulate', 10, 5), 2);
        $this->dispatch();
        $this->record(['transaction_id' => 'ORDER-1', 'reversal' => true]);
        self::q("UPDATE 202_outbox SET payload=REPLACE(payload, '\"payout\":-15', '\"payout\":15') WHERE status='pending'");
        self::assertSame(1, self::$db?->affected_rows);

        self::assertCount(0, $this->dispatch());
        self::assertSame('refund suppressed: its payout is not an amount taken back', $this->lastReason());
    }

    /** @dataProvider unreadableParts */
    public function testASplitRefundWithUnreadablePartsIsSetAside(string $parts, string $reason): void
    {
        $this->reachGoals($this->purchaseGoals('accumulate', 10, 5), 2);
        $this->dispatch();
        $this->record(['transaction_id' => 'ORDER-1', 'reversal' => true]);
        self::q("UPDATE 202_outbox SET payload=REGEXP_REPLACE(payload, '\"parts\":\\\\[[^]]*\\\\]', '\"parts\":$parts')"
            . " WHERE status='pending'");
        self::assertSame(1, self::$db?->affected_rows);

        self::assertSame([], $this->refundsSent());
        self::assertSame($reason, $this->lastReason());
    }

    /** @return iterable<string, array{string, string}> */
    public static function unreadableParts(): iterable
    {
        $row = '{"reversal_conv_id":1,"reverses_conv_id":1,"payout":-1}';
        yield 'null' => ['null', 'refund suppressed: its parts name no conversions'];
        yield 'none' => ['[]', 'refund suppressed: its parts name no conversions'];
        yield 'a number' => ['5', 'refund suppressed: its parts name no conversions'];
        yield 'numbers' => ['[5]', 'refund suppressed: its reverses_conv_id names no sale'];
        yield 'no sale' => ["[$row,{\"reversal_conv_id\":1,\"payout\":-1}]", 'refund suppressed: its reverses_conv_id names no sale'];
        yield 'no reversal' => ["[$row,{\"reverses_conv_id\":1,\"payout\":-1}]", 'refund suppressed: its reversal_conv_id names no conversion'];
        yield 'no amount' => ["[$row,{\"reversal_conv_id\":1,\"reverses_conv_id\":1}]", 'refund suppressed: its payout is not an amount taken back'];
        yield 'an amount as text' => ["[$row,{\"reversal_conv_id\":1,\"reverses_conv_id\":1,\"payout\":\"-1\"}]", 'refund suppressed: its payout is not an amount taken back'];
        yield 'an amount that is none' => ["[$row,{\"reversal_conv_id\":1,\"reverses_conv_id\":1,\"payout\":0}]", 'refund suppressed: its payout is not an amount taken back'];
    }

    private function deliveries(): int
    {
        $rows = self::$db?->query('SELECT COUNT(*) FROM 202_outbox');
        self::assertInstanceOf(\mysqli_result::class, $rows);

        return (int) ($rows->fetch_row()[0] ?? 0);
    }

    /** @return list<int> */
    private function convIds(string $where): array
    {
        $rows = self::$db?->query("SELECT conv_id FROM 202_conversion_logs WHERE $where ORDER BY conv_id");
        self::assertInstanceOf(\mysqli_result::class, $rows);

        return array_map('intval', array_column($rows->fetch_all(MYSQLI_ASSOC), 'conv_id'));
    }

    /** @return list<string> what each reversal took, in the order they were recorded */
    private function takenOffEach(): array
    {
        $rows = self::$db?->query('SELECT click_payout FROM 202_conversion_logs WHERE reverses_conv_id IS NOT NULL ORDER BY conv_id');
        self::assertInstanceOf(\mysqli_result::class, $rows);

        return array_column($rows->fetch_all(MYSQLI_ASSOC), 'click_payout');
    }

    /** Paid goals of these amounts, all reached by `purchase`. */
    private function purchaseGoals(string $mode, int ...$worth): GoalEngine
    {
        [$engine, $goals] = $this->purchaseGoal($mode, true, (int) array_shift($worth));
        foreach ($worth as $i => $amount) {
            $goal = $goals->create(1, GoalScope::CAMPAIGN, 7, GoalDefinition::parse(
                ['name' => 'Purchase ' . $i, 'trigger' => ['event' => 'purchase'], 'value' => ['type' => 'fixed', 'amount' => $amount]]
            ), 1);
            $goals->attach(1, 7, $goal, null, true, 1);
        }

        return $engine;
    }

    private function reachGoals(GoalEngine $engine, int $goals): void
    {
        self::assertCount($goals, $engine->ingest(1, $engine->clickSubject(1, self::CLICK), [
            new GoalEvent('e1', 'purchase', time(), time(), [], null, false, 'ORDER-1'),
        ], MatchMethod::CLICK_ID)['outcomes']);
    }

    /** @return array{GoalEngine, MysqlGoalRepository, int} */
    private function purchaseGoal(string $mode, bool $payable = true, int $worth = 10): array
    {
        self::q("INSERT INTO 202_aff_campaigns SET aff_campaign_id=7, user_id=1, aff_network_id=3, aff_campaign_name='c',"
            . " aff_campaign_url='https://c.example', aff_campaign_payout=1, aff_campaign_foreign_payout=0, aff_campaign_time=0,"
            . " payout_mode='$mode'");
        $goals = new MysqlGoalRepository($this->conn);
        $goal = $goals->create(1, GoalScope::CAMPAIGN, 7, GoalDefinition::parse(
            ['name' => 'Purchase', 'trigger' => ['event' => 'purchase'], 'value' => ['type' => 'fixed', 'amount' => $worth]]
        ), 1);
        if ($payable) {
            $goals->attach(1, 7, $goal, null, true, 1);
        }

        return [new GoalEngine($this->conn, $goals), $goals, $goal];
    }

    private function reachGoal(GoalEngine $engine, string $event): void
    {
        $reached = $engine->ingest(1, $engine->clickSubject(1, self::CLICK), [
            new GoalEvent($event, 'purchase', time(), time(), [], null, false, 'ORDER-1'),
        ], MatchMethod::CLICK_ID);
        self::assertCount(1, $reached['outcomes']);
    }

    /**
     * A network's own reversal postback (status=reversed), which names no platform.
     *
     * @param array<string, mixed> $more
     */
    private function reversed(string $payout, string $ref, array $more = []): int
    {
        return (int) $this->record($more + [
            'transaction_id' => 'ORDER-1', 'payout' => $payout, 'reversal' => true, 'reversal_ref' => $ref,
        ])['convId'];
    }

    private function clickPayout(): string
    {
        $click = self::$db?->query('SELECT click_payout FROM 202_clicks WHERE click_id=' . self::CLICK);
        self::assertInstanceOf(\mysqli_result::class, $click);

        return (string) ($click->fetch_row()[0] ?? '');
    }

    /**
     * A corrected subid list or a revenue upload often follows these. Maxx
     * takes the list's sale as a duplicate and is never sent an upload's, so
     * a sale taken off there would stay off.
     *
     * @dataProvider removals
     * @param callable(MysqlConversionRepository, Connection, int): mixed $remove
     */
    public function testASaleThatIsRemovedRatherThanRefundedSendsNothing(callable $remove): void
    {
        self::q("INSERT INTO 202_aff_networks SET aff_network_id=3, user_id=1, aff_network_name='n', aff_network_time=0");
        self::q("INSERT INTO 202_aff_campaigns SET aff_campaign_id=7, user_id=1, aff_network_id=3, aff_campaign_name='c',"
            . " aff_campaign_url='https://c.example', aff_campaign_payout=1, aff_campaign_foreign_payout=0, aff_campaign_time=0,"
            . " payout_mode='accumulate'");
        $sale = $this->sale();
        $refund = $this->refund('-4', 'R1');
        $this->sale('ORDER-2', '7');
        $remove($this->ledger, $this->conn, $sale);
        $row = self::$db?->query('SELECT deleted FROM 202_conversion_logs WHERE conv_id=' . $sale);
        self::assertInstanceOf(\mysqli_result::class, $row);
        self::assertSame('1', (string) ($row->fetch_row()[0] ?? ''), 'the sale was removed');

        self::assertSame([[$refund, -4.0]], self::amounts($this->refundsQueued()), 'the refund alone');
        $sent = array_map(static fn (array $s): float => (float) $s['data']['payload']['payout'], $this->dispatch());
        sort($sent);
        self::assertSame([-4.0, 7.0, 10.0], $sent, 'a refund made before its sale was removed is still one');
    }

    /** @return iterable<string, array{callable}> */
    public static function removals(): iterable
    {
        yield 'a sale deleted' => [static fn (MysqlConversionRepository $l, Connection $c, int $sale) => $l->softDelete($sale, 1)];
        yield 'a subid cleared' => [static fn (MysqlConversionRepository $l) => $l->clearClicks(1, [self::CLICK])];
        yield 'a campaign reset' => [static fn (MysqlConversionRepository $l, Connection $c) => (new SubidBatch($c))->reset(1, 3, 7)];
        yield 'a category reset' => [static fn (MysqlConversionRepository $l, Connection $c) => (new SubidBatch($c))->reset(1, 3, 0)];
    }

    public function testADeletedRefundThatWasNotSentYetIsNotSent(): void
    {
        $this->sale();
        $refund = $this->refund('-4', 'R1');
        $this->ledger->softDelete($refund, 1);

        self::assertSame([[$refund, -4.0]], self::amounts($this->refundsQueued()), 'deleting a refund queues nothing');
        self::assertCount(1, $this->dispatch(), 'the sale alone');
        self::assertStringStartsWith('refund suppressed: ', $this->lastReason());
    }

    public function testDeletingAClickSendsNothingMore(): void
    {
        $this->sale();
        (new ClickDeletion($this->conn, $this->ledger, new ClickRetention($this->conn)))->delete(1, [self::CLICK]);

        self::assertSame([], $this->refundsQueued());
    }

    public function testAGoalRowTheEngineRetiresAndRestoresIsNotSent(): void
    {
        $goal = $this->sale(more: ['source' => 'goal', 'dedupe_key' => 'goal:3:1']);
        $locked = fn (callable $work): mixed => $this->conn->transaction(function () use ($work): mixed {
            (new MysqlConversionLedger($this->conn))->lockClick(self::CLICK, 1);

            return $work();
        });
        $locked(fn (): ?int => $this->ledger->retireGoalRowInTransaction($goal, 1, SupersededReason::REEVALUATION));
        self::assertSame(
            self::CLICK,
            $locked(fn (): ?int => $this->ledger->reviveGoalRowInTransaction($goal, 1, self::CLICK, 'goal:3:1'))
        );

        self::assertSame([], $this->refundsQueued(), 'Maxx cannot put money back, so nothing it may restore is taken off');
    }

    public function testAnUploadThatLowersASaleIsNotSent(): void
    {
        $this->sale();
        $file = fopen('php://memory', 'w+');
        self::assertIsResource($file);
        fwrite($file, "subid,commission\n" . self::CLICK . ",7.00\n");
        rewind($file);
        $batch = (new RevenueUploadImporter($this->conn, $this->ledger))->import(1, 'network.csv', $file, 0, 1);
        self::assertSame(1, $batch['recorded']);
        self::assertSame([], $this->refundsQueued());
        self::assertSame(1, $this->ledger->undoUploadBatchOnClick(1, $batch['batch_id'], self::CLICK));

        self::assertSame([], $this->refundsQueued(), 'undoing the batch brings the sale back');
    }

    public function testAnAccountNotPairedWithMaxxSendsNoRefund(): void
    {
        $this->webhook();
        $this->sale();
        $sales = count($this->dispatch());
        foreach (['no pairing' => null, 'a webhook that is gone' => 4242] as $why => $pairing) {
            $this->pair($pairing);
            $this->refund('-1', $why);
        }
        $this->pair($this->webhook('customer.updated'));
        $this->refund('-1', 'not subscribed');
        $this->pair($this->webhook(user: 2));
        $this->refund('-1', 'another account\'s webhook');

        self::assertSame(2, $sales);
        $queued = self::$db?->query('SELECT COUNT(*) FROM 202_outbox');
        self::assertInstanceOf(\mysqli_result::class, $queued);
        self::assertSame(2, (int) ($queued->fetch_row()[0] ?? -1), 'the sales alone');
    }

    /** @dataProvider stoppedWebhooks */
    public function testARefundWhileTheWebhookIsStoppedWaitsForItsRevivalWithTheSales(string $status): void
    {
        $this->sale();
        $this->dispatch();
        self::q("UPDATE 202_ltv_webhooks SET status='$status' WHERE webhook_id=" . $this->paired);
        $refund = $this->refund('-4', 'R1');
        $sale = $this->sale('ORDER-2');
        $all = $this->refund('-10', 'R2', 'ORDER-2');
        self::assertSame([], $this->dispatch(), 'held');
        $revival = (new MysqlWebhookRepository($this->conn))->revive(1, $this->paired, true, time());
        self::assertSame([true, 3], [$revival['revived'], $revival['requeued']]);

        self::assertSame([[$refund, -4.0], [$sale, 10.0], [$all, -10.0]], self::amounts(array_map(
            static fn (array $sent): array => $sent['data']['payload'],
            $this->dispatch()
        )));
    }

    /** @return iterable<string, array{string}> */
    public static function stoppedWebhooks(): iterable
    {
        yield 'dead: its deliveries kept failing' => ['dead'];
        yield 'switched off: its address answered 410' => ['disabled'];
    }

    /** @dataProvider unreadableRows */
    public function testARefundThatNamesNoRowDoesNotStopTheDeliveriesBehindIt(string $from, string $to, string $reason): void
    {
        $this->sale();
        $this->dispatch();
        $refund = $this->refund('-4', 'R1');
        self::q("UPDATE 202_outbox SET payload=REGEXP_REPLACE(payload, '$from', '$to')"
            . " WHERE status='pending'");
        self::assertSame(1, self::$db?->affected_rows, 'the body was changed');
        self::assertSame([$refund], array_column($this->refundsQueued(), 'conv_id'));
        $next = $this->sale('ORDER-2');

        self::assertSame([$next], array_map(static fn (array $sent): int => $sent['data']['payload']['conv_id'], $this->dispatch()));
        $row = self::$db?->query("SELECT status, attempts, last_response_body FROM 202_outbox"
            . " WHERE payload LIKE '%reverses_conv_id%'");
        self::assertInstanceOf(\mysqli_result::class, $row);
        self::assertSame(
            ['failed', '0', $reason],
            array_map('strval', $row->fetch_row() ?? [])
        );
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function unreadableRows(): iterable
    {
        $fields = [
            'reverses_conv_id' => 'refund suppressed: its reverses_conv_id names no sale',
            'reversal_conv_id' => 'refund suppressed: its reversal_conv_id names no conversion',
        ];
        foreach ($fields as $field => $reason) {
            foreach (['null' => 'null', 'zero' => '0', 'text' => '"x"'] as $what => $value) {
                yield "$field, $what" => ["\"$field\":[0-9]+", "\"$field\":$value", $reason];
            }
        }
        yield 'no reversal_conv_id' => ['"reversal_conv_id":[0-9]+,', '', $fields['reversal_conv_id']];
    }

    public function testARefundQueuedForAWebhookThatIsNoLongerMaxxsIsNotSentToIt(): void
    {
        $this->sale();
        $this->refund('-4', 'R1');
        $this->pair(null);

        self::assertSame([10], array_map(
            static fn (array $sent): int => (int) $sent['data']['payload']['payout'],
            $this->dispatch()
        ));
        self::assertStringStartsWith('refund suppressed: ', $this->lastReason());
    }

    public function testAnotherWebhooksUnreadableBodyIsSentAsQueued(): void
    {
        $this->pair(null);
        $this->sale();
        self::q("UPDATE 202_outbox SET payload='not json'");
        $bodies = [];
        WebhookDispatcher::runExclusive($this->conn, time() + 10, static function (array $delivery) use (&$bodies): array {
            $bodies[] = $delivery['payload'];

            return [true, 200, ''];
        });

        self::assertSame(['not json'], $bodies);
    }

    public function testARefusalAfterQueueingKeepsTheRefundFromBeingSent(): void
    {
        $sale = $this->sale();
        $this->refund('-4', 'R1');
        // The sale's own request refused; the refund's row says nothing of it.
        self::q('UPDATE 202_conversion_logs SET consent_withheld = 1 WHERE conv_id = ' . $sale);

        self::assertSame([], $this->dispatch());
        self::assertStringStartsWith('consent withheld:', $this->lastReason());
    }

    public function testTheRefundIsQueuedOnlyIfItsLedgerRowCommits(): void
    {
        $this->sale();
        try {
            $this->conn->transaction(function (): void {
                $this->ledger->recordInTransaction(1, [
                    'click_id' => self::CLICK, 'transaction_id' => 'ORDER-1', 'payout' => '-10', 'reversal' => true,
                ], MatchMethod::CLICK_ID);
                self::assertCount(1, $this->refundsQueued(), 'in the transaction, not after it');
                throw new \DomainException('the caller failed');
            });
            self::fail('the transaction committed');
        } catch (\DomainException) {
        }

        self::assertSame([], $this->refundsQueued());
    }

    /** @dataProvider queueingFailures */
    public function testARefundThatCannotBeQueuedIsStillRecorded(string $pairing, string $says): void
    {
        $this->sale();
        self::q("UPDATE 202_users_pref SET lpo_bridge_config='" . ($pairing ?: '{"webhook_id":' . $this->paired . '}') . "' WHERE user_id=1");
        $log = (string) tempnam(sys_get_temp_dir(), 'refund');
        $before = ini_set('error_log', $log);
        $undone = $this->savepointRollbacks();
        self::q("CREATE TRIGGER fixture_queue_fails BEFORE INSERT ON 202_outbox FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture queue is full'");
        try {
            $refund = $this->refund('-10', 'R1');
        } finally {
            self::q('DROP TRIGGER fixture_queue_fails');
            ini_set('error_log', (string) $before);
        }

        self::assertGreaterThan(0, $refund);
        $logged = (string) file_get_contents($log);
        unlink($log);
        self::assertStringContainsString('was not queued for Maxx: ', $logged);
        self::assertStringContainsString($says, $logged);
        self::assertSame($undone + 1, $this->savepointRollbacks(), 'the failed step alone was undone');
        self::assertSame([], $this->refundsQueued());
        $click = self::$db?->query('SELECT click_payout FROM 202_clicks WHERE click_id=' . self::CLICK);
        self::assertInstanceOf(\mysqli_result::class, $click);
        self::assertSame('0.00000', $click->fetch_row()[0] ?? null);
    }

    /** @return iterable<string, array{string, string}> */
    public static function queueingFailures(): iterable
    {
        yield 'a pairing that cannot be read' => ['not json', 'pairing could not be decoded'];
        yield 'a queue that refuses the row' => ['', 'fixture queue is full'];
    }

    private function savepointRollbacks(): int
    {
        $row = self::$db?->query("SHOW SESSION STATUS LIKE 'Com_rollback_to_savepoint'");
        self::assertInstanceOf(\mysqli_result::class, $row);

        return (int) ($row->fetch_row()[1] ?? -1);
    }

    public function testADeadlockWhileQueueingFailsTheRefundWithIt(): void
    {
        $this->sale();
        self::q("CREATE TRIGGER fixture_queue_deadlocks BEFORE INSERT ON 202_outbox FOR EACH ROW
            SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'fixture deadlock'");
        $failure = null;
        try {
            $this->refund('-4', 'R1');
        } catch (\Throwable $failure) {
        } finally {
            self::q('DROP TRIGGER fixture_queue_deadlocks');
        }

        self::assertNotNull($failure, 'the caller must learn that the refund is not there');
        self::assertTrue(Connection::isRetryableLockError($failure), $failure->getMessage());
        $rows = self::$db?->query('SELECT COUNT(*) FROM 202_conversion_logs');
        self::assertInstanceOf(\mysqli_result::class, $rows);
        self::assertSame(1, (int) ($rows->fetch_row()[0] ?? -1), 'the sale alone, so the notice can be sent again');
        $again = $this->refund('-4', 'R1');
        self::assertSame([[$again, -4.0]], self::amounts($this->refundsQueued()));
    }
}
