<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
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
            '202_ppc_accounts', '202_ppc_networks', '202_aff_campaigns',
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
        $measures = new PaybackMeasures(new Connection(self::$db));
        $from = self::utc('2026-11-01 00:00');
        $to = self::utc('2026-11-30 23:59');

        self::assertSame([
            '20' => ['name' => 'Social', 'new_customers' => 2],
            'none' => ['name' => null, 'new_customers' => 2],
        ], self::byId($measures->newCustomers(1, 'ppc_network', $from, $to)));

        self::assertSame([
            '10' => ['name' => 'Search', 'new_customers' => 1],
            '20' => ['name' => 'Social', 'new_customers' => 2],
            'none' => ['name' => null, 'new_customers' => 2],
        ], self::byId($measures->newCustomers(1, 'ppc_network', null, null)));

        // By account, the foreign network's account is account 1's own.
        self::assertSame([
            '1' => ['name' => 'Search main', 'new_customers' => 1],
            '2' => ['name' => 'Social main', 'new_customers' => 2],
            '3' => ['name' => 'Odd one', 'new_customers' => 1],
            'none' => ['name' => null, 'new_customers' => 1],
        ], self::byId($measures->newCustomers(1, 'ppc_account', null, null)));
    }

    public function testSubscriptionsAreCountedBySourceInTheAccountsCurrency(): void
    {
        $measures = new PaybackMeasures(new Connection(self::$db));
        $rows = self::byId($measures->subscriptions(1, 'ppc_network', 'USD', self::utc('2026-12-15 12:00')));

        self::assertSame([
            '10' => ['name' => 'Search', 'paying_customers' => 1, 'mrr' => 70.0, 'active' => 2, 'active_annual' => 1,
                'canceled_in_window' => 0, 'other_currency_active' => 0],
            // The euro subscription is in no rate, only counted apart.
            '20' => ['name' => 'Social', 'paying_customers' => 0, 'mrr' => 0.0, 'active' => 0, 'active_annual' => 0,
                'canceled_in_window' => 1, 'other_currency_active' => 1],
            'none' => ['name' => null, 'paying_customers' => 1, 'mrr' => 40.0, 'active' => 1, 'active_annual' => 0,
                'canceled_in_window' => 0, 'other_currency_active' => 0],
        ], $rows);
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
            // May->Jun 50, Jun->Jul 50 (+10), Jul->Aug 60 (-20), Aug->Sep 40 (lost), Oct->Nov 50.
            '10' => ['name' => 'Search', 'starting' => 250.0, 'lost' => 40.0, 'contraction' => 20.0,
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
            (10, 1, NULL, 'c10', $t, $t, NULL, $t, $t)");
        $this->exec("INSERT INTO 202_subscriptions (subscription_id, user_id, customer_id, external_sub_id, currency,
                billing_interval, billing_interval_count, status, mrr, started_at, current_period_start,
                current_period_end, canceled_at, created_at, updated_at) VALUES
            (8, 1, 8, 's8', 'USD', 'month', 1, 'active', 49, $t, $t, $t, NULL, $t, $t),
            (9, 1, 9, 's9', 'USD', 'month', 1, 'canceled', 20, $t, $t, $t, $t, $t, $t),
            (10, 1, 10, 's10', 'USD', 'month', 1, 'active', 30, $t, $t, $t, NULL, $t, $t)");
        // 8: a $1 first month, then the $49 plan. 9: paid once and left.
        // 10: first paid in April, before the months compared, so its May
        // is not its first month and May -> June is expansion.
        $events = [
            [20, 8, 8, 1, '2026-09-15 12:00'],
            [21, 8, 8, 49, '2026-10-15 12:00'],
            [22, 8, 8, 49, '2026-11-15 12:00'],
            [23, 9, 9, 20, '2026-10-15 12:00'],
            [24, 10, 10, 10, '2026-04-15 12:00'],
            [25, 10, 10, 10, '2026-05-15 12:00'],
            [26, 10, 10, 30, '2026-06-15 12:00'],
        ];
        $rows = [];
        foreach ($events as [$id, $customer, $sub, $amount, $when]) {
            $at = self::utc($when);
            $rows[] = "($id, 1, $customer, 'renewal', $amount, 'USD', $at, 'subscription', $sub, $at)";
        }
        $this->exec('INSERT INTO 202_revenue_events (event_id, user_id, customer_id, event_type, amount, currency,
                occurred_at, source, subscription_id, created_at) VALUES ' . implode(', ', $rows));

        $measures = new PaybackMeasures(new Connection(self::$db));
        $move = $measures->revenueMovement(1, 'ppc_network', 'USD', 'Asia/Kolkata', self::utc('2026-12-15 12:00'));
        self::assertSame([
            '10' => ['name' => 'Search', 'starting' => 250.0, 'lost' => 40.0, 'contraction' => 20.0,
                'expansion' => 10.0],
            // 40 (customer 3) + 1 and 49 (8) + 20 (9) + 10 and 30 (10);
            // lost: 9's 20 and 10's June 30; expansion: 10's May -> June only.
            'none' => ['name' => null, 'starting' => 150.0, 'lost' => 50.0, 'contraction' => 0.0,
                'expansion' => 20.0],
        ], self::byId($move['rows']));
    }
}
