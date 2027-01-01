<?php

namespace Prosper202\OrderAttribution\Admin;

defined('ABSPATH') || exit;

/** The plugin's one page, its tabs, and its style and script. */
final class Menu
{
    const PAGE = 'prosper202';
    const HOOK = 'toplevel_page_prosper202';
    const HANDLE = 'prosper202-oa-admin';
    const CAPABILITY = 'manage_woocommerce';

    public static function register(): void
    {
        add_action('admin_menu', array(self::class, 'add'));
        add_action('admin_enqueue_scripts', array(self::class, 'assets'));
        add_filter('plugin_action_links_' . plugin_basename(PROSPER202_OA_FILE), array(self::class, 'pluginLinks'));
    }

    public static function add(): void
    {
        $icon = 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" fill-rule="evenodd" d="M10.6 2H17a1 1 0 0 1 1 1v6.4a1 1 0 0 1-.3.7l-7.6 7.6a1 1 0 0 1-1.4 0l-6.4-6.4a1 1 0 0 1 0-1.4L9.9 2.3a1 1 0 0 1 .7-.3zM14 4.4a1.6 1.6 0 1 0 0 3.2 1.6 1.6 0 0 0 0-3.2z"/></svg>');
        add_menu_page(__('Prosper202: which ad brought each order', 'prosper202-order-attribution'), 'Prosper202', self::CAPABILITY, self::PAGE, array(self::class, 'render'), $icon, 57);
    }

    /** @param string $hook */
    public static function assets($hook): void
    {
        $screen = get_current_screen();
        $onOrders = $screen && in_array($screen->id, array('shop_order', 'edit-shop_order', wc_get_page_screen_id('shop-order')), true);
        if ($hook !== self::HOOK && !$onOrders) {
            return;
        }
        $url = plugins_url('assets/', PROSPER202_OA_FILE);
        wp_enqueue_style(self::HANDLE, $url . 'admin.css', array(), PROSPER202_OA_VERSION);
        if ($hook === self::HOOK) {
            wp_enqueue_script(self::HANDLE, $url . 'admin.js', array(), PROSPER202_OA_VERSION, array('strategy' => 'defer', 'in_footer' => true));
            wp_add_inline_script(self::HANDLE, 'window.prosper202Admin = ' . wp_json_encode(array(
                'copied' => __('Copied', 'prosper202-order-attribution'),
                'copyFailed' => __('Press Ctrl+C or Cmd+C to copy', 'prosper202-order-attribution'),
                'loading' => __('Loading', 'prosper202-order-attribution'),
                'failed' => __('This could not be opened. Reload the page and try again.', 'prosper202-order-attribution'),
            )) . ';', 'before');
        }
    }

    /** @return array<string, array{label: string, render: callable}> */
    public static function tabs(): array
    {
        $tabs = (array) apply_filters('prosper202_oa_tabs', array(
            'ads' => array('label' => __('Ads', 'prosper202-order-attribution'), 'render' => array(AdsTab::class, 'render')),
            'orders' => array('label' => __('Orders', 'prosper202-order-attribution'), 'render' => array(OrdersTab::class, 'render')),
            'setup' => array('label' => __('Set up', 'prosper202-order-attribution'), 'render' => array(SetupTab::class, 'render')),
            'settings' => array('label' => __('Settings', 'prosper202-order-attribution'), 'render' => array(SettingsTab::class, 'render')),
        ));
        return array_filter($tabs, static function ($tab) {
            return is_array($tab) && isset($tab['label'], $tab['render']) && is_callable($tab['render']);
        });
    }

    public static function current(): string
    {
        $tab = self::asked('tab');
        $tabs = self::tabs();
        return isset($tabs[$tab]) ? $tab : (string) key($tabs);
    }

    /** One text from the address. Reading changes nothing, so it asks for no nonce. */
    public static function asked(string $name): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only.
        return isset($_GET[$name]) && is_string($_GET[$name]) ? sanitize_text_field(wp_unslash($_GET[$name])) : '';
    }

    /** A name from a link, character for character: cleaning it would make it another name. Escape it where it is shown. */
    public static function askedExactly(string $name): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see above; it reaches the database only through prepare().
        return isset($_GET[$name]) && is_string($_GET[$name]) ? wp_check_invalid_utf8(wp_unslash($_GET[$name])) : '';
    }

    public static function url(string $tab, array $args = array()): string
    {
        $args = array_filter($args, static function ($value) {
            return $value !== '' && $value !== null;
        });
        return add_query_arg(array_map('rawurlencode_deep', array_merge(array('page' => self::PAGE, 'tab' => $tab), $args)), admin_url('admin.php'));
    }

    public static function render(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You need to be allowed to manage WooCommerce to see this.', 'prosper202-order-attribution'));
        }
        $tabs = self::tabs();
        $current = self::current();
        echo '<div class="wrap p202"><h1>Prosper202</h1><nav class="nav-tab-wrapper" aria-label="' . esc_attr__('Prosper202', 'prosper202-order-attribution') . '">';
        foreach ($tabs as $slug => $tab) {
            // The days chosen on one report stay chosen on the other.
            $keep = in_array($slug, array('ads', 'orders'), true) && in_array($current, array('ads', 'orders'), true) ? RangeForm::asked() : array();
            printf(
                '<a class="nav-tab%1$s" href="%2$s"%3$s>%4$s</a>',
                $slug === $current ? ' nav-tab-active' : '',
                esc_url(self::url($slug, $keep)),
                $slug === $current ? ' aria-current="page"' : '',
                esc_html($tab['label'])
            );
        }
        echo '</nav><hr class="wp-header-end">';
        Actions::flash();
        try {
            call_user_func($tabs[$current]['render']);
        } catch (\RuntimeException $e) {
            \Prosper202\OrderAttribution\Plugin::log('The ' . $current . ' screen: ' . $e->getMessage());
            echo '<div class="notice notice-error inline"><p>' . esc_html__('The database did not answer, so these numbers cannot be shown. Nothing is lost: reload the page in a minute. If it stays, send your host the lines under WooCommerce > Status > Logs > prosper202.', 'prosper202-order-attribution') . '</p></div>';
        }
        if (!class_exists('Prosper202\\OrderAttributionPro\\Plugin', false)) {
            echo '<p class="p202-quiet p202-foot">' . wp_kses(
                sprintf(
                    /* translators: %s: link to a website */
                    __('There is also a paid add-on, Prosper202 Pro. Everything on these screens works without it. %s', 'prosper202-order-attribution'),
                    '<a href="https://prosper202.com/">prosper202.com</a>'
                ),
                array('a' => array('href' => array()))
            ) . '</p>';
        }
        echo '</div>';
    }

    /**
     * @param string[] $links
     * @return string[]
     */
    public static function pluginLinks($links): array
    {
        array_unshift($links, '<a href="' . esc_url(self::url('ads')) . '">' . esc_html__('See your ads', 'prosper202-order-attribution') . '</a>', '<a href="' . esc_url(self::url('settings')) . '">' . esc_html__('Settings', 'prosper202-order-attribution') . '</a>');
        return $links;
    }
}
