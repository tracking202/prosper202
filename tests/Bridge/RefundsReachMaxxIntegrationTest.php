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
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Ltv\WebhookDispatcher;

/**
 * Every way a sale's money comes back, from the ledger write to the body the
 * dispatcher hands the paired Maxx webhook. Only that webhook is sent it.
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
            '202_click_latest_visits', '202_ltv_webhooks', '202_ltv_webhook_deliveries', '202_users', '202_users_pref',
            '202_click_consent_refusals', '202_provider_receipt_claims',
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

    private function webhook(string $event = '*'): int
    {
        return (new MysqlWebhookRepository($this->conn))
            ->create(1, 'https://8.8.8.8/v1/hooks/p202?site=pk_live_test', [$event])['webhookId'];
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
        $result = self::$db?->query('SELECT webhook_id, payload FROM 202_ltv_webhook_deliveries ORDER BY delivery_id');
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
        $row = self::$db?->query('SELECT status, attempts, last_response_body FROM 202_ltv_webhook_deliveries'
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
        $this->refund('-4', 'R1', more: ['currency' => 'JPY']);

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
        $this->refund('0', 'R0', 'FREE', ['reverses_partially' => false]);
        $this->sale('TRACKED', '5', ['payable' => false, 'skip_bridge' => true]);
        $this->refund('-5', 'R1', 'TRACKED', ['reverses_partially' => false]);
        $this->sale('REFUSED', '5');
        ConsentRefusal::record($this->conn, self::CLICK, time());
        $this->refund('-5', 'R2', 'REFUSED');

        self::assertSame([], $this->refundsQueued());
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

    public function testADeletedSaleIsSentAsARefundOfWhatItStillCredited(): void
    {
        $sale = $this->sale();
        $refund = $this->refund('-4', 'R1');
        $this->ledger->softDelete($sale, 1);
        $this->ledger->softDelete($sale, 1);

        $refunds = $this->refundsQueued();
        self::assertSame([[$refund, -4.0], [$sale, -6.0]], self::amounts($refunds));
        self::assertSame(self::CLICK . ':ORDER-1:refund:' . $sale, $refunds[1]['idempotency_key']);
        self::assertCount(3, $this->dispatch(), 'the sale, its refund and what was left of it');
    }

    public function testClearingAClicksConversionsSendsWhatEachSaleStillCredited(): void
    {
        $a = $this->sale('A');
        $b = $this->sale('B', '7');
        $refund = $this->refund('-4', 'R1', 'A');
        self::assertSame(1, $this->ledger->clearClicks(1, [self::CLICK]));

        self::assertSame([[$refund, -4.0], [$a, -6.0], [$b, -7.0]], self::amounts($this->refundsQueued()));
        self::assertCount(5, $this->dispatch(), 'the refund cleared with its sale is sent too');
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
        $customers = $this->webhook('customer.updated');
        $this->pair($customers);
        $this->refund('-1', 'not subscribed');

        self::assertSame(2, $sales);
        self::assertSame([], $this->dispatch());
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
        self::q("UPDATE 202_ltv_webhook_deliveries SET payload='not json'");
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

    public function testARefundThatCannotBeQueuedIsStillRecorded(): void
    {
        $this->sale();
        $this->pair(null);
        self::q("UPDATE 202_users_pref SET lpo_bridge_config='not json' WHERE user_id=1");
        $log = (string) tempnam(sys_get_temp_dir(), 'refund');
        $before = ini_set('error_log', $log);
        try {
            $refund = $this->refund('-10', 'R1');
        } finally {
            ini_set('error_log', (string) $before);
        }

        self::assertGreaterThan(0, $refund);
        self::assertStringContainsString('was not queued for Maxx', (string) file_get_contents($log));
        unlink($log);
        $click = self::$db?->query('SELECT click_payout FROM 202_clicks WHERE click_id=' . self::CLICK);
        self::assertInstanceOf(\mysqli_result::class, $click);
        self::assertSame('0.00000', $click->fetch_row()[0] ?? null);
    }
}
