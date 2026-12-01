<?php

declare(strict_types=1);

namespace Tests\Ltv;

use Api\V3\Controllers\LtvController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Ltv\LtvMaintenance;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * What the LTV numbers rest on, asserted after every step of generated
 * sequences of the API's own writes (revenue, subscriptions and their
 * events, customer merges) and the maintenance sweep, on a real server:
 *
 *  - a customer's cached rollups are the ledger's sums, and the reconcile
 *    finds nothing to correct (the ingest path and the reconcile are one
 *    rule);
 *  - a merged customer holds nothing, nothing names it, and its pointer
 *    ends at a customer that is not merged;
 *  - the account's MRR is one number however it is asked: the sum over
 *    active subscriptions, the sum of the customers' cached MRR, GET
 *    /ltv/mrr and GET /ltv/summary;
 *  - a cohort row's months sum to its total, and the cohorts sum to the
 *    summary's revenue and customers;
 *  - a subscription's period ends after it starts;
 *  - a customer or subscription row that changed has its updated_at written.
 *
 * A search, not a proof: documentation/invariants/ltv.md says which of
 * these also have an argument.
 *
 * @group integration
 */
final class LedgerRollupsHoldUnderEverySequenceIntegrationTest extends TestCase
{
    private const USER = 1;
    private const TABLES = [
        '202_customers', '202_customer_aliases', '202_customer_field_values', '202_subscriptions',
        '202_revenue_events', '202_revenue_line_items', '202_ltv_webhooks', '202_ltv_webhook_deliveries',
        '202_engagement_events', '202_personalization_tokens', '202_offer_recommendations',
    ];
    private const REFS = ['ann', 'bob', 'cy', 'dee'];
    private const AMOUNTS = [0, 0.01, 9.99, 10, 47.5, 100.12345, 0.000005, 0.000015, 1234567.891, '19.90', 0.1 + 0.2];
    private const EXTERNAL_REFS = [null, null, 'order-1', 'void:order-99', 'VOID:9', 'void-nc:1', 'void:conv:5'];
    private const KEYS = [null, null, null, 'k1', 'k2', 'key:k1'];

    private static ?\mysqli $db = null;

    /** @var array<string, int> how many writes of each kind were taken, so a run of refusals is not a pass */
    private static array $taken = [];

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
        mysqli_report(MYSQLI_REPORT_STRICT);
        try {
            $db = @mysqli_connect(
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        } catch (\Throwable) {
            return;
        }
        if (!$db) {
            return;
        }
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        $db->query("SET SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,"
            . "NO_ENGINE_SUBSTITUTION'");
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::truncate();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
    }

    private static function truncate(): void
    {
        foreach (self::TABLES as $table) {
            self::q('TRUNCATE TABLE ' . $table);
        }
    }

    private static function q(string $sql): \mysqli_result|bool
    {
        self::assertNotNull(self::$db);
        $result = self::$db->query($sql);
        self::assertNotFalse($result, $sql);

        return $result;
    }

    /** @return list<array<string, string|null>> */
    private static function rows(string $sql): array
    {
        $result = self::q($sql);
        self::assertInstanceOf(\mysqli_result::class, $result);

        /** @var list<array<string, string|null>> */
        return $result->fetch_all(MYSQLI_ASSOC);
    }

    /** @return array<string, mixed> one generated write */
    private static function operation(Randomizer $r): array
    {
        $pick = static fn (array $from): mixed => $from[$r->getInt(0, count($from) - 1)];
        $now = time();

        return match ($r->getInt(0, 9)) {
            0, 1, 2, 3 => ['op' => 'revenue', 'body' => array_filter([
                'customer_ref' => $pick(self::REFS),
                'event_type' => $pick(['purchase', 'purchase', 'one_time', 'refund', 'chargeback', 'adjustment']),
                'amount' => $pick(self::AMOUNTS),
                'negative' => $r->getInt(0, 3) === 0,
                'external_ref' => $pick(self::EXTERNAL_REFS),
                'idempotency_key' => $pick(self::KEYS),
                // Months after the customer was first seen, so every cohort column is reached; one before it.
                'occurred_at' => $pick([null, null, $now - 40 * 86400, $now + 35 * 86400, $now + 70 * 86400,
                    $now + 100 * 86400, $now + 130 * 86400, $now + 156 * 86400, $now + 400 * 86400]),
            ], static fn (mixed $v): bool => $v !== null)],
            4, 5 => ['op' => 'subscription', 'body' => [
                'external_sub_id' => $pick(['S1', 'S2', 'S3']),
                'customer_ref' => $pick(self::REFS),
                'amount' => $pick([0, 9.99, 30, 120, 0.07]),
                'billing_interval' => $pick(['day', 'week', 'month', 'year']),
                'billing_interval_count' => $pick([1, 1, 3, 12]),
                'status' => $pick(['trialing', 'active', 'active', 'past_due', 'paused', 'canceled']),
                'grace_days' => $pick([0, 3]),
                'current_period_start' => $now - $pick([86400, 40 * 86400, 400 * 86400]),
                'current_period_end' => $now + $pick([-390 * 86400, -35 * 86400, -4 * 86400, -3600, 86400, 30 * 86400]),
            ]],
            6, 7 => ['op' => 'event', 'sub' => $pick(['S1', 'S2', 'S3']), 'body' => array_filter([
                'event_type' => $pick(['renewal', 'renewal', 'refund', 'cancel']),
                'amount' => $pick([null, 0, 9.99, 30]),
                'occurred_at' => $pick([null, $now, $now - 86400, $now - 45 * 86400]),
                'current_period_end' => $pick([null, null, $now + 86400, $now - 86400, $now - 46 * 86400]),
                'idempotency_key' => $pick(self::KEYS),
                'transaction_id' => $pick([null, null, 'k1', 'key:k1', 'T-9']),
            ], static fn (mixed $v): bool => $v !== null)],
            8 => ['op' => 'merge', 'source' => $pick(self::REFS), 'target' => $pick(self::REFS)],
            default => ['op' => 'sweep'],
        };
    }

    /** @param array<string, mixed> $op */
    private static function apply(LtvController $api, array $op): void
    {
        try {
            switch ($op['op']) {
                case 'revenue':
                    $body = $op['body'];
                    $negative = $body['negative'] ?? false;
                    unset($body['negative']);
                    if ($negative && is_float($body['amount'] ?? null)) {
                        $body['amount'] = -$body['amount'];
                    }
                    $api->recordRevenue($body);
                    break;
                case 'subscription':
                    $api->upsertSubscription($op['body']);
                    break;
                case 'event':
                    // A cancel takes no amount, period or keys; the others are refused with them when they do not fit.
                    $api->subscriptionEvent((string) $op['sub'], $op['body']);
                    break;
                case 'merge':
                    $ids = [];
                    foreach (['source', 'target'] as $side) {
                        $row = self::rows('SELECT customer_id FROM 202_customer_aliases WHERE user_id = ' . self::USER
                            . " AND alias_type = 'custom' AND alias_value = '" . $op[$side] . "'");
                        if ($row === []) {
                            return;
                        }
                        $ids[$side] = (int) $row[0]['customer_id'];
                    }
                    $api->mergeCustomer($ids['target'], ['source_customer_id' => $ids['source']]);
                    break;
                case 'sweep':
                    self::assertNotNull(self::$db);
                    $report = LtvMaintenance::runExclusive(new Connection(self::$db), time() + 60, [LtvMaintenance::SWEEP]);
                    self::assertNotNull($report);
                    self::assertSame([], $report['failed'], 'the sweep ran');
                    $again = LtvMaintenance::runExclusive(new Connection(self::$db), time() + 60, [LtvMaintenance::SWEEP]);
                    self::assertNotNull($again);
                    // At most the second that passed between them can lapse another.
                    self::assertSame(0, $again['past_due'] + $again['canceled'], 'a second sweep moves nothing');
                    break;
            }
        } catch (ValidationException | ConflictException | NotFoundException) {
            // A refusal writes nothing, which the invariants below then hold it to.
            return;
        }
        $kind = $op['op'] . (isset($op['body']['event_type']) ? ':' . $op['body']['event_type'] : '');
        self::$taken[$kind] = (self::$taken[$kind] ?? 0) + 1;
    }

    private const STAMPED = ['202_customers' => 'customer_id', '202_subscriptions' => 'subscription_id'];

    /**
     * Every customer and subscription row with its updated_at set to 1, so a
     * write that leaves the stamp as it was shows (two writes in one second
     * would not).
     *
     * @return array<string, array<string, array<string, string|null>>> table => id => the row
     */
    private static function unstamped(): array
    {
        $rows = [];
        foreach (self::STAMPED as $table => $id) {
            self::q('UPDATE ' . $table . ' SET updated_at = 1');
            foreach (self::rows('SELECT * FROM ' . $table) as $row) {
                $rows[$table][(string) $row[$id]] = $row;
            }
        }

        return $rows;
    }

    /** @param array<string, array<string, array<string, string|null>>> $before */
    private static function assertChangedRowsAreStamped(array $before, string $after): void
    {
        foreach (self::STAMPED as $table => $id) {
            foreach (self::rows('SELECT * FROM ' . $table) as $row) {
                $was = $before[$table][(string) $row[$id]] ?? null;
                if ($was === null) {
                    self::assertGreaterThan(1, (int) $row['updated_at'], 'a new ' . $table . ' row is stamped');
                    continue;
                }
                $changed = array_keys(array_diff_assoc(
                    array_diff_key($row, ['updated_at' => true]),
                    array_diff_key($was, ['updated_at' => true])
                ));
                if ($changed !== []) {
                    self::assertNotSame('1', $row['updated_at'], $table . ' row ' . $row[$id] . ' changed ('
                        . implode(', ', $changed) . ') and kept its updated_at, after ' . $after);
                }
            }
        }
    }

    private static function assertInvariants(LtvController $api, string $after): void
    {
        self::assertNotNull(self::$db);
        $user = self::USER;

        // The rollups are the ledger's sums. The oracle is written here, not read from the code.
        $drift = self::rows(
            "SELECT c.customer_id, c.order_count, c.total_revenue, c.refunded_amount, c.mrr, c.active_subscription_count,
                    COALESCE(e.orders, 0) AS orders, COALESCE(e.revenue, 0) AS revenue,
                    COALESCE(e.refunded, 0) AS refunded, COALESCE(s.mrr, 0) AS sub_mrr, COALESCE(s.n, 0) AS subs
             FROM 202_customers c
             LEFT JOIN (SELECT customer_id, SUM(amount) AS revenue,
                               SUM(event_type IN ('purchase','renewal','one_time')) AS orders,
                               SUM(CASE WHEN event_type IN ('refund','chargeback') THEN -amount ELSE 0 END) AS refunded
                        FROM 202_revenue_events WHERE user_id = {$user} GROUP BY customer_id) e
                    ON e.customer_id = c.customer_id
             LEFT JOIN (SELECT customer_id, SUM(mrr) AS mrr, COUNT(*) AS n FROM 202_subscriptions
                        WHERE user_id = {$user} AND status = 'active' GROUP BY customer_id) s
                    ON s.customer_id = c.customer_id
             WHERE c.user_id = {$user}
               AND (c.order_count <> COALESCE(e.orders, 0) OR c.total_revenue <> COALESCE(e.revenue, 0)
                    OR c.refunded_amount <> COALESCE(e.refunded, 0) OR c.mrr <> COALESCE(s.mrr, 0)
                    OR c.active_subscription_count <> COALESCE(s.n, 0))"
        );
        self::assertSame([], $drift, 'a customer\'s rollups are the ledger\'s sums, after ' . $after);

        // The reconcile and the ingest path are one rule: it finds nothing to correct.
        $report = LtvMaintenance::runExclusive(new Connection(self::$db), time() + 60, [LtvMaintenance::RECONCILE], true);
        self::assertNotNull($report);
        self::assertSame([], $report['failed']);
        self::assertSame(0, $report['reconciled'], 'the reconcile corrects nothing, after ' . $after);

        // A merged customer holds nothing, nothing names it, and its pointer is terminal.
        $merged = self::rows(
            "SELECT m.customer_id FROM 202_customers m
             LEFT JOIN 202_customers t ON t.customer_id = m.merged_into_customer_id AND t.user_id = m.user_id
             WHERE m.user_id = {$user} AND m.merged_into_customer_id IS NOT NULL
               AND (t.customer_id IS NULL OR t.merged_into_customer_id IS NOT NULL
                    OR m.total_revenue <> 0 OR m.order_count <> 0 OR m.mrr <> 0 OR m.refunded_amount <> 0
                    OR m.active_subscription_count <> 0
                    OR EXISTS (SELECT 1 FROM 202_revenue_events e WHERE e.customer_id = m.customer_id)
                    OR EXISTS (SELECT 1 FROM 202_subscriptions s WHERE s.customer_id = m.customer_id)
                    OR EXISTS (SELECT 1 FROM 202_customer_aliases a WHERE a.customer_id = m.customer_id))"
        );
        self::assertSame([], $merged, 'a merged customer holds nothing and points at a customer, after ' . $after);

        // One MRR, however it is asked.
        $activeMrr = self::rows("SELECT COALESCE(SUM(mrr), 0) AS mrr, COUNT(*) AS n FROM 202_subscriptions"
            . " WHERE user_id = {$user} AND status = 'active'")[0];
        $mrr = $api->mrr([])['data'];
        $summary = $api->summary([])['data'];
        self::assertEqualsWithDelta((float) $activeMrr['mrr'], $mrr['mrr'], 1e-6, 'GET /ltv/mrr, after ' . $after);
        self::assertEqualsWithDelta((float) $activeMrr['mrr'], $summary['mrr'], 1e-6, 'GET /ltv/summary mrr, after ' . $after);
        self::assertSame((int) $activeMrr['n'], $mrr['active_subscriptions']);
        self::assertSame((int) $activeMrr['n'], $summary['active_subscriptions']);

        // The summary is the ledger: every event is a customer's who is not merged.
        $ledger = self::rows("SELECT COALESCE(SUM(amount), 0) AS revenue FROM 202_revenue_events WHERE user_id = {$user}")[0];
        self::assertEqualsWithDelta((float) $ledger['revenue'], $summary['total_revenue'], 1e-6, 'summary revenue, after ' . $after);

        // Cohorts: the months sum to the row, the rows to the summary.
        $cohorts = $api->cohorts(['months' => '24'])['data'];
        $revenue = 0.0;
        $customers = 0;
        foreach ($cohorts as $row) {
            $months = $row['m0'] + $row['m1'] + $row['m2'] + $row['m3'] + $row['m4'] + $row['m5_plus'];
            self::assertEqualsWithDelta($row['total_revenue'], $months, 1e-6, 'a cohort\'s months sum to it, after ' . $after);
            $revenue += $row['total_revenue'];
            $customers += $row['customers'];
        }
        self::assertEqualsWithDelta($summary['total_revenue'], $revenue, 1e-6, 'the cohorts sum to the summary, after ' . $after);
        self::assertSame($summary['customers'], $customers, 'every customer is in one cohort, after ' . $after);

        // A period ends after it starts.
        self::assertSame([], self::rows("SELECT external_sub_id, current_period_start, current_period_end"
            . " FROM 202_subscriptions WHERE user_id = {$user} AND current_period_end <= current_period_start"),
            'a subscription\'s period ends after it starts, after ' . $after);
    }

    public function testTheNumbersHoldAfterEveryStepOfGeneratedSequences(): void
    {
        self::assertNotNull(self::$db);
        $db = self::$db;
        // One write of each kind first, held to the same rules, so every kind
        // is taken whatever the seed draws (a refund event is drawn rarely
        // with a body it accepts).
        $api = new LtvController($db, self::USER);
        self::truncate();
        $now = time();
        foreach ([
            ['op' => 'revenue', 'body' => ['customer_ref' => 'ann', 'event_type' => 'purchase', 'amount' => 47.5]],
            ['op' => 'revenue', 'body' => ['customer_ref' => 'ann', 'event_type' => 'refund', 'amount' => 7]],
            ['op' => 'revenue', 'body' => ['customer_ref' => 'ann', 'event_type' => 'chargeback', 'amount' => 1]],
            ['op' => 'revenue', 'body' => ['customer_ref' => 'bob', 'event_type' => 'adjustment', 'amount' => 2]],
            ['op' => 'subscription', 'body' => ['external_sub_id' => 'S1', 'customer_ref' => 'bob', 'amount' => 30,
                'current_period_start' => $now - 86400, 'current_period_end' => $now + 86400]],
            ['op' => 'event', 'sub' => 'S1', 'body' => ['event_type' => 'renewal', 'transaction_id' => 'T-1']],
            ['op' => 'event', 'sub' => 'S1', 'body' => ['event_type' => 'refund', 'amount' => 9.99, 'transaction_id' => 'T-2']],
            ['op' => 'merge', 'source' => 'bob', 'target' => 'ann'],
            ['op' => 'event', 'sub' => 'S1', 'body' => ['event_type' => 'cancel']],
            ['op' => 'sweep'],
        ] as $i => $op) {
            $kind = $op['op'] . (isset($op['body']['event_type']) ? ':' . $op['body']['event_type'] : '');
            $taken = self::$taken[$kind] ?? 0;
            $before = self::unstamped();
            self::apply($api, $op);
            self::assertSame($taken + 1, self::$taken[$kind] ?? 0, 'the directed ' . $kind . ' was taken');
            self::assertChangedRowsAreStamped($before, 'directed step ' . $i . ' (' . $kind . ')');
            self::assertInvariants($api, 'directed step ' . $i . ' (' . $kind . ')');
        }
        self::$taken = [];
        Property::forAllSequences(
            'LTV rollups, MRR, cohorts and merge pointers hold after every write',
            static function () use ($db): LtvController {
                self::truncate();

                return new LtvController($db, self::USER);
            },
            static fn (Randomizer $r, int $i): array => self::operation($r),
            static function (LtvController $api, array $op, int $i): void {
                $before = self::unstamped();
                self::apply($api, $op);
                self::assertChangedRowsAreStamped($before, 'step ' . $i . ' (' . $op['op'] . ')');
                self::assertInvariants($api, 'step ' . $i . ' (' . $op['op'] . ')');
            },
            40,
            14
        );
        // The directed steps above take every kind; the generated ones are not all refusals.
        self::assertGreaterThan(0, array_sum(self::$taken), 'the generated sequences took no write');
    }

    /**
     * The counterexample the search found, kept as a case of its own: an
     * adjustment whose external_ref the caller chose to start "void:" took
     * an order off the customer at the next reconcile, and the ingest path
     * had not.
     */
    public function testACallersExternalRefIsNotAVoid(): void
    {
        self::assertNotNull(self::$db);
        self::truncate();
        $api = new LtvController(self::$db, self::USER);
        $api->recordRevenue(['customer_ref' => 'ann', 'amount' => 10]);
        $api->recordRevenue(['customer_ref' => 'ann', 'amount' => 5]);
        $api->recordRevenue(['customer_ref' => 'ann', 'event_type' => 'adjustment', 'amount' => 0, 'external_ref' => 'void:order-99']);
        $api->recordRevenue(['customer_ref' => 'ann', 'event_type' => 'adjustment', 'amount' => -1, 'external_ref' => 'VOID:9']);

        $orders = static fn (): int => (int) self::rows('SELECT order_count FROM 202_customers WHERE user_id = ' . self::USER)[0]['order_count'];
        self::assertSame(2, $orders());
        $report = LtvMaintenance::runExclusive(new Connection(self::$db), time() + 60, [LtvMaintenance::RECONCILE], true);
        self::assertNotNull($report);
        self::assertSame(0, $report['reconciled']);
        self::assertSame(2, $orders(), 'two orders, whatever a later adjustment calls itself');
    }

    /**
     * The other half of that rule: this install's own void of an order, the
     * event a deleted conversion leaves, still takes the order off in the
     * reconcile as it did in the delete; the void of a conversion that was
     * no order (a negative payout, ledgered as an adjustment) takes none.
     */
    public function testADeletedConversionsVoidStillTakesItsOrderOff(): void
    {
        self::assertNotNull(self::$db);
        self::truncate();
        require_once __DIR__ . '/../../202-config/static-endpoint-helpers.php';
        foreach (['202_conversion_logs', '202_clicks', '202_clicks_spy', '202_clicks_tracking'] as $table) {
            self::q('TRUNCATE TABLE ' . $table);
        }
        $sales = [];
        // The click rows name only what a conversion reads, as LtvDatabaseIntegrationTest's do.
        $strict = self::rows('SELECT @@SESSION.sql_mode AS mode')[0]['mode'];
        self::q("SET SESSION sql_mode = ''");
        foreach ([[7101, '10.0'], [7102, '20.0'], [7103, '-4.0']] as [$click, $payout]) {
            foreach (['202_clicks', '202_clicks_spy'] as $table) {
                self::q("INSERT INTO $table SET click_id = $click, user_id = " . self::USER . ', aff_campaign_id = 7,'
                    . ' click_payout = 10, click_cpc = 0, click_lead = 0, click_time = 1700000000');
            }
            $recorded = p202RecordConversion(self::$db, [
                'click_id' => $click, 'campaign_id' => '7', 'user_id' => (string) self::USER, 'click_time' => 1700000000,
                'conv_time' => 1700000100, 'time_difference' => '0 days, 0 hours, 1 min and 40 sec', 'ip' => '203.0.113.9',
                'pixel_type' => 3, 'user_agent' => 'InvariantTest/1.0', 'click_payout' => $payout, 'once_per_click' => false,
            ], \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, $payout, 'V-' . $click, ['customer_ref' => 'ann'], []);
            $sales[$click] = (int) $recorded['conv_id'];
            self::assertGreaterThan(0, $sales[$click], 'the conversion on click ' . $click . ' was recorded');
        }
        self::q("SET SESSION sql_mode = '" . $strict . "'");
        $rollup = static fn (): array => self::rows('SELECT order_count, total_revenue FROM 202_customers WHERE user_id = ' . self::USER)[0];
        self::assertSame(['order_count' => '2', 'total_revenue' => '26.00000'], $rollup());

        $conversions = new \Prosper202\Conversion\MysqlConversionRepository(new Connection(self::$db));
        $conversions->softDelete($sales[7101], self::USER);
        $conversions->softDelete($sales[7103], self::USER);
        self::assertSame(['order_count' => '1', 'total_revenue' => '20.00000'], $rollup(), 'the delete took one order off');
        self::assertSame(
            [['external_ref' => 'void-nc:conv:' . $sales[7103]], ['external_ref' => 'void:conv:' . $sales[7101]]],
            self::rows("SELECT external_ref FROM 202_revenue_events WHERE external_ref LIKE 'void%' ORDER BY external_ref")
        );
        $report = LtvMaintenance::runExclusive(new Connection(self::$db), time() + 60, [LtvMaintenance::RECONCILE], true);
        self::assertNotNull($report);
        self::assertSame([], $report['failed']);
        self::assertSame(0, $report['reconciled'], 'the reconcile counts the void as the delete did');
        self::assertSame(['order_count' => '1', 'total_revenue' => '20.00000'], $rollup());
    }

    /**
     * The other counterexample the search found: the cache added an amount
     * as a double and the ledger stores it as a decimal, so a sixth decimal
     * left them 0.00001 apart.
     */
    public function testAnAmountWithASixthDecimalIsAddedAsTheLedgerStoresIt(): void
    {
        self::assertNotNull(self::$db);
        self::truncate();
        $api = new LtvController(self::$db, self::USER);
        $api->recordRevenue(['customer_ref' => 'ann', 'event_type' => 'one_time', 'amount' => 47.5]);
        $api->recordRevenue(['customer_ref' => 'ann', 'event_type' => 'refund', 'amount' => 0.000015]);

        $cache = self::rows('SELECT total_revenue, refunded_amount FROM 202_customers WHERE user_id = ' . self::USER)[0];
        $ledger = self::rows('SELECT SUM(amount) AS revenue FROM 202_revenue_events WHERE user_id = ' . self::USER)[0];
        self::assertSame('47.49998', $ledger['revenue']);
        self::assertSame(['total_revenue' => '47.49998', 'refunded_amount' => '0.00002'], $cache);
    }

    /**
     * LTV-20: a merge moves the source's subscriptions to the target and
     * announces each as subscription.changed (action upsert, the target's
     * customer id), as an upsert that moves one does, in the merge's
     * transaction; the target's own subscription is not announced.
     */
    public function testAMergeAnnouncesEachSubscriptionItMoves(): void
    {
        self::assertNotNull(self::$db);
        self::truncate();
        self::q('INSERT INTO 202_ltv_webhooks SET user_id = ' . self::USER . ", webhook_url = 'https://hooks.example/p202',"
            . " webhook_secret = 'whsec-merge', subscribed_events = 'subscription.changed', status = 'active',"
            . ' created_at = 1, updated_at = 1');
        $api = new LtvController(self::$db, self::USER);
        $ids = [];
        foreach (['S1' => 'ann', 'S2' => 'ann', 'S3' => 'bob'] as $sub => $ref) {
            $ids[$sub] = (int) $api->upsertSubscription(['external_sub_id' => $sub, 'customer_ref' => $ref, 'amount' => 30])['data']['subscriptionId'];
        }
        $customer = static fn (string $ref): int => (int) self::rows(
            "SELECT customer_id FROM 202_customer_aliases WHERE user_id = " . self::USER . " AND alias_value = '" . $ref . "'"
        )[0]['customer_id'];
        [$ann, $bob] = [$customer('ann'), $customer('bob')];
        self::q('DELETE FROM 202_ltv_webhook_deliveries');

        $api->mergeCustomer($bob, ['source_customer_id' => $ann]);

        $announced = [];
        foreach (self::rows("SELECT payload FROM 202_ltv_webhook_deliveries WHERE event_name = 'subscription.changed'") as $row) {
            $data = json_decode((string) $row['payload'], true, 16, JSON_THROW_ON_ERROR)['data'];
            $announced[$data['subscription_id']] = [$data['customer_id'], $data['action']];
        }
        ksort($announced);
        self::assertSame([$ids['S1'] => [$bob, 'upsert'], $ids['S2'] => [$bob, 'upsert']], $announced);
        self::assertSame(
            [['customer_id' => (string) $bob]],
            self::rows('SELECT DISTINCT customer_id FROM 202_subscriptions')
        );
    }

    /**
     * LTV-13, accepted: a renewal's ledger key is `sub:<id>:<type>:key:<k>`
     * from an idempotency_key and `sub:<id>:<type>:<t>` from a
     * transaction_id, so the transaction id `key:abc` and the idempotency key
     * `abc` are one key. Which comes second is refused 422 naming the field
     * its key came from, records nothing, and the first stands; documented in
     * documentation/api/20-ltv.md. Another subscription or event type, or an
     * id with no such prefix, is its own key.
     */
    public function testATransactionIdSpelledAsAScopedIdempotencyKeyIsRefusedNotRecorded(): void
    {
        self::assertNotNull(self::$db);
        self::truncate();
        $api = new LtvController(self::$db, self::USER);
        foreach (['S1', 'S2'] as $sub) {
            $api->upsertSubscription(['external_sub_id' => $sub, 'customer_ref' => 'ann', 'amount' => 30]);
        }
        $renewals = static fn (): string => self::rows(
            "SELECT COUNT(*) AS n FROM 202_revenue_events WHERE event_type = 'renewal'"
        )[0]['n'];
        $refused = static function (array $event, string $field) use ($api): string {
            try {
                $api->subscriptionEvent('S1', ['event_type' => 'renewal'] + $event);
            } catch (ValidationException $e) {
                self::assertSame(422, $e->getCode());
                self::assertSame([$field], array_keys($e->getFieldErrors()));

                return $e->getMessage();
            }
            self::fail('recorded: ' . json_encode($event));
        };

        $api->subscriptionEvent('S1', ['event_type' => 'renewal', 'idempotency_key' => 'abc']);
        self::assertStringContainsString('sent "key:abc"', $refused(['transaction_id' => 'key:abc'], 'transaction_id'));
        self::assertSame('1', $renewals());

        $api->subscriptionEvent('S1', ['event_type' => 'renewal', 'transaction_id' => 'key:xyz']);
        $refused(['idempotency_key' => 'xyz'], 'idempotency_key');
        self::assertSame('2', $renewals());

        // Not the same key: another subscription, another event type, no prefix.
        $api->subscriptionEvent('S2', ['event_type' => 'renewal', 'transaction_id' => 'key:abc']);
        $api->subscriptionEvent('S1', ['event_type' => 'refund', 'amount' => 1, 'transaction_id' => 'key:abc']);
        $api->subscriptionEvent('S1', ['event_type' => 'renewal', 'transaction_id' => 'abc']);
        self::assertSame('4', $renewals());
    }

    /** A renewal's period ends after the renewal, as an upsert's period ends after it starts. */
    public function testARenewalCannotEndItsPeriodBeforeItStarts(): void
    {
        self::assertNotNull(self::$db);
        self::truncate();
        $api = new LtvController(self::$db, self::USER);
        $now = time();
        $api->upsertSubscription(['external_sub_id' => 'S1', 'customer_ref' => 'ann', 'amount' => 30,
            'current_period_start' => $now - 100, 'current_period_end' => $now + 1000]);
        foreach ([$now - 50000, $now] as $end) {
            try {
                $api->subscriptionEvent('S1', ['event_type' => 'renewal', 'occurred_at' => $now, 'current_period_end' => $end]);
                self::fail('a renewal ending its period at ' . ($end - $now) . 's from its start was recorded');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('current_period_end', $e->getFieldErrors());
                self::assertStringContainsString('must be after the renewal\'s occurred_at', $e->getMessage());
            }
        }
        self::assertSame('0', self::rows('SELECT COUNT(*) AS n FROM 202_revenue_events')[0]['n'], 'the refused renewal recorded no money');
        $api->subscriptionEvent('S1', ['event_type' => 'renewal', 'occurred_at' => $now, 'current_period_end' => $now + 1]);
        $sub = self::rows('SELECT current_period_start, current_period_end FROM 202_subscriptions')[0];
        self::assertSame([(string) $now, (string) ($now + 1)], [$sub['current_period_start'], $sub['current_period_end']]);
    }
}
