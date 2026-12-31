<?php

declare(strict_types=1);

namespace Tests\Conversion\PostbackAuth;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\LatestVisit;
use Prosper202\Conversion\PostbackAuth\PostbackAuthGate;
use Prosper202\Conversion\PostbackAuth\PostbackAuthMode;
use Prosper202\Conversion\PostbackAuth\PostbackAuthReadiness;
use Prosper202\Conversion\PostbackAuth\PostbackAuthStore;
use Prosper202\Database\Connection;
use Prosper202\InboundLog\InboundLog;

/**
 * The switch the 1.9.80 rung dates for an account left at off (6MNT): off
 * until the date; at it, held while any postback of the last week came
 * without the token, else the token required, for good; refused requests
 * logged in the Inbound Log with why; an owner who chooses Not required
 * keeping it. Also a database the 1.9.80 upgrade has not reached yet.
 *
 * @group integration
 */
final class PostbackTokenSwitchIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const A = 990331;
    private const B = 990332;
    private const CAMPAIGN = 9033101;
    private const CLICK = 99033111;
    private const NOW = 1_800_000_000;
    private const CLICK_TABLES = ['202_clicks', '202_clicks_spy', '202_clicks_tracking', '202_click_latest_visits',
        '202_conversion_logs', '202_dataengine'];

    private static int $tx = 0;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        require_once dirname(__DIR__, 3) . '/202-config/functions-upgrade.php';
        self::cleanUp();
        $id = self::CAMPAIGN;
        $user = self::A;
        self::q("INSERT INTO 202_aff_campaigns SET aff_campaign_id = $id, aff_campaign_id_public = $id,"
            . " user_id = $user, aff_network_id = 0, aff_campaign_name = 'switch $user',"
            . " aff_campaign_url = 'https://shop.example/?s=[[subid]]', aff_campaign_payout = 5.00,"
            . " aff_campaign_foreign_payout = 5.00, aff_campaign_time = 0, payout_mode = 'accumulate'");
        $columns = 'click_id = ' . self::CLICK . ", user_id = $user, aff_campaign_id = $id, landing_page_id = 0, ppc_account_id = 0,"
            . ' click_cpc = 0.10, click_payout = 5.00, click_lead = 0, click_time = ' . (time() - 600);
        self::q("INSERT INTO 202_clicks SET $columns, rotator_id = 0, rule_id = 0");
        self::q("INSERT INTO 202_clicks_spy SET $columns");
        self::q('INSERT INTO 202_clicks_tracking SET click_id = ' . self::CLICK . ', c1_id = 0, c2_id = 0, c3_id = 0, c4_id = 0');
        LatestVisit::refresh(new Connection(self::$db), self::CLICK);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        $users = self::A . ',' . self::B;
        self::q("DELETE FROM 202_postback_auth WHERE user_id IN ($users)");
        // Not DELETE: while InnoDB purges deleted rows, a newest-first read can miss live ones.
        self::q('TRUNCATE TABLE 202_inbound_log');
        self::q("DELETE FROM 202_inbound_log_prune WHERE user_id IN ($users)");
        self::q('DELETE FROM 202_attribution_pending WHERE conv_id IN (SELECT conv_id FROM 202_conversion_logs WHERE click_id = '
            . self::CLICK . ')');
        self::q('DELETE FROM 202_conversion_logs WHERE click_id = ' . self::CLICK);
        foreach (['202_clicks', '202_clicks_spy'] as $table) {
            self::q("UPDATE $table SET click_lead = 0, click_payout = 5.00 WHERE click_id = " . self::CLICK);
        }
    }

    private static function cleanUp(): void
    {
        $click = self::CLICK;
        self::$db->query("DELETE FROM 202_attribution_pending WHERE conv_id IN (SELECT conv_id FROM 202_conversion_logs WHERE click_id = $click)");
        foreach (self::CLICK_TABLES as $table) {
            self::$db->query("DELETE FROM $table WHERE click_id = $click");
        }
        $users = self::A . ',' . self::B;
        foreach (['202_aff_campaigns', '202_postback_auth', '202_revenue_events', '202_dirty_hours', '202_inbound_log', '202_inbound_log_prune'] as $table) {
            self::$db->query("DELETE FROM $table WHERE user_id IN ($users)");
        }
    }

    private static function store(): PostbackAuthStore
    {
        return new PostbackAuthStore(new Connection(self::$db));
    }

    /** An account as the 1.9.80 rung leaves it: off, nothing chosen. */
    private static function leftOff(int $user): void
    {
        self::q("INSERT INTO 202_postback_auth SET user_id = $user, auth_mode = 'off', updated_at = 0");
    }

    /** @return array{0: int|null, 1: int|null} token_required_from, mode_chosen_at */
    private static function schedule(int $user): array
    {
        $row = self::$db->query("SELECT token_required_from, mode_chosen_at FROM 202_postback_auth WHERE user_id = $user")
            ->fetch_row();
        self::assertIsArray($row);

        return [$row[0] === null ? null : (int) $row[0], $row[1] === null ? null : (int) $row[1]];
    }

    // ── the rung ─────────────────────────────────────────────────────────

    public function testTheRungDatesTheSwitchOnlyForAccountsLeftAtOffAndNeverMovesIt(): void
    {
        self::leftOff(self::A);
        self::q('INSERT INTO 202_postback_auth SET user_id = ' . self::B . ", auth_mode = 'token', updated_at = 0");

        self::assertTrue(self::rung(self::NOW));
        $from = self::NOW + PostbackAuthStore::SWITCH_DAYS * 86400;
        self::assertSame([$from, null], self::schedule(self::A), 'left at off: dated SWITCH_DAYS ahead');
        self::assertSame([null, null], self::schedule(self::B), 'a stricter mode is not touched');

        self::assertTrue(self::rung(self::NOW + 5 * 86400));
        self::assertSame([$from, null], self::schedule(self::A), 'a re-run of the rung does not move the date');
    }

    public function testTheRungLeavesAnAccountWhoseOwnerChoseNotRequired(): void
    {
        self::leftOff(self::A);
        self::store()->setMode(self::A, PostbackAuthMode::OFF, self::NOW);

        self::assertTrue(self::rung(self::NOW + 60));
        self::assertSame([null, self::NOW], self::schedule(self::A));
        self::assertSame(PostbackAuthMode::OFF, self::store()->mode(self::A, self::NOW + 400 * 86400));
    }

    public function testASeedWithIssuedCredentialsIsLeftOffWhenThePriorChoiceIsUnknown(): void
    {
        self::leftOff(self::A);
        $issued = self::store()->ensureCredentials(self::A, self::NOW);
        self::assertNotNull($issued->token);
        self::assertTrue(self::rung(self::NOW + 60));
        self::assertSame([null, null], self::schedule(self::A));
        self::assertSame(PostbackAuthMode::OFF, self::store()->mode(self::A, self::NOW + 400 * 86400));
    }

    // ── the switch ───────────────────────────────────────────────────────

    public function testReadinessUsesTheInitialModeWithoutCreatingSettings(): void
    {
        $controller = new \Api\V3\Controllers\PostbackAuthController(self::$db, self::A);
        self::assertSame('token', $controller->readiness()['data']['mode']);
        $rows = self::$db->query('SELECT COUNT(*) FROM 202_postback_auth WHERE user_id = ' . self::A);
        self::assertSame(0, (int) $rows->fetch_row()[0]);
    }

    public static function dueLookups(): iterable
    {
        foreach (['setup', 'readiness'] as $lookup) {
            yield "$lookup eligible" => [$lookup, false];
            yield "$lookup held" => [$lookup, true];
        }
    }

    /** @dataProvider dueLookups */
    public function testLookupLeavesDueSwitchUnchanged(string $lookup, bool $held): void
    {
        $now = time();
        self::leftOff(self::A);
        self::assertTrue(self::rung($now - PostbackAuthStore::SWITCH_DAYS * 86400 - 60));
        if ($held) {
            self::arrived('none', $now - 86400);
        }
        $snapshot = static fn () => self::$db->query(
            'SELECT * FROM 202_postback_auth WHERE user_id = ' . self::A
        )->fetch_assoc();
        $before = $snapshot();
        if ($lookup === 'setup') {
            $setup = new \Api\V3\Controllers\SetupCodeController(self::$db, self::A);
            $data = $setup->postbackCode([], [
                'HTTP_HOST' => 'tracker.example.com', 'HTTP_X_P202_SKIP_INITIALIZATION' => '1',
            ], true)['data'];
            self::assertNull($data['postback_token']);
            $mode = $data['postback_auth_mode'];
        } else {
            $controller = new \Api\V3\Controllers\PostbackAuthController(self::$db, self::A);
            $mode = $controller->readiness($now)['data']['mode'];
        }
        self::assertTrue($before === $snapshot(), 'Lookup changed the scheduled switch or credentials');
        self::assertSame('off', $mode);
        $active = self::store()->requirement(self::A, $now);
        self::assertSame($held ? PostbackAuthMode::OFF : PostbackAuthMode::TOKEN, $active->mode);
        self::assertTrue($before !== $snapshot(), 'The normal enforcement path must still advance the switch');
    }

    public function testOffUntilTheDateAndTheTokenRequiredFromIt(): void
    {
        self::leftOff(self::A);
        self::assertTrue(self::rung(self::NOW));
        $from = self::NOW + PostbackAuthStore::SWITCH_DAYS * 86400;
        $gate = PostbackAuthGate::forConnection(new Connection(self::$db));

        $before = self::store()->requirement(self::A, $from - 1);
        self::assertSame(PostbackAuthMode::OFF, $before->mode);
        self::assertSame($from, $before->switchAhead());
        self::assertNull($gate->check(self::A, 'gpb', 'subid=1', $from - 1), 'accepted without the token before the date');

        $after = self::store()->requirement(self::A, $from);
        self::assertSame(PostbackAuthMode::TOKEN, $after->mode, 'no postback came without the token: switched');
        self::assertSame($from, $after->switchedAt());
        self::assertSame('token', self::storedMode(), 'stored, so a later refusal cannot undo it');
        $refusal = $gate->check(self::A, 'gpb', 'subid=1', $from);
        self::assertNotNull($refusal);
        self::assertSame('token_required_since_switch', $refusal->reason);
        self::assertStringContainsString(gmdate('M j, Y', $from), $refusal->message);

        $settings = self::store()->settings(self::A, now: $from + 1);
        self::assertSame(PostbackAuthMode::TOKEN, $settings->mode, 'every reader sees the switch');
        self::assertNotNull($settings->token, 'the switch provisions a token for a seed that never had one');
        self::assertNotNull($settings->secret, 'the switch provisions the signing secret too');
        self::assertNull($gate->check(self::A, 'gpb', 'subid=1&p202_token=' . $settings->token, $from + 1),
            'the token is accepted after the switch');
    }

    public function testRollingBackTheCallersTransactionLeavesTheSwitchAndCredentialsUnchanged(): void
    {
        self::leftOff(self::A);
        self::assertTrue(self::rung(self::NOW));
        $from = self::NOW + PostbackAuthStore::SWITCH_DAYS * 86400;
        $conn = new Connection(self::$db);
        $store = new PostbackAuthStore($conn);
        $rollback = new \RuntimeException("roll back the caller's transaction");
        $caught = null;
        try {
            $conn->transaction(static function () use ($store, $from, $rollback): void {
                $switched = $store->settings(self::A, now: $from);
                self::assertSame(PostbackAuthMode::TOKEN, $switched->mode);
                self::assertNotNull($switched->token);
                throw $rollback;
            });
        } catch (\RuntimeException $error) {
            $caught = $error;
        }
        self::assertSame($rollback, $caught, 'the caller’s transaction must roll back');

        $stored = $store->settings(self::A, now: $from - 1);
        self::assertSame(PostbackAuthMode::OFF, $stored->mode);
        self::assertSame($from, $stored->switchAhead());
        self::assertNull($stored->token);
        self::assertNull($stored->secret);
    }

    public function testTheSwitchIsHeldWhileSendersPostWithoutTheTokenAndTakesEffectOnceTheyStop(): void
    {
        self::leftOff(self::A);
        self::assertTrue(self::rung(self::NOW));
        $from = self::NOW + PostbackAuthStore::SWITCH_DAYS * 86400;
        self::arrived('none', $from - 2 * 86400);
        $gate = PostbackAuthGate::forConnection(new Connection(self::$db));

        $held = self::store()->requirement(self::A, $from);
        self::assertSame(PostbackAuthMode::OFF, $held->mode, 'a sender still posts without the token: held');
        self::assertTrue($held->switchHeld($from));
        self::assertSame($from, $held->switchAhead());
        self::assertNull($gate->check(self::A, 'gpb', 'subid=1', $from + 1), 'its postbacks keep converting');
        self::assertSame($from, $held->switchCheckedAt);

        // Looked at again no sooner than RECHECK_SECONDS: the Inbound Log is not read on every postback.
        self::q('DELETE FROM 202_inbound_log WHERE user_id = ' . self::A);
        self::arrived('token', $from + 60);
        self::assertSame(PostbackAuthMode::OFF, self::store()->mode(self::A, $from + PostbackAuthStore::RECHECK_SECONDS - 1));
        self::arrived('invalid', $from + 120);
        self::assertSame(PostbackAuthMode::OFF, self::store()->mode(self::A, $from + PostbackAuthStore::RECHECK_SECONDS),
            'a wrong token is no token: still held');

        // The senders were updated: once the window holds none without the token, it is required.
        $later = $from + 120 + PostbackAuthStore::HOLD_WINDOW_DAYS * 86400 + 1;
        $switched = self::store()->requirement(self::A, $later);
        self::assertSame(PostbackAuthMode::TOKEN, $switched->mode);
        self::assertSame($later, $switched->switchedAt(), 'required since it took effect');
        self::assertSame('token_required_since_switch', $gate->check(self::A, 'gpb', 'subid=1', $later + 1)?->reason);
    }

    public function testTheSwitchWaitsUntilUnreadCredentialsLeaveTheWindow(): void
    {
        self::leftOff(self::A);
        self::assertTrue(self::rung(self::NOW));
        $from = self::NOW + PostbackAuthStore::SWITCH_DAYS * 86400;
        $unreadAt = $from - 86400;
        $afterWindow = $unreadAt + PostbackAuthStore::HOLD_WINDOW_DAYS * 86400 + 1;
        self::recorded('', $unreadAt, 1);
        self::arrived('token', $from - 120);
        self::arrived('signed', $from - 60);

        $readiness = new PostbackAuthReadiness(new Connection(self::$db));
        $before = $readiness->forAccount(self::A, $from);
        self::assertSame(1, $before['unread']);
        self::assertNull($before['safe_to_require_token']);
        self::assertTrue(self::store()->requirement(self::A, $from)->switchHeld($from));
        self::assertSame('off', self::storedMode());

        $after = $readiness->forAccount(self::A, $afterWindow);
        self::assertSame(0, $after['unread']);
        self::assertTrue($after['safe_to_require_token']);
        $switched = self::store()->requirement(self::A, $afterWindow);
        self::assertSame(PostbackAuthMode::TOKEN, $switched->mode);
        self::assertSame($afterWindow, $switched->switchedAt());
    }

    public function testTheSwitchStaysHeldWhileThePrunedLogCannotVouchForTheWindow(): void
    {
        self::leftOff(self::A);
        self::assertTrue(self::rung(self::NOW));
        $from = self::NOW + PostbackAuthStore::SWITCH_DAYS * 86400;
        $user = self::A;
        // A quiet sender's tokenless postback, then a busy offer's tokened ones.
        self::recorded('none', $from - 2 * 86400, 1);
        self::recorded('token', $from - 86400, InboundLog::KEEP_PER_ACCOUNT);
        self::assertGreaterThan(0, (new InboundLog(self::$db))->prune());
        $left = self::$db->query(
            "SELECT COUNT(*) FROM 202_inbound_log WHERE user_id = $user AND auth = 'none'"
        );
        self::assertSame('0', (string) $left->fetch_row()[0], 'pruned away');

        $held = self::store()->requirement($user, $from);
        self::assertSame(PostbackAuthMode::OFF, $held->mode, 'log too short: held');
        self::assertTrue($held->switchHeld($from));
        self::assertSame('off', self::storedMode());

        // A survivor reaching back further cannot cover the missing postback.
        $before = $from - PostbackAuthStore::HOLD_WINDOW_DAYS * 86400 - 1;
        self::q("UPDATE 202_inbound_log SET received_at = $before"
            . " WHERE user_id = $user ORDER BY inbound_id LIMIT 1");
        $later = $from + PostbackAuthStore::RECHECK_SECONDS;
        self::assertSame(PostbackAuthMode::OFF, self::store()->requirement($user, $later)->mode);

        // Once the missing postback is outside the window, enable the token.
        $later += (PostbackAuthStore::HOLD_WINDOW_DAYS - 2) * 86400;
        $switched = self::store()->requirement($user, $later);
        self::assertSame(PostbackAuthMode::TOKEN, $switched->mode);
    }

    public static function retentionBuckets(): iterable
    {
        yield 'backed' => [true, InboundLog::KEEP_PER_ACCOUNT];
        yield 'unbacked' => [false, InboundLog::KEEP_REFUSED];
    }

    /** @dataProvider retentionBuckets */
    public function testPrunedRowsCanBeNewerThanTheOldestSurvivor(bool $backed, int $limit): void
    {
        self::leftOff(self::A);
        self::assertTrue(self::rung(self::NOW));
        $from = self::NOW + PostbackAuthStore::SWITCH_DAYS * 86400;
        $cutoff = $from - PostbackAuthStore::HOLD_WINDOW_DAYS * 86400;
        $firstRequired = $backed ? $cutoff : $cutoff - 59;
        // Lower IDs do not guarantee older received_at values.
        self::retained('none', $firstRequired, 1, $backed);
        self::retained('token', $firstRequired - 1, 2, $backed);
        self::retained('token', $cutoff + 61, $limit - 2, $backed, 61);
        $log = new InboundLog(self::$db);
        self::assertSame(1, $log->prune());
        // A subsequent prune of an older timestamp cannot move the watermark back.
        self::retained('token', $from, 1, $backed);
        self::assertSame(1, $log->prune());
        if (!$backed) {
            self::assertSame(['conversions' => 0, 'complete' => false], $log->unmatched(self::A, $firstRequired, $firstRequired + 1));
        }

        $held = self::store()->requirement(self::A, $from);
        self::assertSame(PostbackAuthMode::OFF, $held->mode);
        self::assertTrue($held->switchHeld($from));
        self::assertSame('off', self::storedMode());
        self::assertSame([$from, null], self::schedule(self::A));

        $later = $from + PostbackAuthStore::RECHECK_SECONDS;
        $switched = self::store()->requirement(self::A, $later);
        self::assertSame(PostbackAuthMode::TOKEN, $switched->mode);
        self::assertSame($later, $switched->switchedAt());
    }

    public function testAnAlreadyScheduledSwitchNeedsAWeekOfTrackedRetention(): void
    {
        self::leftOff(self::A);
        $from = self::NOW;
        $user = self::A;
        self::q("UPDATE 202_postback_auth SET token_required_from = $from WHERE user_id = $user");
        self::assertSame(PostbackAuthMode::OFF, self::store()->requirement($user, $from)->mode);

        self::assertTrue(self::rung($from));
        $lastIncomplete = $from + PostbackAuthStore::HOLD_WINDOW_DAYS * 86400 + 59;
        self::assertTrue(self::rung($lastIncomplete), 'a repeated upgrade preserves the start of coverage');
        self::assertSame(PostbackAuthMode::OFF, self::store()->requirement($user, $lastIncomplete)->mode);
        self::assertSame([$from, null], self::schedule($user));

        $later = $lastIncomplete + PostbackAuthStore::RECHECK_SECONDS;
        $switched = self::store()->requirement($user, $later);
        self::assertSame(PostbackAuthMode::TOKEN, $switched->mode);
        self::assertSame($later, $switched->switchedAt());
    }

    /** @return iterable<string, array{string}> */
    public static function schemasWithoutCapCoverage(): iterable
    {
        yield 'tracking table absent' => ['DROP TABLE 202_inbound_log_prune'];
        yield 'cap column absent' => ['ALTER TABLE 202_inbound_log_prune DROP COLUMN capped_through'];
    }

    /** @dataProvider schemasWithoutCapCoverage */
    public function testTheCapStaysInForceUntilCoverageIsInstalled(string $removeCoverage): void
    {
        self::leftOff(self::A);
        $user = self::A;
        $due = self::NOW;
        $old = $due - 9 * 86400;
        $receiptAt = $due - 8 * 86400;
        self::q("UPDATE 202_postback_auth SET token_required_from = $due, switch_evidence_from = $old WHERE user_id = $user");
        self::retained('token', $receiptAt, InboundLog::UNBACKED_PER_MINUTE, false);

        self::q($removeCoverage);
        try {
            $log = new InboundLog(self::$db);
            $entry = new \Prosper202\InboundLog\Entry('gpb', 'GET', 200, 'duplicate', '', $user, null, null, null, [], '');
            self::assertFalse($log->append($entry, $receiptAt + 1));
            self::assertFalse($log->append($entry, $receiptAt + 2));
            $row = self::$db->query("SELECT COUNT(*) FROM 202_inbound_log WHERE user_id = $user")->fetch_row();
            self::assertSame(InboundLog::UNBACKED_PER_MINUTE, (int) $row[0]);
            $held = self::store()->requirement($user, $due);
            self::assertSame(PostbackAuthMode::OFF, $held->mode);
            self::assertTrue($held->switchHeld($due));

            $repaired = $due + 60;
            self::assertTrue(self::rung($repaired));
            $lastIncomplete = $repaired + PostbackAuthStore::HOLD_WINDOW_DAYS * 86400 + 59;
            self::assertSame(PostbackAuthMode::OFF, self::store()->requirement($user, $lastIncomplete)->mode);
            self::assertSame([$due, null], self::schedule($user));

            $later = $lastIncomplete + PostbackAuthStore::RECHECK_SECONDS;
            $switched = self::store()->requirement($user, $later);
            self::assertSame(PostbackAuthMode::TOKEN, $switched->mode);
            self::assertSame($later, $switched->switchedAt());
        } finally {
            self::q('DROP TABLE IF EXISTS 202_inbound_log_prune');
            self::q(\Prosper202\Database\Tables\ConversionTables::inboundLogPrune()->createStatement);
        }
    }

    /** @dataProvider retentionBuckets */
    public function testFullBucketAtTheInclusiveCutoffKeepsTheAccountOff(bool $backed, int $limit): void
    {
        self::leftOff(self::A);
        self::assertTrue(self::rung(self::NOW));
        $from = self::NOW + PostbackAuthStore::SWITCH_DAYS * 86400;
        $cutoff = $from - PostbackAuthStore::HOLD_WINDOW_DAYS * 86400;
        // Model a retained bucket whose oldest surviving second is the first
        // second of the window. Space rows out to isolate retention from the minute cap.
        self::retained('token', $cutoff, $limit, $backed, 61);
        $held = self::store()->requirement(self::A, $from);
        self::assertSame(PostbackAuthMode::OFF, $held->mode);
        self::assertTrue($held->switchHeld($from));
        self::assertSame('off', self::storedMode());
        self::assertSame([$from, null], self::schedule(self::A));

        $later = $from + PostbackAuthStore::RECHECK_SECONDS;
        $switched = self::store()->requirement(self::A, $later);
        self::assertSame(PostbackAuthMode::TOKEN, $switched->mode);
        self::assertSame($later, $switched->switchedAt());
        self::assertSame('token', self::storedMode());
    }

    /** @return iterable<string, array{bool, int, bool}> */
    public static function retentionLookbackBoundaries(): iterable
    {
        yield 'unbacked at first lookback second' => [false, 59, true];
        yield 'unbacked before the lookback' => [false, 60, false];
        yield 'backed just before the week' => [true, 1, false];
    }

    /** @dataProvider retentionLookbackBoundaries */
    public function testFullBucketsCoverTheirOwnInclusiveCutoffs(bool $backed, int $offset, bool $hold): void
    {
        self::leftOff(self::A);
        self::assertTrue(self::rung(self::NOW));
        $from = self::NOW + PostbackAuthStore::SWITCH_DAYS * 86400;
        $cutoff = $from - PostbackAuthStore::HOLD_WINDOW_DAYS * 86400;
        $oldest = $cutoff - $offset;
        if ($backed) {
            self::retained('token', $oldest, InboundLog::KEEP_PER_ACCOUNT, true, 61);
        } else {
            // The surviving first minute contains fewer rows than the cap.
            // The rest of the full bucket is spaced apart.
            $prefix = InboundLog::UNBACKED_PER_MINUTE - 1;
            self::retained('token', $oldest, $prefix, false);
            self::retained('token', $oldest + 61, InboundLog::KEEP_REFUSED - $prefix, false, 61);
        }

        $when = $from;
        $settings = self::store()->requirement(self::A, $when);
        if ($hold) {
            self::assertTrue($settings->switchHeld($from));
            self::assertSame('off', self::storedMode());
            self::assertSame([$from, null], self::schedule(self::A));
            $when += PostbackAuthStore::RECHECK_SECONDS;
            $settings = self::store()->requirement(self::A, $when);
        }
        self::assertSame(PostbackAuthMode::TOKEN, $settings->mode);
        self::assertSame($when, $settings->switchedAt());
        self::assertSame('token', self::storedMode());
    }

    public function testMinuteCoverageIncludesRetainedRowsBeforeTheWindow(): void
    {
        self::leftOff(self::A);
        self::assertTrue(self::rung(self::NOW));
        $from = self::NOW + PostbackAuthStore::SWITCH_DAYS * 86400;
        $cutoff = $from - PostbackAuthStore::HOLD_WINDOW_DAYS * 86400;
        // The retained prefix of the first minute reached the log's limit.
        self::retained('token', $cutoff - 30, InboundLog::UNBACKED_PER_MINUTE, false);
        $held = self::store()->requirement(self::A, $from);
        self::assertSame(PostbackAuthMode::OFF, $held->mode);
        self::assertTrue($held->switchHeld($from));
        self::assertSame('off', self::storedMode());
        self::assertSame([$from, null], self::schedule(self::A));

        $later = $from + PostbackAuthStore::RECHECK_SECONDS;
        $switched = self::store()->requirement(self::A, $later);
        self::assertSame(PostbackAuthMode::TOKEN, $switched->mode);
        self::assertSame($later, $switched->switchedAt());
        self::assertSame('token', self::storedMode());
    }

    public function testASaturatedMinuteThatEndedBeforeTheWindowDoesNotHoldTheSwitch(): void
    {
        self::leftOff(self::A);
        self::assertTrue(self::rung(self::NOW));
        $from = self::NOW + PostbackAuthStore::SWITCH_DAYS * 86400;
        $cutoff = $from - PostbackAuthStore::HOLD_WINDOW_DAYS * 86400;
        self::retained('token', $cutoff - 60, InboundLog::UNBACKED_PER_MINUTE, false);

        $switched = self::store()->requirement(self::A, $from);
        self::assertSame(PostbackAuthMode::TOKEN, $switched->mode);
        self::assertSame($from, $switched->switchedAt());
        self::assertSame('token', self::storedMode());
    }

    public function testCapOmissionHoldsTheSwitchWhenReceiptsWereInsertedOutOfOrder(): void
    {
        self::leftOff(self::A);
        self::assertTrue(self::rung(self::NOW));
        $due = self::NOW + PostbackAuthStore::SWITCH_DAYS * 86400;
        $cutoff = $due - PostbackAuthStore::HOLD_WINDOW_DAYS * 86400;
        self::retained('token', $cutoff - 59, 1, false);
        self::retained('token', $cutoff - 60, 1, false);
        self::retained('token', $cutoff - 58, InboundLog::UNBACKED_PER_MINUTE - 2, false, 1);

        $log = new InboundLog(self::$db);
        $entry = new \Prosper202\InboundLog\Entry('gpb', 'GET', 200, 'duplicate', '', self::A, null, null, null, [], '');
        self::assertFalse($log->append($entry, $cutoff));
        self::assertFalse($log->append($entry, $cutoff - 2));
        self::recorded('signed', $due - 120, 1);

        $held = self::store()->requirement(self::A, $due);
        self::assertSame(PostbackAuthMode::OFF, $held->mode);
        self::assertTrue($held->switchHeld($due));
        self::assertSame('off', self::storedMode());
        self::assertSame([$due, null], self::schedule(self::A));
        $readiness = new PostbackAuthReadiness(new Connection(self::$db));
        $report = $readiness->forAccount(self::A, $due);
        self::assertSame(1, $report['signed']);
        self::assertNull($report['safe_to_require_token']);
        self::assertNull($report['safe_to_require_signature']);

        $later = $due + PostbackAuthStore::RECHECK_SECONDS;
        $switched = self::store()->requirement(self::A, $later);
        self::assertSame(PostbackAuthMode::TOKEN, $switched->mode);
        self::assertSame($later, $switched->switchedAt());
        self::assertSame('token', self::storedMode());
        self::assertTrue($readiness->forAccount(self::A, $later)['safe_to_require_token']);
    }

    public function testDueSwitchReadsNewEvidenceOutsideTheCallersSnapshot(): void
    {
        self::leftOff(self::A);
        self::assertTrue(self::rung(self::NOW));
        $now = self::NOW + PostbackAuthStore::SWITCH_DAYS * 86400;
        $user = self::A;
        $received = $now - 120;
        $other = new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        try {
            self::q('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $conn = new Connection(self::$db);
            $conn->transaction(static function () use ($conn, $other, $user, $now, $received): void {
                $sql = "SELECT COUNT(*) FROM 202_inbound_log WHERE user_id = $user";
                self::assertSame(0, (int) self::$db->query($sql)->fetch_row()[0]);
                self::assertTrue($other->query('INSERT INTO 202_inbound_log'
                    . ' (user_id, received_at, endpoint, method, http_status, outcome, accepted, fields, auth)'
                    . " VALUES ($user, $received, 'gpb', 'GET', 200, 'duplicate', 0, '[]', '')"));
                self::assertSame(0, (int) self::$db->query($sql)->fetch_row()[0], 'the caller still has its original snapshot');

                $held = (new PostbackAuthStore($conn))->requirement($user, $now);
                self::assertTrue($held->switchHeld($now));
                self::assertSame(PostbackAuthMode::OFF, $held->mode);
            });
            self::assertSame('off', self::storedMode());
            self::assertSame([$now, null], self::schedule(self::A));
        } finally {
            $other->close();
        }
    }

    public function testRequestsRefusedAfterTheSwitchDoNotUndoIt(): void
    {
        self::leftOff(self::A);
        self::assertTrue(self::rung(self::NOW));
        $from = self::NOW + PostbackAuthStore::SWITCH_DAYS * 86400;
        self::assertSame(PostbackAuthMode::TOKEN, self::store()->mode(self::A, $from));
        self::arrived('none', $from + 60);
        self::assertSame(PostbackAuthMode::TOKEN, self::store()->mode(self::A, $from + 2 * PostbackAuthStore::RECHECK_SECONDS));
    }

    public function testChoosingNotRequiredAfterTheSwitchKeepsIt(): void
    {
        self::leftOff(self::A);
        self::assertTrue(self::rung(self::NOW));
        $from = self::NOW + PostbackAuthStore::SWITCH_DAYS * 86400;
        self::assertSame(PostbackAuthMode::TOKEN, self::store()->mode(self::A, $from + 10));

        $saved = self::store()->setMode(self::A, PostbackAuthMode::OFF, $from + 10);
        self::assertSame(PostbackAuthMode::OFF, $saved->mode);
        self::assertNull($saved->tokenRequiredFrom);
        self::assertSame([null, $from + 10], self::schedule(self::A));
        self::assertSame(PostbackAuthMode::OFF, self::store()->mode(self::A, $from + 400 * 86400));
        self::assertTrue(self::rung($from + 20));
        self::assertSame([null, $from + 10], self::schedule(self::A), 'the rung never dates a chosen off again');
    }

    // ── served: the Inbound Log says why ─────────────────────────────────

    public function testARefusalAfterTheSwitchIsLoggedWithWhyAndNothingIsRecorded(): void
    {
        // Dated so the switch has come by the time the endpoint runs (it reads the clock).
        self::leftOff(self::A);
        self::assertTrue(self::rung(time() - PostbackAuthStore::SWITCH_DAYS * 86400 - 3600));
        $token = (string) self::store()->ensureCredentials(self::A, time())->token;
        self::assertSame('token', self::storedMode(), 'nothing came without the token: the first read switched it');
        $switchedAt = (int) self::$db->query('SELECT token_required_from FROM 202_postback_auth WHERE user_id = ' . self::A)->fetch_row()[0];

        [$status, $body] = self::hit('gpb', []);
        self::assertSame(403, $status, $body);
        self::assertSame(0, self::conversions(), 'nothing was recorded');
        $logged = self::$db->query('SELECT outcome, reason, auth FROM 202_inbound_log WHERE user_id = ' . self::A
            . ' ORDER BY inbound_id DESC LIMIT 1')->fetch_assoc();
        self::assertIsArray($logged, 'the refusal is in the Inbound Log');
        self::assertSame('unauthenticated', $logged['outcome'], 'replayable from the Inbound Log');
        self::assertStringContainsString('required p202_token', (string) $logged['reason']);
        self::assertStringContainsString(gmdate('M j, Y', $switchedAt), (string) $logged['reason'], 'and since when');

        [$status, $body] = self::hit('gpb', ['p202_token' => $token]);
        self::assertContains($status, [200, 202], $body);
        self::assertSame(1, self::conversions());

        // Not required chosen after the switch: the same request converts again.
        self::store()->setMode(self::A, PostbackAuthMode::OFF, time());
        [$status, $body] = self::hit('gpb', []);
        self::assertContains($status, [200, 202], $body);
        self::assertSame(2, self::conversions());

        // Before the date the same request converts.
        self::q("UPDATE 202_postback_auth SET auth_mode = 'off', token_required_from = " . (time() + 86400) . ' WHERE user_id = ' . self::A);
        [$status, $body] = self::hit('gpb', []);
        self::assertContains($status, [200, 202], $body);
        self::assertSame(3, self::conversions());
    }

    // ── files deployed before the 1.9.80 upgrade runs ────────────────────

    public function testWithoutThe1981ColumnsTheAccountReadsAsStoredWithNoSwitch(): void
    {
        self::leftOff(self::A);
        self::q('ALTER TABLE 202_postback_auth DROP COLUMN token_required_from, DROP COLUMN mode_chosen_at,'
            . ' DROP COLUMN switch_checked_at, DROP COLUMN switch_evidence_from');
        try {
            // A fresh store whose first read is inside setMode()'s transaction, as the page and the API run it.
            self::assertSame(PostbackAuthMode::OFF, self::store()->setMode(self::A, PostbackAuthMode::OFF, self::NOW)->mode);
            self::assertSame(PostbackAuthMode::OFF, self::store()->rotate(self::A, \Prosper202\Conversion\PostbackAuth\PostbackCredential::TOKEN, 0, self::NOW)->mode);
            $store = self::store();
            self::assertSame(PostbackAuthMode::OFF, $store->mode(self::A, self::NOW));
            self::assertNull($store->requirement(self::A, self::NOW)->tokenRequiredFrom);
            self::assertNull(PostbackAuthGate::forConnection(new Connection(self::$db))->check(self::A, 'gpb', 'subid=1', self::NOW),
                'an account at off keeps converting');
            self::assertSame(PostbackAuthMode::TOKEN, $store->setMode(self::A, PostbackAuthMode::TOKEN, self::NOW)->mode,
                'a mode can still be chosen');
            [$status] = self::hit('gpb', []);
            self::assertSame(403, $status, 'and is enforced');
        } finally {
            self::q('DROP TABLE 202_postback_auth');
            self::q(\Prosper202\Database\Tables\ConversionTables::postbackAuth()->createStatement);
        }
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private static function storedMode(): string
    {
        return (string) self::$db->query('SELECT auth_mode FROM 202_postback_auth WHERE user_id = ' . self::A)->fetch_row()[0];
    }

    /** A postback the Inbound Log kept for account A, presenting $auth. */
    private static function arrived(string $auth, int $at): void
    {
        $entry = new \Prosper202\InboundLog\Entry('gpb', 'GET', 200, 'unknown_click', 'x', self::A, null, null, null, [], $auth);
        self::assertTrue((new \Prosper202\InboundLog\InboundLog(self::$db))->append($entry, $at));
    }

    /** $count recorded (backed) postbacks of account A at $at, presenting $auth. */
    private static function recorded(string $auth, int $at, int $count): void
    {
        self::retained($auth, $at, $count, true);
    }

    private static function retained(string $auth, int $at, int $count, bool $backed, int $spacing = 0): void
    {
        $auth = self::$db->real_escape_string($auth);
        $accepted = $backed ? 1 : 0;
        $outcome = $backed ? 'recorded' : 'duplicate';
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $time = $at + $i * $spacing;
            $rows[] = '(' . self::A . ", $time, 'gpb', 'GET', 200, '$outcome', $accepted, '[]', '$auth')";
        }
        self::q('INSERT INTO 202_inbound_log (user_id, received_at, endpoint, method,'
            . ' http_status, outcome, accepted, fields, auth) VALUES ' . implode(', ', $rows));
    }

    /** The 1.9.80 rung's step, on the scratch database (_upgrade_query() reads the global $db). */
    private static function rung(int $now): bool
    {
        $GLOBALS['db'] = self::$db;

        return _upgrade_schedule_postback_token($now);
    }

    private static function conversions(): int
    {
        return (int) self::$db->query('SELECT COUNT(*) FROM 202_conversion_logs WHERE click_id = ' . self::CLICK)->fetch_row()[0];
    }

    /**
     * @param array<string, string> $extra
     * @return array{0: int, 1: string}
     */
    private static function hit(string $endpoint, array $extra): array
    {
        $query = http_build_query(['subid' => (string) self::CLICK, 'txid' => 'switch-' . ++self::$tx . '-' . bin2hex(random_bytes(3))] + $extra);
        $env = getenv() + [];
        $env['P202_TEST_QUERY'] = $query;
        $env['P202_TEST_COOKIES'] = '{}';
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/../../StaticEndpoint/fixtures/postback-endpoint-runner.php', $endpoint],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertNotSame(2, proc_close($proc), "the runner could not set up: $err");
        if (preg_match('/\ASTATUS (\d{3})\n(.*)\z/s', $out, $m) !== 1) {
            self::fail("the runner printed no status:\n$out\n$err");
        }

        return [(int) $m[1], $m[2]];
    }
}
