<?php

declare(strict_types=1);

namespace Tests\Report\Budget;

use Api\V3\Controllers\BudgetCurvesController;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Report\Budget\BreakEven;
use Prosper202\Report\Budget\BudgetPlanner;

/**
 * GET /reports/budget-curves on a real server, through the real reports
 * (CLAUDE.md #9): three traffic source accounts' daily spend, sales and
 * revenue written to 202_dataengine at noon in the account's zone, and the
 * answer must be the plan BudgetPlanner makes from those same days. Another
 * account's rows on the same days, and this account's clicks with no source,
 * must change nothing.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes users 7701 and 7702's rows.
 *
 * @group integration
 */
final class BudgetCurvesIntegrationTest extends TestCase
{
    private const USER = 7701;
    private const OTHER = 7702;
    private const ZONE = 'America/New_York';
    /**
     * 2025-12-15 03:00 UTC, still 2025-12-14 in New York: yesterday there is
     * 2025-12-13, a day before UTC's, so a window read in UTC is caught.
     */
    private const NOW = 1765767600;
    /** 2025-12-13, as a day number. */
    private const YESTERDAY = 20435;

    private const STRICT = "SET SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,"
        . "ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'";

    private const SOURCES = [
        ['name' => 'bc Brand', 'spend' => 520.0, 'sales' => 34.0, 'bend' => 0.2, 'value' => 96.0],
        ['name' => 'bc Generic', 'spend' => 380.0, 'sales' => 12.0, 'bend' => 0.85, 'value' => 104.0],
        ['name' => 'bc PMax', 'spend' => 450.0, 'sales' => 11.0, 'bend' => 0.7, 'value' => 92.0],
    ];

    private static ?\mysqli $db = null;

    /** @var list<array{name: string, days: list<array{d: int, spend: float, conv: float, rev: float}>}> */
    private static array $groups = [];

    /** @var array<string, int> name => ppc_account_id */
    private static array $accounts = [];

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
        $db->query(self::STRICT);
        self::$db = $db;
        self::seed();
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
    }

    private static function q(string $sql): void
    {
        if (self::$db->query($sql) === false) {
            throw new \RuntimeException(self::$db->error . ' in ' . $sql);
        }
    }

    private static function cleanUp(): void
    {
        foreach ([self::USER, self::OTHER] as $u) {
            self::$db->query("DELETE FROM 202_dataengine WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_ppc_accounts WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_users WHERE user_id = $u");
        }
        self::$accounts = [];
    }

    private static function seed(): void
    {
        self::cleanUp();
        foreach ([self::USER, self::OTHER] as $u) {
            self::q("INSERT INTO 202_users SET user_id = $u, user_name = 'bc$u', user_email = 'bc$u@example.com',"
                . " user_dash_email = '', user_pass = 'x', user_timezone = '" . self::ZONE . "',"
                . " user_time_register = 0, install_hash = '', user_hash = ''");
        }
        $yesterday = self::YESTERDAY;
        self::$groups = (new BudgetDays(6))->make(self::SOURCES, 42, $yesterday - 41);
        $zone = new \DateTimeZone(self::ZONE);
        $click = 0;
        $row = static function (
            int $user,
            int $account,
            int $day,
            float $spend,
            float $conv,
            float $rev
        ) use (
            &$click,
            $zone
        ): void {
            $click++;
            $midnight = \DateTimeImmutable::createFromFormat('!Y-m-d', gmdate('Y-m-d', $day * 86400), $zone);
            $noon = $midnight->setTime(12, 0)->getTimestamp();
            self::q("INSERT INTO 202_dataengine SET user_id = $user, click_id = " . (770000 + $click)
                . ", click_time = $noon, ppc_account_id = $account, keyword_id = 0, clicks = 10,"
                . ' landing_page_id = 0, ip_id = 0, click_referer_site_url_id = 0, device_id = 0, c1_id = 0,'
                . ' utm_source_id = 0, rotator_id = 0, rule_id = 0,'
                . ' click_out = 10, leads = ' . (int) $conv . ', click_lead = 0, click_filtered = 0, click_bot = 0,'
                . " payout = 0, income = $rev, cost = $spend");
        };
        foreach (self::$groups as $g) {
            self::q('INSERT INTO 202_ppc_accounts SET user_id = ' . self::USER
                . ", ppc_network_id = 1, ppc_account_name = '{$g['name']}', ppc_account_time = 1");
            $id = (int) self::$db->insert_id;
            self::$accounts[$g['name']] = $id;
            foreach ($g['days'] as $r) {
                $row(self::USER, $id, $r['d'], $r['spend'], $r['conv'], $r['rev']);
            }
        }
        // Another account's rows on the same source ids and days, and this
        // account's clicks with no source: neither is a source to plan.
        $first = reset(self::$accounts);
        for ($d = $yesterday - 41; $d <= $yesterday; $d++) {
            $row(self::OTHER, $first, $d, 5000.0, 1.0, 1.0);
            $row(self::USER, 0, $d, 700.0, 30.0, 3000.0);
        }
        // Today's spend (not over yet), which the window leaves out.
        $row(self::USER, $first, $yesterday + 1, 99999.0, 0.0, 0.0);
    }

    private function controller(): BudgetCurvesController
    {
        return new BudgetCurvesController(self::$db, self::USER, null, self::NOW);
    }

    public function testTheAnswerIsThePlanOfTheStoredDays(): void
    {
        $answer = $this->controller()->curves([]);

        self::assertSame(self::ZONE, $answer['timezone']);
        self::assertSame(
            ['from' => '2025-11-02', 'to' => '2025-12-13', 'days' => 42, 'recent_days' => 7],
            $answer['window']
        );

        $groups = self::$groups;
        $spent = static fn (array $g): float => array_sum(array_column($g['days'], 'spend'));
        usort($groups, static fn (array $a, array $b): int => $spent($b) <=> $spent($a));
        $plan = BudgetPlanner::plan($groups, self::YESTERDAY, true, ['weekdays' => true]);

        $byName = array_column($answer['data'], null, 'name');
        $names = array_keys(self::$accounts);
        self::assertSame($names, array_values(array_intersect($names, array_keys($byName))));
        self::assertCount(3, $byName, 'only this account\'s sources; the clicks with none are not a source');
        foreach ($plan['camps'] as $c) {
            $row = $byName[$c['name']];
            self::assertSame(self::$accounts[$c['name']], $row['id']);
            self::assertSame(42, $row['spend_days']);
            self::assertEqualsWithDelta(
                $c['spend'],
                $row['spend'],
                0.01,
                'spend as stored, another account\'s left out'
            );
            self::assertEqualsWithDelta($c['cur'], $row['today'], 1e-6);
            self::assertEqualsWithDelta($c['base'], $row['at_budget'], 1e-6);
            // only a move changes a source's budget
            self::assertEqualsWithDelta(BudgetPlanner::worthMoving($plan) ? $c['next'] : $c['base'], $row['new'], 1e-6);
            // held to the default break-even, revenue back per dollar of 1
            $even = BreakEven::spend($c['curve'], 1.0);
            self::assertEqualsWithDelta($even, $row['break_even_spend'], $even * 1e-9, $c['name']);
            $chance = BreakEven::chancePays($c['fit'], $c['cur'], 1.0);
            $average = $c['y'] / $c['spend'];
            $own = null;
            if (BreakEven::cutNeedsOwnDays(BreakEven::action($chance), $average, 1.0)) {
                $ownFit = BudgetPlanner::ownFit($c['days'], 'rev', $c['prior'], true);
                $own = $ownFit === null ? null : BreakEven::chancePays($ownFit, $c['cur'], 1.0);
            }
            self::assertSame(BreakEven::decide($chance, $own, $average, 1.0), $row['action'], $c['name']);
        }
        self::assertSame(['basis' => 'return', 'value' => 1.0, 'source' => 'default'], $answer['break_even']);
        self::assertContains($answer['advice'], BudgetCurvesController::ADVICE);
        self::assertEqualsWithDelta($plan['gain'], $answer['gain'], 1e-6);
        self::assertSame(BudgetPlanner::worthMoving($plan) ? 'move' : 'keep', $answer['verdict']);
        json_encode($answer, JSON_THROW_ON_ERROR);
    }

    public function testCampaignsAndFiltersReadTheSameRows(): void
    {
        $first = reset(self::$accounts);
        $answer = $this->controller()->curves(['ppc_account_id' => (string) $first]);
        self::assertSame([$first], array_column($answer['data'], 'id'), 'the request\'s source filter holds');
        self::assertSame('not_enough', $answer['verdict'], 'one curve has nothing to move budget to');
    }

    public function testAWindowGivenInDaysIsTheAccountsDays(): void
    {
        $answer = $this->controller()->curves(['time_from' => '2025-11-14', 'time_to' => '2025-12-15']);
        self::assertSame(
            ['from' => '2025-11-14', 'to' => '2025-12-13', 'days' => 30, 'recent_days' => 7],
            $answer['window']
        );
        foreach ($answer['data'] as $row) {
            self::assertSame(30, $row['spend_days']);
        }
    }
}
