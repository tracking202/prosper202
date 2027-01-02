<?php

namespace Prosper202\OrderAttribution\Report;

use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\Labels;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Schema;

defined('ABSPATH') || exit;

/**
 * Orders one by one, each with its ad. The query is Report\Query's, and also:
 *   evidence   'browser', 'account', 'email', 'woocommerce', or why there is none: 'no_consent', 'no_answer' or 'staff'
 *   kind       'order' or 'renewal'
 *   woo        a stored source of orders with no ad, or a kind of source followed by ':*'
 *   uncounted  true to include orders that were not paid, failed or were cancelled
 *   search     an order number, an email or a name; looks through every day
 */
final class Orders
{
    const SEARCH_MAX = 1000;

    /**
     * @param array<string, mixed> $query with page (from 1) and per_page
     * @return array{rows: array<int, array<string, mixed>>, total: int, renewals: int} renewals are among the total
     */
    public static function page(array $query): array
    {
        global $wpdb;
        $query = Query::read($query);
        list($where, $values) = self::where($query);
        list($join, $tables) = self::tables($query['credit']);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed SQL of this class and Report\Query; values go through prepare().
        $count = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(CASE WHEN o.kind = 'renewal' THEN 1 ELSE 0 END), 0) AS renewals $join WHERE $where", array_merge($tables, $values)), ARRAY_A);
        Query::refuseFailure($count, 'counting the orders');
        $size = max(1, (int) ($query['per_page'] ?? 20));
        $from = (max(1, (int) ($query['page'] ?? 1)) - 1) * $size;
        return array('rows' => self::read($join, $tables, $where, $values, $size, $from), 'total' => (int) $count['n'], 'renewals' => (int) $count['renewals']);
    }

    /**
     * Every order of a query, newest first, read a few hundred at a time.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public static function each(array $query): \Generator
    {
        $query = Query::read($query);
        list($where, $values) = self::where($query);
        list($join, $tables) = self::tables($query['credit']);
        $after = '';
        $place = array();
        do {
            $rows = self::read($join, $tables, $where . $after, array_merge($values, $place), 500, 0);
            foreach ($rows as $row) {
                yield $row;
            }
            $last = end($rows);
            $after = ' AND (o.created_gmt < %s OR (o.created_gmt = %s AND o.order_id < %d))';
            $place = $last ? array($last['created_gmt'], $last['created_gmt'], $last['order_id']) : array();
        } while (count($rows) === 500);
    }

    /**
     * @param int[] $ids
     * @return array<int, array<string, mixed>> by order id, each with the last ad clicked; an order with no row yet is not among them
     */
    public static function many(array $ids): array
    {
        if (!$ids) {
            return array();
        }
        list($join, $tables) = self::tables('ad');
        $ids = array_map('intval', array_values($ids));
        return array_column(self::read($join, $tables, 'o.order_id IN (' . implode(', ', array_fill(0, count($ids), '%d')) . ')', $ids, count($ids), 0), null, 'order_id');
    }

    /** @return array<string, mixed>|null one order, with what its renewals have brought; null when it has no row yet */
    public static function one(int $orderId): ?array
    {
        global $wpdb;
        $row = self::many(array($orderId))[$orderId] ?? null;
        if ($row === null) {
            return null;
        }
        $sums = $wpdb->get_results($wpdb->prepare(
            "SELECT COUNT(*) AS n, SUM(net) AS net, currency, decimals FROM %i WHERE root_order_id = %d AND kind = 'renewal' AND counted = 1 GROUP BY currency, decimals",
            Schema::table('orders'),
            $row['root_order_id']
        ), ARRAY_A);
        Query::refuseFailure($sums, 'reading an order\'s renewals');
        $row['renewed'] = $sums;
        return $row;
    }

    /** @return array{0: string, 1: string[]} FROM and its joins, and the names in it */
    private static function tables(string $credit): array
    {
        $tables = array(Schema::table('orders'), Schema::table('orders'), Schema::table('touches'), Query::CREDITS[$credit]);
        $join = 'FROM %i o LEFT JOIN %i r ON r.order_id = o.root_order_id ' . Query::clickSql();
        if (Query::foundTable() !== '') {
            $join .= ' LEFT JOIN %i f ON f.touch_id = t.touch_id';
            $tables[] = Query::foundTable();
        }
        return array($join, $tables);
    }

    /** @return array{0: string, 1: array<int, mixed>} */
    private static function where(array $query): array
    {
        global $wpdb;
        list($narrow, $values) = Query::narrowed($query);
        $where = '1 = 1' . $narrow;
        $search = trim((string) ($query['search'] ?? ''));
        if ($search !== '') {
            if (is_email($search)) {
                $where .= ' AND o.email_hash = %s';
                $values[] = Identities::hash(Identities::EMAIL, $search);
            } else {
                $ids = self::search($search);
                $where .= ' AND o.order_id IN (' . implode(', ', array_fill(0, count($ids), '%d')) . ')';
                $values = array_merge($values, $ids);
            }
        } else {
            list($from, $to) = Range::bounds($query['from'], $query['to'], wp_timezone());
            $where .= ' AND o.created_gmt >= %s AND o.created_gmt < %s';
            array_push($values, $from, $to);
            if (empty($query['uncounted'])) {
                $where .= ' AND o.counted = 1';
            }
        }
        if ($query['currency'] !== '') {
            $where .= ' AND o.currency = %s';
            $values[] = $query['currency'];
        }
        if (isset($query['evidence'])) {
            $where .= ' AND ' . OrderRows::evidenceSql('o', 'r') . ' = %s';
            $values[] = $query['evidence'];
        }
        if (isset($query['kind'])) {
            $where .= $query['kind'] === 'renewal' ? " AND o.kind = 'renewal'" : " AND o.kind <> 'renewal'";
        }
        if (isset($query['woo'])) {
            $woo = (string) $query['woo'];
            if (substr($woo, -2) === ':*') {
                $where .= " AND (COALESCE(r.woo_source, '') = %s OR r.woo_source LIKE %s)";
                array_push($values, substr($woo, 0, -2), $wpdb->esc_like(substr($woo, 0, -1)) . '%');
            } else {
                $where .= " AND COALESCE(r.woo_source, '') = %s";
                $values[] = $woo;
            }
        }
        return array($where, $values);
    }

    /** @return int[] never empty, so that nothing found reads as nothing */
    private static function search(string $term): array
    {
        $term = ltrim($term, '#');
        $ids = $term === '' ? array() : array_map('intval', (array) wc_order_search($term));
        if (ctype_digit($term)) {
            array_unshift($ids, (int) $term);
        }
        return array_slice(array_values(array_unique($ids)), 0, self::SEARCH_MAX) ?: array(0);
    }

    /** @return array<int, array<string, mixed>> */
    private static function read(string $join, array $tables, string $where, array $values, int $limit, int $offset): array
    {
        global $wpdb;
        $ids = '';
        foreach (Labels::KINDS as $level) {
            $ids .= ', ' . Query::idSql($level) . " AS {$level}_id";
        }
        $group = Query::GROUP;
        // phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- as in page().
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT o.order_id, o.root_order_id, o.kind, o.created_gmt, o.status, o.counted, o.currency, o.decimals, o.gross, o.refunded, o.net,
                " . OrderRows::evidenceSql('o', 'r') . " AS evidence, COALESCE(r.woo_source, '') AS woo_source, r.created_gmt AS root_created_gmt, " . OrderRows::placedSql('r') . " AS root_placed_gmt,
                $group AS grp, t.touch_id, t.touched_gmt, t.is_ad, t.platform, t.click_id_type, t.click_id, t.source, t.medium, t.campaign, t.content, t.term,
                t.landing_path, t.referrer_host, t.device$ids
            $join WHERE $where ORDER BY o.created_gmt DESC, o.order_id DESC LIMIT %d OFFSET %d",
            array_merge($tables, $values, array($limit, $offset))
        ), ARRAY_A);
        // phpcs:enable
        Query::refuseFailure($rows, 'reading the orders');
        return self::named($rows);
    }

    private static function named(array $rows): array
    {
        $ids = array();
        foreach ($rows as $row) {
            foreach (Labels::KINDS as $level) {
                if ((string) $row[$level . '_id'] !== '') {
                    $ids[$level][$row['platform']][] = $row[$level . '_id'];
                }
            }
        }
        $names = array();
        foreach ($ids as $level => $platforms) {
            foreach ($platforms as $platform => $of) {
                $names[$level][$platform] = Labels::names((string) $platform, $level, $of);
            }
        }
        foreach ($rows as $at => $row) {
            $seen = array(
                'campaign' => (string) $row['campaign'],
                'adgroup' => in_array($row['platform'], Query::TERM_IS_ADGROUP, true) ? (string) $row['term'] : '',
                'ad' => (string) $row['content'],
            );
            foreach (Labels::KINDS as $level) {
                $id = (string) $row[$level . '_id'];
                $label = $id === '' ? '' : (string) ($names[$level][$row['platform']][$id] ?? '');
                $rows[$at][$level . '_name'] = $label !== '' ? $label : ($seen[$level] !== $id ? $seen[$level] : '');
            }
            $rows[$at]['group'] = $row['grp'];
            unset($rows[$at]['grp']);
            foreach (array('order_id', 'root_order_id', 'counted', 'decimals', 'gross', 'refunded', 'net') as $number) {
                $rows[$at][$number] = (int) $row[$number];
            }
        }
        return $rows;
    }
}
