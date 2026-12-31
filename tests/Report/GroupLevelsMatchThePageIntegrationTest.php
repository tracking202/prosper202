<?php

declare(strict_types=1);

namespace Tests\Report;

use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\LedgerReportSql;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\Ledger\SourceRef;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Spend\SpendLedger;

/**
 * GET /reports/groups answers what Overview › Group Overview shows at the
 * levels that split a click by its conversions (Goal / source, Match method,
 * Transaction ID) and at Rotator Rule Redirect: the page's own query and tree
 * (ReportSummaryForm) and the controller run on one fixture, whose
 * conversions the real repository wrote, and every group is compared.
 *
 * The fixture has the clicks a plain join onto the conversions would count
 * wrong: one with a sale and three goal outcomes, one with no goal, one
 * reversed, one that never converted, and a lead from before the ledger.
 *
 * @group integration
 */
final class GroupLevelsMatchThePageIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 5741;
    private const OTHER = 5742;
    private const T = 1767225600;
    private const CLICK = 574100;
    /** T and the hour after it, as the query string sends them. */
    private const WINDOW = ['time_from' => '1767225600', 'time_to' => '1767229200'];

    /** @var array<string, int> */
    private static array $ids = [];

    /** @var list<array<string, int|float|string>> */
    private static array $reportRows = [];

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        require_once dirname(__DIR__, 2) . '/202-config/ReportSummaryForm.class.php';
        if (!class_exists('DB', false)) {
            eval('class DB { public static $conn; public static function getInstance() { return new self(); }'
                . ' public function getConnection() { return self::$conn; } }');
        }
        if (!class_exists('DataEngine', false)) {
            eval('class DataEngine { public function setDirtyHour($id) {}'
                . ' public function getSummary($s, $e, $p, $u = 1, $up = false, $n = false) { return ""; } }');
        }
        self::q("SET SESSION sql_mode = ''");
        self::cleanUp();
        self::seed();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            // A page's tree refers to itself, and its spend ledger clears its tables when it goes.
            gc_collect_cycles();
            self::q("SET SESSION sql_mode = ''");
            self::cleanUp();
            self::$db->close();
        }
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
        \DB::$conn = self::$db;
        $_SESSION['publisher'] = true;
        $_SESSION['user_own_id'] = self::USER;
    }

    private static function cleanUp(): void
    {
        $users = self::USER . ', ' . self::OTHER;
        $clicks = 'BETWEEN ' . self::CLICK . ' AND ' . (self::CLICK + 99);
        self::q("DELETE FROM 202_variable_sets2 WHERE variable_set_id $clicks");
        self::q('DELETE cv FROM 202_custom_variables cv JOIN 202_ppc_network_variables v ON v.ppc_variable_id = cv.ppc_variable_id'
            . " JOIN 202_ppc_networks n ON n.ppc_network_id = v.ppc_network_id WHERE n.user_id IN ($users)");
        self::q("DELETE v FROM 202_ppc_network_variables v JOIN 202_ppc_networks n ON n.ppc_network_id = v.ppc_network_id WHERE n.user_id IN ($users)");
        self::q('DELETE d FROM 202_rotator_rules_redirects d JOIN 202_rotator_rules r ON r.id = d.rule_id'
            . " JOIN 202_rotators o ON o.id = r.rotator_id WHERE o.user_id IN ($users)");
        self::q("DELETE r FROM 202_rotator_rules r JOIN 202_rotators o ON o.id = r.rotator_id WHERE o.user_id IN ($users)");
        foreach (['202_clicks', '202_clicks_spy', '202_dataengine', '202_conversion_logs'] as $table) {
            self::q("DELETE FROM $table WHERE click_id $clicks");
        }
        foreach (['202_aff_campaigns', '202_goals', '202_goal_outcomes', '202_rotators', '202_ppc_networks', '202_spend_ledger', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN ($users)");
        }
        self::$ids = [];
        self::$reportRows = [];
    }

    private static function seed(): void
    {
        $i = &self::$ids;
        foreach ([self::USER, self::OTHER] as $user) {
            self::user($user);
            self::row('202_users_pref', ['user_id' => $user, 'user_account_currency' => 'USD']);
        }
        foreach (['sales' => 'accumulate', 'last' => 'replace'] as $name => $mode) {
            $i[$name] = self::insert('INSERT INTO 202_aff_campaigns SET user_id = ' . self::USER . ", aff_network_id = 1, aff_campaign_name = 'gl $name',"
                . " aff_campaign_url = 'http://x', aff_campaign_payout = 10, aff_campaign_time = 1, aff_campaign_foreign_payout = 10, payout_mode = '$mode'");
        }
        foreach (['signup' => self::USER, 'level' => self::USER, 'theirs' => self::OTHER] as $name => $user) {
            $i[$name] = self::insert("INSERT INTO 202_goals SET user_id = $user, scope = 'campaign', scope_id = {$i['sales']}, name = 'gl $name',"
                . ' current_version = 1, created_at = 1, updated_at = 1');
        }
        foreach (['mine' => self::USER, 'foreign' => self::OTHER] as $name => $user) {
            $rotator = self::insert("INSERT INTO 202_rotators SET public_id = 0, user_id = $user, name = 'gl $name'");
            $i[$name . '_rotator'] = $rotator;
            $i[$name . '_rule'] = self::insert("INSERT INTO 202_rotator_rules SET rotator_id = $rotator, rule_name = 'gl rule', splittest = 1, status = 1");
            $i[$name] = self::insert("INSERT INTO 202_rotator_rules_redirects SET rule_id = {$i[$name . '_rule']}, name = 'gl $name page'");
        }
        foreach (['source_a' => self::USER, 'source_b' => self::USER, 'source_theirs' => self::OTHER] as $name => $user) {
            $i[$name] = self::insert("INSERT INTO 202_ppc_networks SET user_id = $user, ppc_network_name = 'gl $name', ppc_network_platform = 'chatgpt_ads', ppc_network_time = 0");
        }
        $variable = static function (string $source, string $parameter, int $deleted = 0, ?int $copiedFrom = null): int {
            self::row('202_ppc_network_variables', ['ppc_network_id' => self::$ids[$source], 'name' => $parameter, 'placeholder' => "{{$parameter}}",
                'parameter' => $parameter, 'deleted' => $deleted, 'copied_from_ppc_variable_id' => $copiedFrom]);

            return (int) self::$db->insert_id;
        };
        $i['ad_a'] = $variable('source_a', 'ad_id');
        $i['ad_a_removed'] = $variable('source_a', 'ad_id', 1);
        $i['site_a'] = $variable('source_a', 'site');
        $i['ad_theirs'] = $variable('source_theirs', 'ad_id');
        $i['secret_theirs'] = $variable('source_theirs', 'theirs_only');
        // source_b was split off from the other account's source: its variable is a copy of theirs.
        $i['ad_b'] = $variable('source_b', 'ad_id', 0, $i['ad_theirs']);

        // 1: a sale and three goal outcomes, two of one goal: four parts of one click.
        self::click(1, 'sales', ['ppc_network_id' => $i['source_a'], 'rotator_id' => $i['mine_rotator'],
            'rule_id' => $i['mine_rule'], 'rule_redirect_id' => $i['mine']], ['ad_a' => 'AD-1', 'ad_a_removed' => 'AD-1', 'site_a' => 'x.example']);
        self::sale(1, ['payout' => '5', 'transaction_id' => 'S-1']);
        self::goal(1, 'signup', '1.25', 'e1');
        self::goal(1, 'level', '2', 'e2');
        self::goal(1, 'level', '3', 'e3');
        // 2: a sale by cookie, no goal; the case of its id differs from S-1.
        self::click(2, 'sales', ['ppc_network_id' => $i['source_a'], 'rotator_id' => $i['foreign_rotator'],
            'rule_id' => $i['foreign_rule'], 'rule_redirect_id' => $i['foreign']], ['ad_a' => 'ad-1', 'site_a' => 'x.example']);
        self::sale(2, ['payout' => '7', 'transaction_id' => 's-1'], MatchMethod::COOKIE);
        // 3: never converted. Its source variable was empty.
        self::click(3, 'sales', ['ppc_network_id' => $i['source_a']], ['ad_a' => '']);
        // 4: a lead from before the ledger, its value only in the click.
        self::click(4, 'last', ['ppc_network_id' => $i['source_b'], 'leads' => 1, 'income' => 20], ['ad_theirs' => 'AD-1']);
        // 5: two sales, the campaign pays the later; the earlier is in no group.
        self::click(5, 'last', ['ppc_network_id' => $i['source_b']], ['ad_b' => 'AD-2']);
        self::sale(5, ['payout' => '4', 'transaction_id' => 'L-1']);
        self::sale(5, ['payout' => '6', 'transaction_id' => 'L-2']);
        // 6: a goal and its sale refunded: worth the goal's 1.
        self::click(6, 'sales');
        self::sale(6, ['payout' => '9', 'transaction_id' => 'R-1', 'source' => 'clickbank']);
        self::goal(6, 'signup', '1', 'e4');
        self::sale(6, ['transaction_id' => 'R-1', 'reversal' => true, 'source' => 'clickbank']);
        // 7: names the other account's source, and a goal that is theirs.
        self::click(7, 'sales', ['ppc_network_id' => $i['source_theirs']], ['ad_theirs' => 'AD-1']);
        self::goal(7, 'theirs', '0.5', 'e5');
        // The other account's own click.
        self::click(8, 'sales', ['user_id' => self::OTHER, 'ppc_network_id' => $i['source_theirs']], ['ad_theirs' => 'AD-1']);
        // Its sale names click 3, which is not theirs: it converts nothing here.
        self::sale(8, ['payout' => '90', 'transaction_id' => 'THEIRS'], MatchMethod::CLICK_ID, self::OTHER);
        self::q('UPDATE 202_conversion_logs SET click_id = ' . (self::CLICK + 3) . ' WHERE user_id = ' . self::OTHER);

        // The report rows last: recording a conversion rewrites its click's.
        self::q('DELETE FROM 202_dataengine WHERE click_id BETWEEN ' . self::CLICK . ' AND ' . (self::CLICK + 99));
        foreach (self::$reportRows as $row) {
            self::row('202_dataengine', $row);
        }
        self::q('UPDATE 202_dataengine d JOIN 202_clicks c ON c.click_id = d.click_id'
            . ' SET d.leads = c.click_lead, d.click_lead = c.click_lead, d.income = c.click_payout'
            . ' WHERE d.click_id BETWEEN ' . self::CLICK . ' AND ' . (self::CLICK + 99) . ' AND d.click_id <> ' . (self::CLICK + 4));
    }

    /**
     * @param array<string, int|string> $columns
     * @param array<string, string> $values variable => the value the click recorded
     */
    private static function click(int $n, string $campaign, array $columns = [], array $values = []): void
    {
        $id = self::CLICK + $n;
        $user = $columns['user_id'] ?? self::USER;
        foreach (['202_clicks', '202_clicks_spy'] as $table) {
            self::row($table, ['click_id' => $id, 'user_id' => $user, 'aff_campaign_id' => self::$ids[$campaign], 'click_time' => self::T + $n,
                'click_payout' => (int) ($columns['income'] ?? 0), 'click_lead' => (int) ($columns['leads'] ?? 0), 'click_cpc' => 0]);
        }
        foreach ($values as $variable => $value) {
            self::row('202_custom_variables', ['ppc_variable_id' => self::$ids[$variable], 'variable' => $value]);
            self::row('202_variable_sets2', ['variable_set_id' => $id, 'variables' => (string) self::$db->insert_id]);
        }
        self::$reportRows[] = $columns + ['user_id' => $user, 'click_id' => $id, 'click_time' => self::T + $n,
            'aff_campaign_id' => self::$ids[$campaign], 'ppc_account_id' => 0, 'landing_page_id' => 0,
            'variable_set_id' => $values === [] ? '0' : (string) $id,
            'clicks' => 1, 'click_out' => 1, 'leads' => 0, 'payout' => 0, 'income' => 0, 'cost' => 0.25];
    }

    /** @param array<string, mixed> $data */
    private static function sale(int $n, array $data, MatchMethod $match = MatchMethod::CLICK_ID, int $user = self::USER): void
    {
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        $result = $repo->record($user, ['click_id' => self::CLICK + $n] + $data + ['source' => 'postback'], $match);
        if ($result['duplicate']) {
            throw new \RuntimeException("click $n's conversion was not recorded");
        }
    }

    private static function goal(int $n, string $goal, string $payout, string $event): void
    {
        $id = self::$ids[$goal];
        self::sale($n, ['payout' => $payout, 'source' => 'goal', 'source_ref' => SourceRef::goal($id, 1), 'dedupe_key' => "goal:$id:1:1:$event"]);
        self::row('202_goal_outcomes', ['user_id' => self::USER, 'goal_id' => $id, 'goal_version' => 1, 'subject_type' => 'click',
            'subject_id' => self::CLICK + $n, 'n' => 1, 'event_id' => $event, 'value_source' => 'fixed', 'reached_at' => self::T, 'created_at' => self::T]);
    }

    /**
     * The page's tree: each group as [title, clicks, click-throughs, leads,
     * income, cost, children].
     *
     * @param list<int> $levels
     * @param array<string, string> $filters user_pref_* => value
     * @return array{0: list<mixed>, 1: list<array<mixed>>}
     */
    private function page(array $levels, array $filters = []): array
    {
        $prefs = $filters;
        foreach (['aff_campaign_id', 'aff_network_id', 'browser_id', 'country_id', 'device_id', 'ip', 'isp_id', 'keyword', 'landing_page_id',
            'platform_id', 'ppc_account_id', 'ppc_network_id', 'referer', 'region_id', 'show', 'subid', 'text_ad_id'] as $k) {
            $prefs += ['user_pref_' . $k => ''];
        }
        $form = new \ReportSummaryForm();
        $form->setDetails($levels);
        $form->setDetailsSort([\ReportBasicForm::SORT_NAME]);
        $form->setDisplayType([\ReportBasicForm::DISPLAY_TYPE_TABLE]);
        $form->setStartTime(self::T);
        $form->setEndTime(self::T + 3600);
        $result = self::$db->query($form->getQuery((string) self::USER, $prefs));
        self::assertNotFalse($result, self::$db->error);
        foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
            $form->addReportData($row);
        }
        $walk = static function (object $group) use (&$walk): array {
            $out = [];
            foreach (is_callable([$group, 'getChildArrayBySort']) ? $group->getChildArrayBySort() : [] as $child) {
                $title = (string) $child->getTitle();
                $out[] = [in_array($title, ['[Not converted]', '[No rotator]', '[No rule]', ''], true) ? null : $title, ...self::figures($child), $walk($child)];
            }
            usort($out, static fn (array $a, array $b): int => strcmp((string) $a[0], (string) $b[0]));

            return $out;
        };

        return [self::figures($form->getReportData()), $walk($form->getReportData())];
    }

    /** @return list<mixed> */
    private static function figures(object $group): array
    {
        return [(int) $group->getClicks(), (int) $group->getClickOut(), (int) $group->getLeads(),
            number_format((float) $group->getIncome(), 5, '.', ''), number_format((float) $group->getCost(), 5, '.', '')];
    }

    /**
     * The API's tree in the same form.
     *
     * @param array<string, string> $params
     * @return array{0: list<mixed>, 1: list<array<mixed>>}
     */
    private function api(array $params): array
    {
        $answer = $this->reports()->groups($params + self::WINDOW);
        $figures = static fn (array $g): array => [$g['total_clicks'], $g['total_click_throughs'], $g['total_leads'],
            number_format($g['total_income'], 5, '.', ''), number_format($g['total_cost'], 5, '.', '')];
        $walk = static function (array $groups) use (&$walk, $figures): array {
            $out = array_map(static fn (array $g): array => [$g['name'], ...$figures($g), $walk($g['children'] ?? [])], $groups);
            usort($out, static fn (array $a, array $b): int => strcmp((string) $a[0], (string) $b[0]));

            return $out;
        };

        return [$figures($answer['totals']), $walk($answer['data'])];
    }

    private function reports(): ReportsController
    {
        return new ReportsController(self::$db, self::USER);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function levels(): iterable
    {
        yield 'goal' => ['goal', ['GOAL_SOURCE']];
        yield 'match method' => ['match_method', ['MATCH_METHOD']];
        yield 'transaction' => ['transaction', ['TRANSACTIONS']];
        yield 'rule redirect' => ['rotator_rule_redirect', ['ROTATOR_RULE_REDIRECT']];
        yield 'goal under campaign' => ['campaign,goal', ['CAMPAIGN', 'GOAL_SOURCE']];
        yield 'campaign under goal' => ['goal,campaign', ['GOAL_SOURCE', 'CAMPAIGN']];
        yield 'all three, one parts join' => ['goal,match_method,transaction,campaign', ['GOAL_SOURCE', 'MATCH_METHOD', 'TRANSACTIONS', 'CAMPAIGN']];
        // A rotator level's none group kept only the last of its children.
        yield 'rotator over campaign' => ['rotator,campaign', ['ROTATOR', 'CAMPAIGN']];
        yield 'rule over campaign' => ['rotator_rule,campaign', ['ROTATOR_RULE', 'CAMPAIGN']];
        yield 'redirect over match method' => ['rotator_rule_redirect,match_method', ['ROTATOR_RULE_REDIRECT', 'MATCH_METHOD']];
    }

    /**
     * @dataProvider levels
     * @param list<string> $page
     */
    public function testEveryGroupIsThePages(string $by, array $page): void
    {
        $page = array_map(static fn (string $level): int => constant('ReportBasicForm::DETAIL_LEVEL_' . $level), $page);
        $whole = $this->api(['by' => 'campaign'])[0];
        self::assertSame([7, 7, 6, '45.75000', '1.75000'], $whole, 'seven clicks, six leads, 11.25 + 7 + 20 + 6 + 1 + 0.5 and seven 0.25 clicks');

        self::assertSame($this->page($page), $this->api(['by' => $by]));
        self::assertSame($whole, $this->api(['by' => $by])[0], 'splitting by conversion does not change the totals');

        $campaign = (string) self::$ids['sales'];
        $filtered = $this->api(['by' => $by, 'aff_campaign_id' => $campaign]);
        self::assertSame(5, $filtered[0][0]);
        self::assertSame($this->page($page, ['user_pref_aff_campaign_id' => $campaign]), $filtered, 'and under a filter');
    }

    /** What the levels hold, by hand; and that the fixture has the clicks a plain join would repeat. */
    public function testAClickWithSeveralOutcomesIsCountedOnce(): void
    {
        $plain = self::$db->query('SELECT SUM(de.clicks) FROM 202_dataengine de JOIN '
            . LedgerReportSql::partsTable('s.user_id = ' . self::USER) . ' p ON p.click_id = de.click_id AND p.user_id = de.user_id');
        self::assertSame(10, (int) $plain->fetch_row()[0], 'the five clicks with conversions have ten counted parts');

        $i = self::$ids;
        $rows = array_map(
            static fn (array $r): array => [$r['id'], $r['name'], $r['goal_id'], $r['source'], $r['total_clicks'], $r['total_leads'], $r['total_income']],
            $this->reports()->breakdown(['breakdown' => 'goal', 'sort' => 'total_income'] + self::WINDOW)['data']
        );
        self::assertSame([
            ['source:legacy_baseline', 'Value before the ledger', null, 'legacy_baseline', 1, 1, 20.0],
            ['source:postback', 'Postback', null, 'postback', 2, 2, 18.0],
            ["goal:{$i['level']}", 'Goal: gl level', $i['level'], 'goal', 1, 1, 5.0],
            ["goal:{$i['signup']}", 'Goal: gl signup', $i['signup'], 'goal', 1, 1, 2.25],
            // The goal is the other account's: its name is not this one's to show.
            ["goal:{$i['theirs']}", "Goal: #{$i['theirs']} (not found)", $i['theirs'], 'goal', 1, 1, 0.5],
            ['source:clickbank', 'ClickBank', null, 'clickbank', 0, 0, 0.0],
        ], $rows, 'the click that never converted is in no row; the others are each in one');
    }

    /** A breakdown's rows are the groups at one level less the none group, for every new dimension. */
    public function testABreakdownIsTheGroupsLessTheClicksWithNone(): void
    {
        foreach (['goal', 'match_method', 'transaction', 'rotator_rule_redirect', 'var:ad_id'] as $dimension) {
            $groups = $this->reports()->groups(['by' => $dimension, 'sort' => 'total_income'] + self::WINDOW)['data'];
            $groups = array_values(array_filter($groups, static fn (array $g): bool => $g['id'] !== null));
            $rows = $this->reports()->breakdown(['breakdown' => $dimension, 'sort' => 'total_income'] + self::WINDOW)['data'];
            $byId = static function (array $rows): array {
                $rows = array_column(array_map(static fn (array $r): array => array_diff_key($r, ['breakdown' => 1]), $rows), null, 'id');
                ksort($rows);

                return $rows;
            };
            self::assertNotSame([], $rows, $dimension);
            self::assertEquals($byId($groups), $byId($rows), $dimension);
        }
    }

    public function testABreakdownByGoalCountsItsFunnelOnce(): void
    {
        $signup = self::$ids['signup'];
        $answer = $this->reports()->breakdown(['breakdown' => 'goal', 'goals' => (string) $signup] + self::WINDOW);
        self::assertSame(2, $answer['goal_totals']['goals'][0]['reached']);
        $reached = array_column(array_map(static fn (array $r): array => [$r['id'], $r['goals'][0]['reached']], $answer['data']), 1, 0);
        self::assertSame(2, array_sum($reached), 'two clicks reached it, each in the row that counts the click');
        self::assertSame(1, $reached['goal:' . self::$ids['level']], 'click 1 is counted by its latest conversion');
        self::assertSame(0, $reached['source:postback'], 'and not again by its sale');
    }

    /** The click's share of the ledger's spend sits on one part, as its CPC does. */
    public function testSpendFromTheLedgerIsCostedOnce(): void
    {
        $ledger = new SpendLedger(new Connection(self::$db));
        [$rows, $errors] = $ledger->parse(self::USER, [['platform' => 'openai_ads', 'account_ref' => 'gl', 'campaign_ref' => 'gl',
            'ad_group_ref' => null, 'ad_ref' => 'AD-1', 'hour_start' => self::T, 'impressions' => 10, 'clicks' => 1, 'spend' => '3',
            'currency' => 'USD']]);
        self::assertSame([], $errors);
        $ledger->write(self::USER, $rows);
        try {
            $api = $this->api(['by' => 'goal,campaign']);
            self::assertNotSame('1.75000', $api[0][4], 'the ledger costs a click');
            self::assertSame($this->api(['by' => 'campaign'])[0], $api[0]);
            self::assertSame($this->page([\ReportBasicForm::DETAIL_LEVEL_GOAL_SOURCE, \ReportBasicForm::DETAIL_LEVEL_CAMPAIGN]), $api);
        } finally {
            self::q('DELETE FROM 202_spend_ledger WHERE user_id = ' . self::USER);
        }
    }

    /**
     * var:<parameter>: one row per value across the account's sources that
     * have it, a click once though it recorded the variable twice, values
     * that differ in case apart, a split-off source's older values under its
     * copy, an empty value as none, and no other account's variable.
     */
    public function testACustomVariableIsABreakdownByItsParameter(): void
    {
        $answer = $this->reports()->breakdown(['breakdown' => 'var:ad_id', 'sort' => 'total_income'] + self::WINDOW);
        self::assertSame('var:ad_id', $answer['breakdown']);
        self::assertSame(['var:ad_id', 'var:site'], $answer['available_variables'], 'the account\'s, not the other\'s');
        self::assertSame([
            ['value:' . bin2hex('AD-1'), 'AD-1', 2, 31.25],
            ['value:' . bin2hex('ad-1'), 'ad-1', 1, 7.0],
            ['value:' . bin2hex('AD-2'), 'AD-2', 1, 6.0],
        ], array_map(static fn (array $r): array => [strtolower($r['id']), $r['name'], $r['total_clicks'], $r['total_income']], $answer['data']));

        $groups = $this->reports()->groups(['by' => 'var:ad_id,goal'] + self::WINDOW);
        self::assertSame(7, $groups['totals']['total_clicks']);
        $none = end($groups['data']);
        self::assertSame([null, null, 3], [$none['id'], $none['name'], $none['total_clicks']],
            'an empty value, no variable, and a click naming another account\'s source');
        $bySource = $this->reports()->groups(['by' => 'ppc_network,var:ad_id'] + self::WINDOW)['data'];
        self::assertSame(['gl source_a' => 3, 'gl source_b' => 2, '' => 2], array_column($bySource, 'total_clicks', 'name'));

        foreach (['var:AD_ID', 'var:theirs_only', 'var:'] as $unknown) {
            foreach (['breakdown' => 'breakdown', 'groups' => 'by', 'waste' => 'breakdown'] as $report => $field) {
                try {
                    $this->reports()->$report([$field => $unknown] + self::WINDOW);
                    self::fail("$report by $unknown was answered");
                } catch (ValidationException $e) {
                    self::assertStringContainsString('it has: var:ad_id, var:site', $e->getFieldErrors()[$field] ?? '', "$report $unknown");
                }
            }
        }
    }

    public function testWasteTakesACustomVariableAndNoConversionDimension(): void
    {
        $waste = $this->reports()->waste(['breakdown' => 'var:ad_id', 'target_cpa' => '5'] + self::WINDOW, self::T + 86400 * 60);
        self::assertSame(['AD-1', 'AD-2', 'ad-1'], self::sorted(array_column($waste['data'], 'name')));
        foreach (['goal', 'match_method', 'transaction'] as $dimension) {
            try {
                $this->reports()->waste(['breakdown' => $dimension] + self::WINDOW);
                self::fail("waste by $dimension was answered");
            } catch (ValidationException $e) {
                self::assertStringStartsWith('Valid values: campaign,', $e->getFieldErrors()['breakdown'] ?? '');
                self::assertStringNotContainsString($dimension, $e->getFieldErrors()['breakdown']);
            }
        }
    }

    /** @param list<string> $values @return list<string> */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
