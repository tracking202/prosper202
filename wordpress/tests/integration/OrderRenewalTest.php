<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Background;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Orders\Recorder;
use Prosper202\OrderAttribution\Orders\Renewals;
use Prosper202\OrderAttribution\Orders\Store;
use Prosper202\OrderAttribution\Touches;

require_once __DIR__ . '/OrderHelpers.php';

/** Renewals by what each subscription plugin stores. The plugins themselves are run in tests/e2e/orders-renewals.js. */
final class OrderRenewalTest extends TestCase
{
    use OrderHelpers;

    /** @return array{0: WC_Order, 1: int} an order from an ad, and the ad */
    private function first(array $more = array()): array
    {
        $visitor = $this->visitor();
        $ad = $this->touch($visitor, ($more['at'] ?? time()) - 3600);
        $this->browser($visitor);
        $order = $this->order($this->email(), $more);
        Recorder::place($order, true);
        $_COOKIE = array();
        return array($order, $ad);
    }

    private function relation($order): array
    {
        $row = $this->row($order);
        return array($row['kind'], (int) $row['root_order_id'], (int) $row['ad_touch_id'], $row['evidence']);
    }

    /** What the reports and the export read: the ad on the order this one belongs to. */
    private function adOf($order): int
    {
        return (int) OrderRows::get((int) $this->row($order)['root_order_id'])['ad_touch_id'];
    }

    /** @dataProvider plugins */
    public function testARenewalSharesTheAdOfTheOrderThatBeganItsSubscription(string $plugin): void
    {
        list($first, $ad) = $this->first();
        $meta = $this->renewalMeta($plugin, $first->get_id());
        // Plugins copy the first order's notes, WooCommerce's own source among them.
        $copied = array('_wc_order_attribution_source_type' => 'utm', '_wc_order_attribution_utm_source' => 'google', '_wc_order_attribution_session_entry' => home_url('/?gclid=Copied_1'), '_wc_order_attribution_session_start_time' => gmdate('Y-m-d H:i:s'));
        $renewal = $this->order($first->get_billing_email(), array('meta' => $meta + $copied));
        $this->assertSame(array('renewal', $first->get_id(), 0, 'none'), $this->relation($renewal));
        $this->assertSame($ad, $this->adOf($renewal));
        $this->assertSame('', $this->row($renewal)['woo_source']);
    }

    public function plugins(): array
    {
        return array('WooCommerce Subscriptions' => array('wcs'), 'Subscriptions for WooCommerce' => array('wps'), 'YITH' => array('yith'));
    }

    private function renewalMeta(string $plugin, int $first, int $subscription = 0): array
    {
        if ($plugin === 'wcs') {
            return array('_subscription_renewal' => (string) ($subscription ?: $this->subscription($first)));
        }
        if ($plugin === 'wps') {
            $subscription = $subscription ?: $this->subscription($first, 'wps_subscriptions');
            return array('wps_sfw_renewal_order' => 'yes', 'wps_sfw_subscription' => (string) $subscription, 'wps_sfw_parent_order_id' => (string) $first);
        }
        if (!$subscription) {
            $subscription = wp_insert_post(array('post_type' => 'ywsbs_subscription', 'post_status' => 'publish', 'post_title' => 's'));
            update_post_meta($subscription, 'order_id', $first);
        }
        return array('is_a_renew' => 'yes', 'subscriptions' => array($subscription));
    }

    /** Each is forgotten alone: the ad's campaign and day stay for both. */
    public function testARenewalMadeAnonymousTakesNothingFromTheFirstOrder(): void
    {
        $this->on('doing_it_wrong_trigger_error', '__return_false');
        list($first, $ad) = $this->first();
        $renewal = $this->order($first->get_billing_email(), array('meta' => $this->renewalMeta('wcs', $first->get_id())));
        $this->assertSame('none', $this->row($renewal)['evidence']);
        $before = array(Touches::get($ad), $this->row($first));
        WC_Privacy_Erasers::remove_order_personal_data(wc_get_order($renewal->get_id()));
        $this->assertSame(array('renewal', $first->get_id(), 0, 'erased'), $this->relation($renewal));
        $this->assertSame($before, array(Touches::get($ad), $this->row($first)));

        $next = $this->order($first->get_billing_email(), array('meta' => $this->renewalMeta('wcs', $first->get_id())));
        $this->row($next);
        WC_Privacy_Erasers::remove_order_personal_data(wc_get_order($first->get_id()));
        $this->assertSame(array('order', $first->get_id(), $ad, 'erased'), $this->relation($first));
        $this->assertSame(array('', $before[0]['campaign']), array(Touches::get($ad)['click_id'], Touches::get($ad)['campaign']));
        $this->assertSame(array($ad, 'none'), array($this->adOf($next), $this->row($next)['evidence']));
    }

    public function testARenewalPaidByTheCustomerFromAnotherAdStillSharesTheFirst(): void
    {
        list($first, $ad) = $this->first();
        $visitor = $this->visitor();
        $this->touch($visitor, time() - 30);
        $renewal = $this->order($first->get_billing_email(), array('meta' => $this->renewalMeta('wcs', $first->get_id())));
        $this->browser($visitor);
        do_action('woocommerce_before_pay_action', $renewal);
        do_action('woocommerce_checkout_order_processed', $renewal->get_id(), array(), $renewal);
        $this->assertSame(array('renewal', $first->get_id(), 0, 'none'), $this->relation($renewal));
        $this->assertSame($ad, $this->adOf($renewal));
    }

    public function testTheFirstOrderIsReadWhenItsRenewalIsMetFirst(): void
    {
        $first = $this->order($this->email());
        $renewal = $this->order($this->email(), array('meta' => $this->renewalMeta('wcs', $first->get_id())));
        Recorder::place($renewal, false);
        $this->assertNotNull(OrderRows::get($first->get_id()));
        $this->assertSame('renewal', $this->row($renewal)['kind']);
    }

    public function testAResubscribeIsANewOrderAndItsRenewalsFollowIt(): void
    {
        list($first) = $this->first();
        $old = $this->subscription($first->get_id());
        list($again, $ad) = $this->first(array('meta' => array('_subscription_resubscribe' => (string) $old)));
        $this->assertSame(array('order', $again->get_id(), $ad, 'browser'), $this->relation($again));
        $renewal = $this->order($this->email(), array('meta' => $this->renewalMeta('wcs', $again->get_id())));
        $this->assertSame(array('renewal', $again->get_id()), array_slice($this->relation($renewal), 0, 2));

        list($switch, $ad) = $this->first(array('meta' => array('_subscription_switch' => (string) $old)));
        $this->assertSame(array('order', $switch->get_id(), $ad, 'browser'), $this->relation($switch));
    }

    /** @dataProvider severalSubscriptions */
    public function testOneOrderRenewingSeveralSubscriptionsFollowsTheEarliestOfTheirFirstOrders(string $plugin, bool $listedFirst, int $later): void
    {
        $at = time() - 90 * 86400;
        list($b) = $this->first(array('at' => $at + $later));
        list($a) = $this->first(array('at' => $at));
        $want = $later ? $a : $b;
        $metas = array($this->renewalMeta($plugin, $a->get_id()), $this->renewalMeta($plugin, $b->get_id()));
        $renewal = $this->order($this->email());
        foreach ($listedFirst ? $metas : array_reverse($metas) as $meta) {
            $renewal->add_meta_data('_subscription_renewal', $meta['_subscription_renewal'] ?? '');
            $renewal->update_meta_data('is_a_renew', $meta['is_a_renew'] ?? '');
            $renewal->update_meta_data('subscriptions', array_merge((array) $renewal->get_meta('subscriptions') ?: array(), $meta['subscriptions'] ?? array()));
        }
        $renewal->save();
        $this->assertSame(array('renewal', $want->get_id()), array_slice($this->relation($renewal), 0, 2));
    }

    public function severalSubscriptions(): array
    {
        return array(
            'the earliest listed first' => array('wcs', true, 86400),
            'the earliest listed last' => array('wcs', false, 86400),
            'made in the same second' => array('wcs', true, 0),
            'YITH, the earliest listed first' => array('yith', true, 86400),
            'YITH, the earliest listed last' => array('yith', false, 86400),
        );
    }

    public function testAnOrderThatAlsoRenewsALivingOrdersSubscriptionGoesToThatOne(): void
    {
        list($gone) = $this->first(array('at' => time() - 90 * 86400));
        list($stays, $ad) = $this->first(array('at' => time() - 60 * 86400));
        $ofGone = $this->renewalMeta('wcs', $gone->get_id());
        $both = $this->order($this->email(), array('meta' => $ofGone, 'at' => time() - 30 * 86400));
        $both->add_meta_data('_subscription_renewal', $this->renewalMeta('wcs', $stays->get_id())['_subscription_renewal']);
        $both->save();
        $next = $this->order($this->email(), array('meta' => $ofGone));
        $this->assertSame(array($gone->get_id(), $gone->get_id()), array($this->relation($both)[1], $this->relation($next)[1]));
        $gone->delete(true);
        foreach (array('at once', 'read anew') as $when) {
            $this->assertSame(array('renewal', $stays->get_id()), array_slice($this->relation($both), 0, 2), $when);
            $this->assertSame(array('renewal', $stays->get_id()), array_slice($this->relation($next), 0, 2), $when);
            $this->assertSame($ad, $this->adOf($next));
            Background::run(30, true, true);
        }
    }

    public function testAChainOfFirstOrdersIsFollowedToItsBeginning(): void
    {
        list($first, $ad) = $this->first();
        $early = $this->order($this->email(), array('meta' => $this->renewalMeta('wcs', $first->get_id())));
        $later = $this->order($this->email(), array('meta' => $this->renewalMeta('wcs', $early->get_id())));
        $this->assertSame(array('renewal', $first->get_id()), array_slice($this->relation($later), 0, 2));
        $this->assertSame($ad, $this->adOf($later));
    }

    public function testOrdersThatNameEachOtherDoNotLoop(): void
    {
        $a = $this->order($this->email());
        $b = $this->order($this->email(), array('meta' => $this->renewalMeta('wcs', $a->get_id())));
        $a->update_meta_data('_subscription_renewal', (string) $this->subscription($b->get_id()));
        $a->save();
        $kinds = array(Renewals::describe($a), Renewals::describe($b));
        $this->assertContains($kinds[0]['root_order_id'], array($a->get_id(), $b->get_id()));
        $this->assertNotNull($this->row($a));
        $this->assertNotNull($this->row($b));
    }

    public function testASubscriptionWithNoFirstOrderBeginsWithItsOldestOrder(): void
    {
        foreach (array('wcs', 'wps') as $plugin) {
            $subscription = $this->subscription(0, $plugin === 'wcs' ? 'shop_subscription' : 'wps_subscriptions');
            $meta = $this->renewalMeta($plugin, 0, $subscription);
            if ($plugin === 'wps') {
                $meta['wps_sfw_parent_order_id'] = 'manual';
            }
            $one = $this->order($this->email(), array('meta' => $meta, 'at' => time() - 200));
            $two = $this->order($this->email(), array('meta' => $meta, 'at' => time() - 100));
            $this->assertSame(array('order', $one->get_id()), array_slice($this->relation($one), 0, 2), $plugin);
            $this->assertSame(array('renewal', $one->get_id()), array_slice($this->relation($two), 0, 2), $plugin);
        }
    }

    public function testWhenTheFirstOrderIsDeletedItsOldestRenewalTakesItsPlaceAndItsAd(): void
    {
        list($first, $ad) = $this->first();
        $subscription = $this->subscription($first->get_id());
        $meta = $this->renewalMeta('wcs', $first->get_id(), $subscription);
        $one = $this->order($this->email(), array('meta' => $meta, 'at' => time() - 200));
        $two = $this->order($this->email(), array('meta' => $meta, 'at' => time() - 100));
        $this->assertSame('renewal', $this->row($one)['kind']);
        $this->assertSame('renewal', $this->row($two)['kind']);
        $first->delete(true);
        $this->assertNull($this->row($first->get_id() ?: 0));
        $this->assertSame(array('order', $one->get_id(), $ad, 'browser'), $this->relation($one));
        $this->assertSame(array('renewal', $one->get_id()), array_slice($this->relation($two), 0, 2));
        Background::run(30, true, true);
        Recorder::recredit($one->get_id());
        $this->assertSame(array('order', $one->get_id(), $ad, 'browser'), $this->relation($one));
        $this->assertSame($ad, $this->adOf($two));
    }

    /** @dataProvider plugins */
    public function testEachSubscriptionTheDeletedOrderBeganHasAnHeirOfItsOwn(string $plugin): void
    {
        list($first, $ad) = $this->first();
        $type = $plugin === 'wps' ? 'wps_subscriptions' : 'shop_subscription';
        $meta = array();
        foreach (array('a', 'b') as $name) {
            $subscription = $plugin === 'yith' ? 0 : $this->subscription($first->get_id(), $type);
            $meta[$name] = $this->renewalMeta($plugin, $first->get_id(), $subscription);
        }
        $orders = array();
        foreach (array('a1' => 'a', 'b1' => 'b', 'both' => 'a', 'a2' => 'a', 'b2' => 'b') as $name => $of) {
            $order = $this->order($this->email(), array('meta' => $meta[$of], 'at' => time() - 1000 + 100 * count($orders)));
            if ($name === 'both' && $plugin === 'wcs') {
                $order->add_meta_data('_subscription_renewal', (string) $meta['b']['_subscription_renewal']);
                $order->save();
            }
            $this->assertSame(array('renewal', $first->get_id()), array_slice($this->relation($order), 0, 2));
            $orders[$name] = $order;
        }
        $placed = $this->row($first)['placed_gmt'];
        $this->events = array();
        $first->delete(true);
        $want = array('a1' => 'a1', 'b1' => 'b1', 'both' => 'a1', 'a2' => 'a1', 'b2' => 'b1');
        $check = function (string $when) use ($want, $orders, $ad, $placed) {
            foreach ($want as $name => $heir) {
                $row = $this->row($orders[$name]);
                $this->assertSame(array($name === $heir ? 'order' : 'renewal', $orders[$heir]->get_id()), array($row['kind'], (int) $row['root_order_id']), "$name $when");
                $this->assertSame($ad, $this->adOf($orders[$name]), "$name $when");
                if ($name === $heir) {
                    $this->assertSame($placed, $row['placed_gmt']);
                }
            }
        };
        $check('once it is deleted');
        foreach (array('a1', 'b1') as $heir) {
            $this->assertCount(1, $this->seen('credited', $orders[$heir]->get_id()));
        }
        Background::run(30, true, true);
        $check('after everything was read again');
    }

    public function testAnHeirIsDecidedAsOfWhenTheSubscriptionBegan(): void
    {
        $visitor = $this->visitor();
        $this->browser($visitor);
        $ad = $this->seenAt($visitor, time() - 61 * 86400);
        $first = $this->order($this->email(), array('at' => time() - 60 * 86400));
        Recorder::place($first, true);
        $meta = $this->renewalMeta('wcs', $first->get_id(), $this->subscription($first->get_id()));
        $renewals = array($this->order($first->get_billing_email(), array('meta' => $meta, 'at' => time() - 30 * 86400)), $this->order($first->get_billing_email(), array('meta' => $meta, 'at' => time() - 86400)));
        $this->seenAt($visitor, time() - 40 * 86400);
        foreach ($renewals as $renewal) {
            $this->assertSame($ad, $this->adOf($renewal));
        }
        $first->delete(true);
        $this->row($renewals[0]);
        Recorder::recredit($renewals[0]->get_id());
        $renewals[0]->set_billing_email($this->email());
        $renewals[0]->save();
        $row = $this->row($renewals[0]);
        $this->assertSame(array('order', (string) $ad, gmdate('Y-m-d', time() - 60 * 86400)), array($row['kind'], $row['ad_touch_id'], substr($row['placed_gmt'], 0, 10)));
        $this->assertSame(gmdate('Y-m-d', time() - 30 * 86400), substr($row['created_gmt'], 0, 10));
        $this->assertSame($ad, $this->adOf($renewals[1]));
    }

    public function testDeletingTheSubscriptionDoesNotCutItsRenewalsOff(): void
    {
        global $wpdb;
        list($first, $ad) = $this->first();
        $subscription = $this->subscription($first->get_id());
        $renewal = $this->order($this->email(), array('meta' => $this->renewalMeta('wcs', $first->get_id(), $subscription)));
        $this->assertSame($ad, $this->adOf($renewal));
        $wpdb->delete(Store::usesOrderTables() ? $wpdb->prefix . 'wc_orders' : $wpdb->posts, array(Store::usesOrderTables() ? 'id' : 'ID' => $subscription));
        $renewal->set_status('completed');
        $renewal->save();
        $this->assertSame($ad, $this->adOf($renewal));
        $this->assertSame('renewal', $this->row($renewal)['kind']);
    }

    public function testAnOrderFoundToBeARenewalLaterGivesUpItsOwnAd(): void
    {
        list($first) = $this->first();
        list($order, $ad) = $this->first();
        $this->assertSame($ad, $this->relation($order)[2]);
        $order->update_meta_data('_subscription_renewal', (string) $this->subscription($first->get_id()));
        $order->save();
        $this->assertSame(array('renewal', $first->get_id(), 0, 'none'), $this->relation($order));
    }

    public function testAnotherSubscriptionPluginCanSayWhatItsOrdersRenew(): void
    {
        list($first, $ad) = $this->first();
        $renewal = $this->order($this->email());
        $this->on('prosper202_oa_renewal_of', static function ($of, $order) use ($first, $renewal) {
            return $order->get_id() === $renewal->get_id() ? $first->get_id() : $of;
        }, 2);
        $this->assertSame('renewal', $this->row($renewal)['kind']);
        $this->assertSame($ad, $this->adOf($renewal));
    }
}
