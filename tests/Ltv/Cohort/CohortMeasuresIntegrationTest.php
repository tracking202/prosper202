<?php

declare(strict_types=1);

namespace Tests\Ltv\Cohort;

use Api\V3\Controllers\CohortCurvesController;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Ltv\Cohort\CohortMeasures;

/**
 * CohortMeasures' SQL on a real server (CLAUDE.md #9), and GET
 * /reports/cohort-curves over it: a customer's cohort is the month of their
 * first payment in the account's zone (#29), they stay active through what a
 * subscription covers, refunds subtract and other currencies are counted, a
 * customer's source is their first click's latest visit, a dimension row of
 * another account names no source (#27), and merged customers, customers who
 * never paid and other accounts' rows are left out.
 *
 * Skips unless P202_TEST_DB_HOST names a server; it drops and recreates
 * tables, so point P202_TEST_DB_NAME at a scratch database.
 *
 * @group integration
 */
final class CohortMeasuresIntegrationTest extends TestCase
{
    private const ZONE = 'Asia/Kolkata';

    private static ?\mysqli $db = null;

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
        require_once __DIR__ . '/../../../202-config/static-endpoint-helpers.php';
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
            '202_ppc_accounts', '202_ppc_networks', '202_aff_campaigns', '202_users_pref', '202_users',
            ] as $table
        ) {
            // Other tables' foreign keys name 202_users, so it is emptied row by row.
            $this->exec(str_starts_with($table, '202_users') ? "DELETE FROM $table" : "TRUNCATE TABLE $table");
        }
        $this->seed();
    }

    private static function utc(string $utc): int
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->getTimestamp();
    }

    private static function local(string $local): int
    {
        return (new \DateTimeImmutable($local, new \DateTimeZone(self::ZONE)))->getTimestamp();
    }

    private static function key(string $month): int
    {
        [$y, $m] = array_map('intval', explode('-', $month));

        return $y * 12 + $m - 1;
    }

    private function exec(string $sql): void
    {
        self::assertTrue(self::$db->query($sql), $sql);
    }

    private function seed(): void
    {
        $t = self::utc('2026-06-01 12:00');
        $this->exec("INSERT INTO 202_users (user_id, user_name, user_timezone) VALUES (1, 'one', '" . self::ZONE
            . "'), (2, 'two', 'UTC')");
        $this->exec("INSERT INTO 202_users_pref (user_id, user_account_currency) VALUES (1, 'USD'), (2, 'USD')");
        // Networks 10 and 20 are account 1's; 99 is account 2's, named by
        // account 1's account 3, so a click through it names no network.
        $this->exec("INSERT INTO 202_ppc_networks (ppc_network_id, user_id, ppc_network_name, ppc_network_time) VALUES
            (10, 1, 'Search', $t), (20, 1, 'Social', $t), (99, 2, 'Theirs', $t)");
        $this->exec("INSERT INTO 202_ppc_accounts
                (ppc_account_id, user_id, ppc_network_id, ppc_account_name, ppc_account_time) VALUES
            (1, 1, 10, 'Search main', $t), (2, 1, 20, 'Social main', $t), (3, 1, 99, 'Odd one', $t)");
        // Click 1 came back through Social: its latest visit is the source.
        $this->exec("INSERT INTO 202_clicks (click_id, user_id, ppc_account_id, click_time) VALUES
            (1, 1, 1, $t), (1, 1, 2, " . ($t + 100) . "), (2, 1, 2, $t), (3, 1, 3, $t), (4, 1, 1, $t)");
        $this->exec("INSERT INTO 202_click_latest_visits (click_id, click_time) VALUES (1, " . ($t + 100) . "),"
            . " (2, $t), (3, $t), (4, $t)");

        // 1: monthly payments July to September (the first at 20:00 UTC on
        //    June 30, which is July in Kolkata), no subscription.
        // 2: an active subscription, so active through today; a refund and a
        //    payment in euros in August.
        // 3: a subscription canceled with its period ending in October; account
        //    2's subscription naming customer 3 changes nothing.
        // 4: no click; a trial only after its one payment.
        // 5: first paid before the window. 6: merged into 5. 7: account 2's.
        // 8: only a refund, so never a paying customer.
        $this->exec("INSERT INTO 202_customers (customer_id, user_id, merged_into_customer_id, primary_ref,
                first_seen_time, last_activity_time, first_click_id, created_at, updated_at) VALUES
            (1, 1, NULL, 'c1', $t, $t, 1, $t, $t), (2, 1, NULL, 'c2', $t, $t, 2, $t, $t),
            (3, 1, NULL, 'c3', $t, $t, 3, $t, $t), (4, 1, NULL, 'c4', $t, $t, NULL, $t, $t),
            (5, 1, NULL, 'c5', $t, $t, 4, $t, $t), (6, 1, 5, 'c6', $t, $t, 4, $t, $t),
            (7, 2, NULL, 'c7', $t, $t, 4, $t, $t), (8, 1, NULL, 'c8', $t, $t, 4, $t, $t)");

        $now = self::utc('2026-12-15 12:00');
        $end3 = self::utc('2026-10-20 12:00');
        $this->exec("INSERT INTO 202_subscriptions (subscription_id, user_id, customer_id, external_sub_id, currency,
                billing_interval, billing_interval_count, status, mrr, started_at, current_period_start,
                current_period_end, canceled_at, created_at, updated_at) VALUES
            (1, 1, 2, 's1', 'USD', 'month', 1, 'active', 30, $t, $now, $now, NULL, $t, $t),
            (2, 1, 3, 's2', 'USD', 'month', 1, 'canceled', 40, $t, $end3, $end3, $end3, $t, $t),
            (3, 2, 3, 's3', 'USD', 'month', 1, 'active', 99, $t, $now, $now, NULL, $t, $t),
            (4, 1, 4, 's4', 'USD', 'month', 1, 'trialing', 0, $t, $now, $now, NULL, $t, $t)");

        $events = [
            [1, 1, 1, 'purchase', 50, 'USD', '2026-06-30 20:00'],
            [2, 1, 1, 'renewal', 50, 'USD', '2026-08-15 12:00'],
            [3, 1, 1, 'renewal', 50, 'USD', '2026-09-15 12:00'],
            [4, 1, 2, 'purchase', 100, 'USD', '2026-07-10 12:00'],
            [5, 1, 2, 'refund', -20, 'USD', '2026-08-03 12:00'],
            [6, 1, 2, 'one_time', 30, 'EUR', '2026-08-20 12:00'],
            [7, 1, 2, 'renewal', 30, 'USD', '2026-10-15 12:00'],
            [8, 1, 2, 'renewal', 30, 'USD', '2026-11-15 12:00'],
            [9, 1, 2, 'renewal', 30, 'USD', '2026-12-02 12:00'],
            [10, 1, 3, 'purchase', 40, 'USD', '2026-07-20 12:00'],
            [11, 1, 3, 'renewal', 40, 'USD', '2026-08-20 12:00'],
            [12, 1, 3, 'renewal', 40, 'USD', '2026-09-20 12:00'],
            [13, 1, 4, 'one_time', 25, 'USD', '2026-08-05 12:00'],
            [14, 1, 5, 'purchase', 60, 'USD', '2026-04-15 12:00'],
            [15, 1, 6, 'purchase', 60, 'USD', '2026-07-15 12:00'],
            [16, 2, 7, 'purchase', 70, 'USD', '2026-07-15 12:00'],
            [17, 1, 8, 'refund', -10, 'USD', '2026-07-15 12:00'],
        ];
        $rows = [];
        foreach ($events as [$id, $user, $customer, $type, $amount, $currency, $when]) {
            $at = self::utc($when);
            $rows[] = "($id, $user, $customer, '$type', $amount, '$currency', $at, 'api', $at)";
        }
        $this->exec('INSERT INTO 202_revenue_events (event_id, user_id, customer_id, event_type, amount, currency,
                occurred_at, source, created_at) VALUES ' . implode(', ', $rows));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function sorted(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int => json_encode($a) <=> json_encode($b));

        return $rows;
    }

    public function testCustomersByFirstPaymentAndLastActiveMonth(): void
    {
        $measures = new CohortMeasures(new Connection(self::$db));
        $now = self::utc('2026-12-15 12:00');
        $rows = $measures->customers(1, null, self::ZONE, self::local('2026-06-01'), self::local('2026-12-01'), $now);

        $row = static fn (string $cohort, string $last): array => ['id' => null, 'name' => null,
            'cohort' => self::key($cohort), 'last' => self::key($last), 'customers' => 1];
        self::assertSame(self::sorted([
            $row('2026-07', '2026-09'),
            $row('2026-07', '2026-12'),
            $row('2026-07', '2026-10'),
            $row('2026-08', '2026-08'),
        ]), self::sorted($rows));

        // In UTC customer 1's first payment is in June.
        $utc = $measures->customers(1, null, 'UTC', self::utc('2026-06-01'), self::utc('2026-12-01'), $now);
        self::assertContains($row('2026-06', '2026-09'), $utc);
    }

    public function testAFutureRenewalDoesNotChangeRetentionBeforeItOccurs(): void
    {
        $controller = new CohortCurvesController(self::$db, 1);
        $now = self::utc('2026-12-15 12:00');
        $baseline = $controller->curves(['months' => '6'], $now);
        $renewal = self::utc('2027-01-15 12:00');
        $this->exec("INSERT INTO 202_revenue_events
            (event_id, user_id, customer_id, event_type, amount, currency, occurred_at, source, created_at)
            VALUES (40, 1, 1, 'renewal', 50, 'USD', $renewal, 'conversion', $now)");

        self::assertSame($baseline, $controller->curves(['months' => '6'], $now));

        $measures = new CohortMeasures(new Connection(self::$db));
        $julyActiveInJanuary = static function (int $at) use ($measures): int {
            $customers = $measures->customers(1, null, self::ZONE, self::local('2026-06-01'), self::local('2026-12-01'), $at);

            return array_sum(array_column(array_filter($customers, static fn (array $row): bool =>
                $row['cohort'] === self::key('2026-07') && $row['last'] === self::key('2027-01')
            ), 'customers'));
        };
        self::assertSame($julyActiveInJanuary($renewal - 1) + 1, $julyActiveInJanuary($renewal));
    }

    public function testCustomersBySourceReadTheFirstClicksLatestVisit(): void
    {
        $measures = new CohortMeasures(new Connection(self::$db));
        $now = self::utc('2026-12-15 12:00');
        [$from, $to] = [self::local('2026-06-01'), self::local('2026-12-01')];

        $row = static fn (?int $id, ?string $name, string $cohort, string $last): array => ['id' => $id,
            'name' => $name, 'cohort' => self::key($cohort), 'last' => self::key($last), 'customers' => 1];
        self::assertSame(self::sorted([
            $row(20, 'Social', '2026-07', '2026-09'),
            $row(20, 'Social', '2026-07', '2026-12'),
            $row(null, null, '2026-07', '2026-10'),
            $row(null, null, '2026-08', '2026-08'),
        ]), self::sorted($measures->customers(1, 'ppc_network', self::ZONE, $from, $to, $now)));

        // By account, the foreign network's account is account 1's own.
        self::assertSame(self::sorted([
            $row(2, 'Social main', '2026-07', '2026-09'),
            $row(2, 'Social main', '2026-07', '2026-12'),
            $row(3, 'Odd one', '2026-07', '2026-10'),
            $row(null, null, '2026-08', '2026-08'),
        ]), self::sorted($measures->customers(1, 'ppc_account', self::ZONE, $from, $to, $now)));
    }

    public function testStagedSourceReportsMatchTheUnstagedReads(): void
    {
        $measures = new CohortMeasures(new Connection(self::$db));
        $now = self::utc('2026-12-15 12:00');
        [$from, $to] = [self::local('2026-06-01'), self::local('2026-12-01')];

        foreach (CohortMeasures::SOURCES as $by) {
            $sources = $measures->sources(1, $by, $from, $to, $now, 10, 0);
            $ids = array_column($sources, 'id');
            $customers = $measures->customers(1, $by, self::ZONE, $from, $to, $now, $ids);
            $revenue = $measures->revenue(1, $by, 'USD', self::ZONE, $from, $to, $now, $ids);
            $total = $measures->revenue(1, null, 'USD', self::ZONE, $from, $to, $now);

            try {
                self::assertTrue($measures->stageSources(1, $by, $from, $to, $now));
                self::assertSame($sources, $measures->sources(1, $by, $from, $to, $now, 10, 0));
                self::assertSame(self::sorted($customers), self::sorted(
                    $measures->customers(1, $by, self::ZONE, $from, $to, $now, $ids)
                ));
                self::assertSame(self::sorted($revenue), self::sorted(
                    $measures->revenue(1, $by, 'USD', self::ZONE, $from, $to, $now, $ids)
                ));
                self::assertSame(self::sorted($total), self::sorted(
                    $measures->revenue(1, null, 'USD', self::ZONE, $from, $to, $now)
                ));
            } finally {
                $measures->clearStaging();
            }
        }
    }

    public function testReadOnlySourcePageIncludesAccountTotalsOutsideThePage(): void
    {
        $measures = new CohortMeasures(new Connection(self::$db));
        $now = self::utc('2026-12-15 12:00');
        [$from, $to] = [self::local('2026-06-01'), self::local('2026-12-01')];
        $by = 'ppc_network';
        $removeNames = static fn (array $rows): array => self::sorted(array_map(
            static fn (array $row): array => array_diff_key($row, ['name' => true]),
            $rows
        ));
        $allCustomers = $removeNames($measures->customers(1, null, self::ZONE, $from, $to, $now));
        $allRevenue = $removeNames($measures->revenue(1, null, 'USD', self::ZONE, $from, $to, $now));

        foreach ([0, 1, 2] as $offset) {
            $rows = [];
            $measures->unstagedSourcePage(
                1,
                $by,
                'USD',
                self::ZONE,
                $from,
                $to,
                $now,
                1,
                $offset,
                static function (string $kind, array $row) use (&$rows): void {
                    $rows[$kind][] = $row;
                }
            );
            $page = $measures->sources(1, $by, $from, $to, $now, 1, $offset);
            $ids = array_column($page, 'id');
            self::assertSame($page, $rows['page'] ?? []);
            self::assertSame($allCustomers, self::sorted($rows['customers']));
            self::assertSame($allRevenue, self::sorted($rows['revenue']));
            self::assertSame(
                $removeNames($measures->customers(1, $by, self::ZONE, $from, $to, $now, $ids)),
                self::sorted($rows['sourceCustomers'] ?? [])
            );
            self::assertSame(
                $removeNames($measures->revenue(1, $by, 'USD', self::ZONE, $from, $to, $now, $ids)),
                self::sorted($rows['sourceRevenue'] ?? [])
            );
        }
    }

    public function testRevenueByMonthInTheAccountsCurrency(): void
    {
        $measures = new CohortMeasures(new Connection(self::$db));
        $now = self::utc('2026-12-15 12:00');
        $rows = $measures->revenue(1, null, 'USD', self::ZONE, self::local('2026-06-01'), self::local('2026-12-01'), $now);

        $row = static fn (string $cohort, string $month, float $revenue, int $other = 0): array => ['id' => null,
            'name' => null, 'cohort' => self::key($cohort), 'month' => self::key($month), 'revenue' => $revenue,
            'other_currency' => $other];
        // December's renewal is after the window; the refund subtracts and
        // the euro payment is counted, not added.
        self::assertSame(self::sorted([
            $row('2026-07', '2026-07', 190.0),
            $row('2026-07', '2026-08', 70.0, 1),
            $row('2026-07', '2026-09', 90.0),
            $row('2026-07', '2026-10', 30.0),
            $row('2026-07', '2026-11', 30.0),
            $row('2026-08', '2026-08', 25.0),
        ]), self::sorted($rows));
    }

    public function testHistoricalReclicksAndSameSecondTiesAttributeEachCustomerOnce(): void
    {
        $measures = new CohortMeasures(new Connection(self::$db));
        $now = self::utc('2026-12-15 12:00');
        [$from, $to] = [self::local('2026-06-01'), self::local('2026-12-01')];
        $read = static fn (): array => [
            $measures->sources(1, 'ppc_network', $from, $to, $now, 10, 0),
            self::sorted($measures->customers(1, 'ppc_network', self::ZONE, $from, $to, $now)),
            self::sorted($measures->revenue(1, 'ppc_network', 'USD', self::ZONE, $from, $to, $now)),
        ];
        $control = $read();
        self::assertSame(4, array_sum(array_column($control[0], 'customers')));
        self::assertSame(2, $control[0][0]['customers']);

        $t = self::utc('2026-06-01 12:00');
        $later = $t + 200;
        $this->exec('DELETE FROM 202_click_latest_visits WHERE click_id = 1');
        $this->exec("INSERT INTO 202_clicks (click_id, user_id, ppc_account_id, click_time) VALUES
            (1, 1, 2, $later), (1, 2, 1, $later), (2, 1, 3, $t), (2, 1, 2, $t)");
        self::assertSame($control, $read());

        try {
            self::assertTrue($measures->stageSources(1, 'ppc_network', $from, $to, $now));
            self::assertSame($control, $read());
        } finally {
            $measures->clearStaging();
        }

        // Sparse IDs with few actual visits can still use the range scan.
        $this->exec("INSERT INTO 202_clicks (click_id, user_id, ppc_account_id, click_time) VALUES (50000, 1, 3, $t)");
        $this->exec('UPDATE 202_customers SET first_click_id = 50000 WHERE customer_id = 3 AND user_id = 1');
        try {
            self::assertTrue($measures->stageSources(1, 'ppc_network', $from, $to, $now));
            self::assertSame($control, $read());
        } finally {
            $measures->clearStaging();
        }

        // Crowding the same range with unrelated traffic uses exact lookups.
        $unrelated = [];
        for ($click = 10000; $click < 10030; $click++) {
            $unrelated[] = "($click, 1, 1, $t)";
        }
        $this->exec('INSERT INTO 202_clicks (click_id, user_id, ppc_account_id, click_time) VALUES '
            . implode(', ', $unrelated));
        try {
            self::assertTrue($measures->stageSources(1, 'ppc_network', $from, $to, $now));
            self::assertSame($control, $read());
        } finally {
            $measures->clearStaging();
        }
    }

    public function testTheEndpointAnswersCohortsAndSources(): void
    {
        $now = self::utc('2026-12-15 12:00');
        $controller = new CohortCurvesController(self::$db, 1);
        $answer = $controller->curves(['months' => '6'], $now);

        self::assertSame('USD', $answer['currency']);
        // Customer 1 paid in three months running and nobody else paid twice
        // without a subscription: every month is settled.
        self::assertSame(['months' => 6, 'first_cohort' => '2026-06', 'last_cohort' => '2026-11',
            'observed_through' => '2026-11', 'settled_through' => '2026-11', 'maturing_months' => 0,
            'time_from' => self::local('2026-06-01'), 'time_to' => self::local('2026-12-01') - 1], $answer['window']);
        self::assertNull($answer['settings']['gross_margin_pct']);
        self::assertSame('revenue', $answer['settings']['value_basis']);
        self::assertSame(0, $answer['total']['refunded_customers']);
        self::assertSame(['2026-07', '2026-08'], array_column($answer['data'], 'cohort'));
        $july = $answer['data'][0];
        self::assertSame([3, 3, 3, 2, 1], $july['active']);
        self::assertSame([190.0, 70.0, 90.0, 30.0, 30.0], $july['revenue']);
        self::assertSame(136.67, $july['revenue_per_customer']);
        self::assertSame([1, 0, 0, 0], $answer['data'][1]['active']);
        self::assertSame(4, $answer['total']['customers']);
        self::assertSame(1, $answer['total']['other_currency_events']);
        // Over the last 12 complete months: first months 190 + 25 over the
        // 3 + 1 customers who started; later months 70 + 90 + 30 + 30 over
        // 3 + 3 + 2 + 1 customer-months.
        self::assertSame(round(215 / 4, 2), $answer['total']['revenue_first_month']);
        self::assertSame(round(220 / 9, 2), $answer['total']['revenue_per_active_month']);
        $withMargin = $controller->curves(['months' => '6', 'gross_margin_pct' => '80'], $now);
        self::assertSame('gross_profit', $withMargin['settings']['value_basis']);
        self::assertSame(80.0, $withMargin['settings']['gross_margin_pct']);
        foreach ($withMargin['total']['ltv'] as $i => $ltv) {
            self::assertEqualsWithDelta($answer['total']['ltv'][$i]['expected'] * 0.8, $ltv['expected'], 0.02);
        }
        self::assertNotEmpty($answer['total']['curve']);
        self::assertSame(1.0, $answer['total']['curve'][0]['fitted']);
        self::assertSame([12, 24, 36], array_column($answer['total']['ltv'], 'months'));

        $bySource = $controller->curves(['months' => '6', 'by' => 'ppc_network'], $now);
        self::assertSame([20, null], array_column($bySource['data'], 'id'));
        self::assertSame([2, 2], array_column($bySource['data'], 'customers'));
        self::assertSame([true, true], array_column($bySource['data'], 'few_customers'));
        self::assertSame($answer['total'], $bySource['total'], 'the account total does not depend on by');
        foreach ($bySource['data'] as $row) {
            self::assertArrayNotHasKey('email', $row);
        }
    }

    public function testAFewCustomersGiveNoTrendAndNoProjection(): void
    {
        // Three more one-customer cohorts beside the seeded ones (3 in July, 1
        // in August): five cohorts reach month 1, with seven customers in all.
        $this->exec("INSERT INTO 202_customers (customer_id, user_id, primary_ref, first_seen_time,
                last_activity_time, created_at, updated_at) VALUES
            (30, 1, 'c30', 0, 0, 0, 0), (31, 1, 'c31', 0, 0, 0, 0), (32, 1, 'c32', 0, 0, 0, 0)");
        $events = [
            [40, 30, 'purchase', '2026-06-10 12:00'], [41, 30, 'renewal', '2026-07-10 12:00'],
            [42, 31, 'purchase', '2026-09-10 12:00'], [43, 31, 'renewal', '2026-10-10 12:00'],
            [44, 32, 'purchase', '2026-10-10 12:00'],
        ];
        $rows = [];
        foreach ($events as [$id, $customer, $type, $when]) {
            $at = self::utc($when);
            $rows[] = sprintf("(%d, 1, %d, '%s', 50, 'USD', %d, 'conversion', %d)", $id, $customer, $type, $at, $at);
        }
        $this->exec('INSERT INTO 202_revenue_events (event_id, user_id, customer_id, event_type, amount, currency,
                occurred_at, source, created_at) VALUES ' . implode(', ', $rows));

        $answer = (new CohortCurvesController(self::$db, 1))->curves(['months' => '6'], self::utc('2026-12-15 12:00'));

        self::assertSame(['2026-06', '2026-07', '2026-08', '2026-09', '2026-10'], array_column($answer['data'], 'cohort'));
        self::assertNull($answer['total']['trend']);
        self::assertStringStartsWith('Too few customers to compare', implode(' ', $answer['total']['problems']));
        foreach ($answer['data'] as $row) {
            self::assertTrue($row['few_customers'], $row['cohort']);
            self::assertNull($row['projected_retention'], $row['cohort']);
            self::assertNull($row['ltv'], $row['cohort']);
        }
        self::assertSame(30, $answer['settings']['min_customers']);
    }

    public function testAPaymentTakenBackByADeletedConversionIsNotCounted(): void
    {
        $at = static fn (string $utc): int => self::utc($utc);
        // 9: a sale deleted in September, and a renewal in August that
        //    stands, so 9 first paid in August.
        // 10: a sale deleted, revived in October and deleted again: never paid.
        // 11: a sale deleted in August and revived later that month: the
        //     revival is the payment that stands.
        $this->exec("INSERT INTO 202_customers (customer_id, user_id, primary_ref, first_seen_time,
                last_activity_time, created_at, updated_at) VALUES
            (9, 1, 'c9', 0, 0, 0, 0), (10, 1, 'c10', 0, 0, 0, 0), (11, 1, 'c11', 0, 0, 0, 0)");
        $events = [
            [18, 9, 'purchase', 45, '2026-07-12 12:00', 501, null],
            [19, 9, 'adjustment', -45, '2026-09-01 12:00', null, 'void:conv:501'],
            [20, 9, 'renewal', 30, '2026-08-12 12:00', null, null],
            [21, 10, 'purchase', 45, '2026-07-12 12:00', 502, null],
            [22, 10, 'adjustment', -45, '2026-09-01 12:00', null, 'void:conv:502'],
            [23, 10, 'purchase', 45, '2026-10-05 12:00', null, 'reinstate:conv:502:1'],
            [24, 10, 'adjustment', -45, '2026-11-02 12:00', null, 'void:conv:502:1'],
            [25, 11, 'purchase', 45, '2026-07-12 12:00', 503, null],
            [26, 11, 'adjustment', -45, '2026-08-01 12:00', null, 'void:conv:503'],
            [27, 11, 'purchase', 45, '2026-08-20 12:00', null, 'reinstate:conv:503:1'],
        ];
        $rows = [];
        foreach ($events as [$id, $customer, $type, $amount, $when, $conv, $key]) {
            $rows[] = sprintf(
                "(%d, 1, %d, '%s', %s, 'USD', %d, 'conversion', %s, %s, %s, %d)",
                $id,
                $customer,
                $type,
                $amount,
                $at($when),
                $conv === null ? 'NULL' : (string) $conv,
                $key === null ? 'NULL' : "'$key'",
                $key === null ? 'NULL' : "'$key'",
                $at($when)
            );
        }
        $this->exec('INSERT INTO 202_revenue_events (event_id, user_id, customer_id, event_type, amount, currency,
                occurred_at, source, conv_id, external_ref, idempotency_key, created_at) VALUES '
            . implode(', ', $rows));

        $measures = new CohortMeasures(new Connection(self::$db));
        $now = self::utc('2026-12-15 12:00');
        [$from, $to] = [self::local('2026-06-01'), self::local('2026-12-01')];

        $customer = static fn (string $cohort, string $last, int $n = 1): array => ['id' => null, 'name' => null,
            'cohort' => self::key($cohort), 'last' => self::key($last), 'customers' => $n];
        self::assertSame(self::sorted([
            $customer('2026-07', '2026-09'),
            $customer('2026-07', '2026-12'),
            $customer('2026-07', '2026-10'),
            // 4, 9 and 11.
            $customer('2026-08', '2026-08', 3),
        ]), self::sorted($measures->customers(1, null, self::ZONE, $from, $to, $now)));

        $revenue = static fn (string $cohort, string $month, float $amount, int $other = 0): array => ['id' => null,
            'name' => null, 'cohort' => self::key($cohort), 'month' => self::key($month), 'revenue' => $amount,
            'other_currency' => $other];
        // No month carries a deleted sale or the entry that took it back.
        self::assertSame(self::sorted([
            $revenue('2026-07', '2026-07', 190.0),
            $revenue('2026-07', '2026-08', 70.0, 1),
            $revenue('2026-07', '2026-09', 90.0),
            $revenue('2026-07', '2026-10', 30.0),
            $revenue('2026-07', '2026-11', 30.0),
            $revenue('2026-08', '2026-08', 25.0 + 30.0 + 45.0),
        ]), self::sorted($measures->revenue(1, null, 'USD', self::ZONE, $from, $to, $now)));
    }

    public function testASourcePageReadsOnlyItsOwnSources(): void
    {
        $measures = new CohortMeasures(new Connection(self::$db));
        $now = self::utc('2026-12-15 12:00');
        [$from, $to] = [self::local('2026-06-01'), self::local('2026-12-01')];

        // Two customers each; the customers with no source after a source with as many.
        self::assertSame([
            ['id' => 20, 'name' => 'Social', 'customers' => 2],
            ['id' => null, 'name' => null, 'customers' => 2],
        ], $measures->sources(1, 'ppc_network', $from, $to, $now, 5, 0));
        self::assertSame(
            [['id' => null, 'name' => null, 'customers' => 2]],
            $measures->sources(1, 'ppc_network', $from, $to, $now, 5, 1)
        );

        $ids = static fn (array $rows): array => array_values(array_unique(array_column($rows, 'id')));
        self::assertSame([20], $ids($measures->customers(1, 'ppc_network', self::ZONE, $from, $to, $now, [20])));
        self::assertSame([null], $ids($measures->customers(1, 'ppc_network', self::ZONE, $from, $to, $now, [null])));
        self::assertSame([], $measures->customers(1, 'ppc_network', self::ZONE, $from, $to, $now, []));
        self::assertSame([20], $ids($measures->revenue(1, 'ppc_network', 'USD', self::ZONE, $from, $to, $now, [20])));
        self::assertSame(
            [null],
            $ids($measures->revenue(1, 'ppc_network', 'USD', self::ZONE, $from, $to, $now, [null]))
        );

        $controller = new CohortCurvesController(self::$db, 1);
        $account = $controller->curves(['months' => '6'], $now);
        $whole = $controller->curves(['months' => '6', 'by' => 'ppc_network'], $now);
        $first = $controller->curves(['months' => '6', 'by' => 'ppc_network', 'limit' => '1'], $now);
        self::assertSame([20], array_column($first['data'], 'id'));
        self::assertTrue($first['truncated']);
        self::assertSame($whole['data'][0], $first['data'][0], 'a source reads the same on any page');
        self::assertSame($account['total'], $first['total'], 'off-page source revenue contributes to the account');
        $second = $controller->curves(['months' => '6', 'by' => 'ppc_network', 'limit' => '1', 'offset' => '1'], $now);
        self::assertSame([null], array_column($second['data'], 'id'));
        self::assertFalse($second['truncated']);
        self::assertSame($whole['data'][1], $second['data'][0]);
        $past = $controller->curves(['months' => '6', 'by' => 'ppc_network', 'offset' => '2'], $now);
        self::assertSame([], $past['data']);
        self::assertSame($whole['total'], $past['total']);
    }

    public function testACustomerRefundedInFullIsLeftOutAndCounted(): void
    {
        // 40: paid 50 and was refunded 50: left out.
        // 41: paid 50 twice, 50 refunded: kept, active through the second.
        // 42: paid 50 USD (refunded) and 30 EUR (kept): kept.
        // 43: paid 50 and a chargeback took back 50.00001: left out.
        $this->exec("INSERT INTO 202_customers (customer_id, user_id, primary_ref, first_seen_time,
                last_activity_time, created_at, updated_at) VALUES
            (40, 1, 'c40', 0, 0, 0, 0), (41, 1, 'c41', 0, 0, 0, 0), (42, 1, 'c42', 0, 0, 0, 0),
            (43, 1, 'c43', 0, 0, 0, 0)");
        $events = [
            [50, 40, 'purchase', '50', 'USD', '2026-09-10 12:00'],
            [51, 40, 'refund', '-50', 'USD', '2026-09-20 12:00'],
            [52, 41, 'purchase', '50', 'USD', '2026-09-10 12:00'],
            [53, 41, 'renewal', '50', 'USD', '2026-10-10 12:00'],
            [54, 41, 'refund', '-50', 'USD', '2026-10-12 12:00'],
            [55, 42, 'purchase', '50', 'USD', '2026-09-10 12:00'],
            [56, 42, 'refund', '-50', 'USD', '2026-09-11 12:00'],
            [57, 42, 'one_time', '30', 'EUR', '2026-09-12 12:00'],
            [58, 43, 'purchase', '50', 'USD', '2026-09-10 12:00'],
            [59, 43, 'chargeback', '-50.00001', 'USD', '2026-11-10 12:00'],
        ];
        $rows = [];
        foreach ($events as [$id, $customer, $type, $amount, $currency, $when]) {
            $at = self::utc($when);
            $rows[] = sprintf("(%d, 1, %d, '%s', %s, '%s', %d, 'api', %d)", $id, $customer, $type, $amount, $currency, $at, $at);
        }
        $this->exec('INSERT INTO 202_revenue_events (event_id, user_id, customer_id, event_type, amount, currency,
                occurred_at, source, created_at) VALUES ' . implode(', ', $rows));

        $measures = new CohortMeasures(new Connection(self::$db));
        $now = self::utc('2026-12-15 12:00');
        [$from, $to] = [self::local('2026-06-01'), self::local('2026-12-01')];
        $september = array_values(array_filter(
            $measures->customers(1, null, self::ZONE, $from, $to, $now),
            static fn (array $r): bool => $r['cohort'] === self::key('2026-09')
        ));
        $row = static fn (string $last): array => ['id' => null, 'name' => null, 'cohort' => self::key('2026-09'),
            'last' => self::key($last), 'customers' => 1];
        self::assertSame(self::sorted([$row('2026-09'), $row('2026-10')]), self::sorted($september));
        self::assertSame(['refunded' => 2, 'customers' => 6, 'without_subscription' => 4], $measures->makeup(1, $from, $to, $now));
        self::assertSame(0, $measures->makeup(1, self::local('2026-10-01'), $to, $now)['refunded']);

        // Their refunds are not in the revenue either; 41's is.
        $revenue = array_values(array_filter(
            $measures->revenue(1, null, 'USD', self::ZONE, $from, $to, $now),
            static fn (array $r): bool => $r['cohort'] === self::key('2026-09')
        ));
        $byMonth = array_column($revenue, 'revenue', 'month');
        self::assertSame(50.0, $byMonth[self::key('2026-09')]);
        self::assertSame(0.0, $byMonth[self::key('2026-10')]);
        self::assertArrayNotHasKey(self::key('2026-11'), $byMonth, '43\'s chargeback is not counted');

        $answer = (new CohortCurvesController(self::$db, 1))->curves(['months' => '6'], $now);
        self::assertSame(2, $answer['total']['refunded_customers']);
        self::assertSame(6, $answer['total']['customers']);
    }

    public function testMonthsWhereCustomersMayStillPayAgainAreMaturing(): void
    {
        // 60 and 61 pay every three months with no subscription; 62 pays
        // every four months under a subscription, which says nothing about
        // when it leaves; 63 is merged into 60; 64's second payment was taken
        // back by a deleted conversion.
        $this->exec("INSERT INTO 202_customers (customer_id, user_id, merged_into_customer_id, primary_ref,
                first_seen_time, last_activity_time, created_at, updated_at) VALUES
            (60, 1, NULL, 'c60', 0, 0, 0, 0), (61, 1, NULL, 'c61', 0, 0, 0, 0), (62, 1, NULL, 'c62', 0, 0, 0, 0),
            (63, 1, 60, 'c63', 0, 0, 0, 0), (64, 1, NULL, 'c64', 0, 0, 0, 0)");
        $t = self::utc('2026-01-01 12:00');
        $this->exec("INSERT INTO 202_subscriptions (subscription_id, user_id, customer_id, external_sub_id, currency,
                billing_interval, billing_interval_count, status, mrr, started_at, current_period_start,
                current_period_end, canceled_at, created_at, updated_at) VALUES
            (9, 1, 62, 's9', 'USD', 'month', 4, 'active', 10, $t, $t, $t, NULL, $t, $t)");
        $events = [];
        $id = 70;
        foreach ([60 => ['2026-01', '2026-04', '2026-07', '2026-10'], 61 => ['2026-02', '2026-05', '2026-08'],
            62 => ['2026-01', '2026-05', '2026-09'], 63 => ['2026-01', '2026-12'], 64 => ['2026-03', '2026-04']]
            as $customer => $months) {
            foreach ($months as $i => $month) {
                $at = self::utc($month . '-15 12:00');
                $conv = $customer === 64 && $i === 1 ? '777' : 'NULL';
                $events[] = sprintf("(%d, 1, %d, 'purchase', 20, 'USD', %d, 'api', %s, %d)", $id++, $customer, $at, $conv, $at);
            }
        }
        $events[] = sprintf("(%d, 1, 64, 'adjustment', -20, 'USD', %d, 'api', NULL, %d)", $id, self::utc('2026-05-01'),
            self::utc('2026-05-01'));
        $this->exec('INSERT INTO 202_revenue_events (event_id, user_id, customer_id, event_type, amount, currency,
                occurred_at, source, conv_id, created_at) VALUES ' . implode(', ', $events));
        $this->exec("UPDATE 202_revenue_events SET idempotency_key = 'void:conv:777' WHERE event_id = $id");

        $measures = new CohortMeasures(new Connection(self::$db));
        $now = self::utc('2026-12-15 12:00');
        // Seeded customer 1 paid in three months running (two gaps of 1);
        // 60 and 61 five gaps of 3; 62, 63 and 64 none.
        self::assertSame([1 => 2, 3 => 5], self::ksorted($measures->paymentGaps(1, self::ZONE, self::local('2026-12-01'), $now)));
        // A customer who paid in July and pays again in October reads as gone
        // in August unless October is in: two months held back. With one,
        // 5 of the 17 customer-months the gaps cover would read as churn.
        $answer = (new CohortCurvesController(self::$db, 1))->curves(['months' => '6'], $now);
        self::assertSame(2, $answer['window']['maturing_months']);
        self::assertSame('2026-09', $answer['window']['settled_through']);
        self::assertSame('2026-09', $answer['total']['settled_through']);
        $july = $answer['data'][array_search('2026-07', array_column($answer['data'], 'cohort'), true)];
        self::assertSame(4, $july['months_observed']);
        self::assertSame(2, $july['months_maturing']);
        self::assertCount(3, $july['active'], 'retention runs through September; October and November are maturing');
        self::assertCount(5, $july['revenue'], 'revenue runs through November');
    }

    /**
     * @param array<int, int> $a
     * @return array<int, int>
     */
    private static function ksorted(array $a): array
    {
        ksort($a);

        return $a;
    }
}
