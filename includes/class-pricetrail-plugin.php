<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bootstraps the plugin once WooCommerce is available.
 */
final class Pricetrail_Plugin {

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        if (!class_exists('WooCommerce')) {
            add_action('admin_notices', [$this, 'missing_woocommerce_notice']);
            return;
        }

        Pricetrail_Install::maybe_upgrade();

        Pricetrail_Tracker::init();
        Pricetrail_History::init();
        Pricetrail_Display::init();
        Pricetrail_Product_Fields::init();

        if (is_admin()) {
            Pricetrail_Admin::init();
        }

        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('pricetrail', 'Pricetrail_CLI');
        }

        add_filter('plugin_action_links_' . plugin_basename(PRICETRAIL_FILE), [$this, 'action_links']);
    }

    public function missing_woocommerce_notice() {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        echo '<div class="notice notice-warning"><p>' . esc_html__('Pricetrail needs WooCommerce to be installed and active.', 'pricetrail') . '</p></div>';
    }

    public function action_links($links) {
        $url = admin_url('admin.php?page=pricetrail');
        array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html__('Overview', 'pricetrail') . '</a>');
        return $links;
    }
}
