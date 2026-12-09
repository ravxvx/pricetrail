<?php
/**
 * Removes Pricetrail data when the plugin is deleted, only if the site owner enabled it in Settings.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

wp_clear_scheduled_hook('pricetrail_reconcile');
wp_clear_scheduled_hook('pricetrail_snapshot_batch');
wp_clear_scheduled_hook('pricetrail_prune');

$pricetrail_settings = get_option('pricetrail_settings', []);
if (!is_array($pricetrail_settings) || empty($pricetrail_settings['delete_on_uninstall'])) {
    return;
}

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removing the plugin's own table on uninstall.
$wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'pricetrail_history'));
delete_post_meta_by_key('_pricetrail_manual_reference');
foreach (['pricetrail_settings', 'pricetrail_db_version', 'pricetrail_installed_at', 'pricetrail_snapshot', 'pricetrail_reconcile_cursor', 'pricetrail_last_prune'] as $pricetrail_option) {
    delete_option($pricetrail_option);
}
