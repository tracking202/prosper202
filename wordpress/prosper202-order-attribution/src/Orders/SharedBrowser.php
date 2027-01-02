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
    /** The same for a click made in no account whose first customer is to be remembered: this, and of the hash what still fits. */
    const FIRST = '~';
    /** A browser with this many orders or customers is a shop's own till, and its clicks are no other browser's. */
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
     * @return array<int, string[]> by number, of those made in no account: the hashes of the first customer after it, none when none is known
     * @throws \RuntimeException when a read failed
     */
    public static function firstAfter(array $touches): array
    {
        $touches = array_filter($touches, static function ($touch) {
            return $touch['account_hash'] === '';
        });
        return $touches ? self::first($touches, self::seen(array_values(array_unique(array_column($touches, 'visitor'))))) : array();
    }

    /**
     * The clicks of a browser that no order tells to be this customer's once what told it is gone. Whose they are has to be
     * written on them, or they pass to whoever was there next. When the customer was last signed in does not do instead:
     * that moves on with the next time.
     *
     * @param string[] $hashes the customer's
     * @param int|null $order  the one that goes; 0 when an account goes and its orders stay, null when all that is known of the customer goes
     * @return int[]
     * @throws \RuntimeException when a read failed
     */
    public static function losing(string $visitor, array $hashes, ?int $order = null): array
    {
        global $wpdb;
        $hashes = array_filter($hashes, 'strlen');
        $clicks = $visitor === '' || !$hashes ? array() : Store::rows($wpdb->prepare("SELECT touch_id, visitor, touched_gmt FROM %i WHERE visitor = %s AND account_hash = ''", Schema::table('touches'), $visitor));
        if (!$clicks) {
            return array();
        }
        $seen = self::seen(array($visitor));
        // An order tells nothing of what was clicked after it.
        $told = $order ? array_column($seen[$visitor] ?? array(), 'at', 'order_id')[$order] ?? '' : '9999';
        $clicks = array_filter($clicks, static function ($click) use ($told) {
            return $click['touched_gmt'] <= $told;
        });
        $first = self::first($clicks, $seen);
        $then = $order === null || $seen[$visitor] === null ? array() : self::first($clicks, array($visitor => array_filter($seen[$visitor], static function ($one) use ($order, $hashes) {
            return $one['order_id'] === 0 ? !array_intersect($one['who'], $hashes) : $one['order_id'] !== $order;
        })));
        return array_keys(array_filter($first, static function ($who, $id) use ($then, $hashes) {
            return array_intersect($who, $hashes) && !array_intersect($who, $then[$id] ?? array());
        }, ARRAY_FILTER_USE_BOTH));
    }

    /**
     * @param string[] $hashes
     * @return string[] what stamp() writes for them
     */
    public static function stampsOf(array $hashes): array
    {
        return array_map(static function ($hash) {
            return self::FIRST . substr($hash, 1);
        }, array_values(array_filter($hashes, 'strlen')));
    }

    /**
     * @param int[]  $clicks
     * @param string $hash   whose they were, an account's or an address's; '' when that is to be forgotten
     * @throws \RuntimeException when the database refused
     */
    public static function stamp(array $clicks, string $hash = ''): void
    {
        global $wpdb;
        $whose = self::stampsOf(array($hash))[0] ?? self::SOMEBODYS;
        foreach (array_chunk($clicks, 500) as $some) {
            $list = implode(', ', array_map('intval', $some));
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $list is integers.
            if ($wpdb->query($wpdb->prepare("UPDATE %i SET account_hash = %s WHERE touch_id IN ($list)", Schema::table('touches'), $whose)) === false) {
                throw DatabaseError::after('writing on a shared browser\'s clicks whose they are');
            }
        }
    }

    /**
     * @param array<int, array<string, string>>                     $touches
     * @param array<string, array<int, array<string, mixed>>|null> $seen
     * @return array<int, string[]>
     */
    private static function first(array $touches, array $seen): array
    {
        $first = array();
        foreach ($touches as $touch) {
            $who = $seen[$touch['visitor']] === null ? array('more') : array();
            $at = '9999';
            foreach ($seen[$touch['visitor']] ?? array() as $one) {
                if ($one['at'] >= $touch['touched_gmt'] && $one['at'] <= $at) {
                    $who = $one['at'] === $at ? array_merge($who, $one['who']) : $one['who'];
                    $at = $one['at'];
                }
            }
            $first[(int) $touch['touch_id']] = array_values(array_filter($who, 'strlen'));
        }
        return $first;
    }

    /**
     * What tells who was at these browsers, and when.
     *
     * @param string[] $browsers
     * @return array<string, array<int, array{at: string, order_id: int, who: string[]}>|null> by browser; order_id is 0 for an account last seen there; null for a till
     * @throws \RuntimeException when a read failed
     */
    private static function seen(array $browsers): array
    {
        global $wpdb;
        $marks = implode(', ', array_fill(0, count($browsers), '%s'));
        // No more in WHERE: a till is known by reading this many rows, and not by looking through all it has for some.
        // phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- $marks is only %s, one for each value, and placedSql() is fixed SQL.
        $orders = Store::rows($wpdb->prepare('SELECT o.visitor, ' . OrderRows::placedSql('o') . " AS at, o.order_id, o.account_hash, o.email_hash FROM %i o WHERE o.visitor IN ($marks) LIMIT %d", array_merge(array(Schema::table('orders')), $browsers, array(self::MOST))));
        $links = Store::rows($wpdb->prepare("SELECT visitor, seen_gmt AS at, kind, hash FROM %i WHERE visitor IN ($marks) LIMIT %d", array_merge(array(Schema::table('identities')), $browsers, array(self::MOST))));
        // phpcs:enable
        if (max(count($orders), count($links)) === self::MOST) {
            $half = intdiv(count($browsers), 2);
            return $half ? self::seen(array_slice($browsers, 0, $half)) + self::seen(array_slice($browsers, $half)) : array($browsers[0] => null);
        }
        $seen = array_fill_keys($browsers, array());
        foreach ($orders as $row) {
            if ($row['account_hash'] . $row['email_hash'] !== '') {
                $seen[$row['visitor']][] = array('at' => $row['at'], 'order_id' => (int) $row['order_id'], 'who' => array($row['account_hash'], $row['email_hash']));
            }
        }
        $emails = array();
        foreach ($links as $link) {
            if ($link['kind'] === Identities::EMAIL) {
                $emails[$link['visitor']][$link['at']][] = $link['hash'];
            }
        }
        foreach ($links as $link) {
            // An account is linked with its address, in that second or the next. By itself an address says nothing of who came first.
            if ($link['kind'] === Identities::ACCOUNT) {
                $there = $emails[$link['visitor']] ?? array();
                $next = gmdate('Y-m-d H:i:s', strtotime($link['at'] . ' UTC') + 1);
                $seen[$link['visitor']][] = array('at' => $link['at'], 'order_id' => 0, 'who' => array_merge(array($link['hash']), $there[$link['at']] ?? array(), $there[$next] ?? array()));
            }
        }
        return $seen;
    }
}
