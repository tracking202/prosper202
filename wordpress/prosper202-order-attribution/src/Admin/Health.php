<?php

namespace Prosper202\OrderAttribution\Admin;

use Prosper202\OrderAttribution\Background;
use Prosper202\OrderAttribution\Capture\Consent;
use Prosper202\OrderAttribution\Report\Query;
use Prosper202\OrderAttribution\Report\Words;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Settings;
use Prosper202\OrderAttribution\Touches;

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

    /** @return array{touched_gmt: string, platform: string}|null the last one seen here; what is known from WooCommerce's record of an order does not count */
    public static function lastClick(): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT touched_gmt, platform FROM %i WHERE is_ad > 0 AND seen_by <> 'woo' ORDER BY touched_gmt DESC LIMIT 1", Schema::table('touches')), ARRAY_A);
        Query::refuseFailure(array(), 'reading the last ad click');
        return $row;
    }

    private static function clicks(): array
    {
        $last = self::lastClick();
        if ($last === null) {
            global $wpdb;
            $woo = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE is_ad > 0', Schema::table('touches')));
            Query::refuseFailure(array(), 'counting the ad clicks of earlier orders');
            if ($woo > 0) {
                /* translators: %s: number of ad clicks */
                $known = sprintf(_n('The %s ad click in the report is from WooCommerce\'s own record of an order.', 'The %s ad clicks in the report are from WooCommerce\'s own record of your orders.', $woo, 'prosper202-order-attribution'), number_format_i18n($woo));
                return array('state' => self::WAIT, 'title' => __('No ad click seen since you installed this', 'prosper202-order-attribution'), 'text' => $known . ' ' . __('To see a new one arrive, open one of your ads\' links in a private window: visits by signed-in store staff are left out. Keep the page open for 15 seconds.', 'prosper202-order-attribution'));
            }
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
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed SQL of Touches.
        $row = $wpdb->get_row($wpdb->prepare('SELECT r.order_id, r.created_gmt FROM %i r INNER JOIN %i t ON t.touch_id = r.ad_touch_id WHERE ' . Touches::beforeSql('t', 'r') . ' ORDER BY r.created_gmt DESC LIMIT 1', Schema::table('orders'), Schema::table('touches')), ARRAY_A);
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
        $banner = Consent::banner() === 'WP Consent API' ? __('A banner that uses the WP Consent API', 'prosper202-order-attribution') : Consent::banner();
        $mode = Settings::get('consent');
        if ($mode === 'not_needed') {
            return array('state' => $banner === '' ? self::GOOD : self::LOOK, 'title' => __('Clicks are recorded without asking', 'prosper202-order-attribution'), 'text' => $banner === ''
                ? __('That is what you chose under Settings.', 'prosper202-order-attribution')
                /* translators: %s: name of a consent banner */
                : sprintf(__('That is what you chose under Settings. Your shoppers are asked all the same: %s. Choose "Follow the banner" to obey their answer.', 'prosper202-order-attribution'), $banner));
        }
        $told = $banner === '' ? Consent::toldByPages() : '';
        if ($banner !== '' && !Consent::wasAnswered() && !Consent::isRead(Consent::banner()) || $told !== '' && $told !== 'yes' && !Consent::isRead($told)) {
            /* translators: %s: name of a consent banner */
            return array('state' => self::LOOK, 'title' => sprintf(__('Prosper202 cannot read %s', 'prosper202-order-attribution'), $banner . $told), 'text' => __('This banner does not pass on what a shopper answers, so no ad click is recorded. Use another one, such as Complianz, CookieYes or any that works with the WP Consent API. Or choose "Do not wait" under Settings, if the law where your shoppers live allows it.', 'prosper202-order-attribution'));
        }
        if ($banner !== '' && !Consent::wasAnswered()) {
            /* translators: %s: name of a consent banner */
            return array('state' => self::LOOK, 'title' => sprintf(__('No answer yet: %s', 'prosper202-order-attribution'), $banner), 'text' => __('Prosper202 waits for your banner, and has not read a yes or a no from it so far. Until a shopper can say yes there, no ad click is recorded. If you have just set it up, try it yourself: open one of your ads\' links in a private window and say yes, and this note goes away. If no banner appears there, finish it on its own settings page, or switch its plugin off.', 'prosper202-order-attribution'));
        }
        if ($banner !== '') {
            /* translators: %s: name of a consent banner */
            return array('state' => self::GOOD, 'title' => sprintf(__('%s is asked first', 'prosper202-order-attribution'), $banner), 'text' => __('A shopper\'s click is recorded once they agree, and never if they refuse.', 'prosper202-order-attribution'));
        }
        if ($told === 'yes') {
            return array('state' => self::GOOD, 'title' => __('The banner in your pages is asked first', 'prosper202-order-attribution'), 'text' => __('It is not a plugin Prosper202 knows, but shoppers\' answers arrive from it.', 'prosper202-order-attribution'));
        }
        if ($told !== '') {
            return array('state' => self::LOOK, 'title' => __('Some ad clicks wait for a yes that never comes', 'prosper202-order-attribution'), 'text' => $told === Consent::GOOGLE
                ? __('A Google tag in your pages says that some or all shoppers must agree first, and nobody has agreed lately. Is there a consent banner? If not, add one, or these clicks are lost. If the law asks for none where you sell, choose "Do not wait" under Settings.', 'prosper202-order-attribution')
                /* translators: %s: name of a consent banner */
                : sprintf(__('Your pages have a banner, %s, and nobody has agreed to it lately. Try it yourself: open one of your ads\' links in a private window and say yes, and this note goes away.', 'prosper202-order-attribution'), $told));
        }
        if ($mode === 'always_ask') {
            return array('state' => self::LOOK, 'title' => __('No consent banner plugin found', 'prosper202-order-attribution'), 'text' => __('You chose to wait for a yes, and none has come in lately. Without one no click is recorded. It works only with a banner Prosper202 can read: add one that works with the WP Consent API, or change the choice under Settings.', 'prosper202-order-attribution'));
        }
        return array('state' => self::LOOK, 'title' => __('No consent banner plugin found', 'prosper202-order-attribution'), 'text' => __('Do you sell to people in the EU or the UK? The law there asks for a yes before a click is recorded: add a consent banner that works with the WP Consent API, and Prosper202 follows it. If you sell to nobody there, choose "Do not wait" under Settings, and this note goes away. Until then a click waits only if Prosper202 sees in the page that shoppers are asked.', 'prosper202-order-attribution'));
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
        $last = Background::lastRun() + array('at' => 0, 'left' => 0, 'skipped' => 0, 'failed' => false);
        $late = method_exists(Background::class, 'overdue') && Background::overdue();
        $checks = array();
        /* translators: %s: length of time */
        $when = $last['at'] ? sprintf(__('Last done %s ago.', 'prosper202-order-attribution'), Words::between((int) $last['at'], time())) : __('Not done yet.', 'prosper202-order-attribution');
        $checks[] = $late && $last['at']
            ? array('state' => self::LOOK, 'title' => __('Checking of refunds and renewals is late', 'prosper202-order-attribution'), 'text' => $when . ' ' . __('It normally runs every hour. Your host may have switched off WordPress\'s scheduled tasks; it also runs whenever you open the admin, so your numbers catch up either way.', 'prosper202-order-attribution'), 'action' => 'run')
            : array('state' => $last['at'] ? self::GOOD : self::WAIT, 'title' => __('Refunds and renewals are checked every hour', 'prosper202-order-attribution'), 'text' => $when, 'action' => 'run');
        if ($last['failed']) {
            $checks[] = array('state' => self::LOOK, 'title' => __('The last check was cut short', 'prosper202-order-attribution'), 'text' => __('A part of it failed, so some of these numbers may be out of date. It is tried again every hour. If this note stays, send your host the lines under WooCommerce > Status > Logs > prosper202.', 'prosper202-order-attribution'), 'action' => 'run');
        }
        if ($last['left'] > 0) {
            /* translators: %s: number of orders */
            $checks[] = array('state' => self::WAIT, 'title' => __('Older orders are being read', 'prosper202-order-attribution'), 'text' => sprintf(_n('%s order still to go. It is done a little at a time, so that your store stays fast.', '%s orders still to go. It is done a little at a time, so that your store stays fast.', (int) $last['left'], 'prosper202-order-attribution'), number_format_i18n((int) $last['left'])), 'action' => 'run');
        }
        if ($last['skipped'] > 0) {
            /* translators: %s: number of orders */
            $checks[] = array('state' => self::LOOK, 'title' => __('Some orders could not be read', 'prosper202-order-attribution'), 'text' => sprintf(_n('%s order is missing from these reports or out of date in them. The reason is under WooCommerce > Status > Logs > prosper202.', '%s orders are missing from these reports or out of date in them. The reasons are under WooCommerce > Status > Logs > prosper202.', (int) $last['skipped'], 'prosper202-order-attribution'), number_format_i18n((int) $last['skipped'])));
        }
        return $checks;
    }
}
