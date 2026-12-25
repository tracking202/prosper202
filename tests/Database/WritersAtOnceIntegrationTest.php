<?php

declare(strict_types=1);

namespace Tests\Database;

use Api\V3\Controllers\LtvController;
use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Conversion\Ledger\TransactionSale;
use Prosper202\Database\Connection;
use Prosper202\Goals\GoalEngine;
use Prosper202\Goals\MysqlGoalRepository;
use Prosper202\Identity\IdentityGraph;
use Prosper202\Identity\IdentitySignal;
use Prosper202\Identity\SignalType;
use Prosper202\Ltv\LtvInputException;
use Prosper202\Ltv\MysqlCustomerCrmRepository;
use Prosper202\Ltv\MysqlCustomerFieldRepository;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Ltv\MysqlSubscriptionRepository;
use Prosper202\Notifications\NotificationOutbox;
use Prosper202\Spend\SpendLedger;
use Prosper202\Spend\SpendLedgerRefused;
use Tests\Goals\GoalDatabase;

/**
 * Another request writes between a writer's look and its insert. A look that
 * finds nothing must lock nothing, or two such writers deadlock; and what the
 * other wrote is seen, not lost (CLAUDE.md #36).
 *
 * @group integration
 */
final class WritersAtOnceIntegrationTest extends TestCase
{
    use GoalDatabase {
        setUp as private goalSetUp;
    }

    private MeanwhileMysqli $racing;
    private \mysqli $other;
    private Connection $otherConn;

    protected function setUp(): void
    {
        $this->goalSetUp();
        foreach (
            [
            '202_customers', '202_customer_aliases', '202_customer_fields', '202_customer_field_values', '202_subscriptions', '202_engagement_events', '202_spend_ledger',
            '202_notification_pending', '202_provider_receipt_claims', '202_clicks_visitor', '202_identity_signals',
            '202_identity_visitors', '202_identity_observations',
            ] as $table
        ) {
            self::assertTrue(self::$db->query('TRUNCATE TABLE ' . $table), $table);
        }
        $this->racing = self::connect(new MeanwhileMysqli());
        $this->other = self::connect(new \mysqli());
        self::assertTrue($this->other->query('SET SESSION innodb_lock_wait_timeout = 1'));
        $this->conn = new Connection($this->racing);
        $this->otherConn = new Connection($this->other);
        $this->goals = new MysqlGoalRepository($this->conn);
        $this->engine = new GoalEngine($this->conn, $this->goals, null, fn (): int => $this->clock);
    }

    protected function tearDown(): void
    {
        if (isset($this->racing)) {
            $this->racing->close();
            $this->other->close();
        }
    }

    /**
     * @template T of \mysqli
     * @param T $db
     * @return T
     */
    private static function connect(\mysqli $db): \mysqli
    {
        self::assertTrue($db->real_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        ));
        self::assertTrue($db->query("SET SESSION sql_mode='STRICT_TRANS_TABLES'"));

        return $db;
    }

    /** The other request's statement, just before the first one that starts with $sql. */
    private function meanwhile(string $sql, string ...$statements): void
    {
        $this->racing->meanwhile($sql, function () use ($statements): void {
            foreach ($statements as $statement) {
                self::assertTrue($this->other->query($statement), 'the other writer is not held up: ' . $this->other->error);
            }
        });
    }

    private function one(string $sql): ?string
    {
        $value = self::$db->query($sql)->fetch_row()[0] ?? null;

        return $value === null ? null : (string) $value;
    }

    private function crm(Connection $conn): MysqlCustomerCrmRepository
    {
        return new MysqlCustomerCrmRepository($conn, new MysqlCustomerRepository($conn), new MysqlCustomerFieldRepository($conn));
    }

    private function subscriptions(Connection $conn): MysqlSubscriptionRepository
    {
        return new MysqlSubscriptionRepository($conn, new MysqlCustomerRepository($conn));
    }

    /** @return iterable<string, array{string}> */
    public static function customerWriters(): iterable
    {
        yield 'a customer record' => ['crm'];
        yield 'a subscription' => ['subscription'];
        yield 'an engagement event' => ['engagement'];
    }

    /** @dataProvider customerWriters */
    public function testACustomerCreatedMeanwhileIsUsed(string $writer): void
    {
        $theirs = 0;
        $this->racing->meanwhile('INSERT INTO 202_customer_aliases', function () use (&$theirs): void {
            $theirs = $this->crm($this->otherConn)->upsert(1, ['customer_ref' => 'c1']);
        });
        $mine = match ($writer) {
            'crm' => $this->crm($this->conn)->upsert(1, ['customer_ref' => 'c1']),
            'subscription' => $this->subscriptions($this->conn)->upsert(1, ['customer_ref' => 'c1', 'external_sub_id' => 's1', 'amount' => 10])['customerId'],
            'engagement' => (int) (new LtvController($this->racing, 1))->recordEngagementEvent(['customer_ref' => 'c1', 'event' => 'login'])['data']['customer_id'],
        };
        self::assertGreaterThan(0, $theirs);
        self::assertSame($theirs, $mine);
        self::assertSame('1', $this->one('SELECT COUNT(*) FROM 202_customers'), 'the losing copy is gone');
    }

    /** The customer adopted is read as its creator left it, not as the first try's snapshot has it. */
    public function testARequiredFieldTheCustomersCreatorFilledIsNotAskedForAgain(): void
    {
        (new MysqlCustomerFieldRepository($this->otherConn))->create(1, ['field_key' => 'tier', 'label' => 'Tier', 'is_required' => true]);
        $this->racing->meanwhile('INSERT INTO 202_customer_aliases', fn () => $this->crm($this->otherConn)
            ->upsert(1, ['customer_ref' => 'c1', 'custom_fields' => ['tier' => 'gold']]));
        self::assertGreaterThan(0, $this->crm($this->conn)->upsert(1, ['customer_ref' => 'c1', 'email' => 'a@example.com']));
    }

    /** Told that it owned an alias another customer had. */
    public function testAnAliasAnotherCustomerTookMeanwhileIsRefused(): void
    {
        $crm = $this->crm($this->conn);
        $crm->upsert(1, ['customer_ref' => 'mine']);
        $this->racing->meanwhile('INSERT INTO 202_customer_aliases', function (): void {
            $this->crm($this->otherConn)->upsert(1, ['customer_ref' => 'theirs', 'aliases' => [['value' => 'shared']]]);
        });
        $this->expectException(LtvInputException::class);
        $this->expectExceptionMessage('already belongs to customer');
        $crm->upsert(1, ['customer_ref' => 'mine', 'aliases' => [['value' => 'shared']]]);
    }

    public function testASubscriptionLocksNoNeighbourAndMovesOneCreatedMeanwhile(): void
    {
        $this->racing->meanwhile('INSERT INTO 202_subscriptions', function (): void {
            $theirs = $this->subscriptions($this->otherConn);
            $theirs->upsert(1, ['customer_ref' => 'theirs', 'external_sub_id' => 's2', 'amount' => 7]);
            $theirs->upsert(1, ['customer_ref' => 'theirs', 'external_sub_id' => 's1', 'amount' => 10]);
        });
        $r = $this->subscriptions($this->conn)->upsert(1, ['customer_ref' => 'mine', 'external_sub_id' => 's1', 'amount' => 10]);

        self::assertSame((string) $r['subscriptionId'], $this->one("SELECT subscription_id FROM 202_subscriptions WHERE external_sub_id = 's1'"));
        self::assertSame((string) $r['customerId'], $this->one("SELECT customer_id FROM 202_subscriptions WHERE external_sub_id = 's1'"));
        self::assertSame(10.0, (float) $this->one('SELECT mrr FROM 202_customers WHERE customer_id = ' . $r['customerId']));
        self::assertSame(7.0, (float) $this->one('SELECT mrr FROM 202_customers WHERE customer_id <> ' . $r['customerId']), 'the owner it was moved from');
    }

    /** @return array<string, string|int> */
    private static function spend(string $platform, string $ad): array
    {
        return ['platform' => $platform, 'account_ref' => 'a1', 'campaign_ref' => 'c', 'ad_group_ref' => 'g', 'ad_ref' => $ad,
            'hour_start' => 1_699_999_200, 'impressions' => 5, 'clicks' => 1, 'spend' => '1.50', 'currency' => 'USD'];
    }

    /**
     * @param array<string, string|int> ...$rows
     * @return array{inserted: int, replaced: int, unchanged: int}
     */
    private function upload(Connection $conn, array ...$rows): array
    {
        $ledger = new SpendLedger($conn, static fn (): int => 1_700_100_000);
        [$parsed, $errors] = $ledger->parse(1, $rows);
        self::assertSame([], $errors);

        return $ledger->write(1, $parsed);
    }

    public function testANewAdsSpendLocksNoOtherNewAd(): void
    {
        $this->racing->meanwhile('INSERT INTO 202_spend_ledger', fn () => $this->upload($this->otherConn, self::spend('meta', 'ad2')));
        self::assertSame(2, $this->upload($this->conn, self::spend('meta', 'ad1'), self::spend('meta', 'ad3'))['inserted']);
        self::assertSame('3', $this->one('SELECT COUNT(*) FROM 202_spend_ledger'));
    }

    public function testAnAdAnotherPlatformAddedMeanwhileIsRefusedAndNothingIsWritten(): void
    {
        $this->racing->meanwhile('INSERT INTO 202_spend_ledger', fn () => $this->upload($this->otherConn, self::spend('google', 'ad1')));
        try {
            $this->upload($this->conn, self::spend('meta', 'ad0'), self::spend('meta', 'ad1'));
            self::fail('one ad id names one ad');
        } catch (SpendLedgerRefused $e) {
            self::assertSame(['rows.1.ad_ref'], array_keys($e->errors));
        }
        self::assertSame('google', $this->one('SELECT GROUP_CONCAT(platform) FROM 202_spend_ledger'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function goalRows(): iterable
    {
        yield 'its outcome' => ['202_goal_outcomes', "user_id = 1, subject_type = 'click', subject_id = 101, goal_id = 1, goal_version = 1, n = 1,
            event_id = 'e1', reached_at = 1, value_source = 'none', payable = 0, created_at = 1"];
        yield 'its progress' => ['202_goal_progress', "subject_type = 'click', subject_id = 101, goal_id = 1, goal_version = 1, user_id = 1, `count` = 1, `sum` = 0, times_reached = 1"];
    }

    /** @dataProvider goalRows */
    public function testAGoalReachedLocksNoOtherClicksGoal(string $table, string $row): void
    {
        $this->campaign(5);
        $this->click(100, 5);
        $this->goal(5, ['name' => 'signup', 'trigger' => ['event' => 'signup'], 'threshold' => ['count' => 1], 'repeat' => ['mode' => 'once'], 'value' => ['type' => 'none']]);
        $this->meanwhile('INSERT INTO ' . $table, "INSERT INTO $table SET $row");
        $this->ingest(100, [$this->event('e1', 'signup', 1_600_000_100)]);
        self::assertSame('2', $this->one('SELECT COUNT(*) FROM ' . $table));
    }

    public function testAnInstallGoalMadeMeanwhileIsReadWithItsVersion(): void
    {
        $this->racing->meanwhile('INSERT INTO 202_goals', fn () => (new MysqlGoalRepository($this->otherConn))->ensureBuiltinInstallGoal(1, 7, 1));
        $tries = 0;
        $work = function () use (&$tries): array {
            $tries++;
            $id = $this->goals->ensureBuiltinInstallGoal(1, 7, 1);

            return [$id, $this->conn->fetchOne($this->conn->prepareWrite('SELECT goal_id FROM 202_goals'))['goal_id'] ?? null];
        };
        [$id, $read] = Connection::retryLockErrors(fn (): array => $this->conn->transaction($work), timeoutTries: 1);
        self::assertSame([$id, 2], [(int) $read, $tries]);
    }

    public function testACorrectionLocksNoOtherConversionsNotifications(): void
    {
        $row = static fn (int $conv, string $status): string => 'INSERT INTO 202_notification_pending (user_id, conv_id, pixel_id, destination, kind, status, url, next_attempt_at, created_at)'
            . " VALUES (1, $conv, 1, 0, 'reached', '$status', '', 1, 1)";
        foreach ([[100, 'sent'], [300, 'sent'], [500, 'pending']] as [$conv, $status]) {
            self::assertTrue(self::$db->query($row($conv, $status)));
        }
        $outbox = new NotificationOutbox($this->conn, fn (): int => 9, null, static fn (): ?string => null);
        $this->meanwhile('INSERT INTO 202_notification_pending', $row(400, 'sent'));
        $this->conn->transaction(fn () => $outbox->onReplaced(1, 100, 500));
        self::assertSame('1', $this->one("SELECT COUNT(*) FROM 202_notification_pending WHERE conv_id = 500 AND kind = 'correction'"));
    }

    public function testAskingWhoClaimedASaleLocksNoOtherClaim(): void
    {
        self::assertFalse($this->conn->transaction(function (): bool {
            $owned = TransactionSale::ownedByAnother($this->conn, 1, 100, 1, ConversionSource::JVZOO);
            self::assertTrue($this->other->query("INSERT INTO 202_provider_receipt_claims SET user_id = 1, provider = 'jvzoo',
                receipt_hash = REPEAT('a', 64), payment_hash = REPEAT('b', 64), click_id = 101, conv_id = 2"), 'the other sale is not held up');

            return $owned;
        }));
    }

    public function testLinkingAClickLocksNoOtherClick(): void
    {
        $this->meanwhile('INSERT INTO 202_clicks_visitor', 'INSERT INTO 202_clicks_visitor (click_id, user_id, visitor_key, click_time) VALUES (101, 1, 1, 1)');
        $signal = new IdentitySignal(SignalType::VISITOR_COOKIE, str_repeat('ab', 16));
        self::assertNotNull($this->conn->transaction(fn (): ?int => (new IdentityGraph($this->conn))->attachClick(1, 100, 1, [$signal])));
        self::assertSame('2', $this->one('SELECT COUNT(*) FROM 202_clicks_visitor'));
    }
}

/** Runs another request's work once, before the first statement that starts with the given text. */
final class MeanwhileMysqli extends \mysqli
{
    private string $sql = '';
    private ?\Closure $work = null;

    public function meanwhile(string $sql, \Closure $work): void
    {
        [$this->sql, $this->work] = [$sql, $work];
    }

    public function prepare(string $query): \mysqli_stmt|false
    {
        if ($this->work !== null && str_starts_with(ltrim($query), $this->sql)) {
            [$work, $this->work] = [$this->work, null];
            $work();
        }

        return parent::prepare($query);
    }
}
