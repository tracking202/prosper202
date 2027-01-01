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
    // One short-lived message per person who used the screens.
    $flashes = $wpdb->get_col($wpdb->prepare('SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like('_transient_prosper202_oa_flash_') . '%'));
    foreach ((array) $flashes as $flash) {
        delete_transient(substr($flash, strlen('_transient_')));
    }
}

if (is_multisite()) {
    $prosper202_oa_from = 0;
    do {
        $prosper202_oa_sites = get_sites(array('fields' => 'ids', 'number' => 100, 'offset' => $prosper202_oa_from, 'orderby' => 'id'));
        foreach ($prosper202_oa_sites as $prosper202_oa_site) {
            switch_to_blog((int) $prosper202_oa_site);
            prosper202_oa_uninstall_site();
            restore_current_blog();
        }
        $prosper202_oa_from += 100;
    } while (count($prosper202_oa_sites) === 100);
} else {
    prosper202_oa_uninstall_site();
}
