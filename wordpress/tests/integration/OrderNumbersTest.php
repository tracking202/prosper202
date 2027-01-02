<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Background;
use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Orders\Recorder;
use Prosper202\OrderAttribution\Orders\Store;
use Prosper202\OrderAttribution\Report\Orders;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Settings;
use Prosper202\OrderAttribution\Touches;

require_once __DIR__ . '/OrderHelpers.php';

/** A backup from before the install is put back: it lacks the last orders and our options, and our tables stay as they were. */
final class OrderNumbersTest extends TestCase
{
    use OrderHelpers {
        setUp as private helpersUp;
    }

    protected function setUp(): void
    {
        $this->helpersUp();
        $this->option(Settings::SECRET, get_option(Settings::SECRET));
        foreach (array(Background::PLACE => array(), Background::STATUS => array(), Background::LOOKED => time()) as $name => $value) {
            $this->option($name, $value);
        }
    }

    /** An order that Ann's browser placed ten days ago by an ad. */
    private function anns(array $more = array()): WC_Order
    {
        $visitor = $this->visitor();
        $this->seenAt($visitor, time() - 11 * 86400);
        $this->browser($visitor);
        $order = $this->order($this->email(), $more + array('status' => 'completed', 'price' => '50.00'));
        $this->assertSame('browser', $this->checkout($order)['evidence']);
        $this->age($order, time() - 10 * 86400);
        $_COOKIE = array();
        $this->nextRequest();
        return $order;
    }

    /** The orders are not in the store any more, and the next one gets the number of the first of them. */
    private function restore(bool $isSecretGone, WC_Order ...$orders): void
    {
        global $wpdb;
        foreach ($orders as $order) {
            $id = $order->get_id();
            foreach (array('wc_orders' => 'id', 'wc_orders_meta' => 'order_id', 'wc_order_addresses' => 'order_id', 'wc_order_operational_data' => 'order_id', 'woocommerce_order_items' => 'order_id', 'postmeta' => 'post_id', 'posts' => 'ID') as $table => $column) {
                $wpdb->delete($wpdb->prefix . $table, array($column => $id));
            }
        }
        $wpdb->query($wpdb->prepare('ALTER TABLE %i AUTO_INCREMENT = %d', $wpdb->posts, $orders[0]->get_id()));
        if ($isSecretGone) {
            array_map('delete_option', array(Settings::SECRET, Background::PLACE, Background::STATUS, Background::LOOKED));
        }
        wp_cache_flush();
    }

    /** As if the order had come while the plugin was switched off. */
    private function behindOurBack(WC_Order $order, array $row): void
    {
        global $wpdb;
        $this->row($order);
        $wpdb->replace(Schema::table('orders'), $row);
        $this->events = array();
    }

    private static function checkAll(): void
    {
        for ($i = 0; $i < 20 && !Background::run(30)['finished']; $i++) {
            continue;
        }
    }

    /** @dataProvider whoComesAgain */
    public function testAnOrderNumberUsedAgainTakesNothingOfTheOldOrder(bool $isKeyKnown, bool $isSecretGone, string $how): void
    {
        global $wpdb;
        $old = $this->anns();
        if (!$isKeyKnown) {
            $wpdb->update(Schema::table('orders'), array('order_key' => ''), array('order_id' => $old->get_id()));
        }
        $was = $this->row($old);
        $this->restore($isSecretGone, $old);
        $new = $this->order($this->email(), array('status' => $how === 'paid' ? 'pending' : 'processing'));
        $this->assertSame($old->get_id(), $new->get_id(), 'the number is used again');
        $this->behindOurBack($new, $was);
        if ($how === 'checkout') {
            $this->checkout($new);
        } elseif ($how === 'paid') {
            $new->payment_complete();
        } elseif ($how === 'background') {
            $this->assertTrue(Background::overdue(), 'the owner\'s first page starts it');
            self::checkAll();
        } else {
            $new->set_status('completed');
            $new->save();
        }
        $row = $this->row($new);
        $this->assertSame(array('none', '0', '0', '0', '', '2000', '2000'), array($row['evidence'], $row['ad_touch_id'], $row['last_touch_id'], $row['first_touch_id'], $row['visitor'], $row['gross'], $row['net']));
        $this->assertSame(array(md5($new->get_order_key()), gmdate('Y-m-d H:i:s', $new->get_date_created()->getTimestamp())), array($row['order_key'], $row['created_gmt']));
        $this->assertEqualsWithDelta(time(), strtotime($row['placed_gmt'] . ' UTC'), 60);
        $this->assertSame('none', Orders::one($new->get_id())['group']);
        $this->assertNotNull(Touches::get((int) $was['ad_touch_id']), 'the click was true');
        // Pro takes the old sale back, and has a new one.
        $money = array_map(static function ($event) {
            return array($event[3]['net'] ?? null, $event[2]['status'], (int) $event[2]['net']);
        }, $this->seen('money', $new->get_id()));
        $this->assertSame(array(array('5000', 'deleted', 0), array(null, $row['status'], 2000)), array_slice($money, 0, 2));
        $this->events = array();
        self::checkAll();
        $this->assertSame(array(array(), $row), array($this->seen('money', $new->get_id()), $this->row($new)));
    }

    public function whoComesAgain(): array
    {
        $all = array();
        foreach (array('checkout', 'paid', 'background', 'saved') as $how) {
            $all["$how, all of ours is gone but the tables"] = array(true, true, $how);
            $all["$how, a row from before there was a key"] = array(false, true, $how);
            $all["$how, only the orders are gone"] = array(true, false, $how);
        }
        return $all;
    }

    /** The shopper's request and the background come to the old row at once. */
    public function testWhatAnotherRequestPutThereMeanwhileStays(): void
    {
        global $wpdb;
        $table = Schema::table('orders');
        $old = $this->anns();
        $was = $this->row($old);
        $this->restore(true, $old);
        $visitor = $this->visitor();
        $ad = $this->seenAt($visitor, time() - 600);
        $new = $this->order($this->email(), array('status' => 'processing'));
        $this->browser($visitor);
        $placed = $this->checkout($new);
        $this->assertSame((string) $ad, $placed['ad_touch_id']);
        $_COOKIE = array();
        $this->nextRequest();
        $this->behindOurBack($new, $was);
        $isFirst = true;
        $this->on('query', static function ($sql) use (&$isFirst, $wpdb, $table, $placed) {
            if ($isFirst && preg_match("~^DELETE FROM `?$table`?~", $sql)) {
                $isFirst = false;
                $wpdb->replace($table, $placed);
            }
            return $sql;
        });
        self::checkAll();
        $this->assertFalse($isFirst);
        $this->assertSame($placed, $this->row($new));
        $this->assertSame(array(), $this->seen('money', $new->get_id()), 'the other request has told it');
    }

    /**
     * What an owner, an import or another plugin may do to an order that stays the same one.
     *
     * @dataProvider changes
     */
    public function testAnOrderThatWasOnlyChangedKeepsItsAd(bool $isKeyKnown, array $what): void
    {
        global $wpdb;
        $order = $this->anns();
        if (!$isKeyKnown) {
            $wpdb->update(Schema::table('orders'), array('order_key' => ''), array('order_id' => $order->get_id()));
        }
        $was = $this->row($order);
        $this->assertNotSame('0', $was['ad_touch_id']);
        $order = wc_get_order($order->get_id());
        foreach ($what as $name) {
            if ($name === 'date') {
                $order->set_date_created(time() - 9 * 86400);
            } elseif ($name === 'key') {
                $order->set_order_key(wc_generate_order_key());
            } elseif ($name === 'no key') {
                Store::usesOrderTables() ? $wpdb->update($wpdb->prefix . 'wc_order_operational_data', array('order_key' => null), array('order_id' => $order->get_id())) : delete_post_meta($order->get_id(), '_order_key');
                $this->option('woocommerce_custom_orders_table_data_sync_enabled', 'no');
            } else {
                $order->set_billing_email($name === 'customer' ? $this->email() : '');
            }
        }
        if ($what !== array('no key')) {
            $order->save();
        } else {
            wp_cache_flush();
        }
        $this->behindOurBack($order, $was);
        self::checkAll();
        $row = $this->row($order);
        $this->assertSame(array($was['visitor'], $was['ad_touch_id'], 'browser'), array($row['visitor'], $row['ad_touch_id'], $row['evidence']));
        $this->assertSame(Recorder::keyOf((string) wc_get_order($order->get_id())->get_order_key('edit')), $row['order_key']);
        $this->assertNotContains('deleted', array_column(array_column($this->events, 2), 'status'));
    }

    public function changes(): array
    {
        return array(
            'its date' => array(true, array('date')),
            'its key' => array(true, array('key')),
            'its key is gone' => array(true, array('no key')),
            'its date and its customer' => array(true, array('date', 'customer')),
            'its key and its customer' => array(true, array('key', 'customer')),
            'its date, of a row without a key' => array(false, array('date')),
            'its customer, of a row without a key' => array(false, array('customer')),
            'its date and its key, of a row without a key' => array(false, array('date', 'key')),
            'its date, and it names nobody now, of a row without a key' => array(false, array('date', 'nobody')),
        );
    }

    public function testASubscriptionsFirstOrderWhoseNumberIsUsedAgainLeavesNothing(): void
    {
        $first = $this->anns();
        $subscription = $this->subscription($first->get_id());
        $renewal = $this->order($first->get_billing_email(), array('status' => 'completed', 'meta' => array('_subscription_renewal' => $subscription)));
        $this->assertSame((string) $first->get_id(), $this->row($renewal)['root_order_id']);
        $was = $this->row($first);
        $this->restore(true, $first, $renewal, $this->stub($subscription));
        $new = $this->order($this->email(), array('status' => 'processing'));
        $this->assertSame($first->get_id(), $new->get_id());
        $this->behindOurBack($new, $was);
        self::checkAll();
        $this->assertSame(array('none', 'order', '0'), array($this->row($new)['evidence'], $this->row($new)['kind'], $this->row($new)['ad_touch_id']));
        $this->assertNull($this->row($renewal));
    }

    private function stub(int $id): WC_Order
    {
        $order = new WC_Order();
        $order->set_id($id);
        return $order;
    }

    /** @dataProvider others */
    public function testTheRowOfAnOrderGoesWhenItsNumberIsNoOrdersNow(string $what): void
    {
        $paid = $this->order($this->email(), array('status' => 'completed'));
        $this->row($paid);
        $old = $this->anns();
        $was = $this->row($old);
        $this->restore(true, $old);
        $id = $was['order_id'];
        if ($what === 'refund') {
            $this->assertSame((int) $id, wc_create_refund(array('order_id' => $paid->get_id(), 'amount' => '5.00'))->get_id());
        } elseif ($what === 'subscription') {
            $this->assertSame((int) $id, $this->subscription($paid->get_id()));
        }
        $this->behindOurBack($paid, $was);
        self::checkAll();
        $this->assertNull(OrderRows::get((int) $id));
        $this->assertSame('5000', $this->seen('money', (int) $id)[0][3]['net']);
        $this->assertNotNull(Touches::get((int) $was['ad_touch_id']));
    }

    public function others(): array
    {
        return array('a refund' => array('refund'), 'a subscription' => array('subscription'), 'nothing, and it is above all there is' => array('nothing'));
    }

    /** The orders that the backup has are the same ones, and what WooCommerce noted of their visits still says their ad. */
    public function testAnAdFromWooCommercesRecordStaysWhenTheSecretIsNew(): void
    {
        $old = $this->order($this->email(), array('at' => time() - 20 * 86400, 'status' => 'completed', 'meta' => array(
            '_wc_order_attribution_source_type' => 'utm', '_wc_order_attribution_utm_source' => 'google', '_wc_order_attribution_utm_medium' => 'cpc', '_wc_order_attribution_utm_campaign' => 'Before',
            '_wc_order_attribution_session_entry' => home_url('/?utm_source=google&utm_medium=cpc&utm_campaign=Before&gclid=Old1'), '_wc_order_attribution_session_start_time' => gmdate('Y-m-d H:i:s', time() - 20 * 86400 - 600),
        )));
        $was = $this->row($old);
        $this->assertSame(array('woocommerce', 'Before'), array($was['evidence'], Touches::get((int) $was['ad_touch_id'])['campaign']));
        delete_option(Settings::SECRET);
        $this->nextRequest();
        self::checkAll();
        $row = $this->row($old);
        $this->assertSame('woocommerce', $row['evidence']);
        $this->assertSame(array('Before', 'Old1'), array(Touches::get((int) $row['ad_touch_id'])['campaign'], Touches::get((int) $row['ad_touch_id'])['click_id']));
        $this->assertNotSame($was['email_hash'], $row['email_hash']);
        self::checkAll();
        $this->assertSame($row, $this->row($old));
    }
}
