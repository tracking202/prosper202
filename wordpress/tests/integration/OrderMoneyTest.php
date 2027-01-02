<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Background;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Orders\MoneySync;
use Prosper202\OrderAttribution\Orders\Recorder;
use Prosper202\OrderAttribution\Orders\Store;

require_once __DIR__ . '/OrderHelpers.php';

final class OrderMoneyTest extends TestCase
{
    use OrderHelpers;

    /** @return array<int, int> gross, tax, shipping, refunded, net */
    private function money($order): array
    {
        $row = $this->row($order);
        return array((int) $row['gross'], (int) $row['tax'], (int) $row['shipping'], (int) $row['refunded'], (int) $row['net']);
    }

    private function full(string $status = 'processing'): WC_Order
    {
        $order = $this->order($this->email(), array('status' => $status));
        $shipping = new WC_Order_Item_Shipping();
        $shipping->set_props(array('method_title' => 'Flat', 'total' => '5.99', 'taxes' => array('total' => array(1 => '0.494175'))));
        $order->add_item($shipping);
        $order->set_shipping_total('5.99');
        $order->set_cart_tax('1.65');
        $order->set_shipping_tax('0.49');
        $order->set_total('28.13');
        $order->save();
        return $order;
    }

    public function testTheWholeWorthOfAnOrder(): void
    {
        $order = $this->full();
        $this->assertSame(array(2813, 214, 599, 0, 2813), $this->money($order));
        $row = $this->row($order);
        $this->assertSame(array('USD', '2', 'processing', '1'), array($row['currency'], $row['decimals'], $row['status'], $row['counted']));
    }

    public function testEveryStatusCountsButTheFourWooCommerceLeavesOut(): void
    {
        $order = $this->full('pending');
        $this->assertSame(array(2813, 214, 599, 0, 0), $this->money($order));
        foreach (array('processing' => 1, 'failed' => 0, 'on-hold' => 1, 'cancelled' => 0, 'completed' => 1, 'refunded' => 1) as $status => $counted) {
            $order->set_status($status);
            $order->save();
            $row = $this->row($order);
            $this->assertSame(array($status, (string) $counted), array($row['status'], $row['counted']));
        }
    }

    /** A payment service's notice lands while the shopper's own request, which has read the order, is still going. */
    public function testWhatAnotherRequestChangedMeanwhileIsNotWrittenBack(): void
    {
        global $wpdb;
        $order = $this->full('pending');
        $id = $order->get_id();
        $this->assertSame('pending', $this->row($order)['status']);
        wc_get_order($id)->get_meta('_note');
        $tables = Store::usesOrderTables();
        $this->assertSame(1, $tables
            ? $wpdb->update($wpdb->prefix . 'wc_orders', array('status' => 'wc-processing', 'total_amount' => '30.13'), array('id' => $id))
            : $wpdb->update($wpdb->posts, array('post_status' => 'wc-processing'), array('ID' => $id)));
        if (!$tables) {
            $this->assertSame(1, $wpdb->update($wpdb->postmeta, array('meta_value' => '30.13'), array('post_id' => $id, 'meta_key' => '_order_total')));
        }
        $this->assertSame(1, $wpdb->insert($tables ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta, array($tables ? 'order_id' : 'post_id' => $id, 'meta_key' => '_note', 'meta_value' => 'theirs')));
        $this->assertSame('pending', wc_get_order($id)->get_status(), 'this request still holds the old one');
        $this->assertSame('changed', MoneySync::sync($id));
        $row = OrderRows::get($id);
        $this->assertSame(array('processing', '1', '3013', '3013'), array($row['status'], $row['counted'], $row['gross'], $row['net']));
        $this->assertSame('theirs', wc_get_order($id)->get_meta('_note'));
    }

    public function testRefundsComeOffAndComeBack(): void
    {
        $order = $this->full();
        $this->row($order);
        $this->events = array();
        $shipping = current($order->get_items('shipping'));
        $item = current($order->get_items());
        wc_create_refund(array('order_id' => $order->get_id(), 'amount' => '6.48', 'line_items' => array($shipping->get_id() => array('qty' => 0, 'refund_total' => '5.99', 'refund_tax' => array(1 => '0.49')))));
        $this->assertSame(array(2813, 214, 599, 648, 2165), $this->money($order));
        $second = wc_create_refund(array('order_id' => $order->get_id(), 'amount' => '10.00', 'line_items' => array($item->get_id() => array('qty' => 0, 'refund_total' => '10.00'))));
        $this->assertSame(array(2813, 214, 599, 1648, 1165), $this->money($order));
        $events = $this->seen('money', $order->get_id());
        $this->assertCount(2, $events);
        $this->assertSame(array('0', '648'), array($events[0][3]['refunded'], $events[0][2]['refunded']));

        $second->delete(true);
        $this->assertSame(array(2813, 214, 599, 648, 2165), $this->money($order));
        wc_create_refund(array('order_id' => $order->get_id(), 'amount' => '21.65'));
        $this->assertSame(array(2813, 214, 599, 2813, 0), $this->money($order));
        $this->assertSame('refunded', $this->row($order)['status']);
    }

    public function testAnEditedTotalAndCurrencyAreFollowed(): void
    {
        $order = $this->full();
        $this->row($order);
        $order->set_total('40.005');
        $order->set_currency('EUR');
        $order->save();
        $this->assertSame(4001, $this->money($order)[0]);
        $this->assertSame('EUR', $this->row($order)['currency']);
    }

    /** @dataProvider trashes */
    public function testTrashedRestoredAndDeleted(string $by): void
    {
        $order = $this->full();
        $id = $order->get_id();
        $this->row($order);
        if ($by === 'wordpress' && Store::usesOrderTables()) {
            $this->markTestSkipped('WordPress holds the orders only in the posts storage');
        }
        $by === 'wordpress' ? wp_trash_post($id) : $order->delete(false);
        $this->assertSame(array('trash', '0', '0', '2813'), array($this->row($id)['status'], $this->row($id)['counted'], $this->row($id)['net'], $this->row($id)['gross']));
        $by === 'wordpress' ? wp_untrash_post($id) : wc_get_order($id)->untrash();
        $row = $this->row($id);
        $this->assertSame(wc_get_order($id)->get_status(), $row['status']);
        $this->assertNotSame('trash', $row['status']);
        $this->events = array();
        $by === 'wordpress' ? wp_delete_post($id, true) : wc_get_order($id)->delete(true);
        $this->assertNull($this->row($id));
        $this->assertSame(array('deleted', 0), array($this->seen('money', $id)[0][2]['status'], $this->seen('money', $id)[0][2]['net']));
    }

    public function trashes(): array
    {
        return array('through WooCommerce' => array('woocommerce'), 'through the post list' => array('wordpress'));
    }

    /** @dataProvider currencies */
    public function testTheCurrencysOwnDigitsWhateverTheStoreShows(string $currency, int $storeDecimals, string $price, string $refund, array $want): void
    {
        $this->option('woocommerce_price_num_decimals', (string) $storeDecimals);
        $order = $this->order($this->email(), array('currency' => $currency, 'price' => $price, 'status' => 'processing'));
        wc_create_refund(array('order_id' => $order->get_id(), 'amount' => $refund));
        $row = $this->row($order);
        $this->assertSame($want, array((int) $row['decimals'], (int) $row['gross'], (int) $row['refunded'], (int) $row['net']));
        Background::run(20);
        $this->assertSame($row, $this->row($order));
    }

    public function currencies(): array
    {
        return array(
            'yen in a store showing two' => array('JPY', 2, '1990', '490', array(0, 1990, 490, 1500)),
            'dinars in a store showing three' => array('KWD', 3, '1.995', '0.005', array(3, 1995, 5, 1990)),
            'dollars in a store showing none' => array('USD', 0, '20', '3', array(2, 2000, 300, 1700)),
            'dollars in a store showing four' => array('USD', 4, '19.9950', '0.0049', array(2, 2000, 0, 2000)),
        );
    }

    public function testChangesNoHookAnnouncedAreFoundByTheBackgroundRun(): void
    {
        global $wpdb;
        $total = $this->full();
        $status = $this->full();
        $refunded = $this->full();
        $refund = wc_create_refund(array('order_id' => $refunded->get_id(), 'amount' => '5.00'));
        $gone = $this->full();
        foreach (array($total, $status, $refunded, $gone) as $order) {
            $this->row($order);
        }
        $this->assertSame('500', $this->row($refunded)['refunded']);
        if (Store::usesOrderTables()) {
            $orders = $wpdb->prefix . 'wc_orders';
            $wpdb->update($orders, array('total_amount' => '30.00'), array('id' => $total->get_id()));
            $wpdb->update($orders, array('status' => 'wc-cancelled'), array('id' => $status->get_id()));
            $wpdb->delete($orders, array('id' => $refund->get_id()));
            $wpdb->delete($orders, array('id' => $gone->get_id()));
        } else {
            $wpdb->update($wpdb->postmeta, array('meta_value' => '30.00'), array('post_id' => $total->get_id(), 'meta_key' => '_order_total'));
            $wpdb->update($wpdb->posts, array('post_status' => 'wc-cancelled'), array('ID' => $status->get_id()));
            $wpdb->delete($wpdb->posts, array('ID' => $refund->get_id()));
            $wpdb->delete($wpdb->posts, array('ID' => $gone->get_id()));
        }
        wp_cache_flush();
        $done = Background::run(30);
        $this->assertTrue($done['finished']);
        $this->assertGreaterThanOrEqual(3, $done['changed']);
        $this->assertSame('3000', OrderRows::get($total->get_id())['gross']);
        $this->assertSame(array('cancelled', '0'), array(OrderRows::get($status->get_id())['status'], OrderRows::get($status->get_id())['net']));
        $this->assertSame('0', OrderRows::get($refunded->get_id())['refunded']);
        $this->assertNull(OrderRows::get($gone->get_id()));
        $loaded = 0;
        $this->on('woocommerce_order_get_total', static function ($total) use (&$loaded) {
            $loaded++;
            return $total;
        });
        $this->assertSame(array(0, 0, 0), array_values(array_intersect_key(Background::run(30), array('placed' => 1, 'changed' => 1, 'removed' => 1))), 'a second run finds nothing left to do');
        $this->assertSame(0, $loaded, 'and loads no order to find that out');
    }

    /** WooCommerce rounds an order's tax when it is read, and keeps every digit of it stored. */
    public function testTaxStoredWithMoreDigitsIsNotADifference(): void
    {
        $orders = array();
        foreach (array(array(2, '1.6549', '0.4949'), array(2, '0.005', '0.005'), array(0, '1.4', '1.4'), array(4, '1.23456', '0')) as list($decimals, $cart, $shipping)) {
            $this->option('woocommerce_price_num_decimals', (string) $decimals);
            $order = $this->full();
            $order->set_cart_tax($cart);
            $order->set_shipping_tax($shipping);
            $order->save();
            $this->row($order);
            $orders[] = $order->get_id();
            $loaded = array();
            $this->on('woocommerce_order_get_total', $note = static function ($total, $order) use (&$loaded) {
                $loaded[] = $order->get_id();
                return $total;
            }, 2);
            Background::run(30);
            $this->assertNotContains($order->get_id(), $loaded, "$decimals digits");
            remove_filter('woocommerce_order_get_total', $note);
        }
    }

    /** WooCommerce reads a currency or an email that it does not take as another one or as none. Such an order is no news each hour. */
    public function testWhatWooCommerceDoesNotTakeIsNotADifference(): void
    {
        global $wpdb;
        $hpos = Store::usesOrderTables();
        $write = static function (WC_Order $order, string $what, ?string $value) use ($wpdb, $hpos): void {
            list($key, $table, $column) = $what === 'currency' ? array('_order_currency', 'wc_orders', 'currency') : array('_billing_email', 'wc_order_addresses', 'email');
            if ($hpos) {
                self::assertSame(1, $wpdb->update($wpdb->prefix . $table, array($column => $value), $what === 'currency' ? array('id' => $order->get_id()) : array('order_id' => $order->get_id(), 'address_type' => 'billing')));
                return;
            }
            $value === null ? delete_post_meta($order->get_id(), $key) : update_post_meta($order->get_id(), $key, $value);
        };
        foreach (array(array('currency', 'eur'), array('currency', ''), array('currency', null), array('currency', 'ZZZ'), array('email', ' Kay@F7.Example '), array('email', 'KAY@F7.Example'), array('email', 'no address'), array('email', "o'neil@f7.example"), array('email', '')) as list($what, $value)) {
            $order = $this->full();
            $write($order, $what, $value);
            Background::run(30);
            $loaded = array();
            $this->on('woocommerce_order_get_total', $note = static function ($total, $order) use (&$loaded) {
                $loaded[] = $order->get_id();
                return $total;
            }, 2);
            Background::run(30);
            remove_filter('woocommerce_order_get_total', $note);
            $this->assertNotContains($order->get_id(), $loaded, $what . ' ' . wp_json_encode($value));
            $now = Store::fresh($order->get_id());
            $this->assertSame(array($now->get_currency(), Recorder::hashesOf(0, $now->get_billing_email())['email_hash']), array(OrderRows::get($order->get_id())['currency'], OrderRows::get($order->get_id())['email_hash']));
            // A change that it does take is still found.
            $write($order, $what, $what === 'currency' ? 'GBP' : 'kay@new.example');
            $this->assertSame(1, Background::run(30)['changed']);
        }
    }

    public function testSubscriptionsAndRefundsAreNotOrders(): void
    {
        $order = $this->full();
        $subscription = $this->subscription($order->get_id());
        $refund = wc_create_refund(array('order_id' => $order->get_id(), 'amount' => '1.00'));
        MoneySync::noteId($refund->get_id());
        MoneySync::noteId($subscription);
        $this->assertNull($this->row($refund->get_id()));
        $this->assertNull($this->row($subscription));
        Background::run(30);
        $this->assertNull($this->row($refund->get_id()));
        $this->assertNull($this->row($subscription));
    }

    public function testALongImportDoesNotHoldEveryOrderToTheEnd(): void
    {
        $first = $this->order($this->email());
        for ($i = 0; $i <= MoneySync::HOLD; $i++) {
            $last = $this->order($this->email());
        }
        $this->assertNotNull(OrderRows::get($first->get_id()));
        $this->assertNull(OrderRows::get($last->get_id()));
        $this->assertNotNull($this->row($last));
    }
}
