<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Database table, activation, deactivation and upgrades.
 */
final class Pricetrail_Install {

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'pricetrail_history';
    }

    public static function activate() {
        self::install_table();
        add_option('pricetrail_installed_at', time(), '', false);
        Pricetrail_Tracker::schedule_events();
        Pricetrail_Tracker::start_snapshot();
    }

    public static function deactivate() {
        wp_clear_scheduled_hook(Pricetrail_Tracker::RECONCILE_HOOK);
        wp_clear_scheduled_hook(Pricetrail_Tracker::SNAPSHOT_HOOK);
        wp_clear_scheduled_hook(Pricetrail_History::PRUNE_HOOK);
    }

    public static function maybe_upgrade() {
        if (get_option('pricetrail_db_version') !== PRICETRAIL_DB_VERSION) {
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
        update_option('pricetrail_db_version', PRICETRAIL_DB_VERSION, false);
    }
}
