<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Ltv\LtvQuery;
use Prosper202\Ltv\MysqlLtvRepository;

/**
 * The acquisition breakdown joins customers to their first clicks from
 * whichever side has less to read (MysqlLtvRepository::acquisitionClick()).
 * Both orders give one answer, and it is the customers' scope that the window
 * cuts: a customer seen this week belongs to the campaign of a first click
 * made three years ago.
 *
 * @group integration
 */
final class AcquisitionBreakdownIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990882;
    private const OTHER = 990883;
    private const CLICK = 99088200;
    private const YEARS = 3 * 365 * 86400;

    /** Customers on one click: enough that looking each one's up outnumbers the account's clicks. */
    private const MANY = 2099;

    /** @var array<string, int> */
    private static array $ids = [];

    private static int $t = 0;

    public static function setUpBeforeClass(): void
    {
        if (self::connectScratch()) {
            self::cleanUp();
            self::seed();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    private static function cleanUp(): void
    {
        self::q('DELETE FROM 202_clicks WHERE click_id BETWEEN ' . self::CLICK . ' AND ' . (self::CLICK + 99));
        $fields = ['202_customer_field_values', '202_customer_fields'];
        foreach ([...$fields, '202_customers', '202_aff_campaigns', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        }
    }

    private static function click(int $n, int $userId, string $campaign, int $time, float $cpc): int
    {
        self::row('202_clicks', [
            'click_id' => self::CLICK + $n, 'user_id' => $userId, 'aff_campaign_id' => self::$ids[$campaign],
            'landing_page_id' => 0, 'ppc_account_id' => 0, 'click_cpc' => $cpc, 'click_payout' => 0,
            'click_time' => $time,
        ]);

        return self::CLICK + $n;
    }

    private static function customer(string $ref, ?int $firstClick, int $seen, float $revenue, int $orders): int
    {
        return self::insert('INSERT INTO 202_customers SET user_id = ' . self::USER
            . ', primary_ref = ' . self::str($ref) . ', first_click_id = ' . ($firstClick ?? 'NULL')
            . ", total_revenue = $revenue, order_count = $orders"
            . ", first_seen_time = $seen, last_activity_time = $seen, created_at = 1, updated_at = 1");
    }

    private static function seed(): void
    {
        [$u, $o] = [self::USER, self::OTHER];
        self::user($u);
        self::user($o);
        foreach (['A' => $u, 'B' => $u, 'Theirs' => $o] as $name => $owner) {
            self::$ids[$name] = self::insert("INSERT INTO 202_aff_campaigns SET user_id = $owner, aff_network_id = 1,"
                . " aff_campaign_name = 'offer $name', aff_campaign_url = 'https://example.com/',"
                . ' aff_campaign_payout = 1, aff_campaign_time = 1, aff_campaign_foreign_payout = 1');
        }
        $t = self::$t = time() - 7200;
        $oldest = self::click(1, $u, 'A', $t - self::YEARS, 0.5);
        $recent = self::click(2, $u, 'B', $t, 0.25);
        // The account's newest click is ahead of this server's clock.
        $ahead = self::click(3, $u, 'B', $t + 86400, 0.75);
        $theirs = self::click(4, $o, 'Theirs', $t, 9);
        $foreign = self::click(5, $u, 'Theirs', $t, 0.1);

        $gold = self::customer('oldest', $oldest, $t, 10.5, 2);
        self::customer('recent', $recent, $t, 20.25, 1);
        self::customer('ahead', $ahead, $t, 1, 0);
        self::customer('no click', null, $t, 1000, 1);
        self::customer('their click', $theirs, $t, 1000, 1);
        self::customer('their campaign', $foreign, $t, 1000, 1);
        self::customer('deleted click', self::CLICK + 90, $t, 1000, 1);
        self::customer('clickless month', null, $t - 40 * 86400, 5, 1);

        self::$ids['tier'] = self::insert("INSERT INTO 202_customer_fields SET user_id = $u, field_key = 'tier',"
            . " label = 'Tier', field_type = 'text', created_at = 1, updated_at = 1");
        self::row('202_customer_field_values', [
            'user_id' => $u, 'customer_id' => $gold, 'field_id' => self::$ids['tier'], 'value_text' => 'gold',
        ]);

        // Two years ago, one click brought very many customers.
        $values = [];
        for ($i = 0; $i < self::MANY; $i++) {
            $values[] = "($u, 'many-$i', $oldest, " . ($t - 730 * 86400) . ', 1, 2.5, 1, 1, 1)';
        }
        self::q('INSERT INTO 202_customers (user_id, primary_ref, first_click_id, first_seen_time, last_activity_time,'
            . ' total_revenue, order_count, created_at, updated_at) VALUES ' . implode(', ', $values));
    }

    /** @return list<array{int, int, float, int, float, float}> */
    private static function byCampaign(LtvQuery $query): array
    {
        return array_map(static fn (array $r): array => [
            (int) $r['id'], $r['customers'], $r['total_revenue'], $r['total_orders'], $r['spend'], $r['cac'],
        ], (new MysqlLtvRepository(new Connection(self::requireScratch())))->breakdown($query, 'campaign', 50, 0));
    }

    /** The join acquisitionClick() chooses for $query. */
    private static function order(LtvQuery $query): string
    {
        $join = (new \ReflectionMethod(MysqlLtvRepository::class, 'acquisitionClick'))
            ->invoke(new MysqlLtvRepository(new Connection(self::requireScratch())), $query);

        return explode(' ', $join[0])[0];
    }

    public function testAFewCustomersAreFoundByTheirFirstClicksHoweverOld(): void
    {
        $week = new LtvQuery(self::USER, self::$t - 7 * 86400, self::$t + 3600);

        self::assertSame('STRAIGHT_JOIN', self::order($week));
        self::assertSame([
            [self::$ids['B'], 2, 21.25, 1, 0.25, 0.125],
            [self::$ids['A'], 1, 10.5, 2, 0.0, 0.0],
        ], self::byCampaign($week));
    }

    public function testManyCustomersOfFewClicksGiveTheSameAnswerInTheServersOrder(): void
    {
        $all = new LtvQuery(self::USER);

        self::assertSame('INNER', self::order($all));
        self::assertSame([
            [self::$ids['A'], self::MANY + 1, self::MANY * 2.5 + 10.5, self::MANY + 2, 0.5, 0.000238095],
            [self::$ids['B'], 2, 21.25, 1, 1.0, 0.5],
        ], self::byCampaign($all));
    }

    public function testACustomFieldFilterNarrowsTheScopeItIsCountedIn(): void
    {
        $gold = new LtvQuery(self::USER, null, null, [
            ['fieldId' => self::$ids['tier'], 'column' => 'value_text', 'op' => '=', 'value' => 'gold'],
        ]);

        self::assertSame('STRAIGHT_JOIN', self::order($gold));
        self::assertSame([[self::$ids['A'], 1, 10.5, 2, 0.5, 0.5]], self::byCampaign($gold));
    }

    public function testAScopeWithNoFirstClickIsEmpty(): void
    {
        $month = [self::$t - 41 * 86400, self::$t - 39 * 86400];
        self::assertSame([], self::byCampaign(new LtvQuery(self::USER, ...$month)));
        self::assertSame([], self::byCampaign(new LtvQuery(self::OTHER)));
    }
}
