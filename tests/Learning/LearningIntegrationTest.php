<?php

declare(strict_types=1);

namespace Tests\Learning;

use Api\V3\Controllers\LearningController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Learning\LearnedSettingsFactory;
use Prosper202\Learning\LearnedSettingStore;
use Prosper202\Learning\LearnedStatus;
use Prosper202\Learning\LearningLock;
use Prosper202\Learning\LearningRefresh;
use Prosper202\Learning\LearningRun;
use Prosper202\Learning\MysqlLearnedSettings;
use Prosper202\Learning\Registry;
use Prosper202\Learning\Resolved;
use Prosper202\Learning\Subject;
use Prosper202\User\UserDataPurge;
use Tests\Support\FreedLock;

/**
 * The learned-settings layer end to end on a real server, with the test-only
 * FakeLearnedSetting registered: the cron's refresh, the store's history and
 * holds, resolve() through LearnedSettingsFactory, and the API's controller,
 * each account seeing only its own rows.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes users 9801-9802, ppc network
 * 980101 and their learned rows.
 *
 * @group integration
 */
final class LearningIntegrationTest extends TestCase
{
    private const int OWNER = 9801;
    private const int OTHER = 9802;
    private const int NETWORK = 980101;

    private static ?\mysqli $db = null;
    private string $log = '';
    private string|false $previousLog = false;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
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
        // From here as a MySQL 8 server runs it, ONLY_FULL_GROUP_BY above all.
        $db->query("SET SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,"
            . "ERROR_FOR_DIVISION_BY_ZERO'");
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
        }
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No scratch database configured (P202_TEST_DB_HOST).');
        }
        self::cleanUp();
        foreach ([self::OWNER, self::OTHER] as $id) {
            self::q("INSERT INTO 202_users SET user_id = $id, user_name = 'ls$id', user_email = 'ls$id@example.com',"
                . " user_dash_email = '', user_pass = 'x', user_timezone = 'America/New_York', user_time_register = 0,"
                . " install_hash = '', user_hash = '', user_active = 1, user_deleted = 0");
        }
        self::q('INSERT INTO 202_ppc_networks SET ppc_network_id = ' . self::NETWORK . ', user_id = ' . self::OWNER
            . ", ppc_network_name = 'Search ads', ppc_network_time = 0");
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202ls');
        $this->previousLog = ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        if ($this->previousLog !== false) {
            ini_set('error_log', (string) $this->previousLog);
        }
        if ($this->log !== '' && is_file($this->log)) {
            unlink($this->log);
        }
    }

    private static function cleanUp(): void
    {
        $users = self::OWNER . ',' . self::OTHER;
        foreach (['202_learned_setting_history', '202_learned_settings', '202_ppc_networks', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN ($users)");
        }
    }

    private static function q(string $sql): void
    {
        self::assertTrue(self::$db->query($sql), self::$db->error . ' in ' . $sql);
    }

    private static function one(string $sql): ?array
    {
        $r = self::$db->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $r, self::$db->error . ' in ' . $sql);

        return $r->fetch_assoc();
    }

    private static function conn(): Connection
    {
        return new Connection(self::$db);
    }

    /**
     * learn() calls for the two test accounts; due() also visits any other
     * account the scratch database holds.
     *
     * @return array{int, int}
     */
    private static function ours(FakeLearnedSetting $setting): array
    {
        return [$setting->callsFor[self::OWNER] ?? 0, $setting->callsFor[self::OTHER] ?? 0];
    }

    private static function refresh(FakeLearnedSetting ...$settings): LearningRefresh
    {
        return new LearningRefresh(self::conn(), new Registry($settings), new LearnedSettingStore(self::conn()));
    }

    public function testTheCronLearnsAValueThatBeatsTheDefaultAndReadersGetIt(): void
    {
        $setting = new FakeLearnedSetting();
        $layer = LearnedSettingsFactory::forConnection(self::conn());
        self::assertSame(Resolved::DEFAULT, $layer->resolve(self::OWNER, $setting, Subject::account())->source);

        $now = time();
        $tally = self::refresh($setting)->due($now, microtime(true) + 30);
        self::assertGreaterThanOrEqual(2, $tally['accounts'], 'both test accounts were visited');
        self::assertSame([1, 1], self::ours($setting), 'one learning per account');

        $r = $layer->resolve(self::OWNER, $setting, Subject::account());
        self::assertSame(Resolved::LEARNED, $r->source);
        self::assertSame(['threshold' => 7.5], $r->value);
        self::assertSame(26, $r->verdict?->units);
        $row = self::one('SELECT status, learner_version, next_check_at, checked_at, fitted_at, failures FROM 202_learned_settings'
            . ' WHERE user_id = ' . self::OWNER . " AND setting_key = 'test.threshold'");
        self::assertSame(['learned', '1', (string) ($now + 7 * 86400), (string) $now, (string) $now, '0'],
            [$row['status'], $row['learner_version'], $row['next_check_at'], $row['checked_at'], $row['fitted_at'], $row['failures']]);
        self::assertSame('1', self::one('SELECT COUNT(*) AS n FROM 202_learned_setting_history WHERE user_id = ' . self::OWNER)['n']);

        // Not due again for a week: the next hour's run learns nothing.
        self::refresh($setting)->due($now + 3600, microtime(true) + 30);
        self::assertSame([1, 1], self::ours($setting));
        // A week later it is.
        self::refresh($setting)->due($now + 7 * 86400, microtime(true) + 30);
        self::assertSame([2, 2], self::ours($setting));
        self::assertSame('1', self::one('SELECT COUNT(*) AS n FROM 202_learned_setting_history WHERE user_id = ' . self::OWNER)['n'],
            'the same status and value add no history');
    }

    public function testAValueWhoseCheckDoesNotComeSaysUntilWhenItIsUsed(): void
    {
        $setting = new FakeLearnedSetting();
        $t0 = time();
        self::refresh($setting)->account(self::OWNER, $t0, microtime(true) + 30, null, null, false);
        $view = new \Prosper202\Learning\LearningView(
            self::conn(),
            new Registry([$setting]),
            new LearnedSettingStore(self::conn())
        );
        $until = static fn (int $at): ?int => $view->entries(self::OWNER, $at)[0]['stale_until'];
        $due = $t0 + 7 * 86400;
        self::assertSame([null, null, $t0 + 21 * 86400], [$until($t0), $until($due + 7200), $until($due + 7201)]);
        self::assertNull($until($t0 + 21 * 86400), 'no longer used');
    }

    public function testAVersionChangeAnswersTheDefaultAndIsLearnedAgainAtOnce(): void
    {
        $setting = new FakeLearnedSetting();
        $now = time();
        self::refresh($setting)->account(self::OWNER, $now, microtime(true) + 30, null, null, false);
        $setting->setVersion(2);
        $layer = LearnedSettingsFactory::forConnection(self::conn());
        self::assertSame(Resolved::DEFAULT, $layer->resolve(self::OWNER, $setting, Subject::account())->source,
            'a value learned by version 1 is not answered to version 2');
        self::refresh($setting)->account(self::OWNER, $now + 60, microtime(true) + 30, null, null, false);
        self::assertSame(2, $setting->calls, 'due at once although next_check_at is a week away');
        self::assertSame(Resolved::LEARNED, $layer->resolve(self::OWNER, $setting, Subject::account())->source);
    }

    public function testAHoldAnswersTheDefaultAndTheCronLeavesItUntilReleased(): void
    {
        $setting = new FakeLearnedSetting();
        $store = new LearnedSettingStore(self::conn());
        $now = time();
        self::refresh($setting)->account(self::OWNER, $now, microtime(true) + 30, null, null, false);
        self::assertTrue($store->hold(self::OWNER, 'test.threshold', Subject::account(), 1, ['threshold' => 10.0], $now));
        self::assertFalse($store->hold(self::OWNER, 'test.threshold', Subject::account(), 1, ['threshold' => 10.0], $now), 'already held');
        $layer = LearnedSettingsFactory::forConnection(self::conn());
        $r = $layer->resolve(self::OWNER, $setting, Subject::account());
        self::assertSame(Resolved::DEFAULT, $r->source);
        self::assertSame(['threshold' => 10.0], $r->value);

        $results = self::refresh($setting)->account(self::OWNER, $now + 30 * 86400, microtime(true) + 30, null, null, true);
        self::assertSame(LearningRun::HELD, $results['results'][0]['outcome'], 'even a forced refresh leaves a hold');
        self::assertSame(1, $setting->calls);
        self::assertSame('held_default', self::one('SELECT status FROM 202_learned_settings WHERE user_id = ' . self::OWNER)['status']);

        self::assertTrue($store->release(self::OWNER, 'test.threshold', Subject::account(), 1, ['threshold' => 10.0], $now + 60));
        $row = self::one('SELECT status, value_json, next_check_at FROM 202_learned_settings WHERE user_id = ' . self::OWNER);
        self::assertSame(['default', null, (string) ($now + 60)], [$row['status'], $row['value_json'], $row['next_check_at']]);
        self::refresh($setting)->account(self::OWNER, $now + 120, microtime(true) + 30, null, null, false);
        self::assertSame(Resolved::LEARNED, $layer->resolve(self::OWNER, $setting, Subject::account())->source);
        $statuses = array_column(self::$db->query('SELECT status FROM 202_learned_setting_history WHERE user_id = ' . self::OWNER
            . ' ORDER BY history_id')->fetch_all(MYSQLI_ASSOC), 'status');
        self::assertSame(['learned', 'held_default', 'default', 'learned'], $statuses);
    }

    public function testAHoldMadeWhileALearnerRunsIsKept(): void
    {
        $setting = new FakeLearnedSetting();
        $store = new LearnedSettingStore(self::conn());
        $now = time();
        // The hold lands while learn() runs, on another session: recordOutcome() sees it under lock and writes nothing.
        $setting->duringLearn = static function () use ($now): void {
            $other = new \mysqli(getenv('P202_TEST_DB_HOST'), (string) (getenv('P202_TEST_DB_USER') ?: 'root'), (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
            (new LearnedSettingStore(new Connection($other)))->hold(self::OWNER, 'test.threshold', Subject::account(), 1, ['threshold' => 10.0], $now);
            $other->close();
        };
        $outcome = (new LearningRun($store))->subject(
            new \Prosper202\Learning\LearningContext(self::conn(), self::OWNER, new \DateTimeZone('UTC'), new \DateTimeImmutable('@' . $now), microtime(true) + 30),
            $setting,
            Subject::account()
        );
        self::assertSame(LearningRun::HELD, $outcome);
        self::assertSame('held_default', self::one('SELECT status FROM 202_learned_settings WHERE user_id = ' . self::OWNER)['status']);
    }

    public function testTwoFirstWritesOfOneRowThatDeadlockAreRetried(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is needed to hold a second session open');
        }
        $open = static function (): \mysqli {
            $d = new \mysqli(getenv('P202_TEST_DB_HOST'), (string) (getenv('P202_TEST_DB_USER') ?: 'root'), (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
            $d->query('SET SESSION innodb_lock_wait_timeout = 20');

            return $d;
        };
        $owner = self::OWNER;
        $network = self::NETWORK;
        // The child locks the absent row's gap, then inserts it after the hold has
        // taken the same gap: a deadlock. Its earlier writes make the hold the victim.
        $pid = pcntl_fork();
        if ($pid === 0) {
            mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
            try {
                $c = $open();
                (new Connection($c))->transaction(static function () use ($c, $owner, $network): void {
                    for ($i = 0; $i < 5; $i++) {
                        $c->query("INSERT INTO 202_learned_setting_history (user_id, setting_key, subject_kind, subject_id, changed_at, learner_version, status)"
                            . " VALUES ({$owner}, 'test.weight', 'account', 0, 1, 1, 'default')");
                    }
                    $c->query("SELECT status FROM 202_learned_settings WHERE user_id = {$owner} AND setting_key = 'test.threshold'"
                        . " AND subject_kind = 'ppc_network' AND subject_id = {$network} FOR UPDATE");
                    usleep(1_500_000);
                    $c->query("INSERT INTO 202_learned_settings (user_id, setting_key, subject_kind, subject_id, learner_version, status, default_json, failures)"
                        . " VALUES ({$owner}, 'test.threshold', 'ppc_network', {$network}, 1, 'default', '{\\\"threshold\\\":10}', 0)");
                });
            } catch (\Throwable) {
                posix_kill(getmypid(), SIGKILL);
            }
            posix_kill(getmypid(), SIGKILL);
        }
        usleep(500_000);
        $held = (new LearnedSettingStore(new Connection($open())))
            ->hold(self::OWNER, 'test.threshold', new Subject('ppc_network', self::NETWORK), 1, ['threshold' => 10.0], time());
        pcntl_waitpid($pid, $status);

        self::assertTrue($held);
        self::assertSame('held_default', self::one('SELECT status FROM 202_learned_settings'
            . ' WHERE user_id = ' . self::OWNER
            . " AND subject_kind = 'ppc_network' AND subject_id = " . self::NETWORK)['status']);
    }

    public function testAFailingLearnerBacksOffAndKeepsTheLastValueForFourteenDays(): void
    {
        $setting = new FakeLearnedSetting();
        $t0 = time();
        self::refresh($setting)->account(self::OWNER, $t0, microtime(true) + 30, null, null, false);
        $setting->mode = 'throw';
        $day = 86400;
        $at = $t0 + 7 * $day;
        foreach ([1 => 3600, 2 => 6 * 3600, 3 => 24 * 3600, 4 => 72 * 3600] as $failures => $wait) {
            self::refresh($setting)->account(self::OWNER, $at, microtime(true) + 30, null, null, false);
            $row = self::one('SELECT status, failures, next_check_at, failure_reason, fitted_at, value_json FROM 202_learned_settings WHERE user_id = ' . self::OWNER);
            self::assertSame(['failed', (string) $failures, (string) ($at + $wait)], [$row['status'], $row['failures'], $row['next_check_at']]);
            self::assertSame('RuntimeException: the fake learner failed', $row['failure_reason']);
            // Before its next check it is not run.
            $calls = $setting->calls;
            self::refresh($setting)->account(self::OWNER, $at + $wait - 1, microtime(true) + 30, null, null, false);
            self::assertSame($calls, $setting->calls, "not run before the backoff after failure $failures");
            $at += $wait;
        }
        self::assertStringContainsString('the fake learner failed', (string) file_get_contents($this->log), 'each failure is logged');
        // Fitted at $t0, the value is used until $t0 + 14 days and the default after.
        $at13 = new MysqlLearnedSettings(new LearnedSettingStore(self::conn()), static fn (): int => $t0 + 14 * $day - 1);
        $at14 = new MysqlLearnedSettings(new LearnedSettingStore(self::conn()), static fn (): int => $t0 + 14 * $day);
        self::assertSame(['threshold' => 7.5], $at13->resolve(self::OWNER, $setting, Subject::account())->value);
        self::assertSame(['threshold' => 10.0], $at14->resolve(self::OWNER, $setting, Subject::account())->value);
    }

    public function testAnAccountThatAlwaysRunsOutOfTimeLeavesTheOthersTheirChecksAndIsFailed(): void
    {
        $setting = new FakeLearnedSetting();
        $t0 = time();
        self::refresh($setting)->due($t0, microtime(true) + 30);
        self::assertSame([1, 1], self::ours($setting));
        // Both due in an hour; from now on the owner's fit never finishes.
        self::q('UPDATE 202_learned_settings SET next_check_at = ' . ($t0 + 3600) . ' WHERE user_id IN (' . self::OWNER . ', ' . self::OTHER . ')');
        $setting->slowFor = self::OWNER;
        $budget = 3.0; // stands in for CRON_BUDGET_SECONDS: one slow subject at most
        $row = static fn (): array => self::one('SELECT status, failures, next_check_at, checked_at, fitted_at FROM 202_learned_settings'
            . ' WHERE user_id = ' . self::OWNER);

        // Hour 1: the owner goes first (lower id), uses the budget, and is counted and backed off.
        $t1 = $t0 + 3600;
        self::refresh($setting)->due($t1, microtime(true) + $budget);
        self::assertSame([2, 1], self::ours($setting));
        self::assertSame(['learned', '1', (string) ($t1 + 3600), (string) $t1, (string) $t0], array_values($row()));
        // The value fitted at $t0 is used for 21 days without a finished check, then the default.
        $at = static fn (int $t): MysqlLearnedSettings => new MysqlLearnedSettings(new LearnedSettingStore(self::conn()), static fn (): int => $t);
        self::assertSame(Resolved::LEARNED, $at($t0 + 21 * 86400 - 1)->resolve(self::OWNER, $setting, Subject::account())->source);
        self::assertSame(Resolved::DEFAULT, $at($t0 + 21 * 86400)->resolve(self::OWNER, $setting, Subject::account())->source);

        // Hour 2: the other account, checked less recently, goes first and is learned; the owner,
        // started second, is not counted for running out of time.
        $t2 = $t1 + 3600;
        self::refresh($setting)->due($t2, microtime(true) + $budget);
        self::assertSame([3, 2], self::ours($setting));
        self::assertSame((string) $t2, self::one('SELECT checked_at FROM 202_learned_settings WHERE user_id = ' . self::OTHER)['checked_at']);
        self::assertSame('1', $row()['failures']);

        // Hour 3 and six hours later: the owner first each time, counted until the third makes it failed.
        $t3 = $t2 + 3600;
        self::refresh($setting)->due($t3, microtime(true) + $budget);
        self::assertSame(['learned', '2', (string) ($t3 + 6 * 3600)], array_slice(array_values($row()), 0, 3));
        $t4 = $t3 + 6 * 3600;
        $tally = self::refresh($setting)->due($t4, microtime(true) + $budget);
        self::assertSame(['failed', '3', (string) ($t4 + 86400)], array_slice(array_values($row()), 0, 3));
        self::assertSame(1, $tally['outcomes']['failed'] ?? 0);
        self::assertSame([5, 2], self::ours($setting));
        // Failed, it keeps the value only for 14 days after its fit.
        self::assertSame(Resolved::LEARNED, $at($t4)->resolve(self::OWNER, $setting, Subject::account())->source);
        self::assertSame(Resolved::DEFAULT, $at($t0 + 14 * 86400)->resolve(self::OWNER, $setting, Subject::account())->source);
    }

    /**
     * @dataProvider slowListings
     */
    public function testAListingThatAlwaysRunsOutOfTimeLeavesTheOthersTheirChecks(bool $listsLate): void
    {
        $setting = new FakeLearnedSetting();
        $setting->slowListingFor = self::OWNER;
        $setting->listsLate = $listsLate;
        $listings = static fn (): array => [
            $setting->listingsFor[self::OWNER] ?? 0,
            $setting->listingsFor[self::OTHER] ?? 0,
        ];
        $row = static fn (): ?array => self::one('SELECT failures, next_check_at, checked_at FROM 202_learned_settings'
            . ' WHERE user_id = ' . self::OWNER . " AND setting_key = 'test.threshold.listing'");
        $budget = 3.0;

        // Hour 1: the owner goes first (lower id) and its listing uses the whole run.
        $t1 = time();
        $tally = self::refresh($setting)->due($t1, microtime(true) + $budget);
        self::assertSame([[1, 0], [0, 0]], [$listings(), self::ours($setting)]);
        self::assertSame(['1', (string) ($t1 + 3600), (string) $t1], array_values((array) $row()));
        self::assertSame(1, $tally['outcomes'][LearningRefresh::LEFT] ?? 0);
        self::assertStringContainsString(
            'Listing what to learn ran out of time after',
            (string) file_get_contents($this->log)
        );

        // Before the backoff ends the owner is not listed, and the other account is learned.
        self::refresh($setting)->due($t1 + 3599, microtime(true) + $budget);
        self::assertSame([[1, 1], [0, 1]], [$listings(), self::ours($setting)]);

        // The next hour the owner goes first again (checked less recently), and is backed off longer.
        $t2 = $t1 + 3600;
        self::refresh($setting)->due($t2, microtime(true) + $budget);
        self::assertSame([2, 1], $listings());
        self::assertSame(['2', (string) ($t2 + 6 * 3600)], array_slice(array_values((array) $row()), 0, 2));

        // A refresh a person asks for does not wait, and a run without the whole budget is not counted.
        $asked = self::refresh($setting)->account(self::OWNER, $t2 + 60, microtime(true) + $budget, null, null, true);
        self::assertSame(
            [['key' => 'test.threshold', 'subject' => null, 'outcome' => LearningRefresh::LEFT]],
            $asked['results'] ?? null
        );
        self::assertSame([[3, 1], '2'], [$listings(), $row()['failures'] ?? null]);

        // Once it answers in time the record is cleared and the account is learned.
        $setting->slowListingFor = null;
        $t3 = $t2 + 6 * 3600;
        self::refresh($setting)->due($t3, microtime(true) + 30);
        self::assertSame(['0', null, (string) $t3], array_values((array) $row()));
        self::assertSame([1, 1], self::ours($setting));
    }

    /** @return iterable<string, array{bool}> */
    public static function slowListings(): iterable
    {
        yield 'it stops at the deadline' => [false];
        yield 'it answers after it' => [true];
    }

    public function testAListingThatFailsIsBackedOffAndTheOtherSettingsAreLearned(): void
    {
        $broken = new FakeLearnedSetting('test.broken');
        $broken->listingThrows = true;
        $works = new FakeLearnedSetting();
        $t0 = time();
        $run = static fn (int $at, bool $force = false): array => array_column(
            self::refresh($broken, $works)->account(
                self::OWNER,
                $at,
                microtime(true) + 30,
                null,
                null,
                $force
            )['results'] ?? [],
            'outcome',
            'key'
        );
        self::assertSame(['test.broken' => 'error', 'test.threshold' => 'learned'], $run($t0));
        self::assertSame(['test.broken' => 'not_due', 'test.threshold' => 'not_due'], $run($t0 + 3599));
        self::assertSame(1, $broken->listingsFor[self::OWNER]);
        $broken->setVersion(2);
        self::assertSame('error', $run($t0 + 3599)['test.broken'], 'a new version is not held back by the old one');
        self::assertSame('error', $run($t0 + 3600, true)['test.broken']);
        $row = self::one('SELECT status, failures, failure_reason FROM 202_learned_settings'
            . ' WHERE user_id = ' . self::OWNER
            . " AND setting_key = 'test.broken.listing'");
        self::assertSame(['failed', '2', 'the fake listing failed'], array_values((array) $row));
    }

    public function testAReadThatFailsThrowsAndIsNeverTheDefault(): void
    {
        $setting = new FakeLearnedSetting();
        $layer = LearnedSettingsFactory::forConnection(self::conn());
        self::q('RENAME TABLE 202_learned_settings TO 202_learned_settings_away');
        try {
            $layer->resolve(self::OWNER, $setting, Subject::account());
            self::fail('a failed read was answered');
        } catch (\PHPUnit\Framework\AssertionFailedError $f) {
            throw $f;
        } catch (\Throwable $e) {
            self::assertStringContainsString('202_learned_settings', $e->getMessage() . ($e->getPrevious()?->getMessage() ?? ''));
        } finally {
            self::q('RENAME TABLE 202_learned_settings_away TO 202_learned_settings');
        }
        self::q('INSERT INTO 202_learned_settings SET user_id = ' . self::OWNER . ", setting_key = 'test.threshold', subject_kind = 'account',"
            . " subject_id = 0, learner_version = 1, status = 'learned', value_json = '{broken', default_json = '{}', fitted_at = 1");
        $this->expectException(\UnexpectedValueException::class);
        $layer->resolve(self::OWNER, $setting, Subject::account());
    }

    public function testEachAccountReadsOnlyItsOwnRows(): void
    {
        $setting = new FakeLearnedSetting();
        self::refresh($setting)->account(self::OWNER, time(), microtime(true) + 30, null, null, false);
        $layer = LearnedSettingsFactory::forConnection(self::conn());
        self::assertSame(Resolved::LEARNED, $layer->resolve(self::OWNER, $setting, Subject::account())->source);
        self::assertSame(Resolved::DEFAULT, $layer->resolve(self::OTHER, $setting, Subject::account())->source);
        $list = (new LearningController(self::$db, self::OTHER, new Registry([$setting])))->list([]);
        self::assertSame('unchecked', $list['data'][0]['status']);
    }

    public function testHistoryKeepsTheNewestTwentyChanges(): void
    {
        $setting = new FakeLearnedSetting();
        $now = time();
        for ($i = 0; $i < 25; $i++) {
            $setting->learnedThreshold = 5.0 + $i;
            self::refresh($setting)->account(self::OWNER, $now + $i, microtime(true) + 30, null, null, true);
        }
        $rows = self::$db->query('SELECT value_json FROM 202_learned_setting_history WHERE user_id = ' . self::OWNER . ' ORDER BY history_id')
            ->fetch_all(MYSQLI_ASSOC);
        self::assertCount(LearnedSettingStore::HISTORY_KEEP, $rows);
        self::assertSame('{"threshold":10.0}', $rows[0]['value_json'], 'the 6th change is the oldest kept');
        self::assertSame('{"threshold":29.0}', $rows[19]['value_json']);
    }

    public function testAnAccountAnotherSessionIsLearningIsSkipped(): void
    {
        $setting = new FakeLearnedSetting();
        $other = new \mysqli(getenv('P202_TEST_DB_HOST'), (string) (getenv('P202_TEST_DB_USER') ?: 'root'), (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
        $name = LearningLock::name(new Connection($other), self::OWNER);
        self::assertSame('1', $other->query("SELECT GET_LOCK('$name', 0) AS g")->fetch_assoc()['g']);
        try {
            self::assertSame(['ran' => false], self::refresh($setting)->account(self::OWNER, time(), microtime(true) + 30, null, null, true));
            try {
                (new LearningController(self::$db, self::OWNER, new Registry([$setting])))->refresh([]);
                self::fail('a refresh ran under another session\'s lock');
            } catch (ConflictException $e) {
                self::assertSame(409, $e->getCode());
            }
            self::assertSame(0, $setting->calls);
        } finally {
            $other->close();
        }
        FreedLock::await(self::$db, $name);
        self::refresh($setting)->account(self::OWNER, time(), microtime(true) + 30, null, null, true);
        self::assertSame(1, $setting->calls, 'the lock went with the session');
    }

    public function testTheControllerListsRefreshesHoldsAndReleases(): void
    {
        $setting = new FakeLearnedSetting('test.threshold', 1, [Subject::account(), new Subject('ppc_network', self::NETWORK)]);
        $api = new LearningController(self::$db, self::OWNER, new Registry([$setting]));

        $list = $api->list([])['data'];
        self::assertCount(2, $list);
        self::assertSame(['unchecked', 'default', 'Threshold 10'], [$list[0]['status'], $list[0]['source'], $list[0]['describe']]);
        self::assertSame('Search ads', $list[1]['subject']['name']);
        self::assertSame('Expert default: not checked against your data yet.', $list[0]['summary']);

        $refreshed = $api->refresh(['key' => 'test.threshold', 'subject' => ['kind' => 'ppc_network', 'id' => self::NETWORK]])['data'];
        self::assertSame([['key' => 'test.threshold', 'subject' => ['kind' => 'ppc_network', 'id' => self::NETWORK], 'outcome' => 'learned']], $refreshed['results']);
        self::assertCount(1, $refreshed['learning']);
        $entry = $refreshed['learning'][0];
        self::assertSame(['learned', 'learned', 'Threshold 7.5', 'Threshold 10'], [$entry['status'], $entry['source'], $entry['describe'], $entry['expert_default_describe']]);
        self::assertSame('Learned from your data (from 1,240 sales over 90 days); on 26 past weeks its absolute error was 31% lower than the expert default\'s.', $entry['summary']);

        $held = $api->hold(['key' => 'test.threshold', 'subject' => ['kind' => 'ppc_network', 'id' => self::NETWORK]])['data'];
        self::assertSame([true, 'held_default', 'default', true, ['threshold' => 10.0]], [$held['changed'], $held['status'], $held['source'], $held['held'], $held['value']]);
        self::assertSame(1240, $held['evidence']['count'], 'what was found is kept beside the hold');

        $released = $api->release(['key' => 'test.threshold', 'subject' => ['kind' => 'ppc_network', 'id' => self::NETWORK]])['data'];
        self::assertSame([true, true, 'learned', 'learned'], [$released['changed'], $released['relearned'], $released['outcome'], $released['source']]);

        $all = $api->refresh([])['data']['results'];
        self::assertSame(['learned', 'learned'], array_column($all, 'outcome'));
    }

    public function testTheControllerRefusesWhatItCannotRead(): void
    {
        $setting = new FakeLearnedSetting();
        $api = new LearningController(self::$db, self::OWNER, new Registry([$setting]));
        foreach ([
            'unknown key' => [fn () => $api->refresh(['key' => 'nope']), 'key'],
            'unknown field' => [fn () => $api->refresh(['subjct' => []]), 'subjct'],
            'subject not an object' => [fn () => $api->hold(['key' => 'test.threshold', 'subject' => 'account']), 'subject'],
            'subject id as text' => [fn () => $api->hold(['key' => 'test.threshold', 'subject' => ['kind' => 'account', 'id' => '0']]), 'subject.id'],
            'subject kind unknown' => [fn () => $api->hold(['key' => 'test.threshold', 'subject' => ['kind' => 'keyword', 'id' => 3]]), 'subject.kind'],
            'subject extra key' => [fn () => $api->hold(['key' => 'test.threshold', 'subject' => ['kind' => 'account', 'id' => 0, 'name' => 'x']]), 'subject.name'],
            'hold without subject' => [fn () => $api->hold(['key' => 'test.threshold']), 'subject'],
            'release without key' => [fn () => $api->release(['subject' => ['kind' => 'account', 'id' => 0]]), 'key'],
            'a query parameter' => [fn () => $api->list(['key' => 'x']), 'key'],
        ] as $case => [$call, $field]) {
            try {
                $call();
                self::fail("$case was accepted");
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->getFieldErrors(), $case);
            }
        }
        try {
            $api->hold(['key' => 'test.threshold', 'subject' => ['kind' => 'ppc_network', 'id' => self::NETWORK]]);
            self::fail('a subject the setting does not learn was held');
        } catch (NotFoundException) {
            self::assertNull(self::one('SELECT status FROM 202_learned_settings WHERE user_id = ' . self::OWNER));
        }
    }

    public function testTheAccountPurgeRemovesItsLearnedRows(): void
    {
        $statements = UserDataPurge::statements();
        self::assertContains('DELETE FROM 202_learned_settings WHERE user_id = ?', $statements);
        self::assertContains('DELETE FROM 202_learned_setting_history WHERE user_id = ?', $statements);
    }

    public function testTheInstalledRegistryBuildsEveryListedSetting(): void
    {
        $registry = Registry::installed();
        self::assertCount(count(Registry::SETTINGS), $registry->all());
        self::assertNotContains(FakeLearnedSetting::class, Registry::SETTINGS, 'the test fake is never registered');
        self::assertSame(LearnedStatus::ALL, ['learned', 'default', 'thin', 'failed', 'held_default']);
    }
}
