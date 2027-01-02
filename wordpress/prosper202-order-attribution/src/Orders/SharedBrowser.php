<?php

namespace Prosper202\OrderAttribution\Orders;

use Prosper202\OrderAttribution\DatabaseError;
use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Schema;

defined('ABSPATH') || exit;

/**
 * Whose a click is that was made in no account, on a browser that several customers have used: that of whoever was the
 * first of them it was known to be with afterwards. The orders it placed tell that, and the accounts last seen there.
 */
final class SharedBrowser
{
    /** In the place of a click's account: whose it was is forgotten, and it is not that of whoever is still known there. */
    const SOMEBODYS = 'somebody';
    /** The most orders or accounts that are read at once. */
    const MOST = 2000;

    /**
     * The clicks that count for an order of this customer: those of a browser that placed it, and of the others what
     * nobody else was first after.
     *
     * @param array<int, array<string, string>> $touches
     * @param string[]                          $own     browsers
     * @param string[]                          $hashes  the customer's account and address
     * @return array<int, array<string, string>>
     */
    public static function lent(array $touches, array $own, array $hashes): array
    {
        $first = self::firstAfter(array_filter($touches, static function ($touch) use ($own) {
            return !in_array($touch['visitor'], $own, true);
        }));
        $hashes = array_filter($hashes, 'strlen');
        return array_filter($touches, static function ($touch) use ($first, $hashes) {
            return empty($first[$touch['touch_id']]) || array_intersect($first[$touch['touch_id']], $hashes);
        });
    }

    /**
     * @param array<int, array<string, string>> $touches
     * @param int                               $but     an order to leave out
     * @return array<int, string[]> by number, of those made in no account: the hashes of the first customer after it, none when none is known
     * @throws \RuntimeException when a read failed
     */
    public static function firstAfter(array $touches, int $but = 0): array
    {
        global $wpdb;
        $touches = array_filter($touches, static function ($touch) {
            return $touch['account_hash'] === '';
        });
        if (!$touches) {
            return array();
        }
        $browsers = array_values(array_unique(array_column($touches, 'visitor')));
        $marks = implode(', ', array_fill(0, count($browsers), '%s'));
        $since = min(array_column($touches, 'touched_gmt'));
        $placed = OrderRows::placedSql('o');
        // phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- $marks is only %s, one for each value, and $placed is fixed SQL.
        $orders = Store::rows($wpdb->prepare(
            "SELECT o.visitor, $placed AS at, o.account_hash AS account, o.email_hash AS email FROM %i o WHERE o.visitor IN ($marks) AND $placed >= %s AND o.order_id <> %d AND (o.account_hash <> '' OR o.email_hash <> '') ORDER BY at, o.order_id LIMIT %d",
            array_merge(array(Schema::table('orders')), $browsers, array($since, $but, self::MOST))
        ));
        $links = Store::rows($wpdb->prepare(
            "SELECT i.visitor, i.seen_gmt AS at, i.kind, i.hash FROM %i i WHERE i.visitor IN ($marks) AND i.seen_gmt >= %s ORDER BY at, i.identity_id LIMIT %d",
            array_merge(array(Schema::table('identities')), $browsers, array($since, self::MOST))
        ));
        // phpcs:enable
        // When there are more, somebody we did not read was there from then on.
        $until = '9999';
        foreach (array($orders, $links) as $read) {
            $until = count($read) === self::MOST ? min($until, end($read)['at']) : $until;
        }
        $seen = $signedIn = array();
        foreach ($orders as $row) {
            $seen[$row['visitor']][$row['at']][] = $row['account'];
            $seen[$row['visitor']][$row['at']][] = $row['email'];
        }
        foreach ($links as $link) {
            if ($link['kind'] === Identities::ACCOUNT) {
                $seen[$link['visitor']][$link['at']][] = $link['hash'];
                $signedIn[$link['visitor']][$link['at']] = true;
            }
        }
        foreach ($links as $link) {
            // An account is linked with its address, in that second or the next. By itself an address says nothing of who came first.
            foreach ($link['kind'] === Identities::EMAIL ? array($link['at'], gmdate('Y-m-d H:i:s', strtotime($link['at'] . ' UTC') - 1)) : array() as $time) {
                if (isset($signedIn[$link['visitor']][$time])) {
                    $seen[$link['visitor']][$time][] = $link['hash'];
                }
            }
        }
        foreach (array_keys($seen) as $browser) {
            ksort($seen[$browser], SORT_STRING);
        }
        $first = array();
        foreach ($touches as $touch) {
            $first[$touch['touch_id']] = $until === '9999' ? array() : array('more');
            foreach ($seen[$touch['visitor']] ?? array() as $at => $who) {
                if ($at >= $touch['touched_gmt'] && $at < $until) {
                    $first[$touch['touch_id']] = array_values(array_filter($who, 'strlen'));
                    break;
                }
            }
        }
        return $first;
    }

    /**
     * Before what tells it is gone: nobody else's order is to be counted for what this customer was first after, so that
     * is stamped as somebody's. The orders the browser itself places still have it.
     *
     * @param string[] $hashes the customer's
     * @param int      $order  the only order that goes; 0 when all that is known of the customer there does
     * @throws \RuntimeException when the database refused
     */
    public static function setAside(string $visitor, array $hashes, int $order = 0): void
    {
        global $wpdb;
        $hashes = array_values(array_filter($hashes, 'strlen'));
        if ($visitor === '' || !$hashes) {
            return;
        }
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.PreparedSQL.NotPrepared -- the marks are only %s, one for each value.
        if (!Store::rows($wpdb->prepare('SELECT identity_id FROM %i WHERE visitor = %s AND hash NOT IN (' . implode(', ', array_fill(0, count($hashes), '%s')) . ') LIMIT 1', array_merge(array(Schema::table('identities'), $visitor), $hashes)))) {
            return;
        }
        $clicks = Store::rows($wpdb->prepare("SELECT touch_id, visitor, touched_gmt, account_hash FROM %i WHERE visitor = %s AND account_hash = ''", Schema::table('touches'), $visitor));
        $first = self::firstAfter($clicks);
        $then = $order > 0 ? self::firstAfter($clicks, $order) : array();
        $theirs = array_filter(array_keys($first), static function ($id) use ($first, $then, $hashes) {
            return array_intersect($first[$id], $hashes) && !array_intersect($then[$id] ?? array(), $hashes);
        });
        foreach (array_chunk($theirs, 500) as $some) {
            $list = implode(', ', array_map('intval', $some));
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $list is integers.
            if ($wpdb->query($wpdb->prepare("UPDATE %i SET account_hash = %s WHERE touch_id IN ($list)", Schema::table('touches'), self::SOMEBODYS)) === false) {
                throw DatabaseError::after('setting a shared browser\'s clicks aside');
            }
        }
    }
}
