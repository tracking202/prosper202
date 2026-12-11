<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback\Learning;

use Api\V3\Controllers\PaybackController;
use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ConflictException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Ltv\LtvMaintenance;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Ltv\MysqlSubscriptionRepository;
use Prosper202\Ltv\Payback\Learning\FitAlreadyRunning;
use Prosper202\Ltv\Payback\Learning\FitDeadline;
use Prosper202\Ltv\Payback\Learning\FitTimedOut;
use Prosper202\Ltv\Payback\Learning\History;
use Prosper202\Ltv\Payback\Learning\PaybackHistory;
use Prosper202\Ltv\Payback\Learning\PaybackLifetimeFigures;
use Prosper202\Ltv\Payback\Learning\Subscriptions;
use Prosper202\Ltv\Payback\PaybackMeasures;
use Prosper202\Ltv\Payback\Learning\PaybackLearner;
use Prosper202\Ltv\Payback\Learning\PaybackLearning;
use Prosper202\Ltv\Payback\Learning\PaybackLearningRefresh;
use Prosper202\Ltv\Payback\Learning\PaybackLearningStore;
use Prosper202\Ltv\Payback\Learning\Prior\DefaultPrior;
use Prosper202\Ltv\Payback\Learning\Prior\PriorChain;
use Prosper202\Ltv\Payback\Learning\Prior\PriorSource;

/**
 * The payback model's reads and writes on a real server (CLAUDE.md #9):
 * PaybackHistory's subscriptions, trials, imports, buyers and sources (a
 * dimension row of another account names none, #27; the source is the first
 * click's latest visit), the store's round trip, a failed fit that keeps a
 * fitted model, the maintenance's choice of accounts, and a refresh end to
 * end.
 *
 * Skips unless P202_TEST_DB_HOST names a server; it drops and recreates
 * tables, so point P202_TEST_DB_NAME at a scratch database.
 *
 * @group integration
 */
final class PaybackLearningIntegrationTest extends TestCase
{
    private const int DAY = 86400;
    private const float MONTH = History::MONTH_SECONDS;

    private static ?\mysqli $db = null;

    private static int $now;
    private static int $t0;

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
        require_once __DIR__ . '/../../../../202-config/static-endpoint-helpers.php';
        mysqli_report(MYSQLI_REPORT_STRICT);
        try {
            $db = mysqli_connect(
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        } catch (\Throwable) {
            return;
        }
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        self::$db = $db;
        self::$now = self::utc('2026-12-01 00:00');
        // 22:00 on 31 May in New York: the account's month is May.
        self::$t0 = self::utc('2026-06-01 02:00');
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
        foreach (
            [
            '202_clicks', '202_click_latest_visits', '202_customers', '202_subscriptions', '202_revenue_events',
            '202_ppc_accounts', '202_ppc_networks', '202_aff_campaigns', '202_payback_learning', '202_users_pref',
            '202_dataengine',
            ] as $table
        ) {
            $this->exec("TRUNCATE TABLE $table");
        }
        // 202_user_role names it, so it is emptied row by row.
        $this->exec('DELETE FROM 202_users');
    }

    private static function utc(string $utc): int
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->getTimestamp();
    }

    private function exec(string $sql): void
    {
        self::assertTrue(self::$db->query($sql), $sql);
    }

    private function conn(): Connection
    {
        return new Connection(self::$db);
    }

    private function secondConnection(): \mysqli
    {
        return mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
    }

    private function account(): void
    {
        $this->exec("INSERT INTO 202_users (user_id, user_name, user_pass, user_email, user_dash_email, user_time_register,
            install_hash, user_hash, user_timezone) VALUES (1, 'u1', '', '', '', 0, '', '', 'UTC')");
        $this->exec("INSERT INTO 202_users_pref (user_id, user_account_currency) VALUES (1, 'USD')");
    }

    /** @param list<array{0: int, 1: int, 2: ?int, 3: string, 4: float|int, 5: int, 6?: string}> $events */
    private function events(array $events): void
    {
        $rows = [];
        foreach ($events as $i => $e) {
            [$user, $customer, $sub, $type, $amount, $at] = $e;
            $currency = $e[6] ?? 'USD';
            $rows[] = sprintf("(%d, %d, %d, '%s', %s, '%s', %d, 'api', %s, %d)", $i + 1, $user, $customer, $type,
                $amount, $currency, $at, $sub === null ? 'NULL' : (string) $sub, $at);
        }
        $this->exec('INSERT INTO 202_revenue_events (event_id, user_id, customer_id, event_type, amount, currency,
            occurred_at, source, subscription_id, created_at) VALUES ' . implode(', ', $rows));
    }

    /**
     * @param array{0: int, 1: int, 2: int, 3: string, 4: string, 5: string, 6: int, 7: ?int, 8?: int, 9?: float} $s
     *     id, user, customer, currency, interval, status, started, canceled, period end, amount
     */
    private function subscription(array $s): void
    {
        [$id, $user, $customer, $currency, $interval, $status, $started, $canceled] = $s;
        $end = $s[8] ?? self::$now + 10 * self::DAY;
        $amount = $s[9] ?? 50.0;
        $mrr = $interval === 'year' ? $amount / 12 : $amount;
        $this->exec(sprintf(
            "INSERT INTO 202_subscriptions (subscription_id, user_id, customer_id, external_sub_id, currency,
                billing_interval, billing_interval_count, status, mrr, amount, started_at, current_period_start,
                current_period_end, canceled_at, created_at, updated_at)
             VALUES (%d, %d, %d, 's%d', '%s', '%s', 1, '%s', %s, %s, %d, %d, %d, %s, %d, %d)",
            $id, $user, $customer, $id, $currency, $interval, $status, $mrr, $amount, $started, $started, $end,
            $canceled === null ? 'NULL' : (string) $canceled, $started, $started
        ));
    }

    private function seedBook(): void
    {
        $t = self::$t0 - 500 * self::DAY;
        $t0 = self::$t0;
        // Network 99 and campaign 6 are account 2's, named by account 1's rows.
        $this->exec("INSERT INTO 202_ppc_networks (ppc_network_id, user_id, ppc_network_name, ppc_network_time) VALUES
            (10, 1, 'Search', $t), (99, 2, 'Theirs', $t)");
        $this->exec("INSERT INTO 202_ppc_accounts (ppc_account_id, user_id, ppc_network_id, ppc_account_name,
            ppc_account_time) VALUES (1, 1, 10, 'One', $t), (2, 1, 10, 'Two', $t), (3, 1, 99, 'Odd', $t)");
        $this->exec("INSERT INTO 202_aff_campaigns (aff_campaign_id, user_id, aff_network_id, aff_campaign_name,
            aff_campaign_url, aff_campaign_payout, aff_campaign_time, aff_campaign_foreign_payout) VALUES
            (5, 1, 1, 'Mine', '', 0, $t, 0), (6, 2, 1, 'Theirs', '', 0, $t, 0)");
        // Click 1 came back through account 2: its latest visit is the source.
        $this->exec("INSERT INTO 202_clicks (click_id, user_id, ppc_account_id, aff_campaign_id, click_cpc, click_time)
            VALUES (1, 1, 1, 5, 0, $t), (1, 1, 2, 5, 0, " . ($t + 100) . "), (3, 1, 3, 6, 0, $t)");
        $this->exec('INSERT INTO 202_click_latest_visits (click_id, click_time) VALUES (1, ' . ($t + 100) . "), (3, $t)");
        $customers = [];
        foreach ([[1, 1, 1], [2, 1, null], [3, 1, null], [4, 1, null], [5, 1, null], [6, 1, 3], [7, 2, 1],
            [8, 1, null], [9, 1, null]] as [$id, $user, $click]) {
            $customers[] = sprintf("(%d, %d, 'c%d', %d, %d, %s, %d, %d)", $id, $user, $id, $t0, $t0,
                $click === null ? 'NULL' : (string) $click, $t0, $t0);
        }
        $this->exec('INSERT INTO 202_customers (customer_id, user_id, primary_ref, first_seen_time, last_activity_time,
            first_click_id, created_at, updated_at) VALUES ' . implode(', ', $customers));

        $month = static fn (int $start, int $k): int => (int) round($start + $k * self::MONTH);
        $this->subscription([101, 1, 1, 'USD', 'month', 'active', $t0, null]);
        $this->subscription([102, 1, 2, 'USD', 'month', 'canceled', $t0, $t0 + 70 * self::DAY]);
        $this->subscription([103, 1, 3, 'USD', 'month', 'active', $t0 - 300 * self::DAY, null]);
        $this->subscription([104, 1, 4, 'EUR', 'month', 'active', $t0, null]);
        $this->subscription([105, 1, 5, 'USD', 'week', 'active', $t0, null]);
        $this->subscription([107, 2, 7, 'USD', 'month', 'active', $t0, null]);
        $this->subscription([108, 1, 8, 'USD', 'month', 'trialing', $t0 - 2 * self::DAY, null]);
        $this->subscription([109, 1, 9, 'USD', 'year', 'canceled', $t0 - 400 * self::DAY, null,
            $t0 - 35 * self::DAY, 600.0]);
        $this->subscription([110, 1, 2, 'USD', 'month', 'active', self::$now + self::DAY, null]);
        // A trial that ended unpaid.
        $this->subscription([111, 1, 8, 'USD', 'month', 'canceled', self::$now - 100 * self::DAY,
            self::$now - 90 * self::DAY]);
        $events = [];
        for ($k = 0; $k < 6; $k++) {
            $events[] = [1, 1, 101, 'payment', 50, $month($t0, $k)];
        }
        $events[] = [1, 1, null, 'payment', 20, $t0 + 2 * self::DAY];
        $events[] = [1, 1, null, 'refund', -20, $t0 + 3 * self::DAY];
        $events[] = [1, 1, 101, 'payment', 50, self::$now + self::DAY];
        $trialStart = $t0 + 10 * self::DAY;
        $events[] = [1, 2, 102, 'payment', 50, $trialStart];
        $events[] = [1, 2, 102, 'payment', 50, $month($trialStart, 1)];
        for ($k = 0; $k < 3; $k++) {
            $events[] = [1, 3, 103, 'payment', 50, $month($t0, $k)];
        }
        $events[] = [1, 4, 104, 'payment', 45, $t0, 'EUR'];
        $events[] = [1, 5, 105, 'payment', 12, $t0];
        $events[] = [1, 6, null, 'payment', 30, $t0];
        $events[] = [1, 6, null, 'payment', 10, $t0 + self::DAY / 2];
        $events[] = [1, 6, null, 'payment', 25, $t0 + 40 * self::DAY];
        $events[] = [1, 6, null, 'chargeback', -5, $t0 + 41 * self::DAY];
        $events[] = [1, 6, null, 'payment', 15, $t0 + 90 * self::DAY];
        $events[] = [2, 7, 107, 'payment', 50, $t0];
        $events[] = [1, 9, 109, 'payment', 600, $t0 - 400 * self::DAY];
        $this->events($events);
    }

    public function testTheHistoryIsTheAccountsSubscriptionsAndBuyersInItsCurrency(): void
    {
        $this->seedBook();
        $t0 = self::$t0;
        $h = (new PaybackHistory($this->conn()))->read(1, 'USD', 'America/New_York', self::$now);

        self::assertSame(1, $h->otherCurrency);
        self::assertSame(1, $h->otherIntervals);
        // 101, 102 (after its trial), 103 (imported), 109 (annual); 108 never paid, 110 starts later.
        self::assertSame([1, 2, 3, 9], $h->subCustomer);

        // 101: billed from its first payment, the week's purchase and refund are its signals.
        self::assertSame([$t0, $t0, 0, false, 50.0, false, 1, true, 5],
            [$h->subStart[0], $h->subFrom[0], $h->subEnd[0], $h->subAnnual[0], $h->subFirst[0], $h->subTrial[0],
                $h->subOrders7[0], $h->subRefund7[0], $h->subSeason[0]]);
        // When in the week: the refund three days in, the other payment on day 2.
        self::assertSame([3 * self::DAY, [2]], [$h->subRefundAt[0], $h->subOrderDays[0]]);
        // 108 is still in its trial; 111's trial ended unpaid.
        self::assertSame([['start' => $t0 - 2 * self::DAY, 'annual' => false,
            'sources' => ['ppc_network' => 0, 'ppc_account' => 0, 'campaign' => 0]]], $h->pendingTrials);
        self::assertSame(1, $h->trialsUnpaid);
        self::assertSame([10, 2, 5], [$h->subSource['ppc_network'][0], $h->subSource['ppc_account'][0],
            $h->subSource['campaign'][0]], 'the first click\'s latest visit');
        $block = History::block($t0);
        self::assertSame([0 => 50.0, 1 => 50.0, 2 => 50.0, 3 => 50.0, 4 => 50.0, 5 => 50.0], $h->revenue[0][$block],
            'revenue after now is not read');

        // 102: a trial; it bills from its first payment and ends when canceled.
        self::assertSame([$t0 + 10 * self::DAY, true, $t0 + 70 * self::DAY, [0, 0, 0]],
            [$h->subStart[1], $h->subTrial[1], $h->subEnd[1],
                [$h->subSource['ppc_network'][1], $h->subSource['ppc_account'][1], $h->subSource['campaign'][1]]]);

        // 103: imported with its recent payments; billed from its start, observed from its first payment.
        self::assertSame([$t0 - 300 * self::DAY, $t0, false], [$h->subStart[2], $h->subFrom[2], $h->subTrial[2]]);

        // 109: annual, canceled with no cancellation time: it ended with its period.
        self::assertSame([true, 600.0, $t0 - 35 * self::DAY], [$h->subAnnual[3], $h->subFirst[3], $h->subEnd[3]]);
        self::assertSame([0 => 600.0], $h->revenue[1][History::block($t0 - 400 * self::DAY)]);

        // 6: a buyer. Day 0 is both purchases of the first day; another account's network and campaign name none.
        self::assertSame([6], $h->buyerCustomer);
        self::assertSame([$t0, [40, 90], [40.0, 25.0, 15.0], 5.0],
            [$h->buyerFirst[0], $h->buyerDays(0), $h->buyerValues(0), $h->buyerRefunded[0]]);
        self::assertSame([0, 3, 0], [$h->buyerSource['ppc_network'][0], $h->buyerSource['ppc_account'][0],
            $h->buyerSource['campaign'][0]]);
    }

    public function testABookPastTheCapIsReadAsTheSameSampleOfWholeCustomers(): void
    {
        $this->seedBook();
        $full = (new PaybackHistory($this->conn()))->read(1, 'USD', 'America/New_York', self::$now);
        self::assertSame(1.0, $full->sampled);
        // Subscriptions and buyers of this book are 10 (8 subscriptions, 2 customers buying without one): a cap of 5 reads half the buckets.
        $sample = (new PaybackHistory($this->conn(), 5))->read(1, 'USD', 'America/New_York', self::$now);
        $again = (new PaybackHistory($this->conn(), 5))->read(1, 'USD', 'America/New_York', self::$now);
        self::assertSame(0.5, $sample->sampled);
        self::assertSame([$sample->subCustomer, $sample->buyerCustomer], [$again->subCustomer, $again->buyerCustomer],
            'the same customers on every read');
        $read = array_merge($sample->subCustomer, $sample->buyerCustomer);
        self::assertLessThan(count($full->subCustomer) + count($full->buyerCustomer), count($read));
        // A customer read is read whole: every subscription of theirs the full read has, as it has them.
        foreach ($full->subCustomer as $i => $customer) {
            $j = array_search($customer, $sample->subCustomer, true);
            if ($j !== false) {
                self::assertSame([$full->subStart[$i], $full->subFirst[$i], $full->subEnd[$i]],
                    [$sample->subStart[$j], $sample->subFirst[$j], $sample->subEnd[$j]]);
            }
        }
        self::assertSame($full->paymentsByBlock, $sample->paymentsByBlock, 'the input checks read every customer');
        self::assertSame($full->refundsByBlock, $sample->refundsByBlock);
    }

    public function testAnAccountThatRecordsNoPaymentsBillsEachSubscriptionFromItsStart(): void
    {
        $t0 = self::$t0;
        $this->exec("INSERT INTO 202_customers (customer_id, user_id, primary_ref, first_seen_time, last_activity_time,
            created_at, updated_at) VALUES (1, 1, 'c1', $t0, $t0, $t0, $t0), (2, 1, 'c2', $t0, $t0, $t0, $t0)");
        $this->subscription([1, 1, 1, 'USD', 'month', 'active', $t0, null, 0, 40.0]);
        $this->subscription([2, 1, 2, 'USD', 'month', 'trialing', $t0, null]);
        $h = (new PaybackHistory($this->conn()))->read(1, 'USD', 'UTC', self::$now);
        self::assertSame([1], $h->subCustomer, 'a trial with no payment is not a subscriber');
        self::assertSame([$t0, 40.0, false], [$h->subStart[0], $h->subFirst[0], $h->subTrial[0]]);
    }

    public function testPaidLearningAndBenchmarkExcludeIneligibleCancellations(): void
    {
        $now = self::$now;
        $start = $now - 65 * self::DAY;
        $end = $now - 5 * self::DAY;
        $future = $now + 5 * self::DAY;
        $history = new PaybackHistory($this->conn());
        $measures = new PaybackMeasures($this->conn());
        $read = fn (): History => $history->read(1, 'USD', 'UTC', $now);
        $measured = fn (): array => $measures->subscriptions(1, 'ppc_network', 'USD', $now);

        $this->subscription([1, 1, 1, 'USD', 'month', 'active', $start, null, $future, 40.0]);
        $this->subscription([2, 1, 2, 'USD', 'month', 'canceled', $start, $future, $future, 40.0]);
        $this->exec("UPDATE 202_subscriptions SET status_before_cancel = 'active' WHERE subscription_id = 2");
        $baseline = $read();
        $baselineMeasures = $measured();
        self::assertSame([1, 2], $baseline->subCustomer);
        self::assertSame([0, 0], $baseline->subEnd, 'the scheduled paid cancellation is still observed');

        $this->subscription([3, 1, 3, 'USD', 'month', 'canceled', $start, $end, $end, 0.0]);
        $this->subscription([4, 1, 4, 'USD', 'month', 'canceled', $start, $end, $end, 40.0]);
        $this->subscription([5, 1, 5, 'USD', 'month', 'canceled', $end, $end, $end, 40.0]);
        $this->subscription([6, 1, 6, 'USD', 'month', 'canceled', $start, $end, $end, 40.0]);
        $this->subscription([7, 1, 7, 'USD', 'month', 'canceled', $start, $future, $future, 40.0]);
        $this->exec("UPDATE 202_subscriptions SET status_before_cancel = 'paused' WHERE subscription_id = 4");
        $this->exec("UPDATE 202_subscriptions SET status_before_cancel = 'active' WHERE subscription_id = 5");
        $this->exec("UPDATE 202_subscriptions SET status_before_cancel = 'trialing' WHERE subscription_id IN (6, 7)");

        $assertPaidFigures = static function (History $h) use ($baseline): void {
            self::assertSame($baseline->subCustomer, $h->subCustomer);
            self::assertSame($baseline->subEnd, $h->subEnd);
            self::assertSame(Subscriptions::recentRenewals($baseline), Subscriptions::recentRenewals($h));
            $before = PaybackLifetimeFigures::of($baseline, [])['figures'];
            $after = PaybackLifetimeFigures::of($h, [])['figures'];
            foreach (['churn', 'paying_customers', 'revenue_kept_12'] as $metric) {
                self::assertSame($before[$metric], $after[$metric]);
            }
        };
        $noFeed = $read();
        $assertPaidFigures($noFeed);
        self::assertSame($baselineMeasures, $measured());
        self::assertSame(1, $noFeed->trialsUnpaid);
        self::assertCount(1, $noFeed->pendingTrials);

        $this->events([
            [1, 1, 1, 'payment', 40, $start],
            [1, 2, 2, 'payment', 40, $start],
            [1, 4, 4, 'payment', 40, $start],
            [1, 5, 5, 'payment', 40, $end],
        ]);
        $withFeed = $read();
        $assertPaidFigures($withFeed);
        self::assertSame($baselineMeasures, $measured());
        self::assertSame(1, $withFeed->trialsUnpaid);
        self::assertCount(1, $withFeed->pendingTrials);
    }

    public function testBillingSweepPreservesLearnedTrialsAndSharedPaidExposure(): void
    {
        $now = time();
        $start = $now - 90 * self::DAY;
        $soon = $now - 5 * self::DAY;
        $lapsed = $now - 40 * self::DAY;
        $future = $now + 5 * self::DAY;
        $conn = $this->conn();
        $repository = new MysqlSubscriptionRepository($conn, new MysqlCustomerRepository($conn));
        $history = new PaybackHistory($this->conn());
        $measures = new PaybackMeasures($this->conn());
        $read = fn (): History => $history->read(1, 'USD', 'UTC', $now + 5);

        $create = static function (string $id, string $status, int $end) use ($repository, $start): void {
            $repository->upsert(1, [
                'external_sub_id' => $id,
                'customer_ref' => $id,
                'status' => $status,
                'amount' => 40,
                'currency' => 'USD',
                'started_at' => $start,
                'current_period_start' => $start,
                'current_period_end' => $end,
                'grace_days' => 0,
            ]);
        };
        for ($i = 0; $i < 24; $i++) {
            $create('paid-' . $i, 'active', $future);
        }
        $baseline = $read();
        $baselinePaid = $measures->subscriptions(1, 'ppc_network', 'USD', $now + 5);
        $baselineFigures = PaybackLifetimeFigures::of($baseline, [])['figures'];
        self::assertSame(24, $baselineFigures['paying_customers']);
        self::assertNotNull($baselineFigures['churn']['2-3']);

        $create('paused-direct', 'paused', $lapsed);
        $create('trial-direct', 'trialing', $lapsed);
        $create('paused-staged', 'paused', $soon);
        $create('trial-staged', 'trialing', $soon);
        $sweep = (new LtvMaintenance($this->conn()))->run($now + 60, [LtvMaintenance::SWEEP]);
        self::assertSame([2, 2, []], [$sweep['past_due'], $sweep['canceled'], $sweep['failed']]);
        $intermediate = $read();
        self::assertSame($baseline->subCustomer, $intermediate->subCustomer);
        self::assertSame(1, $intermediate->trialsUnpaid);
        self::assertCount(1, $intermediate->pendingTrials);
        self::assertSame($baselinePaid, $measures->subscriptions(1, 'ppc_network', 'USD', $now + 5));

        $create('paused-staged', 'past_due', $soon);
        $create('trial-staged', 'past_due', $soon);
        $refreshed = $read();
        self::assertSame($intermediate->pendingTrials, $refreshed->pendingTrials);
        self::assertSame($baseline->subCustomer, $refreshed->subCustomer);
        self::assertSame($baselinePaid, $measures->subscriptions(1, 'ppc_network', 'USD', $now + 5));

        $this->exec("UPDATE 202_subscriptions SET current_period_end = $lapsed WHERE user_id = 1 AND status = 'past_due'");
        $sweep = (new LtvMaintenance($this->conn()))->run($now + 60, [LtvMaintenance::SWEEP]);
        self::assertSame([0, 2, []], [$sweep['past_due'], $sweep['canceled'], $sweep['failed']]);
        $after = $read();
        self::assertSame(2, $after->trialsUnpaid);
        self::assertSame([], $after->pendingTrials);
        self::assertSame($baseline->subCustomer, $after->subCustomer);
        self::assertSame(Subscriptions::recentRenewals($baseline), Subscriptions::recentRenewals($after));
        self::assertSame($baselineFigures, PaybackLifetimeFigures::of($after, [])['figures']);
        self::assertSame($baselinePaid, $measures->subscriptions(1, 'ppc_network', 'USD', $now + 5));
    }

    public function testTheStoreKeepsAFittedModelThroughAFailure(): void
    {
        $store = new PaybackLearningStore($this->conn());
        self::assertNull($store->read(1, 'USD'));
        $store->saveFailed(1, 'USD', 'No luck.', 1000);
        $failed = $store->read(1, 'USD');
        self::assertSame(['failed', 'The last fit failed: No luck.', null, 1000, 1, 'No luck.', 1000],
            [$failed['status'], $failed['message'], $failed['model'], $failed['fitted_at'], $failed['failures'],
                $failed['failure'], $failed['tried_at']]);

        $model = ['version' => PaybackLearner::MODEL_VERSION, 'now' => 1900, 'weights' => [0.5, 1.0], 'z' => 0.0];
        $store->saveFitted(1, 'USD', $model, 2000, 1.234);
        $fitted = $store->read(1, 'USD');
        self::assertSame(['fitted', null, 'USD', PaybackLearner::MODEL_VERSION, 2000, 1900, 1.23, $model],
            [$fitted['status'], $fitted['message'], $fitted['currency'], $fitted['model_version'], $fitted['fitted_at'],
                $fitted['data_through'], $fitted['fit_seconds'], $fitted['model']]);

        self::assertSame([0, null], [$fitted['failures'], $fitted['failure']], 'a fit clears the failures');

        $store->saveFailed(1, 'USD', 'Later failure.', 3000);
        $store->saveFailed(1, 'USD', 'Again.', 4000);
        $kept = $store->read(1, 'USD');
        self::assertSame(array_diff_key($fitted, ['tried_at' => 0, 'failures' => 0, 'failure' => 0]),
            array_diff_key($kept, ['tried_at' => 0, 'failures' => 0, 'failure' => 0]),
            'a failed refresh never takes away a model that worked');
        self::assertSame([4000, 2, 'Again.'], [$kept['tried_at'], $kept['failures'], $kept['failure']],
            'it is counted beside it, with the last reason');

        // Another currency and another account are other rows; currency is compared exactly.
        self::assertNull($store->read(1, 'EUR'));
        self::assertNull($store->read(1, 'usd'));
        self::assertNull($store->read(2, 'USD'));

        $this->exec("UPDATE 202_payback_learning SET model = '{not json' WHERE user_id = 1");
        $this->expectException(\UnexpectedValueException::class);
        $store->read(1, 'USD');
    }

    public function testTheMaintenanceRefitsAccountsWithRevenueLeastRecentlyTriedFirst(): void
    {
        $this->events([[1, 1, null, 'payment', 10, 100], [2, 1, null, 'payment', 10, 100], [3, 1, null, 'payment', 10, 100],
            [4, 1, null, 'payment', 10, 100]]);
        foreach ([1, 2, 3, 4, 5] as $u) {
            $this->exec("INSERT INTO 202_users (user_id, user_name, user_pass, user_email, user_dash_email,
                user_time_register, install_hash, user_hash) VALUES ($u, 'u$u', '', '', '', 0, '', '')");
        }
        $store = new PaybackLearningStore($this->conn());
        $model = ['now' => 1];
        $store->saveFitted(2, 'USD', $model, 5000, 1.0);
        $store->saveFitted(3, 'USD', $model, 9500, 1.0);
        $store->saveFitted(4, 'USD', $model, 9600, 1.0);
        $this->exec('UPDATE 202_payback_learning SET model_version = model_version - 1 WHERE user_id = 4');
        // 5 has no revenue; 3 is fitted after the cut; 4's is of an older version.
        self::assertSame([1, 2, 4], $store->due(9000, 9700, 10));
        self::assertSame([1], $store->due(9000, 9700, 1));
        // 2's refit failed: its old model stays due after an hour, behind the accounts not tried since.
        $store->saveFailed(2, 'USD', 'No luck.', 9700);
        self::assertSame([1, 4], $store->due(9000, 9700 + 3600 - PaybackLearningStore::BACKOFF_SLACK_SECONDS - 1, 10));
        self::assertSame([1, 4, 2], $store->due(9000, 9700 + 3600 - PaybackLearningStore::BACKOFF_SLACK_SECONDS, 10));
        self::assertSame(5000, $store->read(2, 'USD')['fitted_at']);
    }

    public function testAFailingAccountWaitsAnHourThenTwiceAsLongAfterEachFailureUpToADay(): void
    {
        $this->events([[1, 1, null, 'payment', 10, 100]]);
        $this->exec("INSERT INTO 202_users (user_id, user_name, user_pass, user_email, user_dash_email,
            user_time_register, install_hash, user_hash) VALUES (1, 'u1', '', '', '', 0, '', '')");
        $store = new PaybackLearningStore($this->conn());
        $slack = PaybackLearningStore::BACKOFF_SLACK_SECONDS;
        $expected = [1 => 3600, 2 => 7200, 3 => 14400, 4 => 28800, 5 => 57600, 6 => 86400, 7 => 86400, 12 => 86400];
        $at = 1_000_000;
        for ($n = 1; $n <= 12; $n++) {
            $store->saveFailed(1, 'USD', 'No luck.', $at);
            if (!isset($expected[$n])) {
                continue;
            }
            self::assertSame($expected[$n], PaybackLearningStore::backoffSeconds($n), "the rule after $n");
            // The SQL waits exactly as long as the rule says, to the second.
            self::assertSame([], $store->due($at, $at + $expected[$n] - $slack - 1, 10), "still waiting after $n");
            self::assertSame([1], $store->due($at, $at + $expected[$n] - $slack, 10), "due again after $n");
        }
        self::assertSame(0, PaybackLearningStore::backoffSeconds(0));
        $read = $store->read(1, 'USD');
        self::assertSame(12, $read['failures']);
        $failure = PaybackLearning::lastFailure($read);
        self::assertSame(['Last fit failed: No luck.', 12, $at + 86400],
            [$failure['message'], $failure['failures'], $failure['next_attempt_at']]);
        // A fit that works clears the count: nothing more to wait for.
        $store->saveFitted(1, 'USD', ['now' => $at], $at + 10, 1.0);
        self::assertNull(PaybackLearning::lastFailure($store->read(1, 'USD')));
    }

    public function testAFitThatEndsTheProcessIsCountedAndWaitsItsBackoff(): void
    {
        $this->events([[1, 1, null, 'payment', 10, 100]]);
        $this->exec("INSERT INTO 202_users (user_id, user_name, user_pass, user_email, user_dash_email,
            user_time_register, install_hash, user_hash) VALUES (1, 'u1', '', '', '', 0, '', '')");
        $store = new PaybackLearningStore($this->conn());
        $at = 1_000_000;
        self::assertSame([1], $store->due($at, $at, 10));
        // The fit starts and the process dies (out of memory): nothing runs after its mark.
        $store->markRunning(1, 'USD', PaybackLearningStore::BY_MAINTENANCE, $at);
        $read = $store->read(1, 'USD');
        self::assertSame([1, $at, PaybackLearningStore::UNFINISHED], [$read['failures'], $read['tried_at'], $read['failure']]);
        self::assertSame([], $store->due($at, $at + 3600 - PaybackLearningStore::BACKOFF_SLACK_SECONDS - 1, 10),
            'it does not come first again the next hour');
        self::assertSame([1], $store->due($at, $at + 3600 - PaybackLearningStore::BACKOFF_SLACK_SECONDS, 10));
        self::assertStringContainsString('did not finish', PaybackLearning::lastFailure($read)['message']);
        // A fit that fails is counted once, with its reason; one that works clears the count.
        $store->markRunning(1, 'USD', PaybackLearningStore::BY_MAINTENANCE, $at + 3600);
        $store->saveFailed(1, 'USD', 'No luck.', $at + 3600, true);
        self::assertSame([2, 'No luck.'], [$store->read(1, 'USD')['failures'], $store->read(1, 'USD')['failure']]);
        $store->markRunning(1, 'USD', PaybackLearningStore::BY_MAINTENANCE, $at + 3 * 3600);
        $store->saveFitted(1, 'USD', ['now' => $at], $at + 3 * 3600, 1.0);
        self::assertSame(0, $store->read(1, 'USD')['failures']);
    }

    public function testOneFitPerAccountRunsAtATimeAndASecondIsRefusedNamingTheFirst(): void
    {
        $this->seedBook();
        $this->account();
        $refresh = new PaybackLearningRefresh($this->conn());
        $other = $this->secondConnection();
        try {
            $name = $refresh->lockName(1);
            self::assertSame('1', (string) $other->query("SELECT GET_LOCK('$name', 0)")->fetch_row()[0]);
            (new PaybackLearningStore(new Connection($other)))->markRunning(1, 'USD',
                PaybackLearningStore::BY_MAINTENANCE, self::$now - 30);
            try {
                $refresh->refresh(1, self::$now);
                self::fail('A second fit of the same account does not start');
            } catch (FitAlreadyRunning $e) {
                self::assertSame([PaybackLearningStore::BY_MAINTENANCE, self::$now - 30], [$e->by, $e->since]);
                self::assertStringContainsString('started by the hourly maintenance at '
                    . gmdate('Y-m-d H:i:s', self::$now - 30) . ' UTC', $e->getMessage());
            }
            try {
                (new PaybackController(self::$db, 1))->refreshLearning([], [], self::$now);
                self::fail('The API refuses it');
            } catch (ConflictException $e) {
                self::assertSame(409, $e->getCode());
                self::assertStringContainsString('the hourly maintenance', $e->getMessage());
                self::assertSame(['running_by' => 'maintenance', 'running_since' => self::$now - 30], $e->getDetails());
            }
            // The maintenance leaves the account to the fit already running.
            self::assertSame(['fitted' => 0, 'failed' => 0], $refresh->due(self::$now, time() + 30));
            $read = (new PaybackLearningStore($this->conn()))->read(1, 'USD');
            self::assertSame([PaybackLearningStore::PENDING, 1], [$read['status'], $read['failures']],
                'the running fit is counted from its start; a refused one records nothing more');
            self::assertSame('none', PaybackLearning::status($read, ['currency' => 'USD', 'now' => self::$now])['status']);
            // Once the first ends, the next one runs.
            $other->query("SELECT RELEASE_LOCK('$name')");
            self::assertSame('fitted', $refresh->refresh(1, self::$now)['status']);
            self::assertSame(['by' => null, 'since' => null],
                (new PaybackLearningStore($this->conn()))->running(1, 'USD'), 'the mark goes with the fit');
        } finally {
            $other->close();
        }
    }

    public function testAFitIsBoundByItsTimeBudgetAndARunOutBudgetIsAFailureNamedAsSuch(): void
    {
        $this->seedBook();
        $this->account();
        $refresh = new PaybackLearningRefresh($this->conn());
        $spent = new FitDeadline(microtime(true) - 1, PaybackLearningRefresh::BUDGET_SECONDS);
        try {
            $refresh->refresh(1, self::$now, PaybackLearningStore::BY_REQUEST, $spent);
            self::fail('A fit past its deadline stops');
        } catch (FitTimedOut $e) {
            self::assertSame(PaybackLearningRefresh::BUDGET_SECONDS, $e->deadline->budget);
        }
        $read = (new PaybackLearningStore($this->conn()))->read(1, 'USD');
        self::assertSame(['failed', 1, 'it took longer than its ' . PaybackLearningRefresh::BUDGET_SECONDS
            . '-second budget.'], [$read['status'], $read['failures'], $read['failure']]);
        self::assertSame('Last fit failed: it took longer than its ' . PaybackLearningRefresh::BUDGET_SECONDS
            . '-second budget.', PaybackLearning::status($read, ['currency' => 'USD', 'now' => self::$now])
            ['last_failure']['message']);

        // Cut short by the maintenance's own budget, not its own: not counted.
        $short = new FitDeadline(microtime(true) - 1, PaybackLearningRefresh::BUDGET_SECONDS, false);
        try {
            $refresh->refresh(1, self::$now + 10, PaybackLearningStore::BY_MAINTENANCE, $short);
            self::fail('A fit past its deadline stops');
        } catch (FitTimedOut) {
        }
        $after = (new PaybackLearningStore($this->conn()))->read(1, 'USD');
        self::assertSame([1, $read['tried_at'], $read['failure']], [$after['failures'], $after['tried_at'], $after['failure']],
            'its start\'s count is taken back, and it is still the least recently tried');

        // A request's own fit has the whole budget: this book fits well within it.
        $fit = $refresh->refresh(1, self::$now + 20);
        self::assertSame('fitted', $fit['status']);
        self::assertLessThan(PaybackLearningRefresh::BUDGET_SECONDS, $fit['fit_seconds']);
    }

    public function testARefreshFitsTheAccountInItsCurrencyAndAFailureIsRecorded(): void
    {
        $this->seedBook();
        $this->exec("INSERT INTO 202_users (user_id, user_name, user_pass, user_email, user_dash_email, user_time_register,
            install_hash, user_hash, user_timezone) VALUES (1, 'u1', '', '', '', 0, '', '', 'America/New_York')");
        $this->exec("INSERT INTO 202_users_pref (user_id, user_account_currency) VALUES (1, 'usd')");
        $refresh = new PaybackLearningRefresh($this->conn());
        self::assertSame(['USD', 'America/New_York'], $refresh->account(1));

        $fit = $refresh->refresh(1, self::$now);
        self::assertSame(['fitted', 'USD', self::$now], [$fit['status'], $fit['currency'], $fit['fitted_at']]);
        $stored = (new PaybackLearningStore($this->conn()))->read(1, 'USD');
        self::assertSame('fitted', $stored['status']);
        self::assertSame([4, 3, 1, 1, 1], [$stored['model']['counts']['subscriptions'],
            $stored['model']['counts']['monthly'], $stored['model']['counts']['annual'],
            $stored['model']['counts']['buyers'], $stored['model']['counts']['other_intervals']]);
        self::assertSame([], (new PaybackLearningStore($this->conn()))->due(self::$now - 60, self::$now, 10));

        $broken = new PaybackLearningRefresh($this->conn(), new PriorChain(new DefaultPrior(), new class () implements PriorSource {
            public function name(): string
            {
                return 'broken';
            }

            public function churnCurve(): ?array
            {
                throw new \RuntimeException('broken prior');
            }

            public function repeatPurchases(): ?array
            {
                throw new \RuntimeException('broken prior');
            }

            public function spend(): ?array
            {
                throw new \RuntimeException('broken prior');
            }
        }));
        $thrown = null;
        try {
            $broken->refresh(1, self::$now + 100);
        } catch (\RuntimeException $e) {
            $thrown = $e->getMessage();
        }
        self::assertSame('broken prior', $thrown, 'A failed fit is thrown');
        // The fitted model stays; the failure is counted beside it.
        $after = (new PaybackLearningStore($this->conn()))->read(1, 'USD');
        self::assertSame(array_replace($stored, ['tried_at' => self::$now + 100, 'failures' => 1,
            'failure' => 'an unexpected error; the server\'s error log has the details.']), $after);

        $this->exec('DELETE FROM 202_payback_learning');
        $thrown = null;
        try {
            $broken->refresh(1, self::$now + 200);
        } catch (\RuntimeException $e) {
            $thrown = $e->getMessage();
        }
        self::assertSame('broken prior', $thrown);
        $failed = (new PaybackLearningStore($this->conn()))->read(1, 'USD');
        self::assertSame(['failed', null], [$failed['status'], $failed['model']]);
        self::assertStringNotContainsString('broken prior', (string) $failed['message'], 'the error stays in the log');
        self::assertSame('an unexpected error; the server\'s error log has the details.', $failed['failure']);
        // The hourly maintenance logs the failure and goes on.
        $this->exec('DELETE FROM 202_payback_learning');
        $log = ini_set('error_log', '/dev/null');
        try {
            self::assertSame(['fitted' => 0, 'failed' => 1], $broken->due(self::$now + 300, time() + 30));
        } finally {
            ini_set('error_log', (string) $log);
        }
    }
    public function testAFitThatCannotBeSavedIsAFailedFit(): void
    {
        $this->seedBook();
        $this->exec("INSERT INTO 202_users (user_id, user_name, user_pass, user_email, user_dash_email, user_time_register,
            install_hash, user_hash, user_timezone) VALUES (1, 'u1', '', '', '', 0, '', '', 'UTC')");
        $this->exec("INSERT INTO 202_users_pref (user_id, user_account_currency) VALUES (1, 'USD')");
        $this->exec('DROP TRIGGER IF EXISTS p202_test_refuse_fitted');
        $this->exec("CREATE TRIGGER p202_test_refuse_fitted BEFORE INSERT ON 202_payback_learning FOR EACH ROW
            BEGIN IF NEW.status = 'fitted' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF; END");
        try {
            $refresh = new PaybackLearningRefresh($this->conn());
            $thrown = null;
            try {
                $refresh->refresh(1, self::$now);
            } catch (\Throwable $e) {
                $thrown = $e;
            }
            self::assertInstanceOf(QueryException::class, $thrown, 'a model that was not saved is not a fit');
            self::assertStringContainsString('refused', $thrown->getMessage());
            $stored = (new PaybackLearningStore($this->conn()))->read(1, 'USD');
            self::assertSame(['failed', null, 1, 'a database query failed; the server\'s error log has the details.'],
                [$stored['status'], $stored['model'], $stored['failures'], $stored['failure']]);
            self::assertSame(self::$now, $stored['tried_at']);

            $log = ini_set('error_log', '/dev/null');
            try {
                self::assertSame(['fitted' => 0, 'failed' => 1], $refresh->due(self::$now + 2 * self::DAY, time() + 30));
            } finally {
                ini_set('error_log', (string) $log);
            }
            self::assertSame(2, (new PaybackLearningStore($this->conn()))->read(1, 'USD')['failures']);
        } finally {
            $this->exec('DROP TRIGGER IF EXISTS p202_test_refuse_fitted');
        }
    }

    public function testDaysWithClicksAndNoCostInTheRangeLeaveASourceWithoutLearnedRatios(): void
    {
        $this->seedBook();
        $this->account();
        (new PaybackLearningRefresh($this->conn()))->refresh(1, self::$now);
        $from = self::utc('2026-11-01 00:00');
        // Account 1 has cost on its first day only, and 20 clicks on each of
        // three more; account 2 has cost on every day it had clicks.
        $rows = [];
        $click = 900000;
        foreach ([[1, 0, 2.5], [1, 3, 0.0], [1, 5, 0.0], [1, 6, 0.0], [2, 0, 1.0], [2, 4, 1.0]] as [$acct, $day, $cpc]) {
            for ($k = 0; $k < 20; $k++) {
                $rows[] = sprintf('(1, %d, %d, 0, %d, 10, 0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 0, 0, 0, %s)', ++$click,
                    $from + $day * self::DAY + 3600 + $k, $acct, number_format($cpc, 5, '.', ''));
            }
        }
        $this->exec('INSERT INTO 202_dataengine (user_id, click_id, click_time, aff_campaign_id, ppc_account_id,
            ppc_network_id, landing_page_id, keyword_id, ip_id, click_referer_site_url_id, device_id, click_filtered,
            click_bot, click_lead, clicks, click_out, leads, payout, income, cost) VALUES ' . implode(', ', $rows));

        $answer = (new PaybackController(self::$db, 1))->payback(['by' => 'ppc_account', 'gross_margin_pct' => '80',
            'time_from' => (string) $from, 'time_to' => (string) self::utc('2026-11-10 23:59')], self::$now);
        $rows = array_column($answer['data'], null, 'id');
        self::assertEqualsWithDelta(50.0, $rows[1]['spend'], 1e-9);
        self::assertSame('3 of the 4 days it had clicks in this range have no cost recorded (the first on 2026-11-04,'
            . ' the last on 2026-11-07), 60 of its 80 clicks: its cost per customer would read as lower than it is.',
            $rows[1]['problems']['partial_cost']);
        self::assertNull($rows[1]['cac']);
        self::assertNull($rows[1]['ltv_cac']);
        self::assertNull($rows[1]['verdict']);
        self::assertSame(['cause' => 'partial_costs', 'decision' => PaybackLearning::RATIOS],
            $rows[1]['learning']['problem_decisions']['partial_cost']);
        self::assertArrayNotHasKey('partial_cost', $rows[2]['problems'] ?? []);
    }

    public function testARangeTooLongForOneCostSeriesIsReadSourceBySource(): void
    {
        $this->seedBook();
        $this->account();
        (new PaybackLearningRefresh($this->conn()))->refresh(1, self::$now);
        // Two accounts with clicks on each of 1,100 days: 2,200 day buckets, more than one series carries, and
        // the cut series runs oldest first. Account 1's last three days have no cost: only its own series sees them.
        $days = 1100;
        $from = self::utc('2026-11-30 00:00') - ($days - 1) * self::DAY;
        $rows = [];
        $click = 950000;
        for ($day = 0; $day < $days; $day++) {
            foreach ([1, 2] as $acct) {
                $cost = $acct === 1 && $day >= $days - 3 ? 0.0 : 1.0;
                $rows[] = sprintf('(1, %d, %d, 0, %d, 10, 0, 0, 0, 0, 0, 0, 0, 0, 6, 6, 0, 0, 0, %s)', ++$click,
                    $from + $day * self::DAY + 3600, $acct, number_format($cost, 5, '.', ''));
            }
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            $this->exec('INSERT INTO 202_dataengine (user_id, click_id, click_time, aff_campaign_id, ppc_account_id,
                ppc_network_id, landing_page_id, keyword_id, ip_id, click_referer_site_url_id, device_id, click_filtered,
                click_bot, click_lead, clicks, click_out, leads, payout, income, cost) VALUES ' . implode(', ', $chunk));
        }
        $series = (new ReportsController(self::$db, 1))->timeseries(['time_from' => (string) $from,
            'time_to' => (string) self::utc('2026-11-30 23:59'), 'interval' => 'day', 'group_by' => 'ppc_account']);
        self::assertTrue($series['truncated'], 'the whole series is cut');

        $answer = (new PaybackController(self::$db, 1))->payback(['by' => 'ppc_account', 'gross_margin_pct' => '80',
            'time_from' => (string) $from, 'time_to' => (string) self::utc('2026-11-30 23:59')], self::$now);
        $rows = array_column($answer['data'], null, 'id');
        self::assertSame('3 of the 1100 days it had clicks in this range have no cost recorded (the first on 2026-11-28,'
            . ' the last on 2026-11-30), 18 of its 6600 clicks: its cost per customer would read as lower than it is.',
            $rows[1]['problems']['partial_cost'] ?? null);
        self::assertNull($rows[1]['ltv_cac']);
        self::assertArrayNotHasKey('partial_cost', $rows[2]['problems'] ?? []);
    }
}
