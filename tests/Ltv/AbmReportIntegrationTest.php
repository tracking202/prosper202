<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Ltv\MysqlEngagementRepository;

/**
 * The Accounts (ABM) report puts three sums side by side: a company's
 * contacts, their clicks and their events. A company missing from one of them
 * is still one row, contacts whose company the collation holds equal are one
 * company in all three, and nothing of a merged contact or of another account
 * is in any. The company's own page counts the same clicks and events.
 *
 * @group integration
 */
final class AbmReportIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990880;
    private const OTHER = 990881;
    private const CLICK = 99088000;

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
        foreach (['202_clicks', '202_clicks_tracking'] as $table) {
            self::q("DELETE FROM $table WHERE click_id BETWEEN " . self::CLICK . ' AND ' . (self::CLICK + 99));
        }
        foreach (['202_customers', '202_aff_campaigns', '202_engagement_events', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        }
    }

    private static function customer(
        int $userId,
        string $ref,
        ?string $company,
        float $revenue,
        int $active,
        ?int $mergedInto = null
    ): int {
        return self::$ids[$ref] = self::insert("INSERT INTO 202_customers SET user_id = $userId, mrr = 1.5"
            . ', primary_ref = ' . self::str($ref) . ", total_revenue = $revenue"
            . ', company = ' . ($company === null ? 'NULL' : self::str($company))
            . ', merged_into_customer_id = ' . ($mergedInto ?? 'NULL') . ', first_seen_time = ' . self::$t
            . ', last_activity_time = ' . (self::$t + $active) . ', created_at = 1, updated_at = 1');
    }

    private static function click(int $n, int $userId, string $customer, int $campaignId, int $time): void
    {
        self::row('202_clicks', [
            'click_id' => self::CLICK + $n, 'user_id' => $userId, 'aff_campaign_id' => $campaignId,
            'landing_page_id' => 0, 'ppc_account_id' => 0, 'click_cpc' => 0.4, 'click_payout' => 0,
            'click_time' => $time,
        ]);
        self::row('202_clicks_tracking', [
            'click_id' => self::CLICK + $n, 'c1_id' => 0, 'c2_id' => 0, 'c3_id' => 0, 'c4_id' => 0,
            'customer_id' => self::$ids[$customer],
        ]);
    }

    private static function event(int $userId, string $customer, string $name, ?float $value, int $time): void
    {
        self::row('202_engagement_events', [
            'user_id' => $userId, 'customer_id' => self::$ids[$customer], 'event_name' => $name,
            'event_value' => $value, 'occurred_at' => $time, 'created_at' => $time,
        ]);
    }

    private static function seed(): void
    {
        [$u, $o] = [self::USER, self::OTHER];
        self::user($u);
        self::user($o);
        $t = self::$t = time() - 86400;
        foreach (['A' => $u, 'B' => $u, 'Theirs' => $o] as $name => $owner) {
            self::$ids["camp$name"] = self::insert("INSERT INTO 202_aff_campaigns SET user_id = $owner,"
                . " aff_network_id = 1, aff_campaign_name = 'offer $name', aff_campaign_url = 'https://example.com/',"
                . ' aff_campaign_payout = 1, aff_campaign_time = 1, aff_campaign_foreign_payout = 1');
        }

        // One company in three spellings the collation holds equal, one per sum.
        self::customer($u, 'acme-1', 'Acme', 10, 30);
        self::customer($u, 'acme-2', 'ACME', 20.25, 50);
        self::customer($u, 'acme-3', 'acme  ', 0, 40);
        self::customer($u, 'acme-gone', 'Acme', 1000, 900, self::$ids['acme-1']);
        self::customer($o, 'acme-theirs', 'Acme', 5000, 900);
        self::customer($u, 'quiet', 'Quiet Co', 7, 11);
        self::customer($u, 'also-quiet', 'Also Quiet', 7, 12);
        self::customer($u, 'events-only', 'Events Only', 1, 13);
        self::customer($u, 'nobody', null, 99, 900);
        self::customer($u, 'blank', '  ', 99, 900);

        self::click(1, $u, 'acme-1', self::$ids['campA'], $t);
        self::click(2, $u, 'acme-2', self::$ids['campB'], $t + 60);
        // The newest click names a campaign that is not this account's: it counts, and names nothing.
        self::click(3, $u, 'acme-2', self::$ids['campTheirs'], $t + 120);
        self::click(4, $u, 'acme-1', self::$ids['campA'], $t - 200 * 86400);
        self::click(5, $u, 'acme-gone', self::$ids['campA'], $t + 200);
        self::click(6, $u, 'nobody', self::$ids['campA'], $t + 200);
        self::click(7, $o, 'acme-theirs', self::$ids['campTheirs'], $t + 200);

        self::event($u, 'acme-1', 'time_on_page', 10, $t);
        self::event($u, 'acme-3', 'time_on_page', 11, $t + 5);
        self::event($u, 'acme-3', 'time_on_page', 11, $t + 6);
        self::event($u, 'acme-3', 'demo_booked', null, $t + 7);
        self::event($u, 'acme-gone', 'time_on_page', 900, $t + 50);
        self::event($u, 'events-only', 'scroll_depth', 80, $t);
        self::event($o, 'acme-theirs', 'time_on_page', 900, $t + 50);
    }

    private static function repo(): MysqlEngagementRepository
    {
        return new MysqlEngagementRepository(new Connection(self::requireScratch()));
    }

    public function testEachCompanyIsOneRowOfItsThreeSums(): void
    {
        $rows = array_map(static fn (array $r): array => [
            mb_strtolower(rtrim((string) $r['company'])), $r['contacts'], $r['total_revenue'], $r['mrr'],
            $r['engagements'], $r['custom_events'], $r['top_campaign_name'], $r['top_event_name'],
            $r['avg_time_on_page'], $r['avg_scroll_depth'], $r['last_activity'] - self::$t,
        ], self::repo()->abmBreakdown(self::USER));

        self::assertSame([
            // 3 clicks (the 200-day-old one is outside the window) and 4 events; (10 + 11 + 11) / 3.
            ['acme', 3, 30.25, 4.5, 7, 4, 'offer B', 'demo_booked', 10.6666667, 0.0, 50],
            ['events only', 1, 1.0, 1.5, 1, 1, null, 'scroll_depth', 0.0, 80.0, 13],
            ['also quiet', 1, 7.0, 1.5, 0, 0, null, null, 0.0, 0.0, 12],
            ['quiet co', 1, 7.0, 1.5, 0, 0, null, null, 0.0, 0.0, 11],
        ], $rows);
    }

    public function testAPageOfTheReportIsTheReportCut(): void
    {
        $repo = self::repo();
        $all = $repo->abmBreakdown(self::USER);
        $paged = [];
        for ($offset = 0; $offset < 5; $offset++) {
            $paged = [...$paged, ...$repo->abmBreakdown(self::USER, 90, 1, $offset)];
        }
        self::assertSame($all, $paged);
        self::assertCount(4, $all);
    }

    public function testTheCompanyPageCountsEachContactsOwnClicksAndEvents(): void
    {
        $contacts = array_map(static fn (array $r): array => [
            $r['customer_id'], $r['total_revenue'], $r['engagements'], $r['avg_time_on_page'],
            $r['last_activity'] - self::$t,
        ], self::repo()->abmCompanyDetail(self::USER, 'acme'));

        self::assertSame([
            [self::$ids['acme-3'], 0.0, 3, 11.0, 7],
            [self::$ids['acme-2'], 20.25, 2, 0.0, 120],
            [self::$ids['acme-1'], 10.0, 2, 10.0, 0],
        ], $contacts);
        self::assertSame([], self::repo()->abmCompanyDetail(self::USER, 'No Such Co'));
    }
}
