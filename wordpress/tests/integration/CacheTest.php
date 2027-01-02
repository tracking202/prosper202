<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Cache;
use Prosper202\OrderAttribution\Options;
use Prosper202\OrderAttribution\Orders\Store;

trait OfAnotherKind
{
    /** @var array<string, bool> */
    public $shared = array();
    /** @var string[] every key written, for others to read */
    public $written = array();
    /** @var bool whether a read past its own copy replaces that */
    public $takesTheAnswer = false;

    private static function name($key, $group): string
    {
        return ($group ?: 'default') . ':' . $key;
    }

    public function set($key, $data, $group = 'default', $expire = 0)
    {
        $this->shared[self::name($key, $group)] = true;
        $this->written[] = self::name($key, $group);
        return parent::set($key, $data, $group, $expire);
    }

    public function get($key, $group = 'default', $force = false, &$found = null)
    {
        if (!$force || isset($this->shared[self::name($key, $group)])) {
            return parent::get($key, $group, $force, $found);
        }
        $this->takesTheAnswer && parent::delete($key, $group);
        return false;
    }

    public function delete($key, $group = 'default', $deprecated = false)
    {
        if (!isset($this->shared[self::name($key, $group)])) {
            return false;
        }
        unset($this->shared[self::name($key, $group)]);
        return parent::delete($key, $group);
    }
}

/**
 * The object caches for Memcached and of WP Redis delete nothing, here either, when the shared cache has no such key:
 * the other request that deleted it there leaves this one its old copy. Seen with both, and made here so. Asked to read
 * past it, Memcached's drops the old copy, WP Redis keeps it but has a method for it, and a third might do neither.
 */
final class CacheTest extends TestCase
{
    /** @var WP_Object_Cache */
    private $own;
    /** @var int */
    private $order = 0;

    private function standIn(string $kind = 'Memcached'): void
    {
        if (wp_using_ext_object_cache()) {
            $this->markTestSkipped('this store has a shared cache of its own');
        }
        $this->own = $GLOBALS['wp_object_cache'];
        if ($kind === 'WP Redis') {
            $GLOBALS['wp_object_cache'] = new class extends WP_Object_Cache {
                use OfAnotherKind;

                /** @var mixed what another request stores as soon as this one has let go of its copy */
                public $storedSince = false;

                protected function _unset_internal($key, $group)
                {
                    parent::delete($key, $group);
                    $this->storedSince === false || parent::set($key, $this->storedSince, $group);
                }
            };
        } else {
            $GLOBALS['wp_object_cache'] = new class extends WP_Object_Cache {
                use OfAnotherKind;
            };
            $GLOBALS['wp_object_cache']->takesTheAnswer = $kind === 'Memcached';
        }
    }

    public function kinds(): array
    {
        return array('Memcached' => array('Memcached', true), 'WP Redis' => array('WP Redis', true), 'one that does neither' => array('another', false));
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

    /** @dataProvider kinds */
    public function testAKeyIsDropped(string $kind): void
    {
        $this->standIn($kind);
        wp_cache_set('ours', 'old', 'prosper202');
        self::anotherRequestDeletesAll();
        $this->assertFalse(wp_cache_delete('ours', 'prosper202'));
        $this->assertSame('old', wp_cache_get('ours', 'prosper202'), 'what such a cache does');
        Cache::drop('ours', 'prosper202');
        $this->assertFalse(wp_cache_get('ours', 'prosper202'));
        $this->assertSame(array(), $GLOBALS['wp_object_cache']->shared, 'nothing is left for the others either');
    }

    /** Another page that reads the key at that moment would take an empty value for the order, and its checkout would end there. */
    /** @dataProvider kinds */
    public function testDroppingWritesNothingForOthersToRead(string $kind, bool $staysNarrow): void
    {
        $this->standIn($kind);
        wp_cache_set('ours', 'old', 'prosper202');
        // As what a plugin keeps for this request alone, in a group that no shared cache gets.
        wp_cache_set('theirs', 'kept', 'prosper202');
        $cache = $GLOBALS['wp_object_cache'];
        foreach (array('there', 'gone for all', 'gone for the others') as $case) {
            $cache->written = array();
            if ($case === 'gone for the others') {
                wp_cache_set('ours', 'old', 'prosper202');
                unset($cache->shared['prosper202:ours']);
                $cache->written = array();
            }
            Cache::drop('ours', 'prosper202');
            $this->assertSame(array(), $cache->written, $case);
            $this->assertFalse(wp_cache_get('ours', 'prosper202'), $case);
            $this->assertSame($staysNarrow || $case !== 'gone for the others', wp_cache_get('theirs', 'prosper202') === 'kept', $case . ': the rest is emptied only when it must be');
        }
    }

    /** The stand-ins above are only what we know of two caches. This asks the one the store has. */
    public function testAKeyIsDroppedFromTheCacheOfThisStore(): void
    {
        if (!wp_using_ext_object_cache()) {
            $this->markTestSkipped('this store has no shared cache');
        }
        wp_cache_add_non_persistent_groups('prosper202_alone');
        wp_cache_set('theirs', 'kept', 'prosper202_alone');
        wp_cache_set('ours', 'old', 'prosper202');
        $another = get_class($GLOBALS['wp_object_cache']);
        $this->assertTrue((new $another())->delete('ours', 'prosper202'));
        Cache::drop('ours', 'prosper202');
        $this->assertSame(array(false, 'kept'), array(wp_cache_get('ours', 'prosper202'), wp_cache_get('theirs', 'prosper202_alone')));
    }

    public function testWhatAnotherRequestStoresMeanwhileIsNotTheOldCopy(): void
    {
        $this->standIn('WP Redis');
        wp_cache_set('ours', 'old', 'prosper202');
        wp_cache_set('theirs', 'kept', 'prosper202');
        self::anotherRequestDeletesAll();
        $GLOBALS['wp_object_cache']->storedSince = 'later';
        Cache::drop('ours', 'prosper202');
        $this->assertSame(array('later', 'kept'), array(wp_cache_get('ours', 'prosper202'), wp_cache_get('theirs', 'prosper202')));
    }

    /** Another request has stored a later one since: that is as good, and stays. */
    public function testALaterValueStays(): void
    {
        $this->standIn();
        wp_cache_set('ours', 'later', 'prosper202');
        $cache = $GLOBALS['wp_object_cache'];
        $cache->written = array();
        $GLOBALS['wp_object_cache'] = new class($cache) {
            private $cache;

            public function __construct($cache)
            {
                $this->cache = $cache;
            }

            public function delete()
            {
                return false;
            }

            public function get(...$asked)
            {
                return $this->cache->get(...$asked);
            }
        };
        Cache::drop('ours', 'prosper202');
        $GLOBALS['wp_object_cache'] = $cache;
        $this->assertSame(array('later', array()), array(wp_cache_get('ours', 'prosper202'), $cache->written));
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
