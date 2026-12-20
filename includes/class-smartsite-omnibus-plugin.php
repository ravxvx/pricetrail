<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bootstraps the plugin once WooCommerce is available.
 */
final class Smartsite_Omnibus_Plugin {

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

        Smartsite_Omnibus_Install::maybe_upgrade();

        Smartsite_Omnibus_Tracker::init();
        Smartsite_Omnibus_History::init();
        Smartsite_Omnibus_Display::init();
        Smartsite_Omnibus_Product_Fields::init();

        if (is_admin()) {
            Smartsite_Omnibus_Admin::init();
        }

        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('ssomnibus', 'Smartsite_Omnibus_CLI');
        }

        add_filter('plugin_action_links_' . plugin_basename(SMARTSITE_OMNIBUS_FILE), [$this, 'action_links']);
    }

    public function missing_woocommerce_notice() {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        echo '<div class="notice notice-warning"><p>' . esc_html__('SmartSite Omnibus Price Ledger needs WooCommerce to be installed and active.', 'smartsite-omnibus-price-ledger') . '</p></div>';
    }

    public function action_links($links) {
        $url = admin_url('admin.php?page=smartsite-omnibus-price-ledger');
        array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html__('Overview', 'smartsite-omnibus-price-ledger') . '</a>');
        return $links;
    }
}
