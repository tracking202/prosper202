<?php

declare(strict_types=1);

namespace Tests\PaymentNotification;

use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Database\Connection;
use Prosper202\PaymentNotification\Outcome;
use Prosper202\Security\IntegrationSecretStore;

/**
 * Two sellers' accounts on a scratch database, each with a campaign and its
 * clicks, for a provider whose secret is in the sealed store. The suite names
 * ACCOUNT, OTHER, CAMPAIGN, OTHER_CAMPAIGN, CLICK, SECOND_CLICK, OTHER_CLICK
 * and SECRET_NAME.
 */
trait SellerFixture
{
    use \Tests\Report\ScratchReportDatabase;

    private string $log = '';
    private string $previousLog = '';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        require_once __DIR__ . '/../../202-config/static-endpoint-helpers.php';
        self::cleanUp();
        foreach ([self::ACCOUNT => self::CAMPAIGN, self::OTHER => self::OTHER_CAMPAIGN] as $user => $campaign) {
            self::user($user);
            self::q("INSERT INTO 202_users_pref SET user_id = $user, user_account_currency = 'USD'");
            self::q("INSERT INTO 202_aff_campaigns SET aff_campaign_id = $campaign, user_id = $user,"
                . " aff_network_id = 1, aff_campaign_name = 'sold$campaign',"
            . " aff_campaign_url = 'https://shop.example/',"
                . ' aff_campaign_payout = 30, aff_campaign_time = 1, aff_campaign_foreign_payout = 30,'
                . " payout_mode = 'accumulate'");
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
        $db = self::requireScratch();
        self::clearRows();
        self::q("UPDATE 202_users_pref SET user_account_currency = 'USD' WHERE user_id IN (" . self::users() . ')');
        $repo = new MysqlClickRepository(new Connection($db));
        foreach (
            [self::CLICK => [self::ACCOUNT, self::CAMPAIGN], self::SECOND_CLICK => [self::ACCOUNT, self::CAMPAIGN],
                self::OTHER_CLICK => [self::OTHER, self::OTHER_CAMPAIGN]] as $click => [$user, $campaign]
        ) {
            $repo->recordClick(new ClickRecord(
                clickId: $click,
                userId: $user,
                clickTime: time() - 600,
                affCampaignId: $campaign,
                clickPayout: '30.00',
                recordsCampaignRows: false,
            ));
        }
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202-pay-log');
        $this->previousLog = (string) ini_get('error_log');
        ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        if ($this->log !== '') {
            ini_set('error_log', $this->previousLog);
            @unlink($this->log);
        }
    }

    private static function users(): string
    {
        return self::ACCOUNT . ', ' . self::OTHER;
    }

    private static function clearRows(): void
    {
        $clicks = 'IN (' . self::CLICK . ', ' . self::SECOND_CLICK . ', ' . self::OTHER_CLICK . ')';
        self::q('DELETE FROM 202_attribution_pending WHERE conv_id IN'
            . " (SELECT conv_id FROM 202_conversion_logs WHERE click_id $clicks)");
        foreach (
            ['202_clicks', '202_clicks_spy', '202_clicks_advance', '202_clicks_tracking', '202_clicks_rotator',
                '202_clicks_record', '202_clicks_site', '202_attribution_rollup_dirty_clicks', '202_dataengine',
                '202_click_latest_visits', '202_conversion_logs'] as $table
        ) {
            self::q("DELETE FROM $table WHERE click_id $clicks");
        }
        foreach (
            ['202_payment_references', '202_held_payment_notifications', '202_provider_payment_aliases',
                '202_provider_receipt_claims', '202_inbound_log', '202_integration_secrets',
                '202_integration_secret_events'] as $table
        ) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::users() . ')');
        }
    }

    private static function cleanUp(): void
    {
        self::clearRows();
        foreach (['202_aff_campaigns', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::users() . ')');
        }
    }

    private static function secret(int $user, string $secret, int $overlap = 0): void
    {
        (new IntegrationSecretStore(new Connection(self::requireScratch())))
            ->put($user, self::SECRET_NAME, $secret, $overlap, $user, 'page', time());
    }

    /** @return list<list<string|null>> click, transaction, payout, whether it reverses, deleted; oldest first */
    private static function conversions(): array
    {
        return self::read('SELECT click_id, transaction_id, click_payout, reverses_conv_id IS NOT NULL, deleted'
            . ' FROM 202_conversion_logs WHERE user_id IN (' . self::users() . ') ORDER BY conv_id');
    }

    /** What the click is credited with now. */
    private static function value(int $click = self::CLICK): string
    {
        return number_format(
            (float) self::read("SELECT click_payout * click_lead FROM 202_clicks WHERE click_id = $click")[0][0],
            2,
            '.',
            ''
        );
    }

    /** @return list<list<string|null>> */
    private static function read(string $sql): array
    {
        $result = self::requireScratch()->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $result, (string) self::requireScratch()->error);

        return $result->fetch_all(MYSQLI_NUM);
    }

    private static function assertOutcome(string $kind, Outcome $outcome): void
    {
        self::assertSame(
            $kind,
            $outcome->kind->value,
            $outcome->message . "\n" . file_get_contents((string) ini_get('error_log'))
        );
    }
}
