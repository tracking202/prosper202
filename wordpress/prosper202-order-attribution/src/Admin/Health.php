<?php

namespace Prosper202\OrderAttribution\Admin;

use Prosper202\OrderAttribution\Background;
use Prosper202\OrderAttribution\Capture\Consent;
use Prosper202\OrderAttribution\Report\Query;
use Prosper202\OrderAttribution\Report\Words;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Settings;

defined('ABSPATH') || exit;

/** Whether everything that has to work does, each answer with what to do about it. */
final class Health
{
    const GOOD = 'good';
    const WAIT = 'wait';
    const LOOK = 'look';

    /** Cache plugins by their main file. Their saved pages are handled; naming one answers the owner's question. */
    const CACHES = array(
        'wp-rocket/wp-rocket.php' => 'WP Rocket',
        'litespeed-cache/litespeed-cache.php' => 'LiteSpeed Cache',
        'w3-total-cache/w3-total-cache.php' => 'W3 Total Cache',
        'wp-super-cache/wp-cache.php' => 'WP Super Cache',
        'wp-fastest-cache/wpFastestCache.php' => 'WP Fastest Cache',
        'wp-optimize/wp-optimize.php' => 'WP-Optimize',
        'sg-cachepress/sg-cachepress.php' => 'SiteGround Speed Optimizer',
        'cache-enabler/cache-enabler.php' => 'Cache Enabler',
        'hummingbird-performance/wp-hummingbird.php' => 'Hummingbird',
        'breeze/breeze.php' => 'Breeze',
        'speedycache/speedycache.php' => 'SpeedyCache',
        'wp-cloudflare-page-cache/wp-cloudflare-super-page-cache.php' => 'Super Page Cache',
        'hostinger/hostinger.php' => 'Hostinger',
    );

    /** @return array<int, array{state: string, title: string, text: string, action?: string}> */
    public static function checks(): array
    {
        return array_merge(array(self::clicks(), self::orders(), self::consent(), self::cache()), self::background());
    }

    /** @return array{touched_gmt: string, platform: string}|null */
    public static function lastClick(): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT touched_gmt, platform FROM %i WHERE is_ad > 0 ORDER BY touched_gmt DESC LIMIT 1', Schema::table('touches')), ARRAY_A);
        Query::refuseFailure(array(), 'reading the last ad click');
        return $row;
    }

    private static function clicks(): array
    {
        $last = self::lastClick();
        if ($last === null) {
            return array('state' => self::WAIT, 'title' => __('No ad click seen yet', 'prosper202-order-attribution'), 'text' => __('Normal until someone clicks one of your ads. To try it, open one of your ads\' links in a private window: visits by signed-in store staff are left out. Keep the page open for 15 seconds.', 'prosper202-order-attribution'));
        }
        $at = (int) strtotime($last['touched_gmt'] . ' UTC');
        /* translators: 1: length of time, 2: ad platform */
        $text = sprintf(__('%1$s ago, from %2$s.', 'prosper202-order-attribution'), Words::between($at, time()), Words::platform($last['platform']));
        if ($at < time() - 7 * DAY_IN_SECONDS) {
            return array('state' => self::LOOK, 'title' => __('No ad click for a while', 'prosper202-order-attribution'), 'text' => __('The last one was', 'prosper202-order-attribution') . ' ' . $text . ' ' . __('If your ads are running, check one of their links below.', 'prosper202-order-attribution'));
        }
        return array('state' => self::GOOD, 'title' => __('Ad clicks arrive', 'prosper202-order-attribution'), 'text' => __('The last one was', 'prosper202-order-attribution') . ' ' . $text);
    }

    private static function orders(): array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT order_id, created_gmt FROM %i WHERE ad_touch_id > 0 ORDER BY created_gmt DESC LIMIT 1', Schema::table('orders')), ARRAY_A);
        Query::refuseFailure(array(), 'reading the last matched order');
        if ($row === null) {
            return array('state' => self::WAIT, 'title' => __('No order from an ad yet', 'prosper202-order-attribution'), 'text' => __('The first order whose buyer clicked an ad will show here.', 'prosper202-order-attribution'));
        }
        $id = (int) $row['order_id'];
        /* translators: 1: order number, 2: length of time */
        return array('state' => self::GOOD, 'title' => __('Orders are matched to ads', 'prosper202-order-attribution'), 'text' => sprintf(__('The last one was order #%1$s, %2$s ago.', 'prosper202-order-attribution'), Say::numbers(array($id))[$id], Words::between((int) strtotime($row['created_gmt'] . ' UTC'), time())));
    }

    private static function consent(): array
    {
        $banner = Consent::plugin();
        if ($banner === '' && function_exists('wp_get_consent_type') && (string) wp_get_consent_type() !== '') {
            $banner = __('A banner that uses the WP Consent API', 'prosper202-order-attribution');
        }
        $mode = Settings::get('consent');
        if ($mode === 'not_needed') {
            return array('state' => $banner === '' ? self::GOOD : self::LOOK, 'title' => __('Clicks are recorded without asking', 'prosper202-order-attribution'), 'text' => $banner === ''
                ? __('That is what you chose under Settings.', 'prosper202-order-attribution')
                /* translators: %s: name of a consent banner */
                : sprintf(__('That is what you chose under Settings. Your shoppers are asked all the same: %s. Choose "Follow the banner" to obey their answer.', 'prosper202-order-attribution'), $banner));
        }
        if ($banner !== '') {
            /* translators: %s: name of a consent banner */
            return array('state' => self::GOOD, 'title' => sprintf(__('%s is asked first', 'prosper202-order-attribution'), $banner), 'text' => __('A shopper\'s click is recorded once they agree, and never if they refuse.', 'prosper202-order-attribution'));
        }
        if ($mode === 'always_ask') {
            return array('state' => self::LOOK, 'title' => __('No consent banner plugin found', 'prosper202-order-attribution'), 'text' => __('You chose to wait for a yes. If a tag manager adds your banner, that is fine. If you have none, no click is recorded: add one, or change the choice under Settings.', 'prosper202-order-attribution'));
        }
        return array('state' => self::LOOK, 'title' => __('No consent banner plugin found', 'prosper202-order-attribution'), 'text' => __('Clicks are recorded at once, or after ten seconds on a page with a tag manager, which may add a banner. If you sell to people in the EU or the UK, the law there asks for a yes first: add a consent banner and Prosper202 follows it. If you have one that is not noticed, choose "Always wait for a yes" under Settings. If none of your shoppers has to be asked, choose "Do not wait", and this note goes away.', 'prosper202-order-attribution'));
    }

    private static function cache(): array
    {
        $found = array_values(array_intersect_key(self::CACHES, array_flip(array_merge((array) get_option('active_plugins', array()), array_keys((array) get_site_option('active_sitewide_plugins', array()))))));
        if (!$found && (defined('WP_CACHE') && WP_CACHE || file_exists(WP_CONTENT_DIR . '/advanced-cache.php'))) {
            $found = array(__('A page cache', 'prosper202-order-attribution'));
        }
        if (!$found) {
            return array('state' => self::GOOD, 'title' => __('No page cache found', 'prosper202-order-attribution'), 'text' => __('If your host keeps one, that is fine: a small script on the page catches clicks it would hide.', 'prosper202-order-attribution'));
        }
        /* translators: %s: name of a cache plugin */
        return array('state' => self::GOOD, 'title' => sprintf(__('%s is on, and that is fine', 'prosper202-order-attribution'), implode(', ', $found)), 'text' => __('A small script on the page catches the clicks that a saved page hides from WordPress.', 'prosper202-order-attribution'));
    }

    private static function background(): array
    {
        if (!method_exists(Background::class, 'lastRun')) {
            return array();
        }
        $last = Background::lastRun() + array('at' => 0, 'left' => 0, 'skipped' => 0);
        $late = method_exists(Background::class, 'overdue') && Background::overdue();
        $checks = array();
        /* translators: %s: length of time */
        $when = $last['at'] ? sprintf(__('Last done %s ago.', 'prosper202-order-attribution'), Words::between((int) $last['at'], time())) : __('Not done yet.', 'prosper202-order-attribution');
        $checks[] = $late && $last['at']
            ? array('state' => self::LOOK, 'title' => __('Checking of refunds and renewals is late', 'prosper202-order-attribution'), 'text' => $when . ' ' . __('It normally runs every hour. Your host may have switched off WordPress\'s scheduled tasks; it also runs whenever you open the admin, so your numbers catch up either way.', 'prosper202-order-attribution'), 'action' => 'run')
            : array('state' => $last['at'] ? self::GOOD : self::WAIT, 'title' => __('Refunds and renewals are checked every hour', 'prosper202-order-attribution'), 'text' => $when, 'action' => 'run');
        if ($last['left'] > 0) {
            /* translators: %s: number of orders */
            $checks[] = array('state' => self::WAIT, 'title' => __('Older orders are being read', 'prosper202-order-attribution'), 'text' => sprintf(_n('%s order still to go. It is done a little at a time, so that your store stays fast.', '%s orders still to go. It is done a little at a time, so that your store stays fast.', (int) $last['left'], 'prosper202-order-attribution'), number_format_i18n((int) $last['left'])), 'action' => 'run');
        }
        if ($last['skipped'] > 0) {
            /* translators: %s: number of orders */
            $checks[] = array('state' => self::LOOK, 'title' => __('Some orders could not be read', 'prosper202-order-attribution'), 'text' => sprintf(_n('%s order is missing from these reports. The reason is under WooCommerce > Status > Logs > prosper202.', '%s orders are missing from these reports. The reasons are under WooCommerce > Status > Logs > prosper202.', (int) $last['skipped'], 'prosper202-order-attribution'), number_format_i18n((int) $last['skipped'])));
        }
        return $checks;
    }
}
