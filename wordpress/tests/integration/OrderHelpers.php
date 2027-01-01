<?php

use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Orders\MoneySync;
use Prosper202\OrderAttribution\Orders\Store;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Settings;
use Prosper202\OrderAttribution\Touches;

/** Orders, clicks and browsers for the Order*Test files. */
trait OrderHelpers
{
    /** @var array<int, array{0: string, 1: int, 2: array, 3: array}> */
    protected $events = array();
    private $hooks = array();
    private $options = array();

    protected function setUp(): void
    {
        $_COOKIE = array();
        unset($_SERVER['HTTP_SEC_GPC']);
        wp_set_current_user(0);
        $this->events = array();
        $this->on('prosper202_oa_order_credited', function ($id, $row) {
            $this->events[] = array('credited', $id, $row, array());
        }, 2);
        $this->on('prosper202_oa_order_money', function ($id, $before, $after) {
            $this->events[] = array('money', $id, $after, $before);
        }, 3);
    }

    protected function tearDown(): void
    {
        foreach ($this->hooks as $hook) {
            remove_filter(...$hook);
        }
        foreach ($this->options as $name => $value) {
            $value === null ? delete_option($name) : update_option($name, $value);
        }
        $this->hooks = $this->options = array();
        MoneySync::flush();
        $_COOKIE = array();
        wp_set_current_user(0);
    }

    protected function on(string $hook, callable $work, int $args = 1, int $priority = 10): void
    {
        add_filter($hook, $work, $priority, $args);
        $this->hooks[] = array($hook, $work, $priority);
    }

    /** Changes an option until the test ends. */
    protected function option(string $name, $value): void
    {
        $was = get_option($name, null);
        if (!array_key_exists($name, $this->options)) {
            $this->options[$name] = $was;
        }
        update_option($name, $value);
    }

    protected function setting(string $name, $value): void
    {
        $this->option(Settings::OPTION, array_merge(Settings::all(), array($name => $value)));
    }

    protected function visitor(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Makes this request one from that visitor's browser. */
    protected function browser(string $visitor): void
    {
        $_COOKIE = array('prosper202_visitor' => $visitor, 'prosper202_known' => 'set', 'woocommerce_cart_hash' => 'x');
    }

    /** As after the request that made the orders is over. */
    protected function nextRequest(): void
    {
        $made = new ReflectionProperty(Prosper202\OrderAttribution\Orders\Recorder::class, 'made');
        $made->setAccessible(true);
        $made->setValue(null, array());
    }

    protected function email(): string
    {
        return 'Buyer.' . bin2hex(random_bytes(6)) . '@Example.test';
    }

    protected function touch(string $visitor, int $at, int $isAd = 2, array $more = array()): int
    {
        $id = 'Click_' . bin2hex(random_bytes(8));
        return Touches::store($visitor, $more + array('is_ad' => $isAd, 'platform' => $isAd ? 'google' : '', 'click_id_type' => $isAd ? 'gclid' : '', 'click_id' => $isAd ? $id : '', 'source' => 'test', 'campaign' => $id), $at);
    }

    /** A click that reached the store when it happened, where touch() stores one that says so only now. */
    protected function seenAt(string $visitor, int $at, int $isAd = 2, array $more = array()): int
    {
        global $wpdb;
        $id = $this->touch($visitor, $at, $isAd, $more);
        $wpdb->update(Schema::table('touches'), array('stored_gmt' => gmdate('Y-m-d H:i:s', $at)), array('touch_id' => $id));
        return $id;
    }

    /** What the checkout page, or the block checkout, does once an order is placed. */
    protected function checkout(WC_Order $order, bool $block = false): array
    {
        $order = wc_get_order($order->get_id());
        $block ? do_action('woocommerce_store_api_checkout_order_processed', $order) : do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        return $this->row($order);
    }

    /** Makes an order that was placed just now one that was placed then. */
    protected function age(WC_Order $order, int $at): void
    {
        global $wpdb;
        $order = wc_get_order($order->get_id());
        $order->set_date_created($at);
        $order->save();
        $this->row($order);
        $wpdb->update(Schema::table('orders'), array('placed_gmt' => gmdate('Y-m-d H:i:s', $at)), array('order_id' => $order->get_id()));
    }

    /** An order as most plugins make one: created empty, then filled and saved. Nothing is settled yet. */
    protected function order(string $email = '', array $more = array()): WC_Order
    {
        $order = wc_create_order(array('status' => 'pending', 'customer_id' => $more['customer'] ?? 0));
        $product = wc_get_products(array('limit' => 1, 'type' => 'simple', 'orderby' => 'ID', 'order' => 'ASC'))[0];
        $item = new WC_Order_Item_Product();
        $item->set_props(array('product' => $product, 'quantity' => 1, 'subtotal' => $more['price'] ?? '20.00', 'total' => $more['price'] ?? '20.00'));
        $order->add_item($item);
        if ($email !== '') {
            $order->set_billing_email($email);
        }
        if (isset($more['currency'])) {
            $order->set_currency($more['currency']);
        }
        if (isset($more['at'])) {
            $order->set_date_created($more['at']);
        }
        foreach ($more['meta'] ?? array() as $name => $value) {
            $order->update_meta_data($name, $value);
        }
        $order->calculate_totals(false);
        $order->set_status($more['status'] ?? 'pending');
        $order->save();
        return $order;
    }

    /** @return array<string, string>|null the order's row once everything noted in this request is settled */
    protected function row($order): ?array
    {
        MoneySync::flush();
        return OrderRows::get(is_int($order) ? $order : $order->get_id());
    }

    protected function links(string $email): array
    {
        return Identities::visitors('email', Identities::hash('email', $email));
    }

    protected function seen(string $kind, int $id): array
    {
        return array_values(array_filter($this->events, static function ($event) use ($kind, $id) {
            return $event[0] === $kind && $event[1] === $id;
        }));
    }

    /** What a subscription plugin stores, without the plugin: a record of its own type whose parent is the first order. */
    protected function subscription(int $parent, string $type = 'shop_subscription'): int
    {
        global $wpdb;
        $now = gmdate('Y-m-d H:i:s');
        $wpdb->insert($wpdb->posts, array('post_type' => Store::usesOrderTables() ? 'shop_order_placehold' : $type, 'post_status' => 'wc-active', 'post_parent' => $parent, 'post_date_gmt' => $now, 'post_date' => $now));
        $id = (int) $wpdb->insert_id;
        if (Store::usesOrderTables()) {
            $wpdb->insert($wpdb->prefix . 'wc_orders', array('id' => $id, 'type' => $type, 'status' => 'wc-active', 'parent_order_id' => $parent, 'date_created_gmt' => $now));
        }
        return $id;
    }
}
