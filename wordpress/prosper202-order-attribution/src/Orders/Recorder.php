<?php

namespace Prosper202\OrderAttribution\Orders;

use Prosper202\OrderAttribution\Capture\Consent;
use Prosper202\OrderAttribution\Capture\Visit;
use Prosper202\OrderAttribution\Capture\Visitor;
use Prosper202\OrderAttribution\DatabaseError;
use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\Money\OrderMoney;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Plugin;
use Prosper202\OrderAttribution\Privacy\PersonalData;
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
 * Time. WooCommerce goes on using a draft or an unpaid order for days and keeps its date, so an order is decided as
 * of placed_gmt: when the shopper last placed it. created_gmt is WooCommerce's date, which the reports use.
 *
 * Consent. Refused: nothing is used or linked and the order is marked for good. Allowed: this browser is used and
 * linked. Neither: nothing of this browser is used, and the order stays open to an ad found by a browser of the same
 * customer that did say yes.
 *
 * Other browsers. Anybody can type an email, and a browser says itself when its click was. So a click of a browser
 * that did not place the order counts only when it was stored before the order was placed, and when an order is
 * decided again, an email alone never takes the place of the ad it has.
 */
final class Recorder
{
    const NO_CONSENT = 'no_consent';
    const ERASED = 'erased';
    /** No ad, and why, where the checkout itself knew it: whoever bought was signed in as staff, or a banner had no answer. */
    const STAFF = 'staff';
    const NO_ANSWER = 'no_answer';
    /** An order without an ad that may still get one. */
    const NO_AD = array('none', self::STAFF, self::NO_ANSWER);
    /** Rows with this evidence are never decided again by anything but the buyer's own later yes (or, erased, by nothing). */
    const FINAL_EVIDENCE = array(self::NO_CONSENT, self::ERASED);
    /** What WooCommerce writes on an order that a shopper placed at its checkouts. */
    const CHECKOUTS = array('checkout', 'store-api');
    const NO_CREDIT = array('visitor' => '', 'account_hash' => '', 'email_hash' => '', 'evidence' => 'none', 'ad_touch_id' => 0, 'last_touch_id' => 0, 'first_touch_id' => 0);
    /** What an order has of a person once they are erased. */
    const NOBODYS = array('visitor' => '', 'account_hash' => '', 'email_hash' => '', 'evidence' => self::ERASED);
    /** The most arrivals of one customer that are weighed for an order. */
    const MOST_TOUCHES = 500;
    /** In WooCommerce's session: the orders this browser was asked to pay and did not place. */
    const PAYING = 'prosper202_oa_paying';

    /** @var array<string, array{0: string, 1: string}> */
    private static $linked = array();
    /** @var array<int, true> */
    private static $placingRoot = array();
    /** @var array<int, true> orders being paid for through the block checkout's payment page in this request */
    private static $payingFor = array();
    /** @var array<int, true> orders that became one in this request */
    private static $made = array();

    public static function register(): void
    {
        add_action('woocommerce_new_order', array(self::class, 'noteMade'), 10, 1);
        // Before 100, where the subscription plugins begin their own work on the same hooks.
        add_action('woocommerce_checkout_order_processed', array(self::class, 'onCheckout'), 20, 3);
        add_action('woocommerce_store_api_checkout_order_processed', array(self::class, 'onStoreApi'), 20, 1);
        add_action('woocommerce_before_pay_action', array(self::class, 'onPayment'), 20, 1);
        add_filter('rest_request_before_callbacks', array(self::class, 'noteRoute'), 10, 3);
        add_action('prosper202_oa_identity_linked', array(self::class, 'onLinked'), 10, 3);
        add_action('shutdown', array(self::class, 'recreditLinked'), 30, 0);
    }

    public static function onCheckout($orderId, $posted = null, $order = null): void
    {
        self::fromHook($order instanceof \WC_Order ? $order : wc_get_order($orderId), true);
    }

    public static function onStoreApi($order): void
    {
        self::fromHook($order, !($order instanceof \WC_Order && isset(self::$payingFor[$order->get_id()])));
    }

    /** An order that exists already is paid for through its payment link. */
    public static function onPayment($order): void
    {
        self::fromHook($order, false);
    }

    public static function noteMade($orderId): void
    {
        if (is_numeric($orderId)) {
            self::$made[(int) $orderId] = true;
        }
    }

    /**
     * The block checkout fires one hook for an order just placed and for one paid through its link. Only the address
     * that was called tells them apart.
     *
     * @return mixed $response, untouched
     */
    public static function noteRoute($response, $handler = null, $request = null)
    {
        if ($request instanceof \WP_REST_Request && preg_match('~^/wc/store(?:/v\d+)?/checkout/(\d+)/?$~i', $request->get_route(), $found)) {
            self::$payingFor[(int) $found[1]] = true;
        }
        return $response;
    }

    private static function fromHook($order, bool $placed): void
    {
        if (Store::isOrder($order)) {
            Plugin::quietly(static function () use ($order, $placed) {
                $fromShopper = !self::staffForAnother($order);
                $placed ? self::place($order, $fromShopper, true) : self::pay($order, $fromShopper);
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
     * @param bool $justNow     whether this request placed the order; otherwise it was placed when it was made
     * @throws \Throwable when something could not be read or stored
     */
    public static function place(\WC_Order $order, bool $fromShopper, bool $justNow = false): void
    {
        if (!Store::isOrder($order)) {
            return;
        }
        $row = self::rowOf($order);
        $values = Renewals::describe($order) + array('placed_gmt' => $justNow ? gmdate('Y-m-d H:i:s') : self::placedGmt($order, $row));
        $visitor = $row['visitor'] ?? '';
        $fresh = $row === null || $justNow || $visitor === '' && isset(self::$made[$order->get_id()]);
        $answer = $fromShopper && ($row['evidence'] ?? '') !== self::ERASED ? self::answer() : '';
        if ($answer === 'yes') {
            $visitor = self::useBrowser($order, $visitor, $fresh);
        }
        if ($fromShopper && Consent::gpc()) {
            $values['gpc'] = 1;
        }
        // Somebody was forgotten before we knew of the order.
        $isGone = $row === null && Store::isAnonymised($order);
        $values += $isGone ? self::NOBODYS : array();
        if ($values['kind'] === 'renewal') {
            $values += self::onRoot($values['root_order_id'], $order->get_id(), $row);
        } elseif ($isGone) {
            $values += self::NO_CREDIT;
        } elseif ($answer === 'no') {
            $values += array('evidence' => self::NO_CONSENT) + self::NO_CREDIT;
        } elseif ($row === null || !self::isFinal($row) || $answer === 'yes') {
            // WooCommerce's record is of the browser at the checkout: staff's, or one that has not said yes, is not read.
            $woo = $fresh && ($answer === 'yes' || !$fromShopper && !$justNow);
            // Placed again, it is decided as a new order is.
            $values += self::decide($order->get_id(), self::at($values['placed_gmt']), $visitor, self::hashes($order), $justNow ? null : $row, $woo ? $order : null);
            if (($justNow || $fromShopper) && in_array($values['evidence'], self::NO_AD, true)) {
                $values['evidence'] = self::whyNone($answer);
            }
        }
        self::store($order, $row, $values);
    }

    /** Why this browser's order has no ad. 'none' where that is not known: a banner that PHP cannot read, or none at all, says nothing. */
    private static function whyNone(string $answer): string
    {
        if (Visit::isStaff()) {
            return self::STAFF;
        }
        $banner = Consent::banner();
        $isWaiting = $banner !== '' && Consent::isRead($banner) && Consent::state() === 'unknown' && !Consent::isForScript()
            // Then only the page knows.
            && ($banner !== 'WP Consent API' || !apply_filters('wp_consent_api_waitfor_consent_hook', false));
        return $answer === '' && ($isWaiting || Visitor::isBeingAsked()) ? self::NO_ANSWER : 'none';
    }

    /**
     * An order that exists is being paid for, perhaps by somebody else or days later. That is not placing it, so its
     * ad stays, also when whoever pays has refused the banner. Only an order no browser placed, such as an invoice made by
     * staff, takes the one that pays for it, or its no while nothing else is known. One placed at a checkout by a browser
     * we knew nothing of has none either, and takes only that same browser's. That one may still refuse.
     *
     * @throws \Throwable
     */
    private static function pay(\WC_Order $order, bool $fromShopper): void
    {
        $row = self::rowOf($order);
        if ($row === null) {
            self::place($order, false);
            $row = OrderRows::get($order->get_id());
        }
        if (!$fromShopper || $row === null || $row['kind'] === 'renewal' || $row['evidence'] === self::ERASED) {
            return;
        }
        $answer = self::answer();
        $placedIt = self::isInCart($order->get_id());
        $mayFill = $row['visitor'] === '' && ($placedIt || !in_array($order->get_created_via(), self::CHECKOUTS, true));
        if ($answer === 'no' && ($placedIt || $mayFill && in_array($row['evidence'], self::NO_AD, true)) || $answer === 'yes' && $mayFill && (int) $row['ad_touch_id'] === 0) {
            self::place($order, true);
        }
    }

    /**
     * Whether this browser's own cart became that order, which WooCommerce remembers until it is paid. Once it has tried
     * to pay at the block checkout's payment page, WooCommerce says so of anybody: whom it did not know before is noted.
     */
    private static function isInCart(int $orderId): bool
    {
        $session = WC()->session;
        if (!$session) {
            return false;
        }
        $isIn = in_array($orderId, array((int) $session->get('order_awaiting_payment'), (int) $session->get('store_api_draft_order')), true);
        $others = (array) $session->get(self::PAYING, array());
        if (!$isIn && !in_array($orderId, $others, true)) {
            $session->set(self::PAYING, array_slice(array_merge($others, array($orderId)), -20));
        }
        return $isIn && !in_array($orderId, $others, true);
    }

    /**
     * Brings an order's row up to date with WooCommerce. Its ad is decided again only when it is new here, or when
     * the customer on it, or the time it was placed, is now another one. One that WooCommerce has made anonymous, on
     * request or when it was old enough, is erased here too.
     *
     * @return string 'placed', 'changed' or 'same'
     * @throws \Throwable
     */
    public static function refresh(\WC_Order $order): string
    {
        return self::untilKept(static function () use ($order) {
            return self::compare($order);
        });
    }

    /**
     * Another request may change a row after this one has read it, as when the shopper presses "Place order" just then.
     * What was decided from the old row is not stored, and is decided again from the new one.
     *
     * @param callable $work answers null when the row had changed
     * @return mixed
     */
    private static function untilKept(callable $work)
    {
        for ($i = 0; $i < 5; $i++) {
            $done = $work();
            if ($done !== null) {
                return $done;
            }
        }
        throw new \RuntimeException('the order\'s row was changed by other requests five times in a row');
    }

    /**
     * The order's row. When it is of another order that had this number before, as where a backup was put back that holds
     * fewer orders and not our tables, that one goes first as any order that is gone.
     */
    private static function rowOf(\WC_Order $order): ?array
    {
        $row = OrderRows::get($order->get_id());
        if ($row !== null && self::isAnothers($row, $order)) {
            self::remove($order->get_id(), $row);
            $row = OrderRows::get($order->get_id());
        }
        return $row;
    }

    /**
     * The owner may change an order's date or its customer, and another plugin its key, so none of them says it alone. A
     * row without a key is another's when it names another customer besides; when it or the order names none, nobody can tell.
     */
    private static function isAnothers(array $row, \WC_Order $order): bool
    {
        if ($row['created_gmt'] === self::createdGmt($order, $row)) {
            return false;
        }
        $key = self::keyOf((string) $order->get_order_key('edit'));
        if ($key !== '' && ($row['order_key'] ?? '') !== '') {
            return $row['order_key'] !== $key;
        }
        $was = array_filter(array($row['account_hash'], $row['email_hash']), 'strlen');
        $is = array_filter(self::hashes($order), 'strlen');
        return $was && $is && !array_intersect($was, $is);
    }

    /** What a row holds of the key that WooCommerce gives each order; '' when it has none. */
    public static function keyOf(string $key): string
    {
        return $key === '' ? '' : md5($key);
    }

    private static function compare(\WC_Order $order): ?string
    {
        $row = self::rowOf($order);
        if ($row === null || self::isMadeByThisBrowser($order, $row)) {
            self::place($order, self::isBuyersRequest($order));
            return $row === null ? 'placed' : 'changed';
        }
        // A renewal stays one of the order it was first found to renew, also once its subscription is deleted.
        $values = $row['kind'] === 'renewal' && OrderRows::get((int) $row['root_order_id']) !== null
            ? array('root_order_id' => (int) $row['root_order_id'], 'kind' => 'renewal')
            : Renewals::describe($order);
        $values['placed_gmt'] = self::placedGmt($order, $row);
        if (Store::isAnonymised($order)) {
            if ($row['evidence'] !== self::ERASED) {
                PersonalData::forgetOrder($row);
            }
            $values += self::NOBODYS;
        }
        $isFinal = isset($values['evidence']) || self::isFinal($row);
        $hashes = $isFinal ? array() : self::hashes($order);
        // Else its click went with a table that was lost, and another may have been given the number since.
        $isSound = self::isSound($row, Touches::many(self::creditsOf($row)));
        if ($values['kind'] === 'renewal') {
            $values += self::onRoot($values['root_order_id'], $order->get_id(), $row);
        } elseif ($isFinal) {
            $values += $isSound ? array() : array('ad_touch_id' => 0, 'last_touch_id' => 0, 'first_touch_id' => 0);
        } elseif ($isSound && implode('', $hashes) === '') {
            // It names nobody, perhaps only until the right address is typed in. Its ad stays, and the browser that placed it.
            $values += $hashes;
        } elseif (!$isSound || self::differs($row, $hashes + array('placed_gmt' => $values['placed_gmt']))) {
            // The key of the made-up visitor that holds what was read there goes with our options, as when a backup is put back.
            $mayRead = $row['evidence'] === 'woocommerce' || !$isSound && $row['visitor'] !== '';
            $values += self::decide($order->get_id(), self::at($values['placed_gmt']), $row['visitor'], $hashes, $row, $mayRead ? $order : null);
        }
        return self::store($order, $row, $values, true);
    }

    /** @return int[] the numbers of the clicks an order is counted for, 0 for none */
    public static function creditsOf(array $row): array
    {
        return array((int) $row['ad_touch_id'], (int) $row['last_touch_id'], (int) $row['first_touch_id']);
    }

    /**
     * Whether the clicks an order is counted for are still there, and none of them is later than the order.
     *
     * @param array<int, array<string, string>> $touches those and maybe others, by number
     */
    public static function isSound(array $row, array $touches): bool
    {
        foreach (array_filter(self::creditsOf($row)) as $id) {
            // The first comparison is enough for all but the few that only the day is known of: this runs for every order every hour.
            if (!isset($touches[$id]) || $touches[$id]['touched_gmt'] > $row['placed_gmt'] && !Touches::isBefore($touches[$id], self::at($row['placed_gmt']))) {
                return false;
            }
        }
        return true;
    }

    /** @return array<string, string>|null the click of an order's ad; null when it has none, or only a number that is another click's now */
    public static function adOf(array $row): ?array
    {
        $touch = Touches::get((int) $row['ad_touch_id']);
        return $touch !== null && Touches::isBefore($touch, self::at($row['placed_gmt'])) ? $touch : null;
    }

    /**
     * Decides an order's ad again with what is known now. An ad it has already is only ever replaced by another.
     *
     * @throws \Throwable
     */
    public static function recredit(int $orderId): void
    {
        self::untilKept(static function () use ($orderId) {
            $row = OrderRows::get($orderId);
            if ($row === null) {
                return MoneySync::sync($orderId);
            }
            if ($row['kind'] === 'renewal' || self::isFinal($row)) {
                return 'same';
            }
            $hashes = array('account_hash' => $row['account_hash'], 'email_hash' => $row['email_hash']);
            $credit = self::decide($orderId, self::at($row['placed_gmt']), $row['visitor'], $hashes, $row);
            if ($credit['ad_touch_id'] === 0 && (int) $row['ad_touch_id'] !== 0 || !self::differs($row, $credit)) {
                return 'same';
            }
            if (!OrderRows::change($orderId, $credit, $row)) {
                return null;
            }
            do_action('prosper202_oa_order_credited', $orderId, array_merge($row, $credit));
            return 'changed';
        });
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
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $column is one of two names, the rest fixed SQL.
        $rows = Store::rows($wpdb->prepare("SELECT o.order_id, " . OrderRows::placedSql('o') . " AS placed FROM %i o WHERE o.$column = %s AND o.kind = 'order' AND " . OrderRows::placedSql('o') . ' >= %s ORDER BY placed DESC, o.order_id DESC LIMIT %d', Schema::table('orders'), $hash, $since, $limit));
        foreach ($rows as $row) {
            self::recredit((int) $row['order_id']);
        }
        return count($rows);
    }

    /**
     * Drops the row of an order that is no longer in the store. When the order began subscriptions, the oldest
     * renewal of each takes its place, its ad and the time it was placed, so the renewals that go on being paid
     * keep their source.
     *
     * @param array<string, string>|null $row when it was read before
     * @throws \Throwable
     */
    public static function remove(int $orderId, ?array $row = null): bool
    {
        global $wpdb;
        $row = $row ?? OrderRows::get($orderId);
        if ($row === null) {
            return false;
        }
        $table = Schema::table('orders');
        $renewals = Store::rows($wpdb->prepare('SELECT order_id FROM %i WHERE root_order_id = %d AND order_id <> %d ORDER BY created_gmt, order_id', $table, $orderId, $orderId));
        $roots = Renewals::heirs(array_map('intval', array_column($renewals, 'order_id')));
        foreach (array_unique($roots) as $root) {
            if (isset($roots[$root])) {
                // After an erased first order the heir has what was handed to it.
                OrderRows::save($root, array('root_order_id' => $root, 'kind' => 'order', 'woo_source' => $row['woo_source'], 'placed_gmt' => $row['placed_gmt'])
                    + ($row['evidence'] === self::ERASED ? self::handed(OrderRows::get($root)) : array()) + array_intersect_key($row, self::NO_CREDIT));
            }
            foreach (array_chunk(array_diff(array_keys($roots, $root, true), array($root)), 500) as $some) {
                $marks = implode(', ', array_fill(0, count($some), '%d'));
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $marks is only %d.
                if ($wpdb->query($wpdb->prepare("UPDATE %i SET root_order_id = %d WHERE order_id IN ($marks)", array_merge(array($table, $root), $some))) === false) {
                    throw DatabaseError::after('moving a subscription\'s renewals to its oldest order');
                }
            }
            if (isset($roots[$root])) {
                do_action('prosper202_oa_order_credited', $root, OrderRows::get($root));
            }
        }
        SharedBrowser::stamp(SharedBrowser::losing($row['visitor'], array($row['account_hash'], $row['email_hash']), $orderId), $row['account_hash'] ?: $row['email_hash']);
        // By its date too: another request may have removed it by now, and put a new order's there.
        $removed = $wpdb->delete($table, array('order_id' => $orderId, 'created_gmt' => $row['created_gmt']), array('%d', '%s'));
        if ($removed === false) {
            throw DatabaseError::after('removing a deleted order\'s row');
        }
        if ($removed === 0) {
            return false;
        }
        do_action('prosper202_oa_order_money', $orderId, $row, array('status' => 'deleted', 'counted' => 0, 'net' => 0) + $row);
        return true;
    }

    /** @return string what this browser said about being remembered: 'yes', 'no', or '' when that is not known */
    private static function answer(): string
    {
        return Consent::state() === 'refused' ? 'no' : (Consent::allowed() ? 'yes' : '');
    }

    /**
     * Stores a click this browser still holds, and links the browser to the customer when it placed the order.
     *
     * @param string $placedBy the browser that placed the order, '' when none did yet
     * @param bool   $places   whether this browser is placing it now, not paying for one that exists
     * @return string the order's browser
     */
    private static function useBrowser(\WC_Order $order, string $placedBy, bool $places): string
    {
        $browser = Visitor::current();
        $pending = Visitor::pending();
        if ($pending !== null) {
            $browser = Visitor::ensure();
            Touches::store($browser, $pending['touch'], min((int) $pending['at'], time()));
        }
        if (!$places) {
            return $placedBy !== '' ? $placedBy : $browser;
        }
        if (Visitor::isBeingAsked()) {
            // Its click was kept before there was a banner. Nothing new is, until that has its answer.
            return $browser !== '' ? $browser : $placedBy;
        }
        // Also one without a click: people who bought before are shown ads again, and may buy on another device.
        $browser = Visit::buyer();
        $hashes = self::hashes($order);
        if (!Visit::isStaff()) {
            // Orders they make for customers can carry their account too.
            Identities::link(Identities::ACCOUNT, $hashes['account_hash'], $browser);
        }
        Identities::link(Identities::EMAIL, $hashes['email_hash'], $browser);
        return $browser !== '' ? $browser : $placedBy;
    }

    /**
     * @param array{account_hash: string, email_hash: string} $hashes
     * @param array<string, string>|null $row   the order's row when it was decided before
     * @param \WC_Order|null             $order when given, an ad click in WooCommerce's own record of the visit may fill a gap
     * @return array<string, int|string> credit columns
     */
    private static function decide(int $orderId, int $placed, string $visitor, array $hashes, ?array $row, ?\WC_Order $order = null): array
    {
        $holders = self::holders($orderId, $visitor, $hashes, ($row['evidence'] ?? '') === 'woocommerce');
        $touches = array_column(self::arrivals($holders, $placed, $orderId, $hashes), null, 'touch_id');
        $kept = $row !== null ? self::kept($row, $hashes, $placed, in_array('2', array_column($touches, 'is_ad'), true)) : array();
        $had = ($touches + $kept)[$row['ad_touch_id'] ?? 0] ?? null;
        // An email fills a gap and takes no ad's place, unless that was found by an email which the order no longer has.
        if ($had !== null && (int) $had['is_ad'] === 2 && (isset($holders[$had['visitor']]) || $row['email_hash'] === $hashes['email_hash'])) {
            $credited = self::creditsOf($row);
            $touches = array_filter($touches, static function ($touch) use ($holders, $credited) {
                return $holders[$touch['visitor']] !== Identities::EMAIL || in_array((int) $touch['touch_id'], $credited, true);
            });
        }
        $touches = $kept + $touches;
        // All are inside the window, or stay in spite of it.
        $days = intdiv($placed, 86400) + 1;
        $picked = Credit::pick($touches, $placed, $days);
        if ($order !== null && (int) ($touches[$picked['ad_touch_id']]['is_ad'] ?? 0) < 2) {
            $entry = WooRecord::touch($order, $placed, self::window());
            if ($entry !== null && ($picked['ad_touch_id'] === 0 || (int) $entry['is_ad'] === 2)) {
                $touches[$entry['touch_id']] = $entry;
                $holders[$entry['visitor']] = 'woocommerce';
                $picked = Credit::pick($touches, $placed, $days);
            }
        }
        $winner = $picked['ad_touch_id'] ?: $picked['last_touch_id'];
        $why = in_array($row['evidence'] ?? '', self::NO_AD, true) ? $row['evidence'] : 'none';
        return array('visitor' => $visitor, 'evidence' => $winner ? $holders[$touches[$winner]['visitor']] ?? $row['evidence'] : $why) + $hashes + $picked;
    }

    /**
     * The clicks an order is counted for stay in the running when it is decided again, whatever the days are by now, and
     * also once its account is deleted: it may get a better ad, and never end with less. When it names another account
     * or address, it may have been given to somebody else, in one step or in several. Then only those stay that do not
     * depend on who that was: of the browser that placed it, what one that is the new customer's too would lend, or nobody's.
     * A guest's order that goes into the account of its address is no other customer's, but what somebody else was first
     * after since then stays only when there is no other ad.
     *
     * @return array<int, array<string, string>> by number
     */
    private static function kept(array $row, array $hashes, int $placed, bool $hasOther): array
    {
        $isTheSame = $row['email_hash'] === $hashes['email_hash'];
        if ($isTheSame && $row['account_hash'] !== $hashes['account_hash']) {
            $guests = self::guestsAccount((int) $row['order_id']);
            $isTheSame = $row['account_hash'] === '' ? $hashes['account_hash'] === $guests && !$hasOther : $hashes['account_hash'] === '' && in_array($guests, array('', $row['account_hash']), true);
        }
        $own = array($row['visitor'], WooRecord::visitor((int) $row['order_id']));
        $theirs = array_merge(array(''), $hashes, SharedBrowser::stampsOf($hashes));
        $kept = array();
        foreach (Touches::many(self::creditsOf($row)) as $id => $touch) {
            $stays = $isTheSame || Touches::isCut($touch) || in_array($touch['visitor'], $own, true)
                || in_array($touch['account_hash'], $theirs, true) && Identities::isLinked($touch['visitor'], $hashes) && SharedBrowser::lent(array($touch), array(), $hashes);
            if (!$stays || !Touches::isBefore($touch, $placed)) {
                continue;
            }
            $kept[$id] = $touch;
        }
        // Of one that is known by its day alone: its last click and its ad may have been the last of that day, the ad before
        // that last one, and a click that is only its first was before both.
        $latest = gmdate('Y-m-d H:i:s', $placed);
        foreach (array('last_touch_id' => '23:59:59', 'ad_touch_id' => '23:59:59', 'first_touch_id' => '00:00:00') as $which => $time) {
            $id = (int) $row[$which];
            if (isset($kept[$id])) {
                $kept[$id]['touched_gmt'] = Touches::isDayOnly($kept[$id]) ? min(substr($kept[$id]['touched_gmt'], 0, 11) . $time, $latest) : $kept[$id]['touched_gmt'];
                $latest = $kept[$id]['touched_gmt'];
            }
        }
        return $kept;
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

    /**
     * What those browsers arrived by inside the window before an order was placed, newest first. A browser that did
     * not place it counts only with what was stored by then: what it says later about its past may be made up. And not
     * with what came while somebody else was signed in on it, or before somebody else was the next to order there, as on
     * a computer a family shares.
     *
     * @param array<string, string>                            $holders as holders() gives them
     * @param array{account_hash: string, email_hash: string} $hashes  the order's
     * @return array<int, array<string, string>>
     */
    public static function arrivals(array $holders, int $placed, int $orderId, array $hashes): array
    {
        global $wpdb;
        $account = $hashes['account_hash'];
        if (!$holders) {
            return array();
        }
        $own = array_map('strval', array_keys(array_diff($holders, array(Identities::ACCOUNT, Identities::EMAIL))) ?: array(''));
        $all = array_map('strval', array_keys($holders));
        if ($account === '' && array_diff($all, $own)) {
            $account = self::guestsAccount($orderId);
        }
        $marks = static function ($list) {
            return implode(', ', array_fill(0, count($list), '%s'));
        };
        $before = gmdate('Y-m-d H:i:s', $placed);
        // What a deleted account came by has its address instead.
        $theirs = array('', $account, $hashes['email_hash']);
        $theirs = array_merge($theirs, SharedBrowser::stampsOf($theirs));
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- the marks are only %s, one for each value.
        $touches = Store::rows($wpdb->prepare(
            'SELECT * FROM %i WHERE visitor IN (' . $marks($all) . ') AND touched_gmt >= %s AND touched_gmt <= %s'
            . ' AND (stored_gmt <= %s AND account_hash IN (' . $marks($theirs) . ') OR visitor IN (' . $marks($own) . ')) ORDER BY touched_gmt DESC, touch_id DESC LIMIT %d',
            array_merge(array(Schema::table('touches')), $all, array(gmdate('Y-m-d H:i:s', $placed - self::window() * 86400), $before, $before), $theirs, $own, array(self::MOST_TOUCHES))
        ));
        // phpcs:enable
        return array_values(SharedBrowser::lent($touches, $own, array($account, $hashes['email_hash'])));
    }

    /** A guest's order is that account's whose address it carries: many customers only sign in on one of their devices. */
    private static function guestsAccount(int $orderId): string
    {
        $order = wc_get_order($orderId);
        return $order instanceof \WC_Order ? Identities::accountOf((string) $order->get_billing_email()) : '';
    }

    /**
     * A renewal's credit is its first order's, which has to have a row for it to be found on. When that one is erased,
     * the renewals that still name their buyer hold what leads to the click: see PersonalData::forgetOrder().
     *
     * @return array<string, int|string>
     * @throws \Throwable
     */
    private static function onRoot(int $rootId, int $id, ?array $row): array
    {
        global $wpdb;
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
        $handed = array();
        if (($root['evidence'] ?? '') === self::ERASED) {
            $handed = $row !== null && $row['kind'] === 'renewal' ? self::handed($row) : self::handed(Store::rows($wpdb->prepare(
                "SELECT account_hash, email_hash, evidence FROM %i WHERE root_order_id = %d AND order_id NOT IN (%d, %d) AND (account_hash <> '' OR email_hash <> '') ORDER BY order_id DESC LIMIT 1",
                Schema::table('orders'),
                $rootId,
                $rootId,
                $id
            ))[0] ?? null);
        }
        return $handed + self::NO_CREDIT + (empty($root['gpc']) ? array() : array('gpc' => 1));
    }

    /** @return array<string, string> what a renewal holds in the place of its erased first order; of one that is erased itself, that it is */
    private static function handed(?array $row): array
    {
        $holds = $row !== null && ($row['account_hash'] . $row['email_hash'] !== '' || $row['evidence'] === self::ERASED);
        return $holds ? array_intersect_key($row, array('account_hash' => '', 'email_hash' => '', 'evidence' => '')) : array();
    }

    /** @return string|null 'placed', 'changed' or 'same'; null when nothing was stored because the row is not as it was read and that matters */
    private static function store(\WC_Order $order, ?array $row, array $values, bool $matters = false): ?string
    {
        $id = $order->get_id();
        $read = gmdate('Y-m-d H:i:s');
        $money = OrderMoney::of($order);
        $source = $values['kind'] === 'renewal' ? '' : WooRecord::source($order);
        if (($values['evidence'] ?? $row['evidence'] ?? '') === self::ERASED) {
            $source = PersonalData::withoutPerson($source);
        }
        $values += $money + array('woo_source' => $source, 'created_gmt' => self::createdGmt($order, $row));
        if ($row === null ? Schema::has('orders', 'order_key') : isset($row['order_key'])) {
            $values['order_key'] = self::keyOf((string) $order->get_order_key('edit'));
        }
        if ($row !== null && !self::differs($row, $values)) {
            return 'same';
        }
        // Another request may store the row meanwhile, and know the buyer's browser where this one does not.
        $ifNew = $row === null && $values['visitor'] === '' && $values['evidence'] !== self::NO_CONSENT ? array_intersect_key($values, self::NO_CREDIT + array('placed_gmt' => '')) : array();
        $values = array_diff_key($values, $ifNew) + array('synced_gmt' => $read);
        if ($row === null || !$matters) {
            OrderRows::save($id, $values, $ifNew);
        } elseif (!OrderRows::change($id, $values, $row)) {
            return null;
        }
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

    private static function at(string $gmt): int
    {
        return (int) strtotime($gmt . ' UTC');
    }

    /** WooCommerce's date. An order can be without one; it then keeps the moment it was first read. */
    private static function createdGmt(\WC_Order $order, ?array $row): string
    {
        $created = $order->get_date_created();
        return $created ? gmdate('Y-m-d H:i:s', $created->getTimestamp()) : ($row['created_gmt'] ?? gmdate('Y-m-d H:i:s'));
    }

    /** When an order counts as placed: as the checkout noted it, or its date, also after that was changed by hand. */
    private static function placedGmt(\WC_Order $order, ?array $row): string
    {
        $follows = $row === null || $row['placed_gmt'] === $row['created_gmt'] && !in_array($order->get_created_via(), self::CHECKOUTS, true);
        return $follows ? self::createdGmt($order, $row) : $row['placed_gmt'];
    }

    /** @return array{account_hash: string, email_hash: string} */
    private static function hashes(\WC_Order $order): array
    {
        return self::hashesOf((int) $order->get_customer_id(), (string) $order->get_billing_email());
    }

    /** @return array{account_hash: string, email_hash: string} */
    public static function hashesOf(int $customer, string $email): array
    {
        $gone = Store::isNobodys($email);
        return array(
            'account_hash' => $gone ? '' : Identities::hash(Identities::ACCOUNT, $customer),
            'email_hash' => $gone ? '' : Identities::hash(Identities::EMAIL, $email),
        );
    }

    /** Staff who place or pay an order for a customer do it in their own browser, which is not the buyer's. */
    private static function staffForAnother(\WC_Order $order): bool
    {
        $email = strtolower(trim((string) $order->get_billing_email()));
        return Visit::isStaff() && ($email === '' || $email !== strtolower((string) wp_get_current_user()->user_email));
    }

    /**
     * Whether an order that no checkout hook announced was still made in its buyer's own browser, as express buttons,
     * one-click upsells and some checkout plugins do. Background work can run on a borrowed cookie, so it is ruled out.
     */
    private static function isBuyersRequest(\WC_Order $order): bool
    {
        if (empty($_COOKIE) || wp_doing_cron() || (defined('WP_CLI') && WP_CLI) || did_action('action_scheduler_before_execute')) {
            return false;
        }
        // Many plugins begin their background work by a request to the store itself, with the cookies of whoever is there.
        if (stripos(Visit::userAgent(), 'WordPress/') === 0) {
            return false;
        }
        $isCheckout = !(defined('REST_REQUEST') && REST_REQUEST) || method_exists(WC(), 'is_store_api_request') && WC()->is_store_api_request();
        // In wp-admin and through a payment plugin's own address, only whoever makes the order can be its buyer.
        if ((is_admin() && !wp_doing_ajax() || !$isCheckout) && (!isset(self::$made[$order->get_id()]) || self::isStaffByCookie())) {
            return false;
        }
        $created = $order->get_date_created();
        return $created && $created->getTimestamp() > time() - 3600 && !self::staffForAnother($order);
    }

    /** WordPress signs out a request to its REST API that lacks its token, but not the browser that sent it. */
    private static function isStaffByCookie(): bool
    {
        $user = is_user_logged_in() ? false : get_userdata((int) wp_validate_logged_in_cookie(false));
        return Visit::isStaff() || $user && Visit::runsTheStore($user);
    }

    /**
     * Whether this request made the order, but another one stored its row first and could not know the buyer's browser:
     * the payment service's notice often comes before the shopper's own request is over.
     */
    private static function isMadeByThisBrowser(\WC_Order $order, array $row): bool
    {
        if (!isset(self::$made[$order->get_id()]) || $row['visitor'] !== '' || $row['kind'] === 'renewal' || self::isFinal($row) || !self::isBuyersRequest($order)) {
            return false;
        }
        $answer = self::answer();
        return $answer === 'no' || $answer === 'yes' && (Visitor::current() !== '' || Visitor::packet() !== null);
    }
}
