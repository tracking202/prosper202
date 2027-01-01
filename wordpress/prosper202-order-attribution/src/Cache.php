<?php

namespace Prosper202\OrderAttribution;

defined('ABSPATH') || exit;

/** WordPress's object cache, where a store may have put a shared one (Redis, Memcached) in its place. */
final class Cache
{
    /** So that what this request reads next is what is stored. */
    public static function drop(string $key, string $group): void
    {
        if (!wp_cache_delete($key, $group)) {
            // Another request has deleted it, and then some caches (Memcached, WP Redis) leave this request its own old copy.
            wp_cache_set($key, false, $group);
            wp_cache_delete($key, $group);
        }
    }

    /** Empties this request's own copies and leaves the shared ones: a long run would fill its memory with them. */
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
