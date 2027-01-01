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
        $row['touch_key'] = self::key($visitor, $row, $at);
        $row['touched_gmt'] = gmdate('Y-m-d H:i:s', $at);

        $columns = implode(', ', array_keys($row));
        $marks = implode(', ', array_fill(0, count($row), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- column names are the fixed list above; $marks is only %s.
        $done = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i ($columns) VALUES ($marks)", array_merge(array(Schema::table('touches')), array_values($row))));
        if ($done === false) {
            throw new \RuntimeException('storing an ad click failed: ' . $wpdb->last_error);
        }
        $id = (int) $wpdb->get_var($wpdb->prepare('SELECT touch_id FROM %i WHERE touch_key = %s', Schema::table('touches'), $row['touch_key']));
        if ($id === 0) {
            throw new \RuntimeException('a stored ad click could not be read back: ' . $wpdb->last_error);
        }
        if ($done === 1) {
            do_action('prosper202_oa_touch_stored', $id, $row);
        }
        return $id;
    }

    /**
     * What makes two sightings the same arrival: the visitor and the click id, or, for a link that has none,
     * its tags within the same half hour. Every field is length-prefixed so no two lists read alike.
     */
    private static function key(string $visitor, array $row, int $at): string
    {
        $parts = $row['click_id'] !== ''
            ? array($visitor, $row['click_id_type'], $row['click_id'])
            : array($visitor, $row['source'], $row['medium'], $row['campaign'], $row['content'], $row['term'], $row['campaign_id'], $row['ad_id'], (string) intdiv($at, 1800));
        $text = '';
        foreach ($parts as $part) {
            $text .= strlen($part) . ':' . $part;
        }
        return md5($text);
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
        $marks = implode(', ', array_fill(0, count($visitors), '%s'));
        $args = array_merge(array(Schema::table('touches')), array_values($visitors), array(gmdate('Y-m-d H:i:s', $from), gmdate('Y-m-d H:i:s', $to), $limit));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $marks is only %s.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE visitor IN ($marks) AND touched_gmt >= %s AND touched_gmt <= %s ORDER BY touched_gmt DESC, touch_id DESC LIMIT %d", $args), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            throw new \RuntimeException('reading ad clicks failed: ' . $wpdb->last_error);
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
