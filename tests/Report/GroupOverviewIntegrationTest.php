<?php

declare(strict_types=1);

namespace Tests\Report;

use PHPUnit\Framework\TestCase;

/**
 * Overview › Group Overview's own query (ReportSummaryForm::getQuery), run on
 * a real server and drawn into its tree as the page draws it, over rows
 * built to expose three of its defects:
 *
 *  - c1-c4 grouped through the id fold (NULL or '0' read as none), so every
 *    click with c1=0 sat under "[No c1]" with the clicks that had none;
 *  - its referer filter joined 202_clicks_site on the referer instead of
 *    the click, so each click counted once per click sharing its referer,
 *    and its IP filter inner-joined 202_ips_v6, which no IPv4 address has;
 *  - its Payout was one campaign's payout selected outside the GROUP BY.
 *
 * The clicks are summed by their ids before a label is joined (every level but
 * the ledger's); a second account's awkward rows hold that to what the same
 * query answers over the clicks themselves.
 *
 * Runs with the empty sql_mode connect.php gives the pages.
 *
 * @group integration
 */
final class GroupOverviewIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 5731;
    private const AWKWARD_USER = 5732;
    private const NOON = 1767225600;

    /** @var array<string, int> */
    private static array $ids = [];

    /** @var list<array{string, string, int}> label rows the awkward clicks name */
    private static array $awkward = [];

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
        self::cleanUp();
        self::seed();
        self::q("SET SESSION sql_mode = ''");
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
        self::requireScratch();
        \DB::$conn = self::$db;
        $_SESSION['publisher'] = true;
        $_SESSION['user_own_id'] = self::USER;
    }

    private static function cleanUp(): void
    {
        $users = self::USER . ', ' . self::AWKWARD_USER;
        self::$db->query("DELETE FROM 202_dataengine WHERE user_id IN ($users)");
        foreach (self::$awkward as [$table, $column, $id]) {
            self::$db->query("DELETE FROM $table WHERE $column = $id");
        }
        self::$awkward = [];
        self::$db->query('DELETE FROM 202_clicks_publisher WHERE click_id BETWEEN 573101 AND 573199');
        self::$db->query('DELETE FROM 202_aff_campaigns WHERE user_id = ' . self::USER);
        self::$db->query("DELETE FROM 202_keywords WHERE keyword LIKE 'go5731%'");
        self::$db->query("DELETE FROM 202_site_urls WHERE site_url_address LIKE 'https://go5731.example/%'");
        self::$db->query("DELETE FROM 202_ips WHERE ip_address = '10.57.31.1'");
        foreach (['c1', 'c2', 'c3', 'c4'] as $c) {
            foreach (['zero', 'empty', 'word'] as $k) {
                if (isset(self::$ids["$c$k"])) {
                    self::$db->query("DELETE FROM 202_tracking_$c WHERE {$c}_id = " . self::$ids["$c$k"]);
                }
            }
        }
        self::$ids = [];
    }

    private static function seed(): void
    {
        $i = &self::$ids;
        foreach (['c1', 'c2', 'c3', 'c4'] as $c) {
            // As findOrCreateC1()..C4() leave them: one row per value, "" included.
            $i["{$c}zero"] = self::insert("INSERT INTO 202_tracking_$c SET $c = '0'");
            $i["{$c}empty"] = self::insert("INSERT INTO 202_tracking_$c SET $c = ''");
            $i["{$c}word"] = self::insert("INSERT INTO 202_tracking_$c SET $c = 'go5731'");
        }
        $i['campTen'] = self::insert('INSERT INTO 202_aff_campaigns SET user_id = ' . self::USER
            . ", aff_campaign_name = 'go5731 ten', aff_campaign_url = 'https://go5731.example/o', aff_campaign_payout = 10,"
            . ' aff_campaign_foreign_payout = 0, aff_campaign_time = 0, aff_network_id = 0');
        $i['campFour'] = self::insert('INSERT INTO 202_aff_campaigns SET user_id = ' . self::USER
            . ", aff_campaign_name = 'go5731 four', aff_campaign_url = 'https://go5731.example/o', aff_campaign_payout = 4,"
            . ' aff_campaign_foreign_payout = 0, aff_campaign_time = 0, aff_network_id = 0');
        $i['kw'] = self::insert("INSERT INTO 202_keywords SET keyword = 'go5731 kw'");
        $i['url'] = self::insert("INSERT INTO 202_site_urls SET site_domain_id = 0, site_url_address = 'https://go5731.example/ref'");
        $i['ip'] = self::insert("INSERT INTO 202_ips SET ip_address = '10.57.31.1'");

        $n = 0;
        $click = static function (array $c) use (&$n): void {
            $n++;
            self::row('202_dataengine', $c + [
                'user_id' => self::USER, 'click_id' => 573100 + $n, 'click_time' => 1767225600, 'ppc_account_id' => 0,
                'landing_page_id' => 0, 'aff_campaign_id' => self::$ids['campTen'], 'keyword_id' => self::$ids['kw'],
                'c1_id' => 0, 'c2_id' => 0, 'c3_id' => 0, 'c4_id' => 0,
                'clicks' => 1, 'click_out' => 1, 'leads' => 0, 'payout' => 0, 'income' => 0, 'cost' => 0,
            ]);
        };
        $values = static fn (string $k): array => [
            'c1_id' => self::$ids["c1$k"], 'c2_id' => self::$ids["c2$k"], 'c3_id' => self::$ids["c3$k"], 'c4_id' => self::$ids["c4$k"],
        ];
        // Three clicks with c1..c4 = "0", two with "", one with a word, one
        // with no tracking row at all (ids 0). Three share a referer and an
        // address; two leads, one through each campaign.
        $click($values('zero') + ['click_referer_site_url_id' => self::$ids['url'], 'ip_id' => self::$ids['ip'],
            'leads' => 1, 'click_lead' => 1, 'income' => 10]);
        $click($values('zero') + ['click_referer_site_url_id' => self::$ids['url'], 'ip_id' => self::$ids['ip'],
            'aff_campaign_id' => self::$ids['campFour'], 'leads' => 1, 'click_lead' => 1, 'income' => 4]);
        $click($values('zero') + ['click_referer_site_url_id' => self::$ids['url'], 'ip_id' => self::$ids['ip']]);
        $click($values('empty'));
        $click($values('empty'));
        $click($values('word'));
        $click([]);
        self::seedAwkward();
    }

    /**
     * Clicks whose ids are missing, 0, NULL, another account's, or two ids of
     * one text, each cycling at its own length so the combinations vary.
     */
    private static function seedAwkward(): void
    {
        $label = static function (string $table, string $column, string $set): int {
            $id = self::insert("INSERT INTO $table SET $set");
            self::$awkward[] = [$table, $column, $id];

            return $id;
        };
        $none = [0, null, 99999999];
        $ids = [];
        $utm = ['utm_campaign', 'utm_content', 'utm_medium', 'utm_source', 'utm_term'];
        foreach (['c1', 'c2', 'c3', 'c4', ...$utm] as $c) {
            $table = in_array($c, $utm, true) ? "202_$c" : "202_tracking_$c";
            foreach (['go5732 twice', 'go5732 twice', '0', '', 'go5732 word'] as $value) {
                $ids["{$c}_id"][] = $label($table, "{$c}_id", "$c = " . self::str($value));
            }
        }
        foreach (['go5732 twice', 'go5732 twice', '0'] as $value) {
            $ids['keyword_id'][] = $label('202_keywords', 'keyword_id', 'keyword = ' . self::str($value));
            $url = 'site_domain_id = 0, site_url_address = ' . self::str($value);
            $ids['click_referer_site_url_id'][] = $label('202_site_urls', 'site_url_id', $url);
        }
        $v6 = $label('202_ips_v6', 'ip_id', "ip_address = INET6_ATON('2001:db8::1')");
        foreach (['198.51.100.7', '198.51.100.7', $v6] as $address) {
            $ids['ip_id'][] = $label('202_ips', 'ip_id', "ip_address = '$address'");
        }
        foreach ([self::AWKWARD_USER, self::USER] as $user) {
            $own = "user_id = $user";
            $category = "$own, aff_network_name = 'go5732 $user', aff_network_time = 0";
            $category = $label('202_aff_networks', 'aff_network_id', $category);
            $campaign = "$own, aff_network_id = $category, aff_campaign_name = 'go5732 $user', aff_campaign_url = '',"
                . ' aff_campaign_payout = 1, aff_campaign_foreign_payout = 0, aff_campaign_time = 0';
            $ids['aff_campaign_id'][] = $label('202_aff_campaigns', 'aff_campaign_id', $campaign);
            $source = "$own, ppc_network_name = 'go5732 $user', ppc_network_time = 0";
            $source = $label('202_ppc_networks', 'ppc_network_id', $source);
            $account = "$own, ppc_network_id = $source, ppc_account_name = 'go5732 $user', ppc_account_time = 0";
            $ids['ppc_account_id'][] = $label('202_ppc_accounts', 'ppc_account_id', $account);
        }
        $ids['ppc_account_id'][] = 0;
        foreach (array_diff(array_keys($ids), ['ppc_account_id']) as $column) {
            $ids[$column] = [...$ids[$column], ...($column === 'aff_campaign_id' ? [0, null] : $none)];
        }
        for ($n = 0; $n < 240; $n++) {
            $row = [];
            foreach (array_keys($ids) as $i => $column) {
                // A different stride per column, over a list of its own length.
                $row[$column] = $ids[$column][intdiv($n * ($i + 3), $i + 2) % count($ids[$column])];
            }
            $lead = (int) ($n % 11 === 0);
            self::row('202_dataengine', $row + [
                'user_id' => self::AWKWARD_USER, 'click_id' => 573200 + $n, 'click_time' => self::NOON + $n % 7,
                'landing_page_id' => 0, 'clicks' => 1, 'click_out' => $n % 3 === 0 ? null : 1, 'leads' => $lead,
                'click_lead' => $lead, 'payout' => 0, 'income' => $lead * (1.25 + $n),
                'cost' => $n % 5 === 0 ? null : 0.12345,
            ]);
        }
    }

    /** @return array<string, string> every stored filter, unset */
    private static function noFilters(): array
    {
        $prefs = [];
        foreach (['aff_campaign_id', 'aff_network_id', 'browser_id', 'country_id', 'device_id', 'ip', 'isp_id', 'keyword',
            'landing_page_id', 'platform_id', 'ppc_account_id', 'ppc_network_id', 'referer', 'region_id', 'show', 'subid',
            'text_ad_id'] as $k) {
            $prefs['user_pref_' . $k] = '';
        }

        return $prefs;
    }

    /**
     * The groups of a one-level report: title => [clicks, payout].
     *
     * @param array<string, string> $filters user_pref_* => value
     * @return array<string, array{int, float}>
     */
    private function groupsOf(int $level, array $filters = []): array
    {
        $prefs = $filters + self::noFilters();
        $form = new \ReportSummaryForm();
        $form->setDetails([$level]);
        $form->setDetailsSort([\ReportBasicForm::SORT_NAME]);
        $form->setDisplayType([\ReportBasicForm::DISPLAY_TYPE_TABLE]);
        $form->setStartTime(1767225600 - 60);
        $form->setEndTime(1767225600 + 60);
        $result = self::$db->query($form->getQuery((string) self::USER, $prefs));
        self::assertNotFalse($result, self::$db->error);
        foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
            $form->addReportData($row);
        }
        $out = [];
        foreach ($form->getReportData()->getChildArrayBySort() as $child) {
            $out[(string) $child->getTitle()] = [(int) $child->getClicks(), round((float) $child->getPayout(), 2)];
        }
        ksort($out);

        return $out;
    }

    /** @return iterable<string, array{int, string}> */
    public static function customVariables(): iterable
    {
        // A provider runs before setUpBeforeClass().
        require_once dirname(__DIR__, 2) . '/202-config/ReportSummaryForm.class.php';
        yield 'c1' => [\ReportBasicForm::DETAIL_LEVEL_C1, '[No c1]'];
        yield 'c2' => [\ReportBasicForm::DETAIL_LEVEL_C2, '[No c2]'];
        yield 'c3' => [\ReportBasicForm::DETAIL_LEVEL_C3, '[No c3]'];
        yield 'c4' => [\ReportBasicForm::DETAIL_LEVEL_C4, '[No c4]'];
    }

    /** @dataProvider customVariables */
    public function testAValueOfZeroIsItsOwnGroup(int $level, string $none): void
    {
        $groups = array_map(static fn (array $g): int => $g[0], $this->groupsOf($level));
        self::assertSame(['0' => 3, $none => 3, 'go5731' => 1], $groups, 'three "0", two "" and one with no tracking row, one word');
    }

    public function testASharedRefererCountsEachClickOnce(): void
    {
        self::assertSame(['go5731 kw' => 3], array_map(
            static fn (array $g): int => $g[0],
            $this->groupsOf(\ReportBasicForm::DETAIL_LEVEL_KEYWORD, ['user_pref_referer' => 'go5731.example/ref'])
        ));
    }

    public function testThePublisherFilterKeepsTheClicksCreditedToThatPublisher(): void
    {
        self::q('INSERT INTO 202_clicks_publisher (click_id, publisher_user_id) VALUES (573101, 990777), (573104, 990777),'
            . ' (573105, 990778)');
        self::assertSame(['go5731 kw' => 2], array_map(
            static fn (array $g): int => $g[0],
            $this->groupsOf(\ReportBasicForm::DETAIL_LEVEL_KEYWORD, ['user_pref_publisher_id' => '990777'])
        ));
        // A level the report groups before it joins: the filter is applied to the clicks first.
        $form = new \ReportSummaryForm();
        $form->setDetails([\ReportBasicForm::DETAIL_LEVEL_CAMPAIGN]);
        $form->setStartTime(1767225600 - 60);
        $form->setEndTime(1767225600 + 60);
        $sql = $form->getQuery((string) self::USER, ['user_pref_publisher_id' => '990777'] + self::noFilters());
        self::assertStringNotContainsString('2c.click_id', $sql, 'the grouped source is not grouped by click');
        self::assertSame(['go5731 ten' => 2], array_map(
            static fn (array $g): int => $g[0],
            $this->groupsOf(\ReportBasicForm::DETAIL_LEVEL_CAMPAIGN, ['user_pref_publisher_id' => '990777'])
        ));
    }

    public function testAnIpv4FilterFindsItsClicks(): void
    {
        self::assertSame(['go5731 kw' => 3], array_map(
            static fn (array $g): int => $g[0],
            $this->groupsOf(\ReportBasicForm::DETAIL_LEVEL_KEYWORD, ['user_pref_ip' => '10.57.31.1'])
        ));
    }

    /** @return iterable<string, array{list<int>, array<string, string>}> */
    public static function summedLevels(): iterable
    {
        require_once dirname(__DIR__, 2) . '/202-config/ReportSummaryForm.class.php';
        $ledger = [
            \ReportBasicForm::DETAIL_LEVEL_TRANSACTIONS,
            \ReportBasicForm::DETAIL_LEVEL_GOAL_SOURCE,
            \ReportBasicForm::DETAIL_LEVEL_MATCH_METHOD,
        ];
        $beneath = [\ReportBasicForm::DETAIL_LEVEL_CAMPAIGN, \ReportBasicForm::DETAIL_LEVEL_C2];
        foreach (array_diff(\ReportSummaryForm::getDetailArray(), $ledger) as $level) {
            $name = (string) \ReportBasicForm::translateDetailLevelById($level);
            yield $name => [[(int) $level], []];
            yield "$name by campaign and c2" => [[(int) $level, ...$beneath], []];
        }
        $c1 = [\ReportBasicForm::DETAIL_LEVEL_C1, \ReportBasicForm::DETAIL_LEVEL_IP];
        yield 'c1 and address, a keyword filter' => [$c1, ['user_pref_keyword' => 'go5732']];
        yield 'c1 and address, an address filter' => [$c1, ['user_pref_ip' => '2001:db8::1']];
        yield 'c1 and address, a referer filter' => [$c1, ['user_pref_referer' => 'go5732']];
        yield 'c1 and address, converted clicks' => [$c1, ['user_pref_show' => 'leads']];
        yield 'c1 and address, no traffic source' => [$c1, ['user_pref_ppc_network_id' => '16777215']];
        yield 'c1 and address, one click' => [$c1, ['user_pref_subid' => '573211']];
    }

    /**
     * @dataProvider summedLevels
     * @param list<int> $levels
     * @param array<string, string> $filters
     */
    public function testSummingByIdFirstAnswersWhatTheClicksDo(array $levels, array $filters): void
    {
        $_SESSION['user_own_id'] = self::AWKWARD_USER;
        $_SESSION['ipv6'] = true;
        $form = new \ReportSummaryForm();
        $form->setDetails($levels);
        $form->setStartTime(self::NOON);
        $form->setEndTime(self::NOON + 60);
        $sql = $form->getQuery((string) self::AWKWARD_USER, $filters + self::noFilters());
        $summed = '/\bFROM \(SELECT (?:SQL_BIG_RESULT )?2st\..*? GROUP BY [^()]*\) AS 2c /s';
        $perClick = preg_replace($summed, 'FROM 202_dataengine AS 2c ', $sql, -1, $swapped);
        self::assertSame(1, $swapped, "the clicks are summed once, before the labels:\n$sql");
        self::assertStringNotContainsString('2st.', $perClick);

        $rows = static function (string $sql): array {
            $result = self::$db->query($sql);
            self::assertNotFalse($result, self::$db->error);
            $rows = [];
            foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
                // Beside a value that several ids share, the id is whichever
                // row was read first, and so is which of 0 and NULL is "none".
                foreach ($row as $column => $value) {
                    if (preg_match('/^(?:c[1-4]|utm_[a-z]+)_id$/D', $column) === 1) {
                        unset($row[$column]);
                    } elseif (str_ends_with($column, '_id') && (string) $value === '0') {
                        $row[$column] = null;
                    }
                }
                $rows[] = json_encode($row, JSON_THROW_ON_ERROR);
            }
            sort($rows);

            return $rows;
        };
        $expected = $rows((string) $perClick);
        self::assertNotSame([], $expected);
        self::assertSame($expected, $rows($sql));
    }

    public function testTheCampaignIsJoinedOnlyForWhatReadsIt(): void
    {
        $sql = static function (array $levels, array $filters = []): string {
            $form = new \ReportSummaryForm();
            $form->setDetails($levels);
            $form->setStartTime(self::NOON);
            $form->setEndTime(self::NOON + 60);

            return $form->getQuery((string) self::USER, $filters + self::noFilters());
        };
        // Its join columns would split every group of the source by campaign.
        self::assertStringNotContainsString('aff_campaign', $sql([\ReportBasicForm::DETAIL_LEVEL_C1]));
        self::assertStringNotContainsString('aff_campaign', $sql([\ReportBasicForm::DETAIL_LEVEL_COUNTRY]));
        $join = '202_aff_campaigns AS 2ac';
        self::assertStringContainsString($join, $sql([\ReportBasicForm::DETAIL_LEVEL_AFFILIATE_NETWORK]));
        $category = ['user_pref_aff_network_id' => '4'];
        self::assertStringContainsString($join, $sql([\ReportBasicForm::DETAIL_LEVEL_C1], $category));
        // A ledger level reads each click's own parts: grouping its clicks by click id first groups nothing.
        self::assertStringNotContainsString('GROUP BY 2st.', $sql([\ReportBasicForm::DETAIL_LEVEL_MATCH_METHOD]));
    }

    public function testPayoutIsIncomePerLead(): void
    {
        // Two leads, $10 through one campaign and $4 through the other: $7
        // per lead, not whichever campaign's payout the server read first.
        self::assertSame(['go5731 kw' => [7, 7.0]], $this->groupsOf(\ReportBasicForm::DETAIL_LEVEL_KEYWORD));
    }
}
