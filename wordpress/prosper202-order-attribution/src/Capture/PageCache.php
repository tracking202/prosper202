<?php

namespace Prosper202\OrderAttribution\Capture;

defined('ABSPATH') || exit;

/** Whether something keeps finished pages and hands them to the next visitor. */
final class PageCache
{
    /** Caches that do without WP_CACHE, by a constant or class each one defines: plugins first, then hosts. */
    const SIGNS = array(
        'LSCWP_V', 'WpFastestCache', 'SPEEDYCACHE_VERSION', 'SWCFPC_VERSION', 'SiteGround_Optimizer\\VERSION', 'WP_ROCKET_VERSION', 'NITROPACK_VERSION', 'Nginx_Helper',
        'WpeCommon', 'KINSTAMU_VERSION', 'IS_PRESSABLE', 'FLYWHEEL_PLUGIN_DIR', 'PagelyCachePurge', 'WPaaS\\Plugin', 'Endurance_Page_Cache',
    );

    public static function isActive(): bool
    {
        // Varnish names itself to the store behind it.
        $found = defined('WP_CACHE') && WP_CACHE || isset($_SERVER['HTTP_X_VARNISH']);
        foreach (self::SIGNS as $sign) {
            $found = $found || defined($sign) || class_exists($sign, false);
        }
        return (bool) apply_filters('prosper202_oa_page_cache', $found);
    }
}
