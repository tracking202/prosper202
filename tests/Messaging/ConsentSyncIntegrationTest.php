<?php
// tests/Messaging/ConsentSyncIntegrationTest.php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Tables\CoreTables;
use Prosper202\Database\Tables\UserTables;

require_once __DIR__ . '/../../202-config/Messaging/ConsentPolicy.class.php';
require_once __DIR__ . '/../../202-config/Messaging/MessagingService.class.php';
require_once __DIR__ . '/../../202-config/Messaging/Analytics.class.php';
require_once __DIR__ . '/../../202-config/functions-auth.php';
require_once __DIR__ . '/../../202-config/functions-tracking202.php';

/**
 * @group integration
 *
 * DB-gated behavioral verification of the consent substrate: EU geo
 * persistence, prompt flow, tier'd event writes, denial purge, and the
 * spec §9 sync boundary (only essential rows/no snapshot for non-consented
 * users). These are the behaviors the per-task manual verifications were
 * supposed to cover; they run against a real MySQL using the real schema
 * definitions.
 *
 * Skipped unless a test database is configured:
 *
 *   docker run -d --name p202-test-mysql -e MYSQL_ROOT_PASSWORD=root \
 *     -e MYSQL_DATABASE=p202_test -p 33061:3306 mysql:8
 *
 *   P202_TEST_DB_HOST=127.0.0.1 P202_TEST_DB_PORT=33061 \
 *   P202_TEST_DB_USER=root P202_TEST_DB_PASS=root P202_TEST_DB_NAME=p202_test \
 *   vendor/bin/phpunit -c phpunit.ci.xml tests/Messaging/ConsentSyncIntegrationTest.php
 */
final class ConsentSyncIntegrationTest extends TestCase
{
    private const USER_ID = 4242;

    private static ?mysqli $db = null;
    private static string $skipReason = 'P202_TEST_DB_HOST not set (integration test needs a real MySQL)';

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }

        mysqli_report(MYSQLI_REPORT_OFF); // UI-path semantics: failures return false, never throw

        $db = mysqli_init();
        $connected = $db && @$db->real_connect(
            $host,
            getenv('P202_TEST_DB_USER') !== false ? (string) getenv('P202_TEST_DB_USER') : 'root',
            getenv('P202_TEST_DB_PASS') !== false ? (string) getenv('P202_TEST_DB_PASS') : '',
            getenv('P202_TEST_DB_NAME') !== false ? (string) getenv('P202_TEST_DB_NAME') : 'p202_test',
            (int) (getenv('P202_TEST_DB_PORT') !== false ? getenv('P202_TEST_DB_PORT') : 3306)
        );
        if (!$connected) {
            self::$skipReason = 'could not connect to the configured test MySQL';
            return;
        }

        // Mirror the UI path (connect.php runs with strict mode disabled).
        $db->query("SET SESSION sql_mode = ''");

        // Real schema definitions — the same SQL fresh installs run. A scratch
        // database another suite installed may hold foreign keys onto 202_users.
        $db->query('SET FOREIGN_KEY_CHECKS = 0');
        foreach ([
            UserTables::users(),
            UserTables::usersPref(),
            CoreTables::messagingEvents(),
            CoreTables::messagingAttributes(),
            CoreTables::messagingSync(),
        ] as $definition) {
            if ($db->query('DROP TABLE IF EXISTS `' . $definition->tableName . '`') === false
                || $db->query($definition->createStatement) === false) {
                self::$skipReason = 'failed to create schema: ' . $db->error;
                return;
            }
        }

        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::$db->close();
            self::$db = null;
        }
        unset($GLOBALS['db'], $_SESSION['user_id'], $_SESSION[ConsentPolicy::SESSION_GEO_HELD]);
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            $this->markTestSkipped(self::$skipReason);
        }
        $db = self::$db;
        unset($_SESSION[ConsentPolicy::SESSION_GEO_HELD]);
        foreach (['consent_test_fail_purge_events', 'consent_test_fail_purge_attributes', 'consent_test_reject_eu'] as $trigger) {
            $this->assertNotFalse($db->query("DROP TRIGGER IF EXISTS `{$trigger}`"));
        }
        foreach (['202_messaging_events', '202_messaging_attributes', '202_messaging_sync', '202_users_pref', '202_users'] as $table) {
            $this->assertNotFalse($db->query("DELETE FROM `{$table}`"), "cleanup of {$table} failed: " . $db->error);
        }
        $this->assertNotFalse(
            $db->query('INSERT INTO `202_users_pref` (user_id) VALUES (' . self::USER_ID . ')'),
            'seeding 202_users_pref failed: ' . $db->error
        );
        $this->assertNotFalse($db->query(
            "INSERT INTO 202_users (user_id, user_name, user_pass, user_email, user_dash_email, user_time_register, install_hash, user_hash)
             VALUES (" . self::USER_ID . ", 'consent-test', '', '', '', 0, 'h', 'h')"
        ), 'seeding 202_users failed: ' . $db->error);
    }

    protected function tearDown(): void
    {
        if (self::$db !== null) {
            foreach (['consent_test_fail_purge_events', 'consent_test_fail_purge_attributes', 'consent_test_reject_eu'] as $trigger) {
                self::$db->query("DROP TRIGGER IF EXISTS `{$trigger}`");
            }
        }
    }

    private function service(array $identity = []): MessagingService
    {
        return new MessagingService(self::$db, self::USER_ID, $identity);
    }

    private function injectFakeClient(MessagingService $service): ConsentSyncFakeClient
    {
        $fake = new ConsentSyncFakeClient();
        $prop = new ReflectionProperty(MessagingService::class, 'client');
        $prop->setAccessible(true);
        $prop->setValue($service, $fake);
        return $fake;
    }

    /** @return array<int,array<string,mixed>> */
    private function eventRows(): array
    {
        $res = self::$db->query(
            'SELECT event_name, tier, delivery_status FROM `202_messaging_events` WHERE user_id = '
            . self::USER_ID . ' ORDER BY id ASC'
        );
        $this->assertNotFalse($res);
        return $res->fetch_all(MYSQLI_ASSOC);
    }

    // ------------------------------------------------------------------
    // Task 6/10 behaviors: EU geo persistence + one-time prompt flow
    // ------------------------------------------------------------------

    public function test_eu_geo_persistence_prompt_and_grant_flow(): void
    {
        $db = self::$db;

        $this->assertTrue(ConsentPolicy::rememberGeo($db, self::USER_ID, true));
        $this->assertFalse(ConsentPolicy::analyticsAllowed($db, self::USER_ID), 'EU + unset must be held');
        $this->assertTrue(ConsentPolicy::needsEuPrompt($db, self::USER_ID));

        $this->assertTrue(ConsentPolicy::record($db, self::USER_ID, 'analytics', 'granted', 'eu_prompt'));
        $this->assertTrue(ConsentPolicy::analyticsAllowed($db, self::USER_ID));
        $this->assertFalse(ConsentPolicy::needsEuPrompt($db, self::USER_ID), 'prompt is one-time');

        $res = $db->query(
            'SELECT analytics_geo_is_eu, eu_consent_prompt_seen, analytics_consent, analytics_consent_source
               FROM `202_users_pref` WHERE user_id = ' . self::USER_ID
        );
        $this->assertNotFalse($res);
        $row = $res->fetch_assoc();
        $this->assertSame(1, (int) $row['analytics_geo_is_eu']);
        $this->assertSame(1, (int) $row['eu_consent_prompt_seen']);
        $this->assertSame('granted', $row['analytics_consent']);
        $this->assertSame('eu_prompt', $row['analytics_consent_source']);
    }

    public function test_eu_decline_denies_and_marks_prompt_seen(): void
    {
        $db = self::$db;
        $this->assertTrue(ConsentPolicy::rememberGeo($db, self::USER_ID, true));
        $this->assertTrue(ConsentPolicy::record($db, self::USER_ID, 'analytics', 'denied', 'eu_prompt'));
        $this->assertFalse(ConsentPolicy::analyticsAllowed($db, self::USER_ID));
        $this->assertFalse(ConsentPolicy::needsEuPrompt($db, self::USER_ID));
    }

    // ------------------------------------------------------------------
    // Task 5/7 behaviors: consent-gated, tier'd event writes
    // ------------------------------------------------------------------

    public function test_analytics_events_are_consent_gated_and_tiered(): void
    {
        $db = self::$db;
        $GLOBALS['db'] = $db;
        $_SESSION['user_id'] = self::USER_ID;

        // Non-EU default: analytics flows and lands with tier='analytics'.
        $this->assertTrue(ConsentPolicy::rememberGeo($db, self::USER_ID, false));
        Analytics::event('feature_used', ['feature' => 'export'], 'analytics');
        $rows = $this->eventRows();
        $this->assertCount(1, $rows);
        $this->assertSame(['feature_used', 'analytics', 'pending'], array_values($rows[0]));

        // Denial: no further analytics writes (and the pending row is purged).
        $this->assertTrue(ConsentPolicy::record($db, self::USER_ID, 'analytics', 'denied', 'settings'));
        Analytics::event('feature_used', ['feature' => 'export'], 'analytics');
        $this->assertSame([], $this->eventRows(), 'denied user must produce no analytics rows');

        // Essential still flows for the denied user.
        Analytics::event('login', [], 'essential');
        $rows = $this->eventRows();
        $this->assertCount(1, $rows);
        $this->assertSame(['login', 'essential', 'pending'], array_values($rows[0]));
    }

    // ------------------------------------------------------------------
    // Task 9 behavior + revocation: profile write, then purge on denial
    // ------------------------------------------------------------------

    public function test_denial_purges_snapshot_and_undelivered_analytics_events(): void
    {
        $db = self::$db;
        $this->assertTrue(ConsentPolicy::rememberGeo($db, self::USER_ID, false));
        $service = $this->service();

        $service->updateAttributes(['clicks_30d' => 5, 'offers' => [['name' => 'Keto - US', 'url' => 'https://x.example/o']]]);
        $service->recordEvent('page_viewed', ['path' => '/tracking202/'], 'analytics');
        $service->recordEvent('login', null, 'essential');

        $res = $db->query('SELECT data, dirty FROM `202_messaging_attributes` WHERE user_id = ' . self::USER_ID);
        $this->assertNotFalse($res);
        $snapshot = $res->fetch_assoc();
        $this->assertNotNull($snapshot, 'profile snapshot must be written while consented');
        $this->assertStringContainsString('Keto - US', (string) $snapshot['data']);
        $this->assertCount(2, $this->eventRows());

        $this->assertTrue(ConsentPolicy::record($db, self::USER_ID, 'analytics', 'denied', 'settings'));

        $res = $db->query('SELECT COUNT(*) c FROM `202_messaging_attributes` WHERE user_id = ' . self::USER_ID);
        $this->assertNotFalse($res);
        $this->assertSame(0, (int) $res->fetch_assoc()['c'], 'denial must purge the analytics snapshot');

        $rows = $this->eventRows();
        $this->assertCount(1, $rows, 'denial must purge undelivered analytics events, keep essential');
        $this->assertSame('login', $rows[0]['event_name']);
    }

    // ------------------------------------------------------------------
    // Spec §9 transport boundary: what actually goes over the wire
    // ------------------------------------------------------------------

    public function test_sync_transmits_only_essential_rows_when_analytics_held(): void
    {
        $db = self::$db;

        // EU + unset: analytics held with NO denial purge — the exact case
        // where leftover analytics rows/snapshot exist locally and the
        // transport boundary is the only defense.
        $this->assertTrue(ConsentPolicy::rememberGeo($db, self::USER_ID, true));

        $identity = ['install_hash' => 'h', 'api_key' => 'k', 'user_id' => self::USER_ID,
                     'attributes' => ['clicks_30d' => 9, 'offers' => [['name' => 'Keto - US']]]];
        $service = $this->service($identity);
        $fake = $this->injectFakeClient($service);

        $service->recordEvent('login', null, 'essential');
        $service->recordEvent('page_viewed', ['path' => '/x'], 'analytics');
        $service->updateAttributes(['clicks_30d' => 9]);
        $this->assertSame([['login', 'essential', 'pending']], array_map('array_values', $this->eventRows()),
            'a held user\'s analytics capture is refused where it is written');
        // Rows left from before (an older version wrote them unchecked): the
        // transport boundary is the defense.
        $this->assertTrue($db->query("INSERT INTO 202_messaging_events (user_id, event_name, client_token, tier, occurred_at) VALUES ("
            . self::USER_ID . ", 'page_viewed', 'held-row', 'analytics', " . time() . ")"));
        $this->assertTrue($db->query("INSERT INTO 202_messaging_attributes (user_id, data, dirty, consent_version) VALUES ("
            . self::USER_ID . ", '{\"clicks_30d\":9}', 1, 99)"));

        $this->assertSame(MessagingService::SYNC_SENT, $service->sync(true));

        $this->assertCount(1, $fake->trackCalls);
        $track = $fake->trackCalls[0];
        $this->assertSame(['login'], array_column($track['events'], 'name'),
            'only essential rows may sync for a non-consented user');
        $this->assertSame('essential', $track['events'][0]['tier'], 'tier must travel in the payload');
        $this->assertSame([], $track['attributes'], 'the analytics snapshot must not sync');
        $this->assertArrayNotHasKey('attributes', $track['identity'],
            'identity must not embed the attribute snapshot for a non-consented user');
        // Spec §6 delta: the consent block still travels for a held user —
        // absence would read as "unset" server-side, but so must "held".
        $this->assertSame('unset', $track['consent']['analytics'] ?? null,
            'the /track consent block must travel even when analytics is held');
        $this->assertSame('unset', $track['identity']['consent']['analytics'] ?? null,
            'identity.consent must travel even when attributes are stripped');

        // Local state: essential delivered, analytics kept local and pending.
        $rows = $this->eventRows();
        $this->assertSame([['login', 'essential', 'sent'], ['page_viewed', 'analytics', 'pending']],
            array_map('array_values', $rows));
        $res = $db->query('SELECT dirty FROM `202_messaging_attributes` WHERE user_id = ' . self::USER_ID);
        $this->assertNotFalse($res);
        $this->assertSame(1, (int) $res->fetch_assoc()['dirty'],
            'snapshot stays dirty so a later grant delivers it');
    }

    public function test_sync_transmits_analytics_rows_and_snapshot_when_granted(): void
    {
        $db = self::$db;
        $this->assertTrue(ConsentPolicy::rememberGeo($db, self::USER_ID, true));
        $this->assertTrue(ConsentPolicy::record($db, self::USER_ID, 'analytics', 'granted', 'eu_prompt'));

        $identity = ['install_hash' => 'h', 'api_key' => 'k', 'user_id' => self::USER_ID];
        $service = $this->service($identity);
        $fake = $this->injectFakeClient($service);

        $service->recordEvent('login', null, 'essential');
        $service->recordEvent('page_viewed', ['path' => '/x'], 'analytics');
        $service->updateAttributes(['clicks_30d' => 9]);

        $this->assertSame(MessagingService::SYNC_SENT, $service->sync(true));

        $this->assertCount(1, $fake->trackCalls);
        $track = $fake->trackCalls[0];
        $this->assertSame(['login', 'page_viewed'], array_column($track['events'], 'name'));
        $this->assertSame(['essential', 'analytics'], array_column($track['events'], 'tier'));
        $this->assertSame(9, $track['attributes']['clicks_30d'] ?? null);
        $this->assertSame(9, $track['identity']['attributes']['clicks_30d'] ?? null,
            'consented identity carries the snapshot as before');
        $this->assertSame('granted', $track['consent']['analytics'] ?? null,
            'the /track consent block must carry the granted state (spec §6)');
        $this->assertSame('eu_prompt', $track['consent']['analytics_source'] ?? null);

        $rows = $this->eventRows();
        $this->assertSame([['login', 'essential', 'sent'], ['page_viewed', 'analytics', 'sent']],
            array_map('array_values', $rows));
    }

    public function test_an_unknown_location_holds_analytics(): void
    {
        // The seeded row has no location yet: held, essential only.
        $this->assertFalse(ConsentPolicy::analyticsAllowed(self::$db, self::USER_ID));
    }

    public function test_an_account_without_a_preferences_row_is_held_until_placed(): void
    {
        $db = self::$db;
        $this->assertTrue($db->query('DELETE FROM 202_users_pref'));
        $this->assertFalse(ConsentPolicy::analyticsAllowed($db, self::USER_ID), 'no row: the location is unknown');
        $this->service()->recordEvent('page_viewed', null, 'analytics');
        $this->assertSame([], $this->eventRows());

        $this->assertTrue(ConsentPolicy::rememberGeo($db, self::USER_ID, true));
        $this->assertSame('1', $db->query('SELECT analytics_geo_is_eu FROM 202_users_pref WHERE user_id = ' . self::USER_ID)->fetch_row()[0],
            'a first sign-in stores its location even without a row');
        $this->assertFalse(ConsentPolicy::analyticsAllowed($db, self::USER_ID));
    }

    // ------------------------------------------------------------------
    // Consent delivery: a change is pending until the receiver acknowledges it
    // ------------------------------------------------------------------

    public function test_a_revocation_from_an_empty_queue_is_delivered_until_acknowledged(): void
    {
        $db = self::$db;
        $this->assertTrue(ConsentPolicy::rememberGeo($db, self::USER_ID, false));
        $this->assertSame([], $this->eventRows());
        $this->assertTrue(ConsentPolicy::record($db, self::USER_ID, 'analytics', 'denied', 'settings'));
        $service = $this->service(['install_hash' => 'h', 'api_key' => 'k', 'user_id' => self::USER_ID]);
        $fake = $this->injectFakeClient($service);

        $fake->answer = 'unreachable';
        $this->assertSame(MessagingService::SYNC_FAILED, $service->sync(true));
        $this->assertTrue($this->consentPending());

        $fake->answer = 'ok';
        $this->assertSame(MessagingService::SYNC_UNACKED, $service->sync(true), 'ok without an acknowledgement');
        $this->assertTrue($this->consentPending());

        $fake->answer = 'stale-ack';
        $this->assertSame(MessagingService::SYNC_UNACKED, $service->sync(true), 'an acknowledgement of another version');
        $this->assertTrue($this->consentPending());

        $fake->answer = 'ack';
        $this->assertSame(MessagingService::SYNC_SENT, $service->sync(true));
        $this->assertFalse($this->consentPending());
        $this->assertSame(MessagingService::SYNC_IDLE, $service->sync(true));

        $this->assertCount(4, $fake->trackCalls);
        foreach ($fake->trackCalls as $call) {
            $this->assertSame('denied', $call['consent']['analytics']);
            $this->assertSame([], $call['events']);
            $this->assertArrayNotHasKey('attributes', $call['identity']);
        }
    }

    public function test_a_change_made_during_a_delivery_stays_pending_after_its_acknowledgement(): void
    {
        $db = self::$db;
        $this->assertTrue(ConsentPolicy::record($db, self::USER_ID, 'email_marketing', 'granted', 'settings'));
        $service = $this->service(['install_hash' => 'h', 'api_key' => 'k', 'user_id' => self::USER_ID]);
        $fake = $this->injectFakeClient($service);
        $fake->onTrack = function () use ($db): void {
            $this->assertTrue(ConsentPolicy::record($db, self::USER_ID, 'email_marketing', 'denied', 'settings'));
        };

        $this->assertSame(MessagingService::SYNC_MORE, $service->sync(true), 'the denial is still to go');
        $this->assertSame('granted', $fake->trackCalls[0]['consent']['email_marketing']);
        $this->assertTrue($this->consentPending());

        $fake->onTrack = null;
        $this->assertSame(MessagingService::SYNC_SENT, $service->sync(true));
        $this->assertSame('denied', $fake->trackCalls[1]['consent']['email_marketing'], 'read again for each delivery');
        $this->assertFalse($this->consentPending());
    }

    // ------------------------------------------------------------------
    // What was captured before a revocation never leaves after a re-grant
    // ------------------------------------------------------------------

    public function test_rows_a_failed_purge_left_are_never_delivered_after_a_regrant(): void
    {
        $db = self::$db;
        $this->assertTrue(ConsentPolicy::rememberGeo($db, self::USER_ID, false));
        $service = $this->service(['install_hash' => 'h', 'api_key' => 'k', 'user_id' => self::USER_ID]);
        $service->recordEvent('before_denial', null, 'analytics');
        $service->updateAttributes(['before_denial' => 'private']);

        foreach (['consent_test_fail_purge_events' => '202_messaging_events', 'consent_test_fail_purge_attributes' => '202_messaging_attributes'] as $trigger => $table) {
            $this->assertNotFalse($db->query("CREATE TRIGGER `{$trigger}` BEFORE DELETE ON `{$table}` FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'purge refused by the test'"), $db->error);
        }
        $this->assertTrue(ConsentPolicy::record($db, self::USER_ID, 'analytics', 'denied', 'settings'), 'the denial stands');
        $this->assertCount(1, $this->eventRows(), 'the purge failed');
        $this->assertTrue(ConsentPolicy::record($db, self::USER_ID, 'analytics', 'granted', 'settings'));

        $after = $this->service(['install_hash' => 'h', 'api_key' => 'k', 'user_id' => self::USER_ID]);
        $after->recordEvent('after_regrant', null, 'analytics');
        $fake = $this->injectFakeClient($after);
        $this->assertSame(MessagingService::SYNC_SENT, $after->sync(true));
        $this->assertSame(['after_regrant'], array_column($fake->trackCalls[0]['events'], 'name'));
        $this->assertSame([], $fake->trackCalls[0]['attributes'], 'the pre-denial snapshot stays');
        $this->assertArrayNotHasKey('before_denial', $fake->trackCalls[0]['identity']['attributes'] ?? []);

        $this->assertSame([], MessagingService::usersWithPendingDelivery($db),
            'a row no delivery may send does not bring the user back every run');
        $after->updateAttributes(['fresh' => 1]);
        $this->assertSame(['fresh' => 1], json_decode($db->query('SELECT data FROM 202_messaging_attributes WHERE user_id = ' . self::USER_ID)->fetch_row()[0], true),
            'a new snapshot starts empty rather than from the revoked one');
    }

    public function test_a_capture_begun_before_a_denial_writes_nothing_after_a_regrant(): void
    {
        $db = self::$db;
        $this->assertTrue(ConsentPolicy::rememberGeo($db, self::USER_ID, false));
        $begun = $this->service();
        $this->assertTrue(ConsentPolicy::record($db, self::USER_ID, 'analytics', 'denied', 'settings'));
        $this->assertTrue(ConsentPolicy::record($db, self::USER_ID, 'analytics', 'granted', 'settings'));

        $begun->recordEvent('began_before_denial', null, 'analytics');
        $begun->updateAttributes(['began_before_denial' => 'private']);
        $this->assertSame([], $this->eventRows());
        $this->assertSame('0', $db->query('SELECT COUNT(*) FROM 202_messaging_attributes')->fetch_row()[0]);

        $this->service()->recordEvent('after_regrant', null, 'analytics');
        $this->assertSame('after_regrant', $this->eventRows()[0]['event_name'] ?? null);
    }

    public function test_a_first_eu_sign_in_revokes_what_the_non_eu_default_captured(): void
    {
        $db = self::$db;
        $this->assertTrue(ConsentPolicy::rememberGeo($db, self::USER_ID, false));
        $this->service()->recordEvent('non_eu_default', null, 'analytics');
        $this->assertTrue(ConsentPolicy::rememberGeo($db, self::USER_ID, true));
        $this->assertFalse(ConsentPolicy::analyticsAllowed($db, self::USER_ID));
        $this->assertTrue(ConsentPolicy::record($db, self::USER_ID, 'analytics', 'granted', 'eu_prompt'));

        $service = $this->service(['install_hash' => 'h', 'api_key' => 'k', 'user_id' => self::USER_ID]);
        $fake = $this->injectFakeClient($service);
        $this->assertSame(MessagingService::SYNC_SENT, $service->sync(true));
        $this->assertSame([], $fake->trackCalls[0]['events'], 'only the consent change goes');
    }

    public function test_an_eu_sign_in_whose_location_cannot_be_stored_holds_analytics(): void
    {
        $db = self::$db;
        $GLOBALS['db'] = $db;
        $this->assertTrue(ConsentPolicy::rememberGeo($db, self::USER_ID, false));
        $this->assertTrue(ConsentPolicy::analyticsAllowed($db, self::USER_ID));
        $this->assertNotFalse($db->query("CREATE TRIGGER `consent_test_reject_eu` BEFORE UPDATE ON `202_users_pref` FOR EACH ROW
            BEGIN
              IF NEW.analytics_geo_is_eu = 1 THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'location refused by the test';
              END IF;
            END"), $db->error);

        AUTH::begin_user_session(
            ['user_id' => self::USER_ID, 'user_name' => 'held', 'p202_customer_api_key' => 'k'],
            static fn (): bool => true
        );

        $this->assertSame(self::USER_ID, $_SESSION['user_id'], 'sign-in goes on');
        $this->assertTrue($_SESSION[ConsentPolicy::SESSION_GEO_HELD]);
        $this->assertFalse(ConsentPolicy::analyticsAllowed($db, self::USER_ID), 'this session holds analytics');
        Analytics::event('page_viewed', ['path' => '/x'], 'analytics');
        $this->assertSame(['login'], array_column($this->eventRows(), 'event_name'));

        $this->assertNotFalse($db->query('DROP TRIGGER `consent_test_reject_eu`'));
        AUTH::begin_user_session(
            ['user_id' => self::USER_ID, 'user_name' => 'held', 'p202_customer_api_key' => 'k'],
            static fn (): bool => true
        );
        $this->assertFalse($_SESSION[ConsentPolicy::SESSION_GEO_HELD], 'stored at the next sign-in');
        $this->assertTrue(ConsentPolicy::needsEuPrompt($db, self::USER_ID));
    }

    public function test_the_upgrade_adds_the_consent_versions_without_marking_anything_pending(): void
    {
        $db = self::$db;
        $this->assertTrue($db->query("UPDATE 202_users_pref SET email_marketing_consent = 'denied' WHERE user_id = " . self::USER_ID));
        $this->assertTrue($db->query("INSERT INTO 202_messaging_events (user_id, event_name, client_token, tier, occurred_at) VALUES ("
            . self::USER_ID . ", 'queued', 't1', 'essential', " . time() . ")"));
        foreach ([
            'ALTER TABLE 202_users_pref DROP COLUMN consent_version, DROP COLUMN consent_acked_version, DROP COLUMN analytics_revoked_version',
            'ALTER TABLE 202_messaging_events DROP COLUMN consent_version',
            'ALTER TABLE 202_messaging_attributes DROP COLUMN consent_version',
        ] as $sql) {
            $this->assertTrue($db->query($sql), $db->error);
        }
        foreach ([UserTables::usersPref(), CoreTables::messagingEvents(), CoreTables::messagingAttributes()] as $definition) {
            $reconciler = new \Prosper202\Database\SchemaReconciler(static fn (string $sql) => $db->query($sql));
            $this->assertTrue($reconciler->reconcile($definition), $definition->tableName);
            $again = new \Prosper202\Database\SchemaReconciler(static fn (string $sql) => $db->query($sql));
            $this->assertTrue($again->reconcile($definition));
            $this->assertSame([], $again->getApplied(), $definition->tableName . ' converges');
        }
        $this->assertSame(['denied', '0', '0', '0'], $db->query(
            'SELECT email_marketing_consent, consent_version, consent_acked_version, analytics_revoked_version FROM 202_users_pref WHERE user_id = ' . self::USER_ID
        )->fetch_row());
        $this->assertSame([self::USER_ID], MessagingService::usersWithPendingDelivery($db), 'only for the queued event');
    }

    public function test_a_denial_purges_withheld_rows_like_any_other_unsent_analytics(): void
    {
        $db = self::$db;
        $this->assertTrue(ConsentPolicy::rememberGeo($db, self::USER_ID, false));
        $this->assertTrue($db->query("INSERT INTO 202_messaging_events (user_id, event_name, client_token, tier, delivery_status, occurred_at) VALUES ("
            . self::USER_ID . ", 'before_consent', 'w1', 'analytics', 'withheld', " . time() . ")"));
        $this->assertTrue($db->query("INSERT INTO 202_messaging_attributes (user_id, data, withheld) VALUES ("
            . self::USER_ID . ", '{}', 1)"));
        $this->assertSame([], MessagingService::usersWithPendingDelivery($db), 'withheld rows wait for nothing');

        $this->assertTrue(ConsentPolicy::record($db, self::USER_ID, 'analytics', 'denied', 'settings'));
        $this->assertSame([], $this->eventRows());
        $this->assertSame('0', $db->query('SELECT COUNT(*) FROM 202_messaging_attributes')->fetch_row()[0]);
    }

    public function test_a_stored_value_that_is_no_choice_holds_analytics(): void
    {
        $db = self::$db;
        $this->assertTrue(ConsentPolicy::rememberGeo($db, self::USER_ID, false));
        // The UI path's sql_mode is '': an enum value outside the list is stored as ''.
        $this->assertTrue($db->query("UPDATE 202_users_pref SET analytics_consent = 'maybe' WHERE user_id = " . self::USER_ID));
        $this->assertSame('', $db->query('SELECT analytics_consent FROM 202_users_pref WHERE user_id = ' . self::USER_ID)->fetch_row()[0]);

        $state = ConsentPolicy::deliveryState($db, self::USER_ID);
        $this->assertFalse($state['analytics_allowed'], 'held, not read as unset');
        $this->assertSame('unset', $state['consent']['analytics']);
        $this->assertFalse(ConsentPolicy::analyticsAllowed($db, self::USER_ID));
    }

    public function test_a_restored_backup_never_reuses_a_consent_version(): void
    {
        $db = self::$db;
        $before = time();
        $this->assertTrue(ConsentPolicy::record($db, self::USER_ID, 'email_marketing', 'granted', 'settings'));
        $first = ConsentPolicy::deliveryState($db, self::USER_ID)['version'];
        $this->assertGreaterThanOrEqual($before, $first, 'at least the Unix time of the change');

        // That change was made a minute ago and delivered; the receiver holds
        // its version. Then the database comes back from an older backup.
        $this->assertTrue($db->query('UPDATE 202_users_pref SET consent_version = consent_version - 60 WHERE user_id = ' . self::USER_ID));
        $delivered = ConsentPolicy::deliveryState($db, self::USER_ID)['version'];
        $this->assertTrue($db->query('UPDATE 202_users_pref SET consent_version = 3, consent_acked_version = 3 WHERE user_id = ' . self::USER_ID));
        $this->assertTrue(ConsentPolicy::record($db, self::USER_ID, 'email_marketing', 'denied', 'settings'));
        $this->assertGreaterThan($delivered, ConsentPolicy::deliveryState($db, self::USER_ID)['version'],
            'above every version assigned before the backup, so the receiver does not ignore the denial');
        $this->assertTrue(ConsentPolicy::record($db, self::USER_ID, 'analytics', 'denied', 'settings'));
        $row = $db->query('SELECT consent_version, analytics_revoked_version FROM 202_users_pref WHERE user_id = ' . self::USER_ID)->fetch_row();
        $this->assertSame($row[0], $row[1], 'the revocation is the version of the denial');
    }

    /**
     * Every writer of the version, from a version a restore set back and from
     * one ahead of the clock (several changes in one second): a write that
     * moves it moves it above the stored one and to at least the Unix time, a
     * write that changes no consent leaves it, and the acknowledgement is
     * only the receiver's to move.
     *
     * @dataProvider startingVersions
     */
    public function test_every_consent_writer_moves_the_version_forward(int $offsetFromNow): void
    {
        $db = self::$db;
        $start = time() + $offsetFromNow;
        $this->assertTrue($db->query("UPDATE 202_users_pref SET consent_version = $start, consent_acked_version = 3,"
            . ' analytics_revoked_version = 0 WHERE user_id = ' . self::USER_ID));

        $writes = [
            'outside the EU/UK'        => [fn () => ConsentPolicy::rememberGeo($db, self::USER_ID, false), false, false],
            'grant email'              => [fn () => ConsentPolicy::record($db, self::USER_ID, 'email_marketing', 'granted', 'settings'), true, false],
            'first seen in the EU/UK'  => [fn () => ConsentPolicy::rememberGeo($db, self::USER_ID, true), true, true],
            'seen in the EU/UK again'  => [fn () => ConsentPolicy::rememberGeo($db, self::USER_ID, true), false, false],
            'grant analytics'          => [fn () => ConsentPolicy::record($db, self::USER_ID, 'analytics', 'granted', 'prompt'), true, false],
            'grant analytics again'    => [fn () => ConsentPolicy::record($db, self::USER_ID, 'analytics', 'granted', 'settings'), true, false],
            'deny analytics'           => [fn () => ConsentPolicy::record($db, self::USER_ID, 'analytics', 'denied', 'settings'), true, true],
            'deny email'               => [fn () => ConsentPolicy::record($db, self::USER_ID, 'email_marketing', 'denied', 'settings'), true, false],
        ];
        foreach ($writes as $name => [$write, $moves, $revokes]) {
            [$version, $acked, $revoked] = $this->versions();
            $now = time();
            $this->assertTrue($write(), $name);
            [$after, $ackedAfter, $revokedAfter] = $this->versions();
            if ($moves) {
                $this->assertGreaterThan($version, $after, "$name: above the stored version");
                $this->assertGreaterThanOrEqual($now, $after, "$name: at least the Unix time of the change");
            } else {
                $this->assertSame($version, $after, "$name: no consent changed, so no new version");
            }
            $this->assertSame($revokes ? $after : $revoked, $revokedAfter, "$name: the revocation mark");
            $this->assertSame($acked, $ackedAfter, "$name: only the receiver's acknowledgement moves it");
        }
    }

    /** @return array<string, array{int}> */
    public static function startingVersions(): array
    {
        return [
            'set back by a restored backup' => [-86400 * 30],
            'ahead of the clock'            => [5],
        ];
    }

    /** @return array{int, int, int} consent_version, consent_acked_version, analytics_revoked_version */
    private function versions(): array
    {
        $result = self::$db->query('SELECT consent_version, consent_acked_version, analytics_revoked_version FROM 202_users_pref WHERE user_id = ' . self::USER_ID);
        $this->assertNotFalse($result, (string) self::$db->error);
        $row = $result->fetch_row();
        $this->assertIsArray($row);
        return array_map('intval', $row);
    }

    private function consentPending(): bool
    {
        return MessagingService::usersWithPendingDelivery(self::$db) === [self::USER_ID];
    }
}

/**
 * Captures every wire call instead of talking to my.tracking202.com, so the
 * consent boundary can be asserted on the exact payloads that would have
 * been transmitted.
 */
final class ConsentSyncFakeClient extends MessagingClient
{
    /** @var array<int,array{identity:array,attributes:array,events:array,consent:?array}> */
    public array $trackCalls = [];
    /** 'ack' (the version sent), 'stale-ack', 'ok' (no acknowledgement) or 'unreachable'. */
    public string $answer = 'ack';
    /** @var (callable(): void)|null run while the request is in flight */
    public $onTrack = null;

    public function track(array $identity, array $attributes, array $events, ?array $consent = null): ?array
    {
        $this->trackCalls[] = ['identity' => $identity, 'attributes' => $attributes, 'events' => $events, 'consent' => $consent];
        if ($this->onTrack !== null) {
            ($this->onTrack)();
        }
        return match ($this->answer) {
            'unreachable' => null,
            'ok' => ['ok' => true],
            'stale-ack' => ['ok' => true, 'consent_ack' => (int) ($consent['version'] ?? 0) - 1],
            default => ['ok' => true, 'consent_ack' => $consent['version'] ?? null],
        };
    }
}
