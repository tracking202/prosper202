<?php

namespace Prosper202\OrderAttribution;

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

        $columns = implode(', ', array_keys($row));
        $marks = implode(', ', array_fill(0, count($row), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- column names are the fixed list above; $marks is only %s.
        $done = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i ($columns) VALUES ($marks)", array_merge(array(Schema::table('touches')), array_values($row))));
        if ($done === false) {
            throw DatabaseError::after('storing an ad click');
        }
        $id = (int) $wpdb->get_var($wpdb->prepare('SELECT touch_id FROM %i WHERE touch_key = %s', Schema::table('touches'), $row['touch_key']));
        if ($id === 0) {
            throw DatabaseError::after('reading back a stored ad click');
        }
        if ($done === 1) {
            do_action('prosper202_oa_touch_stored', $id, $row);
        }
        return $id;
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

    /** @return array<string, string>|null */
    public static function get(int $id): ?array
    {
        global $wpdb;
        return $id ? $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE touch_id = %d', Schema::table('touches'), $id), ARRAY_A) : null;
    }
}
