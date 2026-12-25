<?php

declare(strict_types=1);

namespace Tests\Privacy;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\ClickRetention;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Identity\ClickIdentity;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Identity\VisitorWithdrawal;
use Prosper202\Privacy\PersonData;
use Prosper202\Privacy\PrivacyRequests;
use Prosper202\Privacy\VisitorPrivacy;
use Prosper202\Repository\Mysql\MysqlLocationRepository;

/**
 * The tracking domain's privacy page: what one cookie proves is what its
 * holder may read, and a deletion they ask for still names all of them once
 * they are opted out. The page itself, over HTTP, is tests/live/visitor-privacy.sh.
 *
 * @group integration
 */
final class VisitorPrivacyIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990891;
    private const OTHER = 990892;
    private const PHONE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const LAPTOP = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const KEY = 'kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk';

    private static int $click = 99089100;
    /** @var array{phone: int, laptop: int, elsewhere: int} */
    private array $clicks;

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::connectScratch();
        }
        self::requireScratch();
        foreach (
            [...ClickRetention::TABLES, '202_conversion_logs', '202_identity_visitors', '202_identity_signals', '202_identity_merges',
            '202_identity_keys', '202_customers', '202_customer_aliases', '202_revenue_events', '202_privacy_requests', '202_users_pref',
            '202_consent_records'] as $table
        ) {
            self::q("TRUNCATE TABLE $table");
        }
        foreach ([self::USER => 'https://brand.example/privacy', self::OTHER => ''] as $user => $policy) {
            self::q("INSERT INTO 202_users_pref SET user_id = $user, user_consent_policy_url = '$policy'");
        }
        $this->clicks = [
            'phone' => self::click(self::USER, self::PHONE),
            'laptop' => self::click(self::USER, self::LAPTOP),
            'elsewhere' => self::click(self::OTHER, self::LAPTOP),
        ];
        // One customer on both devices: one person in the graph's and the customer's eyes.
        foreach (['phone', 'laptop'] as $device) {
            (new MysqlConversionRepository(self::conn()))->record(self::USER, [
                'click_id' => $this->clicks[$device], 'transaction_id' => 'order-' . $device, 'payout' => '5.00',
                'customer_ref' => hash('sha256', 'ada@example.com'), 'customer_ref_type' => 'email_sha256',
            ], MatchMethod::CLICK_ID);
            ClickIdentity::trustedCustomer(hash('sha256', 'ada@example.com'), 'email_sha256')->attachToStoredClick(self::conn(), $this->clicks[$device]);
        }
    }

    private static function conn(): Connection
    {
        return new Connection(self::requireScratch());
    }

    private static function page(): VisitorPrivacy
    {
        return new VisitorPrivacy(self::requireScratch(), self::conn());
    }

    private static function click(int $user, string $cookie): int
    {
        $clickId = ++self::$click;
        (new MysqlClickRepository(self::conn()))->recordClick(new ClickRecord(
            clickId: $clickId,
            userId: $user,
            clickTime: 1_790_000_000,
            affCampaignId: 0,
            landingPageId: 0,
            clickPayout: '7',
            clickCpc: '3',
            clickIdPublic: (string) ($clickId - 98000000),
            ipId: (new MysqlLocationRepository(self::conn()))->findOrCreateIp('203.0.113.7'),
            identity: ClickIdentity::fromRequest([], ['p202vid' => $cookie], true),
        ));

        return $clickId;
    }

    /** @return list<string> */
    private static function column(string $sql): array
    {
        $result = self::requireScratch()->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $result);

        return array_map('strval', array_column($result->fetch_all(MYSQLI_NUM), 0));
    }

    public function testACopyHoldsThisBrowsersVisitsAndNothingElse(): void
    {
        self::assertSame([self::USER], self::page()->accounts(self::PHONE));
        self::assertSame([self::USER, self::OTHER], self::page()->accounts(self::LAPTOP));
        self::assertSame([], self::page()->accounts('dddddddddddddddddddddddddddddddd'));

        $copy = self::page()->copy(self::PHONE, [self::USER], 1_800_000_000);
        self::assertSame([$this->clicks['phone']], array_column($copy['visits'], 'id'));
        self::assertTrue($copy['complete']);
        self::assertSame('203.0.113.7', $copy['visits'][0]['ip_address']);
        self::assertSame('2026-09-21T14:13:20Z', $copy['visits'][0]['time']);
        self::assertCount(1, $copy['visits'][0]['conversions']);
        $text = json_encode($copy, JSON_THROW_ON_ERROR);
        foreach (['payout', 'cpc', 'customer', 'order-', 'campaign'] as $not) {
            self::assertStringNotContainsString($not, str_replace('purchase record', '', $text));
        }
        self::assertSame(['export|visitor|done|1'], self::column("SELECT CONCAT_WS('|', action, source, state, clicks) FROM 202_privacy_requests"));
    }

    public function testADeletionAskedForStillNamesThePersonOnceTheyAreOptedOut(): void
    {
        $page = self::page();
        self::assertSame([], $page->askForDeletion(self::LAPTOP, $page->accounts(self::LAPTOP), time()));
        self::assertSame(['0'], self::column('SELECT COUNT(*) FROM 202_privacy_requests WHERE pending IS NULL'));
        self::assertSame([], $page->askForDeletion(self::LAPTOP, $page->accounts(self::LAPTOP), time()), 'asking twice');
        $page->optOut(self::LAPTOP, $page->accounts(self::LAPTOP), time());

        self::assertSame(['received', 'received'], self::column('SELECT state FROM 202_privacy_requests'));
        self::assertSame(['3'], self::column('SELECT COUNT(DISTINCT click_id) FROM 202_clicks'), 'nothing is deleted from the page');
        self::assertTrue((new VisitorWithdrawal(self::conn()))->isWithdrawn(self::USER, self::LAPTOP));
        self::assertTrue(ConsentRefusal::hasRefusalForDispatch(self::conn(), $this->clicks['laptop']));

        $id = (int) self::column('SELECT request_id FROM 202_privacy_requests WHERE user_id = ' . self::USER)[0];
        $done = (new \Api\V3\Controllers\PrivacyController(self::requireScratch(), self::USER, 'test'))
            ->delete([PersonData::REQUEST_ID => $id], false)['data'];
        self::assertSame([2, 1], [$done['deleted']['clicks'], $done['deleted']['customers']]);
        self::assertSame([(string) $this->clicks['elsewhere']], self::column('SELECT DISTINCT click_id FROM 202_clicks'));
    }

    public function testAFullListRefusesTheRequest(): void
    {
        self::q('INSERT INTO 202_privacy_requests (user_id, action, source, state, actor, subject_kind, subject_hash, requested_at)'
            . " SELECT " . self::USER . ", 'delete', 'visitor', 'received', '', 'visitor_id', SHA2(seq, 256), 1 FROM"
            . ' (WITH RECURSIVE s AS (SELECT 1 AS seq UNION ALL SELECT seq + 1 FROM s WHERE seq < ' . PrivacyRequests::MAX_WAITING . ') SELECT seq FROM s) AS n');
        // Only the account whose list is full refuses, and the visitor hears which visits to name to it.
        self::assertSame([self::USER], self::page()->askForDeletion(self::LAPTOP, [self::USER, self::OTHER], time()));
        self::assertSame(['1'], self::column('SELECT COUNT(*) FROM 202_privacy_requests WHERE user_id = ' . self::OTHER));
        self::assertSame([$this->clicks['laptop']], self::page()->visitNumbers(self::LAPTOP, [self::USER]));
    }

    public function testOnlyAnAccountThatNamesAPolicyIsLinked(): void
    {
        self::assertSame(['https://brand.example/privacy'], self::page()->policies([self::USER, self::OTHER]));
    }

    public function testTheButtonsWorkOnlyFromThisBrowsersPage(): void
    {
        $proof = VisitorPrivacy::proof(self::PHONE, 1_790_000_000, self::KEY);
        self::assertTrue(VisitorPrivacy::proofHolds($proof, self::PHONE, 1_790_000_100, self::KEY));
        self::assertFalse(VisitorPrivacy::proofHolds($proof, self::LAPTOP, 1_790_000_100, self::KEY));
        self::assertFalse(VisitorPrivacy::proofHolds($proof, self::PHONE, 1_790_007_200, self::KEY));
        self::assertFalse(VisitorPrivacy::proofHolds($proof, self::PHONE, 1_790_000_100, strrev(self::KEY) . 'x'));
        self::assertFalse(VisitorPrivacy::proofHolds(null, self::PHONE, 1_790_000_100, self::KEY));
        self::assertFalse(VisitorPrivacy::proofHolds([$proof], self::PHONE, 1_790_000_100, self::KEY));

        $own = 'https://track.example';
        self::assertFalse(VisitorPrivacy::fromAnotherSite(['HTTP_SEC_FETCH_SITE' => 'same-origin'], $own));
        self::assertFalse(VisitorPrivacy::fromAnotherSite(['HTTP_ORIGIN' => $own], $own));
        self::assertTrue(VisitorPrivacy::fromAnotherSite(['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_ORIGIN' => $own], $own));
        self::assertTrue(VisitorPrivacy::fromAnotherSite(['HTTP_SEC_FETCH_SITE' => 'same-site'], $own));
        self::assertTrue(VisitorPrivacy::fromAnotherSite(['HTTP_ORIGIN' => 'https://evil.example'], $own));
        self::assertTrue(VisitorPrivacy::fromAnotherSite(['HTTP_ORIGIN' => 'null'], $own));
    }
}
