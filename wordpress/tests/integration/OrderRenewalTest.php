<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Background;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Orders\Recorder;
use Prosper202\OrderAttribution\Orders\Renewals;
use Prosper202\OrderAttribution\Orders\Store;

require_once __DIR__ . '/OrderHelpers.php';

/** Renewals by what each subscription plugin stores. The plugins themselves are run in tests/e2e/orders-renewals.js. */
final class OrderRenewalTest extends TestCase
{
    use OrderHelpers;

    /** @return array{0: WC_Order, 1: int} an order from an ad, and the ad */
    private function first(array $more = array()): array
    {
        $visitor = $this->visitor();
        $ad = $this->touch($visitor, time() - 3600);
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

    public function testOneOrderRenewingSeveralSubscriptionsFollowsTheOldest(): void
    {
        list($a, $ad) = $this->first();
        list($b) = $this->first();
        $renewal = $this->order($this->email());
        $renewal->add_meta_data('_subscription_renewal', (string) $this->subscription($b->get_id()));
        $renewal->add_meta_data('_subscription_renewal', (string) $this->subscription($a->get_id()));
        $renewal->save();
        $this->assertSame($a->get_id(), $this->relation($renewal)[1]);
        $this->assertSame($ad, $this->adOf($renewal));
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
