<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use Api\V3\Controllers\AdministrationController;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Database\Connection;
use Prosper202\PaymentNotification\OutcomeKind;
use Prosper202\PaymentNotification\ProviderReceipt;
use Prosper202\PaymentNotification\ProviderReceiptSchema;
use Prosper202\PaymentNotification\Receiver;
use Prosper202\PaymentNotification\Shopify\ShopifyAdapter;
use Tests\PaymentNotification\ShopifyAdapterTest;
use Tests\Support\StoredShopifySecret;

/**
 * The 1.9.78 -> 1.9.79 rung adds match_method to 202_conversion_logs and
 * 202_goal_events where the installer declares it, so an upgraded table is
 * the installed one column for column, and every row already there reads
 * 'unknown' (MatchMethod::UNKNOWN), the one spelling for "not recorded".
 *
 * The rung runs as the upgrade page runs it (UPGRADE::upgrade_databases(),
 * fixtures/ladder-runner.php) from a stored 1.9.78 whose two tables lack
 * the column, as a 1.9.78 install's do.
 *
 * @group integration
 */
final class MatchMethodUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const TABLES = ['202_conversion_logs', '202_goal_events'];

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    /** @var array<string, list<array<string, mixed>>> the installer's columns, per table */
    private static array $installed = [];

    private const SIGNED_ALIASES = '202_provider_payment_aliases';
    private const HELD = '202_held_payment_notifications';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $found = self::$db->query('SELECT version FROM 202_version');
        self::$versions = array_column($found instanceof \mysqli_result ? $found->fetch_all(MYSQLI_ASSOC) : [], 'version');
        foreach ([...self::TABLES, self::SIGNED_ALIASES, self::HELD] as $table) {
            self::$installed[$table] = self::columns($table);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        foreach (self::TABLES as $table) {
            self::q("TRUNCATE TABLE $table");
            if (!in_array('match_method', array_column(self::columns($table), 'COLUMN_NAME'), true)) {
                self::q("ALTER TABLE $table ADD COLUMN `match_method` varchar(16) NOT NULL DEFAULT 'unknown'");
            }
            if (!in_array('consent_withheld', array_column(self::columns($table), 'COLUMN_NAME'), true)) {
                self::q("ALTER TABLE $table ADD COLUMN `consent_withheld` tinyint(1) unsigned NOT NULL DEFAULT '0'");
            }
        }
        self::q('DELETE FROM 202_version');
        foreach (self::$versions ?? [] as $version) {
            self::row('202_version', ['version' => $version]);
        }
        self::$db->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
        foreach (self::TABLES as $table) {
            self::q("TRUNCATE TABLE $table");
            if (in_array('match_method', array_column(self::columns($table), 'COLUMN_NAME'), true)) {
                self::q("ALTER TABLE $table DROP COLUMN match_method");
            }
            // Nor the request's consent, which 1.9.80 adds after it.
            if (in_array('consent_withheld', array_column(self::columns($table), 'COLUMN_NAME'), true)) {
                self::q("ALTER TABLE $table DROP COLUMN consent_withheld");
            }
        }
        // A 1.9.78 ledger has no row currency either (1.9.80 adds it after match_method).
        if (in_array('currency', array_column(self::columns('202_conversion_logs'), 'COLUMN_NAME'), true)) {
            self::q('ALTER TABLE 202_conversion_logs DROP INDEX user_currency_click_time, DROP COLUMN currency,'
                . ' DROP COLUMN stated_amount, DROP COLUMN stated_currency, DROP COLUMN currency_basis');
        }
        // Explicit zero-payout provenance is first added in 1.9.81.
        if (in_array('explicit_zero_payout', array_column(self::columns('202_conversion_logs'), 'COLUMN_NAME'), true)) {
            self::q('ALTER TABLE 202_conversion_logs DROP COLUMN explicit_zero_payout');
        }
        if (in_array('reversal_cap', array_column(self::columns('202_conversion_logs'), 'COLUMN_NAME'), true)) {
            self::q('ALTER TABLE 202_conversion_logs DROP COLUMN reversal_cap');
        }
        if (in_array('reversal_requested', array_column(self::columns('202_conversion_logs'), 'COLUMN_NAME'), true)) {
            self::q('ALTER TABLE 202_conversion_logs DROP COLUMN reversal_requested');
        }
        // Added after the 1.9.79 rung (1.9.82): dropped, so the ladder puts it back after match_method.
        foreach (self::TABLES as $table) {
            if (in_array('confirmed_by', array_column(self::columns($table), 'COLUMN_NAME'), true)) {
                self::q("ALTER TABLE $table DROP COLUMN confirmed_by");
            }
        }
        if (in_array('maxx_paid_confirmed', array_column(self::columns('202_conversion_logs'), 'COLUMN_NAME'), true)) {
            self::q('ALTER TABLE 202_conversion_logs DROP COLUMN maxx_paid_confirmed');
        }
        if (in_array('consent_state', array_column(self::columns('202_conversion_logs'), 'COLUMN_NAME'), true)) {
            self::q('ALTER TABLE 202_conversion_logs DROP COLUMN consent_state');
        }
        self::q('DROP TABLE 202_provider_receipt_claims');
        self::q('DROP TABLE ' . self::SIGNED_ALIASES);
        $receiptIndex = self::$db->query("SHOW INDEX FROM 202_conversion_logs WHERE Key_name = 'provider_receipt'");
        if ($receiptIndex->num_rows > 0) {
            self::q('ALTER TABLE 202_conversion_logs DROP INDEX provider_receipt');
        }
        if (in_array('ingested_at', array_column(self::columns('202_conversion_logs'), 'COLUMN_NAME'), true)) {
            self::q('ALTER TABLE 202_conversion_logs DROP COLUMN ingested_at');
        }
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => '1.9.78']);
    }

    /** @return list<array<string, mixed>> */
    private static function columns(string $table): array
    {
        return self::$db->query("SELECT COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'
            ORDER BY ORDINAL_POSITION")->fetch_all(MYSQLI_ASSOC);
    }

    /** @return array{0: string, 1: string} what the runner printed, and what the ladder logged */
    private static function upgrade(string ...$options): array
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/ladder-runner.php', ...$options],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            getenv()
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertNotSame(2, proc_close($proc), "the runner could not set up: $err");

        return [trim($out), $err];
    }

    public function testReceiptKeysOnAnIncompleteCurrentVersion(): void
    {
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::q('ALTER TABLE 202_provider_receipt_claims DROP PRIMARY KEY');
        self::assertTrue(ProviderReceiptSchema::needsRepair(self::$db));
        self::q('ALTER TABLE 202_provider_payment_aliases DROP PRIMARY KEY');
        for ($i = 0; $i < 2; ++$i) {
            [$out, $err] = self::upgrade();
            self::assertSame('RETURNED true', $out, $err);
            self::assertFalse(ProviderReceiptSchema::needsRepair(self::$db));
        }
        $conn = new Connection(self::$db);
        foreach ([null, 'sale-2'] as $payment) {
            $receipt = new ProviderReceipt(ConversionSource::JVZOO, $payment ?? 'sale-1', $payment);
            for ($i = 0; $i < 2; ++$i) {
                $conn->transaction(static function () use ($conn, $receipt): void {
                    $receipt->claim($conn, 891281, 77, 88);
                });
            }
        }
        self::assertSame('2', (string) self::$db->query('SELECT COUNT(*) FROM 202_provider_receipt_claims WHERE user_id = 891281')->fetch_row()[0]);
        self::assertSame('1', (string) self::$db->query('SELECT COUNT(*) FROM 202_provider_payment_aliases WHERE user_id = 891281')->fetch_row()[0]);

        // Equivalent unique indexes need no alteration, even under custom names.
        self::q('ALTER TABLE 202_provider_payment_aliases DROP PRIMARY KEY, ADD UNIQUE KEY custom_alias (provider, user_id, payment_hash)');
        self::assertFalse(ProviderReceiptSchema::needsRepair(self::$db));
        self::q('ALTER TABLE 202_provider_receipt_claims DROP INDEX signed_payment, ADD INDEX signed_payment (user_id, provider, payment_hash)');
        self::assertTrue(ProviderReceiptSchema::needsRepair(self::$db));
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertFalse(ProviderReceiptSchema::needsRepair(self::$db));

        self::q('ALTER TABLE 202_held_payment_notifications DROP INDEX user_dedupe, ADD INDEX user_dedupe (user_id, dedupe)');
        self::assertTrue(ProviderReceiptSchema::needsRepair(self::$db));
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertFalse(ProviderReceiptSchema::needsRepair(self::$db));

        // Never pick a winner when the partial table already contains duplicates.
        self::q('ALTER TABLE 202_provider_receipt_claims DROP PRIMARY KEY');
        self::q('INSERT INTO 202_provider_receipt_claims SELECT * FROM 202_provider_receipt_claims WHERE payment_hash IS NULL');
        [$out] = self::upgrade();
        self::assertSame('RETURNED false', $out);
        self::assertTrue(ProviderReceiptSchema::needsRepair(self::$db));
        self::assertSame('3', (string) self::$db->query('SELECT COUNT(*) FROM 202_provider_receipt_claims WHERE user_id = 891281')->fetch_row()[0]);
        self::q('DELETE FROM 202_provider_receipt_claims WHERE user_id = 891281');
        self::q('DELETE FROM 202_provider_payment_aliases WHERE user_id = 891281');
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertFalse(ProviderReceiptSchema::needsRepair(self::$db));
    }

    public function testTheRungAddsTheColumnWhereTheInstallerDeclaresItAndOldRowsReadUnknown(): void
    {
        self::q("INSERT INTO 202_conversion_logs SET click_id = 1, campaign_id = 1, click_payout = 2, user_id = 1, click_time = 1,
            conv_time = 2, time_difference = '', ip = '', pixel_type = 2, user_agent = '', source = 'postback', dedupe_key = 'tx:OLD'");
        self::q("INSERT INTO 202_goal_events SET subject_type = 'click', subject_id = 1, user_id = 1, event_id = 'old', name = 'sale',
            properties = '{}', occurred_at = 1, received_at = 1, fingerprint = '" . str_repeat('0', 64) . "'");

        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertSame('1.9.83', (string) self::$db->query('SELECT version FROM 202_version')->fetch_row()[0]);
        $receiptIndex = self::$db->query("SHOW INDEX FROM 202_conversion_logs WHERE Key_name = 'provider_receipt'")->fetch_all(MYSQLI_ASSOC);
        self::assertSame(['user_id', 'source', 'transaction_id'], array_column($receiptIndex, 'Column_name'));
        self::assertSame('0', (string) self::$db->query('SELECT COUNT(*) FROM 202_provider_receipt_claims')->fetch_row()[0]);
        foreach (self::TABLES as $table) {
            self::assertSame(self::$installed[$table], self::columns($table), "the upgraded $table is the installed one");
        }
        self::assertSame('unknown', (string) self::$db->query('SELECT match_method FROM 202_conversion_logs')->fetch_row()[0]);
        self::assertSame('unknown', (string) self::$db->query('SELECT match_method FROM 202_goal_events')->fetch_row()[0]);
        self::assertSame('0', (string) self::$db->query('SELECT explicit_zero_payout FROM 202_conversion_logs')->fetch_row()[0]);
        self::assertSame('0', (string) self::$db->query('SELECT maxx_paid_confirmed FROM 202_conversion_logs')->fetch_row()[0]);
        self::assertNull(self::$db->query('SELECT reversal_cap FROM 202_conversion_logs')->fetch_row()[0]);
        self::assertNull(self::$db->query('SELECT ingested_at FROM 202_conversion_logs')->fetch_row()[0]);
        self::assertNull(self::$db->query('SELECT reversal_requested FROM 202_conversion_logs')->fetch_row()[0]);
        self::assertSame('', (string) self::$db->query('SELECT confirmed_by FROM 202_conversion_logs')->fetch_row()[0]);
        self::assertStringNotContainsString('Prosper202 upgrade', $err, 'a rung that converged logs nothing');

        // A second run finds nothing to do.
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => '1.9.78']);
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        foreach (self::TABLES as $table) {
            self::assertSame(self::$installed[$table], self::columns($table));
        }
        self::assertStringNotContainsString('Prosper202 upgrade', $err);

        // Start this time with the 1.9.80 schema, so only the new rung can add the receipt schema.
        self::q('DROP TABLE 202_provider_receipt_claims');
        self::q('DROP TABLE ' . self::SIGNED_ALIASES);
        self::q('ALTER TABLE 202_conversion_logs DROP INDEX provider_receipt');
        self::q('ALTER TABLE ' . self::HELD . ' DROP COLUMN uniquely_verified');
        self::q("UPDATE 202_version SET version = '1.9.80'");
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        $receiptIndex = self::$db->query("SHOW INDEX FROM 202_conversion_logs WHERE Key_name = 'provider_receipt'")->fetch_all(MYSQLI_ASSOC);
        self::assertSame(['user_id', 'source', 'transaction_id'], array_column($receiptIndex, 'Column_name'));
        self::assertSame('0', (string) self::$db->query('SELECT COUNT(*) FROM 202_provider_receipt_claims')->fetch_row()[0]);
        $aliases = self::SIGNED_ALIASES;
        self::assertSame(self::$installed[$aliases], self::columns($aliases));
        $held = self::HELD;
        self::assertSame(self::$installed[$held], self::columns($held));
        $identityIndex = self::$db->query("SHOW INDEX FROM $aliases WHERE Key_name = 'PRIMARY'")->fetch_all(MYSQLI_ASSOC);
        self::assertSame(['user_id', 'provider', 'payment_hash'], array_column($identityIndex, 'Column_name'));

        // Early builds already stamped 1.9.82 kept their original claims.
        self::assertFalse(\Prosper202\PaymentNotification\ProviderReceiptSchema::needsRepair(self::$db));
        self::q('ALTER TABLE 202_conversion_logs DROP INDEX provider_receipt, DROP COLUMN maxx_paid_confirmed');
        self::assertTrue(\Prosper202\PaymentNotification\ProviderReceiptSchema::needsRepair(self::$db));
        self::q("DROP TABLE $aliases");
        self::q("ALTER TABLE $held DROP COLUMN uniquely_verified");
        self::q("INSERT INTO $held SET user_id = 891280, source = 'zaxaa', kind = 'sale', currency = 'EUR',
            click_id = 1, received_at = 1, body_key = REPEAT('0', 64), dedupe = REPEAT('1', 64)");
        self::q("INSERT INTO 202_provider_receipt_claims SET user_id = 1, provider = 'zaxaa',
            receipt_hash = REPEAT('a', 64), payment_hash = REPEAT('b', 64), click_id = 1, conv_id = 1");
        self::assertTrue(\Prosper202\PaymentNotification\ProviderReceiptSchema::needsRepair(self::$db));
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertFalse(\Prosper202\PaymentNotification\ProviderReceiptSchema::needsRepair(self::$db));
        self::assertSame(self::$installed['202_conversion_logs'], self::columns('202_conversion_logs'));
        self::assertSame('0', (string) self::$db->query('SELECT maxx_paid_confirmed FROM 202_conversion_logs')->fetch_row()[0]);
        $receiptIndex = self::$db->query("SHOW INDEX FROM 202_conversion_logs WHERE Key_name = 'provider_receipt'")->fetch_all(MYSQLI_ASSOC);
        self::assertSame(['user_id', 'source', 'transaction_id'], array_column($receiptIndex, 'Column_name'));
        self::assertSame(self::$installed[$aliases], self::columns($aliases));
        self::assertSame(self::$installed[$held], self::columns($held));
        self::assertSame('0', (string) self::$db->query("SELECT uniquely_verified FROM $held WHERE user_id = 891280")->fetch_row()[0]);
        self::q("DELETE FROM $held WHERE user_id = 891280");
        self::assertSame(str_repeat('b', 64), self::$db->query('SELECT payment_hash FROM 202_provider_receipt_claims')->fetch_row()[0]);
        self::q("DELETE FROM 202_provider_receipt_claims WHERE user_id = 1 AND provider = 'zaxaa' AND receipt_hash = REPEAT('a', 64)");
        self::assertSame('postback', (string) self::$db->query('SELECT source FROM 202_conversion_logs')->fetch_row()[0]);

        // A base current-version install may have neither receipt table.
        self::q('DROP TABLE 202_provider_receipt_claims, ' . $aliases);
        self::q('ALTER TABLE 202_conversion_logs DROP INDEX provider_receipt, DROP COLUMN maxx_paid_confirmed, DROP COLUMN ingested_at');
        self::q("ALTER TABLE $held DROP COLUMN uniquely_verified");
        self::assertRepairedLedgerConfirmsARecentVerifiedOrder();
    }

    private static function assertRepairedLedgerConfirmsARecentVerifiedOrder(): void
    {
        require_once __DIR__ . '/../../202-config/static-endpoint-helpers.php';
        $db = self::requireScratch();
        $user = 891281;
        $campaign = 891281;
        $click = 89128101;
        $time = time();
        $secret = 'local-upgrade-shopify-key';
        try {
            self::user($user);
            self::q("INSERT INTO 202_aff_campaigns SET aff_campaign_id=$campaign, user_id=$user, aff_network_id=1,
                aff_campaign_name='Upgrade checkout', aff_campaign_url='https://store.example.test', aff_campaign_time=1,
                aff_campaign_payout=0, aff_campaign_foreign_payout=0, payout_mode='accumulate'");
            $url = 'https://maxx.example.test/hooks';
            self::q("INSERT INTO 202_ltv_webhooks SET user_id=$user, webhook_secret='fake', webhook_url='$url',
                created_at=1, updated_at=1");
            $config = self::str(json_encode(['webhook_id' => $db->insert_id, 'config' => [
                'hook_url' => $url, 'enabled_events' => ['*'], 'paid_confirmation_v1' => true,
            ]], JSON_THROW_ON_ERROR));
            self::q("INSERT INTO 202_users_pref SET user_id=$user, user_account_currency='USD', lpo_status='active',
                lpo_bridge_config=$config");
            StoredShopifySecret::set($db, $user, $secret);
            (new MysqlClickRepository(new Connection($db)))->recordClick(new ClickRecord(
                clickId: $click, userId: $user, clickTime: $time - 600,
                affCampaignId: $campaign, clickPayout: '0', recordsCampaignRows: false,
            ));
            $order = ShopifyAdapterTest::order([
                'created_at' => gmdate(DATE_ATOM, $time - 60), 'processed_at' => gmdate(DATE_ATOM, $time - 60),
                'line_items' => [['properties' => [['name' => 't202subid', 'value' => (string) $click]]]],
            ]);
            $info = new AdministrationController($db, $user);
            self::assertSame('1.9.83', $info->info()['data']['schema_version']);
            self::assertTrue($info->info()['data']['database_upgrade_needed']);
            [$out, $err] = self::upgrade('--needed');
            self::assertSame('RETURNED true', $out, $err);
            $receiver = new Receiver(new ShopifyAdapter($db), $db);
            $directOrder = ['id' => $order['id'] + 10] + $order;
            $directRequest = ShopifyAdapterTest::webhook('orders/paid', $directOrder, $secret);
            $request = ShopifyAdapterTest::webhook('orders/paid', $order, $secret);
            $pending = $receiver->receive($directRequest);
            self::assertSame(OutcomeKind::UPGRADE_PENDING, $pending->kind, $pending->message);
            self::assertSame(503, $receiver->status($pending));
            self::assertStringContainsString('202-config/upgrade.php', $pending->message);
            self::assertSame(0, (int) $db->query("SELECT COUNT(*) FROM 202_conversion_logs WHERE user_id=$user")->fetch_row()[0]);
            for ($attempt = 0; $attempt < 2; $attempt++) {
                [$out, $err] = self::upgrade();
                self::assertSame('RETURNED true', $out, $err);
            }
            self::assertFalse($info->info()['data']['database_upgrade_needed']);
            [$out, $err] = self::upgrade('--needed');
            self::assertSame('RETURNED false', $out, $err);
            $recorded = $receiver->receive($directRequest);
            self::assertSame(OutcomeKind::RECORDED, $recorded->kind, $recorded->message);
            self::assertSame(200, $receiver->status($recorded));
            $sale = p202RecordLegacyConversion($db, $click, 2, MatchMethod::CLICK_ID, [
                'user_id' => $user, 'source' => 'postback', 'transaction_id' => (string) $order['id'],
                'use_pixel_payout' => true, 'payout' => '59.00',
            ]);
            self::assertTrue($sale['recorded']);
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $outcome = $receiver->receive($request);
                self::assertSame(OutcomeKind::DUPLICATE, $outcome->kind, $outcome->message);
            }
            $deliveries = $db->query("SELECT event_name FROM 202_ltv_webhook_deliveries WHERE user_id=$user ORDER BY delivery_id");
            self::assertSame(
                ['conversion.recorded', 'conversion.recorded', 'conversion.paid_confirmed'],
                array_column($deliveries->fetch_all(MYSQLI_ASSOC), 'event_name')
            );
        } finally {
            self::q("DELETE FROM 202_attribution_pending WHERE conv_id IN (SELECT conv_id FROM 202_conversion_logs WHERE user_id=$user)");
            foreach (['202_clicks', '202_clicks_spy', '202_clicks_advance', '202_clicks_tracking', '202_clicks_rotator',
                '202_clicks_record', '202_clicks_site', '202_attribution_rollup_dirty_clicks', '202_dataengine',
                '202_click_latest_visits'] as $table) {
                self::q("DELETE FROM $table WHERE click_id=$click");
            }
            foreach (['202_conversion_logs', '202_provider_receipt_claims', '202_ltv_webhook_deliveries', '202_ltv_webhooks',
                '202_aff_campaigns', '202_integration_secrets', '202_users_pref', '202_users'] as $table) {
                self::q("DELETE FROM $table WHERE user_id=$user");
            }
        }
    }
}
