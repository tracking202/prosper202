<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Admin\Actions;
use Prosper202\OrderAttribution\Admin\AdsTab;
use Prosper202\OrderAttribution\Admin\OrdersTab;
use Prosper202\OrderAttribution\Admin\RangeForm;
use Prosper202\OrderAttribution\Labels;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Report\Orders;
use Prosper202\OrderAttribution\Report\Query;
use Prosper202\OrderAttribution\Report\Range;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Touches;

/** The report's queries against the same sums worked out one order at a time. All of it in March 2019, a month no store here has. */
final class ReportTest extends TestCase
{
    const FIRST_ID = 900000000;
    const MARCH = array('from' => '2019-03-01', 'to' => '2019-03-31');

    /** @var array<int, array<string, mixed>> */
    private $touches = array();
    /** @var array<int, array<string, mixed>> */
    private $orders = array();
    /** @var array<int, array{0: string, 1: callable}> */
    private $hooks = array();
    /** @var string */
    private $zone;

    protected function setUp(): void
    {
        $this->clean();
        $this->zone = (string) get_option('timezone_string');
        update_option('timezone_string', 'America/New_York');
    }

    protected function tearDown(): void
    {
        update_option('timezone_string', $this->zone);
        $_GET = array();
        foreach ($this->hooks as $hook) {
            remove_filter(...$hook);
        }
        $this->clean();
    }

    /** Listens until the test ends. Other plugins may be listening beside it. */
    private function on(string $hook, callable $work, int $args = 1): void
    {
        add_filter($hook, $work, 10, $args);
        $this->hooks[] = array($hook, $work);
    }

    private function clean(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE order_id >= %d', Schema::table('orders'), self::FIRST_ID));
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE touched_gmt < '2020-01-01'", Schema::table('touches')));
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE name LIKE 'T: %%'", Schema::table('labels')));
    }

    private function touch(array $touch, string $at): int
    {
        $touch += array('is_ad' => 2, 'platform' => 'google', 'source' => 'google');
        $id = Touches::store(bin2hex(random_bytes(16)), $touch, strtotime($at . ' UTC'));
        $this->touches[$id] = $touch + array('campaign' => '', 'content' => '', 'term' => '', 'campaign_id' => '', 'adgroup_id' => '', 'ad_id' => '', 'at' => $at);
        return $id;
    }

    private function order(array $row, string $at): int
    {
        $id = self::FIRST_ID + count($this->orders) + 1;
        $row += array('root_order_id' => $id, 'kind' => 'order', 'created_gmt' => $at, 'evidence' => 'browser', 'ad_touch_id' => 0, 'last_touch_id' => 0, 'first_touch_id' => 0, 'woo_source' => '', 'status' => 'completed', 'counted' => 1, 'currency' => 'USD', 'decimals' => 2, 'gross' => 0, 'refunded' => 0, 'synced_gmt' => $at);
        $row['net'] = $row['gross'] - $row['refunded'];
        OrderRows::save($id, $row);
        $this->orders[$id] = $row;
        return $id;
    }

    /** A store's month of everything at once, always the same. */
    private function makeMonth(): void
    {
        mt_srand(7);
        $ads = array(
            array('campaign_id' => '11', 'campaign' => '11', 'adgroup_id' => '21', 'ad_id' => '31', 'content' => '31', 'term' => 'a word'),
            array('campaign_id' => '11', 'campaign' => '11', 'adgroup_id' => '21', 'ad_id' => '32'),
            array('campaign_id' => '11', 'adgroup_id' => '22', 'ad_id' => '33'),
            array('campaign_id' => '12'),
            array('campaign' => 'Spring', 'content' => 'Mug'),
            array('campaign' => 'spring ', 'content' => 'mug'),
            array(),
            array('platform' => 'meta', 'is_ad' => 1, 'source' => 'fb'),
            array('platform' => 'meta', 'campaign' => 'Spring', 'campaign_id' => '11', 'term' => 'Cooks', 'adgroup_id' => '41', 'content' => 'Mug', 'ad_id' => '51'),
            array('platform' => 'meta', 'campaign' => 'Spring', 'term' => 'Cooks', 'content' => 'Mug'),
            array('platform' => '', 'is_ad' => 0, 'source' => 'newsletter', 'campaign' => 'March'),
            array('platform' => '', 'is_ad' => 0, 'source' => 'partner', 'campaign' => 'March'),
        );
        $clicks = array();
        for ($i = 0; $i < 90; $i++) {
            $clicks[] = $this->touch($ads[mt_rand(0, count($ads) - 1)], gmdate('Y-m-d H:i:s', mt_rand(strtotime('2019-02-25 UTC'), strtotime('2019-04-03 UTC'))));
        }
        $ad = static function (int $id, array $touches): int {
            return $id && $touches[$id]['is_ad'] > 0 ? $id : 0;
        };
        for ($i = 0; $i < 220; $i++) {
            $last = mt_rand(0, 2) ? $clicks[mt_rand(0, 89)] : 0;
            $first = $last ? $clicks[mt_rand(0, 89)] : 0;
            $euros = mt_rand(0, 4) === 0;
            $gross = mt_rand(100, 50000);
            $renews = $i > 60 && mt_rand(0, 3) === 0;
            $this->order(array(
                'root_order_id' => $renews ? self::FIRST_ID + mt_rand(1, 40) : self::FIRST_ID + $i + 1,
                'kind' => $renews ? 'renewal' : 'order',
                'ad_touch_id' => $renews ? 0 : ($ad($last, $this->touches) ?: $ad($first, $this->touches)),
                'last_touch_id' => $renews ? 0 : $last,
                'first_touch_id' => $renews ? 0 : $first,
                'evidence' => $last && !$renews ? array('browser', 'email', 'account')[mt_rand(0, 2)] : 'none',
                'woo_source' => $renews ? '' : array('organic:google', 'organic:bing', 'typein', '', 'referral:x.example')[mt_rand(0, 4)],
                'counted' => mt_rand(0, 9) ? 1 : 0,
                'currency' => $euros ? 'EUR' : 'USD',
                'gross' => $gross,
                'refunded' => mt_rand(0, 5) ? 0 : mt_rand(1, $gross),
            ), gmdate('Y-m-d H:i:s', mt_rand(strtotime('2019-02-27 UTC'), strtotime('2019-04-02 UTC'))));
        }
    }

    /** As the database here compares names: MySQL by sound, SQLite by letter. */
    private static function fold(string $name): string
    {
        return strpos((string) $GLOBALS['wpdb']->db_server_info(), 'SQLite') === false && !defined('SQLITE_DB_DROPIN_VERSION') ? strtolower(rtrim($name)) : $name;
    }

    /** The click an order is counted for. One that is later than the order has the number of one that is lost, and is none. */
    private function clickOf(array $order, string $column): ?array
    {
        $touch = $this->touches[$order[$column]] ?? null;
        return $touch !== null && $touch['at'] <= $order['created_gmt'] ? $touch : null;
    }

    /** What the report must say, found by following each order and click by hand. */
    private function expected(string $by, string $credit, string $currency): array
    {
        $column = array('ad' => 'ad_touch_id', 'last' => 'last_touch_id', 'first' => 'first_touch_id')[$credit];
        $inMarch = static function (string $gmt): bool {
            $local = (new DateTimeImmutable($gmt, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/New_York'))->format('Y-m-d');
            return $local >= '2019-03-01' && $local <= '2019-03-31';
        };
        $place = function (?array $touch) use ($by): string {
            if ($touch === null) {
                return 'none';
            }
            $key = ($touch['is_ad'] > 0 ? 'ad/' . $touch['platform'] : 'link/');
            $names = array('campaign' => $touch['campaign'], 'adgroup' => $touch['platform'] === 'meta' ? $touch['term'] : '', 'ad' => $touch['content']);
            foreach (array('platform' => array(), 'campaign' => array('campaign'), 'adgroup' => array('campaign', 'adgroup'), 'ad' => array('campaign', 'adgroup', 'ad'))[$by] as $level) {
                $key .= '/' . ($touch[$level . '_id'] !== '' ? 'id:' . $touch[$level . '_id'] : 'name:' . self::fold($names[$level]));
            }
            return $key;
        };
        $empty = array('clicks' => 0, 'orders' => 0, 'renewal_orders' => 0, 'gross' => 0, 'renewals' => 0, 'refunded' => 0, 'net' => 0);
        $want = array();
        foreach ($this->orders as $row) {
            if (!$row['counted'] || $row['currency'] !== $currency || !$inMarch($row['created_gmt'])) {
                continue;
            }
            $key = $place($this->clickOf($this->orders[$row['root_order_id']], $column));
            $sum = ($want[$key] ?? array()) + $empty;
            $renewal = $row['kind'] === 'renewal';
            $sum[$renewal ? 'renewal_orders' : 'orders']++;
            $sum[$renewal ? 'renewals' : 'gross'] += $row['gross'];
            $sum['refunded'] += $row['refunded'];
            $sum['net'] += $row['gross'] - $row['refunded'];
            $want[$key] = $sum;
        }
        foreach ($this->touches as $touch) {
            if ($inMarch($touch['at']) && ($credit !== 'ad' || $touch['is_ad'] > 0)) {
                $key = $place($touch);
                $want[$key] = ($want[$key] ?? array()) + $empty;
                $want[$key]['clicks']++;
            }
        }
        ksort($want);
        return $want;
    }

    private static function got(array $rows, string $by): array
    {
        $got = array();
        foreach ($rows as $row) {
            $key = $row['group'] === 'none' ? 'none' : $row['group'] . '/' . $row['platform'];
            foreach ($row['group'] === 'none' ? array() : Query::LEVELS[$by] as $level) {
                $key .= '/' . ($row[$level . '_id'] !== '' ? 'id:' . $row[$level . '_id'] : 'name:' . self::fold($row[$level]));
            }
            self::assertArrayNotHasKey($key, $got, 'one thing has two rows');
            $got[$key] = array('clicks' => (int) $row['clicks']) + array_intersect_key($row, array_flip(array('orders', 'renewal_orders', 'gross', 'renewals', 'refunded', 'net')));
            self::assertSame($row['net'], $row['gross'] + $row['renewals'] - $row['refunded'], $key);
        }
        ksort($got);
        return $got;
    }

    public function testEveryLevelSaysWhatTheOrdersSay(): void
    {
        $this->makeMonth();
        foreach (array('ad', 'last', 'first') as $credit) {
            foreach (array('platform', 'campaign', 'adgroup', 'ad') as $by) {
                foreach (array('USD', 'EUR') as $currency) {
                    $query = self::MARCH + array('by' => $by, 'credit' => $credit, 'currency' => $currency);
                    $want = $this->expected($by, $credit, $currency);
                    $this->assertNotEmpty($want);
                    $this->assertSame($want, array_map(static function ($row) use ($want) {
                        return array_replace(reset($want), $row);
                    }, self::got(Query::rows($query), $by)), "$by, $credit, $currency");
                }
            }
        }
    }

    public function testTheOrdersBehindARowAreTheOnesItCounts(): void
    {
        $this->makeMonth();
        foreach (array('ad', 'last') as $credit) {
            foreach (Query::rows(self::MARCH + array('by' => 'ad', 'credit' => $credit, 'currency' => 'USD', 'group' => 'ad')) as $row) {
                $narrow = self::MARCH + array('credit' => $credit, 'currency' => 'USD', 'group' => 'ad', 'platform' => $row['platform']);
                foreach (array('campaign', 'adgroup', 'ad') as $level) {
                    $narrow[$level] = Query::key($row[$level . '_id'] !== '', $row[$level . '_id'] !== '' ? $row[$level . '_id'] : $row[$level]);
                }
                $found = Orders::page($narrow + array('page' => 1, 'per_page' => 500));
                $this->assertSame($row['orders'] + $row['renewal_orders'], $found['total'], wp_json_encode($narrow));
                $this->assertCount($found['total'], $found['rows']);
                $this->assertSame($row['net'], array_sum(array_column($found['rows'], 'net')));
                $this->assertCount($found['total'], iterator_to_array(Orders::each($narrow), false));
            }
        }
    }

    public function testAnOrderWithNoAdIsNeverHidden(): void
    {
        $this->makeMonth();
        $query = self::MARCH + array('currency' => 'USD');
        $sums = Query::totals($query);
        $sources = Query::withoutAd($query);
        $this->assertSame($sums['none']['orders'], array_sum(array_column($sources, 'orders')));
        $this->assertSame($sums['none']['net'], array_sum(array_column($sources, 'net')));
        $this->assertContains('', array_column($sources, 'source'), 'the ones WooCommerce knows nothing of');
        // A renewal counts under its first order's source, as WooCommerce notes none for it.
        list($from, $to) = Range::bounds('2019-03-01', '2019-03-31', wp_timezone());
        $want = array();
        foreach ($this->orders as $row) {
            $root = $this->orders[$row['root_order_id']];
            if ($row['counted'] && $row['currency'] === 'USD' && $row['created_gmt'] >= $from && $row['created_gmt'] < $to && $this->clickOf($root, 'ad_touch_id') === null) {
                $want[$root['woo_source']] = ($want[$root['woo_source']] ?? 0) + $row['net'];
            }
        }
        $this->assertEquals($want, array_column($sources, 'net', 'source'));
        foreach (array('organic' => 'organic:*', 'typein' => 'typein', '' => ':*') as $kind => $filter) {
            $want = array_sum(array_map(static function ($row) use ($kind) {
                return explode(':', $row['source'])[0] === $kind ? $row['orders'] : 0;
            }, $sources));
            $this->assertGreaterThan(0, $want);
            $this->assertSame($want, Orders::page($query + array('credit' => 'ad', 'group' => 'none', 'woo' => $filter, 'kind' => 'order', 'page' => 1, 'per_page' => 1))['total'], $filter);
        }
    }

    public function testTheChartAddsUpAndKeepsToTheStoresDays(): void
    {
        $this->makeMonth();
        $late = $this->touch(array('campaign_id' => '11'), '2019-03-09 10:00:00');
        // Half past eleven in the evening of 9 March in New York; an hour later the clocks there have changed.
        $this->order(array('ad_touch_id' => $late, 'gross' => 7700000), '2019-03-10 04:30:00');
        $query = self::MARCH + array('currency' => 'USD');
        $bars = Query::bars($query, Range::custom('2019-03-01', '2019-03-31'));
        $this->assertCount(31, $bars);
        $this->assertGreaterThanOrEqual(7700000 - 600000, $bars['2019-03-09']['ad']);
        $this->assertLessThan(7000000, $bars['2019-03-10']['ad']);
        $sums = Query::totals($query);
        $this->assertSame($sums['ad']['net'], array_sum(array_column($bars, 'ad')));
        $this->assertSame($sums['none']['net'] + $sums['link']['net'], array_sum(array_column($bars, 'other')));
    }

    public function testALongListLosesNoOrderBetweenItsParts(): void
    {
        for ($i = 0; $i < 1100; $i++) {
            $this->order(array('gross' => 1), '2019-03-05 11:00:0' . ($i % 2));
        }
        $ids = array_column(iterator_to_array(Orders::each(self::MARCH + array('credit' => 'ad', 'currency' => 'USD')), false), 'order_id');
        $this->assertCount(1100, $ids);
        $this->assertCount(1100, array_unique($ids));
    }

    public function testARenewalIsForTheAdOfTheOrderThatBeganIt(): void
    {
        $click = $this->touch(array('campaign_id' => '77'), '2018-11-01 10:00:00');
        $first = $this->order(array('ad_touch_id' => $click, 'gross' => 1800), '2018-11-01 11:00:00');
        $renewal = $this->order(array('root_order_id' => $first, 'kind' => 'renewal', 'evidence' => 'none', 'gross' => 1800, 'refunded' => 300), '2019-03-05 11:00:00');
        $rows = Query::rows(self::MARCH + array('by' => 'campaign', 'currency' => 'USD'));
        $this->assertCount(1, $rows);
        $this->assertSame(array('77', 0, 1, 0, 1800, 300, 1500), array($rows[0]['id'], $rows[0]['orders'], $rows[0]['renewal_orders'], $rows[0]['gross'], $rows[0]['renewals'], $rows[0]['refunded'], $rows[0]['net']));
        $this->assertSame('77', Orders::one($renewal)['campaign_id']);
        $this->assertSame('1500', (string) Orders::one($first)['renewed'][0]['net']);
    }

    public function testMoneyOfTwoScalesIsPutOnOneBeforeItIsAdded(): void
    {
        $click = $this->touch(array('campaign_id' => '78'), '2019-03-01 15:00:00');
        $this->order(array('ad_touch_id' => $click, 'gross' => 1050, 'decimals' => 2), '2019-03-02 15:00:00');
        $this->order(array('ad_touch_id' => $click, 'gross' => 10, 'decimals' => 0), '2019-03-02 15:00:00');
        $this->order(array('ad_touch_id' => $click, 'gross' => 10123, 'decimals' => 3, 'currency' => 'EUR'), '2019-03-02 15:00:00');
        $rows = Query::rows(self::MARCH + array('by' => 'campaign'));
        $money = array();
        foreach ($rows as $row) {
            $money[$row['currency']] = array($row['net'], $row['decimals'], $row['clicks']);
        }
        $this->assertEqualsCanonicalizing(array('USD', 'EUR'), array_keys($money));
        $this->assertSame(array(2050, 2), array_slice($money['USD'], 0, 2));
        $this->assertSame(array(10123, 3), array_slice($money['EUR'], 0, 2));
        $this->assertSame(1, (int) $money['USD'][2] + (int) $money['EUR'][2], 'the one click is counted once');
    }

    public function testANameGivenHereStandsBeforeTheOneInTheLink(): void
    {
        $click = $this->touch(array('platform' => 'meta', 'campaign_id' => '79', 'campaign' => 'Link name', 'adgroup_id' => '80', 'term' => 'Set name'), '2019-03-01 15:00:00');
        $this->order(array('ad_touch_id' => $click, 'gross' => 100), '2019-03-02 15:00:00');
        $name = static function (string $by) {
            return Query::rows(self::MARCH + array('by' => $by, 'currency' => 'USD'))[0]['name'];
        };
        $this->assertSame(array('Link name', 'Set name'), array($name('campaign'), $name('adgroup')));
        $this->assertSame('', Labels::save('meta', 'campaign', '79', 'T: mine'));
        $this->assertSame('T: mine', $name('campaign'));
        $this->assertSame('T: mine', Orders::page(self::MARCH + array('credit' => 'ad', 'currency' => 'USD', 'page' => 1, 'per_page' => 5))['rows'][0]['campaign_name']);
        Labels::save('meta', 'campaign', '79', '');
        $this->assertSame('Link name', $name('campaign'));
    }

    public function testIdsFoundLaterFillWhatTheLinkLeftOut(): void
    {
        global $wpdb;
        $bare = $this->touch(array(), '2019-03-01 15:00:00');
        $told = $this->touch(array('campaign_id' => '81'), '2019-03-01 15:00:00');
        foreach (array($bare, $told) as $click) {
            $this->order(array('ad_touch_id' => $click, 'gross' => 100), '2019-03-02 15:00:00');
        }
        $table = $wpdb->prefix . 'prosper202_test_found';
        $wpdb->query("DROP TABLE IF EXISTS $table");
        $wpdb->query("CREATE TABLE $table (touch_id bigint(20) unsigned NOT NULL, campaign_id varchar(64) NOT NULL DEFAULT '', adgroup_id varchar(64) NOT NULL DEFAULT '', ad_id varchar(64) NOT NULL DEFAULT '', PRIMARY KEY (touch_id)) " . $wpdb->get_charset_collate());
        $wpdb->query($wpdb->prepare("INSERT INTO %i VALUES (%d, '82', '83', '84'), (%d, '99', '', '')", $table, $bare, $told));
        $ids = static function (string $by) {
            $ids = array_column(Query::rows(self::MARCH + array('by' => $by, 'currency' => 'USD')), 'id');
            sort($ids);
            return $ids;
        };
        $this->assertSame(array('', '81'), $ids('campaign'));
        $this->on('prosper202_oa_found_ids_table', static function () use ($table) {
            return $table;
        });
        try {
            $this->assertSame(array('81', '82'), $ids('campaign'), 'what the link said stays');
            $this->assertSame(array('', '84'), $ids('ad'));
            $this->assertSame(1, Orders::page(self::MARCH + array('credit' => 'ad', 'currency' => 'USD', 'campaign' => 'id:82', 'page' => 1, 'per_page' => 5))['total']);
        } finally {
            $wpdb->query("DROP TABLE $table");
        }
    }

    /** A large store's has more than memory holds twice, and an add-on needs some for what it adds. */
    public function testAReportLeavesNoCopyBehind(): void
    {
        global $wpdb;
        $click = $this->touch(array('campaign_id' => '85'), '2019-03-01 15:00:00');
        $this->order(array('ad_touch_id' => $click, 'gross' => 9000), '2019-03-02 15:00:00');
        $left = null;
        $this->on('prosper202_oa_report_rows', static function ($rows) use (&$left, $wpdb) {
            $left = $wpdb->last_result;
            return $rows;
        });
        $this->assertCount(1, Query::rows(self::MARCH + array('by' => 'ad', 'currency' => 'USD')));
        $this->assertSame(array(), $left);
    }

    public function testAnAddOnCanAddRowsAndColumns(): void
    {
        $click = $this->touch(array('campaign_id' => '85'), '2019-03-01 15:00:00');
        $this->order(array('ad_touch_id' => $click, 'gross' => 9000), '2019-03-02 15:00:00');
        $this->on('prosper202_oa_report_rows', static function ($rows) {
            foreach ($rows as $at => $row) {
                $rows[$at]['cost'] = 1234;
                $rows[$at]['notes'] = array('cost' => 'of 3 days');
            }
            $rows[] = array('platform' => 'google', 'currency' => 'USD', 'decimals' => 2, 'campaign_id' => '86', 'campaign' => 'Never clicked', 'cost' => 500);
            return $rows;
        });
        $this->on('prosper202_oa_report_columns', static function ($columns) {
            return $columns + array('cost' => array('label' => 'Cost', 'type' => 'money', 'help' => ''));
        });
        $rows = Query::rows(self::MARCH + array('by' => 'campaign', 'currency' => 'USD'));
        $this->assertSame(array('85', '86'), array_column($rows, 'id'));
        $lines = iterator_to_array(Actions::reportLines(self::MARCH + array('currency' => 'USD', 'credit' => 'ad')), false);
        $this->assertSame(array('Cost', 'Cost note'), array_slice($lines[0], -2));
        $this->assertSame(array('12.34', 'of 3 days'), array_slice($lines[1], -2));
        $this->assertSame(count($lines[0]), count($lines[2]));
    }

    /** The sentence, the list, its file and the chart count the same things and call them the same. */
    public function testOrdersAndRenewalsAreCountedApartEverywhere(): void
    {
        $click = $this->touch(array('campaign_id' => '77'), '2019-03-01 10:00:00');
        $firsts = array();
        for ($i = 0; $i < 3; $i++) {
            $firsts[] = $this->order(array('ad_touch_id' => $click, 'gross' => 1000), '2019-03-02 11:00:00');
        }
        $this->order(array('evidence' => 'none', 'gross' => 500), '2019-03-02 11:00:00');
        foreach (array_slice($firsts, 0, 2) as $first) {
            $this->order(array('root_order_id' => $first, 'kind' => 'renewal', 'evidence' => 'none', 'gross' => 1000), '2019-03-05 11:00:00');
        }
        $read = static function (callable $render, array $asked): string {
            $_GET = $asked + array('range' => 'custom', 'from' => '2019-03-01', 'to' => '2019-03-31');
            ob_start();
            $render();
            return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags(str_replace('<', ' <', ob_get_clean())))));
        };
        $ads = $read(array(AdsTab::class, 'render'), array('tab' => 'ads'));
        $this->assertMatchesRegularExpression('/Ads brought in \$\s?50\.00 from 3 orders and 2 renewals\./u', $ads);
        $this->assertStringContainsString('The ad is known for 3 of 4 orders (75%).', $ads);
        $this->assertMatchesRegularExpression('/From ads No ad known/', $ads, 'the chart\'s own words');
        $this->assertStringContainsString('Sales include tax and shipping', $ads);
        $this->assertStringContainsString('with what the platform charged you', $ads);
        $orders = $read(array(OrdersTab::class, 'render'), array('tab' => 'orders'));
        $this->assertStringContainsString('4 orders and 2 renewals', $orders);
        $this->assertStringNotContainsString('Paid', $orders);
        $this->assertStringContainsString('2 renewals Download', $read(array(OrdersTab::class, 'render'), array('tab' => 'orders', 'kind' => 'renewal')));
        $this->assertStringContainsString('4 orders Download', $read(array(OrdersTab::class, 'render'), array('tab' => 'orders', 'kind' => 'order')));
        $this->on('prosper202_oa_report_columns', static function ($columns) {
            return $columns + array('cost' => array('label' => 'Cost', 'type' => 'money', 'help' => 'What it cost.'));
        });
        $withCosts = $read(array(AdsTab::class, 'render'), array('tab' => 'ads'));
        $this->assertStringNotContainsString('with what the platform charged you', $withCosts, 'an add-on shows the costs already');
        $this->assertStringContainsString('Cost What it cost.', $withCosts);
    }

    public function testTheAdWorthMostIsTheOneTheOrdersSay(): void
    {
        $this->makeMonth();
        foreach (array('ad', 'last', 'first') as $credit) {
            foreach (array('USD', 'EUR') as $currency) {
                $want = array_filter($this->expected('ad', $credit, $currency), static function ($sum, $key) {
                    return strpos($key, 'ad/') === 0 && substr($key, -5) !== 'name:' && $sum['net'] > 0;
                }, ARRAY_FILTER_USE_BOTH);
                uasort($want, static function ($a, $b) {
                    return $b['net'] <=> $a['net'];
                });
                $best = Query::best(self::MARCH + array('currency' => $currency, 'credit' => $credit));
                $this->assertSame(array(key($want) => array('clicks' => 0) + current($want)), self::got(array($best), 'ad'), $credit . ' ' . $currency);
            }
        }
    }

    public function testTheAdWorthMostIsNamedWithAWayToItsOrders(): void
    {
        $unnamed = $this->touch(array('campaign_id' => '12'), '2019-03-01 10:00:00');
        $this->order(array('ad_touch_id' => $unnamed, 'gross' => 90000), '2019-03-02 11:00:00');
        $render = static function (): string {
            $_GET = array('tab' => 'ads', 'range' => 'custom', 'from' => '2019-03-01', 'to' => '2019-03-31');
            ob_start();
            AdsTab::render();
            return (string) ob_get_clean();
        };
        $this->assertStringNotContainsString('Worth most', $render(), 'several ads that no link tells apart are not one ad');
        $mug = $this->touch(array('platform' => 'meta', 'campaign' => 'Spring & co', 'campaign_id' => '11', 'term' => 'Cooks', 'adgroup_id' => '41', 'content' => '<b>Mug</b> 1', 'ad_id' => '51'), '2019-03-01 10:00:00');
        $other = $this->touch(array('ad_id' => '52', 'campaign_id' => '12'), '2019-03-01 10:00:00');
        $this->order(array('ad_touch_id' => $other, 'gross' => 5000, 'refunded' => 4000), '2019-03-02 11:00:00');
        $mine = array($this->order(array('ad_touch_id' => $mug, 'gross' => 3000), '2019-03-02 11:00:00'));
        $mine[] = $this->order(array('root_order_id' => $mine[0], 'kind' => 'renewal', 'evidence' => 'none', 'gross' => 1000), '2019-03-05 11:00:00');
        preg_match('/<p class="p202-best">(.*?)<\/p>/s', $render(), $line);
        $this->assertStringContainsString('&lt;b&gt;Mug', $line[1]);
        $this->assertMatchesRegularExpression('/^Worth most: <b>Mug<\/b> 1, in Spring & co on Meta \(Facebook, Instagram\): \$\s?40\.00 from 1 order and 1 renewal\.$/u', html_entity_decode(wp_strip_all_tags($line[1])));
        preg_match('/href="([^"]+)"/', $line[1], $link);
        parse_str((string) wp_parse_url(html_entity_decode($link[1]), PHP_URL_QUERY), $asked);
        $_GET = $asked;
        $found = iterator_to_array(Orders::each(OrdersTab::query(RangeForm::read(), OrdersTab::filters())), false);
        $this->assertEqualsCanonicalizing($mine, array_map('intval', array_column($found, 'order_id')));
    }

    public function testAnAdWithoutAnOrderHasItsZerosWrittenAsTheOtherAmounts(): void
    {
        $this->touch(array('platform' => 'tiktok'), '2019-03-01 10:00:00');
        foreach (array('USD' => array(2, '$0.00', '0.00'), 'XOF' => array(0, 'CFA0', '0'), 'KWD' => array(3, '0.000', '0.000')) as $currency => list($decimals, $shown, $written)) {
            $this->order(array('evidence' => 'none', 'gross' => 500, 'currency' => $currency, 'decimals' => $decimals), '2019-03-02 11:00:00');
            $_GET = array('tab' => 'ads', 'range' => 'custom', 'from' => '2019-03-01', 'to' => '2019-03-31', 'currency' => $currency);
            ob_start();
            AdsTab::render();
            preg_match('/<tr[^>]*data-path="tiktok".*?data-column="net"[^>]*>(.*?)<\/td>/s', ob_get_clean(), $cell);
            $this->assertStringEndsWith($shown, preg_replace('/[\s\x{A0}]/u', '', html_entity_decode(wp_strip_all_tags($cell[1]))), $currency);
            $lines = iterator_to_array(Actions::reportLines(self::MARCH + array('currency' => $currency, 'credit' => 'ad')), false);
            $at = array_flip($lines[0]);
            $this->assertSame($written, $lines[1][$at['Worth']]);
        }
    }

    /** The list, its second page and its file hold the same orders, whatever the currencies. */
    public function testTheOrdersOfEveryCurrencyAreShownUntilOneIsChosen(): void
    {
        foreach (array('USD', 'USD', 'EUR') as $currency) {
            $this->order(array('gross' => 100, 'currency' => $currency), '2019-03-02 11:00:00');
        }
        foreach (array('' => 3, 'USD' => 2, 'EUR' => 1) as $currency => $count) {
            $_GET = array('tab' => 'orders', 'range' => 'custom', 'from' => '2019-03-01', 'to' => '2019-03-31') + array_filter(array('currency' => $currency));
            ob_start();
            OrdersTab::render();
            $html = ob_get_clean();
            $this->assertStringContainsString(">$count order" . ($count > 1 ? 's' : '') . '</h2>', $html);
            $this->assertMatchesRegularExpression('/<option value="' . $currency . '" selected=\'selected\'>/', $html, 'the choice that is shown');
            preg_match('/href="([^"]*orders_csv[^"]*)"/', $html, $link);
            parse_str((string) wp_parse_url(html_entity_decode($link[1]), PHP_URL_QUERY), $_GET);
            $this->assertCount($count + 1, iterator_to_array(Actions::orderLines(Orders::each(OrdersTab::query(OrdersTab::read(), OrdersTab::filters()))), false), "the file, currency '$currency'");
        }
    }

    public function testTheCsvHoldsEveryOrderOnce(): void
    {
        $this->makeMonth();
        $query = self::MARCH + array('currency' => 'USD', 'credit' => 'ad');
        $lines = iterator_to_array(Actions::reportLines($query), false);
        $titles = array_flip($lines[0]);
        $sums = Query::totals($query);
        $this->assertSame($sums['all']['orders'], array_sum(array_column(array_slice($lines, 1), $titles['Orders'])));
        $this->assertEqualsWithDelta($sums['all']['net'] / 100, array_sum(array_column(array_slice($lines, 1), $titles['Worth'])), 0.001);
        $orders = iterator_to_array(Actions::orderLines(Orders::each($query)), false);
        $this->assertCount($sums['all']['orders'] + $sums['all']['renewal_orders'] + 1, $orders);
        foreach ($orders as $line) {
            $this->assertCount(count($orders[0]), $line);
        }
    }

    /** What MySQL takes for one name is one line, whoever clicks and orders under which spelling. */
    public function testNamesTheDatabaseCallsEqualAreOneLine(): void
    {
        global $wpdb;
        foreach (array(array('T: straße', 'T: strasse'), array('T: Été', 'T: ete'), array("T: caf\u{e9}", "T: cafe\u{301}"), array('T: tea ', 'T: TEA')) as $i => $names) {
            $equal = (bool) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i a INNER JOIN %i b ON a.campaign = b.campaign WHERE a.touch_id = %d AND b.touch_id = %d', Schema::table('touches'), Schema::table('touches'), $this->touch(array('campaign' => $names[0]), "2019-03-0" . (1 + 2 * $i) . ' 10:00:00'), $this->touch(array('campaign' => $names[1]), "2019-03-0" . (2 + 2 * $i) . ' 10:00:00')));
            // The order's click has the later spelling, the report's name for the clicks is the first one's.
            $this->order(array('ad_touch_id' => array_key_last($this->touches), 'net' => 100 + $i, 'gross' => 100 + $i), '2019-03-20 10:00:00');
            $rows = array_values(array_filter(Query::rows(self::MARCH + array('by' => 'campaign')), static function ($row) use ($names) {
                return in_array(trim((string) $row['campaign']), array_map('trim', $names), true) || in_array(trim((string) ($row['name'] ?? '')), array_map('trim', $names), true);
            }));
            $this->assertSame($equal ? array(array(2, 1)) : array(array(1, 0), array(1, 1)), array_map(static function ($row) {
                return array((int) $row['clicks'], (int) $row['orders']);
            }, $rows), $names[0]);
        }
    }

    /** An add-on knows what an ad cost: the one that only costs has to be seen, however many others sold a little. */
    public function testALotOfMoneyEitherWayComesFirst(): void
    {
        for ($i = 1; $i <= AdsTab::ROWS_MAX; $i++) {
            $this->order(array('ad_touch_id' => $this->touch(array('campaign' => "T: small $i"), '2019-03-05 10:00:00'), 'gross' => 100 + $i), '2019-03-06 10:00:00');
        }
        $this->order(array('ad_touch_id' => $this->touch(array('campaign' => 'T: dear'), '2019-03-05 10:00:00'), 'gross' => 9000), '2019-03-06 10:00:00');
        $query = self::MARCH + array('by' => 'campaign', 'group' => 'ad', 'platform' => 'google', 'currency' => 'USD');
        $this->assertSame(array('T: dear', 'T: small 100', 'T: small 99'), array_slice(array_column(Query::rows($query), 'campaign'), 0, 3), 'by worth when nobody says more');
        $this->on('prosper202_oa_report_rows', static function (array $rows, array $query) {
            return $query['by'] !== 'campaign' ? $rows : array_merge($rows, array_map(static function ($row) {
                return $row + array('group' => 'ad', 'platform' => 'google', 'currency' => 'USD', 'decimals' => 2);
            }, array(
                array('campaign' => 'T: free'),
                array('campaign' => 'T: lost', 'weight' => -8700),
                array('campaign' => 'T: no cents', 'weight' => 88, 'decimals' => 0),
                array('campaign' => 'T: seven', 'weight' => 700, 'net' => 1),
                array('campaign' => 'T: seven, and sold', 'weight' => 700, 'net' => 650),
                array('campaign' => 'T: unreadable', 'weight' => 'much', 'net' => 600),
            )));
        }, 2);
        $names = array_column(Query::rows($query), 'campaign');
        $this->assertSame(array('T: dear', 'T: no cents', 'T: lost', 'T: seven, and sold', 'T: seven', 'T: unreadable', 'T: small 100'), array_slice($names, 0, 7));
        $this->assertSame('T: free', end($names));

        $_GET = array('tab' => 'ads', 'range' => 'custom', 'from' => '2019-03-01', 'to' => '2019-03-31');
        ob_start();
        AdsTab::renderBelow('google');
        $shown = html_entity_decode(wp_strip_all_tags(ob_get_clean()));
        $this->assertStringContainsString('T: lost', $shown);
        $this->assertStringNotContainsString('T: free', $shown);
        $this->assertStringContainsString('These are the 100 with the largest amounts. The CSV has the other ' . (count($names) - 100) . ' too.', $shown);
    }

    public function testWhatMakesNoSenseIsRefused(): void
    {
        foreach (array(array('by' => 'browser'), array('credit' => 'all'), array('from' => '2019-02-30'), array('campaign' => '11')) as $wrong) {
            try {
                Query::rows($wrong + self::MARCH);
                $this->fail('accepted ' . wp_json_encode($wrong));
            } catch (InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
