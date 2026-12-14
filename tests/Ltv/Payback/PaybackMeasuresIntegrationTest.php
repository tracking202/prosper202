<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback;

use Api\V3\Controllers\PaybackController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Ltv\MysqlSubscriptionRepository;
use Prosper202\Ltv\Payback\PaybackMargin;
use Prosper202\Ltv\Payback\PaybackMeasures;

/**
 * PaybackMeasures' SQL on a real server (CLAUDE.md #9): a customer's source
 * is their first click's latest visit, a dimension row of another account
 * names no source (#27), merged customers and other accounts' rows are left
 * out, and revenue movement compares calendar months in the account's zone
 * (#29), monthly-billed subscriptions in the account's currency only.
 *
 * Skips unless P202_TEST_DB_HOST names a server; it drops and recreates
 * tables, so point P202_TEST_DB_NAME at a scratch database.
 *
 * @group integration
 */
final class PaybackMeasuresIntegrationTest extends TestCase
{
    private const DAY = 86400;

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
            '202_ppc_accounts', '202_ppc_networks', '202_aff_campaigns', '202_dataengine',
            ] as $table
        ) {
            self::$db->query("TRUNCATE TABLE $table");
        }
        $this->seed();
    }

    private static function utc(string $utc): int
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->getTimestamp();
    }

    private function exec(string $sql): void
    {
        self::assertTrue(self::$db->query($sql), $sql);
    }

    private function seed(): void
    {
        $t = self::utc('2026-10-01 12:00');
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

        $in = self::utc('2026-11-10 12:00');
        $before = self::utc('2026-09-01 12:00');
        $this->exec("INSERT INTO 202_customers (customer_id, user_id, merged_into_customer_id, primary_ref,
                first_seen_time, last_activity_time, first_click_id, created_at, updated_at) VALUES
            (1, 1, NULL, 'c1', $in, $in, 1, $in, $in),
            (2, 1, NULL, 'c2', $in, $in, 2, $in, $in),
            (3, 1, NULL, 'c3', $in, $in, 3, $in, $in),
            (4, 1, NULL, 'c4', $in, $in, NULL, $in, $in),
            (5, 1, NULL, 'c5', $before, $before, 4, $before, $before),
            (6, 1, 5, 'c6', $in, $in, 4, $in, $in),
            (7, 2, NULL, 'c7', $in, $in, 4, $in, $in)");

        $now = self::utc('2026-12-15 12:00');
        $recent = $now - 10 * self::DAY;
        $long = $now - 200 * self::DAY;
        $this->exec("INSERT INTO 202_subscriptions (subscription_id, user_id, customer_id, external_sub_id, currency,
                billing_interval, billing_interval_count, status, mrr, started_at, current_period_start,
                current_period_end, canceled_at, created_at, updated_at) VALUES
            (1, 1, 5, 's1', 'USD', 'month', 1, 'active', 50, $before, $now, $now, NULL, $before, $before),
            (2, 1, 5, 's2', 'USD', 'year', 1, 'active', 20, $before, $now, $now, NULL, $before, $before),
            (3, 1, 1, 's3', 'EUR', 'month', 1, 'active', 30, $in, $now, $now, NULL, $in, $in),
            (4, 1, 2, 's4', 'USD', 'month', 1, 'canceled', 25, $in, $now, $now, $recent, $in, $in),
            (5, 1, 2, 's5', 'USD', 'month', 1, 'canceled', 25, $long, $now, $now, $long, $long, $long),
            (6, 1, 3, 's6', 'USD', 'month', 1, 'active', 40, $in, $now, $now, NULL, $in, $in),
            (7, 2, 5, 's7', 'USD', 'month', 1, 'active', 99, $in, $now, $now, NULL, $in, $in)");

        // Subscription 1's monthly revenue: steady, up 10, down 20, a month
        // with nothing, back. The July payment lands at 20:00 UTC on June 30,
        // which is July in Kolkata. April is before the months compared and
        // December is the month still running; the yearly subscription, the
        // euro one and account 2's are left out.
        $events = [
            [1, 5, 1, 50, 'USD', '2026-04-15 12:00'],
            [2, 5, 1, 50, 'USD', '2026-05-15 12:00'],
            [3, 5, 1, 50, 'USD', '2026-06-15 12:00'],
            [4, 5, 1, 60, 'USD', '2026-06-30 20:00'],
            [5, 5, 1, 40, 'USD', '2026-08-15 12:00'],
            [6, 5, 1, 50, 'USD', '2026-10-15 12:00'],
            [7, 5, 1, 50, 'USD', '2026-11-15 12:00'],
            [8, 5, 1, 5, 'USD', '2026-12-02 12:00'],
            [9, 5, 2, 240, 'USD', '2026-06-15 12:00'],
            [10, 1, 3, 30, 'EUR', '2026-10-15 12:00'],
            [11, 1, 3, 30, 'EUR', '2026-11-15 12:00'],
            [12, 3, 6, 40, 'USD', '2026-10-15 12:00'],
            [13, 3, 6, 40, 'USD', '2026-11-15 12:00'],
        ];
        $rows = [];
        foreach ($events as [$id, $customer, $sub, $amount, $currency, $when]) {
            $at = self::utc($when);
            $rows[] = "($id, 1, $customer, 'renewal', $amount, '$currency', $at, 'subscription', $sub, $at)";
        }
        $at = self::utc('2026-10-15 12:00');
        $rows[] = "(14, 2, 5, 'renewal', 99, 'USD', $at, 'subscription', 7, $at)";
        $this->exec('INSERT INTO 202_revenue_events (event_id, user_id, customer_id, event_type, amount, currency,
                occurred_at, source, subscription_id, created_at) VALUES ' . implode(', ', $rows));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    private static function byId(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $key = $row['id'] === null ? 'none' : (string) $row['id'];
            self::assertArrayNotHasKey($key, $out, 'one row per source');
            unset($row['id']);
            $out[$key] = $row;
        }
        ksort($out);

        return $out;
    }

    public function testNewCustomersComeFromTheFirstClicksLatestVisitInTheWindow(): void
    {
        // Customer 2 paid and left: paying. Customer 4 is on a free trial.
        $this->exec('UPDATE 202_customers SET total_revenue = 25 WHERE customer_id = 2 AND user_id = 1');
        $in = self::utc('2026-11-10 12:00');
        $this->exec("INSERT INTO 202_subscriptions (subscription_id, user_id, customer_id, external_sub_id, currency,
                billing_interval, billing_interval_count, status, mrr, started_at, current_period_start,
                current_period_end, canceled_at, created_at, updated_at) VALUES
            (30, 1, 4, 's30', 'USD', 'month', 1, 'trialing', 0, $in, $in, $in, NULL, $in, $in)");
        $measures = new PaybackMeasures(new Connection(self::$db));
        $row = static fn (?string $name, int $all, int $paying, int $trial): array
            => ['name' => $name, 'new_customers' => $all, 'new_paying' => $paying, 'new_on_trial' => $trial];

        // The tracked customers clicked in October and were first seen in
        // November: they are October's, when the spend on their clicks was.
        // Customer 5, seen in September before their click, stays September's.
        self::assertSame([
            '20' => $row('Social', 2, 2, 0),
            // Customer 3's active subscription makes them paying though no
            // revenue has been rolled up.
            'none' => $row(null, 1, 1, 0),
        ], self::byId($measures->newCustomers(
            1,
            'ppc_network',
            self::utc('2026-10-01 00:00'),
            self::utc('2026-10-31 23:59')
        )));
        // November holds customer 4 alone, with no click, by when first seen: not paying yet.
        self::assertSame([
            'none' => $row(null, 1, 0, 1),
        ], self::byId($measures->newCustomers(
            1,
            'ppc_network',
            self::utc('2026-11-01 00:00'),
            self::utc('2026-11-30 23:59')
        )));

        self::assertSame([
            '10' => $row('Search', 1, 1, 0),
            '20' => $row('Social', 2, 2, 0),
            'none' => $row(null, 2, 1, 1),
        ], self::byId($measures->newCustomers(1, 'ppc_network', null, null)));

        // By account, the foreign network's account is account 1's own.
        self::assertSame([
            '1' => $row('Search main', 1, 1, 0),
            '2' => $row('Social main', 2, 2, 0),
            '3' => $row('Odd one', 1, 1, 0),
            'none' => $row(null, 1, 0, 1),
        ], self::byId($measures->newCustomers(1, 'ppc_account', null, null)));
    }

    public function testTheGrossMarginIsSavedPerAccount(): void
    {
        $this->exec('DELETE FROM 202_users_pref WHERE user_id IN (1, 2)');
        $this->exec('INSERT INTO 202_users_pref (user_id) VALUES (2)');
        $margins = new PaybackMargin(new Connection(self::$db));
        self::assertNull($margins->saved(1), 'no row');
        self::assertNull($margins->saved(2), 'a row with none saved');

        $margins->save(1, 72.456);
        self::assertSame(72.46, $margins->saved(1), 'kept to two places');
        self::assertNull($margins->saved(2), 'another account is untouched');
        $margins->save(2, 35.0);
        $margins->save(1, 80.0);
        self::assertSame(80.0, $margins->saved(1));
        self::assertSame(35.0, $margins->saved(2));

        try {
            $margins->save(1, 0.004);
            self::fail('a margin that rounds to 0 was saved');
        } catch (\InvalidArgumentException) {
            self::assertSame(80.0, $margins->saved(1));
        }
    }

    public function testRefundsAreTheShareOfSubscriptionBillingTakenBack(): void
    {
        $events = [
            [15, 1, 5, 'refund', -25, 'USD', '2026-11-20 12:00', 1],
            [16, 1, 3, 'chargeback', -40, 'USD', '2026-10-20 12:00', 6],
            // The month still running, another currency, another account,
            // and a refund of no subscription are each left out.
            [17, 1, 5, 'refund', -50, 'USD', '2026-12-05 12:00', 1],
            [18, 1, 1, 'refund', -30, 'EUR', '2026-11-20 12:00', 3],
            [19, 2, 5, 'refund', -99, 'USD', '2026-11-20 12:00', 7],
            [20, 1, 5, 'refund', -100, 'USD', '2026-11-20 12:00', null],
        ];
        $rows = [];
        foreach ($events as [$id, $user, $customer, $type, $amount, $currency, $when, $sub]) {
            $at = self::utc($when);
            $rows[] = "($id, $user, $customer, '$type', $amount, '$currency', $at, '"
                . ($sub === null ? 'api' : 'subscription') . "', " . ($sub ?? 'NULL') . ", $at)";
        }
        $this->exec('INSERT INTO 202_revenue_events (event_id, user_id, customer_id, event_type, amount, currency,
                occurred_at, source, subscription_id, created_at) VALUES ' . implode(', ', $rows));

        $measures = new PaybackMeasures(new Connection(self::$db));
        $refunds = $measures->refunds(1, 'ppc_network', 'USD', 'UTC', self::utc('2026-12-15 12:00'));
        self::assertSame([
            // May to November: subscription 1's 300 and the yearly 240.
            '10' => ['name' => 'Search', 'billed' => 540.0, 'refunded' => 25.0],
            'none' => ['name' => null, 'billed' => 80.0, 'refunded' => 40.0],
        ], self::byId($refunds));
    }

    /**
     * Subscription 4 paid once and was cancelled ten days ago; 8 is a trial
     * cancelled before it billed; 9 is past due, billing since December 1.
     */
    private function addChurnCases(): void
    {
        $in = self::utc('2026-11-10 12:00');
        $trial = self::utc('2026-11-20 12:00');
        $dec1 = self::utc('2026-12-01 12:00');
        $now = self::utc('2026-12-15 12:00');
        $this->exec("INSERT INTO 202_subscriptions (subscription_id, user_id, customer_id, external_sub_id, currency,
                billing_interval, billing_interval_count, status, mrr, started_at, current_period_start,
                current_period_end, canceled_at, created_at, updated_at) VALUES
            (8, 1, 3, 's8', 'USD', 'month', 1, 'canceled', 15, $trial, $trial, $now, $dec1, $trial, $trial),
            (9, 1, 4, 's9', 'USD', 'month', 1, 'past_due', 10, $dec1, $dec1, $now, NULL, $dec1, $dec1)");
        $this->exec("INSERT INTO 202_revenue_events (event_id, user_id, customer_id, event_type, amount, currency,
                occurred_at, source, subscription_id, created_at) VALUES
            (40, 1, 2, 'renewal', 25, 'USD', $in, 'subscription', 4, $in),
            (41, 1, 4, 'renewal', 10, 'USD', $dec1, 'subscription', 9, $dec1)");
    }

    /**
     * @param array<int, float> $byAge
     * @return array<string, mixed>
     */
    private static function subsRow(
        ?string $name,
        int $paying,
        float $mrr,
        int $active,
        int $annual,
        int $canceled,
        int $exposureDays,
        int $otherCurrency,
        array $byAge = []
    ): array {
        return ['name' => $name, 'mrr_by_age' => $byAge, 'paying_customers' => $paying, 'mrr' => $mrr,
            'active' => $active,
            'active_annual' => $annual, 'canceled_in_window' => $canceled,
            'exposure_months' => $exposureDays * 86400 / PaybackMeasures::MONTH_SECONDS,
            'other_currency_active' => $otherCurrency];
    }

    public function testSubscriptionsAreCountedBySourceInTheAccountsCurrency(): void
    {
        $this->addChurnCases();
        $measures = new PaybackMeasures(new Connection(self::$db));
        $rows = self::byId($measures->subscriptions(1, 'ppc_network', 'USD', self::utc('2026-12-15 12:00')));

        // The window is the 90 days to December 15. A subscription bills from
        // its first payment; one that never paid (the trial) is no churn.
        self::assertSame([
            // Both billed before the window: 90 days each. The monthly one
            // first paid April 15, eight months ago; the yearly one in June.
            '10' => self::subsRow('Search', 1, 70.0, 2, 1, 0, 180, 0, [6 => 20.0, 8 => 50.0]),
            // Paid November 10, cancelled December 5. The euro subscription
            // is in no rate, only counted apart.
            '20' => self::subsRow('Social', 0, 0.0, 0, 0, 1, 25, 1),
            // First paid October 15 (61 days), and the past-due one since
            // December 1 (14), which is still a paying customer.
            'none' => self::subsRow(null, 2, 50.0, 2, 0, 0, 75, 0, [0 => 10.0, 2 => 40.0]),
        ], $rows);
    }

    public function testSubscriptionCancellationIsCountedOnlyOnceItsEffectiveTimeIsReached(): void
    {
        $this->addChurnCases();
        $asOf = self::utc('2026-12-15 12:00');
        $effectiveAt = $asOf + 1;
        $this->exec("UPDATE 202_subscriptions SET canceled_at = $effectiveAt WHERE subscription_id = 4");

        $measures = new PaybackMeasures(new Connection(self::$db));
        $before = self::byId($measures->subscriptions(1, 'ppc_network', 'USD', $asOf));
        $at = self::byId($measures->subscriptions(1, 'ppc_network', 'USD', $effectiveAt));

        self::assertSame(0, $before['20']['canceled_in_window']);
        self::assertSame(1, $at['20']['canceled_in_window']);
        self::assertSame(35 * 86400 / PaybackMeasures::MONTH_SECONDS, $before['20']['exposure_months']);
    }

    public function testCancellationNeedsPositivePaidExposureWithinTheWindow(): void
    {
        $this->exec('DELETE FROM 202_revenue_events WHERE subscription_id = 6 AND user_id = 1');
        $effectiveAt = self::utc('2026-12-15 12:00');
        $conn = new Connection(self::$db);
        $repository = new MysqlSubscriptionRepository($conn, new MysqlCustomerRepository($conn));
        $repository->recordEvent(1, 's6', 'renewal', [
            'occurred_at' => $effectiveAt, 'amount' => 40, 'currency' => 'USD', 'idempotency_key' => 'first-payment',
        ]);
        $repository->recordEvent(1, 's6', 'cancel', ['occurred_at' => $effectiveAt, 'currency' => 'USD']);
        $measures = new PaybackMeasures($conn);
        foreach ([$effectiveAt - 1, $effectiveAt, $effectiveAt + 1] as $time) {
            $rows = self::byId($measures->subscriptions(1, 'ppc_network', 'USD', $time));
            self::assertSame(0, $rows['none']['canceled_in_window']);
            self::assertSame(0.0, $rows['none']['exposure_months']);
        }

        $this->exec('UPDATE 202_revenue_events SET occurred_at = ' . ($effectiveAt - 1)
            . ' WHERE subscription_id = 6 AND user_id = 1');
        $at = self::byId($measures->subscriptions(1, 'ppc_network', 'USD', $effectiveAt));
        self::assertSame(1, $at['none']['canceled_in_window']);
        self::assertSame(1 / PaybackMeasures::MONTH_SECONDS, $at['none']['exposure_months']);

        $windowAfter = $effectiveAt + PaybackMeasures::CHURN_WINDOW_DAYS * 86400;
        $expired = self::byId($measures->subscriptions(1, 'ppc_network', 'USD', $windowAfter));
        self::assertSame(0, $expired['none']['canceled_in_window']);
        self::assertSame(0.0, $expired['none']['exposure_months']);
    }

    /** @dataProvider paymentTrackingModes */
    public function testScheduledCancellationKeepsPayingMetricsUntilItTakesEffect(bool $recordsPayments): void
    {
        if (!$recordsPayments) {
            $this->exec('DELETE FROM 202_revenue_events WHERE user_id = 1');
        } else {
            $this->exec('UPDATE 202_customers SET total_revenue = 40 WHERE customer_id = 3');
        }
        $asOf = self::utc('2026-12-15 12:00');
        $effectiveAt = $asOf + 1;
        $conn = new Connection(self::$db);
        $repository = new MysqlSubscriptionRepository($conn, new MysqlCustomerRepository($conn));
        $controller = new PaybackController(self::$db, 1);
        $measures = new PaybackMeasures($conn);
        $params = ['by' => 'ppc_network', 'gross_margin_pct' => '80', 'period' => 'alltime', 'other_spend' => '300'];
        $baseline = $controller->payback($params, $asOf)['total'];
        $beforeCancel = self::byId($measures->subscriptions(1, 'ppc_network', 'USD', $asOf));

        $repository->recordEvent(1, 's6', 'cancel', ['occurred_at' => $effectiveAt, 'currency' => 'USD']);

        $scheduled = $controller->payback($params, $asOf)['total'];
        $atCancel = $controller->payback($params, $effectiveAt)['total'];
        self::assertSame($baseline, $scheduled);
        self::assertSame(2, $scheduled['measured']['paying_customers']);
        self::assertSame(55.0, $scheduled['measured']['arpa']);
        self::assertSame(1, $atCancel['measured']['paying_customers']);
        self::assertSame(70.0, $atCancel['measured']['arpa']);
        self::assertSame($baseline['new_customers'] - ($recordsPayments ? 0 : 1), $atCancel['new_customers']);
        self::assertSame(300.0 / $atCancel['new_customers'], $atCancel['blended']['cac']);
        self::assertSame($beforeCancel, self::byId($measures->subscriptions(1, 'ppc_network', 'USD', $asOf)));

        $effective = self::byId($measures->subscriptions(1, 'ppc_network', 'USD', $effectiveAt));
        self::assertSame(0.0, $effective['none']['mrr']);
        self::assertSame([], $effective['none']['mrr_by_age']);
        self::assertSame(1, $effective['none']['canceled_in_window']);
    }

    /** @dataProvider paymentTrackingModes */
    public function testPausedCancellationDoesNotChangePayingCustomersOrChurn(bool $recordsPayments): void
    {
        $this->exec("UPDATE 202_subscriptions SET status = 'paused' WHERE subscription_id = 6");
        if (!$recordsPayments) {
            $this->exec('DELETE FROM 202_revenue_events WHERE user_id = 1');
        }
        $asOf = self::utc('2026-12-15 12:00');
        $conn = new Connection(self::$db);
        $repository = new MysqlSubscriptionRepository($conn, new MysqlCustomerRepository($conn));
        $measures = new PaybackMeasures($conn);
        $controller = new PaybackController(self::$db, 1);
        $params = ['gross_margin_pct' => '80', 'period' => 'alltime', 'other_spend' => '300'];
        $effectiveAt = $asOf + 1;
        $snapshots = [$asOf, $effectiveAt, $effectiveAt + 1];
        $baseline = [];
        foreach ($snapshots as $time) {
            $baseline[$time] = [
                $controller->payback($params, $time)['total'],
                $measures->subscriptions(1, 'ppc_network', 'USD', $time),
            ];
        }

        $repository->recordEvent(1, 's6', 'cancel', ['occurred_at' => $effectiveAt, 'currency' => 'USD']);

        foreach ($snapshots as $time) {
            self::assertSame($baseline[$time][0], $controller->payback($params, $time)['total']);
            self::assertSame($baseline[$time][1], $measures->subscriptions(1, 'ppc_network', 'USD', $time));
        }
    }

    public function testUnknownHistoricalScheduledCancellationIsReported(): void
    {
        $asOf = self::utc('2026-12-15 12:00');
        $effectiveAt = $asOf + 1;
        $this->exec("UPDATE 202_subscriptions SET status = 'canceled', canceled_at = $effectiveAt WHERE subscription_id = 6");
        $this->expectException(ValidationException::class);
        (new PaybackController(self::$db, 1))->payback(['gross_margin_pct' => '80', 'period' => 'alltime'], $asOf);
    }

    public function testAnAccountRecordingNoPaymentsBillsEachSubscriptionFromItsStart(): void
    {
        $this->addChurnCases();
        $this->exec('DELETE FROM 202_revenue_events WHERE user_id = 1');
        $measures = new PaybackMeasures(new Connection(self::$db));
        $rows = self::byId($measures->subscriptions(1, 'ppc_network', 'USD', self::utc('2026-12-15 12:00')));

        self::assertSame([
            // Both started September 1, three months ago.
            '10' => self::subsRow('Search', 1, 70.0, 2, 1, 0, 180, 0, [3 => 70.0]),
            '20' => self::subsRow('Social', 0, 0.0, 0, 0, 1, 25, 1),
            // Nothing tells the trial apart, so it counts: started November
            // 10 (35 days), the trial November 20 to December 1 (11), the
            // past-due one since December 1 (14).
            'none' => self::subsRow(null, 2, 50.0, 2, 0, 1, 60, 0, [0 => 10.0, 1 => 40.0]),
        ], $rows);
    }

    /** @dataProvider paymentTrackingModes */
    public function testFreePlansDoNotChangePayingSubscriptionMetrics(bool $recordsPayments): void
    {
        if (!$recordsPayments) {
            $this->exec('DELETE FROM 202_revenue_events WHERE user_id = 1');
        }
        $now = self::utc('2026-12-15 12:00');
        $started = $now - 30 * self::DAY;
        $canceled = $now - self::DAY;
        $measures = new PaybackMeasures(new Connection(self::$db));
        $before = $measures->subscriptions(1, 'ppc_network', 'USD', $now);
        $controller = new PaybackController(self::$db, 1);
        $params = ['by' => 'ppc_network', 'gross_margin_pct' => '80', 'period' => 'alltime'];
        $arpa = $controller->payback($params, $now)['total']['measured']['arpa'];
        self::assertGreaterThan(0, $arpa);

        $this->exec("INSERT INTO 202_subscriptions (subscription_id, user_id, customer_id, external_sub_id, currency,
                billing_interval, billing_interval_count, status, mrr, started_at, current_period_start,
                current_period_end, canceled_at, created_at, updated_at) VALUES
            (8, 1, 4, 'free-year', 'USD', 'year', 1, 'active', 0, $started, $started, $now, NULL, $started, $started),
            (9, 1, 4, 'free-past-due', 'USD', 'month', 1, 'past_due', 0, $started, $started, $now, NULL, $started, $started),
            (10, 1, 4, 'free-foreign', 'EUR', 'month', 1, 'active', 0, $started, $started, $now, NULL, $started, $started),
            (11, 1, 4, 'free-canceled', 'USD', 'month', 1, 'canceled', 0, $started, $started, $now, $canceled, $started, $canceled)");

        self::assertSame(self::byId($before), self::byId($measures->subscriptions(1, 'ppc_network', 'USD', $now)));
        self::assertSame($arpa, $controller->payback($params, $now)['total']['measured']['arpa']);
    }

    /** @return array<string, array{bool}> */
    public static function paymentTrackingModes(): array
    {
        return ['payment history' => [true], 'no payment history' => [false]];
    }

    public function testRevenueMovesMonthOnMonthInTheAccountsZone(): void
    {
        $measures = new PaybackMeasures(new Connection(self::$db));
        $now = self::utc('2026-12-15 12:00');
        $move = $measures->revenueMovement(1, 'ppc_network', 'USD', 'Asia/Kolkata', $now);

        $zone = new \DateTimeZone('Asia/Kolkata');
        self::assertSame((new \DateTimeImmutable('2026-05-01 00:00', $zone))->getTimestamp(), $move['from']);
        self::assertSame((new \DateTimeImmutable('2026-12-01 00:00', $zone))->getTimestamp() - 1, $move['to']);
        self::assertSame([
            // May->Jun 50, Jun->Jul 50 (+10), Jul->Aug 60 (-20), Aug->Sep 40
            // (nothing in September, but back in October: not lost, and
            // September counts at August's 40), Oct->Nov 50.
            '10' => ['name' => 'Search', 'starting' => 290.0, 'lost' => 0.0, 'contraction' => 20.0,
                'expansion' => 10.0],
            'none' => ['name' => null, 'starting' => 40.0, 'lost' => 0.0, 'contraction' => 0.0, 'expansion' => 0.0],
        ], self::byId($move['rows']));
    }

    public function testAFirstPaidMonthIsNeverExpansionButLeavingAfterItIsChurn(): void
    {
        $t = self::utc('2026-03-01 12:00');
        $this->exec("INSERT INTO 202_customers (customer_id, user_id, merged_into_customer_id, primary_ref,
                first_seen_time, last_activity_time, first_click_id, created_at, updated_at) VALUES
            (8, 1, NULL, 'c8', $t, $t, NULL, $t, $t),
            (9, 1, NULL, 'c9', $t, $t, NULL, $t, $t),
            (10, 1, NULL, 'c10', $t, $t, NULL, $t, $t),
            (11, 1, NULL, 'c11', $t, $t, NULL, $t, $t),
            (12, 1, NULL, 'c12', $t, $t, NULL, $t, $t),
            (13, 1, NULL, 'c13', $t, $t, NULL, $t, $t),
            (14, 1, NULL, 'c14', $t, $t, NULL, $t, $t),
            (15, 1, NULL, 'c15', $t, $t, NULL, $t, $t)");
        $this->exec("INSERT INTO 202_subscriptions (subscription_id, user_id, customer_id, external_sub_id, currency,
                billing_interval, billing_interval_count, status, mrr, started_at, current_period_start,
                current_period_end, canceled_at, created_at, updated_at) VALUES
            (8, 1, 8, 's8', 'USD', 'month', 1, 'active', 49, $t, $t, $t, NULL, $t, $t),
            (9, 1, 9, 's9', 'USD', 'month', 1, 'canceled', 20, $t, $t, $t, $t, $t, $t),
            (10, 1, 10, 's10', 'USD', 'month', 1, 'active', 30, $t, $t, $t, NULL, $t, $t),
            (11, 1, 11, 's11', 'USD', 'month', 1, 'canceled', 10, $t, $t, $t, $t, $t, $t),
            (12, 1, 12, 's12', 'USD', 'month', 1, 'past_due', 10, $t, $t, $t, NULL, $t, $t),
            (13, 1, 13, 's13', 'USD', 'month', 1, 'active', 10, $t, $t, $t, NULL, $t, $t),
            (14, 1, 14, 's14', 'USD', 'month', 1, 'active', 10, $t, $t, $t, NULL, $t, $t),
            (15, 1, 15, 's15', 'USD', 'month', 1, 'active', 30, $t, $t, $t, NULL, $t, $t)");
        // 8: a $1 first month, then the $49 plan. 9: paid once and left.
        // 10: first paid in April, before the months compared, so its May
        // is not its first month and May -> June is expansion. 11: July's
        // renewal paid late in August beside August's own, then September's,
        // then nothing: only September is lost, and August -> September is
        // no contraction. 12: October, then November's paid late in
        // December before now: not lost. 13: July's and August's renewals
        // both paid late, so September holds two: one month's price, no
        // contraction after it. 14: $10 every month and $4 of September's
        // refunded: no contraction (refunds are taken off apart). 15: $10,
        // then a $7 prorated charge on August 1 and the $30 plan: August is
        // $30, so July -> August is $20 of expansion and nothing contracts.
        $events = [
            [20, 8, 8, 1, '2026-09-15 12:00'],
            [21, 8, 8, 49, '2026-10-15 12:00'],
            [22, 8, 8, 49, '2026-11-15 12:00'],
            [23, 9, 9, 20, '2026-10-15 12:00'],
            [24, 10, 10, 10, '2026-04-15 12:00'],
            [25, 10, 10, 10, '2026-05-15 12:00'],
            [26, 10, 10, 30, '2026-06-15 12:00'],
            [27, 11, 11, 10, '2026-06-28 12:00'],
            [28, 11, 11, 10, '2026-08-03 12:00'],
            [29, 11, 11, 10, '2026-08-28 12:00'],
            [30, 11, 11, 10, '2026-09-28 12:00'],
            [31, 12, 12, 10, '2026-10-29 12:00'],
            [32, 12, 12, 10, '2026-12-04 12:00'],
            [33, 13, 13, 10, '2026-06-28 12:00'],
            [34, 13, 13, 10, '2026-08-03 12:00'],
            [35, 13, 13, 10, '2026-09-02 12:00'],
            [36, 13, 13, 10, '2026-09-28 12:00'],
            [37, 13, 13, 10, '2026-10-28 12:00'],
            [38, 13, 13, 10, '2026-11-28 12:00'],
            [39, 14, 14, 10, '2026-05-15 12:00'],
            [40, 14, 14, 10, '2026-06-15 12:00'],
            [41, 14, 14, 10, '2026-07-15 12:00'],
            [42, 14, 14, 10, '2026-08-15 12:00'],
            [43, 14, 14, 10, '2026-09-15 12:00'],
            [44, 14, 14, -4, '2026-09-20 12:00', 'refund'],
            [45, 14, 14, 10, '2026-10-15 12:00'],
            [46, 14, 14, 10, '2026-11-15 12:00'],
            [47, 15, 15, 10, '2026-05-15 12:00'],
            [48, 15, 15, 10, '2026-06-15 12:00'],
            [49, 15, 15, 10, '2026-07-15 12:00'],
            [50, 15, 15, 7, '2026-08-01 12:00'],
            [51, 15, 15, 30, '2026-08-15 12:00'],
            [52, 15, 15, 30, '2026-09-15 12:00'],
            [53, 15, 15, 30, '2026-10-15 12:00'],
            [54, 15, 15, 30, '2026-11-15 12:00'],
        ];
        $rows = [];
        foreach ($events as $event) {
            [$id, $customer, $sub, $amount, $when] = $event;
            $type = $event[5] ?? 'renewal';
            $at = self::utc($when);
            $rows[] = "($id, 1, $customer, '$type', $amount, 'USD', $at, 'subscription', $sub, $at)";
        }
        $this->exec('INSERT INTO 202_revenue_events (event_id, user_id, customer_id, event_type, amount, currency,
                occurred_at, source, subscription_id, created_at) VALUES ' . implode(', ', $rows));

        $measures = new PaybackMeasures(new Connection(self::$db));
        $move = $measures->revenueMovement(1, 'ppc_network', 'USD', 'Asia/Kolkata', self::utc('2026-12-15 12:00'));
        self::assertSame([
            '10' => ['name' => 'Search', 'starting' => 290.0, 'lost' => 0.0, 'contraction' => 20.0,
                'expansion' => 10.0],
            // 40 (customer 3) + 1 and 49 (8) + 20 (9) + 10 and 30 (10) + 10,
            // 10 and 10 (11) + 10 (12) + 40 (13) + 60 (14) + 120 (15), and
            // 11's and 13's empty Julys at June's 10 each (12's empty November
            // is the last month, which starts no pair);
            // lost: 9's 20, 10's June 30 and 11's September 10; expansion:
            // 10's May -> June and 15's July -> August.
            'none' => ['name' => null, 'starting' => 430.0, 'lost' => 60.0, 'contraction' => 0.0,
                'expansion' => 40.0],
        ], self::byId($move['rows']));
    }

    public function testARangeTooLongForTheDailyCostIsRefusedNamingTheFieldNotAnswered500(): void
    {
        // One source with a cost on each of 2,100 days: its own daily series is cut short.
        $this->exec('DELETE FROM 202_dataengine WHERE user_id = 1');
        $this->exec('DELETE FROM 202_users WHERE user_id = 1');
        $this->exec('DELETE FROM 202_users_pref WHERE user_id = 1');
        $this->exec("INSERT INTO 202_users (user_id, user_name, user_pass, user_email, user_dash_email, user_time_register,
                install_hash, user_hash, user_timezone) VALUES (1, 'u1', '', '', '', 0, '', '', 'UTC')");
        $this->exec("INSERT INTO 202_users_pref (user_id, user_account_currency) VALUES (1, 'USD')");
        $now = self::utc('2026-12-15 12:00');
        $days = 2100;
        $from = $now - $days * self::DAY;
        $rows = [];
        for ($d = 0; $d < $days; $d++) {
            $rows[] = sprintf('(1, %d, %d, 0, 1, 10, 0, 0, 0, 0, 0, 0, 0, 0, 6, 6, 0, 0, 0, 1.0)', 100 + $d, $from + $d * self::DAY + 3600);
        }
        try {
            foreach (array_chunk($rows, 1000) as $chunk) {
                $this->exec('INSERT INTO 202_dataengine (user_id, click_id, click_time, aff_campaign_id, ppc_account_id, ppc_network_id,
                        landing_page_id, keyword_id, ip_id, click_referer_site_url_id, device_id, click_filtered, click_bot, click_lead,
                        clicks, click_out, leads, payout, income, cost) VALUES ' . implode(',', $chunk));
            }
            try {
                (new PaybackController(self::$db, 1))->payback(['by' => 'ppc_account', 'gross_margin_pct' => '80',
                    'time_from' => (string) $from, 'time_to' => (string) ($now - 1)], $now);
                self::fail('A range too long for its daily cost was answered.');
            } catch (ValidationException $e) {
                self::assertSame('Range too long', $e->getMessage());
                self::assertSame(422, $e->getCode());
                self::assertArrayHasKey('time_from', $e->getFieldErrors());
            }
        } finally {
            $this->exec('DELETE FROM 202_dataengine WHERE user_id = 1');
            $this->exec('DELETE FROM 202_users_pref WHERE user_id = 1');
        }
    }

    /**
     * A page is summarised on the rows it answers: the read takes one row
     * past the page so `truncated` is a fact, and that row is in no count,
     * verdict or best and worst source (GET /reports/payback, Analyze ›
     * Payback and `p202 ltv payback` all answer through the controller).
     */
    public function testAPageIsSummarisedOnTheRowsItAnswers(): void
    {
        // Spend on both of account 1's accounts its new customers came through.
        $this->exec('TRUNCATE TABLE 202_dataengine');
        $click = self::utc('2026-11-05 12:00');
        $this->exec("INSERT INTO 202_dataengine (user_id, click_id, click_time, ppc_account_id, clicks, cost) VALUES
            (1, 901, $click, 2, 1, 900), (1, 902, $click, 3, 1, 10)");
        try {
            $controller = new PaybackController(self::$db, 1);
            // From October, when the customers' clicks were made.
            $params = ['by' => 'ppc_account', 'gross_margin_pct' => '80',
                'time_from' => (string) self::utc('2026-10-01 00:00'),
                'time_to' => (string) self::utc('2026-11-30 23:59')];
            $now = self::utc('2026-12-15 12:00');
            $whole = $controller->payback($params, $now);
            self::assertFalse($whole['truncated']);
            self::assertGreaterThanOrEqual(2, count($whole['data']), 'two sources, so a page of one leaves one out');

            $page = $controller->payback($params + ['limit' => '1'], $now);
            self::assertTrue($page['truncated']);
            self::assertCount(1, $page['data']);
            self::assertSame($whole['data'][0]['id'], $page['data'][0]['id']);
            $summary = $page['summary'];
            self::assertSame(1, $summary['sources'], 'the row past the page is not counted');
            self::assertSame(1, array_sum($summary['verdicts']));
            self::assertNotNull($whole['summary']['best'], 'the whole answer names a best source');
            self::assertNotSame($whole['summary']['best']['id'], $whole['summary']['worst']['id']);
            self::assertEqualsWithDelta($page['data'][0]['spend'], $summary['spend'], 1e-9);
            foreach (['best', 'worst'] as $end) {
                self::assertSame($page['data'][0]['id'], $summary[$end]['id'] ?? null, "$end names the page's row");
            }
            self::assertSame($whole['total'], $page['total'], 'the total is the account\'s on every page');

            $next = $controller->payback($params + ['limit' => '1', 'offset' => '1'], $now);
            self::assertSame(1, $next['summary']['sources']);
            self::assertSame($whole['data'][1]['id'], $next['data'][0]['id']);
        } finally {
            $this->exec('TRUNCATE TABLE 202_dataengine');
        }
    }
}
