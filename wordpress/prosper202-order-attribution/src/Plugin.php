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
        if (!self::hasTables()) {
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

    /** A shopper's page makes the tables only right after an install or update. Mending them is work for the owner's pages. */
    private static function hasTables(): bool
    {
        $isOwners = is_admin() && !wp_doing_ajax() || defined('WP_CLI') && WP_CLI;
        $isCurrent = Schema::isCurrent();
        if ($isCurrent && (!$isOwners || Schema::isWhole())) {
            return true;
        }
        if (!$isOwners && Schema::hasFailed()) {
            return false;
        }
        if (!Schema::install()) {
            self::log('The plugin\'s tables could not be created. Nothing is recorded until they can be: the next admin page tries again.');
            add_action('admin_notices', array(self::class, 'tablesNotice'));
            return false;
        }
        self::prepare();
        if ($isCurrent) {
            // It counts up to row numbers that the new tables start again from 1. Those that orders name are passed.
            Options::delete(Background::PLACE);
            self::quietly(array(Touches::class, 'passCredited'), 'the numbers of lost ad clicks could not be passed; the next new click tries again');
            self::log('Tables of the plugin were missing and have been made again, empty.', 'warning');
            add_action('admin_notices', array(self::class, 'remadeNotice'));
        }
        return true;
    }

    public static function activate(): void
    {
        Schema::install();
        self::prepare();
    }

    private static function prepare(): void
    {
        self::quietly(static function () {
            Settings::ensureSecret();
            Options::add('prosper202_oa_installed_gmt', gmdate('Y-m-d H:i:s'), false);
        }, 'the key for hashing emails and accounts could not be made');
    }

    /** @param mixed $isNetwork whether the whole network switches it off */
    public static function deactivate($isNetwork = false): void
    {
        // The same request may go on to delete the plugin's files, and its end is no time to look for them.
        remove_action('shutdown', array(Background::class, 'onAdminPage'), 1000);
        if (!$isNetwork) {
            Background::unschedule();
            return;
        }
        Schema::onEverySite(static function () {
            // A site that never ran it has no jobs, and maybe no WooCommerce to ask.
            if (get_option(Background::LOOKED) !== false) {
                Background::unschedule();
            }
        });
    }

    /** @return string[] the outside services that add-ons send sales to, by name; none by this plugin itself */
    public static function sendsTo(): array
    {
        return array_values(array_unique(array_filter((array) apply_filters('prosper202_oa_sends_to', array()), static function ($name) {
            return is_string($name) && trim($name) !== '';
        })));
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

    public static function remadeNotice(): void
    {
        if (current_user_can('manage_woocommerce')) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('Tables of Prosper202 Order Attribution were missing from the database and have been made again. The ad clicks and matches they held are lost. Recording goes on from now, and your orders are being read again.', 'prosper202-order-attribution') . '</p></div>';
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
