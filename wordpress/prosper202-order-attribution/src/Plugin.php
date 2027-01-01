<?php

namespace Prosper202\OrderAttribution;

defined('ABSPATH') || exit;

/** Starts the plugin. Each part registers its own hooks in a static register(). */
final class Plugin
{
    /** @var Plugin|null */
    private static $instance;

    /** The parts that run on every request, then the ones that run only in the admin. */
    const PARTS = array(
        'Capture\\ServerCapture',
        'Capture\\Script',
        'Capture\\Endpoint',
        'Orders\\Recorder',
        'Orders\\MoneySync',
        'Background',
        'Privacy\\PersonalData',
    );
    const ADMIN_PARTS = array(
        'Admin\\Menu',
        'Admin\\OrderScreens',
        'Admin\\Actions',
    );

    public static function boot(): void
    {
        if (self::$instance !== null || !class_exists('WooCommerce')) {
            return;
        }
        self::$instance = new self();
        if (!Schema::isCurrent() && !Schema::install()) {
            self::log('The plugin\'s tables could not be created. Nothing is recorded until they can be.');
            add_action('admin_notices', array(self::class, 'tablesNotice'));
            return;
        }
        $parts = is_admin() ? array_merge(self::PARTS, self::ADMIN_PARTS) : self::PARTS;
        foreach ($parts as $part) {
            call_user_func(array(__NAMESPACE__ . '\\' . $part, 'register'));
        }
        if (defined('WP_CLI') && WP_CLI) {
            Cli::register();
        }
        do_action('prosper202_oa_loaded', self::$instance);
    }

    public static function activate(): void
    {
        Schema::install();
        Settings::ensureSecret();
        add_option('prosper202_oa_installed_gmt', gmdate('Y-m-d H:i:s'), '', false);
    }

    public static function deactivate(): void
    {
        Background::unschedule();
    }

    public static function declareCompatibility(): void
    {
        if (class_exists('Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
            foreach (array('custom_order_tables', 'cart_checkout_blocks', 'product_block_editor') as $feature) {
                \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility($feature, PROSPER202_OA_FILE, true);
            }
        }
    }

    public static function tablesNotice(): void
    {
        if (current_user_can('manage_woocommerce')) {
            echo '<div class="notice notice-error"><p>' . esc_html__('Prosper202 Order Attribution could not create its database tables, so it is not recording anything. Your host may not let WordPress create tables: ask them to allow CREATE and ALTER for this database user.', 'prosper202-order-attribution') . '</p></div>';
        }
    }

    /** Never shown to a shopper: WooCommerce > Status > Logs, source prosper202. */
    public static function log(string $message, string $level = 'error'): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->log($level, $message, array('source' => 'prosper202'));
        }
    }

    /** Runs work inside a shopper's request. Whatever goes wrong is logged and the shopper goes on. */
    public static function quietly(callable $work, string $what): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            self::log($what . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        }
    }
}
