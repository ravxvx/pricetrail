<?php
/**
 * Removes SmartSite Omnibus Price Ledger data when the plugin is deleted, only if the site owner enabled it in Settings.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

wp_clear_scheduled_hook('smartsite_omnibus_reconcile');
wp_clear_scheduled_hook('smartsite_omnibus_snapshot_batch');
wp_clear_scheduled_hook('smartsite_omnibus_prune');

$smartsite_omnibus_settings = get_option('smartsite_omnibus_settings', []);
if (!is_array($smartsite_omnibus_settings) || empty($smartsite_omnibus_settings['delete_on_uninstall'])) {
    return;
}

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removing the plugin's own table on uninstall.
$wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'smartsite_omnibus_history'));
delete_post_meta_by_key('_smartsite_omnibus_manual_reference');
foreach (['smartsite_omnibus_settings', 'smartsite_omnibus_db_version', 'smartsite_omnibus_installed_at', 'smartsite_omnibus_snapshot', 'smartsite_omnibus_reconcile_cursor', 'smartsite_omnibus_last_prune'] as $smartsite_omnibus_option) {
    delete_option($smartsite_omnibus_option);
}
