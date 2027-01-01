<?php

declare(strict_types=1);

namespace Tests\Conversion;

use Api\V3\Controllers\LtvController;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Ltv\MysqlCustomerRepository;

/**
 * Sales that arrive together are all recorded. Two that name a customer
 * deadlock (each locks the gap its transaction id would be in, and both then
 * insert there), and one retry was not enough for four: about one postback in
 * four with a `cust=` answered 500 and its sale was not recorded. A payment
 * posted to the API had the same one retry, a subscription's renewal none.
 *
 * @group integration
 */
final class SalesAtOnceIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 6671;
    private const CAMPAIGN = 6671;
    private const CLICK = 66710001;
    private const PROCESSES = 4;
    private const SALES = 12;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
        self::user(self::USER);
        self::row('202_aff_campaigns', [
            'aff_campaign_id' => self::CAMPAIGN, 'user_id' => self::USER, 'aff_network_id' => 0, 'aff_campaign_name' => 'store',
            'aff_campaign_url' => 'https://shop.example/', 'aff_campaign_payout' => 3, 'aff_campaign_foreign_payout' => 3,
            'aff_campaign_time' => 1, 'payout_mode' => 'accumulate',
        ]);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    private static function cleanUp(): void
    {
        self::q('SET SESSION sql_mode = \'\'');
        self::q('DELETE FROM 202_attribution_pending WHERE conv_id IN (SELECT conv_id FROM 202_conversion_logs WHERE user_id = ' . self::USER . ')');
        foreach (['202_conversion_logs', '202_clicks', '202_clicks_spy', '202_revenue_events', '202_subscriptions', '202_customer_aliases', '202_customers',
            '202_aff_campaigns', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
        self::q('DELETE FROM 202_clicks_tracking WHERE click_id BETWEEN ' . self::CLICK . ' AND ' . (self::CLICK + 999));
    }

    /** @return array<string, array{string}> */
    public static function kinds(): array
    {
        return ['a conversion that names a customer' => ['sale'], 'a payment posted to the API' => ['payment'], 'a renewal' => ['renewal']];
    }

    /** @dataProvider kinds */
    public function testEverySaleOfSeveralAtOnceIsRecorded(string $kind): void
    {
        $sales = self::PROCESSES * self::SALES;
        $ltv = new LtvController(self::$db, self::USER);
        for ($click = self::CLICK; $click < self::CLICK + $sales; $click++) {
            foreach (['202_clicks', '202_clicks_spy'] as $table) {
                self::row($table, ['click_id' => $click, 'user_id' => self::USER, 'aff_campaign_id' => self::CAMPAIGN, 'ppc_account_id' => 0,
                    'click_cpc' => 0, 'click_payout' => 3, 'click_lead' => 0, 'click_time' => 1_700_000_000]);
            }
            self::row('202_clicks_tracking', ['click_id' => $click, 'c1_id' => 0, 'c2_id' => 0, 'c3_id' => 0, 'c4_id' => 0]);
            if ($kind === 'renewal') {
                $ltv->upsertSubscription(['customer_ref' => "buyer-$click", 'customer_ref_type' => 'custom', 'external_sub_id' => "sub-$click",
                    'amount' => 5, 'billing_interval' => 'month', 'status' => 'active']);
            }
        }

        $start = microtime(true) + 1.5;
        $processes = $outputs = [];
        for ($i = 0; $i < self::PROCESSES; $i++) {
            $process = proc_open(
                [PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_log=/dev/null', __DIR__ . '/fixtures/sales-at-once.php', (string) $start, (string) (self::CLICK + $i * self::SALES), (string) self::SALES, $kind],
                [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
                $pipes,
                null,
                ['P202_TEST_SALES_USER' => (string) self::USER] + getenv()
            );
            self::assertIsResource($process);
            $processes[$i] = $process;
            $outputs[$i] = $pipes[1];
        }
        $said = '';
        foreach ($processes as $i => $process) {
            $said .= stream_get_contents($outputs[$i]);
            self::assertSame(0, proc_close($process), $said);
        }

        self::assertSame('', $said, 'no sale failed');
        $recorded = self::$db->query('SELECT COUNT(*), COUNT(DISTINCT transaction_id), COUNT(DISTINCT customer_id), SUM(amount)'
            . ' FROM 202_revenue_events WHERE user_id = ' . self::USER);
        self::assertInstanceOf(\mysqli_result::class, $recorded);
        self::assertSame([$sales, $sales, $sales, 5 * $sales], array_map(intval(...), (array) $recorded->fetch_row()), 'each once');
        if ($kind === 'sale') {
            $recorded = self::$db->query('SELECT COUNT(*), COUNT(DISTINCT click_id) FROM 202_conversion_logs WHERE user_id = ' . self::USER);
            self::assertInstanceOf(\mysqli_result::class, $recorded);
            self::assertSame([$sales, $sales], array_map(intval(...), (array) $recorded->fetch_row()), 'each once');
        }
    }

    /** Two sales of one new customer at once: the second's snapshot is older than the first's commit. */
    public function testTheLoserOfARaceForACustomerFindsTheWinner(): void
    {
        $winner = new MysqlCustomerRepository(new Connection(self::secondHandle()));
        $loser = new Connection(self::$db);
        $won = 0;

        $work = function () use ($loser, $winner, &$won): int {
            $loser->fetchOne($loser->prepareWrite('SELECT 1 FROM 202_customer_aliases LIMIT 1'));
            $won = $winner->resolveOrCreateByAlias(self::USER, 'custom', 'buyer', [], null, 1_700_000_000);

            return (new MysqlCustomerRepository($loser))->resolveOrCreateByAlias(self::USER, 'custom', 'buyer', [], null, 1_700_000_000);
        };
        $adopted = Connection::retryLockErrors(fn (): int => $loser->transaction($work));

        self::assertGreaterThan(0, $won);
        self::assertSame($won, $adopted);
        $customers = self::$db->query('SELECT COUNT(*) FROM 202_customers WHERE user_id = ' . self::USER);
        self::assertInstanceOf(\mysqli_result::class, $customers);
        self::assertSame(1, (int) ($customers->fetch_row()[0] ?? 0), 'the loser\'s own row is gone');
    }

    private static function secondHandle(): \mysqli
    {
        $db = mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::assertInstanceOf(\mysqli::class, $db);

        return $db;
    }
}
