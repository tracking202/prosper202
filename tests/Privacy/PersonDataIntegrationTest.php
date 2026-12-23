<?php

declare(strict_types=1);

namespace Tests\Privacy;

use Api\V3\Controllers\PrivacyController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\ClickRetention;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Conversion\PostbackQueue\PostbackQueue;
use Prosper202\Conversion\PostbackQueue\Receipt;
use Prosper202\Database\Connection;
use Prosper202\Identity\ClickIdentity;
use Prosper202\Privacy\PersonData;
use Prosper202\Privacy\PrivacyRequests;
use Prosper202\Repository\Mysql\MysqlLocationRepository;

/**
 * One person's data exported and deleted through the API's controller: what
 * names them finds all of it, nothing of anyone else is read or removed, and
 * every request is on the record.
 *
 * @group integration
 */
final class PersonDataIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990881;
    private const OTHER = 990882;
    private const PHONE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const LAPTOP = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const STRANGER = 'cccccccccccccccccccccccccccccccc';

    private static int $click = 99088100;
    private string $email;

    /** @var array{phone1: int, phone2: int, laptop: int, stranger: int, elsewhere: int} */
    private array $clicks;

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::connectScratch();
        }
        self::requireScratch();
        foreach ([...ClickRetention::TABLES, '202_conversion_logs', '202_identity_visitors', '202_identity_signals', '202_identity_merges',
            '202_identity_keys', '202_customers', '202_customer_aliases', '202_revenue_events', '202_privacy_requests', '202_inbound_log', '202_postback_queue',
            '202_ltv_webhook_deliveries', '202_app_installs', '202_attribution_pending', '202_users_pref'] as $table) {
            self::q("TRUNCATE TABLE $table");
        }
        foreach ([self::USER, self::OTHER] as $user) {
            self::q("INSERT INTO 202_users_pref SET user_id = $user");
        }
        $this->email = hash('sha256', 'ada@example.com');
        $this->clicks = [
            'phone1' => self::click(self::USER, self::PHONE, '203.0.113.7'),
            'phone2' => self::click(self::USER, self::PHONE, '203.0.113.8'),
            'laptop' => self::click(self::USER, self::LAPTOP, '198.51.100.4'),
            'stranger' => self::click(self::USER, self::STRANGER, '192.0.2.9'),
            'elsewhere' => self::click(self::OTHER, self::PHONE, '203.0.113.7'),
        ];
        self::convert(self::USER, $this->clicks['phone2'], 'order-1', $this->email);
        self::convert(self::USER, $this->clicks['laptop'], 'order-2', $this->email);
        self::convert(self::USER, $this->clicks['stranger'], 'order-3', hash('sha256', 'bob@example.com'));
        self::convert(self::OTHER, $this->clicks['elsewhere'], 'order-4', $this->email);
        self::q("UPDATE 202_customers SET first_name = 'Ada', email = 'ada@example.com' WHERE customer_id IN"
            . " (SELECT customer_id FROM 202_customer_aliases WHERE alias_value = '{$this->email}')");
    }

    private static function conn(): Connection
    {
        return new Connection(self::requireScratch());
    }

    private static function api(int $user = self::USER): PrivacyController
    {
        return new PrivacyController(self::requireScratch(), $user, 'API key of user ' . $user);
    }

    private static function click(int $user, string $cookie, string $ip): int
    {
        $clickId = ++self::$click;
        (new MysqlClickRepository(self::conn()))->recordClick(new ClickRecord(
            clickId: $clickId,
            userId: $user,
            clickTime: time() - 3600,
            affCampaignId: 0,
            landingPageId: 0,
            clickPayout: '0',
            clickCpc: '0',
            clickIdPublic: (string) ($clickId - 98000000),
            ipId: (new MysqlLocationRepository(self::conn()))->findOrCreateIp($ip),
            identity: ClickIdentity::fromRequest([], ['p202vid' => $cookie], true),
        ));

        return $clickId;
    }

    private static function convert(int $user, int $clickId, string $order, string $email): void
    {
        (new MysqlConversionRepository(self::conn()))->record($user, [
            'click_id' => $clickId, 'transaction_id' => $order, 'payout' => '5.00', 'ip' => '203.0.113.7', 'user_agent' => 'Mozilla/5.0',
            'customer_ref' => $email, 'customer_ref_type' => 'email_sha256',
        ], MatchMethod::CLICK_ID);
    }

    /** @return list<string> */
    private static function column(string $sql): array
    {
        return array_map(strval(...), array_column(self::requireScratch()->query($sql)->fetch_all(), 0));
    }

    /** @return list<int> */
    private function mine(): array
    {
        return [$this->clicks['phone1'], $this->clicks['phone2'], $this->clicks['laptop']];
    }

    /** @return iterable<string, array{string}> */
    public static function subjects(): iterable
    {
        yield 'the cookie' => [PersonData::VISITOR_ID];
        yield 'one click' => [PersonData::CLICK_ID];
        yield 'the hashed email' => [PersonData::EMAIL];
    }

    /** @return array<string, int|string> */
    private function body(string $kind): array
    {
        return [$kind => match ($kind) {
            PersonData::VISITOR_ID => self::PHONE,
            PersonData::CLICK_ID => $this->clicks['phone1'],
            PersonData::EMAIL => strtoupper($this->email),
        }];
    }

    /** @dataProvider subjects */
    public function testWhateverNamesThePersonExportsAllOfThemAndNobodyElse(string $kind): void
    {
        $data = self::api()->export($this->body($kind))['data'];

        self::assertSame($this->mine(), array_column($data['clicks'], 'click_id'));
        self::assertSame(['203.0.113.7', '203.0.113.8', '198.51.100.4'], array_column($data['clicks'], 'ip_address'));
        self::assertSame(['order-1', 'order-2'], array_column($data['conversions'], 'transaction_id'));
        self::assertSame(['Ada'], array_column($data['customers'], 'first_name'));
        self::assertCount(2, $data['customers'][0]['revenue_events']);
        self::assertSame(['vid', 'vid', 'vid'], array_column($data['identity'], 'signal_type'));
        self::assertTrue($data['complete']);
        self::assertStringNotContainsString('order-3', (string) json_encode($data));
        self::assertStringNotContainsString('order-4', (string) json_encode($data));

        [$row] = self::api()->requests([])['data'];
        self::assertSame(['export', 'api', 'done', 3, 2, 1], [$row['action'], $row['source'], $row['state'], $row['clicks'], $row['conversions'], $row['customers']]);
        self::assertSame('API key of user ' . self::USER, $row['actor']);
        self::assertStringNotContainsString((string) current($this->body($kind)), (string) json_encode($row), 'the record holds a hash, not what named the person');
    }

    /** @dataProvider subjects */
    public function testThePreviewWritesNothingAndTheDeleteLeavesNothingOfThePerson(string $kind): void
    {
        $body = $this->body($kind);
        $preview = self::api()->delete($body, true)['data'];
        self::assertSame(['clicks' => 3, 'conversions' => 2, 'customers' => 1], array_slice($preview['would_delete'], 0, 3));
        self::assertSame($this->mine(), $preview['click_ids']);
        self::assertSame(['5'], self::column('SELECT COUNT(DISTINCT click_id) FROM 202_clicks'));
        self::assertSame(['0'], self::column('SELECT COUNT(*) FROM 202_privacy_requests'));

        $done = self::api()->delete($body, false)['data'];
        self::assertSame($preview['would_delete'], $done['deleted']);
        self::assertTrue($done['complete']);

        $left = implode(',', $this->mine());
        foreach (ClickRetention::TABLES as $table) {
            self::assertSame(['0'], self::column("SELECT COUNT(*) FROM $table WHERE click_id IN ($left)"), $table);
        }
        self::assertSame(['0'], self::column("SELECT COUNT(*) FROM 202_conversion_logs WHERE click_id IN ($left)"
            . " AND (deleted = 0 OR ip <> '' OR user_agent <> '')"), 'the conversions are deleted, and blank');
        self::assertSame(['0'], self::column("SELECT COUNT(*) FROM 202_customers WHERE user_id = " . self::USER . " AND first_name = 'Ada'"));
        self::assertSame(['0'], self::column("SELECT COUNT(*) FROM 202_customer_aliases WHERE user_id = " . self::USER . " AND alias_value = '{$this->email}'"));
        // The stranger's own, and the other account's of the same browser and address.
        self::assertSame([(string) $this->clicks['stranger'], (string) $this->clicks['elsewhere']], self::column('SELECT DISTINCT click_id FROM 202_clicks ORDER BY click_id'));
        self::assertSame(['1'], self::column("SELECT COUNT(*) FROM 202_customers WHERE user_id = " . self::OTHER . " AND first_name = 'Ada'"));
        self::assertSame(['1'], self::column('SELECT COUNT(*) FROM 202_identity_signals WHERE user_id = ' . self::USER), 'the stranger\'s signal');
        self::assertSame(['1'], self::column('SELECT COUNT(*) FROM 202_identity_visitors WHERE user_id = ' . self::USER));
        self::assertSame(['1'], self::column('SELECT COUNT(*) FROM 202_identity_signals WHERE user_id = ' . self::OTHER));

        self::assertSame([['delete', 'done', 3, 2, 1]], array_map(
            static fn (array $r): array => [$r['action'], $r['state'], $r['clicks'], $r['conversions'], $r['customers']],
            self::api()->requests([])['data']
        ));
        // A second time finds nobody, and says so.
        $again = self::api()->delete($body, false)['data'];
        self::assertSame(0, array_sum($again['deleted']));
    }

    public function testAPostbackStillWaitingGoesWithThePersonAndTheCustomerItNames(): void
    {
        $queue = new PostbackQueue(self::conn());
        $carol = hash('sha256', 'carol@example.com');
        foreach (['phone1' => $carol, 'laptop' => null, 'stranger' => null] as $click => $email) {
            $receipt = Receipt::of(
                ['click_id' => $this->clicks[$click], 'user_id' => self::USER, 'conv_time' => time(), 'ip' => '203.0.113.7', 'pixel_type' => 2,
                    'user_agent' => 'Mozilla/5.0', 'click_payout' => '7.00', 'source' => 'postback', 'once_per_click' => false],
                MatchMethod::CLICK_ID, '', true, '7.00', 'waiting-' . $click,
                $email === null ? [] : ['customer_ref' => $email, 'customer_ref_type' => 'email_sha256'], [], []
            );
            self::assertNotNull($receipt);
            self::assertNotNull($queue->accept('gpb', $receipt, time()));
        }
        // One that gave up keeps what it was sent for 30 days.
        self::q("UPDATE 202_postback_queue SET status = 'failed', finished_at = 1 WHERE click_id = {$this->clicks['laptop']}");

        self::api()->delete([PersonData::VISITOR_ID => self::PHONE], true);
        self::assertSame(['3'], self::column('SELECT COUNT(*) FROM 202_postback_queue WHERE payload IS NOT NULL'), 'a preview writes nothing');

        $done = self::api()->delete([PersonData::VISITOR_ID => self::PHONE], false)['data'];
        self::assertSame([3, 3, 2], [$done['deleted']['clicks'], $done['deleted']['conversions'], $done['deleted']['customers']]);
        self::assertSame([(string) $this->clicks['stranger']], self::column('SELECT click_id FROM 202_postback_queue'));
        self::assertSame(['0'], self::column("SELECT COUNT(*) FROM 202_customer_aliases WHERE alias_value = '$carol'"));
        self::assertSame(['0'], self::column("SELECT COUNT(*) FROM 202_conversion_logs WHERE transaction_id = 'waiting-phone1' AND (deleted = 0 OR ip <> '')"));
    }

    public function testAnotherAccountsClickNamesNobodyHere(): void
    {
        $data = self::api()->export([PersonData::CLICK_ID => $this->clicks['elsewhere']])['data'];
        self::assertSame([[], [], []], [$data['clicks'], $data['conversions'], $data['customers']]);
        self::api()->delete([PersonData::CLICK_ID => $this->clicks['elsewhere']], false);
        self::assertSame(['5'], self::column('SELECT COUNT(DISTINCT click_id) FROM 202_clicks'));
    }

    public function testAClickWithAnAppInstallStaysWithoutItsAddressAndLinks(): void
    {
        self::q("INSERT INTO 202_app_installs SET user_id = " . self::USER . ", registration_id = 1, install_uuid = 'u-1', body_hash = 'h', store = 'google',"
            . " click_id = {$this->clicks['phone1']}, match_state = 'matched', match_reason = '', referrer_status = 'ok', received_at = 1, raw_payload = '{}',"
            . " remote_ip = '203.0.113.7'");
        $done = self::api()->delete([PersonData::VISITOR_ID => self::PHONE], false)['data'];
        self::assertSame(2, $done['deleted']['clicks']);
        self::assertSame('clicks with an app install', $done['kept'][0]['what']);
        self::assertSame(['0'], self::column("SELECT COUNT(*) FROM 202_clicks_visitor WHERE click_id = {$this->clicks['phone1']}"));
        self::assertSame(['0'], self::column("SELECT COUNT(*) FROM 202_identity_observations WHERE click_id = {$this->clicks['phone1']}"));
        self::assertSame([''], self::column('SELECT remote_ip FROM 202_app_installs'));
        self::assertSame(['203.0.113.0'], self::column("SELECT ip.ip_address FROM 202_clicks_advance ca JOIN 202_ips ip ON ip.ip_id = ca.ip_id"
            . " WHERE ca.click_id = {$this->clicks['phone1']}"));
    }

    public function testAVisitorsRequestIsCarriedOutByItsIdOnce(): void
    {
        $requests = new PrivacyRequests(self::conn());
        [$hash] = (new PersonData(self::conn()))->visitorHashes(self::USER, self::LAPTOP);
        self::assertTrue($requests->receive(self::USER, $hash, ['all' => [], 'customers' => [], 'visitors' => []], time()));
        self::assertTrue($requests->receive(self::USER, $hash, ['all' => [], 'customers' => [], 'visitors' => []], time()), 'asking twice');
        [$row] = self::api()->requests(['state' => 'received'])['data'];
        self::assertSame(1, $requests->waiting(self::USER));

        try {
            self::api(self::OTHER)->delete([PersonData::REQUEST_ID => $row['request_id']], false);
            self::fail('another account carried it out');
        } catch (NotFoundException) {
        }
        $done = self::api()->delete([PersonData::REQUEST_ID => $row['request_id']], false)['data'];
        self::assertSame([$row['request_id'], 3], [$done['request_id'], $done['deleted']['clicks']]);
        self::assertSame(['visitor|done'], self::column("SELECT CONCAT(source, '|', state) FROM 202_privacy_requests"));
    }

    public function testARequestSomeoneIsOnIsRefused(): void
    {
        $requests = new PrivacyRequests(self::conn());
        [$hash] = (new PersonData(self::conn()))->visitorHashes(self::USER, self::LAPTOP);
        $requests->receive(self::USER, $hash, ['all' => [], 'customers' => [], 'visitors' => []], time());
        $id = (int) self::column('SELECT request_id FROM 202_privacy_requests')[0];
        self::assertTrue($requests->take(self::USER, $id, 'someone', time()));
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('being carried out already');
        self::api()->delete([PersonData::REQUEST_ID => $id], false);
    }

    /** @dataProvider subjects */
    public function testADeleteThatStopsPartWayFindsTheRestWhenSentAgain(string $kind): void
    {
        self::q("CREATE TRIGGER stop_erase BEFORE UPDATE ON 202_customers FOR EACH ROW"
            . " IF NEW.status = 'anonymized' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'planted'; END IF");
        $body = $this->body($kind);
        try {
            self::api()->delete($body, false);
            self::fail('the planted failure did not stop it');
        } catch (\Api\V3\Exception\WriteCommittedException $e) {
            self::assertStringContainsString('send the same request again', $e->getMessage());
        } finally {
            self::q('DROP TRIGGER stop_erase');
        }
        self::assertSame(['failed'], self::column('SELECT state FROM 202_privacy_requests'));
        self::assertSame(1, self::api()->delete($body, true)['data']['would_delete']['customers']);
        $done = self::api()->delete($body, false)['data'];
        self::assertSame(1, $done['deleted']['customers']);
        self::assertSame(['0'], self::column('SELECT COUNT(*) FROM 202_privacy_requests WHERE pending IS NOT NULL'));
        self::assertSame(['0'], self::column("SELECT COUNT(*) FROM 202_customers WHERE user_id = " . self::USER . " AND first_name = 'Ada'"));
        self::assertSame(['1'], self::column('SELECT COUNT(*) FROM 202_identity_signals WHERE user_id = ' . self::USER));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refusedBodies(): iterable
    {
        yield 'nothing' => [[], 'visitor_id'];
        yield 'two' => [['visitor_id' => self::PHONE, 'click_id' => 1], 'click_id'];
        yield 'an address' => [['email' => 'ada@example.com'], 'email'];
        yield 'a short cookie' => [['visitor_id' => 'abc'], 'visitor_id'];
        yield 'a list' => [['visitor_id' => [self::PHONE]], 'visitor_id'];
        yield 'click 0' => [['click_id' => 0], 'click_id'];
        yield 'a click and more' => [['click_id' => '12abc'], 'click_id'];
        yield 'an unhashed email' => [['email_sha256' => 'ada@example.com'], 'email_sha256'];
        yield 'dry_run in the body' => [['visitor_id' => self::PHONE, 'dry_run' => 1], 'dry_run'];
    }

    /**
     * @dataProvider refusedBodies
     * @param array<string, mixed> $body
     */
    public function testABodyThatDoesNotNameOnePersonIsRefusedByField(array $body, string $field): void
    {
        foreach (['export', 'delete'] as $action) {
            try {
                $action === 'export' ? self::api()->export($body) : self::api()->delete($body, false);
                self::fail("$action took it");
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->getFieldErrors());
            }
        }
        self::assertSame(['0'], self::column('SELECT COUNT(*) FROM 202_privacy_requests'));
    }
}
