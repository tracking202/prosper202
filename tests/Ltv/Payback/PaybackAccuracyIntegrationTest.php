<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback;

use Api\V3\Controllers\PaybackController;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Ltv\Payback\PaybackEngine;
use Prosper202\Ltv\Payback\PaybackMeasures;

/**
 * GET /reports/payback's money figures on a book whose truth is known,
 * through the controller and a real server: a steady book of subscribers at
 * 50 a month, each staying a seeded geometric lifetime and, where asked,
 * paying 2% more each month they stay; ten new paying customers and fifteen
 * leads in November, with 1000 spent in November.
 *
 * Skips unless P202_TEST_DB_HOST names a server; it truncates tables, so
 * point P202_TEST_DB_NAME at a scratch database.
 *
 * @group integration
 */
final class PaybackAccuracyIntegrationTest extends TestCase
{
    private static ?\mysqli $db = null;

    /** @var list<array{start: int, cancel: ?int}> the book's subscriptions as seeded */
    private array $subs = [];

    private int $nextCustomer = 0;
    private int $nextEvent = 0;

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
            ['202_clicks', '202_click_latest_visits', '202_customers', '202_subscriptions', '202_revenue_events',
                '202_ppc_accounts', '202_ppc_networks', '202_aff_campaigns', '202_dataengine'] as $table
        ) {
            $this->exec("TRUNCATE TABLE $table");
        }
        $this->exec('DELETE FROM 202_users_pref WHERE user_id = 1');
        $this->exec('DELETE FROM 202_users WHERE user_id = 1');
        $this->exec("INSERT INTO 202_users (user_id, user_name, user_pass, user_email, user_dash_email,
                user_time_register, install_hash, user_hash, user_timezone) VALUES (1, 'u1', '', '', '', 0, '', '', 'UTC')");
        $this->exec("INSERT INTO 202_users_pref (user_id, user_account_currency) VALUES (1, 'USD')");
        $t = self::utc('2025-01-01 00:00');
        $this->exec("INSERT INTO 202_ppc_networks (ppc_network_id, user_id, ppc_network_name, ppc_network_time)
            VALUES (10, 1, 'Search', $t)");
        $this->exec("INSERT INTO 202_ppc_accounts (ppc_account_id, user_id, ppc_network_id, ppc_account_name,
                ppc_account_time) VALUES (1, 1, 10, 'Search main', $t)");
        $this->subs = [];
        $this->nextCustomer = 0;
        $this->nextEvent = 0;
    }

    private static function utc(string $utc): int
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->getTimestamp();
    }

    private static function now(): int
    {
        return self::utc('2026-12-15 12:00');
    }

    private function exec(string $sql): void
    {
        self::assertTrue(self::$db->query($sql), $sql);
    }

    private function customer(int $firstSeen, ?int $clickTime): int
    {
        $id = ++$this->nextCustomer;
        if ($clickTime !== null) {
            $this->exec("INSERT INTO 202_clicks (click_id, user_id, ppc_account_id, click_time)
                VALUES ($id, 1, 1, $clickTime)");
            $this->exec("INSERT INTO 202_click_latest_visits (click_id, click_time) VALUES ($id, $clickTime)");
        }
        $click = $clickTime === null ? 'NULL' : (string) $id;
        $this->exec("INSERT INTO 202_customers (customer_id, user_id, primary_ref, first_seen_time,
                last_activity_time, first_click_id, created_at, updated_at)
            VALUES ($id, 1, 'c$id', $firstSeen, $firstSeen, $click, $firstSeen, $firstSeen)");

        return $id;
    }

    /** A monthly subscription paying 50, grown by $growth a month, every month from $start until $cancel. */
    private function subscription(int $customer, int $start, ?int $cancel, float $growth): void
    {
        $id = count($this->subs) + 1;
        $events = [];
        $amount = 50.0;
        for ($k = 0;; $k++) {
            $at = (new \DateTimeImmutable('@' . $start))->modify("+$k months")->getTimestamp();
            if ($at > self::now() || ($cancel !== null && $at >= $cancel)) {
                break;
            }
            $amount = round(50.0 * (1 + $growth) ** $k, 2);
            $event = ++$this->nextEvent;
            $events[] = "($event, 1, $customer, 'renewal', $amount, 'USD', $at, 'subscription', $id, $at)";
        }
        $status = $cancel === null ? 'active' : 'canceled';
        $before = $cancel === null ? 'NULL' : "'active'";
        $canceled = $cancel ?? 'NULL';
        $now = self::now();
        $this->exec("INSERT INTO 202_subscriptions (subscription_id, user_id, customer_id, external_sub_id, currency,
                billing_interval, billing_interval_count, status, status_before_cancel, mrr, started_at,
                current_period_start, current_period_end, canceled_at, created_at, updated_at)
            VALUES ($id, 1, $customer, 's$id', 'USD', 'month', 1, '$status', $before, $amount, $start, $now, $now,
                $canceled, $start, $start)");
        foreach (array_chunk($events, 500) as $chunk) {
            $this->exec('INSERT INTO 202_revenue_events (event_id, user_id, customer_id, event_type, amount,
                    currency, occurred_at, source, subscription_id, created_at) VALUES ' . implode(', ', $chunk));
        }
        $this->exec("UPDATE 202_customers SET total_revenue = $amount WHERE customer_id = $customer");
        $this->subs[] = ['start' => $start, 'cancel' => $cancel];
    }

    /**
     * Fifteen subscribers a month from January 2025, each staying a seeded
     * geometric lifetime at 4% a month; November's ten payers and fifteen
     * leads; $lagged more who clicked in October and signed up in November;
     * 1000 spent in November and 500 in October.
     */
    private function seed(float $growth, int $lagged = 0): void
    {
        mt_srand(7);
        $now = self::now();
        for ($m = 0; $m < 22; $m++) {
            for ($i = 0; $i < 15; $i++) {
                $start = (new \DateTimeImmutable('2025-01-15 12:00', new \DateTimeZone('UTC')))
                    ->modify("+$m months")->getTimestamp() + $i * 3600;
                $life = log(max(1e-12, mt_rand() / mt_getrandmax())) / log(0.96);
                $cancel = $start + (int) ($life * 30.4375 * 86400);
                $this->subscription($this->customer($start, $start), $start, $cancel < $now ? $cancel : null, $growth);
            }
        }
        for ($i = 0; $i < 25; $i++) {
            $at = self::utc('2026-11-10 12:00') + $i * 60;
            $customer = $this->customer($at, $at);
            if ($i < 10) {
                $this->subscription($customer, $at, null, $growth);
            }
        }
        for ($i = 0; $i < $lagged; $i++) {
            $seen = self::utc('2026-11-03 12:00') + $i * 60;
            $this->subscription($this->customer($seen, self::utc('2026-10-20 12:00') + $i * 60), $seen, null, $growth);
        }
        $this->exec('INSERT INTO 202_dataengine (user_id, click_id, click_time, ppc_account_id, ppc_network_id, clicks,
                cost) VALUES (1, 9001, ' . self::utc('2026-11-05 12:00') . ', 1, 10, 1, 1000),
                (1, 9002, ' . self::utc('2026-10-20 12:00') . ', 1, 10, 1, 500)');
    }

    /** @return array<string, mixed> */
    private static function payback(string $from, string $to): array
    {
        return (new PaybackController(self::$db, 1))->payback([
            'gross_margin_pct' => '80',
            'time_from' => (string) self::utc($from),
            'time_to' => (string) self::utc($to),
        ], self::now());
    }

    /** @return array<string, mixed> */
    private static function november(): array
    {
        return self::payback('2026-11-01 00:00', '2026-11-30 23:59');
    }

    public function testTheCostIsTheSpendOverTheNewCustomersWhoPaid(): void
    {
        $this->seed(0.0);
        $answer = self::november();
        $total = $answer['total'];

        self::assertSame(25, $total['new_identified']);
        self::assertSame(10, $total['new_customers'], 'the fifteen leads never paid');
        self::assertEqualsWithDelta(100.0, $total['paid']['cac'], 1e-9, '1000 over 10, not over 25');
        self::assertEqualsWithDelta(100.0, $answer['data'][0]['cac'], 1e-9);
        // Lifetime value is per paying customer, so the ratio is on one base.
        self::assertEqualsWithDelta($total['ltv'] / 100.0, $total['paid']['ltv_cac'], 1e-9);
    }

    public function testChurnIsCancellationsOverTheMonthsEachSubscriptionBilledInTheWindow(): void
    {
        $this->seed(0.0);
        $now = self::now();
        $windowStart = $now - PaybackMeasures::CHURN_WINDOW_DAYS * 86400;
        $canceled = 0;
        $seconds = 0;
        $atStart = 0;
        foreach ($this->subs as $sub) {
            $end = min($sub['cancel'] ?? $now, $now);
            $seconds += max(0, $end - max($sub['start'], $windowStart));
            if ($sub['cancel'] !== null && $sub['cancel'] > $windowStart && $sub['cancel'] <= $now) {
                $canceled++;
            }
            if ($sub['start'] < $windowStart && ($sub['cancel'] === null || $sub['cancel'] > $windowStart)) {
                $atStart++;
            }
        }
        $months = $seconds / PaybackMeasures::MONTH_SECONDS;
        $measured = self::november()['total']['measured'];

        self::assertSame($canceled, $measured['canceled_in_window']);
        self::assertEqualsWithDelta($months, $measured['exposure_months'], 1e-6);
        self::assertEqualsWithDelta(($canceled + 1 / 6) / $months, $measured['logo_churn'], 1e-12);
        // The subscribers who joined in the window count for the months they
        // billed, not as if each had billed all of it.
        $joined = count(array_filter($this->subs, static fn (array $s): bool => $s['start'] >= $windowStart));
        self::assertGreaterThan(0, $joined);
        $months90 = PaybackMeasures::CHURN_WINDOW_DAYS * 86400 / PaybackMeasures::MONTH_SECONDS;
        self::assertLessThan(($atStart + $joined) * $months90, $measured['exposure_months']);
        self::assertEqualsWithDelta(0.04, $measured['logo_churn'], 0.015, 'the book churns 4% a month');
    }

    /**
     * Lifetime value as a new customer earns it: 50 a month at an 80%
     * margin, grown by the book's growth and lost at its measured revenue
     * churn, over 60 months (PaybackEngine with the true start and growth). Today's revenue per account holds the growth
     * of customers who have stayed; starting from it and growing it again
     * counted the growth twice.
     */
    public function testLifetimeValueStartsFromWhatANewCustomerPaysAndGrowsOnce(): void
    {
        foreach ([0.0, 0.02] as $growth) {
            $this->setUp();
            $this->seed($growth);
            $total = self::november()['total'];
            $measured = $total['measured'];
            $truth = PaybackEngine::calc([
                'paid_spend' => 1000.0, 'paid_customers' => 10.0, 'arpa' => 50.0, 'gross_margin' => 0.8,
                'logo_churn' => $measured['logo_churn'], 'revenue_churn' => $measured['revenue_churn'],
                'expansion' => $growth, 'horizon_months' => 60.0,
            ])['ltv'];

            if ($growth > 0) {
                self::assertGreaterThan(50.0 * (1 + $growth) ** 6, $measured['arpa'], 'today\'s holds years of growth');
            }
            // Growth on under two years of history is only partly believed
            // (growth_weight), so the figure may sit a little under the truth,
            // never over it: counted twice, growth put it 17% over.
            self::assertLessThan(1.03 * $truth, $total['ltv'], "growth $growth");
            self::assertGreaterThan(0.92 * $truth, $total['ltv'], "growth $growth");
        }
    }

    public function testACustomerCountsInTheRangeTheClickThatBroughtThemWasIn(): void
    {
        $this->seed(0.0, 5);
        $november = self::november()['total'];
        self::assertSame(10, $november['new_customers'], 'the five who clicked in October are not November\'s');
        self::assertEqualsWithDelta(100.0, $november['paid']['cac'], 1e-9);

        $from = self::utc('2026-10-01 00:00');
        $to = self::utc('2026-10-31 23:59');
        $book = count(array_filter($this->subs, static fn (array $s): bool => $s['start'] >= $from
            && $s['start'] <= $to));
        self::assertSame(15, $book, 'the book\'s October joiners, who signed up as they clicked');
        $october = self::payback('2026-10-01 00:00', '2026-10-31 23:59')['total'];
        self::assertSame($book + 5, $october['new_customers'], 'October\'s spend brought the five');
        self::assertEqualsWithDelta(500.0 / ($book + 5), $october['paid']['cac'], 1e-9);
    }
}
