<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Database table, activation, deactivation and upgrades.
 */
final class Smartsite_Omnibus_Install {

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'smartsite_omnibus_history';
    }

    public static function activate() {
        self::install_table();
        add_option('smartsite_omnibus_installed_at', time(), '', false);
        Smartsite_Omnibus_Tracker::schedule_events();
        Smartsite_Omnibus_Tracker::start_snapshot();
    }

    public static function deactivate() {
        wp_clear_scheduled_hook(Smartsite_Omnibus_Tracker::RECONCILE_HOOK);
        wp_clear_scheduled_hook(Smartsite_Omnibus_Tracker::SNAPSHOT_HOOK);
        wp_clear_scheduled_hook(Smartsite_Omnibus_History::PRUNE_HOOK);
    }

    public static function maybe_upgrade() {
        if (get_option('smartsite_omnibus_db_version') !== SMARTSITE_OMNIBUS_DB_VERSION) {
            self::install_table();
        }
    }

    public static function install_table() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();

        $sql = 'CREATE TABLE ' . self::table() . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            product_id bigint(20) unsigned NOT NULL,
            price decimal(26,8) NULL,
            regular_price decimal(26,8) NULL,
            sale_price decimal(26,8) NULL,
            on_sale tinyint(1) NOT NULL DEFAULT 0,
            source varchar(20) NOT NULL DEFAULT '',
            recorded_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY product_time (product_id,recorded_at),
            KEY recorded_at (recorded_at)
        ) $collate;";

        dbDelta($sql);
        update_option('smartsite_omnibus_db_version', SMARTSITE_OMNIBUS_DB_VERSION, false);
    }
}
