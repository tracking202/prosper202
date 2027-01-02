<?php

namespace Prosper202\OrderAttribution;

use Prosper202\OrderAttribution\Orders\Store;
use Prosper202\OrderAttribution\Report\Query;

defined('ABSPATH') || exit;

/** Ad and campaign arrivals. */
final class Touches
{
    /** Text columns and the characters each holds. */
    const TEXT = array(
        'platform' => 30, 'channel' => 30, 'click_id_type' => 20, 'source' => 150, 'medium' => 100,
        'campaign' => 190, 'content' => 190, 'term' => 190, 'campaign_id' => 64, 'adgroup_id' => 64, 'ad_id' => 64,
        'landing_path' => 190, 'referrer_host' => 190, 'device' => 10, 'seen_by' => 10,
    );
    /** Longer click ids than any platform sends are refused, not cut: a cut id names another click. */
    const CLICK_ID_MAX = 1000;
    /** Two openings of one link without a click id this close together are one arrival. */
    const SAME_VISIT = 1800;

    /**
     * Stores one arrival. The same arrival seen twice (by PHP and by the script, or a reload) is one row.
     *
     * @param array<string, mixed> $touch the columns above plus click_id and is_ad
     * @return int the touch's id
     * @throws \RuntimeException when the row could not be stored
     */
    public static function store(string $visitor, array $touch, int $at): int
    {
        global $wpdb;
        $row = array('click_id' => (string) ($touch['click_id'] ?? ''), 'is_ad' => (int) ($touch['is_ad'] ?? 0), 'gpc' => empty($touch['gpc']) ? 0 : 1);
        foreach (self::TEXT as $column => $max) {
            $row[$column] = mb_substr((string) ($touch[$column] ?? ''), 0, $max);
        }
        $row['visitor'] = $visitor;
        $after = 0;
        if ($row['click_id'] === '') {
            $near = self::between(array($visitor), $at - self::SAME_VISIT, $at + self::SAME_VISIT);
            $seen = self::sameArrival($near, $row, $at);
            if ($seen) {
                return $seen;
            }
            $after = self::lastOther($near, $row, $at);
        }
        $row['touch_key'] = self::key($visitor, $row, $at, $after);
        $row['touched_gmt'] = gmdate('Y-m-d H:i:s', $at);
        $row['stored_gmt'] = gmdate('Y-m-d H:i:s');
        // Whoever reads an order with WooCommerce's record of a visit was not there when it happened.
        $row['account_hash'] = $row['seen_by'] === 'woo' ? '' : Identities::hash(Identities::ACCOUNT, get_current_user_id());

        list($id, $isNew) = self::insert($row);
        if ($isNew && $id <= self::highestCredited()) {
            // A table that was emptied, or restored from an older copy, counts from a lower number again.
            self::passCredited();
            if ($wpdb->delete(Schema::table('touches'), array('touch_id' => $id), array('%d')) === false) {
                throw DatabaseError::after('giving an ad click a number of its own');
            }
            list($id, $isNew) = self::insert($row);
        }
        if ($isNew) {
            do_action('prosper202_oa_touch_stored', $id, $row);
        }
        return $id;
    }

    /** @return array{0: int, 1: bool} its number, and whether it was not there yet */
    private static function insert(array $row): array
    {
        global $wpdb;
        $columns = implode(', ', array_fill(0, count($row), '%i'));
        $marks = implode(', ', array_fill(0, count($row), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $columns is only %i, $marks only %s.
        $done = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i ($columns) VALUES ($marks)", array_merge(array(Schema::table('touches')), array_keys($row), array_values($row))));
        if ($done === false) {
            throw DatabaseError::after('storing an ad click');
        }
        $id = (int) $wpdb->get_var($wpdb->prepare('SELECT touch_id FROM %i WHERE touch_key = %s', Schema::table('touches'), $row['touch_key']));
        if ($id === 0) {
            throw DatabaseError::after('reading back a stored ad click');
        }
        return array($id, $done === 1);
    }

    /** By the one column that has an index: each new click asks this. Without an answer the click stays where it is. */
    private static function highestCredited(): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare('SELECT MAX(ad_touch_id) FROM %i', Schema::table('orders')));
    }

    /**
     * Makes the next number higher than any that an order, or an add-on's table of found ids, names. Given twice, it
     * would make a stranger's click the ad of an old order.
     *
     * @throws \RuntimeException
     */
    public static function passCredited(): void
    {
        global $wpdb;
        $named = $wpdb->get_row($wpdb->prepare('SELECT MAX(ad_touch_id) AS ad, MAX(last_touch_id) AS last, MAX(first_touch_id) AS first FROM %i', Schema::table('orders')), ARRAY_A);
        if ($wpdb->last_error !== '') {
            throw DatabaseError::after('reading the numbers of credited ad clicks');
        }
        $named['found'] = Query::foundTable() === '' ? 0 : $wpdb->get_var($wpdb->prepare('SELECT MAX(touch_id) FROM %i', Query::foundTable()));
        $next = max(array_map('intval', $named)) + 1;
        // A row of that number moves the counter on, and needs no right to change the table.
        $touches = Schema::table('touches');
        if ($next > 1 && ($wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i (touch_id, touch_key, visitor, touched_gmt, click_id) VALUES (%d, 'next number', '', '1970-01-01 00:00:00', '')", $touches, $next)) === false
            || $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE touch_id = %d AND visitor = ''", $touches, $next)) === false)) {
            throw DatabaseError::after('passing the numbers of credited ad clicks');
        }
    }

    /**
     * What makes two sightings the same arrival: the visitor and the click id, or, for a link that has none, its tags
     * within the same half hour and after the same other arrival. Every field is length-prefixed so no two lists read alike.
     */
    private static function key(string $visitor, array $row, int $at, int $after): string
    {
        $parts = $row['click_id'] !== ''
            ? array($visitor, $row['click_id_type'], $row['click_id'])
            : array_merge(array($visitor), self::tags($row), array((string) intdiv($at, self::SAME_VISIT), (string) $after));
        $text = '';
        foreach ($parts as $part) {
            $text .= strlen($part) . ':' . $part;
        }
        return md5($text);
    }

    /** @return string[] what tells one link without a click id from another */
    private static function tags(array $row): array
    {
        return array($row['source'], $row['medium'], $row['campaign'], $row['content'], $row['term'], $row['campaign_id'], $row['adgroup_id'], $row['ad_id']);
    }

    /** The stored arrival by the same link with no other arrival in between, or 0: ad A, ad B and ad A again are three. */
    private static function sameArrival(array $near, array $row, int $at): int
    {
        foreach ($near as $seen) {
            if ($seen['click_id'] !== '' || self::tags($seen) !== self::tags($row)) {
                continue;
            }
            $from = min($at, strtotime($seen['touched_gmt'] . ' UTC'));
            $to = max($at, strtotime($seen['touched_gmt'] . ' UTC'));
            foreach ($near as $other) {
                $then = strtotime($other['touched_gmt'] . ' UTC');
                if ($then > $from && $then < $to && ($other['click_id'] !== '' || self::tags($other) !== self::tags($row))) {
                    continue 2;
                }
            }
            return (int) $seen['touch_id'];
        }
        return 0;
    }

    /** The latest arrival by another link up to then: the same for every sighting of one arrival, so the key is too. */
    private static function lastOther(array $near, array $row, int $at): int
    {
        foreach ($near as $other) {
            if (strtotime($other['touched_gmt'] . ' UTC') <= $at && ($other['click_id'] !== '' || self::tags($other) !== self::tags($row))) {
                return (int) $other['touch_id'];
            }
        }
        return 0;
    }

    /** How many arrivals of this browser were stored since then, whatever time they say they happened. */
    public static function storedSince(string $visitor, int $since): int
    {
        global $wpdb;
        $count = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE visitor = %s AND stored_gmt >= %s', Schema::table('touches'), $visitor, gmdate('Y-m-d H:i:s', $since)));
        if ($wpdb->last_error !== '' || $count === null) {
            throw DatabaseError::after('counting ad clicks');
        }
        return (int) $count;
    }

    /**
     * Newest first.
     *
     * @param string[] $visitors
     * @return array<int, array<string, string>>
     * @throws \RuntimeException when the read failed
     */
    public static function between(array $visitors, int $from, int $to, int $limit = 200): array
    {
        global $wpdb;
        if (!$visitors) {
            return array();
        }
        $args = array_merge(array(Schema::table('touches')), array_values($visitors), array(gmdate('Y-m-d H:i:s', $from), gmdate('Y-m-d H:i:s', $to), $limit));
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE visitor IN (' . implode(', ', array_fill(0, count($visitors), '%s')) . ') AND touched_gmt >= %s AND touched_gmt <= %s ORDER BY touched_gmt DESC, touch_id DESC LIMIT %d', $args), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            throw DatabaseError::after('reading ad clicks');
        }
        return $rows;
    }

    /**
     * @return array<string, string>|null null when there is none
     * @throws \RuntimeException when the read failed
     */
    public static function get(int $id): ?array
    {
        return self::many(array($id))[$id] ?? null;
    }

    /**
     * @param int[] $ids 0 for none
     * @return array<int, array<string, string>> by number, those that are there
     * @throws \RuntimeException when the read failed
     */
    public static function many(array $ids): array
    {
        global $wpdb;
        $ids = array_unique(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return array();
        }
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE touch_id IN (' . implode(', ', array_fill(0, count($ids), '%d')) . ')', array_merge(array(Schema::table('touches')), $ids)), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            throw DatabaseError::after('reading ad clicks by number');
        }
        return array_column($rows, null, 'touch_id');
    }

    /**
     * @param int[] $ids 0 for none
     * @return array<int, array<string, string>> as many(), but only when each was: that is read for every order every hour
     * @throws \RuntimeException when the read failed
     */
    public static function times(array $ids): array
    {
        global $wpdb;
        $list = implode(', ', array_unique(array_filter(array_map('intval', $ids))));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $list is integers.
        return $list === '' ? array() : array_column(Store::rows($wpdb->prepare("SELECT touch_id, touched_gmt FROM %i WHERE touch_id IN ($list)", Schema::table('touches'))), null, 'touch_id');
    }

    /** Whether a click can have led to an order placed then. Of one that was cut from an erased person only the day is known. */
    public static function isBefore(array $touch, int $placed): bool
    {
        return strtotime($touch['touched_gmt'] . ' UTC') <= $placed || self::isDayOnly($touch) && substr($touch['touched_gmt'], 0, 10) === gmdate('Y-m-d', $placed);
    }

    /** PersonalData leaves midday of a click's time. */
    public static function isDayOnly(array $touch): bool
    {
        return substr($touch['touched_gmt'], 11) === '12:00:00';
    }

    /** Whether it was cut from an erased person, so that nothing in it leads to anybody. */
    public static function isCut(array $touch): bool
    {
        return self::isDayOnly($touch) && $touch['click_id'] === '' && $touch['account_hash'] === '' && $touch['landing_path'] === '';
    }

    /** The same as isBefore() in SQL, for joining a click `$touch` to the order `$order` that is counted for it. */
    public static function beforeSql(string $touch, string $order): string
    {
        $placed = OrderRows::placedSql($order);
        return "($touch.touched_gmt <= $placed OR SUBSTR($touch.touched_gmt, 12) = '12:00:00' AND SUBSTR($touch.touched_gmt, 1, 10) = SUBSTR($placed, 1, 10))";
    }
}
