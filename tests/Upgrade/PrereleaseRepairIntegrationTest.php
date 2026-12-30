<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\PrereleaseRepair;
use Prosper202\Database\SchemaVersion;

/**
 * A database an early build stamped 1.9.80, or with one of the numbers its work
 * first had (1.9.81 to 1.9.84), repaired by this one (PrereleaseRepair).
 * FIRST_BUILD turns this build's schema into that of the first build numbered
 * 1.9.81: it is the difference between a database installed from commit
 * 3af8d198, that number's bump, and one installed from this checkout. The first
 * builds of the later numbers had every table and column that one had.
 *
 * @group integration
 */
final class PrereleaseRepairIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const VERSION = '1.9.80';

    private const FIRST_BUILD = [
        'DROP TABLE 202_schema_repairs, 202_agent_guard, 202_agent_guard_log, 202_api_key_activity, 202_api_key_revocations,'
            . ' 202_assistant_ranges, 202_backup_runs, 202_backup_settings, 202_benchmark_reads,'
            . ' 202_benchmark_sends, 202_benchmark_settings, 202_benchmark_source_kinds, 202_benchmark_tools,'
            . ' 202_campaign_economics, 202_click_openai_refs, 202_click_request_flags, 202_consent_notices,'
            . ' 202_consent_records, 202_egress_proxy, 202_fatigue_learning, 202_google_ads_geo_receipts,'
            . ' 202_inbound_log_prune, 202_integration_secret_events, 202_integration_secrets, 202_landing_page_ai_steps,'
            . ' 202_landing_page_last_seen,'
            . ' 202_landing_page_openai_pixel, 202_landing_page_split_tests, 202_learned_setting_history,'
            . ' 202_learned_settings, 202_notification_ack_counters, 202_offer_exposures, 202_offer_pools,'
            . ' 202_payback_learning, 202_provider_payment_aliases, 202_provider_receipt_claims, 202_publisher_grants,'
            . ' 202_review_plan_checks, 202_review_plan_runs, 202_review_plans, 202_sign_in_page, 202_slack_notices,'
            . ' 202_offer_decisions, 202_offer_tests, 202_revenue_receipts, 202_click_agents, 202_host_survey,'
            . ' 202_proposal_notices, 202_repeat_visit_backfill, 202_repeat_visit_outcomes, 202_repeat_visit_superseded,'
            . ' 202_revenue_reference_repairs, 202_setup_checks, 202_edge_keys, 202_edge_clicks,'
            . ' 202_edge_state, 202_edge_refusals, 202_edge_deliveries, 202_edge_config, 202_edge_config_changes,'
            . ' 202_outbox, 202_delivery_receivers, 202_destination_verdicts',
        'ALTER TABLE 202_api_keys DROP COLUMN device_name',
        'ALTER TABLE 202_campaign_goals DROP COLUMN payable',
        'ALTER TABLE 202_attribution_rollup DROP PRIMARY KEY, DROP COLUMN currency,'
            . ' ADD PRIMARY KEY (user_id, part, dim, model_id, grain, bucket, key_null, dim_key)',
        'ALTER TABLE 202_attribution_rollup_state DROP COLUMN unlabelled_currency',
        'ALTER TABLE 202_conversion_logs DROP KEY provider_receipt, DROP COLUMN explicit_zero_payout, DROP COLUMN reversal_cap,'
            . ' DROP COLUMN reversal_requested, DROP COLUMN ingested_at, DROP COLUMN maxx_paid_confirmed, DROP COLUMN confirmed_by',
        'ALTER TABLE 202_conversion_uploads DROP COLUMN undone_at, DROP COLUMN undone_rows',
        'ALTER TABLE 202_customers DROP KEY user_company_string',
        'ALTER TABLE 202_destination_deliveries DROP KEY receiver_due, DROP KEY user_log, DROP KEY user_status',
        'ALTER TABLE 202_goal_events DROP COLUMN confirmed_by',
        'ALTER TABLE 202_goals DROP COLUMN every_campaign_since',
        'ALTER TABLE 202_held_payment_notifications DROP COLUMN uniquely_verified',
        'ALTER TABLE 202_ipqs_progress DROP COLUMN late_from',
        'ALTER TABLE 202_ltv_webhooks DROP COLUMN previous_secret, DROP COLUMN previous_secret_expires_at',
        'ALTER TABLE 202_notification_pending DROP KEY user_receipt, DROP KEY receiver_due, DROP KEY user_status, DROP COLUMN acknowledgement_sequence,'
            . ' DROP COLUMN transport_lease_until, DROP COLUMN attempt_evidence',
        'ALTER TABLE 202_postback_auth DROP COLUMN token_required_from, DROP COLUMN mode_chosen_at,'
            . ' DROP COLUMN switch_checked_at, DROP COLUMN switch_evidence_from',
        'ALTER TABLE 202_ppc_network_variables MODIFY ppc_network_id mediumint(8) NOT NULL',
        'ALTER TABLE 202_reclick_backfill DROP COLUMN stopped_at',
        'ALTER TABLE 202_revenue_events DROP KEY user_transaction, DROP KEY user_customer_event, DROP KEY user_currency',
        'ALTER TABLE 202_rotators DROP KEY user_id',
        'ALTER TABLE 202_rotator_rules DROP KEY rotator_id, DROP COLUMN split_set_at',
        'ALTER TABLE 202_rotator_rules_criteria DROP KEY rule_id',
        'ALTER TABLE 202_rotator_rules_redirects DROP KEY rule_id',
        'ALTER TABLE 202_subscriptions DROP KEY user_currency, DROP COLUMN status_before_cancel',
        'ALTER TABLE 202_users_pref ADD COLUMN shopify_webhook_secret varchar(250) DEFAULT NULL,'
            . ' ADD COLUMN revcontent_user_id varchar(250) DEFAULT NULL, ADD COLUMN revcontent_user_secret varchar(250) DEFAULT NULL,'
            . ' DROP COLUMN user_pref_consent_banner, DROP COLUMN user_pref_consent_tools, DROP COLUMN user_consent_title,'
            . ' DROP COLUMN user_consent_text, DROP COLUMN user_consent_accept, DROP COLUMN user_consent_reject,'
            . ' DROP COLUMN user_consent_link, DROP COLUMN user_consent_policy_url, DROP COLUMN user_payback_margin_pct,'
            . ' DROP COLUMN user_request_headers_days',
        'DELETE FROM 202_pixel_types WHERE pixel_type_id = 7',
        // What the builds numbered 1.9.83 add.
        'DROP TABLE 202_agent_guard_pauses, 202_agent_journal, 202_bot202_facebook_pixel_values, 202_audit_chain, 202_audit_log,'
            . ' 202_audit_state, 202_click_consent_states,'
            . ' 202_extension_events, 202_extension_versions, 202_extensions, 202_ip_retention, 202_ledger_checkpoints,'
            . ' 202_ledger_entries, 202_ledger_records, 202_ledger_state, 202_licence_entitlement, 202_licence_revocations,'
            . ' 202_postback_queue, 202_privacy_requests, 202_referral_claims, 202_referral_documents, 202_referral_install,'
            . ' 202_referral_keys, 202_referral_merchant_keys, 202_referral_registry, 202_referral_settings, 202_refused_sales',
        'ALTER TABLE 202_api_keys DROP COLUMN extension_id',
        'ALTER TABLE 202_click_consent_refusals DROP KEY refused_at',
        'ALTER TABLE 202_clicks_visitor DROP KEY user_time',
        'ALTER TABLE 202_conversion_logs DROP COLUMN consent_state',
        'ALTER TABLE 202_identity_keys DROP COLUMN hash_key_no, DROP COLUMN old_hash_key, DROP COLUMN hash_rotated_at',
        'ALTER TABLE 202_identity_signals DROP KEY withdrawn, DROP COLUMN withdrawn_at, DROP COLUMN key_no',
        'ALTER TABLE 202_ltv_webhooks DROP COLUMN extension_id',
        'ALTER TABLE 202_users_pref DROP COLUMN user_pref_fast_postbacks, DROP COLUMN user_pref_privacy_masking,'
            . ' DROP COLUMN user_pref_privacy_cookies, DROP COLUMN user_pref_privacy_consent,'
            . ' DROP COLUMN user_pref_consent_signals, DROP COLUMN user_pref_visitor_cookie_days,'
            . ' DROP COLUMN user_retention_clicks_days, DROP COLUMN user_retention_conversions_days,'
            . ' DROP COLUMN user_retention_ips_days, DROP COLUMN user_retention_identity_days,'
            . ' DROP COLUMN user_retention_deliveries_days',
    ];

    /** @var array<string, string> the installed schema */
    private static array $fresh = [];

    /** A database of its own: the repair changes most of the schema. */
    public static function setUpBeforeClass(): void
    {
        $name = getenv('P202_TEST_DB_NAME');
        if (!self::connectScratch() || $name === false) {
            return;
        }
        self::$database = $name;
    }

    private static string $database = '';

    protected function setUp(): void
    {
        $db = self::requireScratch();
        $own = self::$database . '_prerelease';
        self::q("DROP DATABASE IF EXISTS `$own`");
        self::q("CREATE DATABASE `$own` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
        self::assertTrue($db->select_db($own));
        self::q("SET SESSION sql_mode=''");
        $installed = (new \Prosper202\Database\SchemaInstaller($db))->install();
        self::assertSame([], $installed->errors);
        $seeder = new \Prosper202\Database\DataSeeder($db);
        $seeder->seed();
        $seeder->seedVersion(self::VERSION);
        self::$fresh = self::schema();
    }

    protected function tearDown(): void
    {
        if (self::$db !== null) {
            self::$db->select_db(self::$database);
            self::q('DROP DATABASE IF EXISTS `' . self::$database . '_prerelease`');
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    /** @return array<string, array{string}> */
    public static function stamps(): array
    {
        return array_combine(PrereleaseRepair::STAMPED, array_map(static fn (string $v): array => [$v], PrereleaseRepair::STAMPED));
    }

    /** @dataProvider stamps */
    public function testADatabaseTheFirstBuildStampedIsRepairedToAFreshInstall(string $stamp): void
    {
        $db = self::requireScratch();
        self::assertFalse(PrereleaseRepair::needed($db, self::VERSION), 'an install needs no repair');
        self::firstBuild();
        self::q("UPDATE 202_version SET version = '$stamp'");
        self::q("INSERT INTO 202_users_pref SET user_id = 1, user_pref_ad_settings = 'hide_login'");
        self::assertNotSame([], SchemaDiff::compare(self::schema(), self::$fresh));
        self::assertTrue(PrereleaseRepair::needed($db, $stamp));
        self::assertSame('RETURNED true', self::upgrade('--needed')[0]);
        self::assertStringContainsString($stamp === self::VERSION ? 'an earlier build of version ' . self::VERSION : 'its schema is version ' . $stamp,
            (string) SchemaVersion::mismatch($db, self::VERSION));
        self::assertStringContainsString('upgrade.php', (string) SchemaVersion::pendingUpgrade($db, self::VERSION));

        [$out, $err] = self::upgrade();

        self::assertSame('RETURNED true', $out, $err);
        self::assertStringNotContainsString('Prosper202 upgrade', $err);
        self::assertSame([], SchemaDiff::compare(self::schema(), self::$fresh));
        self::assertSame('ChatGPT Ads Pixel', self::value('SELECT pixel_type FROM 202_pixel_types WHERE pixel_type_id = 7'));
        self::assertSame('show_all', self::value('SELECT user_pref_ad_settings FROM 202_users_pref WHERE user_id = 1'));
        self::assertSame(self::VERSION, self::value('SELECT version FROM 202_version'));
        self::assertSame('RETURNED false', self::upgrade('--needed')[0]);
        self::assertNull(SchemaVersion::mismatch($db, self::VERSION));
        self::assertNull(SchemaVersion::pendingUpgrade($db, self::VERSION));

        $before = self::data();
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertSame($before, self::data(), 'a second run changes nothing');
    }

    public function testAStepThatFailsIsReportedAndTakenAgain(): void
    {
        $db = self::requireScratch();
        self::firstBuild();
        self::q("INSERT INTO 202_pixel_types SET pixel_type_id = 7, pixel_type = 'Somebody else'");

        [$out, $err] = self::upgrade();

        self::assertSame('RETURNED false', $out, $err);
        self::assertStringContainsString('202_pixel_types holds another type at id 7', $err);
        self::assertStringContainsString('the ' . self::VERSION . ' step did not finish', $err);
        self::assertTrue(PrereleaseRepair::needed($db, self::VERSION));
        self::assertSame('0', self::value("SELECT COUNT(*) FROM 202_schema_repairs WHERE `repair` LIKE 'upgrade-%'"));

        self::q('DELETE FROM 202_pixel_types WHERE pixel_type_id = 7');
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertFalse(PrereleaseRepair::needed($db, self::VERSION));
        self::assertSame([], SchemaDiff::compare(self::schema(), self::$fresh));
    }

    /** The step, taken again, leaves the version the database already has until it is whole. */
    public function testALaterStepThatFailsLeavesTheStoredVersion(): void
    {
        $db = self::requireScratch();
        self::firstBuild();
        self::q('DROP TABLE 202_goal_events');
        self::q('CREATE VIEW 202_goal_events AS SELECT 1 AS event_row_id');

        [$out, $err] = self::upgrade();

        self::assertSame('RETURNED false', $out, $err);
        self::assertStringContainsString('the ' . self::VERSION . ' step did not finish', $err);
        self::assertSame('ChatGPT Ads Pixel', self::value('SELECT pixel_type FROM 202_pixel_types WHERE pixel_type_id = 7'), 'the step ran');
        self::assertSame(self::VERSION, self::value('SELECT version FROM 202_version'));
        self::assertTrue(PrereleaseRepair::needed($db, self::VERSION));
        self::q('DROP VIEW 202_goal_events');
    }

    public function testTwoRequestsStartedTogetherRepairOnce(): void
    {
        $db = self::requireScratch();
        self::firstBuild();
        $first = self::start();
        $second = self::start();
        $results = [self::finish($first), self::finish($second)];

        $true = array_filter($results, static fn (array $r): bool => $r[0] === 'RETURNED true');
        self::assertNotSame([], $true, $results[0][1] . $results[1][1]);
        foreach (array_diff_key($results, $true) as [, $err]) {
            self::assertStringContainsString('another upgrade of this database is running; nothing was run', $err);
        }
        self::assertSame([], SchemaDiff::compare(self::schema(), self::$fresh));
        self::assertFalse(PrereleaseRepair::needed($db, self::VERSION));

        // The lock held elsewhere: this one runs nothing.
        self::firstBuild();
        $stamped = self::schema();
        self::q("DO GET_LOCK(CONCAT('prosper202_upgrade:', SHA1(DATABASE())), 0)");
        [$out, $err] = self::upgrade();
        self::q("DO RELEASE_LOCK(CONCAT('prosper202_upgrade:', SHA1(DATABASE())))");
        self::assertSame('RETURNED false', $out, $err);
        self::assertSame($stamped, self::schema());
        self::assertTrue(PrereleaseRepair::needed($db, self::VERSION));
    }

    public function testADatabaseOfANewerVersionIsNotRepaired(): void
    {
        $db = self::requireScratch();
        self::firstBuild();
        self::q("UPDATE 202_version SET version = '1.9.90'");
        $newer = self::schema();
        self::assertFalse(PrereleaseRepair::needed($db, '1.9.90'));

        self::upgrade();
        self::assertSame($newer, self::schema(), 'only the stored version is set back, as before');

        // Nor once its version has been set back: the newer build's record says whose it is.
        self::q('CREATE TABLE 202_schema_repairs (`repair` varchar(64) NOT NULL PRIMARY KEY, `revision` char(64) NOT NULL,'
            . ' `completed_at` int unsigned NOT NULL)');
        self::q("INSERT INTO 202_schema_repairs VALUES ('upgrade-1.9.90', REPEAT('a', 64), 1)");
        self::assertSame(self::VERSION, self::value('SELECT version FROM 202_version'));
        self::assertFalse(PrereleaseRepair::needed($db, self::VERSION));
    }

    /** A number above this version's is an early build's, unless a released version's record says otherwise. */
    public function testADatabaseStampedWithALaterNumberIsSetToThisVersion(): void
    {
        $db = self::requireScratch();
        self::q("UPDATE 202_version SET version = '1.9.84'");
        self::q('DELETE FROM 202_schema_repairs');
        self::q("REPLACE INTO 202_schema_repairs VALUES ('schema-1.9.84', REPEAT('a', 64), 1)");
        self::assertTrue(PrereleaseRepair::needed($db, '1.9.84'), 'its own number of the day is not a newer release');
        self::assertStringContainsString('needs an upgrade: its schema is version 1.9.84 and this code is version 1.9.80',
            (string) SchemaVersion::mismatch($db, self::VERSION));
        self::assertStringContainsString('needs an upgrade', (string) SchemaVersion::pendingUpgrade($db, self::VERSION));

        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertSame(self::VERSION, self::value('SELECT version FROM 202_version'));
        self::assertFalse(PrereleaseRepair::needed($db, self::VERSION));
        self::assertSame([], SchemaDiff::compare(self::schema(), self::$fresh));

        // A release of that number, once there is one, is newer: its files are what the database
        // needs, from when its step has stamped the database, before it has recorded that it finished.
        self::q("UPDATE 202_version SET version = '1.9.81'");
        self::assertFalse(PrereleaseRepair::needed($db, '1.9.81'));
        self::q("INSERT INTO 202_schema_repairs VALUES ('upgrade-1.9.81', REPEAT('a', 64), 1)");
        self::assertFalse(PrereleaseRepair::needed($db, '1.9.81'));
        self::assertStringContainsString('newer than this code', (string) SchemaVersion::mismatch($db, self::VERSION));
        self::assertNull(SchemaVersion::pendingUpgrade($db, self::VERSION));
    }

    /** What the owner has answered, or the days have moved on from, is not asked or dated again. */
    public function testThePiecesTakenOnceAreNotTakenAgain(): void
    {
        self::q("INSERT INTO 202_users SET user_id = 1, user_name = 'u1', user_pass = '', user_email = 'u1@example.test',"
            . " user_timezone = 'UTC', user_time_register = 1");
        self::q("INSERT INTO 202_users_pref SET user_id = 1, user_account_currency = 'USD'");
        self::q("INSERT INTO 202_aff_campaigns SET aff_campaign_id = 1, user_id = 1, aff_network_id = 1, aff_campaign_name = 'c',"
            . " aff_campaign_url = 'https://example.test/', aff_campaign_currency = 'EUR', aff_campaign_foreign_payout = 10,"
            . ' aff_campaign_payout = 11, aff_campaign_currency_notice = 0');
        self::q("UPDATE 202_version SET version = '1.9.83'");
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertSame('0', self::value('SELECT aff_campaign_currency_notice FROM 202_aff_campaigns'), 'the notice was answered');
        self::assertSame('0', self::value('SELECT COUNT(*) FROM 202_currency_changes'));

        // A build from before the two pieces lacks what they make, and takes them.
        self::q('ALTER TABLE 202_aff_campaigns DROP COLUMN aff_campaign_currency_notice');
        self::q('DROP TABLE 202_currency_changes');
        self::q('DELETE FROM 202_schema_repairs');
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertSame('1', self::value('SELECT aff_campaign_currency_notice FROM 202_aff_campaigns'));
        self::assertSame('1', self::value('SELECT COUNT(*) FROM 202_currency_changes'));
        self::assertSame([], SchemaDiff::compare(self::schema(), self::$fresh));
    }

    /** Grants are made for the accounts that could credit before the table existed, once. */
    public function testPublisherGrantsTakenBackAreNotGivenAgain(): void
    {
        self::firstBuild();
        foreach ([1 => 1, 2 => 6] as $user => $role) {
            self::q("INSERT INTO 202_users SET user_id = $user, user_name = 'u$user', user_pass = '', user_email = 'u$user@example.test',"
                . " user_timezone = 'UTC', user_time_register = 1, install_hash = 'same'");
            self::q("INSERT INTO 202_user_role SET user_id = $user, role_id = $role");
        }
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertSame('1', self::value('SELECT COUNT(*) FROM 202_publisher_grants WHERE user_id = 1 AND publisher_user_id = 2'));

        self::q('DELETE FROM 202_publisher_grants');
        self::q('DELETE FROM 202_schema_repairs');
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertSame('0', self::value('SELECT COUNT(*) FROM 202_publisher_grants'));
    }

    /** A piece makes its table or column before it fills it: one that stopped in between is not one that finished. */
    public function testAPieceThatStoppedPartwayIsFinishedByTheNextRun(): void
    {
        self::firstBuild();
        self::q('DROP TABLE IF EXISTS 202_currency_changes');
        self::q('ALTER TABLE 202_aff_campaigns DROP COLUMN aff_campaign_currency_notice');
        foreach ([1 => 1, 2 => 6] as $user => $role) {
            self::q("INSERT INTO 202_users SET user_id = $user, user_name = 'u$user', user_pass = '', user_email = 'u$user@example.test',"
                . " user_timezone = 'UTC', user_time_register = 1, install_hash = 'same'");
            self::q("INSERT INTO 202_user_role SET user_id = $user, role_id = $role");
        }
        self::q("INSERT INTO 202_users_pref SET user_id = 1, user_account_currency = 'USD'");
        self::q("INSERT INTO 202_aff_campaigns SET aff_campaign_id = 1, user_id = 1, aff_network_id = 1, aff_campaign_name = 'c',"
            . " aff_campaign_url = 'https://example.test/', aff_campaign_currency = 'EUR', aff_campaign_foreign_payout = 10,"
            . ' aff_campaign_payout = 11');
        // The grants cannot be read out: the step's table list still makes their table, empty.
        self::q('RENAME TABLE 202_role_permission TO held_role_permission');
        try {
            [$out, $err] = self::upgrade();
        } finally {
            self::q('RENAME TABLE held_role_permission TO 202_role_permission');
        }
        self::assertSame('RETURNED false', $out, $err);
        self::assertTrue(PrereleaseRepair::partBegun(self::requireScratch(), 'publisher_grants'));
        // The other two as a connection lost after each made what it fills leaves them.
        self::q('CREATE TABLE IF NOT EXISTS 202_publisher_grants (user_id int)');
        self::q('DELETE FROM 202_currency_changes');
        self::q('UPDATE 202_aff_campaigns SET aff_campaign_currency_notice = 0');
        PrereleaseRepair::beginPart(self::requireScratch(), 'currency_history');
        PrereleaseRepair::beginPart(self::requireScratch(), 'campaign_currency_notice');

        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertSame('1', self::value('SELECT COUNT(*) FROM 202_publisher_grants WHERE user_id = 1 AND publisher_user_id = 2'));
        self::assertSame('1', self::value('SELECT aff_campaign_currency_notice FROM 202_aff_campaigns'));
        self::assertGreaterThan(0, (int) self::value('SELECT COUNT(*) FROM 202_currency_changes'));
        self::assertSame('0', self::value("SELECT COUNT(*) FROM 202_schema_repairs WHERE `revision` = 'begun'"));
        self::assertSame([], SchemaDiff::compare(self::schema(), self::$fresh));
    }

    private static function firstBuild(): void
    {
        foreach (self::FIRST_BUILD as $sql) {
            self::q($sql);
        }
    }

    /** @return array<string, string> */
    private static function schema(): array
    {
        $schema = [];
        foreach (self::$db->query('SHOW TABLES')->fetch_all() as [$table]) {
            $schema[$table] = self::$db->query("SHOW CREATE TABLE `$table`")->fetch_row()[1];
        }

        return $schema;
    }

    /** @return array<string, list<array<string, mixed>>> every row, less the time the repair was recorded at */
    private static function data(): array
    {
        $data = [];
        foreach (array_keys(self::schema()) as $table) {
            $data[$table] = $table === '202_schema_repairs'
                ? self::$db->query('SELECT `repair`, `revision` FROM 202_schema_repairs')->fetch_all(MYSQLI_ASSOC)
                : self::$db->query("SELECT * FROM `$table`")->fetch_all(MYSQLI_ASSOC);
        }

        return $data;
    }

    private static function value(string $sql): string
    {
        return (string) self::$db->query($sql)->fetch_row()[0];
    }

    /** @return array{string, string} what the ladder printed, and what was logged */
    private static function upgrade(string ...$args): array
    {
        return self::finish(self::start(...$args));
    }

    /** @return array{resource, array<int, resource>} */
    private static function start(string ...$args): array
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/ladder-runner.php', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['P202_TEST_DB_NAME' => self::$database . '_prerelease'] + getenv()
        );
        self::assertIsResource($process);

        return [$process, $pipes];
    }

    /**
     * @param array{resource, array<int, resource>} $started
     * @return array{string, string}
     */
    private static function finish(array $started): array
    {
        [$process, $pipes] = $started;
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertNotSame(2, proc_close($process), "the runner could not set up: $err");

        return [trim($out), $err];
    }
}
