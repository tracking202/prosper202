<?php
/** Runs when the plugin is deleted. Removes what it recorded only on the sites whose owner asked for that under Settings. */

defined('WP_UNINSTALL_PLUGIN') || exit;

// Another copy, as after the folder was renamed, has the same tables and, while it runs, the same classes. Whichever is deleted last takes them along.
foreach (glob(WP_PLUGIN_DIR . '/*/prosper202-order-attribution.php') ?: array() as $prosper202_oa_copy) {
    if (realpath(dirname((string) $prosper202_oa_copy)) !== __DIR__) {
        return;
    }
}

require_once __DIR__ . '/src/Cache.php';
require_once __DIR__ . '/src/Options.php';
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
    foreach (array('settings', 'secret', 'schema', 'installed_gmt', 'background', 'background_place', 'background_lock', 'background_looked', 'banner_seen', 'waits_for', 'no_banner', 'banner_in_page') as $name) {
        \Prosper202\OrderAttribution\Options::delete('prosper202_oa_' . $name);
    }
    // Short-lived: one message per person who used the screens, and counters of new visitors.
    foreach (array('flash', 'new') as $kind) {
        $names = $wpdb->get_col($wpdb->prepare('SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like('_transient_prosper202_oa_' . $kind . '_') . '%'));
        foreach ((array) $names as $name) {
            // By its rows: with an object cache, delete_transient() looks only there, and these are from before it came.
            delete_option($name);
            delete_option('_transient_timeout_' . substr($name, strlen('_transient_')));
        }
    }
    prosper202_oa_uninstall_jobs();
}

/**
 * WooCommerce's scheduler keeps the record of a job long after it is done. The paid add-on's jobs are in the same group,
 * so that goes only when it is empty.
 *
 * @return void
 */
function prosper202_oa_uninstall_jobs()
{
    global $wpdb;
    list($actions, $logs, $groups) = array($wpdb->prefix . 'actionscheduler_actions', $wpdb->prefix . 'actionscheduler_logs', $wpdb->prefix . 'actionscheduler_groups');
    foreach (array($actions, $logs, $groups) as $table) {
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
            return;
        }
    }
    foreach (array('prosper202_oa_run', 'prosper202_oa_run_more') as $hook) {
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE action_id IN (SELECT action_id FROM %i WHERE hook = %s)', $logs, $actions, $hook));
        $wpdb->delete($actions, array('hook' => $hook), array('%s'));
    }
    $group = (int) $wpdb->get_var($wpdb->prepare('SELECT group_id FROM %i WHERE slug = %s', $groups, 'prosper202'));
    if ($group > 0 && $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE group_id = %d', $actions, $group)) === '0') {
        $wpdb->delete($groups, array('group_id' => $group), array('%d'));
    }
}

\Prosper202\OrderAttribution\Schema::onEverySite('prosper202_oa_uninstall_site');
