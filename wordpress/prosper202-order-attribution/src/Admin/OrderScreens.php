<?php

namespace Prosper202\OrderAttribution\Admin;

use Prosper202\OrderAttribution\Labels;
use Prosper202\OrderAttribution\Plugin;
use Prosper202\OrderAttribution\Report\Amount;
use Prosper202\OrderAttribution\Report\Orders;
use Prosper202\OrderAttribution\Report\Words;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Touches;

defined('ABSPATH') || exit;

/** The ad in WooCommerce's own order list and on each order, with either way of storing orders. */
final class OrderScreens
{
    const COLUMN = 'prosper202_ad';

    /** @var bool whether the next query is the order list's own */
    private static $isListing = false;
    /** @var int[] the orders on the page of the list that is being drawn */
    private static $listed = array();
    /** @var array<int, array<string, mixed>|null>|null what is known of them, null until the first is drawn */
    private static $rows;

    public static function register(): void
    {
        add_action('add_meta_boxes', array(self::class, 'addBox'));
        // Orders kept as posts.
        add_filter('manage_edit-shop_order_columns', array(self::class, 'addColumn'), 20);
        add_action('manage_shop_order_posts_custom_column', array(self::class, 'column'), 10, 2);
        add_action('restrict_manage_posts', array(self::class, 'filterOnPosts'));
        add_filter('posts_clauses', array(self::class, 'narrowPosts'), 10, 2);
        // Orders in WooCommerce's own tables.
        add_filter('manage_woocommerce_page_wc-orders_columns', array(self::class, 'addColumn'), 20);
        add_action('manage_woocommerce_page_wc-orders_custom_column', array(self::class, 'column'), 10, 2);
        add_action('woocommerce_order_list_table_restrict_manage_orders', array(self::class, 'filterOnTables'), 10, 2);
        add_filter('woocommerce_shop_order_list_table_prepare_items_query_args', array(self::class, 'markQuery'));
        add_filter('woocommerce_order_query', array(self::class, 'noteListed'), 10, 2);
        add_filter('woocommerce_orders_table_query_clauses', array(self::class, 'narrowTables'), 10, 3);
    }

    /**
     * @param array<string, string> $columns
     * @return array<string, string>
     */
    public static function addColumn($columns): array
    {
        $with = array();
        foreach ((array) $columns as $name => $label) {
            $with[$name] = $label;
            if ($name === 'order_status') {
                $with[self::COLUMN] = __('Ad', 'prosper202-order-attribution');
            }
        }
        return isset($with[self::COLUMN]) ? $with : $with + array(self::COLUMN => __('Ad', 'prosper202-order-attribution'));
    }

    /**
     * @param string $column
     * @param int|\WC_Order $order
     */
    public static function column($column, $order): void
    {
        if ($column !== self::COLUMN) {
            return;
        }
        $row = self::listed($order instanceof \WC_Abstract_Order ? $order->get_id() : (int) $order);
        if ($row === false) {
            echo '<span aria-hidden="true">?</span><span class="screen-reader-text">' . esc_html__('The ad could not be read', 'prosper202-order-attribution') . '</span>';
            return;
        }
        if ($row === null || $row['group'] !== 'ad') {
            echo '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__('No ad known', 'prosper202-order-attribution') . '</span>';
            return;
        }
        echo '<span class="p202-cell">' . esc_html(Words::platform($row['platform']));
        $campaign = array('name' => $row['campaign_name'], 'id' => (string) $row['campaign_id'], 'platform' => $row['platform']);
        echo $campaign['name'] . $campaign['id'] === '' ? '</span>' : '<br><small>' . esc_html(Words::rowName($campaign, 'campaign')) . '</small></span>';
    }

    /**
     * What is known of one order of the list. The whole page is read at once, when its first order is drawn.
     *
     * @return array<string, mixed>|null|false null when it has no row yet, false when the read failed
     */
    private static function listed(int $id)
    {
        global $wp_query;
        if (self::$rows === null || !array_key_exists($id, self::$rows)) {
            $ids = self::$listed;
            if (!in_array($id, $ids, true) && $wp_query instanceof \WP_Query && $wp_query->get('post_type') === 'shop_order') {
                $ids = wp_list_pluck($wp_query->posts, 'ID');
            }
            $ids = in_array($id, $ids, true) ? $ids : array($id);
            self::$rows = array_replace((array) self::$rows, array_fill_keys($ids, false), self::read(static function () use ($ids) {
                return Orders::many($ids) + array_fill_keys($ids, null);
            }) ?: array());
        }
        return self::$rows[$id];
    }

    /**
     * @param mixed $found orders, or an object that holds a page of them
     * @param array<string, mixed> $args
     * @return mixed the same
     */
    public static function noteListed($found, $args)
    {
        // While it reads the page, WooCommerce asks for the refunds of its orders, and that answer comes first.
        if (self::$isListing && in_array('shop_order', (array) ($args['type'] ?? array()), true)) {
            self::$isListing = false;
            self::$rows = null;
            self::$listed = array();
            foreach ((array) ($found->orders ?? $found) as $order) {
                if ($order instanceof \WC_Abstract_Order) {
                    self::$listed[] = $order->get_id();
                }
            }
        }
        return $found;
    }

    /** @param string $type */
    public static function filterOnPosts($type): void
    {
        if ($type === 'shop_order') {
            self::filter();
        }
    }

    /**
     * @param string $type
     * @param string $which
     */
    public static function filterOnTables($type, $which): void
    {
        if ($type === 'shop_order' && $which === 'top') {
            self::filter();
        }
    }

    private static function filter(): void
    {
        $chosen = self::chosen();
        echo '<select name="' . esc_attr(self::COLUMN) . '" aria-label="' . esc_attr__('Filter by ad', 'prosper202-order-attribution') . '"><option value="">' . esc_html__('All orders', 'prosper202-order-attribution') . '</option>';
        $choices = array('ad' => __('From any ad', 'prosper202-order-attribution'), 'none' => __('No ad known', 'prosper202-order-attribution'));
        foreach ($choices + array_combine(Labels::PLATFORMS, array_map(array(Words::class, 'platform'), Labels::PLATFORMS)) as $value => $label) {
            printf('<option value="%1$s"%2$s>%3$s</option>', esc_attr($value), selected($value, $chosen, false), esc_html($label));
        }
        echo '</select>';
    }

    private static function chosen(): string
    {
        $chosen = Menu::asked(self::COLUMN);
        return in_array($chosen, array_merge(array('ad', 'none'), Labels::PLATFORMS), true) ? $chosen : '';
    }

    /**
     * @param array<string, string> $clauses
     * @param \WP_Query $query
     * @return array<string, string>
     */
    public static function narrowPosts($clauses, $query)
    {
        global $wpdb, $pagenow;
        if ($pagenow !== 'edit.php' || self::chosen() === '' || !$query->is_main_query() || $query->get('post_type') !== 'shop_order') {
            return $clauses;
        }
        return self::narrow($clauses, $wpdb->posts . '.ID');
    }

    /**
     * Marks the list's own query, as the screen runs others too. The mark also makes WooCommerce count the orders
     * found instead of showing its stored count of all of them.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public static function markQuery($args)
    {
        self::$isListing = true;
        return self::chosen() === '' ? $args : array(self::COLUMN => self::chosen()) + (array) $args;
    }

    /**
     * @param array<string, string> $clauses
     * @param object $query
     * @param array<string, mixed> $args
     * @return array<string, string>
     */
    public static function narrowTables($clauses, $query, $args)
    {
        return empty($args[self::COLUMN]) ? $clauses : self::narrow($clauses, $query->get_table_name('orders') . '.id');
    }

    /** @return array<string, string> */
    private static function narrow(array $clauses, string $id): array
    {
        global $wpdb;
        $chosen = self::chosen();
        // phpcs:disable WordPress.DB.PreparedSQL -- $id is WordPress's or WooCommerce's own column name.
        $clauses['join'] .= $wpdb->prepare(" LEFT JOIN %i p202o ON p202o.order_id = $id LEFT JOIN %i p202r ON p202r.order_id = p202o.root_order_id LEFT JOIN %i p202t ON p202t.touch_id = p202r.ad_touch_id AND " . Touches::beforeSql('p202t', 'p202r'), Schema::table('orders'), Schema::table('orders'), Schema::table('touches'));
        // phpcs:enable
        if ($chosen === 'none') {
            $clauses['where'] .= ' AND p202t.touch_id IS NULL';
        } else {
            $clauses['where'] .= $chosen === 'ad' ? ' AND p202t.touch_id IS NOT NULL' : $wpdb->prepare(' AND p202t.platform = %s', $chosen);
        }
        return $clauses;
    }

    public static function addBox(): void
    {
        foreach (array_unique(array('shop_order', wc_get_page_screen_id('shop-order'))) as $screen) {
            add_meta_box('prosper202-ad', __('The ad behind this order', 'prosper202-order-attribution'), array(self::class, 'box'), $screen, 'side', 'default');
        }
    }

    /** @param \WP_Post|\WC_Order $subject */
    public static function box($subject): void
    {
        $id = $subject instanceof \WP_Post ? (int) $subject->ID : (int) $subject->get_id();
        $row = self::read(static function () use ($id) {
            return Orders::one($id);
        });
        if ($row === false) {
            echo '<p>' . esc_html__('The database did not answer, so the ad cannot be shown. Reload the page in a minute.', 'prosper202-order-attribution') . '</p>';
            return;
        }
        if ($row === null) {
            echo '<p>' . esc_html__('This order has not been looked at yet. It will be within the hour.', 'prosper202-order-attribution') . '</p>';
            return;
        }
        echo '<div class="p202-box">';
        if ($row['group'] === 'ad') {
            echo '<p class="p202-box__ad"><strong>' . esc_html(Words::platform($row['platform'])) . '</strong></p><dl>';
            foreach (Labels::KINDS as $level) {
                $shown = array('name' => $row[$level . '_name'], 'id' => (string) $row[$level . '_id'], 'platform' => $row['platform']);
                if ($shown['name'] !== '' || $shown['id'] !== '') {
                    echo '<dt>' . esc_html(Words::level($row['platform'], $level)) . '</dt><dd><bdi>' . esc_html($shown['name'] !== '' ? $shown['name'] : $shown['id']) . '</bdi></dd>';
                }
            }
            $clicked = (int) strtotime($row['touched_gmt'] . ' UTC');
            $ordered = (int) strtotime(($row['root_placed_gmt'] ?: $row['created_gmt']) . ' UTC');
            /* translators: %s: length of time */
            $before = $row['kind'] === 'renewal' ? __('%s before the first order', 'prosper202-order-attribution') : __('%s before the order', 'prosper202-order-attribution');
            if ($row['evidence'] !== 'erased') {
                echo '<dt>' . esc_html__('Clicked', 'prosper202-order-attribution') . '</dt><dd>' . esc_html(Words::moment($row['touched_gmt'])) . '<br>' . esc_html(sprintf($before, Words::between($clicked, $ordered))) . '</dd>';
                if ($row['kind'] !== 'renewal' && $ordered - (int) strtotime($row['created_gmt'] . ' UTC') >= 60) {
                    echo '<dt>' . esc_html__('Placed', 'prosper202-order-attribution') . '</dt><dd>' . esc_html(Words::moment($row['root_placed_gmt'])) . '<br>' . esc_html__('the order was begun before that', 'prosper202-order-attribution') . '</dd>';
                }
            }
            echo '</dl>';
            echo '<p>' . esc_html(Say::evidence($row)) . '</p>';
            if ((int) $row['is_ad'] === 1) {
                echo '<p>' . esc_html__('The link did not say whether it was an ad or an ordinary post.', 'prosper202-order-attribution');
                echo (current_user_can(Menu::CAPABILITY) ? ' <a href="' . esc_url(Menu::url('setup') . '#names') . '">' . esc_html__('Tell them apart', 'prosper202-order-attribution') . '</a>' : '') . '</p>';
            }
        } else {
            echo '<p class="p202-box__ad"><strong>' . esc_html__('No ad known', 'prosper202-order-attribution') . '</strong></p>';
            if ($row['evidence'] === 'erased' || isset(Words::reasons()[$row['evidence']])) {
                echo '<p>' . esc_html(Say::evidence($row)) . '</p>';
            }
            echo '<p>' . esc_html($row['woo_source'] === ''
                ? __('WooCommerce does not know where it came from.', 'prosper202-order-attribution')
                /* translators: %s: where WooCommerce says an order came from, such as "Unpaid search on google" */
                : sprintf(__('WooCommerce\'s own record: %s.', 'prosper202-order-attribution'), Words::source($row['woo_source']))) . '</p>';
        }
        if ($row['kind'] === 'renewal') {
            $first = wc_get_order($row['root_order_id']);
            /* translators: %s: order number */
            $words = sprintf(__('This is a renewal of order #%s, so it shares that order\'s ad.', 'prosper202-order-attribution'), $first ? $first->get_order_number() : $row['root_order_id']);
            $address = Say::address($first ?: null);
            echo '<p>' . ($address !== '' ? '<a href="' . esc_url($address) . '">' . esc_html($words) . '</a>' : esc_html($words)) . '</p>';
        }
        self::worth($row);
        echo '</div>';
    }

    private static function worth(array $row): void
    {
        $money = static function (int $minor) use ($row) {
            return Amount::html($minor, $row['decimals'], $row['currency']);
        };
        echo '<dl class="p202-box__sum"><dt>' . esc_html__('Order total', 'prosper202-order-attribution') . '</dt><dd>' . wp_kses_post($money($row['gross'])) . '</dd>';
        if ($row['refunded'] > 0) {
            echo '<dt>' . esc_html__('Refunded', 'prosper202-order-attribution') . '</dt><dd>−' . wp_kses_post($money($row['refunded'])) . '</dd>';
        }
        echo '<dt class="is-worth">' . esc_html__('Worth', 'prosper202-order-attribution') . '</dt><dd class="is-worth">' . wp_kses_post($money($row['net'])) . '</dd></dl>';
        if (!$row['counted']) {
            /* translators: %s: order status */
            echo '<p>' . esc_html(sprintf(__('Not counted in the report while its status is "%s".', 'prosper202-order-attribution'), wc_get_order_status_name($row['status']))) . '</p>';
        }
        $others = array();
        if ($row['kind'] !== 'renewal') {
            foreach ($row['renewed'] as $sum) {
                if ($sum['currency'] === $row['currency'] && (int) $sum['decimals'] === $row['decimals']) {
                    echo '<dl class="p202-box__sum"><dt>' . esc_html(Say::renewals((int) $sum['n'])) . '</dt><dd>+' . wp_kses_post($money((int) $sum['net'])) . '</dd>';
                    echo '<dt class="is-worth">' . esc_html__('Worth with renewals', 'prosper202-order-attribution') . '</dt><dd class="is-worth">' . wp_kses_post($money(($row['counted'] ? $row['net'] : 0) + (int) $sum['net'])) . '</dd></dl>';
                } else {
                    $others[] = Amount::text((int) $sum['net'], (int) $sum['decimals'], $sum['currency']);
                }
            }
        }
        if ($others) {
            /* translators: %s: amounts of money */
            echo '<p>' . esc_html(sprintf(__('And in renewals in another currency: %s.', 'prosper202-order-attribution'), implode(', ', $others))) . '</p>';
        }
    }

    /**
     * WooCommerce's screens must open whatever happens to our tables.
     *
     * @return array<mixed>|null|false what was read, or false when it could not be
     */
    private static function read(callable $read)
    {
        try {
            return $read();
        } catch (\RuntimeException $e) {
            Plugin::log('showing the ad of an order: ' . $e->getMessage());
            return false;
        }
    }
}
