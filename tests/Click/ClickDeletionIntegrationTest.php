<?php

declare(strict_types=1);

namespace Tests\Click;

use Api\V3\Controllers\ClicksController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Click\ClickAgent;
use Prosper202\Click\ClickDeletion;
use Prosper202\Click\ClickDeletionConflict;
use Prosper202\Click\ClickDeletionRefused;
use Prosper202\Click\ClickRetention;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\LatestVisit;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Click\RequestHeaderFlags;
use Prosper202\Click\RotatorRoute;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Conversion\Ledger\SupersededReason;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Identity\ClickIdentity;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Notifications\CorrectionUrls;
use Prosper202\Notifications\NotificationOutbox;
use Prosper202\Notifications\PostbackResult;
use Prosper202\Notifications\PostbackSender;

/**
 * Deleting clicks with what they produced (POST /clicks/delete), on a real
 * schema: the click's rows go from every click table, its conversions are
 * deleted as Delete Subids deletes them (the click no longer a lead, the
 * customer's revenue voided), its goal rows and its PurLink subjects' go,
 * and nothing of another click or another account is touched. The preview
 * counts exactly what the delete then removes.
 *
 * @group integration
 */
final class ClickDeletionIntegrationTest extends TestCase
{
    private static ?\mysqli $db = null;

    private const T = 1_780_000_000;

    /** Click tables beside 202_clicks that a deleted click must leave. */
    private const CHILD_ROWS = [
        '202_clicks_spy' => 'user_id = {u}, aff_campaign_id = 7, click_time = {t}',
        '202_clicks_advance' => '',
        '202_clicks_record' => 'click_id_public = {id}',
        '202_clicks_site' => '',
        '202_clicks_tracking' => '',
        '202_dataengine' => 'user_id = {u}, click_time = {t}',
        '202_click_latest_visits' => 'click_time = {t}',
    ];

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            require_once __DIR__ . '/../../202-config/functions.php';
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        try {
            $db = @mysqli_connect(
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        } catch (\Throwable) {
            return;
        }
        if (!$db) {
            return;
        }
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        $db->query("SET SESSION sql_mode='STRICT_TRANS_TABLES'");
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (!self::$db) {
            self::markTestSkipped('No test database configured (set P202_TEST_DB_HOST).');
        }
        $tables = array_merge(ClickRetention::TABLES, [
            '202_conversion_logs', '202_aff_campaigns', '202_attribution_pending', '202_users_pref',
            '202_goal_subjects', '202_goal_events', '202_goal_progress', '202_goal_outcomes', '202_purlink_goal_subjects',
            '202_app_installs', '202_customers', '202_customer_aliases', '202_revenue_events', '202_revenue_line_items',
            '202_notification_pending', '202_notification_correction_urls', '202_dataengine_dirty_hours',
        ]);
        foreach (array_unique($tables) as $t) {
            $exists = self::$db->query("SHOW TABLES LIKE '" . self::$db->real_escape_string($t) . "'");
            if ($exists instanceof \mysqli_result && $exists->num_rows === 1) {
                self::fixture('TRUNCATE TABLE ' . $t);
            }
        }
        self::fixture('INSERT INTO 202_users_pref SET user_id = 1');
        self::fixture('INSERT INTO 202_users_pref SET user_id = 2');
        foreach ([[7, 1], [8, 1], [9, 2]] as [$campaign, $user]) {
            self::fixture("INSERT INTO 202_aff_campaigns SET aff_campaign_id = $campaign, user_id = $user, aff_network_id = 1,
                aff_campaign_name = 'c$campaign', aff_campaign_url = 'http://x', aff_campaign_payout = 10, aff_campaign_time = 1,
                aff_campaign_foreign_payout = 10, payout_mode = 'replace'");
        }
    }

    private static function fixture(string $sql): void
    {
        self::$db->query("SET SESSION sql_mode=''");
        try {
            if (self::$db->query($sql) !== true) {
                throw new \RuntimeException('fixture failed: ' . self::$db->error . ' in ' . $sql);
            }
        } finally {
            self::$db->query("SET SESSION sql_mode='STRICT_TRANS_TABLES'");
        }
    }

    private static function n(string $sql): int
    {
        return (int) self::$db->query($sql)->fetch_row()[0];
    }

    /** A click of $user on $campaign, with a row in each child table. */
    private static function click(int $id, int $campaign, int $user = 1, int $time = self::T, int $ip = 1): void
    {
        self::fixture("INSERT INTO 202_clicks SET click_id = $id, user_id = $user, aff_campaign_id = $campaign, click_payout = 10,
            click_cpc = 0, click_lead = 0, click_time = $time");
        self::fixture("INSERT INTO 202_clicks_advance SET click_id = $id, ip_id = $ip");
        foreach (self::CHILD_ROWS as $table => $set) {
            if ($table === '202_clicks_advance') {
                continue;
            }
            $set = strtr($set, ['{u}' => (string) $user, '{t}' => (string) $time, '{id}' => (string) $id]);
            self::fixture("INSERT INTO $table SET click_id = $id" . ($set === '' ? '' : ", $set"));
        }
    }

    /** Goal rows of one subject: an event, progress, a live and a superseded outcome. */
    private static function goalRows(string $type, int $subjectId, int $user, ?int $convId = null): void
    {
        $conv = $convId === null ? 'NULL' : (string) $convId;
        self::fixture("INSERT INTO 202_goal_subjects SET subject_type = '$type', subject_id = $subjectId, user_id = $user, created_at = 1, updated_at = 1");
        self::fixture("INSERT INTO 202_goal_events SET subject_type = '$type', subject_id = $subjectId, user_id = $user, event_id = 'e$subjectId',
            name = 'signup', properties = '{}', occurred_at = 1, received_at = 1, fingerprint = 'f'");
        self::fixture("INSERT INTO 202_goal_progress SET subject_type = '$type', subject_id = $subjectId, goal_id = 1, goal_version = 1, user_id = $user");
        self::fixture("INSERT INTO 202_goal_outcomes SET user_id = $user, subject_type = '$type', subject_id = $subjectId, goal_id = 1, goal_version = 1,
            n = 1, event_id = 'e$subjectId', reached_at = 1, value_source = 'goal', conversion_id = $conv, created_at = 1");
        self::fixture("INSERT INTO 202_goal_outcomes SET user_id = $user, subject_type = '$type', subject_id = $subjectId, goal_id = 1, goal_version = 1,
            n = 2, event_id = 'e$subjectId', reached_at = 1, value_source = 'goal', superseded_at = 2, created_at = 1");
    }

    private static function deletion(): ClickDeletion
    {
        $conn = new Connection(self::$db);

        return new ClickDeletion($conn, new MysqlConversionRepository($conn), new ClickRetention($conn));
    }

    /** @return array<string, mixed> */
    private static function record(int $clickId, string $txn, ?string $customer = null): array
    {
        $data = ['click_id' => $clickId, 'source' => 'postback', 'payout' => '5', 'transaction_id' => $txn];
        if ($customer !== null) {
            $data += ['customer_ref' => $customer, 'customer_ref_type' => 'custom'];
        }

        return (new MysqlConversionRepository(new Connection(self::$db)))->record(1, $data, MatchMethod::CLICK_ID);
    }

    /** Every row in every table that names $clickId, by table. */
    private static function rowsOf(int $clickId): array
    {
        $out = [];
        foreach (ClickRetention::TABLES as $table) {
            $n = self::n("SELECT COUNT(*) FROM `$table` WHERE click_id = $clickId");
            if ($n > 0) {
                $out[$table] = $n;
            }
        }

        return $out;
    }

    public function testAClickGoesWithItsConversionsGoalRowsAndPurLinkSubjectsAndThePreviewCountedIt(): void
    {
        self::click(100, 7);
        // A redirector re-click: a second visit of click 100.
        self::fixture('INSERT INTO 202_clicks SET click_id = 100, user_id = 1, aff_campaign_id = 8, click_payout = 10, click_cpc = 0, click_time = ' . (self::T + 60));
        self::click(101, 7);              // the account's other click
        self::click(200, 9, 2);           // another account's click
        $a = self::record(100, 'A', 'cust-1');
        $b = self::record(100, 'B');
        self::record(101, 'C');
        self::assertSame(1, self::n('SELECT click_lead FROM 202_clicks WHERE click_id = 100 ORDER BY click_time DESC LIMIT 1'));

        self::goalRows('click', 100, 1, (int) $b['convId']);
        // A second retired outcome, so the live count and the retired count differ.
        self::fixture("INSERT INTO 202_goal_outcomes SET user_id = 1, subject_type = 'click', subject_id = 100, goal_id = 1, goal_version = 1,
            n = 3, event_id = 'e100', reached_at = 1, value_source = 'goal', superseded_at = 3, created_at = 1");
        self::fixture('INSERT INTO 202_purlink_goal_subjects SET subject_id = 5000, user_id = 1, click_id = 100, landing_page_id = 1, campaign_id = 7');
        self::goalRows('purlink', 5000, 1);
        // Rows that only share a number with click 100 or its subject.
        self::goalRows('install', 100, 1);
        self::goalRows('click', 101, 1);
        self::goalRows('purlink', 5001, 2);
        self::fixture('INSERT INTO 202_purlink_goal_subjects SET subject_id = 5001, user_id = 2, click_id = 200, landing_page_id = 1, campaign_id = 9');

        $live = self::n('SELECT COUNT(*) FROM 202_conversion_logs WHERE click_id = 100 AND user_id = 1 AND deleted = 0');
        $before = self::rowsOf(100);
        self::assertSame(2, $before['202_clicks'], 'two visits');

        $preview = self::deletion()->preview(1, [100]);
        self::assertSame(1, $preview['totals']['clicks']);
        self::assertSame(2, $preview['totals']['visits']);
        self::assertSame($live, $preview['totals']['conversions']);
        self::assertSame(5, $preview['totals']['goal_outcomes'], 'three of the click\'s and two of its PurLink subject\'s');
        self::assertSame(2, $preview['totals']['goal_outcomes_live']);
        self::assertSame(2, $preview['totals']['goal_events']);
        self::assertSame(2, $preview['totals']['goal_progress']);
        self::assertSame(2, $preview['totals']['goal_subjects']);
        self::assertSame(1, $preview['totals']['purlink_goal_subjects']);
        self::assertSame(2, $preview['totals']['revenue_events_voided'], 'A named the customer, and B on the same click is the same customer\'s');
        self::assertSame([['click_id' => 100, 'aff_campaign_id' => 8, 'click_time' => self::T + 60, 'click_lead' => 1, 'visits' => 2,
            'conversions' => $live, 'goal_outcomes' => 2]], $preview['clicks'], 'the click as it is now: its latest visit');
        foreach ($before as $table => $n) {
            self::assertSame($n, $preview['rows'][$table], "$table counted");
        }
        self::assertSame($before, self::rowsOf(100), 'the preview wrote nothing');

        $done = self::deletion()->delete(1, [100]);

        self::assertSame(1, $done['clicks_deleted']);
        self::assertSame(0, $done['already_gone']);
        self::assertSame($live, $done['conversions']);
        foreach (['goal_outcomes', 'goal_events', 'goal_progress', 'goal_subjects', 'purlink_goal_subjects'] as $k) {
            self::assertSame($preview['totals'][$k], $done[$k], "$k: the delete removed what the preview counted");
        }
        foreach ($before as $table => $n) {
            self::assertSame($n, $done['rows'][$table], "$table: the rows deleted");
        }
        self::assertSame([], self::rowsOf(100), 'no click table names click 100');
        self::assertSame(0, self::n('SELECT COUNT(*) FROM 202_conversion_logs WHERE click_id = 100 AND deleted = 0'), 'its conversions are deleted');
        self::assertGreaterThan(0, self::n('SELECT COUNT(*) FROM 202_conversion_logs WHERE click_id = 100'), 'the conversion rows stay, marked deleted');
        self::assertSame(0.0, (float) self::$db->query("SELECT total_revenue FROM 202_customers WHERE primary_ref = 'cust-1'")->fetch_row()[0], 'the customer\'s revenue is voided');
        self::assertSame(0, self::n("SELECT COUNT(*) FROM 202_goal_outcomes WHERE (subject_type = 'click' AND subject_id = 100) OR (subject_type = 'purlink' AND subject_id = 5000)"));
        self::assertSame(0, self::n("SELECT COUNT(*) FROM 202_goal_subjects WHERE (subject_type = 'click' AND subject_id = 100) OR (subject_type = 'purlink' AND subject_id = 5000)"));
        self::assertSame(0, self::n('SELECT COUNT(*) FROM 202_purlink_goal_subjects WHERE click_id = 100'));

        // Untouched: the account's other click, the install subject 100,
        // and the other account's click and subject.
        self::assertSame(2, self::n("SELECT COUNT(*) FROM 202_goal_outcomes WHERE subject_type = 'install' AND subject_id = 100"));
        self::assertSame(2, self::n("SELECT COUNT(*) FROM 202_goal_outcomes WHERE subject_type = 'click' AND subject_id = 101"));
        self::assertSame(2, self::n("SELECT COUNT(*) FROM 202_goal_outcomes WHERE subject_type = 'purlink' AND subject_id = 5001"));
        self::assertSame(1, self::n('SELECT COUNT(*) FROM 202_purlink_goal_subjects WHERE click_id = 200'));
        self::assertSame(1, self::n('SELECT COUNT(*) FROM 202_conversion_logs WHERE click_id = 101 AND deleted = 0'));
        self::assertNotSame([], self::rowsOf(101));
        self::assertNotSame([], self::rowsOf(200));
        self::assertSame(1, self::n('SELECT click_lead FROM 202_clicks WHERE click_id = 101'));
        self::assertGreaterThan(0, (int) $a['convId']);

        // Again: nothing left to delete.
        $again = self::deletion()->delete(1, [100]);
        self::assertSame(['clicks_deleted' => 0, 'already_gone' => 1], array_intersect_key($again, ['clicks_deleted' => 1, 'already_gone' => 1]));
    }

    public function testThePreviewCountsOnlyRevenueEventsTheDeletionWouldVoid(): void
    {
        self::click(100, 7);
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        $sale = (int) self::record(100, 'S', 'cust-1')['convId'];
        $reversal = (int) $repo->record(1, ['click_id' => 100, 'source' => 'postback', 'payout' => '-5', 'transaction_id' => 'S',
            'customer_ref' => 'cust-1', 'customer_ref_type' => 'custom'], MatchMethod::CLICK_ID)['convId'];
        self::assertSame($sale, self::n("SELECT reverses_conv_id FROM 202_conversion_logs WHERE conv_id = $reversal"));
        self::assertSame(2, self::deletion()->preview(1, [100])['totals']['revenue_events_voided'], 'both events would be voided');

        $repo->softDelete($sale, 1);
        self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_revenue_events WHERE idempotency_key = 'void:conv:$reversal'"), 'the sale took its reversal\'s event with it');
        $events = self::n('SELECT COUNT(*) FROM 202_revenue_events WHERE user_id = 1');

        self::assertSame(0, self::deletion()->preview(1, [100])['totals']['revenue_events_voided'], 'the live reversal\'s event is already voided');
        self::deletion()->delete(1, [100]);
        self::assertSame($events, self::n('SELECT COUNT(*) FROM 202_revenue_events WHERE user_id = 1'), 'and the deletion voided nothing more');
    }

    public function testPreviewCountsTheCarriedLeadAndNotificationsThatDeletionWouldChange(): void
    {
        self::click(100, 7);
        self::click(101, 7);
        self::fixture('UPDATE 202_clicks SET click_lead = 1 WHERE click_id = 101');
        $convId = (int) self::record(100, 'corrected-order')['convId'];
        foreach ([
            [120, 'reached', 'cancelled', 0, 0],
            [120, 'correction', 'sent', 1, 0],
            [120, 'correction', 'sent', 1, 1],
            [121, 'reached', 'sent', 1, 0],
            [121, 'retraction', 'sent', 1, 0],
            [122, 'reached', 'pending', 0, 0],
        ] as [$pixel, $kind, $status, $attempts, $generation]) {
            $sentAt = $status === 'sent' ? ($kind === 'retraction' ? 2 : 1) : 'NULL';
            self::fixture("INSERT INTO 202_notification_pending SET user_id = 1, conv_id = $convId, pixel_id = $pixel,
                kind = '$kind', status = '$status', attempts = $attempts, generation = $generation, sent_at = $sentAt,
                url = 'https://example.test/postback', next_attempt_at = 1, created_at = 1");
        }

        $preview = self::deletion()->preview(1, [100, 101]);
        self::assertSame([1, 1], array_column($preview['clicks'], 'conversions'));
        self::assertSame(2, $preview['totals']['conversions']);
        self::assertSame(1, $preview['totals']['postbacks_may_have_been_sent']);
        self::assertSame(1, $preview['totals']['postbacks_unsent_cancelled']);
        self::assertSame(0, self::n('SELECT COUNT(*) FROM 202_conversion_logs WHERE click_id = 101'));
        self::assertSame(6, self::n('SELECT COUNT(*) FROM 202_notification_pending'));

        $done = self::deletion()->delete(1, [100, 101]);
        self::assertSame(2, $done['conversions']);
        self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_conversion_logs WHERE click_id = 101 AND source = 'legacy_baseline' AND deleted = 1"));
        self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_notification_pending WHERE pixel_id = 120 AND kind = 'retraction'"));
        self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_notification_pending WHERE pixel_id = 121 AND kind = 'retraction'"));
        self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_notification_pending WHERE pixel_id = 122 AND kind = 'reached' AND status = 'cancelled'"));
    }

    public static function correctionUrlCases(): iterable
    {
        yield 'configured correction URL' => [true];
        yield 'no correction URL' => [false];
    }

    /** @dataProvider correctionUrlCases */
    public function testWithdrawalAndClickDeletionStopEarlierPostbackRetries(bool $withCorrectionUrl): void
    {
        self::click(100, 7);
        $conn = new Connection(self::$db);
        $convId = (int) self::record(100, 'order')['convId'];
        $retiredId = (int) self::record(100, 'older-correction')['convId'];
        (new MysqlConversionRepository($conn))->softDelete($retiredId, 1);

        self::fixture("INSERT IGNORE INTO 202_ppc_accounts SET ppc_account_id = 88110, user_id = 1");
        self::fixture("INSERT IGNORE INTO 202_ppc_account_pixels SET pixel_id = 88110, ppc_account_id = 88110,
            pixel_type_id = 4, pixel_code = 'https://network.test/reached'");
        $clock = time();
        if ($withCorrectionUrl) {
            (new CorrectionUrls($conn))->saveForAccount(1, 88110,
                [88110 => 'https://network.test/update?kind=[[p202_notification]]&value=[[payout]]'], $clock);
        }
        self::fixture("INSERT INTO 202_notification_pending SET user_id = 1, conv_id = $convId, pixel_id = 88110,
            kind = 'reached', status = 'pending', url = 'https://network.test/reached', next_attempt_at = 1, created_at = 1");
        $calls = [];
        $worker = new NotificationOutbox($conn, static function () use (&$clock): int {
            return $clock;
        }, static function (string $url) use (&$calls): bool {
            $calls[] = $url;

            return str_contains($url, 'kind=retraction');
        });
        self::assertSame(1, $worker->sendDue(10)['retrying']);
        self::assertSame(1, self::n("SELECT attempts FROM 202_notification_pending WHERE conv_id = $convId"));
        self::fixture("INSERT INTO 202_notification_pending SET user_id = 1, conv_id = $retiredId, pixel_id = 88110,
            kind = 'correction', status = 'pending', attempts = 1, url = 'https://network.test/correction', next_attempt_at = 1, created_at = 1");
        ConsentRefusal::record($conn, 100, $clock);
        self::assertTrue(ConsentRefusal::hasRefusalForDispatch($conn, 100));

        $preview = self::deletion()->preview(1, [100]);
        self::assertSame(1, $preview['totals']['conversions']);
        self::assertSame(2, $preview['totals']['postbacks_unsent_cancelled']);
        self::assertSame(2, $preview['totals']['postbacks_may_have_been_sent']);
        self::assertSame(1, self::deletion()->delete(1, [100])['clicks_deleted']);
        self::assertFalse(ConsentRefusal::hasRefusalForDispatch($conn, 100));
        self::assertSame(2, self::n("SELECT COUNT(*) FROM 202_notification_pending
            WHERE kind IN ('reached', 'correction') AND status = 'cancelled'"));
        $expectedStatus = $withCorrectionUrl ? 'pending' : 'suppressed';
        self::assertSame(2, self::n("SELECT COUNT(*) FROM 202_notification_pending
            WHERE kind = 'retraction' AND status = '$expectedStatus'"));

        $clock += NotificationOutbox::backoff(1) + 1;
        self::assertSame($withCorrectionUrl ? 2 : 0, $worker->sendDue(10)['sent']);
        self::assertSame($withCorrectionUrl ? [
            'https://network.test/reached',
            'https://network.test/update?kind=retraction&value=0.00',
            'https://network.test/update?kind=retraction&value=0.00',
        ] : ['https://network.test/reached'], $calls);
    }

    public static function replacementDeliveryCases(): iterable
    {
        yield 'no correction URL' => [false, false, false];
        yield 'correction waiting to send' => [true, false, false];
        yield 'correction sent' => [true, true, false];
        yield 'earlier retraction already stands' => [true, false, true];
    }

    /** @dataProvider replacementDeliveryCases */
    public function testDeletionRetractsEachDistinctOutcomeAtTheSameDestination(
        bool $withCorrectionUrl,
        bool $correctionSent,
        bool $alreadyRetracted
    ): void {
        self::click(100, 7);
        $original = (int) self::record(100, 'original')['convId'];
        $replacement = (int) self::record(100, 'replacement')['convId'];
        $independent = (int) self::record(100, 'independent')['convId'];
        self::fixture("UPDATE 202_conversion_logs SET source = 'goal' WHERE conv_id IN ($original, $replacement)");
        self::fixture("INSERT IGNORE INTO 202_ppc_accounts SET ppc_account_id = 88110, user_id = 1");
        self::fixture("INSERT IGNORE INTO 202_ppc_account_pixels SET pixel_id = 88110, ppc_account_id = 88110,
            pixel_type_id = 4, pixel_code = 'https://network.test/reached'");
        $conn = new Connection(self::$db);
        $clock = time();
        $url = 'https://network.test/update?kind=[[p202_notification]]&tx=[[transactionid]]';
        if ($withCorrectionUrl) {
            (new CorrectionUrls($conn))->saveForAccount(1, 88110, [88110 => $url], $clock);
        }
        foreach ([[$original, 'sent', 1], [$replacement, 'pending', 0], [$independent, 'sent', 1]] as [$convId, $status, $attempts]) {
            self::fixture("INSERT INTO 202_notification_pending SET user_id = 1, conv_id = $convId, pixel_id = 88110,
                kind = 'reached', status = '$status', attempts = $attempts, url = 'https://network.test/reached',
                next_attempt_at = 1, created_at = 1");
        }
        if ($alreadyRetracted) {
            self::fixture("INSERT INTO 202_notification_pending SET user_id = 1, conv_id = $original, pixel_id = 88110,
                kind = 'retraction', status = 'pending', url = 'https://network.test/update?kind=retraction&tx=original',
                next_attempt_at = 1, created_at = 1");
        }
        $sent = [];
        $outbox = new NotificationOutbox($conn, static function () use (&$clock): int {
            return $clock;
        }, static function (string $url) use (&$sent): bool {
            $sent[] = $url;

            return true;
        });
        $ledger = new MysqlConversionLedger($conn);
        // The same two writes and order that GoalEngine uses for a replacement.
        $ledger->clickTransaction(100, 1, function () use ($ledger, $outbox, $original, $replacement): void {
            $outbox->onReplaced(1, $original, $replacement);
            $ledger->supersedeGoalRow($original, $replacement, SupersededReason::REEVALUATION);
        });
        if ($correctionSent) {
            self::assertSame(1, $outbox->sendDue(10)['sent']);
            self::assertSame(['https://network.test/update?kind=correction&tx=replacement'], $sent);
            $sent = [];
        }

        $preview = self::deletion()->preview(1, [100]);
        self::assertSame($withCorrectionUrl && !$correctionSent ? 1 : 0, $preview['totals']['postbacks_unsent_cancelled']);
        self::assertSame($alreadyRetracted ? 1 : 2, $preview['totals']['postbacks_may_have_been_sent']);
        self::assertSame(1, self::deletion()->delete(1, [100])['clicks_deleted']);
        self::assertSame(2, self::n("SELECT COUNT(*) FROM 202_notification_pending WHERE kind = 'retraction'"));
        self::assertSame(0, self::n("SELECT COUNT(*) FROM 202_notification_pending WHERE kind <> 'retraction' AND status = 'pending'"));
        $retracted = $correctionSent ? $replacement : $original;
        self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_notification_pending WHERE conv_id = $retracted AND kind = 'retraction'"));
        self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_notification_pending WHERE conv_id = $independent AND kind = 'retraction'"));
        // Deletion timestamps its new outbox rows using wall time.
        $clock = max($clock, self::n("SELECT MAX(next_attempt_at) FROM 202_notification_pending WHERE kind = 'retraction'"));
        self::assertSame($withCorrectionUrl ? 2 : 0, $outbox->sendDue(10)['sent']);
        self::assertSame($withCorrectionUrl ? [
            'https://network.test/update?kind=retraction&tx=' . ($correctionSent ? 'replacement' : 'original'),
            'https://network.test/update?kind=retraction&tx=independent',
        ] : [], $sent);
    }

    public static function pendingRetractionCases(): iterable
    {
        yield 'keep a matching retry' => [true, 1, 1];
        yield 'cancel an unannounced replacement retraction' => [false, 2, 2];
    }

    /** @dataProvider pendingRetractionCases */
    public function testClickDeletionReconcilesLiveRetractions(bool $matchingRetry, int $cancellations, int $newRetractions): void
    {
        self::click(100, 7);
        $original = (int) self::record(100, 'original')['convId'];
        $independent = (int) self::record(100, 'independent')['convId'];
        $replacement = $matchingRetry ? null : (int) self::record(100, 'replacement')['convId'];
        self::fixture("UPDATE 202_conversion_logs SET source='goal' WHERE conv_id IN ($original," . ($replacement ?? $original) . ')');
        self::fixture('INSERT IGNORE INTO 202_ppc_accounts SET ppc_account_id=88110,user_id=1');
        self::fixture("INSERT IGNORE INTO 202_ppc_account_pixels SET pixel_id=88110,ppc_account_id=88110,
            pixel_type_id=4,pixel_code='https://network.test/reached?tx=[[transactionid]]'");
        $conn = new Connection(self::$db);
        $clock = time() + 300;
        $calls = [];
        $failOriginal = $matchingRetry;
        $failRetraction = $matchingRetry;
        $worker = new NotificationOutbox($conn, static function () use (&$clock): int {
            return $clock;
        }, static function (string $url) use (&$calls, &$failOriginal, &$failRetraction): bool {
            $calls[] = $url;
            if ($url === 'https://network.test/reached?tx=original' && $failOriginal) {
                $failOriginal = false;
                return false;
            }
            if ($url === 'https://network.test/update?kind=retraction&tx=original' && $failRetraction) {
                $failRetraction = false;
                return false;
            }

            return true;
        });
        (new CorrectionUrls($conn))->saveForAccount(1, 88110, [
            88110 => 'https://network.test/update?kind=[[p202_notification]]&tx=[[transactionid]]',
        ], $clock);
        $conversions = ['original' => $original, 'independent' => $independent];
        if ($replacement !== null) {
            $conversions['replacement'] = $replacement;
        }
        foreach ($conversions as $tx => $id) {
            self::fixture("INSERT INTO 202_notification_pending SET user_id=1,conv_id=$id,pixel_id=88110,
                kind='reached',status='pending',url='https://network.test/reached?tx=$tx',next_attempt_at=$clock,created_at=$clock");
        }

        self::assertSame(1, $worker->sendDue(10, [$original])[$matchingRetry ? 'retrying' : 'sent']);
        self::assertSame(1, $worker->sendDue(10, [$independent])['sent']);
        if ($replacement !== null) {
            $ledger = new MysqlConversionLedger($conn);
            $ledger->clickTransaction(100, 1, function () use ($ledger, $worker, $original, $replacement): void {
                $worker->onReplaced(1, $original, $replacement);
                $ledger->supersedeGoalRow($original, $replacement, SupersededReason::REPLAY);
            });
        }
        (new MysqlConversionRepository($conn))->softDelete($replacement ?? $original, 1);
        $pendingId = self::n("SELECT notification_id FROM 202_notification_pending WHERE kind='retraction'");
        if ($matchingRetry) {
            $clock++;
            self::assertSame(1, $worker->sendDue(10, [$original])['retrying']);
        }
        $retryDue = self::n("SELECT next_attempt_at FROM 202_notification_pending WHERE notification_id=$pendingId");

        $preview = self::deletion()->preview(1, [100]);
        self::assertSame($cancellations, $preview['totals']['postbacks_unsent_cancelled']);
        self::assertSame($newRetractions, $preview['totals']['postbacks_may_have_been_sent']);
        self::assertSame(1, self::deletion()->delete(1, [100])['clicks_deleted']);
        self::assertSame(2, self::n("SELECT COUNT(*) FROM 202_notification_pending WHERE status='pending' AND kind='retraction'"));
        self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_notification_pending WHERE conv_id=$original AND kind='retraction'"));
        if ($matchingRetry) {
            self::assertSame(1, self::n("SELECT attempts FROM 202_notification_pending WHERE notification_id=$pendingId AND status='pending'"));
            self::assertSame($retryDue, self::n("SELECT next_attempt_at FROM 202_notification_pending WHERE notification_id=$pendingId"));
        } else {
            self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_notification_pending WHERE notification_id=$pendingId AND status='cancelled'"));
        }
        $calls = [];
        self::assertSame($matchingRetry ? 1 : 2, $worker->sendDue(10)['sent']);
        self::assertSame($matchingRetry ? ['https://network.test/update?kind=retraction&tx=independent'] : [
            'https://network.test/update?kind=retraction&tx=original',
            'https://network.test/update?kind=retraction&tx=independent',
        ], $calls);
        $clock = max($clock + 1, $retryDue + 1);
        $calls = [];
        self::assertSame($matchingRetry ? 1 : 0, $worker->sendDue(10)['sent']);
        self::assertSame($matchingRetry ? ['https://network.test/update?kind=retraction&tx=original'] : [], $calls);
        self::assertSame(0, $worker->sendDue(10)['sent']);
    }

    public static function overtakingRetryCases(): iterable
    {
        yield 'clock rollback after correction' => ['rollback correction', 'sent', 'original'];
        yield 'clock rollback after retraction' => ['rollback zero', 'sent', 'original'];
        yield 'skewed correction before retry' => ['fast correction', 'sent', 'original'];
        yield 'skewed zero before retry' => ['fast zero', 'sent', 'original'];
        yield 'skewed zero after retry' => ['slow zero', 'sent', null];
        yield 'retry after correction' => ['none', 'sent', 'original'];
        yield 'same-second correction then retry' => ['tied correction first', 'sent', 'original'];
        yield 'same-second retry then correction' => ['tied retry first', 'sent', 'replacement'];
        yield 'retry after retraction' => ['before', 'sent', 'original'];
        yield 'retraction after retry' => ['after', 'sent', null];
        yield 'exhausted retraction follows an acknowledged retry' => ['failed after', 'sent', 'original'];
        yield 'retry shares the retraction second' => ['same second', 'sent', 'original'];
        yield 'same-second retry then retraction' => ['same second after', 'sent', null];
        yield 'prior retraction with missing chronology' => ['legacy', 'sent', 'original'];
        yield 'legacy retry without recorded chronology' => ['legacy retry', 'sent', 'original'];
        yield 'retry fails again after retraction' => ['before', 'pending', 'original'];
        yield 'retry exhausts attempts after retraction' => ['before', 'failed', 'original'];
    }

    /** @dataProvider overtakingRetryCases */
    public function testClickRetractionFollowsDeliveryChronology(string $whenRetracted, string $retryStatus, ?string $target): void
    {
        self::click(100, 7);
        $original = (int) self::record(100, 'original')['convId'];
        $replacement = (int) self::record(100, 'replacement')['convId'];
        $independent = (int) self::record(100, 'independent')['convId'];
        self::fixture("UPDATE 202_conversion_logs SET source = 'goal' WHERE conv_id IN ($original, $replacement)");
        self::fixture('INSERT IGNORE INTO 202_ppc_accounts SET ppc_account_id = 88110, user_id = 1');
        $conn = new Connection(self::$db);
        $clock = time() + 300;
        $calls = [];
        $originalAttempts = 0;
        $retractionSucceeds = true;
        $worker = new NotificationOutbox($conn, static function () use (&$clock): int {
            return $clock;
        }, static function (string $url) use (&$calls, &$originalAttempts, &$retractionSucceeds, $retryStatus, $whenRetracted, &$clock): bool|PostbackResult {
            if ($url === 'https://network.test/reached?tx=original' && str_starts_with($whenRetracted, 'rollback')) {
                $clock += $originalAttempts === 0 ? 2 : -61;
            }
            $calls[] = $url;

            if ($url === 'https://network.test/update?kind=retraction&tx=replacement') {
                return $retractionSucceeds ? true : PostbackResult::failed('the fixture rejected the retraction', 422);
            }

            return $url !== 'https://network.test/reached?tx=original'
                || (++$originalAttempts > 1 && $retryStatus === 'sent');
        });
        self::fixture("INSERT IGNORE INTO 202_ppc_account_pixels SET pixel_id=88110,ppc_account_id=88110,
            pixel_type_id=4,pixel_code='https://network.test/reached?tx=[[transactionid]]'");
        (new CorrectionUrls($conn))->saveForAccount(1, 88110, [
            88110 => 'https://network.test/update?kind=[[p202_notification]]&tx=[[transactionid]]',
        ], $clock);
        foreach (['original' => $original, 'replacement' => $replacement, 'independent' => $independent] as $tx => $id) {
            self::fixture("INSERT INTO 202_notification_pending SET user_id=1,conv_id=$id,pixel_id=88110,
                kind='reached',status='pending',url='https://network.test/reached?tx=$tx',next_attempt_at=$clock,created_at=$clock");
        }
        self::assertSame(1, $worker->sendDue(10, [$original])['retrying']);
        $retryAt = $clock + NotificationOutbox::backoff(1);
        self::assertSame(1, $worker->sendDue(10, [$independent])['sent']);
        $ledger = new MysqlConversionLedger($conn);
        $ledger->clickTransaction(100, 1, function () use ($ledger, $worker, $original, $replacement): void {
            $worker->onReplaced(1, $original, $replacement);
            $ledger->supersedeGoalRow($original, $replacement, SupersededReason::REPLAY);
        });
        $sendCorrection = static function () use ($worker, $replacement, &$calls): void {
            self::assertSame(1, $worker->sendDue(10, [$replacement])['sent']);
            self::assertSame('https://network.test/update?kind=correction&tx=replacement', end($calls));
        };
        $clock = $whenRetracted === 'tied correction first' ? $retryAt : $clock + 1;
        if ($whenRetracted === 'fast correction') {
            $clock = $retryAt + 1;
        }
        if ($whenRetracted !== 'tied retry first') {
            $sendCorrection();
        }

        $retractReplacement = static function (bool $succeeds = true) use (
            $conn,
            $worker,
            $replacement,
            &$calls,
            &$retractionSucceeds
        ): void {
            (new MysqlConversionRepository($conn))->softDelete($replacement, 1);
            if (!$succeeds) {
                $lastRetry = NotificationOutbox::MAX_ATTEMPTS - 1;
                self::fixture("UPDATE 202_notification_pending SET attempts=$lastRetry
                    WHERE conv_id=$replacement AND kind='retraction'");
            }
            $retractionSucceeds = $succeeds;
            self::assertSame(1, $worker->sendDue(10, [$replacement])[$succeeds ? 'sent' : 'failed']);
            $retractionSucceeds = true;
            self::assertSame('https://network.test/update?kind=retraction&tx=replacement', end($calls));
        };
        if ($whenRetracted === 'fast zero') {
            $clock = $retryAt + 1;
            $retractReplacement();
        }
        if ($whenRetracted === 'before' || $whenRetracted === 'same second') {
            $clock = $whenRetracted === 'before' ? $retryAt - 1 : $retryAt;
            $retractReplacement();
        }
        if ($whenRetracted === 'rollback zero') {
            $clock++;
            $retractReplacement();
            self::fixture('UPDATE 202_notification_ack_counters SET last_sequence=0 WHERE user_id=1');
        }
        $clock = $retryAt;
        if ($retryStatus === 'failed') {
            $tries = NotificationOutbox::MAX_ATTEMPTS - 1;
            self::fixture("UPDATE 202_notification_pending SET attempts=$tries WHERE conv_id=$original AND kind='reached'");
        }
        self::assertSame(1, $worker->sendDue(10, [$original])[$retryStatus === 'pending' ? 'retrying' : $retryStatus]);
        self::assertSame('https://network.test/reached?tx=original', end($calls));
        if ($whenRetracted === 'slow zero') {
            $clock--;
            $retractReplacement();
        }
        if ($whenRetracted === 'tied retry first') {
            $sendCorrection();
        }
        if (in_array($whenRetracted, ['after', 'failed after', 'legacy', 'legacy retry', 'same second after'], true)) {
            $clock += $whenRetracted === 'same second after' ? 0 : 1;
            $retractReplacement($whenRetracted !== 'failed after');
        }
        if ($whenRetracted === 'legacy') {
            self::fixture("UPDATE 202_notification_pending SET sent_at=NULL,next_attempt_at=created_at,acknowledgement_sequence=NULL
                WHERE conv_id=$replacement AND kind='retraction'");
        }

        if ($whenRetracted === 'legacy retry') {
            self::fixture("UPDATE 202_notification_pending SET sent_at=NULL,next_attempt_at=created_at,acknowledgement_sequence=NULL
                WHERE conv_id=$original AND kind='reached'");
        }

        $expected = ['https://network.test/update?kind=retraction&tx=independent'];
        if ($target !== null) {
            array_unshift($expected, 'https://network.test/update?kind=retraction&tx=' . $target);
        }
        $calls = [];
        $preview = self::deletion()->preview(1, [100]);
        self::assertSame(count($expected), $preview['totals']['postbacks_may_have_been_sent']);
        self::assertSame($retryStatus === 'pending' ? 1 : 0, $preview['totals']['postbacks_unsent_cancelled']);
        self::assertSame(1, self::deletion()->delete(1, [100])['clicks_deleted']);
        self::assertSame(count($expected), $worker->sendDue(10)['sent']);
        self::assertSame($expected, $calls);
    }

    /** @return array{int, string} */
    private static function queuedGoal(Connection $conn, int $clock): array
    {
        self::click(100, 7);
        $goal = (new MysqlConversionRepository($conn))->record(1, [
            'click_id' => 100, 'source' => 'goal', 'payout' => '5', 'transaction_id' => 'order',
        ], MatchMethod::CLICK_ID);
        $convId = (int) $goal['convId'];
        self::fixture("INSERT IGNORE INTO 202_ppc_accounts SET ppc_account_id=88110,user_id=1");
        self::fixture("INSERT IGNORE INTO 202_ppc_account_pixels SET pixel_id=88110,ppc_account_id=88110,
            pixel_type_id=4,pixel_code='https://network.test/reached?tx=order'");
        self::fixture("INSERT INTO 202_notification_pending SET user_id=1,conv_id=$convId,pixel_id=88110,
            kind='reached',status='pending',url='https://network.test/reached?tx=order',
            next_attempt_at=$clock,created_at=$clock");

        return [$convId, (string) $goal['dedupeKey']];
    }

    private static function enableCorrections(Connection $conn, int $clock): void
    {
        (new CorrectionUrls($conn))->saveForAccount(1, 88110, [
            88110 => 'https://network.test/update?kind=[[p202_notification]]&value=[[payout]]',
        ], $clock);
    }

    public static function correctionAvailability(): iterable
    {
        yield 'already retracted' => [true, false];
        yield 'suppressed and now available' => [false, true];
        yield 'still suppressed' => [false, false];
    }

    /** @dataProvider correctionAvailability */
    public function testUpgradedAnnouncementRespectsDeliveredAndSuppressedRetractions(bool $before, bool $after): void
    {
        $clock = time() + 300;
        $conn = new Connection(self::$db);
        [$convId] = self::queuedGoal($conn, $clock);
        self::fixture("UPDATE 202_notification_pending SET attempts=1,created_at=created_at-60 WHERE conv_id=$convId");
        $urls = [];
        $worker = new NotificationOutbox($conn, static fn (): int => $clock, static function (string $url) use (&$urls): bool {
            $urls[] = $url;
            return true;
        });
        self::assertSame(1, $worker->sendDue(10)['sent']);
        if ($before) {
            self::enableCorrections($conn, $clock);
        }
        (new MysqlConversionLedger($conn))->clickTransaction(100, 1, static function () use ($worker, $convId, $conn): void {
            $worker->onReplaced(1, $convId, null);
            (new MysqlConversionRepository($conn))->retireGoalRowInTransaction($convId, 1, SupersededReason::REEVALUATION);
        });
        self::assertSame((int) $before, $worker->sendDue(10)['sent']);
        if ($after) {
            self::enableCorrections($conn, $clock);
        }
        self::assertSame((int) $after, self::deletion()->preview(1, [100])['totals']['postbacks_may_have_been_sent']);
        self::assertSame(1, self::deletion()->delete(1, [100])['clicks_deleted']);
        self::assertSame((int) $after, $worker->sendDue(10)['sent']);
        self::assertSame(1 + (int) $after, self::n("SELECT COUNT(*) FROM 202_notification_pending WHERE kind='retraction'"));
        self::assertSame($before || $after ? [
            'https://network.test/reached?tx=order',
            'https://network.test/update?kind=retraction&value=0.00',
        ] : ['https://network.test/reached?tx=order'], $urls);
    }

    /** @dataProvider outstandingAnnouncementCases */
    public function testRestorationWaitsForAnOutstandingRetraction(bool $expireLease): void
    {
        $clock = time() + 300;
        $conn = new Connection(self::$db);
        [$convId, $key] = self::queuedGoal($conn, $clock);
        self::enableCorrections($conn, $clock);
        $times = static function () use (&$clock): int {
            return $clock;
        };
        $values = [];
        $other = new \mysqli((string) getenv('P202_TEST_DB_HOST'), (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) getenv('P202_TEST_DB_PASS'), (string) getenv('P202_TEST_DB_NAME'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
        try {
            $second = new Connection($other);
            $restorer = new NotificationOutbox($second, $times, static function (string $url) use ($second, &$values): bool {
                self::assertFalse($second->inTransaction());
                self::assertSame('https://network.test/update?kind=correction&value=5.00', $url);
                $values[] = 5;
                return true;
            });
            $worker = new NotificationOutbox($conn, $times, static function (string $url) use (
                $conn, $convId, $key, $second, $restorer, $expireLease, &$clock, &$values
            ): bool {
                self::assertFalse($conn->inTransaction());
                if ($url === 'https://network.test/reached?tx=order') {
                    $values[] = 5;
                    return true;
                }
                self::assertSame('https://network.test/update?kind=retraction&value=0.00', $url);
                (new MysqlConversionLedger($second))->clickTransaction(100, 1, static function () use ($second, $convId, $key, $restorer): void {
                    (new MysqlConversionRepository($second))->reviveGoalRowInTransaction($convId, 1, 100, $key);
                    $restorer->onRevived(1, $convId);
                });
                if ($expireLease) {
                    $clock = self::n("SELECT transport_lease_until FROM 202_notification_pending WHERE conv_id=$convId AND kind='retraction'");
                }
                self::assertSame((int) $expireLease, $restorer->sendDue(10)['sent']);
                $values[] = 0;
                return true;
            });
            self::assertSame(1, $worker->sendDue(10)['sent']);
            (new MysqlConversionLedger($conn))->clickTransaction(100, 1, static function () use ($conn, $convId, $worker): void {
                $worker->onReplaced(1, $convId, null);
                (new MysqlConversionRepository($conn))->retireGoalRowInTransaction($convId, 1, SupersededReason::REEVALUATION);
            });
            $worker->sendDue(1);
            self::assertSame(1, $restorer->sendDue(10)['sent']);
            self::assertSame($expireLease ? [5, 5, 0, 5] : [5, 0, 5], $values);
            self::assertSame(0, $restorer->sendDue(10)['sent']);
            self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_notification_pending WHERE conv_id=$convId AND kind='retraction'
                AND acknowledgement_sequence IS NOT NULL AND transport_lease_until IS NULL"));
            self::assertSame(1, self::deletion()->preview(1, [100])['totals']['postbacks_may_have_been_sent']);
        } finally {
            $other->close();
        }
    }

    public function testNotificationSuccessIsDatedWhenItsTransportReturns(): void
    {
        self::click(100, 7);
        $conv = (int) self::record(100, 'order')['convId'];
        $clock = self::T;
        $startedAt = $clock;
        self::fixture("INSERT INTO 202_notification_pending SET user_id=1,conv_id=$conv,pixel_id=88110,
            kind='reached',status='pending',url='https://network.test/reached',next_attempt_at=$clock,created_at=$clock");
        $worker = new NotificationOutbox(new Connection(self::$db), static function () use (&$clock): int {
            return $clock;
        }, static function () use (&$clock): bool {
            $clock += 3;

            return true;
        });

        self::assertSame(1, $worker->sendDue(10)['sent']);
        self::assertSame($startedAt + 3, self::n("SELECT sent_at FROM 202_notification_pending WHERE conv_id=$conv"));
        self::assertSame($startedAt + NotificationOutbox::backoff(1),
            self::n("SELECT next_attempt_at FROM 202_notification_pending WHERE conv_id=$conv"));
    }

    public static function oldNotificationSchemas(): iterable
    {
        yield 'before acknowledgement order and transport leases' => [false];
        yield 'before durable attempt evidence only' => [true];
    }

    /** @dataProvider oldNotificationSchemas */
    public function testOldNotificationSchemaCanStillRecordAcknowledgementsAndPreview(bool $hasAcknowledgementOrder): void
    {
        self::click(100, 7);
        $conv = (int) self::record(100, 'order')['convId'];
        self::fixture("INSERT INTO 202_notification_pending SET user_id=1,conv_id=$conv,pixel_id=88110,
            kind='reached',status='pending',url='https://network.test/reached',next_attempt_at=1,created_at=1");
        self::fixture('ALTER TABLE 202_notification_pending DROP COLUMN attempt_evidence');
        if (!$hasAcknowledgementOrder) {
            self::fixture('ALTER TABLE 202_notification_pending DROP INDEX user_receipt, DROP COLUMN transport_lease_until, DROP COLUMN acknowledgement_sequence');
            self::fixture('DROP TABLE 202_notification_ack_counters');
        }
        try {
            $worker = new NotificationOutbox(new Connection(self::$db), static fn (): int => self::T, static fn (string $url): bool => true);
            self::assertSame(1, $worker->sendDue(10)['sent']);
            self::assertSame(self::T, self::n("SELECT sent_at FROM 202_notification_pending WHERE conv_id=$conv"));
            self::assertSame(1, self::deletion()->preview(1, [100])['totals']['postbacks_may_have_been_sent']);
        } finally {
            if (!$hasAcknowledgementOrder) {
                self::fixture('ALTER TABLE 202_notification_pending ADD acknowledgement_sequence bigint(20) unsigned DEFAULT NULL AFTER sent_at,'
                    . ' ADD transport_lease_until int(10) unsigned DEFAULT NULL AFTER acknowledgement_sequence, ADD INDEX user_receipt (user_id, acknowledgement_sequence)');
                self::fixture(\Prosper202\Database\Tables\ConversionTables::notificationAckCounters()->createStatement);
            }
            self::fixture('ALTER TABLE 202_notification_pending ADD attempt_evidence TEXT DEFAULT NULL AFTER transport_lease_until');
        }
    }

    public static function lateLiveAnnouncementRetries(): iterable
    {
        yield 'newer retry was acknowledged' => [false];
        yield 'newer retry was rejected and the late receipt was retracted' => [true];
    }

    /** @dataProvider lateLiveAnnouncementRetries */
    public function testLateLiveAnnouncementRetractionUsesItsOriginalTransaction(bool $retryRejected): void
    {
        self::click(100, 7);
        $original = (int) self::record(100, 'original')['convId'];
        $replacement = (int) self::record(100, 'replacement')['convId'];
        $independent = (int) self::record(100, 'independent')['convId'];
        self::fixture("UPDATE 202_conversion_logs SET source = 'goal' WHERE conv_id IN ($original, $replacement)");
        self::fixture('INSERT IGNORE INTO 202_ppc_accounts SET ppc_account_id = 88110, user_id = 1');
        self::fixture("INSERT IGNORE INTO 202_ppc_account_pixels SET pixel_id=88110,ppc_account_id=88110,
            pixel_type_id=4,pixel_code='https://network.test/reached?tx=[[transactionid]]'");
        $conn = new Connection(self::$db);
        $clock = time() + 300;
        (new CorrectionUrls($conn))->saveForAccount(1, 88110, [
            88110 => 'https://network.test/update?kind=[[p202_notification]]&tx=[[transactionid]]',
        ], $clock);
        foreach (['original' => $original, 'replacement' => $replacement, 'independent' => $independent] as $tx => $id) {
            self::fixture("INSERT INTO 202_notification_pending SET user_id=1,conv_id=$id,pixel_id=88110,
                kind='reached',status='pending',url='https://network.test/reached?tx=$tx',next_attempt_at=$clock,created_at=$clock");
        }

        $otherDb = new \mysqli();
        $this->connectRequestDb($otherDb);
        $now = static function () use (&$clock): int {
            return $clock;
        };
        $deliveries = [];
        $originalUrl = 'https://network.test/reached?tx=original';
        try {
            $otherConn = new Connection($otherDb);
            $other = new NotificationOutbox($otherConn, $now, static function (string $url) use (
                &$deliveries, $otherConn, $retryRejected, $originalUrl
            ): bool|PostbackResult {
                self::assertFalse($otherConn->inTransaction());
                $deliveries[] = $url;

                return $retryRejected && $url === $originalUrl ? PostbackResult::failed('the retry payload was rejected', 422) : true;
            });
            $first = new NotificationOutbox($conn, $now, static function (string $url) use (
                $conn, $otherConn, $other, $originalUrl, $original, $replacement, $independent, $retryRejected, &$clock, &$deliveries
            ): bool {
                self::assertFalse($conn->inTransaction());
                self::assertSame($originalUrl, $url);
                $retryAt = self::n("SELECT GREATEST(transport_lease_until, next_attempt_at) FROM 202_notification_pending
                    WHERE conv_id=$original AND kind='reached'");
                self::assertGreaterThan($clock, $retryAt);
                $clock = $retryAt;
                self::assertSame(1, $other->sendDue(1, [$original])[$retryRejected ? 'retrying' : 'sent']);

                $ledger = new MysqlConversionLedger($otherConn);
                $ledger->clickTransaction(100, 1, static function () use ($ledger, $other, $original, $replacement): void {
                    $other->onReplaced(1, $original, $replacement);
                    $ledger->supersedeGoalRow($original, $replacement, SupersededReason::REPLAY);
                });
                self::assertSame(1, $other->sendDue(1, [$replacement])['sent']);
                self::assertSame(1, $other->sendDue(1, [$independent])['sent']);
                self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_conversion_logs
                    WHERE conv_id=$original AND deleted=0 AND superseded_by=$replacement"));
                self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_clicks WHERE click_id=100 AND user_id=1"));

                // The first transport reaches the destination after its retry and the correction.
                $deliveries[] = $url;

                return true;
            });
            $first->sendDue(1, [$original]);
            self::assertSame([
                $originalUrl,
                'https://network.test/update?kind=correction&tx=replacement',
                'https://network.test/reached?tx=independent',
                $originalUrl,
            ], $deliveries);
            // The late receipt settles the row even after the retry's refusal.
            self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_notification_pending
                WHERE conv_id=$original AND kind='reached' AND status='sent' AND last_error IS NULL
                AND attempts=2 AND sent_at IS NOT NULL"));
            $clock += 3600;
            self::assertSame(0, $other->sendDue(1, [$original])['sent']);
            self::assertCount(4, $deliveries);
            if ($retryRejected) {
                // A confirmed zero in the same clock second follows the actual
                // late receipt of the reached event.
                (new MysqlConversionRepository($otherConn))->softDelete($original, 1);
                self::assertSame(1, $other->sendDue(1, [$original])['sent']);
                self::assertSame('https://network.test/update?kind=retraction&tx=original', end($deliveries));
            }

            $preview = self::deletion()->preview(1, [100]);
            $expected = ['https://network.test/update?kind=retraction&tx=independent'];
            if (!$retryRejected) {
                array_unshift($expected, 'https://network.test/update?kind=retraction&tx=original');
            }
            self::assertSame(count($expected), $preview['totals']['postbacks_may_have_been_sent']);
            self::assertSame(1, self::deletion()->delete(1, [100])['clicks_deleted']);
            $deliveries = [];
            self::assertSame(count($expected), $other->sendDue(10)['sent']);
            self::assertEqualsCanonicalizing($expected, $deliveries);
        } finally {
            $otherDb->close();
        }
    }

    public function testAnAttemptFinishingAfterDeletionCannotRestoreItsRetry(): void
    {
        self::click(100, 7);
        $convId = (int) self::record(100, 'order')['convId'];
        self::fixture("INSERT INTO 202_notification_pending SET user_id = 1, conv_id = $convId, pixel_id = 88111,
            kind = 'reached', status = 'pending', url = 'https://network.test/reached', next_attempt_at = 1, created_at = 1");
        $worker = new NotificationOutbox(new Connection(self::$db), null, static function (string $url): bool {
            self::assertSame('https://network.test/reached', $url);
            self::assertSame(1, self::deletion()->delete(1, [100])['clicks_deleted']);

            return false;
        });
        self::assertSame(0, $worker->sendDue(1)['retrying']);
        self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_notification_pending
            WHERE conv_id = $convId AND kind = 'reached' AND status = 'cancelled' AND attempts = 1"));
        self::assertSame(0, $worker->sendDue(10)['retrying']);
    }

    public static function lateReceiptKinds(): iterable
    {
        yield 'reached' => [false];
        yield 'retraction of a deleted conversion' => [true];
    }

    /** @dataProvider lateReceiptKinds */
    public function testARefusedRetryFinishingAfterALateReceiptDoesNotSendAgain(bool $retraction): void
    {
        self::click(100, 7);
        $convId = (int) self::record(100, 'order')['convId'];
        $clock = time() + 300;
        $kind = $retraction ? 'retraction' : 'reached';
        $evidence = $retraction ? 'NULL' : "JSON_OBJECT('1', JSON_ARRAY('open', $clock - 60))";
        if ($retraction) {
            (new MysqlConversionRepository(new Connection(self::$db)))->softDelete($convId, 1);
        }
        // An earlier worker claimed attempt 1 and is still in transport past its lease.
        self::fixture("INSERT INTO 202_notification_pending SET user_id=1,conv_id=$convId,pixel_id=88112,
            kind='$kind',status='pending',url='https://network.test/$kind?tx=order',attempts=1,
            attempt_evidence=$evidence,
            transport_lease_until=$clock - 1,next_attempt_at=$clock - 1,created_at=$clock - 60");
        $id = self::n("SELECT notification_id FROM 202_notification_pending WHERE conv_id=$convId AND kind='$kind'");
        $times = static function () use (&$clock): int {
            return $clock;
        };
        $otherDb = new \mysqli();
        $this->connectRequestDb($otherDb);
        $sent = [];
        try {
            $earlier = new NotificationOutbox(new Connection($otherDb), $times, static fn (): bool => true);
            $finish = static function (string $method, mixed ...$args) use ($earlier): mixed {
                return (new \ReflectionMethod($earlier, $method))->invoke($earlier, ...$args);
            };
            $retry = new NotificationOutbox(new Connection(self::$db), $times, static function (string $url) use (
                $finish, $id, $convId, $retraction, &$sent
            ): PostbackResult {
                $sent[] = $url;
                // The earlier attempt returns success while this retry is in flight.
                self::assertSame(0, $finish('recordAcknowledgement', $id, 1, 1, true, !$retraction));
                $row = self::$db->query("SELECT n.*, cl.click_id FROM 202_notification_pending n
                    JOIN 202_conversion_logs cl ON cl.conv_id = n.conv_id WHERE n.notification_id = $id")->fetch_assoc();
                $finish('recordLateAcknowledgement', $row, 1, !$retraction);
                self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_notification_pending
                    WHERE notification_id=$id AND status='pending' AND sent_at IS NOT NULL"));

                return PostbackResult::failed('the retry payload was rejected', 422);
            });
            $retry->sendDue(1, [$convId]);
            self::assertCount(1, $sent);
            self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_notification_pending
                WHERE notification_id=$id AND status='sent' AND last_error IS NULL AND attempts=2"));
            $clock += 3600;
            $retry->sendDue(10);
            self::assertCount(1, $sent);
        } finally {
            $otherDb->close();
        }
    }

    public static function outstandingAnnouncementCases(): iterable
    {
        yield 'announcement returns within its transport lease' => [false];
        yield 'lost lease followed by late success' => [true];
    }

    /** @dataProvider outstandingAnnouncementCases */
    public function testRetractionSettlesAnOutstandingAnnouncement(bool $expireLease): void
    {
        self::click(100, 7);
        $convId = (int) self::record(100, 'order')['convId'];
        self::fixture("INSERT IGNORE INTO 202_ppc_accounts SET ppc_account_id=88110,user_id=1");
        self::fixture("INSERT IGNORE INTO 202_ppc_account_pixels SET pixel_id=88110,ppc_account_id=88110,
            pixel_type_id=4,pixel_code='https://network.test/reached?tx=order'");
        $clock = time() + 300;
        $conn = new Connection(self::$db);
        (new CorrectionUrls($conn))->saveForAccount(1, 88110, [
            88110 => 'https://network.test/update?kind=[[p202_notification]]&tx=[[transactionid]]',
        ], $clock);
        self::fixture("INSERT INTO 202_notification_pending SET user_id=1,conv_id=$convId,pixel_id=88110,
            kind='reached',status='pending',url='https://network.test/reached?tx=order',
            next_attempt_at=$clock,created_at=$clock");

        $other = new \mysqli((string) getenv('P202_TEST_DB_HOST'), (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) getenv('P202_TEST_DB_PASS'), (string) getenv('P202_TEST_DB_NAME'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
        $times = static function () use (&$clock): int {
            return $clock;
        };
        $values = [];
        try {
            $retractorConn = new Connection($other);
            $retractor = new NotificationOutbox($retractorConn, $times, static function (string $url) use ($retractorConn, &$values): bool {
                self::assertFalse($retractorConn->inTransaction());
                self::assertSame('https://network.test/update?kind=retraction&tx=order', $url);
                $values[] = 0;

                return true;
            });
            $announcer = new NotificationOutbox($conn, $times, static function (string $url) use (
                $conn, $convId, $retractor, $expireLease, &$clock, &$values
            ): bool {
                self::assertFalse($conn->inTransaction());
                self::assertSame('https://network.test/reached?tx=order', $url);
                $lease = self::n("SELECT transport_lease_until FROM 202_notification_pending WHERE conv_id=$convId AND kind='reached'");
                self::assertGreaterThan($clock, $lease);
                self::assertSame(1, self::deletion()->delete(1, [100])['clicks_deleted']);
                if ($expireLease) {
                    $clock = $lease;
                }
                self::assertSame($expireLease ? 1 : 0, $retractor->sendDue(10)['sent']);
                $values[] = 10;

                return true;
            });
            $announcer->sendDue(1);
            self::assertSame(1, $retractor->sendDue(10)['sent']);
            self::assertSame($expireLease ? [0, 10, 0] : [10, 0], $values);
            self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_notification_pending
                WHERE conv_id=$convId AND kind='reached' AND status='cancelled' AND attempts=1 AND transport_lease_until IS NULL"));
            self::assertSame($expireLease ? 2 : 1, self::n("SELECT COUNT(*) FROM 202_notification_pending
                WHERE conv_id=$convId AND kind='retraction' AND status='sent'"));
            self::assertSame(0, $retractor->sendDue(10)['sent']);
        } finally {
            $other->close();
        }
    }

    public static function expiredLeaseResults(): iterable
    {
        yield 'timeout after zero with slow clock' => ['timeout', -1];
        yield 'timeout after zero with fast clock' => ['timeout', 1];
        yield 'timeout after success and zero' => ['retry', -1];
        yield 'receipt arrives before overlapping zero' => ['overlap', -1];
        yield 'receipt arrives before zero with fast clock' => ['overlap', 1];
        yield 'accepted after zero' => ['success', -1];
    }

    /** @dataProvider expiredLeaseResults */
    public function testLateResultUsesReceiptOrderAcrossWorkers(string $mode, int $skew): void
    {
        $clock = time() + 300;
        $conn = new Connection(self::$db);
        [$conv] = self::queuedGoal($conn, $clock);
        self::enableCorrections($conn, $clock);
        $other = new \mysqli((string) getenv('P202_TEST_DB_HOST'), (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) getenv('P202_TEST_DB_PASS'), (string) getenv('P202_TEST_DB_NAME'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
        $time = static function () use (&$clock): int {
            return $clock;
        };
        $values = [];
        $announcement = new NotificationOutbox($conn, $time, static function () use (&$values, $mode): PostbackResult|bool {
            \Fiber::suspend();
            $values[] = 5;

            return in_array($mode, ['retry', 'timeout'], true) ? PostbackResult::failed('lost reply') : true;
        });
        $pause = $mode === 'overlap';
        $worker = new NotificationOutbox(new Connection($other), $time, static function (string $url) use (&$values, &$pause): bool {
            if ($pause) {
                $pause = false;
                \Fiber::suspend();
            }
            $values[] = str_contains($url, 'reached') ? 5 : 0;

            return true;
        });
        try {
            $first = new \Fiber(static fn () => $announcement->sendDue(1));
            $first->start();
            self::assertTrue($first->isSuspended());
            $clock = self::n("SELECT GREATEST(next_attempt_at, transport_lease_until) FROM 202_notification_pending WHERE conv_id=$conv AND kind='reached'");
            if ($mode === 'retry') {
                self::assertSame(1, $worker->sendDue(1)['sent']);
            }
            self::assertSame(1, self::deletion()->delete(1, [100])['clicks_deleted']);
            $zero = new \Fiber(static fn () => $worker->sendDue(1));
            $zero->start();
            self::assertSame($mode === 'overlap', $zero->isSuspended());
            $clock += $skew;
            $first->resume();
            if ($zero->isSuspended()) {
                $clock -= $skew;
                $zero->resume();
            }
            $clock += 1000;
            $worker->sendDue(10);
            $expected = match ($mode) {
                'overlap' => [5, 0],
                'retry' => [5, 0, 5, 0],
                default => [0, 5, 0],
            };
            self::assertSame($expected, $values);
            self::assertSame(0, $worker->sendDue(10)['sent']);
        } finally {
            $other->close();
        }
    }

    public function testLateAcknowledgementReplacesOnlyItsOwnChainsQueuedRetraction(): void
    {
        self::click(100, 7);
        $original = (int) self::record(100, 'original')['convId'];
        $replacement = (int) self::record(100, 'replacement')['convId'];
        $independent = (int) self::record(100, 'independent')['convId'];
        self::fixture("UPDATE 202_conversion_logs SET source='goal' WHERE conv_id IN ($original,$replacement,$independent)");
        self::fixture('INSERT IGNORE INTO 202_ppc_accounts SET ppc_account_id=88110,user_id=1');
        self::fixture("INSERT IGNORE INTO 202_ppc_account_pixels SET pixel_id=88110,ppc_account_id=88110,
            pixel_type_id=4,pixel_code='https://network.test/reached?tx=[[transactionid]]'");
        $conn = new Connection(self::$db);
        $clock = time() + 300;
        (new CorrectionUrls($conn))->saveForAccount(1, 88110, [
            88110 => 'https://network.test/update?kind=[[p202_notification]]&tx=[[transactionid]]',
        ], $clock);
        foreach (['original' => $original, 'replacement' => $replacement, 'independent' => $independent] as $tx => $id) {
            self::fixture("INSERT INTO 202_notification_pending SET user_id=1,conv_id=$id,pixel_id=88110,
                kind='reached',status='pending',url='https://network.test/reached?tx=$tx',next_attempt_at=$clock,created_at=$clock");
        }

        $other = new \mysqli((string) getenv('P202_TEST_DB_HOST'), (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) getenv('P202_TEST_DB_PASS'), (string) getenv('P202_TEST_DB_NAME'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
        $time = static function () use (&$clock): int {
            return $clock;
        };
        $calls = [];
        try {
            $secondConn = new Connection($other);
            $second = new NotificationOutbox($secondConn, $time, static function (string $url) use ($secondConn, &$calls): bool {
                self::assertFalse($secondConn->inTransaction());
                $calls[] = $url;

                return true;
            });
            $originalAttempts = 0;
            $first = new NotificationOutbox($conn, $time, static function (string $url) use (
                $conn, $second, $replacement, $independent, &$clock, &$calls, &$originalAttempts
            ): bool {
                self::assertFalse($conn->inTransaction());
                self::assertSame('https://network.test/reached?tx=original', $url);
                if (++$originalAttempts === 1) {
                    return false;
                }

                $clock++;
                self::assertSame(1, $second->sendDue(1, [$replacement])['sent']);
                self::assertSame('https://network.test/update?kind=correction&tx=replacement', end($calls));
                $clock++;
                self::assertSame(1, self::deletion()->delete(1, [100])['clicks_deleted']);
                self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_notification_pending
                    WHERE conv_id=$replacement AND kind='retraction' AND status='pending'"));
                self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_notification_pending
                    WHERE conv_id=$independent AND kind='retraction' AND status='pending'"));
                self::assertSame(0, $second->sendDue(10)['sent']);
                $clock++;
                $calls[] = $url;

                return true;
            });

            self::assertSame(1, $first->sendDue(1, [$original])['retrying']);
            self::assertSame(1, $second->sendDue(1, [$independent])['sent']);
            $ledger = new MysqlConversionLedger($conn);
            $ledger->clickTransaction(100, 1, function () use ($first, $ledger, $original, $replacement): void {
                $first->onReplaced(1, $original, $replacement);
                $ledger->supersedeGoalRow($original, $replacement, SupersededReason::REPLAY);
            });
            $clock += NotificationOutbox::backoff(1);
            $first->sendDue(1, [$original]);
            self::assertSame('https://network.test/reached?tx=original', end($calls));
            self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_notification_pending
                WHERE conv_id=$replacement AND kind='retraction' AND status='cancelled'"));
            $calls = [];
            self::assertSame(2, $second->sendDue(10)['sent']);
            self::assertEqualsCanonicalizing([
                'https://network.test/update?kind=retraction&tx=original',
                'https://network.test/update?kind=retraction&tx=independent',
            ], $calls);
            self::assertSame(0, $second->sendDue(10)['sent']);
        } finally {
            $other->close();
        }
    }

    public function testTheWorkerSkipsAnOldPendingRowOnADeletedConversion(): void
    {
        self::click(100, 7);
        $convId = (int) self::record(100, 'order')['convId'];
        $conn = new Connection(self::$db);
        (new MysqlConversionRepository($conn))->softDelete($convId, 1);
        // A leftover from an older outbox implementation.
        self::fixture("INSERT INTO 202_notification_pending SET user_id = 1, conv_id = $convId, pixel_id = 88112,
            kind = 'reached', status = 'pending', attempts = 1, url = 'https://network.test/reached', next_attempt_at = 1, created_at = 1");
        $worker = new NotificationOutbox($conn, null, static fn (string $url) => self::fail('Sent a deleted conversion: ' . $url));
        self::assertSame(['sent' => 0, 'failed' => 0, 'retrying' => 0, 'withheld' => 0], $worker->sendDue(10));
        self::assertSame(1, self::n("SELECT attempts FROM 202_notification_pending WHERE conv_id = $convId"));
    }

    public function testPreviewUsesTheCurrentRouteForVisitsInTheSameSecond(): void
    {
        self::click(100, 7);
        self::fixture('INSERT INTO 202_clicks SET click_id = 100, user_id = 1, aff_campaign_id = 8,'
            . ' click_payout = 10, click_cpc = 0, click_time = ' . self::T . ', rotator_id = 20, rule_id = 21');
        self::fixture('INSERT INTO 202_clicks_rotator SET click_id = 100, rotator_id = 20, rule_redirect_id = 21');

        $preview = self::deletion()->preview(1, [100]);
        self::assertSame(8, $preview['clicks'][0]['aff_campaign_id']);
        self::assertSame(2, $preview['clicks'][0]['visits']);
    }

    public function testAnotherAccountsClickIsNeverDeletedAndAClickWithAnInstallIsRefusedWhole(): void
    {
        self::click(200, 9, 2);
        self::assertSame([], self::deletion()->owned(1, [200]));
        $done = self::deletion()->delete(1, [200]);
        self::assertSame(1, $done['already_gone'], 'the lock reads another account\'s click as gone');
        self::assertNotSame([], self::rowsOf(200));

        self::click(100, 7);
        self::record(100, 'A');
        self::fixture("INSERT INTO 202_app_installs SET user_id = 1, click_id = 100, install_uuid = 'i1'");
        $before = self::rowsOf(100);
        try {
            self::deletion()->delete(1, [100]);
            self::fail('a click an install names was deleted');
        } catch (ClickDeletionRefused $e) {
            self::assertSame([100 => 1], $e->installsByClick);
        }
        self::assertSame($before, self::rowsOf(100), 'nothing of the click was deleted');
        self::assertSame(1, self::n('SELECT COUNT(*) FROM 202_conversion_logs WHERE click_id = 100 AND deleted = 0'));
    }

    public function testTheEndpointRefusesAnEqualCountWithDifferentClicks(): void
    {
        self::click(100, 7);
        self::click(101, 8);
        self::click(102, 7);
        $api = new ClicksController(self::$db, 1);
        $filter = ['time_from' => (string) (self::T - 100), 'time_to' => (string) (self::T + 1000), 'aff_campaign_id' => 7];
        $preview = $api->delete(['filter' => $filter], true)['data'];
        self::assertSame([100, 102], array_column($preview['clicks'], 'click_id'));

        self::fixture('UPDATE 202_clicks SET aff_campaign_id = 8 WHERE user_id = 1 AND click_id = 100');
        self::fixture('UPDATE 202_clicks SET aff_campaign_id = 7 WHERE user_id = 1 AND click_id = 101');
        try {
            $api->delete([
                'filter' => $filter,
                'expect_clicks' => $preview['matching'],
                'through_click_id' => $preview['through_click_id'],
                'selection_hash' => $preview['selection_hash'],
            ], false);
            self::fail('a different selection with the same count was deleted');
        } catch (ConflictException $e) {
            self::assertSame(['expect_clicks' => 2, 'matching' => 2, 'through_click_id' => 102], $e->getDetails());
        }
        foreach ([100, 101, 102] as $clickId) {
            self::assertNotSame([], self::rowsOf($clickId));
        }
    }

    public function testExplicitIdsRefuseAHugeDecimalWithoutClippingIt(): void
    {
        self::click(100, 7);
        $api = new ClicksController(self::$db, 1);
        $preview = $api->delete(['click_ids' => ['100']], true)['data'];
        self::assertSame([100], array_column($preview['clicks'], 'click_id'));
        try {
            $api->delete(['click_ids' => [str_repeat('9', strlen((string) PHP_INT_MAX))]], true);
            self::fail('an out-of-range ID was accepted');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('click_ids.0', $e->getFieldErrors());
        }
    }

    public function testExplicitPreviewRefusesAClickThatDisappearsAfterPrecheck(): void
    {
        self::click(100, 7);
        $requestDb = new class extends \mysqli {
            public ?\Closure $beforeLockedPreview = null;

            public function prepare(string $query): \mysqli_stmt|false
            {
                if ($this->beforeLockedPreview !== null && str_contains($query, 'SELECT click_id, user_id FROM 202_clicks')
                    && str_ends_with($query, 'LOCK IN SHARE MODE')) {
                    ($this->beforeLockedPreview)();
                    $this->beforeLockedPreview = null;
                }

                return parent::prepare($query);
            }
        };
        $this->connectRequestDb($requestDb);
        $requestDb->beforeLockedPreview = static fn () => self::fixture('DELETE FROM 202_clicks WHERE click_id = 100 AND user_id = 1');
        try {
            (new ClicksController($requestDb, 1))->delete(['click_ids' => [100]], true);
            self::fail('an explicit preview silently omitted a selected ID');
        } catch (ConflictException $e) {
            self::assertStringContainsString('changed while it was being previewed', $e->getMessage());
        } finally {
            $requestDb->close();
        }
    }

    /** @return iterable<string, array{int}> */
    public static function mixedOwnerOrders(): iterable
    {
        yield 'requesting account first' => [self::T + 10];
        yield 'requesting account latest' => [self::T - 10];
    }

    /** @dataProvider mixedOwnerOrders */
    public function testMixedOwnerVisitsAreRefusedBeforePreviewCountsOrDelete(int $otherVisitTime): void
    {
        self::click(100, 7);
        self::fixture("INSERT INTO 202_clicks SET click_id = 100, user_id = 2, aff_campaign_id = 9,
            click_payout = 10, click_cpc = 0, click_lead = 0, click_time = $otherVisitTime");
        LatestVisit::refresh(new Connection(self::$db), 100);
        $api = new ClicksController(self::$db, 1);
        $filter = ['time_from' => self::T - 20, 'time_to' => self::T + 20, 'aff_campaign_id' => 7];

        foreach ([['click_ids' => [100]], ['filter' => $filter]] as $payload) {
            try {
                $api->delete($payload, true);
                self::fail('mixed-owner visits cannot be previewed');
            } catch (ConflictException $e) {
                self::assertSame(['click_ids' => [100]], $e->getDetails());
            }
        }
        try {
            self::deletion()->delete(1, [100]);
            self::fail('the locked delete must refuse mixed-owner visits');
        } catch (ClickDeletionConflict $e) {
            self::assertSame([100], $e->clickIds);
        }
        self::assertSame(1, self::n('SELECT COUNT(*) FROM 202_clicks WHERE click_id = 100 AND user_id = 1'));
        self::assertSame(1, self::n('SELECT COUNT(*) FROM 202_clicks WHERE click_id = 100 AND user_id = 2'));
    }

    public function testFilterDriftBeforeAnyCommitLeavesTheClickUntouched(): void
    {
        self::click(100, 7);
        $before = self::rowsOf(100);
        $conn = new Connection(self::$db);
        try {
            self::deletion()->delete(1, [100], static function (int $clickId) use ($conn): bool {
                self::assertSame(100, $clickId);
                self::assertTrue($conn->inTransaction());

                return false;
            });
            self::fail('a click that no longer satisfies its filter was deleted');
        } catch (ClickDeletionConflict $e) {
            self::assertSame([100], $e->clickIds);
        }
        self::assertSame($before, self::rowsOf(100));
    }

    /** @return iterable<string, array{string}> */
    public static function driftingFilters(): iterable
    {
        yield 'lead predicate changes' => ['click_lead = 1'];
        yield 'visit leaves the date window' => ['click_time = ' . (self::T + 1000)];
    }

    /** @dataProvider driftingFilters */
    public function testFilterDriftDuringDeletionPreservesTheOriginalUnprocessedSuffix(string $change): void
    {
        foreach ([100, 102, 103] as $id) {
            self::click($id, 7);
        }
        $api = new ClicksController(self::$db, 1);
        $filter = ['time_from' => self::T - 10, 'time_to' => self::T + 10, 'click_lead' => 0];
        $preview = $api->delete(['filter' => $filter], true)['data'];
        self::assertSame([100, 102, 103], array_column($preview['clicks'], 'click_id'));
        $payload = ['filter' => $filter, 'expect_clicks' => $preview['matching'],
            'through_click_id' => $preview['through_click_id'], 'selection_hash' => $preview['selection_hash']];
        self::fixture("CREATE TRIGGER scratch_test_click_filter_drift AFTER DELETE ON 202_clicks_spy FOR EACH ROW
            BEGIN IF OLD.click_id = 100 THEN UPDATE 202_clicks SET $change WHERE click_id = 102 AND user_id = 1; END IF; END");
        try {
            $api->delete($payload, false);
            self::fail('a click left the confirmed selection during this batch');
        } catch (WriteCommittedException $e) {
            self::assertInstanceOf(ClickDeletionConflict::class, $e->getPrevious()?->getPrevious());
            self::assertSame(['clicks_deleted' => 1, 'remaining_click_ids' => ['102', '103']], $e->getDetails());
        } finally {
            self::fixture('DROP TRIGGER scratch_test_click_filter_drift');
        }
        self::assertSame([], self::rowsOf(100));
        self::assertNotSame([], self::rowsOf(102));
        self::assertNotSame([], self::rowsOf(103));
    }

    /** @return iterable<string, array{int, int}> */
    public static function publisherDriftPositions(): iterable
    {
        yield 'before any commit' => [1, 100];
        yield 'after a committed prefix' => [2, 102];
    }

    /** @dataProvider publisherDriftPositions */
    public function testPublisherFilterUsesCurrentCreditForMixedSelection(int $at, int $driftId): void
    {
        foreach ([100, 102, 103] as $id) {
            self::click($id, 7);
        }
        $credited = $at === 1 ? 102 : 100;
        self::fixture("INSERT INTO 202_clicks_publisher (click_id, publisher_user_id) VALUES ($credited, 7)");
        $requestDb = new class extends \mysqli {
            public ?\Closure $lateCredit = null;
            public int $rechecksBeforeCredit = 0;

            public function prepare(string $query): \mysqli_stmt|false
            {
                if ($this->lateCredit !== null && str_starts_with($query, 'SELECT 1 FROM 202_clicks c ')
                    && str_ends_with($query, 'LIMIT 1 LOCK IN SHARE MODE') && --$this->rechecksBeforeCredit === 0
                ) {
                    ($this->lateCredit)();
                    $this->lateCredit = null;
                }

                return parent::prepare($query);
            }
        };
        $this->connectRequestDb($requestDb);
        $requestDb->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $requestDb->rechecksBeforeCredit = $at;
        // A second scratch connection delivers a late legacy credit after
        // the deletion transaction's first snapshot read. New writers take
        // the click lock, so this fixture exercises compatibility with a
        // writer that started under the previous code during an upgrade.
        $requestDb->lateCredit = static fn () => self::fixture(
            "INSERT INTO 202_clicks_publisher (click_id, publisher_user_id) VALUES ($driftId, 8)"
        );
        $api = new ClicksController($requestDb, 1);
        $filter = ['time_from' => self::T - 10, 'time_to' => self::T + 10, 'publisher_id' => 'none,7'];
        try {
            $preview = $api->delete(['filter' => $filter], true)['data'];
            self::assertSame([100, 102, 103], array_column($preview['clicks'], 'click_id'));
            $api->delete(['filter' => $filter, 'expect_clicks' => $preview['matching'],
                'through_click_id' => $preview['through_click_id'], 'selection_hash' => $preview['selection_hash']], false);
            self::fail('a click with changed publisher credit was deleted');
        } catch (ConflictException $e) {
            self::assertSame(1, $at);
            self::assertSame(['click_ids' => [$driftId]], $e->getDetails());
        } catch (WriteCommittedException $e) {
            self::assertSame(2, $at);
            self::assertInstanceOf(ClickDeletionConflict::class, $e->getPrevious()?->getPrevious());
            self::assertSame(['clicks_deleted' => 1, 'remaining_click_ids' => ['102', '103']], $e->getDetails());
        } finally {
            $requestDb->close();
        }
        self::assertSame(1, self::n("SELECT COUNT(*) FROM 202_clicks_publisher WHERE click_id = $driftId AND publisher_user_id = 8"));
        self::assertSame($at === 1 ? 3 : 2, self::n('SELECT COUNT(*) FROM 202_clicks WHERE user_id = 1'));
        self::assertSame(1, self::n('SELECT COUNT(*) FROM 202_clicks WHERE click_id = 103'));
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function committedClickMetadataCases(): iterable
    {
        yield 'deleted first visit' => [false, false];
        yield 'surviving first visit' => [false, true];
        yield 'deleted re-click' => [true, false];
        yield 'surviving re-click' => [true, true];
    }

    /** @dataProvider committedClickMetadataCases */
    public function testCommittedClickMetadataFollowsTheLifetimeOfItsClick(bool $reclick, bool $survives): void
    {
        $requestDb = new class extends \mysqli {
            public ?\Closure $afterClickCommit = null;

            public function commit(int $flags = 0, ?string $name = null): bool
            {
                $committed = parent::commit($flags, $name);
                if ($committed && $this->afterClickCommit !== null) {
                    $after = $this->afterClickCommit;
                    $this->afterClickCommit = null;
                    $after();
                }

                return $committed;
            }
        };
        $this->connectRequestDb($requestDb);
        $requestDb->query('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $initial = new ClickRecord(
            clickId: 100,
            userId: 1,
            clickTime: self::T,
            affCampaignId: 7,
            clickIdPublic: '100',
            clickFiltered: 1,
            clickFilterReason: 'repeat_visit',
            publisherUserId: 7,
            recordsCampaignRows: !$reclick,
            clickOut: $reclick ? 1 : 0,
            rotator: $reclick ? new RotatorRoute(7, 8, 9) : null,
            identity: $reclick ? null : ClickIdentity::fromRequest([], ['p202vid' => str_repeat('a', 32)], true),
            requestFlags: RequestHeaderFlags::fromServer([], RequestHeaderFlags::ENTRY_DIRECT_LINK, true),
            agent: new ClickAgent(10, true)
        );
        $repo = new MysqlClickRepository(new Connection($requestDb));
        try {
            if ($reclick) {
                $repo->recordClick($initial);
            }
            if (!$survives) {
                $requestDb->afterClickCommit = static function (): void {
                    $result = self::deletion()->delete(1, [100]);
                    self::assertSame(1, $result['clicks_deleted']);
                };
            }
            if ($reclick) {
                $repo->recordReClick(new ClickRecord(
                    clickId: 100,
                    userId: 1,
                    clickTime: self::T + 10,
                    affCampaignId: 7,
                    clickIdPublic: '100',
                    recordsCampaignRows: false,
                    clickOut: 1,
                    rotator: new RotatorRoute(7, 8, 9),
                    identity: ClickIdentity::fromRequest([], ['p202vid' => str_repeat('a', 32)], true),
                    requestFlags: RequestHeaderFlags::fromServer([], RequestHeaderFlags::ENTRY_REDIRECTOR, true),
                    agent: new ClickAgent(40)
                ), static fn (): int => 0);
            } else {
                $repo->recordClick($initial);
            }
            // The same post-commit call used by the direct-link handler after its rollup.
            $repo->recordDirectLinkCpaTracker(1, 100, 300);
        } finally {
            $requestDb->close();
        }
        $tables = [
            '202_clicks_publisher', '202_clicks_filter_reason', '202_click_request_flags', '202_click_agents',
            '202_clicks_visitor', '202_identity_observations',
        ];
        foreach ($tables as $table) {
            self::assertSame($survives ? 1 : 0, self::n("SELECT COUNT(*) FROM $table WHERE click_id = 100"), $table);
        }
        self::assertSame($survives ? 1 : 0,
            self::n('SELECT COUNT(*) FROM 202_cpa_trackers WHERE click_id = 100 AND tracker_id_public = 300'));
        if ($survives) {
            self::assertSame(RequestHeaderFlags::ENTRY_DIRECT_LINK,
                self::n('SELECT entry FROM 202_click_request_flags WHERE click_id = 100'));
            self::assertSame(1, self::n(
                'SELECT COUNT(*) FROM 202_click_agents WHERE click_id = 100 AND agent_id = 10 AND proof = 2'
            ));
            self::assertSame(self::T + ($reclick ? 10 : 0),
                self::n('SELECT observed_at FROM 202_identity_observations WHERE click_id = 100'));
        }
    }

    /** An edge's batch: what is written once its clicks are committed. */
    public function testABatchsLateRowsFollowTheLifetimeOfEachClick(): void
    {
        $click = static fn (int $id): ClickRecord => new ClickRecord(
            clickId: $id,
            userId: 1,
            clickTime: self::T,
            affCampaignId: 7,
            clickIdPublic: (string) $id,
            publisherUserId: 7,
            recordsCampaignRows: true,
            identity: ClickIdentity::fromRequest([], ['p202vid' => str_repeat('a', 32)], true),
            requestFlags: RequestHeaderFlags::fromServer([], RequestHeaderFlags::ENTRY_DIRECT_LINK, true)
        );
        $clicks = [$click(101), $click(100)];
        $conn = new Connection(self::$db);
        $repo = new MysqlClickRepository($conn);
        $conn->transaction(static fn () => $repo->recordClicksInTransaction($clicks));
        self::assertSame(1, self::deletion()->delete(1, [100])['clicks_deleted']);
        $repo->finishClicks($clicks);
        foreach (['202_clicks_publisher', '202_click_request_flags', '202_clicks_visitor', '202_identity_observations'] as $table) {
            self::assertSame(0, self::n("SELECT COUNT(*) FROM $table WHERE click_id = 100"), $table);
            self::assertSame(1, self::n("SELECT COUNT(*) FROM $table WHERE click_id = 101"), $table);
        }
    }

    private function connectRequestDb(\mysqli $db): void
    {
        $db->real_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
    }

    /** @return iterable<string, array{bool}> */
    public static function deletionModes(): iterable
    {
        yield 'explicit ids' => [false];
        yield 'previewed filter' => [true];
    }

    /** @dataProvider deletionModes */
    public function testPartialDeletionReturnsOnlyTheRemainingOriginalIDs(bool $byFilter): void
    {
        self::click(100, 7);
        self::click(102, 7);
        $api = new ClicksController(self::$db, 1);
        $payload = ['click_ids' => [100, 102]];
        if ($byFilter) {
            $filter = ['time_from' => self::T - 10, 'time_to' => self::T + 10, 'aff_campaign_id' => 7];
            $preview = $api->delete(['filter' => $filter], true)['data'];
            $payload = ['filter' => $filter, 'expect_clicks' => $preview['matching'],
                'through_click_id' => $preview['through_click_id'], 'selection_hash' => $preview['selection_hash']];
        }
        self::click(104, 7);
        $remaining = [];

        self::fixture("CREATE TRIGGER scratch_test_stop_second_click BEFORE DELETE ON 202_clicks FOR EACH ROW
            BEGIN IF OLD.click_id = 102 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'scratch fixture interruption'; END IF; END");
        try {
            $api->delete($payload, false);
            self::fail('the second fixture click should stop this batch');
        } catch (WriteCommittedException $e) {
            self::assertStringContainsString('Preview again using only the remaining click IDs', $e->getMessage());
            self::assertSame(['clicks_deleted' => 1, 'remaining_click_ids' => ['102']], $e->getDetails());
            $remaining = $e->getDetails()['remaining_click_ids'];
        } finally {
            self::fixture('DROP TRIGGER scratch_test_stop_second_click');
        }
        self::assertSame([], self::rowsOf(100));
        self::assertNotSame([], self::rowsOf(102));

        try {
            $api->delete(['click_ids' => [100, 102]], false);
            self::fail('the controller rejects retries that include the already-deleted click');
        } catch (ValidationException $e) {
            self::assertStringContainsString('100', $e->getFieldErrors()['click_ids']);
        }
        self::assertNotSame([], self::rowsOf(102));
        $retry = $api->delete(['click_ids' => $remaining], true)['data'];
        self::assertSame([102], array_column($retry['clicks'], 'click_id'));
        $done = $api->delete(['click_ids' => $remaining], false)['data'];
        self::assertSame(1, $done['deleted']['clicks_deleted']);
        self::assertSame([], self::rowsOf(102));
        self::assertNotSame([], self::rowsOf(104), 'the later matching click was never confirmed');
    }

    public function testDeletionPreviewRequiresAnEffectiveChoice(): void
    {
        self::click(100, 7);
        self::click(101, 8);
        self::fixture('UPDATE 202_clicks SET click_filtered = 1, landing_page_id = 2 WHERE click_id = 101');
        $api = new ClicksController(self::$db, 1);
        $window = ['time_from' => self::T - 100, 'time_to' => self::T + 1000];
        $preview = static fn(array $filter): array =>
            array_column($api->delete(['filter' => $window + $filter], true)['data']['clicks'], 'click_id');
        foreach ([
            ['method_of_promotion' => 'directlink,landingpage'],
            ['show' => 'filtered,real'],
            ['show' => 'leads,real,filtered', 'method_of_promotion' => 'landingpage,directlink'],
        ] as $choices) {
            try {
                $preview($choices);
                self::fail('Selecting every category must still require a filter.');
            } catch (ValidationException $e) {
                self::assertStringContainsString('at least one filter', $e->getFieldErrors()['filter']);
            }
            self::assertSame([100], $preview($choices + ['aff_campaign_id' => 7]));
        }
        self::assertSame([100], $preview(['method_of_promotion' => 'directlink']));
        self::assertSame([101], $preview(['method_of_promotion' => 'landingpage']));
        self::assertSame([100], $preview(['show' => 'real']));
        self::assertSame([101], $preview(['show' => 'filtered']));
    }

    public function testTheEndpointPreviewsThenDeletesAFilterOnlyWhileItStillSelectsTheSameClicks(): void
    {
        self::click(100, 7, 1, self::T, 1);
        self::click(101, 7, 1, self::T + 10, 1);
        self::click(102, 7, 1, self::T + 20, 2);
        self::click(103, 8, 1, self::T + 30, 1);  // another campaign
        self::click(200, 9, 2, self::T, 1);       // another account
        $api = new ClicksController(self::$db, 1);
        $window = ['time_from' => (string) (self::T - 100), 'time_to' => (string) (self::T + 1000)];

        foreach ([
            'no window' => [['aff_campaign_id' => 7], 'needs a window'],
            'only a lower bound' => [['aff_campaign_id' => 7, 'time_from' => $window['time_from']], 'with both bounds'],
            'only an upper bound' => [['aff_campaign_id' => 7, 'time_to' => $window['time_to']], 'with both bounds'],
            'all time' => [['aff_campaign_id' => 7, 'period' => 'alltime'], 'with both bounds'],
            'only a window' => [$window, 'at least one filter besides the window'],
            'paging' => [$window + ['aff_campaign_id' => 7, 'limit' => 5], 'filter.limit'],
        ] as $case => [$filter, $said]) {
            try {
                $api->delete(['filter' => $filter], true);
                self::fail("$case: accepted");
            } catch (ValidationException $e) {
                self::assertStringContainsString($said, json_encode($e->getFieldErrors()), $case);
            }
        }

        $check = $api->delete(['filter' => $window + ['aff_campaign_id' => 7]], true)['data'];
        self::assertTrue($check['dry_run']);
        self::assertSame(3, $check['matching']);
        self::assertSame(102, $check['through_click_id']);
        self::assertSame([100, 101, 102], array_column($check['clicks'], 'click_id'));

        // One taken out of the selection after the check: the count moved.
        $moved = $check;
        self::fixture('UPDATE 202_clicks SET aff_campaign_id = 8 WHERE click_id = 101');
        try {
            $api->delete(['filter' => $window + ['aff_campaign_id' => 7], 'expect_clicks' => $moved['matching'], 'through_click_id' => $moved['through_click_id'], 'selection_hash' => $moved['selection_hash']], false);
            self::fail('a moved selection was deleted');
        } catch (ConflictException $e) {
            self::assertSame(['expect_clicks' => 3, 'matching' => 2, 'through_click_id' => 102], $e->getDetails());
        }
        self::assertNotSame([], self::rowsOf(100), 'nothing was deleted');

        try {
            $api->delete(['filter' => $window + ['aff_campaign_id' => 7]], false);
            self::fail('a filter delete without the check\'s figures was accepted');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('expect_clicks', $e->getFieldErrors());
        }

        $current = $api->delete(['filter' => $window + ['aff_campaign_id' => 7]], true)['data'];
        try {
            $api->delete([
                'filter' => $window + ['aff_campaign_id' => 7],
                'expect_clicks' => $current['matching'],
                'through_click_id' => $current['through_click_id'],
            ], false);
            self::fail('the count and bound alone confirmed a filter delete');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('selection_hash', $e->getFieldErrors());
        }

        // A matching click recorded after this preview is not taken.
        self::click(104, 7, 1, self::T + 40, 1);
        $done = $api->delete([
            'filter' => $window + ['aff_campaign_id' => 7],
            'expect_clicks' => $current['matching'],
            'through_click_id' => $current['through_click_id'],
            'selection_hash' => $current['selection_hash'],
        ], false)['data'];
        self::assertFalse($done['dry_run']);
        self::assertSame(2, $done['deleted']['clicks_deleted']);
        self::assertSame([], self::rowsOf(100));
        self::assertSame([], self::rowsOf(102));
        foreach ([101, 103, 104, 200] as $kept) {
            self::assertNotSame([], self::rowsOf($kept), "click $kept stays");
        }

        // By id: another account's id is refused, naming it, and nothing goes.
        try {
            $api->delete(['click_ids' => [103, 200]], false);
            self::fail('another account\'s click id was accepted');
        } catch (ValidationException $e) {
            self::assertStringContainsString('200', $e->getFieldErrors()['click_ids']);
        }
        self::assertNotSame([], self::rowsOf(103));
        foreach ([
            [['click_ids' => [103, 103]], 'listed twice'],
            [['click_ids' => []], 'must be a list'],
            [['click_ids' => [103], 'filter' => $window], 'not both'],
            [['click_ids' => [103], 'expect_clicks' => 1], 'goes with filter'],
            [['click_ids' => [103], 'dry_run' => 1], 'query string'],
            [[], 'is required'],
        ] as [$body, $said]) {
            try {
                $api->delete($body, false);
                self::fail('accepted ' . json_encode($body));
            } catch (ValidationException $e) {
                self::assertStringContainsString($said, json_encode($e->getFieldErrors()), json_encode($body));
            }
        }
        $byId = $api->delete(['click_ids' => [103]], false)['data'];
        self::assertSame(1, $byId['deleted']['clicks_deleted']);
        self::assertSame([], self::rowsOf(103));
    }

    public static function rejectedCorrectionTimings(): iterable
    {
        yield 'rejected before deletion' => [false, null, false, 'original'];
        yield 'rejected after deletion cancels the claim' => [true, null, false, 'original'];
        yield 'first lookup failed before deletion and the retry was never attempted' => [false, 'lookup', false, 'original', false];
        yield 'rejected after an earlier lookup failure' => [false, 'lookup', false, 'original'];
        yield 'curl setup failed before deletion and the retry was never attempted' => [false, 'setup', false, 'original', false];
        yield 'rejected after an earlier curl setup failure' => [false, 'setup', false, 'original'];
        yield 'rejected after an earlier uncertain send' => [false, 'timeout', false, 'replacement'];
        yield 'rejected after a retraction drained at lease expiry' => [true, null, true, 'original'];
    }

    /** @dataProvider rejectedCorrectionTimings */
    public function testARejectedCorrectionPreservesEarlierDeliveryEvidence(
        bool $deleteDuringSend,
        ?string $firstFailure,
        bool $expireBeforeRejection,
        string $target,
        bool $retryCorrection = true
    ): void {
        $conn = new Connection(self::$db);
        $clock = time() + 300;
        [$original, $independent, $replacement] = self::seedClickRetractionTransactions($conn, $clock, true);
        $otherDb = new \mysqli();
        $this->connectRequestDb($otherDb);
        try {
            $otherConn = new Connection($otherDb);
            $deletion = new ClickDeletion($otherConn, new MysqlConversionRepository($otherConn), new ClickRetention($otherConn));
            $calls = [];
            $now = static function () use (&$clock): int {
                return $clock;
            };
            $retractor = new NotificationOutbox($otherConn, $now, static function (string $url) use (&$calls, $otherConn): bool {
                self::assertFalse($otherConn->inTransaction());
                $calls[] = $url;

                return true;
            });
            $correctionAttempts = 0;
            $lookupFailure = new PostbackSender(
                new WebhookGuard(static fn (string $host): array => [], ''),
                static fn (array $options): array => throw new \LogicException('A failed lookup must stop before transport'),
            );
            $setupFailure = new PostbackSender(
                new WebhookGuard(static fn (string $host): array => ['93.184.216.34'], ''),
                static fn (array $options): array => PostbackSender::curlTransport([CURLOPT_CONNECTTIMEOUT => -1]),
            );
            $worker = new NotificationOutbox($conn, $now, static function (string $url) use (
                &$calls, &$clock, &$correctionAttempts, $conn, $deletion, $deleteDuringSend, $firstFailure,
                $lookupFailure, $setupFailure,
                $expireBeforeRejection, $replacement, $retractor
            ): bool|PostbackResult {
                self::assertFalse($conn->inTransaction());
                $calls[] = $url;
                if ($url === 'https://network.test/update?kind=correction&tx=replacement') {
                    if (++$correctionAttempts === 1 && $firstFailure !== null) {
                        return match ($firstFailure) {
                            'lookup' => $lookupFailure->send($url),
                            'setup' => $setupFailure->send($url),
                            default => false,
                        };
                    }
                    if ($deleteDuringSend) {
                        self::assertSame(1, $deletion->delete(1, [100])['clicks_deleted']);
                    }
                    if ($expireBeforeRejection) {
                        $clock = self::n("SELECT transport_lease_until FROM 202_notification_pending
                            WHERE conv_id=$replacement AND kind='correction'");
                        self::assertSame(1, $retractor->sendDue(1, [$replacement])['sent']);
                    }

                    return PostbackResult::failed('the fixture rejected the correction', 422);
                }

                return true;
            });
            self::assertSame(1, $worker->sendDue(10, [$original])['sent']);
            self::assertSame(1, $worker->sendDue(10, [$independent])['sent']);
            ++$clock;
            $ledger = new MysqlConversionLedger($conn);
            $ledger->clickTransaction(100, 1, static function () use ($ledger, $worker, $original, $replacement): void {
                $worker->onReplaced(1, $original, $replacement);
                $ledger->supersedeGoalRow($original, $replacement, SupersededReason::REPLAY);
            });
            if ($firstFailure !== null) {
                self::assertSame(1, $worker->sendDue(1, [$replacement])['retrying']);
                if ($retryCorrection) {
                    $clock += NotificationOutbox::backoff(1);
                }
            }
            if ($retryCorrection) {
                $worker->sendDue(1, [$replacement]);
            }
            $expected = [
                'https://network.test/reached?tx=original',
                'https://network.test/reached?tx=independent',
                'https://network.test/update?kind=correction&tx=replacement',
            ];
            if ($firstFailure !== null && $retryCorrection) {
                $expected[] = 'https://network.test/update?kind=correction&tx=replacement';
            }
            if ($expireBeforeRejection) {
                $expected[] = 'https://network.test/update?kind=retraction&tx=replacement';
            }
            self::assertSame($expected, $calls);
            if (!$deleteDuringSend) {
                self::assertSame(1, $deletion->delete(1, [100])['clicks_deleted']);
            }

            $clock += NotificationOutbox::backoff(1) + 1;
            $calls = [];
            $worker->sendDue(10);
            self::assertEqualsCanonicalizing([
                'https://network.test/update?kind=retraction&tx=' . $target,
                'https://network.test/update?kind=retraction&tx=independent',
            ], $calls);
            $clock += NotificationOutbox::backoff(2) + 1;
            $calls = [];
            self::assertSame(0, $worker->sendDue(10)['sent']);
            self::assertSame([], $calls);
        } finally {
            $otherDb->close();
        }
    }

    public function testAConfirmedRetractionCoversAnEarlierAttemptedPendingAnnouncementAtClickDeletion(): void
    {
        $conn = new Connection(self::$db);
        $clock = time() + 300;
        [$original, $independent] = self::seedClickRetractionTransactions($conn, $clock, false);
        $calls = [];
        $worker = new NotificationOutbox($conn, static function () use (&$clock): int {
            return $clock;
        }, static function (string $url) use (&$calls, $conn): bool {
            self::assertFalse($conn->inTransaction());
            $calls[] = $url;

            return $url !== 'https://network.test/reached?tx=original';
        });
        self::assertSame(1, $worker->sendDue(10, [$original])['retrying']);
        self::assertSame(1, $worker->sendDue(10, [$independent])['sent']);
        (new MysqlConversionRepository($conn))->softDelete($original, 1);
        ++$clock;
        self::assertSame(1, $worker->sendDue(10, [$original])['sent']);
        self::assertSame([
            'https://network.test/reached?tx=original',
            'https://network.test/reached?tx=independent',
            'https://network.test/update?kind=retraction&tx=original',
        ], $calls);

        self::assertSame(1, self::deletion()->delete(1, [100])['clicks_deleted']);
        $clock += NotificationOutbox::backoff(1) + 1;
        $calls = [];
        $worker->sendDue(10);
        self::assertSame(['https://network.test/update?kind=retraction&tx=independent'], $calls);
        $clock += NotificationOutbox::backoff(2) + 1;
        $calls = [];
        self::assertSame(0, $worker->sendDue(10)['sent']);
        self::assertSame([], $calls);
    }

    /** @return array{int, int, int} Original, independent, and optional replacement (zero when absent). */
    private static function seedClickRetractionTransactions(Connection $conn, int $clock, bool $withReplacement): array
    {
        self::click(100, 7);
        $original = (int) self::record(100, 'original')['convId'];
        $independent = (int) self::record(100, 'independent')['convId'];
        $transactions = ['original' => $original, 'independent' => $independent];
        $replacement = 0;
        if ($withReplacement) {
            $replacement = (int) self::record(100, 'replacement')['convId'];
            $transactions['replacement'] = $replacement;
            self::fixture("UPDATE 202_conversion_logs SET source='goal' WHERE conv_id IN ($original,$replacement)");
        }
        self::fixture('INSERT IGNORE INTO 202_ppc_accounts SET ppc_account_id=88110,user_id=1');
        self::fixture("INSERT IGNORE INTO 202_ppc_account_pixels SET pixel_id=88110,ppc_account_id=88110,
            pixel_type_id=4,pixel_code='https://network.test/reached?tx=[[transactionid]]'");
        (new CorrectionUrls($conn))->saveForAccount(1, 88110, [
            88110 => 'https://network.test/update?kind=[[p202_notification]]&tx=[[transactionid]]',
        ], $clock);
        foreach ($transactions as $tx => $id) {
            self::fixture("INSERT INTO 202_notification_pending SET user_id=1,conv_id=$id,pixel_id=88110,
                kind='reached',status='pending',url='https://network.test/reached?tx=$tx',next_attempt_at=$clock,created_at=$clock");
        }

        return [$original, $independent, $replacement];
    }
}
