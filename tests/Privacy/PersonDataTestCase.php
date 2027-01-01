<?php

declare(strict_types=1);

namespace Tests\Privacy;

use Api\V3\Controllers\PrivacyController;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\ClickRetention;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Identity\ClickIdentity;
use Prosper202\Privacy\PersonData;
use Prosper202\Repository\Mysql\MysqlLocationRepository;

/** Two accounts, one person on two browsers, and a stranger. */
abstract class PersonDataTestCase extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    protected const USER = 990881;
    protected const OTHER = 990882;
    protected const PHONE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    protected const LAPTOP = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    protected const STRANGER = 'cccccccccccccccccccccccccccccccc';

    protected static int $click = 99088100;
    protected string $email;

    /** @var array{phone1: int, phone2: int, laptop: int, stranger: int, elsewhere: int} */
    protected array $clicks;

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::connectScratch();
        }
        self::requireScratch();
        foreach (
            [...ClickRetention::TABLES, '202_conversion_logs', '202_identity_visitors', '202_identity_signals', '202_identity_merges',
            '202_identity_keys', '202_customers', '202_customer_aliases', '202_revenue_events', '202_privacy_requests', '202_inbound_log', '202_postback_queue',
            '202_outbox', '202_ltv_webhook_deliveries', '202_ltv_webhooks', '202_engagement_events', '202_app_installs', '202_attribution_pending', '202_users_pref'] as $table
        ) {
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
        foreach (['phone2', 'laptop', 'elsewhere'] as $click) {
            self::prove($this->clicks[$click], $this->email);
        }
        self::q("UPDATE 202_customers SET first_name = 'Ada', email = 'ada@example.com' WHERE customer_id IN"
            . " (SELECT customer_id FROM 202_customer_aliases WHERE alias_value = '{$this->email}')");
    }

    protected static function db(): \mysqli
    {
        return self::requireScratch();
    }

    protected static function sql(string $sql): void
    {
        self::q($sql);
    }

    protected static function conn(): Connection
    {
        return new Connection(self::requireScratch());
    }

    protected static function api(int $user = self::USER, int $max = PersonData::MAX_CLICKS): PrivacyController
    {
        return new PrivacyController(self::requireScratch(), $user, 'API key of user ' . $user, $max);
    }

    protected static function click(int $user, string $cookie, string $ip): int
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

    protected static function convert(int $user, int $clickId, string $order, string $email): void
    {
        (new MysqlConversionRepository(self::conn()))->record($user, [
            'click_id' => $clickId, 'transaction_id' => $order, 'payout' => '5.00', 'ip' => '203.0.113.7', 'user_agent' => 'Mozilla/5.0',
            'customer_ref' => $email, 'customer_ref_type' => 'email_sha256',
        ], MatchMethod::CLICK_ID);
    }

    /** The operator's own server vouches that this click is that customer's, as an API conversion or a signed cust does. */
    protected static function prove(int $clickId, string $email): void
    {
        self::assertNotNull(ClickIdentity::trustedCustomer($email, 'email_sha256')->attachToStoredClick(self::conn(), $clickId));
    }

    /** @return list<string> */
    protected static function column(string $sql): array
    {
        return array_map(strval(...), array_column(self::requireScratch()->query($sql)->fetch_all(), 0));
    }

    /** @return list<int> */
    protected function mine(): array
    {
        return [$this->clicks['phone1'], $this->clicks['phone2'], $this->clicks['laptop']];
    }
}
