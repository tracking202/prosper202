<?php

namespace Prosper202\OrderAttribution;

defined('ABSPATH') || exit;

/** WordPress's object cache, where a store may have put a shared one (Redis, Memcached) in its place. */
final class Cache
{
    /** So that what this request reads next is what is stored. Writes nothing: for an instant others would read it. */
    public static function drop(string $key, string $group): void
    {
        global $wp_object_cache;
        // When another request has deleted it, some caches (Memcached, WP Redis) leave this request its own old copy.
        $isLeft = static function () use ($key, $group): bool {
            return wp_cache_get($key, $group) !== false;
        };
        if (wp_cache_delete($key, $group) || !$isLeft()) {
            return;
        }
        // Memcached's then takes the answer of the shared one, which has none or a later one, for its own.
        if (wp_cache_get($key, $group, true) !== false || !$isLeft()) {
            return;
        }
        // WP Redis lets go of one key in this method alone. What can be read after it is what another has stored since.
        if (method_exists($wp_object_cache, '_unset_internal')) {
            $unset = new \ReflectionMethod($wp_object_cache, '_unset_internal');
            if (PHP_VERSION_ID < 80100) {
                $unset->setAccessible(true);
            }
            $unset->invoke($wp_object_cache, $key, $group);
            return;
        }
        self::forget();
    }

    /**
     * Empties this request's own copies and leaves the shared ones: a long run would fill its memory with them. What a
     * plugin keeps for one request alone goes too, so a shopper's page does this only when nothing smaller helps.
     */
    public static function forget(): void
    {
        global $wp_object_cache;
        if (function_exists('wp_cache_flush_runtime') && (!function_exists('wp_cache_supports') || wp_cache_supports('flush_runtime'))) {
            wp_cache_flush_runtime();
            return;
        }
        // Memcached's drop-in has no such call. WP-CLI empties the same fields of it.
        foreach (array('cache', 'group_ops') as $field) {
            if (is_object($wp_object_cache) && isset($wp_object_cache->$field) && is_array($wp_object_cache->$field)) {
                $wp_object_cache->$field = array();
            }
        }
    }
}
