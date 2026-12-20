<?php
/**
 * Plugin Name: SmartSite Omnibus Price Ledger
 * Description: Records every price change of your store products and shows the lowest price from the 30 days before a discount, as required by the EU Omnibus Directive. Lightweight custom table, automatic clean-up and a compliance overview.
 * Version: 1.0.0
 * Author: SmartSite.ie
 * Author URI: https://smartsite.ie/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: smartsite-omnibus-price-ledger
 * Domain Path: /languages
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * WC tested up to: 11.4
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SMARTSITE_OMNIBUS_VERSION', '1.0.0');
define('SMARTSITE_OMNIBUS_DB_VERSION', '1.0.0');
define('SMARTSITE_OMNIBUS_FILE', __FILE__);
define('SMARTSITE_OMNIBUS_DIR', plugin_dir_path(__FILE__));
define('SMARTSITE_OMNIBUS_URL', plugin_dir_url(__FILE__));

spl_autoload_register(static function ($class) {
    if (strpos($class, 'Smartsite_Omnibus_') !== 0) {
        return;
    }
    $file = SMARTSITE_OMNIBUS_DIR . 'includes/class-' . strtolower(str_replace('_', '-', $class)) . '.php';
    if (is_readable($file)) {
        require_once $file;
    }
});

register_activation_hook(__FILE__, ['Smartsite_Omnibus_Install', 'activate']);
register_deactivation_hook(__FILE__, ['Smartsite_Omnibus_Install', 'deactivate']);

// Declare compatibility with WooCommerce High-Performance Order Storage and the Cart/Checkout blocks.
add_action('before_woocommerce_init', static function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

add_action('plugins_loaded', static function () {
    Smartsite_Omnibus_Plugin::instance();
});
