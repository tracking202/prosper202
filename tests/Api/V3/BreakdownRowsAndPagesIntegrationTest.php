<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * GET /reports/breakdown counts each click once and pages without a gap
 * (documentation/invariants/rollup.md, ROLLUP-10 to ROLLUP-13).
 *
 * 1. No dimension's join can multiply a click's row: every table a breakdown
 *    joins is joined by equality on columns that are, alone, one of its
 *    unique keys. Read from the join text the controller builds and the
 *    installed schema's keys, for every dimension: a proof for the schema
 *    the installer makes, not for one an upgrade left different.
 * 2. Over generated rows of two accounts, with ties everywhere (a third of
 *    the rows carry no figure), NULL and 0 ids, and rows naming the other
 *    account's campaign: any page size walks every group once, in the order
 *    one unpaged read gives; the groups' clicks are the clicks of the rows
 *    whose dimension value is the account's own; filters answer the same in
 *    either order and match a count made in PHP; and no row of the other
 *    account is counted.
 *
 * ReportRatiosAgreeIntegrationTest holds the metrics' arithmetic and that a
 * group's totals are its children's; this holds which rows are counted.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*); it
 * installs the schema there and writes users 6031 and 6032's rows.
 *
 * @group integration
 */
final class BreakdownRowsAndPagesIntegrationTest extends TestCase
{
    private const USER = 6031;
    private const OTHER = 6032;

    /** Dimension => [202_dataengine column, whether its rows belong to an account]. */
    private const DIMENSIONS = [
        'campaign' => ['aff_campaign_id', true],
        'ppc_network' => ['ppc_network_id', true],
        'country' => ['country_id', false],
        'keyword' => ['keyword_id', false],
    ];

    private static ?\mysqli $db = null;

    /** @var array<string, array<int, list<int>>> dimension => user (0: any account) => lookup ids */
    private static array $lookups = [];

    /** @var list<array<string, int|null>> the 202_dataengine rows written */
    private static array $rows = [];

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) '
                . '{ return $sql === null ? null : $dbOrSql->query($sql); }');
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
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        self::$db = $db;
        self::cleanUp();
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

    private static function cleanUp(): void
    {
        foreach ([self::USER, self::OTHER] as $u) {
            foreach (['202_dataengine', '202_aff_campaigns', '202_ppc_networks'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = $u");
            }
        }
        self::q("DELETE FROM 202_locations_country WHERE country_name LIKE 'Paging Land %'");
        self::q("DELETE FROM 202_keywords WHERE keyword LIKE 'paging keyword %'");
    }

    private static function q(string $sql): int
    {
        self::assertTrue(self::$db->query($sql), self::$db->error . ' in ' . $sql);

        return (int) self::$db->insert_id;
    }

    /** Fixed rows (the property is over the requests): a seed of their own. */
    private static function seed(): void
    {
        self::$lookups = ['campaign' => [], 'ppc_network' => [], 'country' => [0 => []], 'keyword' => [0 => []]];
        foreach ([self::USER, self::OTHER] as $u) {
            for ($n = 1; $n <= 9; $n++) {
                self::$lookups['campaign'][$u][] = self::q("INSERT INTO 202_aff_campaigns SET user_id = $u, aff_network_id = 0,"
                    . " aff_campaign_name = 'paging $n', aff_campaign_url = 'https://paging.example', aff_campaign_payout = 1,"
                    . ' aff_campaign_foreign_payout = 0, aff_campaign_time = 0');
            }
            for ($n = 1; $n <= 3; $n++) {
                self::$lookups['ppc_network'][$u][] = self::q(
                    "INSERT INTO 202_ppc_networks SET user_id = $u, ppc_network_name = 'paging $n', ppc_network_time = 0"
                );
            }
        }
        for ($n = 1; $n <= 6; $n++) {
            self::$lookups['country'][0][] = self::q(
                "INSERT INTO 202_locations_country SET country_code = 'P$n', country_name = 'Paging Land $n'"
            );
        }
        for ($n = 1; $n <= 14; $n++) {
            self::$lookups['keyword'][0][] = self::q("INSERT INTO 202_keywords SET keyword = 'paging keyword $n'");
        }

        $r = new Randomizer(new \Random\Engine\Mt19937(20261130));
        $pick = static fn (array $from): mixed => $from[$r->getInt(0, count($from) - 1)];
        $click = 6_031_000;
        self::$rows = [];
        foreach ([self::USER, self::OTHER] as $u) {
            $other = $u === self::USER ? self::OTHER : self::USER;
            for ($i = 0; $i < 160; $i++) {
                $empty = $r->getInt(0, 2) === 0;
                $row = [
                    'user_id' => $u,
                    'click_id' => ++$click,
                    'click_time' => 1_760_000_000 + $r->getInt(0, 86400),
                    // One row in eight names the other account's campaign or source (written before the account tie).
                    'aff_campaign_id' => $pick([...self::$lookups['campaign'][$u], ...self::$lookups['campaign'][$u], null, 0,
                        self::$lookups['campaign'][$other][0]]),
                    'ppc_network_id' => $pick([...self::$lookups['ppc_network'][$u], null, 0, self::$lookups['ppc_network'][$other][0]]),
                    'country_id' => $pick([...self::$lookups['country'][0], 0]),
                    'keyword_id' => $pick([...self::$lookups['keyword'][0], 0, null]),
                    'clicks' => $empty ? 0 : 1,
                    'click_out' => $empty ? 0 : $r->getInt(0, 1),
                    'leads' => $empty ? 0 : $r->getInt(0, 1),
                    'cents' => $empty ? 0 : $r->getInt(0, 3) * 25,
                ];
                self::$rows[] = $row;
                $sql = static fn (?int $v): string => $v === null ? 'NULL' : (string) $v;
                self::q('INSERT INTO 202_dataengine SET user_id = ' . $u . ', click_id = ' . $row['click_id']
                    . ', click_time = ' . $row['click_time'] . ', aff_campaign_id = ' . $sql($row['aff_campaign_id'])
                    . ', ppc_network_id = ' . $sql($row['ppc_network_id']) . ', country_id = ' . $sql($row['country_id'])
                    . ', keyword_id = ' . $sql($row['keyword_id']) . ', ppc_account_id = 0, landing_page_id = 0, ip_id = 0,'
                    . ' click_referer_site_url_id = 0, device_id = 0, click_filtered = 0, click_bot = 0, click_lead = ' . $row['leads']
                    . ', payout = 0, clicks = ' . $row['clicks'] . ', click_out = ' . $row['click_out'] . ', leads = ' . $row['leads']
                    . ', income = ' . ($row['leads'] * 2) . ', cost = ' . ($row['cents'] / 100));
            }
        }
    }

    /**
     * The clicks a breakdown of $user by $dimension must show, id => clicks,
     * counted in PHP from the rows written: a row is in the group its value
     * names when that value is a lookup row the account may read.
     *
     * @param array<string, int> $filters 202_dataengine column => the value a row must have
     * @return array<int, int>
     */
    private static function expected(int $user, string $dimension, array $filters = []): array
    {
        [$column, $owned] = self::DIMENSIONS[$dimension];
        $valid = array_flip(self::$lookups[$dimension][$owned ? $user : 0]);
        $out = [];
        foreach (self::$rows as $row) {
            if ($row['user_id'] !== $user || $row[$column] === null || !isset($valid[$row[$column]])) {
                continue;
            }
            foreach ($filters as $filterColumn => $value) {
                if ($row[$filterColumn] !== $value) {
                    continue 2;
                }
            }
            $out[$row[$column]] = ($out[$row[$column]] ?? 0) + $row['clicks'];
        }
        ksort($out);

        return $out;
    }

    /** ROLLUP-10: every join of every dimension is on a unique key of the table it joins. */
    public function testEveryBreakdownJoinsEachTableOnOneOfItsUniqueKeys(): void
    {
        $join = new \ReflectionMethod(ReportsController::class, 'dimensionJoin');
        $join->setAccessible(true);

        $keys = [];
        $result = self::$db->query(
            'SELECT TABLE_NAME, INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols'
            . ' FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND NON_UNIQUE = 0'
            . ' GROUP BY TABLE_NAME, INDEX_NAME'
        );
        self::assertInstanceOf(\mysqli_result::class, $result);
        foreach ($result->fetch_all(MYSQLI_ASSOC) as $k) {
            $keys[$k['TABLE_NAME']][] = explode(',', $k['cols']);
        }

        $checked = Property::exhaust(
            'a breakdown joins a table on one of its unique keys',
            ReportsController::breakdownDimensions(),
            static function (string $dimension) use ($join, $keys): void {
                $text = (string) $join->invoke(null, $dimension);
                $parts = preg_split('/\b(?:INNER|LEFT)\s+JOIN\s+/', $text, -1, PREG_SPLIT_NO_EMPTY);
                self::assertIsArray($parts);
                self::assertSame(preg_match_all('/\bJOIN\b/', $text), count($parts), "$dimension: a join the test cannot read: $text");
                foreach ($parts as $part) {
                    self::assertSame(1, preg_match('/^(\w+)\s+(\w+)\s+ON\s+(.+)$/s', trim($part), $m), "$dimension: $part");
                    [, $table, $alias, $on] = $m;
                    // The columns of the joined table that the condition holds equal to something else.
                    preg_match_all('/\b' . $alias . '\.(\w+)\s*=(?!=)|=\s*' . $alias . '\.(\w+)\b/', $on, $eq);
                    $equal = array_values(array_filter(array_merge($eq[1], $eq[2]), static fn (string $c): bool => $c !== ''));
                    $unique = false;
                    foreach ($keys[$table] ?? [] as $key) {
                        $unique = $unique || array_diff($key, $equal) === [];
                    }
                    self::assertTrue(
                        $unique,
                        "$dimension joins $table on (" . implode(', ', $equal) . '), which is none of its unique keys: one click\'s row can match several'
                    );
                }
            }
        );
        self::assertSame(count(ReportsController::breakdownDimensions()), $checked);
        self::assertGreaterThan(20, $checked);
    }

    /**
     * ROLLUP-11 and ROLLUP-12: pages of any size are the unpaged list cut up,
     * each group once, and the groups hold exactly the account's clicks.
     */
    public function testPagesOfAnySizeWalkEveryGroupOnceAndCountTheAccountsClicks(): void
    {
        $sorts = ['total_clicks', 'total_click_throughs', 'total_leads', 'total_income', 'total_cost', 'total_net',
            'epc', 'avg_cpc', 'conv_rate', 'roi', 'cpa'];
        Property::forAll(
            'breakdown pages neither drop nor repeat a group',
            static fn (Randomizer $r): array => [
                'user' => [self::USER, self::OTHER][$r->getInt(0, 1)],
                'breakdown' => array_keys(self::DIMENSIONS)[$r->getInt(0, count(self::DIMENSIONS) - 1)],
                'sort' => $sorts[$r->getInt(0, count($sorts) - 1)],
                'sort_dir' => ['ASC', 'DESC'][$r->getInt(0, 1)],
                'limit' => $r->getInt(1, 6),
            ],
            static function (array $case): void {
                $c = new ReportsController(self::$db, $case['user']);
                $params = ['breakdown' => $case['breakdown'], 'sort' => $case['sort'], 'sort_dir' => $case['sort_dir']];
                $whole = $c->breakdown($params + ['limit' => 500]);
                self::assertFalse($whole['truncated']);
                $all = array_map(static fn (array $row): int => (int) $row['id'], $whole['data']);

                $paged = [];
                for ($offset = 0; ; $offset += $case['limit']) {
                    $page = $c->breakdown($params + ['limit' => $case['limit'], 'offset' => $offset]);
                    self::assertLessThanOrEqual($case['limit'], count($page['data']));
                    foreach ($page['data'] as $row) {
                        $paged[] = (int) $row['id'];
                    }
                    if (!$page['truncated']) {
                        break;
                    }
                    self::assertCount($case['limit'], $page['data'], 'a page that says more remain is full');
                    self::assertLessThan(200, $offset, 'the pages never end');
                }
                self::assertSame($all, $paged, 'the pages are the unpaged list');
                self::assertSame(count($all), count(array_unique($all)), 'a group is on two rows');

                $clicks = [];
                foreach ($whole['data'] as $row) {
                    $clicks[(int) $row['id']] = $row['total_clicks'];
                }
                ksort($clicks);
                self::assertSame(self::expected($case['user'], $case['breakdown']), $clicks);
                self::assertLessThanOrEqual($c->summary([])['data']['total_clicks'], array_sum($clicks));
            },
            60
        );
    }

    /** ROLLUP-13: two filters answer the same whichever is given first, and what a count in PHP answers. */
    public function testFiltersAnswerTheSameInEitherOrder(): void
    {
        Property::forAll(
            'filters commute',
            static function (Randomizer $r): array {
                $user = [self::USER, self::OTHER][$r->getInt(0, 1)];
                $campaigns = self::$lookups['campaign'][$user];
                $countries = self::$lookups['country'][0];

                return [
                    'user' => $user,
                    'campaign' => $campaigns[$r->getInt(0, count($campaigns) - 1)],
                    'country' => $countries[$r->getInt(0, count($countries) - 1)],
                    'breakdown' => ['keyword', 'ppc_network'][$r->getInt(0, 1)],
                ];
            },
            static function (array $case): void {
                $c = new ReportsController(self::$db, $case['user']);
                $one = $c->breakdown(['aff_campaign_id' => (string) $case['campaign'], 'country_id' => (string) $case['country'],
                    'breakdown' => $case['breakdown'], 'limit' => 500]);
                $two = $c->breakdown(['limit' => 500, 'breakdown' => $case['breakdown'], 'country_id' => (string) $case['country'],
                    'aff_campaign_id' => (string) $case['campaign']]);
                self::assertSame($one['data'], $two['data']);

                $clicks = [];
                foreach ($one['data'] as $row) {
                    $clicks[(int) $row['id']] = $row['total_clicks'];
                }
                ksort($clicks);
                self::assertSame(
                    self::expected($case['user'], $case['breakdown'], ['aff_campaign_id' => $case['campaign'], 'country_id' => $case['country']]),
                    $clicks
                );
            },
            60
        );
    }
}
