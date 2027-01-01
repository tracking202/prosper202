<?php
/** Runs when the plugin is deleted. Removes what it recorded only on the sites whose owner asked for that under Settings. */

defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/src/Schema.php';

/** @return void */
function prosper202_oa_uninstall_site()
{
    global $wpdb;
    $settings = get_option('prosper202_oa_settings');
    if (!is_array($settings) || empty($settings['delete_on_uninstall'])) {
        return;
    }
    \Prosper202\OrderAttribution\Schema::drop();
    // By name: the paid add-on's options begin the same way and are not ours to delete.
    foreach (array('settings', 'secret', 'schema', 'installed_gmt', 'background', 'background_place', 'background_lock', 'banner_seen') as $name) {
        delete_option('prosper202_oa_' . $name);
    }
    // Short-lived: one message per person who used the screens, and counters of new visitors.
    foreach (array('flash', 'new') as $kind) {
        $names = $wpdb->get_col($wpdb->prepare('SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like('_transient_prosper202_oa_' . $kind . '_') . '%'));
        foreach ((array) $names as $name) {
            delete_transient(substr($name, strlen('_transient_')));
        }
    }
}

\Prosper202\OrderAttribution\Schema::onEverySite('prosper202_oa_uninstall_site');
