<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Cache;
use Prosper202\OrderAttribution\Options;
use Prosper202\OrderAttribution\Orders\Store;

/**
 * The object caches for Memcached and of WP Redis delete nothing, here either, when the shared cache has no such key:
 * the other request that deleted it there leaves this one its old copy. Seen with Memcached's own, and made here so.
 */
final class CacheTest extends TestCase
{
    /** @var WP_Object_Cache */
    private $own;
    /** @var int */
    private $order = 0;

    private function standIn(): void
    {
        if (wp_using_ext_object_cache()) {
            $this->markTestSkipped('this store has a shared cache of its own');
        }
        $this->own = $GLOBALS['wp_object_cache'];
        $GLOBALS['wp_object_cache'] = new class extends WP_Object_Cache {
            /** @var array<string, bool> */
            public $shared = array();

            public function set($key, $data, $group = 'default', $expire = 0)
            {
                $this->shared[($group ?: 'default') . ':' . $key] = true;
                return parent::set($key, $data, $group, $expire);
            }

            public function delete($key, $group = 'default', $deprecated = false)
            {
                $name = ($group ?: 'default') . ':' . $key;
                if (!isset($this->shared[$name])) {
                    return false;
                }
                unset($this->shared[$name]);
                return parent::delete($key, $group);
            }
        };
    }

    protected function tearDown(): void
    {
        if ($this->own) {
            $GLOBALS['wp_object_cache'] = $this->own;
        }
        if ($this->order) {
            wc_get_order($this->order)->delete(true);
        }
        delete_option('prosper202_test_option');
    }

    private static function anotherRequestDeletesAll(): void
    {
        $GLOBALS['wp_object_cache']->shared = array();
    }

    public function testOwnCopiesAreForgotten(): void
    {
        wp_cache_add_non_persistent_groups('prosper202_test');
        wp_cache_set('ours', 'old', 'prosper202_test');
        $this->assertSame('old', wp_cache_get('ours', 'prosper202_test'));
        Cache::forget();
        $this->assertFalse(wp_cache_get('ours', 'prosper202_test'));
    }

    public function testAKeyIsDropped(): void
    {
        $this->standIn();
        wp_cache_set('ours', 'old', 'prosper202');
        self::anotherRequestDeletesAll();
        $this->assertFalse(wp_cache_delete('ours', 'prosper202'));
        $this->assertSame('old', wp_cache_get('ours', 'prosper202'), 'what such a cache does');
        Cache::drop('ours', 'prosper202');
        $this->assertFalse(wp_cache_get('ours', 'prosper202'));
        $this->assertSame(array(), $GLOBALS['wp_object_cache']->shared, 'nothing is left for the others either');
    }

    /** @dataProvider autoload */
    public function testAnOptionIsReadAfresh(bool $autoload): void
    {
        $this->standIn();
        global $wpdb;
        update_option('prosper202_test_option', 'old', $autoload);
        $this->assertSame('old', get_option('prosper202_test_option'));
        $wpdb->update($wpdb->options, array('option_value' => 'new'), array('option_name' => 'prosper202_test_option'));
        self::anotherRequestDeletesAll();
        $this->assertSame('new', Options::fresh('prosper202_test_option'));
    }

    public function autoload(): array
    {
        return array('with every page' => array(true), 'alone' => array(false));
    }

    public function testAnOrderPaidByAnotherRequestIsReadAfresh(): void
    {
        $this->standIn();
        global $wpdb;
        $order = wc_create_order(array('status' => 'pending'));
        $this->order = $order->get_id();
        $order->update_meta_data('_prosper202_test', 'old');
        $order->set_billing_email('old@example.test');
        $order->save();
        $this->assertSame(array('pending', 'old'), array(wc_get_order($this->order)->get_status(), wc_get_order($this->order)->get_meta('_prosper202_test')));
        $inTables = Store::usesOrderTables();
        $email = 'new@example.test';
        $writes = $inTables ? array(
            array($wpdb->prefix . 'wc_orders', array('status' => 'wc-processing'), array('id' => $this->order)),
            array($wpdb->prefix . 'wc_orders_meta', array('meta_value' => 'new'), array('order_id' => $this->order, 'meta_key' => '_prosper202_test')),
            array($wpdb->prefix . 'wc_order_addresses', array('email' => $email), array('order_id' => $this->order, 'address_type' => 'billing')),
        ) : array(
            array($wpdb->posts, array('post_status' => 'wc-processing'), array('ID' => $this->order)),
            array($wpdb->postmeta, array('meta_value' => 'new'), array('post_id' => $this->order, 'meta_key' => '_prosper202_test')),
            array($wpdb->postmeta, array('meta_value' => $email), array('post_id' => $this->order, 'meta_key' => '_billing_email')),
        );
        foreach ($writes as $write) {
            $this->assertSame(1, $wpdb->update(...$write), $write[0]);
        }
        self::anotherRequestDeletesAll();
        $read = Store::fresh($this->order);
        $this->assertSame(array('processing', 'new', $email), array($read->get_status(), $read->get_meta('_prosper202_test'), $read->get_billing_email()));
    }
}
