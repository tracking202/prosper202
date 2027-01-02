<?php

namespace Prosper202\OrderAttribution\Report;

use Prosper202\OrderAttribution\DatabaseError;
use Prosper202\OrderAttribution\Labels;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Touches;

defined('ABSPATH') || exit;

/**
 * What ads brought in. A query is an array of:
 *   from, to      store days, both included
 *   credit        'ad' (last ad click, the default), 'last' (last visit) or 'first' (first visit)
 *   by            'platform', 'campaign', 'adgroup', 'ad', 'source', 'term' or 'landing'
 *   currency      one currency; without it each currency has rows of its own
 *   group, platform, source, campaign, adgroup, ad   narrow it to one row of a wider query, with the keys rows() gives
 *
 * A renewal counts on the day it was paid, for the ad of the order that began the subscription.
 */
final class Query
{
    const CREDITS = array('ad' => 'ad_touch_id', 'last' => 'last_touch_id', 'first' => 'first_touch_id');
    const COUNTS = array('orders', 'renewal_orders', 'unsure');
    const MONEY = array('gross', 'renewals', 'refunded', 'net');
    /** What each report groups by; an ad is told apart within its ad group, and that within its campaign. */
    const LEVELS = array(
        'platform' => array(),
        'campaign' => array('campaign'),
        'adgroup' => array('campaign', 'adgroup'),
        'ad' => array('campaign', 'adgroup', 'ad'),
        'source' => array('source'),
        'term' => array('term'),
        'landing' => array('landing'),
    );
    const GROUP = "CASE WHEN t.touch_id IS NULL THEN 'none' WHEN t.is_ad > 0 THEN 'ad' ELSE 'link' END";
    const PLATFORM = "CASE WHEN t.is_ad > 0 THEN t.platform ELSE '' END";
    /** Platforms whose links carry the ad set's name in utm_term; elsewhere that is the word searched for. */
    const TERM_IS_ADGROUP = array('meta', 'tiktok', 'pinterest', 'snapchat');

    /**
     * One row per thing asked for and currency, the largest amounts first. Each has:
     * group ('ad', 'link' for a tagged link that is no ad, 'none'), platform, campaign_id, campaign (when it has no id),
     * adgroup_id, ad_id, key ('id:123' or 'name:Spring'), id, name, named_by ('label' for a name given here, 'link' or ''),
     * currency, decimals, clicks (null when another currency's row has them), orders, renewal_orders, unsure (orders
     * whose link may have been an ordinary post), opens (there is something below it), and in minor units gross,
     * renewals, refunded and net. gross + renewals - refunded = net. An add-on's may have a weight to be sorted by.
     *
     * @param array<string, mixed> $query
     * @return array<int, array<string, mixed>>
     * @throws \InvalidArgumentException for a query that makes no sense
     * @throws \RuntimeException when the database refused
     */
    public static function rows(array $query): array
    {
        $query = self::read($query);
        // There can be as many as a store has ads. Each step changes them where they are, and keeps no second copy.
        $rows = self::collect(self::orders($query), $query['by']);
        self::addClicks($rows, $query);
        $rows = array_values($rows);
        $rows = (array) apply_filters('prosper202_oa_report_rows', $rows, $query);
        self::name($rows, $query['by']);
        usort($rows, array(self::class, 'largestFirst'));
        return $rows;
    }

    /**
     * The whole span in one currency: 'all', 'ad', 'link' and 'none', each with the counts and money of a row.
     *
     * @param array<string, mixed> $query without 'currency', the store's own is used
     * @return array<string, array<string, mixed>>
     */
    public static function totals(array $query): array
    {
        $query['by'] = 'platform';
        $query['currency'] = isset($query['currency']) && $query['currency'] !== '' ? $query['currency'] : get_woocommerce_currency();
        return self::sum(self::rows($query), $query);
    }

    /**
     * @param array<int, array<string, mixed>> $rows of one currency, from rows() by platform
     * @param bool $filtered false for a part of the report, whose sum is not the report's total
     * @return array<string, array<string, mixed>>
     */
    public static function sum(array $rows, array $query, bool $filtered = true): array
    {
        $empty = array('currency' => $query['currency'], 'decimals' => 0, 'clicks' => 0) + array_fill_keys(array_merge(self::COUNTS, self::MONEY), 0);
        $sums = array('all' => $empty, 'ad' => $empty, 'link' => $empty, 'none' => $empty);
        foreach ($rows as $row) {
            foreach (array('all', $row['group']) as $part) {
                $sums[$part] = self::add($sums[$part], $row);
                $sums[$part]['clicks'] += (int) $row['clicks'];
            }
        }
        return $filtered ? (array) apply_filters('prosper202_oa_report_totals', $sums, $rows, $query) : $sums;
    }

    /**
     * The one ad that is worth most. Clicks are not read.
     *
     * @param array<string, mixed> $query with 'currency'
     * @return array<string, mixed>|null a row of rows() by ad, without its clicks; null when no ad that its links tell apart is worth anything
     */
    public static function best(array $query): ?array
    {
        $query = self::read(array('by' => 'ad', 'group' => 'ad') + $query);
        $best = array();
        foreach (self::collect(self::orders($query), 'ad') as $row) {
            $row['clicks'] = null;
            if ($row['net'] > 0 && ($row['ad_id'] !== '' || $row['ad'] !== '') && (!$best || self::largestFirst($row, $best[0]) < 0)) {
                $best = array($row);
            }
        }
        self::name($best, 'ad');
        return $best[0] ?? null;
    }

    /**
     * Orders with no ad (and no tagged link, when the credit is a visit), by where WooCommerce says they came from.
     *
     * @param array<string, mixed> $query
     * @return array<int, array<string, mixed>> as rows() gives them, with the stored source in 'source'
     */
    public static function withoutAd(array $query): array
    {
        $query = self::read(array('by' => 'platform', 'group' => 'none') + $query);
        $rows = array();
        foreach (self::orders($query, ", COALESCE(r.woo_source, '') AS source_k, 0 AS source_i, '' AS source_seen", 'source_k') as $found) {
            $row = self::row($found, 'source') + array('source' => $found['source_k'], 'clicks' => null);
            $at = $found['source_k'] . '|' . $found['currency'];
            $rows[$at] = isset($rows[$at]) ? self::add($rows[$at], $row) : $row;
        }
        usort($rows, array(self::class, 'largestFirst'));
        return $rows;
    }

    /**
     * The currencies counted orders were paid in.
     *
     * @param array<string, mixed> $query
     * @return array<string, int> currency to its number of orders, most first
     */
    public static function currencies(array $query): array
    {
        global $wpdb;
        $query = self::read($query);
        list($from, $to) = Range::bounds($query['from'], $query['to'], wp_timezone());
        $found = $wpdb->get_results($wpdb->prepare('SELECT currency, COUNT(*) AS n FROM %i WHERE created_gmt >= %s AND created_gmt < %s AND counted = 1 GROUP BY currency ORDER BY COUNT(*) DESC, currency', Schema::table('orders'), $from, $to), ARRAY_A);
        self::refuseFailure($found, 'reading the currencies');
        return array_map('intval', array_column($found, 'n', 'currency'));
    }

    /**
     * Worth by bar of the chart, from ads and from everything else.
     *
     * @param array<string, mixed> $query with 'currency'
     * @return array<string, array<string, int>> first day of each bar to ad, other, ad_orders, other_orders and decimals
     */
    public static function bars(array $query, Range $range): array
    {
        global $wpdb;
        $query = self::read(array('by' => 'platform') + $query);
        $zone = wp_timezone();
        list($from, $to) = Range::bounds($query['from'], $query['to'], $zone);
        $days = $range->bars((int) get_option('start_of_week', 1));
        $bars = array_fill_keys(array_values($days), array('ad' => 0, 'other' => 0, 'ad_orders' => 0, 'other_orders' => 0, 'decimals' => 0));
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- clickSql() is fixed SQL of this class.
        $found = $wpdb->get_results($wpdb->prepare(
            "SELECT SUBSTR(o.created_gmt, 1, %d) AS moment, CASE WHEN t.is_ad > 0 THEN 1 ELSE 0 END AS from_ad, o.decimals AS decimals,
                SUM(o.net) AS net, SUM(CASE WHEN o.kind = 'renewal' THEN 0 ELSE 1 END) AS orders
            FROM %i o LEFT JOIN %i r ON r.order_id = o.root_order_id " . self::clickSql() . "
            WHERE o.created_gmt >= %s AND o.created_gmt < %s AND o.counted = 1 AND o.currency = %s
            GROUP BY moment, from_ad, o.decimals",
            self::momentLength($zone, $from, $to),
            Schema::table('orders'),
            Schema::table('orders'),
            Schema::table('touches'),
            self::CREDITS[$query['credit']],
            $from,
            $to,
            $query['currency']
        ), ARRAY_A);
        // phpcs:enable
        self::refuseFailure($found, 'reading the chart');
        $utc = new \DateTimeZone('UTC');
        foreach ($found as $row) {
            $moment = substr_replace('0000-00-00 00:00:00', $row['moment'], 0, strlen($row['moment']));
            $day = (new \DateTimeImmutable($moment, $utc))->setTimezone($zone)->format('Y-m-d');
            $part = $row['from_ad'] ? 'ad' : 'other';
            $bar = $bars[$days[$day]];
            $scale = max($bar['decimals'], (int) $row['decimals']);
            $bar['ad'] *= 10 ** ($scale - $bar['decimals']);
            $bar['other'] *= 10 ** ($scale - $bar['decimals']);
            $bar['decimals'] = $scale;
            $bar[$part] += (int) $row['net'] * 10 ** ($scale - (int) $row['decimals']);
            $bar[$part . '_orders'] += (int) $row['orders'];
            $bars[$days[$day]] = $bar;
        }
        return $bars;
    }

    /** How much of 'YYYY-MM-DD HH:MM:SS' tells one store day from the next: up to the hour, unless the zone is not in whole hours. */
    public static function momentLength(\DateTimeZone $zone, string $from, string $to): int
    {
        $utc = new \DateTimeZone('UTC');
        $from = new \DateTimeImmutable($from, $utc);
        $to = new \DateTimeImmutable($to, $utc);
        $offsets = array_merge(array($zone->getOffset($from)), array_column($zone->getTransitions($from->getTimestamp(), $to->getTimestamp()) ?: array(), 'offset'));
        $length = 13;
        foreach ($offsets as $offset) {
            if ($offset % 3600 !== 0) {
                $length = max($length, $offset % 600 === 0 ? 15 : 16);
            }
        }
        return $length;
    }

    public static function key(bool $isId, string $value): string
    {
        return ($isId ? 'id:' : 'name:') . $value;
    }

    /**
     * Ids can be found after the click, by Pro in Google's own click record. Its table adds them without changing what was seen.
     *
     * @return string '' or a table with touch_id, campaign_id, adgroup_id and ad_id
     */
    public static function foundTable(): string
    {
        $table = apply_filters('prosper202_oa_found_ids_table', '');
        return is_string($table) ? $table : '';
    }

    /**
     * SQL that joins the click `t` which the first order `r` is counted for, with marks for the table and for one of
     * CREDITS. A click that is later than the order is not its own: it has the number of one that is lost.
     */
    public static function clickSql(): string
    {
        return 'LEFT JOIN %i t ON t.touch_id = r.%i AND ' . Touches::beforeSql('t', 'r');
    }

    /** SQL for an id column of touches `t`, with what was found later in `f`. */
    public static function idSql(string $level): string
    {
        $column = $level . '_id';
        return self::foundTable() === '' ? "t.$column" : "COALESCE(NULLIF(t.$column, ''), f.$column, '')";
    }

    /** SQL for the name the links gave something that has an id. */
    public static function seenSql(string $level): string
    {
        $id = self::idSql($level);
        switch ($level) {
            case 'campaign':
                return "MAX(CASE WHEN t.campaign <> $id THEN t.campaign ELSE '' END)";
            case 'adgroup':
                return 'MAX(CASE WHEN ' . self::termIsAdgroup() . " AND t.term <> $id THEN t.term ELSE '' END)";
            case 'ad':
                return "MAX(CASE WHEN t.content <> $id THEN t.content ELSE '' END)";
        }
        return "''";
    }

    private static function termIsAdgroup(): string
    {
        return "t.platform IN ('" . implode("', '", self::TERM_IS_ADGROUP) . "')";
    }

    /** @return array<string, mixed> */
    public static function read(array $query): array
    {
        $query += array('credit' => 'ad', 'by' => 'platform', 'currency' => '');
        if (!isset(self::CREDITS[$query['credit']], self::LEVELS[$query['by']])) {
            throw new \InvalidArgumentException('no such report: ' . wp_json_encode($query)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- for the log, never a page.
        }
        if (!Range::isDay((string) ($query['from'] ?? '')) || !Range::isDay((string) ($query['to'] ?? ''))) {
            throw new \InvalidArgumentException('a report needs its first and last day');
        }
        return $query;
    }

    /** SQL for what a level groups by: the value, then whether it is the platform's own id. */
    private static function levelSql(string $level): array
    {
        $names = array('campaign' => 't.campaign', 'adgroup' => 'CASE WHEN ' . self::termIsAdgroup() . " THEN t.term ELSE '' END", 'ad' => 't.content');
        if (!isset($names[$level])) {
            return array($level === 'landing' ? 't.landing_path' : "t.$level", '0');
        }
        $id = self::idSql($level);
        return array("CASE WHEN $id <> '' THEN $id ELSE {$names[$level]} END", "CASE WHEN $id <> '' THEN 1 ELSE 0 END");
    }

    /** @return array{0: string, 1: string} SQL for the columns of a report's levels (beginning with a comma), and for its GROUP BY */
    private static function levelsSql(string $by): array
    {
        $select = '';
        $group = '';
        foreach (self::LEVELS[$by] as $level) {
            list($value, $isId) = self::levelSql($level);
            $select .= ", $value AS {$level}_k, $isId AS {$level}_i, " . self::seenSql($level) . " AS {$level}_seen";
            // What the database itself compares: equal for two spellings it groups together, such as Straße and STRASSE.
            $select .= self::folds() ? ", MD5(WEIGHT_STRING(RTRIM(MIN($value)))) AS {$level}_w" : '';
            $group .= ", {$level}_k, {$level}_i";
        }
        return array($select, $group);
    }

    /** SQL for whether there is anything below a row. */
    private static function opensSql(string $by): string
    {
        if ($by === 'platform' || $by === 'source') {
            return '1';
        }
        $ad = self::idSql('ad') . " <> '' OR t.content <> ''";
        if ($by === 'campaign') {
            return 'MAX(CASE WHEN ' . self::idSql('adgroup') . " <> '' OR $ad THEN 1 ELSE 0 END)";
        }
        return $by === 'adgroup' ? "MAX(CASE WHEN $ad THEN 1 ELSE 0 END)" : '0';
    }

    /** @return array{0: string, 1: array<int, mixed>} SQL beginning with AND, and its values */
    public static function narrowed(array $query): array
    {
        $groups = array('ad' => ' AND t.is_ad > 0', 'link' => ' AND t.is_ad = 0', 'none' => ' AND t.touch_id IS NULL');
        $sql = $groups[$query['group'] ?? ''] ?? '';
        $values = array();
        foreach (array('platform', 'source') as $column) {
            if (isset($query[$column])) {
                $sql .= " AND t.$column = %s";
                $values[] = $query[$column];
            }
        }
        foreach (array('campaign', 'adgroup', 'ad') as $level) {
            if (!isset($query[$level])) {
                continue;
            }
            $parts = explode(':', (string) $query[$level], 2);
            if (count($parts) !== 2 || !in_array($parts[0], array('id', 'name'), true)) {
                throw new \InvalidArgumentException('a ' . $level . ' is named by "id:" or "name:" and its value'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- for the log, never a page.
            }
            list($value, $isId) = self::levelSql($level);
            $sql .= " AND $isId = %d AND $value = %s";
            array_push($values, $parts[0] === 'id' ? 1 : 0, $parts[1]);
        }
        return array($sql, $values);
    }

    /** @return \Generator<int, array<string, string>> */
    private static function orders(array $query, string $select = '', string $groupBy = ''): \Generator
    {
        global $wpdb;
        list($from, $to) = Range::bounds($query['from'], $query['to'], wp_timezone());
        if ($select === '') {
            list($select, $groupBy) = self::levelsSql($query['by']);
        } else {
            $groupBy = ', ' . $groupBy;
        }
        list($narrow, $values) = self::narrowed($query);
        if ($query['currency'] !== '') {
            $narrow .= ' AND o.currency = %s';
            $values[] = $query['currency'];
        }
        $tables = array(Schema::table('orders'), Schema::table('orders'), Schema::table('touches'), self::CREDITS[$query['credit']]);
        $found = self::foundTable();
        $join = '';
        if ($found !== '') {
            $join = ' LEFT JOIN %i f ON f.touch_id = t.touch_id';
            $tables[] = $found;
        }
        $group = self::GROUP;
        $platform = self::PLATFORM;
        $opens = self::opensSql($query['by']);
        // phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- every interpolated part is fixed SQL of this class; values go through prepare().
        return self::each($wpdb->prepare(
            "SELECT $group AS grp, $platform AS pf, o.currency AS currency, o.decimals AS decimals$select,
                SUM(CASE WHEN o.kind = 'renewal' THEN 0 ELSE 1 END) AS orders,
                SUM(CASE WHEN o.kind = 'renewal' THEN 1 ELSE 0 END) AS renewal_orders,
                SUM(CASE WHEN o.kind <> 'renewal' AND t.is_ad = 1 THEN 1 ELSE 0 END) AS unsure,
                SUM(CASE WHEN o.kind = 'renewal' THEN 0 ELSE o.gross END) AS gross,
                SUM(CASE WHEN o.kind = 'renewal' THEN o.gross ELSE 0 END) AS renewals,
                SUM(o.refunded) AS refunded, SUM(o.net) AS net, $opens AS opens
            FROM %i o LEFT JOIN %i r ON r.order_id = o.root_order_id " . self::clickSql() . "$join
            WHERE o.created_gmt >= %s AND o.created_gmt < %s AND o.counted = 1$narrow
            GROUP BY grp, pf, o.currency, o.decimals$groupBy",
            array_merge($tables, array($from, $to), $values)
        ), 'reading the report\'s orders');
        // phpcs:enable
    }

    /** What a query finds, each row let go of once it was used: get_results() leaves all of them in $wpdb and returns them again. */
    public static function each(string $sql, string $what): \Generator
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared by every caller.
        $done = $wpdb->query($sql);
        self::refuseFailure($done === false ? null : array(), $what);
        $found = $wpdb->last_result;
        $wpdb->last_result = array();
        foreach (array_keys($found) as $at) {
            $row = (array) $found[$at];
            $found[$at] = null;
            yield $row;
        }
    }

    /** @return array<string, array<string, mixed>> what the database found, one row per thing and currency */
    private static function collect(iterable $found, string $by): array
    {
        $rows = array();
        foreach ($found as $one) {
            $at = self::place($one, $by) . '|' . $one['currency'];
            $row = self::row($one, $by);
            $rows[$at] = isset($rows[$at]) ? self::add($rows[$at], $row) : $row;
        }
        return $rows;
    }

    /** Adds each row's clicks, and the rows of ads that were clicked and brought no order. */
    private static function addClicks(array &$rows, array $query): void
    {
        global $wpdb;
        foreach (array_keys($rows) as $at) {
            $rows[$at]['clicks'] = $rows[$at]['group'] === 'none' ? null : 0;
        }
        if (($query['group'] ?? '') === 'none') {
            return;
        }
        list($from, $to) = Range::bounds($query['from'], $query['to'], wp_timezone());
        list($select, $groupBy) = self::levelsSql($query['by']);
        list($narrow, $values) = self::narrowed($query);
        $tables = array(Schema::table('touches'));
        $join = '';
        if (self::foundTable() !== '') {
            $join = ' LEFT JOIN %i f ON f.touch_id = t.touch_id';
            $tables[] = self::foundTable();
        }
        $narrow .= $query['credit'] === 'ad' ? ' AND t.is_ad > 0' : '';
        $group = self::GROUP;
        $platform = self::PLATFORM;
        $opens = self::opensSql($query['by']);
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- as in orders().
        $found = self::each($wpdb->prepare(
            "SELECT $group AS grp, $platform AS pf$select, COUNT(*) AS clicks, $opens AS opens
            FROM %i t$join WHERE t.touched_gmt >= %s AND t.touched_gmt < %s$narrow GROUP BY grp, pf$groupBy",
            array_merge($tables, array($from, $to), $values)
        ), 'reading the report\'s clicks');
        // phpcs:enable

        $placed = array();
        foreach (array_keys($rows) as $at) {
            $placed[substr($at, 0, -strlen('|' . $rows[$at]['currency']))][] = $at;
        }
        foreach ($found as $one) {
            $place = self::place($one, $query['by']);
            if (!isset($placed[$place])) {
                $rows[$place] = self::row($one, $query['by']);
                $rows[$place]['currency'] = $query['currency'];
                $placed[$place] = array($place);
            }
            foreach ($placed[$place] as $i => $at) {
                // A click has no currency: only the first currency's row shows it, or a sum would count it twice.
                $rows[$at]['clicks'] = $i === 0 ? (int) ($rows[$at]['clicks'] ?? 0) + (int) $one['clicks'] : null;
                $rows[$at]['opens'] = $rows[$at]['opens'] || $one['opens'];
                foreach (self::LEVELS[$query['by']] as $level) {
                    $rows[$at][$level . '_seen'] = $rows[$at][$level . '_seen'] !== '' ? $rows[$at][$level . '_seen'] : (string) $one[$level . '_seen'];
                }
            }
        }
    }

    /** @param array<string, mixed> $found a row of orders() or of the clicks */
    private static function row(array $found, string $by): array
    {
        $row = array('group' => $found['grp'], 'platform' => (string) $found['pf'], 'currency' => $found['currency'] ?? '', 'decimals' => (int) ($found['decimals'] ?? 0));
        foreach (array_merge(self::COUNTS, self::MONEY) as $column) {
            $row[$column] = (int) ($found[$column] ?? 0);
        }
        $levels = $by === 'source' ? array('source') : self::LEVELS[$by];
        foreach ($levels as $level) {
            $isId = (bool) $found[$level . '_i'];
            $value = (string) $found[$level . '_k'];
            $row[$level . '_id'] = $isId ? $value : '';
            $row[$level] = $isId ? '' : $value;
            $row[$level . '_seen'] = (string) $found[$level . '_seen'];
        }
        $row['opens'] = (bool) $found['opens'] && $found['grp'] !== 'none';
        return $row;
    }

    /** Fills what a row added by a filter may leave out. */
    private static function completed(array $row): array
    {
        return $row + array('group' => 'ad', 'platform' => '', 'currency' => '', 'decimals' => 2, 'clicks' => 0, 'opens' => false)
            + array_fill_keys(array_merge(self::COUNTS, self::MONEY), 0)
            + array('campaign_id' => '', 'campaign' => '', 'adgroup_id' => '', 'adgroup' => '', 'ad_id' => '', 'ad' => '', 'campaign_seen' => '', 'adgroup_seen' => '', 'ad_seen' => '');
    }

    /** Gives every level its key and its name: the one the owner gave, or the one its links carried. */
    private static function name(array &$rows, string $by): void
    {
        foreach (array_keys($rows) as $at) {
            $rows[$at] = self::completed($rows[$at]);
        }
        $levels = self::LEVELS[$by];
        $labels = array();
        foreach (array_intersect($levels, Labels::KINDS) as $level) {
            $ids = array();
            foreach ($rows as $row) {
                if ($row[$level . '_id'] !== '') {
                    $ids[$row['platform']][] = $row[$level . '_id'];
                }
            }
            foreach ($ids as $platform => $of) {
                $labels[$level][$platform] = Labels::names((string) $platform, $level, $of);
            }
        }
        foreach (array_keys($rows) as $at) {
            $row = $rows[$at];
            $row['key'] = $row['id'] = $row['named_by'] = '';
            $name = '';
            foreach ($levels as $level) {
                $id = $row[$level . '_id'] ?? '';
                $label = $id === '' ? '' : (string) ($labels[$level][$row['platform']][$id] ?? '');
                $name = $label !== '' ? $label : ($id !== '' ? $row[$level . '_seen'] : $row[$level]);
                $row[$level . '_name'] = $name;
                $row['id'] = $id;
                $row['key'] = self::key($id !== '', $id !== '' ? $id : $row[$level]);
                $row['named_by'] = $label !== '' ? 'label' : ($name !== '' ? 'link' : '');
                unset($row[$level . '_seen']);
            }
            $row['name'] = ($row['name'] ?? '') !== '' ? $row['name'] : $name;
            $rows[$at] = $row;
        }
    }

    /** Whether the database takes "Spring" and "spring" for one name. MySQL does, by weights it can name; SQLite, which WordPress can run on, does not. */
    private static function folds(): bool
    {
        global $wpdb;
        static $folds = null;
        if ($folds === null) {
            $same = $wpdb->get_var("SELECT CASE WHEN 'a' = 'A' THEN 'yes' ELSE 'no' END");
            self::refuseFailure(array(), 'asking how the database compares names');
            $folds = $same === 'yes';
        }
        return $folds;
    }

    /** Two queries place one thing alike, although the database may hand back any spelling of a name it folds. */
    private static function place(array $found, string $by): string
    {
        $parts = array($found['grp'], (string) $found['pf']);
        foreach (self::LEVELS[$by] as $level) {
            $parts[] = (string) (int) $found[$level . '_i'];
            $parts[] = (string) ($found[$level . '_w'] ?? $found[$level . '_k']);
        }
        // Hashed, because a large store's report holds twenty thousand of them, twice.
        return md5((string) wp_json_encode($parts), true);
    }

    /** Adds the second row's counts and money to the first, at the finer of their two money scales. */
    private static function add(array $a, array $b): array
    {
        $scale = max($a['decimals'], $b['decimals']);
        foreach (self::MONEY as $column) {
            $a[$column] = $a[$column] * 10 ** ($scale - $a['decimals']) + $b[$column] * 10 ** ($scale - $b['decimals']);
        }
        foreach (self::COUNTS as $column) {
            $a[$column] += $b[$column];
        }
        $a['decimals'] = $scale;
        return $a;
    }

    /** By the weight an add-on gave a row, such as what an ad cost, else by its worth; money lost is as large as money made. */
    private static function largestFirst(array $a, array $b): int
    {
        $of = static function (array $row) {
            // Rows of one currency can differ in their minor units.
            $unit = 10 ** $row['decimals'];
            $weight = is_numeric($row['weight'] ?? null) ? (float) $row['weight'] : $row['net'];
            return array(abs($weight) / $unit, $row['net'] / $unit, $row['orders'] + $row['renewal_orders'], (int) $row['clicks']);
        };
        return array($a['currency'], $of($b)) <=> array($b['currency'], $of($a));
    }

    /** @param mixed $rows */
    public static function refuseFailure($rows, string $what): void
    {
        global $wpdb;
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            throw DatabaseError::after($what); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- for the log, never a page.
        }
    }
}
