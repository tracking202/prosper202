<?php

declare(strict_types=1);

namespace Tests\Privacy;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\IpAddressSql;
use Prosper202\Identity\ClickIdentity;
use Prosper202\Identity\IdentityGraph;
use Prosper202\Privacy\AccountRetention;
use Prosper202\Privacy\RetentionWindows as Windows;
use Prosper202\Repository\Mysql\MysqlLocationRepository;

/**
 * Each account's own retention windows, carried out for that account alone.
 *
 * @group integration
 */
final class AccountRetentionIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990871;
    private const OTHER = 990872;
    private const DAY = 86400;
    private const UA = 'Mozilla/5.0 (Linux; Android 14; SM-S921B) AppleWebKit/537.36 Chrome/126.0.0.0 Mobile Safari/537.36';

    private static int $click = 99087100;
    /** @var list<array<string, mixed>> */
    private static array $prefs = [];

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::connectScratch();
        }
        self::requireScratch();
        foreach (
            ['202_clicks', '202_clicks_advance', '202_clicks_spy', '202_clicks_record', '202_clicks_site', '202_clicks_tracking', '202_dataengine',
            '202_click_latest_visits', '202_conversion_logs', '202_identity_visitors', '202_identity_signals', '202_identity_observations',
            '202_identity_merges', '202_clicks_visitor', '202_ip_retention', '202_outbox', '202_ltv_webhook_deliveries', '202_goal_outcomes', '202_goal_events',
            '202_goal_subjects', '202_attribution_pending', '202_ledger_records', '202_users_pref',
            '202_conversion_contact_hashes'] as $table
        ) {
            self::q("TRUNCATE TABLE $table");
        }
        foreach ([1, self::USER, self::OTHER] as $user) {
            self::q("INSERT INTO 202_users_pref SET user_id = $user");
        }
    }

    private static function conn(): Connection
    {
        return new Connection(self::requireScratch());
    }

    private static function click(int $user, int $daysAgo, string $ip, string $cookie): int
    {
        $clickId = ++self::$click;
        (new MysqlClickRepository(self::conn()))->recordClick(new ClickRecord(
            clickId: $clickId,
            userId: $user,
            clickTime: time() - $daysAgo * self::DAY,
            affCampaignId: 0,
            landingPageId: 0,
            clickPayout: '0',
            clickCpc: '0',
            clickIdPublic: (string) ($clickId - 98000000),
            ipId: (new MysqlLocationRepository(self::conn()))->findOrCreateIp($ip),
            identity: ClickIdentity::fromRequest([], ['p202vid' => str_repeat($cookie, 32)], true),
        ));
        self::q("SET SESSION sql_mode = ''"); // the report copy's other columns take whatever they take
        self::row('202_dataengine', [
            'click_id' => $clickId, 'user_id' => $user, 'click_time' => time() - $daysAgo * self::DAY,
            'ip_id' => (int) self::column("SELECT ip_id FROM 202_clicks_advance WHERE click_id = $clickId")[0],
        ]);
        self::q("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");

        return $clickId;
    }

    private static function convert(int $user, int $clickId, int $daysAgo, string $ip, string $agent = self::UA): int
    {
        $conv = (int) (new MysqlConversionRepository(self::conn()))->record($user, [
            'click_id' => $clickId, 'transaction_id' => "t$clickId-$daysAgo", 'payout' => '5.00', 'ip' => $ip, 'user_agent' => $agent,
        ], MatchMethod::CLICK_ID)['convId'];
        self::q('UPDATE 202_conversion_logs SET conv_time = ' . (time() - $daysAgo * self::DAY) . " WHERE conv_id = $conv");

        return $conv;
    }

    private static function set(int $user, string $column, int|string $days): void
    {
        self::q("UPDATE 202_users_pref SET $column = $days WHERE user_id = $user");
    }

    /** @return array{done: array<string, int>, errors: list<string>, complete: bool} */
    private static function sweep(int $batch = 2): array
    {
        return (new AccountRetention(self::conn(), $batch))->run(time(), microtime(true) + 60);
    }

    /** @return list<string> */
    private static function column(string $sql): array
    {
        return array_column(self::requireScratch()->query($sql)->fetch_all(), 0);
    }

    private static function address(int $clickId, string $table = '202_clicks_advance'): string
    {
        return (string) self::column('SELECT ' . IpAddressSql::address('ip', 'v6') . " FROM $table AS t JOIN 202_ips AS ip ON ip.ip_id = t.ip_id"
            . IpAddressSql::join('ip', 'v6') . " WHERE t.click_id = $clickId")[0];
    }

    /** An edge may send a click again; the cutoff that says "deleted" is the install's, not one account's. */
    public function testWhatAnEdgeSentStaysKnownAfterOneAccountsWindow(): void
    {
        $old = self::click(self::USER, 40, '203.0.113.7', 'a');
        $gone = self::click(self::OTHER, 40, '203.0.113.7', 'b');
        foreach ([$old, $gone] as $click) {
            self::q("INSERT INTO 202_edge_clicks SET click_id = $click, kind = 1, fingerprint = REPEAT('f', 32), click_time = " . (time() - 40 * self::DAY) . ', stored_at = 1, finished = 1');
        }
        self::set(self::USER, Windows::CLICKS, 30);
        self::assertSame(1, self::sweep()['done'][Windows::CLICKS]);
        self::assertSame([(string) $gone], self::column("SELECT click_id FROM 202_clicks WHERE click_id IN ($old, $gone)"));
        self::assertSame([(string) $old, (string) $gone], self::column("SELECT click_id FROM 202_edge_clicks WHERE click_id IN ($old, $gone) ORDER BY click_id"));
        self::q("DELETE FROM 202_edge_clicks WHERE click_id IN ($old, $gone)");
    }

    public function testNothingGoesUntilAnAccountSetsAWindow(): void
    {
        $click = self::click(self::USER, 2000, '203.0.113.7', 'a');
        self::convert(self::USER, $click, 1999, '203.0.113.7');
        self::assertSame(['done' => array_fill_keys(array_keys(Windows::SHORTEST), 0), 'errors' => [], 'complete' => true], self::sweep());
        self::assertSame('203.0.113.7', self::address($click));
    }

    public function testAnAccountsClicksGoAndAnothersStay(): void
    {
        $old = [self::click(self::USER, 60, '203.0.113.7', 'a'), self::click(self::USER, 50, '203.0.113.7', 'a'), self::click(self::USER, 40, '203.0.113.7', 'a')];
        $new = self::click(self::USER, 10, '203.0.113.7', 'a');
        $theirs = self::click(self::OTHER, 60, '203.0.113.7', 'b');
        self::set(self::USER, Windows::CLICKS, 30);
        self::assertSame(3, self::sweep()['done'][Windows::CLICKS]);
        self::assertSame([(string) $new, (string) $theirs], self::column('SELECT click_id FROM 202_clicks ORDER BY click_id'));
        self::assertSame(count($old), 3);
    }

    /** A click with a row of another account's is not this account's to delete. */
    public function testAClickAnotherAccountAlsoHasARowOfStaysAndHoldsNothingUp(): void
    {
        $shared = self::click(self::USER, 90, '203.0.113.7', 'a');
        self::q("INSERT INTO 202_clicks (click_id, user_id, aff_campaign_id, landing_page_id, ppc_account_id, click_cpc, click_payout, click_time)"
            . " SELECT click_id, " . self::OTHER . ", 0, 0, 0, 0, 0, click_time + 60 FROM 202_clicks WHERE click_id = $shared");
        self::click(self::USER, 60, '203.0.113.7', 'a');
        self::click(self::USER, 50, '203.0.113.7', 'a');
        self::set(self::USER, Windows::CLICKS, 30);
        self::assertSame([2, true], [($done = self::sweep(1))['done'][Windows::CLICKS], $done['complete']]);
        self::assertSame([(string) $shared, (string) $shared], self::column('SELECT click_id FROM 202_clicks'));
        self::assertSame(['1'], self::column("SELECT COUNT(*) FROM 202_clicks_advance WHERE click_id = $shared"));
    }

    public function testAConversionGoesWithItsClickAndItsGoalRowsButNotOneWithANewerRefund(): void
    {
        $click = self::click(self::USER, 60, '203.0.113.7', 'a');
        $conv = self::convert(self::USER, $click, 59, '203.0.113.7');
        $refunded = self::click(self::USER, 60, '203.0.113.7', 'a');
        $sale = self::convert(self::USER, $refunded, 59, '203.0.113.7');
        $refund = self::convert(self::USER, $refunded, 5, '203.0.113.7', 'x');
        self::q("UPDATE 202_conversion_logs SET reverses_conv_id = $sale WHERE conv_id = $refund");
        $theirs = self::convert(self::OTHER, self::click(self::OTHER, 60, '203.0.113.7', 'b'), 59, '203.0.113.7');
        self::q('INSERT INTO 202_goal_subjects SET subject_type = \'click\', subject_id = ' . $click . ', created_at = 1, updated_at = 1, user_id = ' . self::USER);
        self::set(self::USER, Windows::CONVERSIONS, 30);

        $report = self::sweep();
        self::assertSame([], $report['errors']);
        self::assertSame(1, $report['done'][Windows::CONVERSIONS]);
        self::assertSame([(string) $sale, (string) $refund, (string) $theirs], self::column('SELECT conv_id FROM 202_conversion_logs ORDER BY conv_id'));
        self::assertSame([], self::column('SELECT subject_id FROM 202_goal_subjects'));
        self::assertSame([], self::column('SELECT click_id FROM 202_clicks WHERE user_id = ' . self::USER), 'the window is the clicks\' too');
        self::assertNotContains((string) $conv, self::column('SELECT conv_id FROM 202_attribution_pending'));
    }

    /** The cron job can record a conversion after its click was deleted, so the click's deletion does not reach that record. */
    public function testAConversionsLedgerRecordGoesWithItWhenItsClickIsAlreadyGone(): void
    {
        $convs = [];
        foreach ([[self::USER, 59], [self::USER, 5], [self::OTHER, 59]] as [$user, $daysAgo]) {
            $click = self::click($user, 60, '203.0.113.7', 'a');
            $convs[] = $conv = self::convert($user, $click, $daysAgo, '203.0.113.7');
            self::q("DELETE FROM 202_clicks WHERE click_id = $click");
            self::q("INSERT INTO 202_ledger_records SET user_id = $user, click_id = $click, conv_id = $conv, nonce = UNHEX(MD5('$conv')),"
                . " record = '{}', commitment = UNHEX(SHA2('$conv', 256)), recorded_at = 1");
            self::q("INSERT INTO 202_conversion_contact_hashes SET conv_id = $conv, kind = 'email',"
                . " digest = UNHEX(SHA2('$conv', 256)), position = 0, user_id = $user, stored_at = 1");
        }
        self::set(self::USER, Windows::CONVERSIONS, 30);

        self::assertSame(1, self::sweep()['done'][Windows::CONVERSIONS]);
        $kept = [(string) $convs[1], (string) $convs[2]];
        self::assertSame($kept, self::column('SELECT conv_id FROM 202_ledger_records ORDER BY conv_id'));
        self::assertSame($kept, self::column('SELECT conv_id FROM 202_conversion_contact_hashes ORDER BY conv_id'));
    }

    public function testOldAddressesAreShortenedOnTheClickItsReportCopyAndTheConversion(): void
    {
        $clicks = [];
        foreach (['203.0.113.7', '203.0.113.8', '198.51.100.9', '2001:db8:85a3:1:2:3:4:5', '203.0.113.0'] as $i => $ip) {
            $clicks[$ip] = self::click(self::USER, 40 + $i, $ip, 'a');
        }
        $new = self::click(self::USER, 1, '203.0.113.7', 'a');
        $theirs = self::click(self::OTHER, 40, '203.0.113.7', 'b');
        $conv = self::convert(self::USER, $clicks['203.0.113.7'], 40, '203.0.113.7');
        $v6 = self::convert(self::USER, $clicks['2001:db8:85a3:1:2:3:4:5'], 40, '2001:db8:85a3:1:2:3:4:5');
        $upload = self::convert(self::USER, $clicks['203.0.113.8'], 40, '', 'subid-upload');
        $fresh = self::convert(self::USER, $new, 1, '203.0.113.7');
        self::set(self::USER, Windows::IPS, 30);

        $report = self::sweep();
        self::assertSame([], $report['errors']);
        self::assertTrue($report['complete']);
        self::assertSame(6, $report['done'][Windows::IPS], 'four clicks and two conversions');
        foreach (['202_clicks_advance', '202_dataengine'] as $table) {
            self::assertSame(
                ['203.0.113.0', '203.0.113.0', '198.51.100.0', '2001:db8:85a3::', '203.0.113.0', '203.0.113.7', '203.0.113.7'],
                array_map(static fn (int $id): string => self::address($id, $table), [...array_values($clicks), $new, $theirs]),
                $table
            );
        }
        $rows = self::requireScratch()->query('SELECT conv_id, ip, user_agent FROM 202_conversion_logs ORDER BY conv_id')->fetch_all();
        self::assertEquals([[$conv, '203.0.113.0', ''], [$v6, '2001:db8:85a3::', ''], [$upload, '', 'subid-upload'], [$fresh, '203.0.113.7', self::UA]], $rows);
        self::assertSame(0, self::sweep()['done'][Windows::IPS], 'done is done');
    }

    public function testManyClicksInOneSecondAreOneBatch(): void
    {
        foreach (range(1, 5) as $i) {
            self::q('UPDATE 202_clicks SET click_time = ' . (time() - 40 * self::DAY) . ' WHERE click_id = ' . self::click(self::USER, 40, "203.0.113.$i", 'a'));
        }
        self::set(self::USER, Windows::IPS, 30);
        self::assertSame(5, self::sweep()['done'][Windows::IPS]);
    }

    public function testOldIdentityRowsGoAndALiveVisitorStays(): void
    {
        self::click(self::USER, 40, '203.0.113.7', 'a');
        self::click(self::USER, 40, '203.0.113.7', 'c');
        self::click(self::USER, 41, '203.0.113.7', 'c');
        $new = self::click(self::USER, 1, '203.0.113.7', 'a');
        $theirs = self::click(self::OTHER, 40, '203.0.113.7', 'a');
        self::set(self::USER, Windows::IDENTITY, 30);
        self::assertSame(3, self::sweep()['done'][Windows::IDENTITY]);
        foreach (['202_clicks_visitor', '202_identity_observations'] as $table) {
            self::assertSame([(string) $new, (string) $theirs], self::column("SELECT click_id FROM $table ORDER BY click_id"), $table);
        }
        self::assertSame('2', self::column('SELECT COUNT(*) FROM 202_identity_signals')[0], 'a visitor seen since keeps theirs');
        self::assertSame('2', self::column('SELECT COUNT(*) FROM 202_identity_visitors')[0]);
        self::assertNotNull((new IdentityGraph(self::conn()))->visitorOfClick($new));
        self::assertSame('5', self::column('SELECT COUNT(*) FROM 202_clicks')[0], 'the clicks themselves stay');
    }

    public function testFinishedWebhookDeliveriesGo(): void
    {
        $old = time() - 40 * self::DAY;
        foreach (
            [[self::USER, 'delivered', $old], [self::USER, 'failed', $old], [self::USER, 'pending', $old], [self::USER, 'delivered', time()],
            [self::OTHER, 'delivered', $old]] as [$user, $status, $at]
        ) {
            self::q("INSERT INTO 202_ltv_webhook_deliveries SET webhook_id = 1, user_id = $user, event_name = 'e', payload = '{}',"
                . " status = '$status', created_at = $at, updated_at = $at");
            self::q("INSERT INTO 202_outbox SET channel = 'webhook', endpoint_id = 1, user_id = $user, event_name = 'e', message_id = 'm-$user-$status-$at', payload = '{}',"
                . " status = '$status', next_attempt_at = $at, created_at = $at, updated_at = $at");
        }
        self::q("INSERT INTO 202_outbox SET channel = 'slack', endpoint_id = 1, user_id = " . self::USER . ", event_name = 'notice', message_id = 'm', payload = '',"
            . " status = 'delivered', next_attempt_at = $old, created_at = $old, updated_at = $old");
        self::set(self::USER, Windows::WEBHOOKS, 30);
        self::assertSame(4, self::sweep()['done'][Windows::WEBHOOKS]);
        $left = ['pending', 'delivered', 'delivered'];
        self::assertSame($left, self::column('SELECT status FROM 202_ltv_webhook_deliveries ORDER BY delivery_id'));
        self::assertSame($left, self::column("SELECT status FROM 202_outbox WHERE channel = 'webhook' ORDER BY delivery_id"));
        self::assertSame(['1'], self::column("SELECT COUNT(*) FROM 202_outbox WHERE channel = 'slack'"), 'a notice has its own 30 days');
    }

    public function testAWindowThatIsNotOneDeletesNothingAndTheRestGoOn(): void
    {
        $kept = self::click(self::USER, 60, '203.0.113.7', 'a');
        self::set(self::USER, Windows::CLICKS, 3);
        self::click(self::OTHER, 60, '203.0.113.7', 'b');
        self::set(self::OTHER, Windows::CLICKS, 30);
        $report = self::sweep();
        self::assertCount(1, $report['errors']);
        self::assertStringContainsString('user_retention_clicks_days is', $report['errors'][0]);
        self::assertSame([(string) $kept], self::column('SELECT click_id FROM 202_clicks'));
    }
}
