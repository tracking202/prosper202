<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue\Learning;

use Api\V3\Controllers\FatigueController;
use Api\V3\Exception\ConflictException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Report\Fatigue\FatigueModel;
use Prosper202\Report\Fatigue\Learning\FatigueLearner;
use Prosper202\Report\Fatigue\Learning\FatigueLearningLock;
use Prosper202\Report\Fatigue\Learning\FatigueLearningStore;
use Prosper202\Spend\SpendLedger;

/**
 * Learning on a real server (CLAUDE.md #9, #10): a simulated account's days,
 * written to the spend ledger, are read back as the days the learner is
 * handed, learned and stored for the account alone, and GET
 * /reports/fatigue reads with what was learned; one learning per account
 * runs at a time (FatigueLearningLock).
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes users 6501 and 6502's rows.
 *
 * @group integration
 */
final class FatigueLearningIntegrationTest extends TestCase
{
    private const int USER = 6501;
    private const int OTHER = 6502;

    /** Accounts with only a stored learning: one malformed, one deleted, one switched off. */
    private const int BROKEN = 6503;
    private const int DELETED = 6504;
    private const int INACTIVE = 6505;
    private const string ZONE = 'America/New_York';
    private const int HISTORY = 120;

    private static ?\mysqli $db = null;

    /** The simulated account's history as written, shifted to end yesterday. */
    private static array $history = [];

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) {'
                . ' return $sql === null ? null : $dbOrSql->query($sql); }');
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
        $db->query("SET SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,"
            . "ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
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
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::cleanUp();
        self::seed();
    }

    public function testTheLedgersDaysAreLearnedAsTheLearnerWouldLearnThemAndStoredForTheAccount(): void
    {
        $store = self::store();
        // Both accounts showed impressions this month and neither has learned.
        self::assertSame([self::USER, self::OTHER], array_values(array_intersect($store->due(time(), 1000), [self::USER, self::OTHER])));
        $controller = new FatigueController(self::$db, self::USER);
        $now = time();
        self::assertTrue($controller->learnInto($store, $now));

        $stored = $store->find(self::USER, FatigueLearningStore::LEDGER);
        self::assertNotNull($stored);
        self::assertSame($now, $stored['learned_at']);
        self::assertSame([self::$history['first'], self::$history['last']], [$stored['history_from'], $stored['history_to']]);
        // The SQL hands the learner the days written: the same answer as learning them directly with the
        // install's other accounts' observations (none of them this account's).
        $pool = $store->observations(FatigueLearningStore::LEDGER, self::USER);
        self::assertArrayNotHasKey(self::USER, $pool);
        $direct = FatigueLearner::conclude(FatigueLearner::observe(self::$history, null), $pool, self::USER);
        // Every ad of this ledger fits the ad-days a learning reads (FatigueController::AD_DAYS_MAX).
        $direct['replay']['ads_truncated'] = false;
        self::assertSame(self::normal($direct), self::normal($stored['learned']));
        self::assertNull($store->find(self::OTHER, FatigueLearningStore::LEDGER), 'the other account learned nothing');
        self::assertNotContains(self::USER, $store->due($now, 1000), 'learned this week');
        self::q('UPDATE 202_fatigue_learning SET learned_at = ' . ($now - 8 * 86400) . ' WHERE user_id = ' . self::USER);
        self::assertContains(self::USER, $store->due($now, 1000), 'due again after a week');
    }

    public function testALedgerKnownByTheHourIsLearnedWithEachDaysHours(): void
    {
        // Each ad-day written as two hours: 09:00 clicks at 1.2 times the 21:00 rate's 0.7. The first ad
        // moves most of its impressions to 21:00 for its last 40 days; the day's totals are as before.
        $zone = new \DateTimeZone(self::ZONE);
        $at = static function (int $day, int $hour) use ($zone): int {
            return \DateTimeImmutable::createFromFormat('!Y-m-d H:i', gmdate('Y-m-d', $day * 86400) . sprintf(' %02d:00', $hour), $zone)
                ->getTimestamp();
        };
        self::q('DELETE FROM 202_spend_ledger WHERE user_id = ' . self::USER);
        $rows = [];
        $split = [];
        $moved = self::$history['ads'][0]['name'];
        foreach (self::$history['ads'] as $ad) {
            foreach ($ad['days'] as $r) {
                $late = $ad['name'] === $moved && $r['d'] > self::$history['last'] - 40 ? 0.8 : 0.4;
                $i21 = (int) round($r['impr'] * $late);
                $i9 = $r['impr'] - $i21;
                $c9 = (int) round($r['clicks'] * $i9 * 1.2 / ($i9 * 1.2 + $i21 * 0.7));
                $c21 = $r['clicks'] - $c9;
                $spend9 = round($r['spend'] * $i9 / max(1, $r['impr']), 2);
                foreach ([[9, $i9, $c9, $spend9], [21, $i21, $c21, round($r['spend'] - $spend9, 2)]] as [$h, $i, $c, $sp]) {
                    $rows[] = ['platform' => 'meta', 'account_ref' => 'act_1', 'campaign_ref' => 'cmp_1', 'ad_group_ref' => null,
                        'ad_ref' => $ad['name'], 'hour_start' => $at($r['d'], $h), 'impressions' => $i, 'clicks' => $c,
                        'spend' => number_format($sp, 2, '.', ''), 'currency' => 'USD'];
                }
                $split[$ad['name']][$r['d']] = [9 => $i9, 21 => $i21];
            }
        }
        $ledger = new SpendLedger(new Connection(self::$db));
        foreach (array_chunk($rows, 2000) as $chunk) {
            [$parsed, $errors] = $ledger->parse(self::USER, $chunk);
            self::assertSame([], $errors);
            $ledger->write(self::USER, $parsed);
        }
        // Each day's mix as the report reads it: the account's clicks per impression by hour (FatigueModel::hourProfile).
        $byHour = [9 => [0, 0], 21 => [0, 0]];
        foreach ($rows as $row) {
            $h = (int) (new \DateTimeImmutable('@' . $row['hour_start']))->setTimezone($zone)->format('G');
            $byHour[$h][0] += $row['impressions'];
            $byHour[$h][1] += $row['clicks'];
        }
        $profile = array_map(static fn (float $p): float => (float) sprintf('%.15e', $p), FatigueModel::hourProfile($byHour));
        $history = self::$history;
        foreach ($history['ads'] as $k => $ad) {
            foreach ($ad['days'] as $j => $r) {
                $i = $split[$ad['name']][$r['d']];
                $history['ads'][$k]['days'][$j]['mix'] = ($i[9] * $profile[9] + $i[21] * $profile[21]) / $r['impr'];
            }
        }

        $store = self::store();
        self::assertTrue((new FatigueController(self::$db, self::USER))->learnInto($store, time()));
        $stored = $store->find(self::USER, FatigueLearningStore::LEDGER)['learned'];
        $pool = $store->observations(FatigueLearningStore::LEDGER, self::USER);
        $byHours = FatigueLearner::conclude(FatigueLearner::observe($history, null), $pool, self::USER);
        $byHours['replay']['ads_truncated'] = false;
        $byDays = FatigueLearner::conclude(FatigueLearner::observe(self::$history, null), $pool, self::USER);
        self::assertEqualsWithDelta(self::normal($byHours), self::normal($stored), 1e-9, 'learned with each day\'s hours');
        // Read by its days, the moved ad's move is wear: the record, the labels' noise and the observation differ.
        self::assertNotEquals(self::normal($byDays)['default_record'], self::normal($stored)['default_record']);
        self::assertNotEquals($byDays['extra_variation'], $stored['extra_variation']);
        self::assertNotEquals(self::normal($byDays)['observation'], self::normal($stored)['observation']);
    }

    public function testALearningPoolsTheOtherAccountsObservationsAndNothingElseOfThem(): void
    {
        $store = self::store();
        $other = [
            'raw' => ['samples' => 60, 'lphi' => [log(4.0), 0.002], 'tau2' => [0.0009, 1e-7], 'weekday' => null, 'phi_weight' => 12.0],
            'forecasts' => [[3.0, 9.0, 5.0], [4.0, INF, INF]],
        ];
        $store->save(self::OTHER, FatigueLearningStore::LEDGER, ['version' => FatigueLearner::VERSION, 'basis' => 'default',
            'secret' => 'their_ad', 'observation' => $other], 10, 20, time());
        $pool = $store->observations(FatigueLearningStore::LEDGER, self::USER);
        self::assertSame(self::normal($other), self::normal($pool[self::OTHER]), 'the observation alone, infinities kept');
        self::assertSame([], $store->observations(FatigueLearningStore::LEDGER, self::OTHER), 'never the account\'s own');

        self::assertTrue((new FatigueController(self::$db, self::USER))->learnInto($store, time()));
        $mine = $store->find(self::USER, FatigueLearningStore::LEDGER)['learned'];
        self::assertSame(2, $mine['prior']['accounts']);
        self::assertStringNotContainsString('their_ad', (string) json_encode(self::normal($mine)));
        self::assertSame([self::USER], array_keys($store->observations(FatigueLearningStore::LEDGER, self::OTHER)));
    }

    public function testAnotherAccountsMalformedRowIsLeftOutAndLoggedAndADeletedOrSwitchedOffAccountIsNotPooled(): void
    {
        $store = self::store();
        $good = [
            'raw' => ['samples' => 60, 'lphi' => [log(4.0), 0.002], 'tau2' => [0.0009, 1e-7], 'weekday' => null, 'phi_weight' => 12.0],
            'forecasts' => [[3.0, 9.0, 5.0]],
        ];
        foreach ([self::BROKEN, self::DELETED, self::INACTIVE] as $u) {
            self::q("INSERT INTO 202_users SET user_id = $u, user_name = 'lrn$u', user_email = 'lrn$u@example.com',"
                . " user_dash_email = '', user_pass = 'x', user_timezone = '" . self::ZONE . "',"
                . " user_time_register = 0, install_hash = '', user_hash = '',"
                . ' user_active = ' . ($u === self::INACTIVE ? 0 : 1) . ', user_deleted = ' . ($u === self::DELETED ? 1 : 0));
        }
        foreach ([self::OTHER, self::BROKEN, self::DELETED, self::INACTIVE] as $u) {
            $store->save($u, FatigueLearningStore::LEDGER, ['version' => FatigueLearner::VERSION, 'basis' => 'default',
                'observation' => $good], 10, 20, time());
        }
        // A stored learning of this version whose forecasts are not numbers.
        self::q("UPDATE 202_fatigue_learning SET result = JSON_SET(result, '$.observation.forecasts[0][2]', 'soon')"
            . ' WHERE user_id = ' . self::BROKEN);

        $log = tempnam(sys_get_temp_dir(), 'fatigue-pool-log-');
        $previous = ini_set('error_log', $log);
        try {
            $pool = $store->observations(FatigueLearningStore::LEDGER, self::USER);
            $logged = (string) file_get_contents($log);
            // The account's own learning pools the good row, and logs the malformed one once more.
            self::assertTrue((new FatigueController(self::$db, self::USER))->learnInto($store, time()));
            $loggedByLearning = substr((string) file_get_contents($log), strlen($logged));
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
        self::assertSame([self::OTHER], array_keys($pool), 'the good row alone: not the malformed, deleted or switched-off');
        self::assertSame(self::normal($good), self::normal($pool[self::OTHER]));
        self::assertSame(1, substr_count($logged, 'p202 fatigue learning:'), $logged);
        self::assertStringContainsString('account ' . self::BROKEN . '\'s stored learning is left out', $logged);
        self::assertStringContainsString('its observation.forecasts is malformed', $logged);
        self::assertStringNotContainsString('soon', $logged, 'the field, never its value');

        self::assertSame(1, substr_count($loggedByLearning, 'account ' . self::BROKEN . '\'s stored learning is left out'));
        self::assertSame(2, $store->find(self::USER, FatigueLearningStore::LEDGER)['learned']['prior']['accounts']);
        // The account's own malformed row is still refused: that one its owner can have learned again.
        self::q("UPDATE 202_fatigue_learning SET result = '{not json' WHERE user_id = " . self::USER);
        try {
            $store->find(self::USER, FatigueLearningStore::LEDGER);
            self::fail('the account\'s own broken row was read as no learning');
        } catch (\UnexpectedValueException $e) {
            self::assertStringContainsString('not JSON', $e->getMessage());
        }
    }

    public function testTheReportReadsWithWhatWasLearned(): void
    {
        $before = (new FatigueController(self::$db, self::USER))->fatigue([]);
        self::assertSame('ad', $before['by']);
        self::assertSame(['applies' => true, 'status' => 'not_learned'], array_slice($before['learning'], 0, 2));

        $answer = (new FatigueController(self::$db, self::USER))->learn([]);
        self::assertSame('learned', $answer['learning']['status']);
        $after = (new FatigueController(self::$db, self::USER))->fatigue([]);
        self::assertSame($answer['learning'], $after['learning']);
        self::assertContains($after['learning']['basis'], ['default', 'account']);
        self::assertSame(
            array_column($before['data'], 'name'),
            array_column($after['data'], 'name'),
            'learning changes how ads are judged, not which are read'
        );
        foreach ($after['data'] as $row) {
            if ($row['crosses_target'] !== null) {
                self::assertArrayHasKey('learned', $row['crosses_target']);
            }
        }
        // A click dimension is not what was learned.
        $byUtm = (new FatigueController(self::$db, self::USER))->fatigue(['by' => 'utm_content']);
        self::assertSame(['applies' => false, 'status' => 'not_applicable'], array_slice($byUtm['learning'], 0, 2));
        // The other account has no learning of its own, and is shown none.
        $other = (new FatigueController(self::$db, self::OTHER))->fatigue([]);
        self::assertSame('not_learned', $other['learning']['status']);
    }

    public function testOneLearningPerAccountRunsAtATimeAndASecondIsToldWhichHoldsIt(): void
    {
        $conn = new Connection(self::$db);
        $name = FatigueLearningLock::name($conn, self::USER);
        self::assertNotSame($name, FatigueLearningLock::name($conn, self::OTHER), 'each account its own lock');
        self::assertLessThanOrEqual(64, strlen($name));
        // Another session (another request, or the cron job) is learning this account.
        $holder = self::connect();
        try {
            self::assertSame('1', self::one($holder, "SELECT GET_LOCK('$name', 0)"));
            $holderId = (int) self::one($holder, 'SELECT CONNECTION_ID()');
            try {
                (new FatigueController(self::$db, self::USER))->learn([]);
                self::fail('a second learning of the account ran');
            } catch (ConflictException $e) {
                self::assertSame(409, $e->getCode());
                self::assertStringContainsString("already running (lock $name, held by database connection $holderId)", $e->getMessage());
                self::assertSame(['job' => 'fatigue_learning', 'lock' => $name, 'holder_connection_id' => $holderId], $e->getDetails());
            }
            $store = self::store();
            self::assertNull($store->find(self::USER, FatigueLearningStore::LEDGER), 'nothing learned');
            // The cron job's path is refused the same way, and another account is not held up.
            $cron = (new FatigueController(self::$db, self::USER))->learnExclusive($conn, $store, time());
            self::assertSame(['ran' => false, 'lock' => $name, 'holder' => $holderId], $cron);
            $other = (new FatigueController(self::$db, self::OTHER))->learnExclusive($conn, $store, time());
            self::assertTrue($other['ran']);
        } finally {
            $holder->close();
        }
        // Its session gone, the lock is free: the learning runs, and lets the lock go after.
        $answer = (new FatigueController(self::$db, self::USER))->learn([]);
        self::assertSame('learned', $answer['learning']['status']);
        self::assertSame('1', self::one(self::$db, "SELECT IS_FREE_LOCK('$name')"));
    }

    public function testTheStoreKeepsInfinitiesAndRefusesAnotherVersionOrABrokenRow(): void
    {
        $store = self::store();
        $learned = ['version' => FatigueLearner::VERSION, 'basis' => 'default',
            'warnings' => ['calibrated' => ['lo' => -INF, 'hi' => INF, 'bias' => 0.25]]];
        $store->save(self::OTHER, FatigueLearningStore::LEDGER, $learned, 10, 20, 1000);
        $back = $store->find(self::OTHER, FatigueLearningStore::LEDGER);
        self::assertSame(-INF, $back['learned']['warnings']['calibrated']['lo']);
        self::assertSame(INF, $back['learned']['warnings']['calibrated']['hi']);
        self::assertSame(0.25, $back['learned']['warnings']['calibrated']['bias']);

        self::q('UPDATE 202_fatigue_learning SET learner_version = learner_version + 1 WHERE user_id = ' . self::OTHER);
        self::assertNull($store->find(self::OTHER, FatigueLearningStore::LEDGER), 'another version is learned again');
        self::q('UPDATE 202_fatigue_learning SET learner_version = ' . FatigueLearner::VERSION
            . ", result = '{not json' WHERE user_id = " . self::OTHER);
        try {
            $store->find(self::OTHER, FatigueLearningStore::LEDGER);
            self::fail('a broken row was read as no learning');
        } catch (\UnexpectedValueException $e) {
            self::assertStringContainsString('not JSON', $e->getMessage());
        }
        try {
            $store->save(self::OTHER, FatigueLearningStore::LEDGER, ['version' => FatigueLearner::VERSION, 'basis' => 'default', 'x' => NAN], 1, 2, 3);
            self::fail('a NAN was stored');
        } catch (\UnexpectedValueException $e) {
            self::assertStringContainsString('not a number', $e->getMessage());
        }
    }

    private static function connect(): \mysqli
    {
        return mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
    }

    private static function one(\mysqli $db, string $sql): ?string
    {
        $res = $db->query($sql);
        if (!$res instanceof \mysqli_result) {
            throw new \RuntimeException($db->error . ' in ' . $sql);
        }
        $row = $res->fetch_row();

        return $row === null || $row[0] === null ? null : (string) $row[0];
    }

    private static function store(): FatigueLearningStore
    {
        return new FatigueLearningStore(new Connection(self::$db));
    }

    /** INF as a string, so answers compare. */
    private static function normal(array $learned): array
    {
        array_walk_recursive($learned, static function (mixed &$v): void {
            if (is_float($v) && !is_finite($v)) {
                $v = $v > 0 ? 'INF' : '-INF';
            }
        });

        return $learned;
    }

    private static function q(string $sql): void
    {
        if (self::$db->query($sql) === false) {
            throw new \RuntimeException(self::$db->error . ' in ' . $sql);
        }
    }

    private static function cleanUp(): void
    {
        foreach ([self::USER, self::OTHER, self::BROKEN, self::DELETED, self::INACTIVE] as $u) {
            self::q("DELETE FROM 202_fatigue_learning WHERE user_id = $u");
            self::q("DELETE FROM 202_spend_ledger WHERE user_id = $u");
            self::q("DELETE FROM 202_users_pref WHERE user_id = $u");
            self::q("DELETE FROM 202_users WHERE user_id = $u");
        }
    }

    /**
     * Both accounts; the first with a simulated account's last HISTORY days
     * in its ledger, each ad's day at local noon, ending yesterday; the
     * second with one ad's day, so it is read but has nothing learned.
     */
    private static function seed(): void
    {
        foreach ([self::USER, self::OTHER] as $u) {
            self::q("INSERT INTO 202_users SET user_id = $u, user_name = 'lrn$u', user_email = 'lrn$u@example.com',"
                . " user_dash_email = '', user_pass = 'x', user_timezone = '" . self::ZONE . "',"
                . " user_time_register = 0, install_hash = '', user_hash = '', user_active = 1, user_deleted = 0");
            self::q("INSERT INTO 202_users_pref SET user_id = $u, user_account_currency = 'USD'");
        }
        $zone = new \DateTimeZone(self::ZONE);
        $yesterday = (new \DateTimeImmutable('today', $zone))->modify('-1 day');
        $lastDay = intdiv(\DateTimeImmutable::createFromFormat('!Y-m-d', $yesterday->format('Y-m-d'), new \DateTimeZone('UTC'))
            ->getTimestamp(), 86400);
        $account = FatigueSimulator::account('steady', 433243);
        $sim = FatigueEvaluation::history($account, self::HISTORY);
        $shift = $lastDay - $sim['last'];
        $noonOf = static function (int $day) use ($zone): int {
            $date = gmdate('Y-m-d', $day * 86400);
            $noon = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', "$date 12:00", $zone);

            return $noon->getTimestamp();
        };
        $rows = [];
        $ads = [];
        foreach ($sim['ads'] as $ad) {
            $days = [];
            foreach ($ad['days'] as $r) {
                $d = $r['d'] + $shift;
                $rows[] = ['platform' => 'meta', 'account_ref' => 'act_1', 'campaign_ref' => 'cmp_1', 'ad_group_ref' => null,
                    'ad_ref' => $ad['name'], 'hour_start' => $noonOf($d), 'impressions' => (int) $r['impr'],
                    'clicks' => (int) $r['clicks'], 'spend' => number_format((float) $r['spend'], 2, '.', ''),
                    'currency' => 'USD'];
                $days[] = ['d' => $d, 'impr' => (int) $r['impr'], 'clicks' => (int) $r['clicks'],
                    'spend' => round((float) $r['spend'], 2), 'conv' => 0, 'revenue' => 0.0];
            }
            if ($days !== []) {
                $ads[] = ['name' => $ad['name'], 'days' => $days];
            }
        }
        $ledger = new SpendLedger(new Connection(self::$db));
        foreach (array_chunk($rows, 2000) as $chunk) {
            [$parsed, $errors] = $ledger->parse(self::USER, $chunk);
            self::assertSame([], $errors);
            $ledger->write(self::USER, $parsed);
        }
        [$parsed, $errors] = $ledger->parse(self::OTHER, [['platform' => 'meta', 'account_ref' => 'act_2',
            'campaign_ref' => 'cmp_2', 'ad_group_ref' => null, 'ad_ref' => 'their_ad', 'hour_start' => $noonOf($lastDay),
            'impressions' => 1000, 'clicks' => 10, 'spend' => '5.00', 'currency' => 'USD']]);
        self::assertSame([], $errors);
        $ledger->write(self::OTHER, $parsed);
        // The ledger reads its ads by impressions, most first, then by name.
        $impr = static fn (array $a): int => array_sum(array_column($a['days'], 'impr'));
        usort($ads, static fn (array $a, array $b): int => [$impr($b), $a['name']] <=> [$impr($a), $b['name']]);
        self::$history = ['ads' => $ads, 'has_spend' => true, 'has_conv' => false,
            'first' => $sim['first'] + $shift, 'last' => $lastDay];
    }
}
