<?php

namespace Prosper202\OrderAttribution\Orders;

use Prosper202\OrderAttribution\Capture\Consent;
use Prosper202\OrderAttribution\Capture\Visitor;
use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\Money\OrderMoney;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Plugin;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Settings;
use Prosper202\OrderAttribution\Touches;

defined('ABSPATH') || exit;

/**
 * Gives each order its ad.
 *
 * The checkout hooks run in the buyer's own request, after the order is saved and before any payment page, and
 * again on every retry, so everything here can be repeated. Orders made any other way are met by MoneySync, which
 * hands over an order that has no row yet.
 *
 * Consent. Refused: nothing is used or linked and the order is marked for good. Unknown (a banner only the browser
 * can read): a browser that carries our cookie said yes earlier, since nothing else sets it and a later no deletes
 * it, so it is used; a browser without it has given no answer we know of, and no answer is not a yes.
 */
final class Recorder
{
    const NO_CONSENT = 'no_consent';
    const ERASED = 'erased';
    /** Rows with this evidence are never decided again by anything but the buyer's own later yes (or, erased, by nothing). */
    const FINAL_EVIDENCE = array(self::NO_CONSENT, self::ERASED);
    const NO_CREDIT = array('visitor' => '', 'account_hash' => '', 'email_hash' => '', 'evidence' => 'none', 'ad_touch_id' => 0, 'last_touch_id' => 0, 'first_touch_id' => 0);
    /** The most arrivals of one customer that are weighed for an order. */
    const MOST_TOUCHES = 500;

    /** @var array<string, array{0: string, 1: string}> */
    private static $linked = array();
    /** @var array<int, true> */
    private static $placingRoot = array();

    public static function register(): void
    {
        // Before 100, where the subscription plugins begin their own work on the same hooks.
        add_action('woocommerce_checkout_order_processed', array(self::class, 'onCheckout'), 20, 3);
        add_action('woocommerce_store_api_checkout_order_processed', array(self::class, 'onStoreApi'), 20, 1);
        add_action('woocommerce_before_pay_action', array(self::class, 'onStoreApi'), 20, 1);
        add_action('prosper202_oa_identity_linked', array(self::class, 'onLinked'), 10, 3);
        add_action('shutdown', array(self::class, 'recreditLinked'), 30, 0);
    }

    public static function onCheckout($orderId, $posted = null, $order = null): void
    {
        self::onStoreApi($order instanceof \WC_Order ? $order : wc_get_order($orderId));
    }

    public static function onStoreApi($order): void
    {
        if (Store::isOrder($order)) {
            Plugin::quietly(static function () use ($order) {
                self::place($order, !self::staffForAnother($order));
            }, 'order ' . $order->get_id() . ' was placed but its ad could not be recorded; the next background run tries again');
        }
    }

    public static function onLinked($kind, $hash, $visitor = ''): void
    {
        if (is_string($hash) && $hash !== '' && in_array($kind, array(Identities::ACCOUNT, Identities::EMAIL), true)) {
            self::$linked[$kind . $hash] = array($kind, $hash);
        }
    }

    public static function recreditLinked(): void
    {
        $linked = self::$linked;
        self::$linked = array();
        foreach ($linked as $identity) {
            Plugin::quietly(static function () use ($identity) {
                self::recreditCustomer($identity[0], $identity[1], 20);
            }, 'a customer\'s orders could not be matched again; the next background run tries again');
        }
    }

    /**
     * Decides an order's ad and stores its row. Safe to repeat.
     *
     * @param bool $fromShopper whether this request comes from the buyer's own browser
     * @throws \Throwable when something could not be read or stored
     */
    public static function place(\WC_Order $order, bool $fromShopper): void
    {
        if (!Store::isOrder($order)) {
            return;
        }
        $row = OrderRows::get($order->get_id());
        $values = Renewals::describe($order);
        $visitor = $row['visitor'] ?? '';
        $answer = $fromShopper && ($row['evidence'] ?? '') !== self::ERASED ? self::answer($row !== null) : '';
        if ($answer === 'yes') {
            $visitor = self::linkBrowser($order, $visitor);
        }
        if ($fromShopper && Consent::gpc()) {
            $values['gpc'] = 1;
        }
        if ($values['kind'] === 'renewal') {
            $values += self::onRoot($values['root_order_id']);
        } elseif ($answer === 'no') {
            $values += array('evidence' => self::NO_CONSENT) + self::NO_CREDIT;
        } elseif ($row === null || !self::isFinal($row) || $answer === 'yes') {
            $values += self::decide($order->get_id(), self::createdAt($order), $visitor, self::hashes($order), $order);
        }
        self::store($order, $row, $values);
    }

    /**
     * Brings an order's row up to date with WooCommerce. Its ad is decided again only when it is new here, or when
     * the customer on it is now another one.
     *
     * @return string 'placed', 'changed' or 'same'
     * @throws \Throwable
     */
    public static function refresh(\WC_Order $order): string
    {
        $row = OrderRows::get($order->get_id());
        if ($row === null) {
            self::place($order, self::isBuyersRequest($order));
            return 'placed';
        }
        // A renewal stays one of the order it was first found to renew, also once its subscription is deleted.
        $values = $row['kind'] === 'renewal' && OrderRows::get((int) $row['root_order_id']) !== null
            ? array('root_order_id' => (int) $row['root_order_id'], 'kind' => 'renewal')
            : Renewals::describe($order);
        if ($values['kind'] === 'renewal') {
            $values += self::onRoot($values['root_order_id']);
        } elseif (!self::isFinal($row)) {
            $hashes = self::hashes($order);
            if ($hashes['account_hash'] === '' && $hashes['email_hash'] === '') {
                // The order names nobody, or no longer does. Its ad stays; what pointed at the person goes.
                $named = $row['account_hash'] !== '' || $row['email_hash'] !== '';
                $values += $hashes + ($named ? array('visitor' => '') : array());
            } elseif ($hashes['account_hash'] !== $row['account_hash'] || $hashes['email_hash'] !== $row['email_hash']) {
                $values += self::decide($order->get_id(), self::createdAt($order), $row['visitor'], $hashes, $order);
            }
        }
        return self::store($order, $row, $values);
    }

    /**
     * Decides an order's ad again with what is known now. An ad it has already is only ever replaced by another.
     *
     * @throws \Throwable
     */
    public static function recredit(int $orderId): void
    {
        $row = OrderRows::get($orderId);
        if ($row === null) {
            MoneySync::sync($orderId);
            return;
        }
        if ($row['kind'] === 'renewal' || self::isFinal($row)) {
            return;
        }
        $hashes = array('account_hash' => $row['account_hash'], 'email_hash' => $row['email_hash']);
        $credit = self::decide($orderId, (int) strtotime($row['created_gmt'] . ' UTC'), $row['visitor'], $hashes, null, $row['evidence'] === 'woocommerce');
        if ($credit['ad_touch_id'] === 0 && (int) $row['ad_touch_id'] !== 0 || !self::differs($row, $credit)) {
            return;
        }
        OrderRows::save($orderId, $credit);
        do_action('prosper202_oa_order_credited', $orderId, array_merge($row, $credit));
    }

    /**
     * Decides a customer's recent orders again, after a browser was found to be theirs.
     *
     * @return int how many orders were looked at
     * @throws \Throwable
     */
    public static function recreditCustomer(string $kind, string $hash, int $limit): int
    {
        global $wpdb;
        $column = $kind === Identities::ACCOUNT ? 'account_hash' : 'email_hash';
        $since = gmdate('Y-m-d H:i:s', time() - (int) Settings::get('keep_days') * 86400);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $column is one of two names.
        $rows = Store::rows($wpdb->prepare("SELECT order_id FROM %i WHERE $column = %s AND kind = 'order' AND created_gmt >= %s ORDER BY created_gmt DESC, order_id DESC LIMIT %d", Schema::table('orders'), $hash, $since, $limit));
        foreach ($rows as $row) {
            self::recredit((int) $row['order_id']);
        }
        return count($rows);
    }

    /**
     * Drops the row of an order that is no longer in the store. When the order began a subscription, its oldest
     * renewal takes its place and its ad, so the renewals that go on being paid keep their source.
     *
     * @throws \Throwable
     */
    public static function remove(int $orderId): bool
    {
        global $wpdb;
        $row = OrderRows::get($orderId);
        if ($row === null) {
            return false;
        }
        $table = Schema::table('orders');
        $heirs = Store::rows($wpdb->prepare('SELECT order_id, ad_touch_id, last_touch_id FROM %i WHERE root_order_id = %d AND order_id <> %d ORDER BY created_gmt, order_id LIMIT 1', $table, $orderId, $orderId));
        if ($heirs) {
            $heir = (int) $heirs[0]['order_id'];
            OrderRows::save($heir, array('root_order_id' => $heir, 'kind' => 'order', 'woo_source' => $row['woo_source']) + array_intersect_key($row, self::NO_CREDIT));
            if ($wpdb->query($wpdb->prepare('UPDATE %i SET root_order_id = %d WHERE root_order_id = %d AND order_id <> %d', $table, $heir, $orderId, $orderId)) === false) {
                throw new \RuntimeException('moving a subscription\'s renewals to its oldest order failed: ' . $wpdb->last_error);
            }
            do_action('prosper202_oa_order_credited', $heir, OrderRows::get($heir));
        }
        if ($wpdb->delete($table, array('order_id' => $orderId), array('%d')) === false) {
            throw new \RuntimeException('removing a deleted order\'s row failed: ' . $wpdb->last_error);
        }
        do_action('prosper202_oa_order_money', $orderId, $row, array('status' => 'deleted', 'counted' => 0, 'net' => 0) + $row);
        return true;
    }

    /**
     * What the buyer's browser said about being remembered: 'yes', 'no', or '' when it is silent about an order
     * that was already decided, as when an invoice is paid from another device.
     */
    private static function answer(bool $decided): string
    {
        $state = Consent::state();
        if ($state === 'allowed' || ($state === 'unknown' && Visitor::current() !== '')) {
            return 'yes';
        }
        return $state === 'unknown' && $decided ? '' : 'no';
    }

    /**
     * Stores a click this browser still holds, and links the browser to the account and the billing email.
     *
     * @param string $placedBy the browser that placed the order, '' when none did yet
     * @return string the order's browser: the one that placed it, whoever pays for it later through a payment link
     */
    private static function linkBrowser(\WC_Order $order, string $placedBy): string
    {
        $browser = Visitor::current();
        $pending = Visitor::pending();
        if ($pending !== null) {
            $browser = Visitor::ensure();
            Touches::store($browser, $pending['touch'], min((int) $pending['at'], time()));
        }
        if ($placedBy !== '' && $placedBy !== $browser) {
            return $placedBy;
        }
        $hashes = self::hashes($order);
        Identities::link(Identities::ACCOUNT, $hashes['account_hash'], $browser);
        Identities::link(Identities::EMAIL, $hashes['email_hash'], $browser);
        return $browser;
    }

    /**
     * @param array{account_hash: string, email_hash: string} $hashes
     * @param \WC_Order|null $order when given, an ad click in WooCommerce's own record of the visit may fill a gap
     * @return array<string, int|string> credit columns
     */
    private static function decide(int $orderId, int $orderTime, string $visitor, array $hashes, ?\WC_Order $order, bool $fromWoo = false): array
    {
        $holders = self::holders($orderId, $visitor, $hashes, $fromWoo);
        $days = self::window();
        $touches = self::arrivals($holders, $orderTime);
        $picked = Credit::pick($touches, $orderTime, $days);
        $byId = array_column($touches, null, 'touch_id');
        if ($order !== null && (int) ($byId[$picked['ad_touch_id']]['is_ad'] ?? 0) < 2) {
            $entry = WooRecord::touch($order, $orderTime, $days);
            if ($entry !== null && ($picked['ad_touch_id'] === 0 || (int) $entry['is_ad'] === 2)) {
                $touches[] = $entry;
                $byId[$entry['touch_id']] = $entry;
                $holders[$entry['visitor']] = 'woocommerce';
                $picked = Credit::pick($touches, $orderTime, $days);
            }
        }
        $winner = $picked['ad_touch_id'] ?: $picked['last_touch_id'];
        return array('visitor' => $visitor, 'evidence' => $winner ? $holders[$byId[$winner]['visitor']] : 'none') + $hashes + $picked;
    }

    /** Arrivals older than keep_days are due for deletion, so no order may come to rest on one. */
    public static function window(): int
    {
        return min((int) Settings::get('window_days'), (int) Settings::get('keep_days'));
    }

    /** @return array<string, string> every browser an order's ad may come from, and how it is known to be the customer's */
    public static function holders(int $orderId, string $visitor, array $hashes, bool $fromWoo): array
    {
        $holders = $visitor !== '' ? array($visitor => 'browser') : array();
        foreach (array(Identities::ACCOUNT => $hashes['account_hash'], Identities::EMAIL => $hashes['email_hash']) as $kind => $hash) {
            foreach (Identities::visitors($kind, $hash) as $known) {
                $holders += array($known => $kind);
            }
        }
        return $holders + ($fromWoo ? array(WooRecord::visitor($orderId) => 'woocommerce') : array());
    }

    /** @return array<int, array<string, string>> what those browsers arrived by, inside the window, newest first */
    public static function arrivals(array $holders, int $orderTime): array
    {
        return Touches::between(array_map('strval', array_keys($holders)), $orderTime - self::window() * 86400, $orderTime, self::MOST_TOUCHES);
    }

    /**
     * A renewal's credit is its first order's, which has to have a row for it to be found on.
     *
     * @return array<string, int|string>
     * @throws \Throwable
     */
    private static function onRoot(int $rootId): array
    {
        $root = OrderRows::get($rootId);
        if ($root === null && !isset(self::$placingRoot[$rootId])) {
            // Should two orders ever each call the other their first, this ends it.
            self::$placingRoot[$rootId] = true;
            try {
                $order = wc_get_order($rootId);
                if (Store::isOrder($order)) {
                    self::place($order, false);
                    $root = OrderRows::get($rootId);
                }
            } finally {
                unset(self::$placingRoot[$rootId]);
            }
        }
        return self::NO_CREDIT + (empty($root['gpc']) ? array() : array('gpc' => 1));
    }

    /** @return string 'placed', 'changed' or 'same' */
    private static function store(\WC_Order $order, ?array $row, array $values): string
    {
        $id = $order->get_id();
        $read = gmdate('Y-m-d H:i:s');
        $money = OrderMoney::of($order);
        $values += $money + array('woo_source' => $values['kind'] === 'renewal' ? '' : WooRecord::source($order), 'created_gmt' => gmdate('Y-m-d H:i:s', self::createdAt($order)));
        if ($row !== null && !self::differs($row, $values)) {
            return 'same';
        }
        OrderRows::save($id, $values + array('synced_gmt' => $read));
        $after = OrderRows::get($id);
        if ($after === null) {
            throw new \RuntimeException('a stored order row could not be read back');
        }
        if ($row === null || self::differs($row, array_intersect_key($after, self::NO_CREDIT + array('root_order_id' => 0, 'kind' => '')))) {
            do_action('prosper202_oa_order_credited', $id, $after);
        }
        if ($row === null || self::differs($row, array_intersect_key($after, $money))) {
            do_action('prosper202_oa_order_money', $id, $row ?? array(), $after);
        }
        return $row === null ? 'placed' : 'changed';
    }

    private static function isFinal(array $row): bool
    {
        return in_array($row['evidence'], self::FINAL_EVIDENCE, true);
    }

    private static function differs(array $row, array $values): bool
    {
        foreach ($values as $column => $value) {
            if ((string) $row[$column] !== (string) $value) {
                return true;
            }
        }
        return false;
    }

    private static function createdAt(\WC_Order $order): int
    {
        $created = $order->get_date_created();
        return $created ? $created->getTimestamp() : time();
    }

    /** An order WooCommerce has anonymised names nobody: every one of them carries the same invented address. */
    private static function hashes(\WC_Order $order): array
    {
        $email = (string) $order->get_billing_email();
        $gone = $order->get_meta('_anonymized') === 'yes' || substr(strtolower(trim($email)), -13) === '@site.invalid';
        return array(
            'account_hash' => $gone ? '' : Identities::hash(Identities::ACCOUNT, (int) $order->get_customer_id()),
            'email_hash' => $gone ? '' : Identities::hash(Identities::EMAIL, $email),
        );
    }

    /** Staff who make or pay an order for a customer do it in their own browser, which is not the buyer's. */
    private static function staffForAnother(\WC_Order $order): bool
    {
        return current_user_can('edit_shop_orders') && (int) $order->get_customer_id() !== get_current_user_id();
    }

    /**
     * Whether an order that no checkout hook announced was still made in its buyer's own browser, as one-click
     * upsells and some checkout plugins do. Background work can run on a borrowed cookie, so it is ruled out by name.
     */
    private static function isBuyersRequest(\WC_Order $order): bool
    {
        if (empty($_COOKIE) || wp_doing_cron() || (defined('WP_CLI') && WP_CLI) || did_action('action_scheduler_before_execute')) {
            return false;
        }
        if (is_admin() && !wp_doing_ajax()) {
            return false;
        }
        if (defined('REST_REQUEST') && REST_REQUEST && !(method_exists(WC(), 'is_store_api_request') && WC()->is_store_api_request())) {
            return false;
        }
        $created = $order->get_date_created();
        return $created && $created->getTimestamp() > time() - 3600 && !self::staffForAnother($order);
    }
}
